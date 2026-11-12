<?php

namespace Modules\ClientReports\Services;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\ClientReports\Mail\ClientReportMail;
use Modules\ClientReports\Models\ClientReport;
use Throwable;

class ClientReportSender
{
    /** Longer than a send to a long recipient list can take. */
    private const LOCK_SECONDS = 600;

    /** How long a second send waits for the first before giving up. */
    private const LOCK_WAIT_SECONDS = 120;

    /**
     * Emails each recipient separately. Every successful delivery is written to
     * `sent_to` before the next one is attempted, so a failure (or a crash)
     * part-way through leaves an exact record of who already has the report —
     * a retry can then skip them instead of emailing the whole list again.
     *
     * The report is only marked `sent` once nobody in this batch failed.
     *
     * @param  list<string>  $recipients
     * @return list<string> recipients whose send threw
     *
     * @throws ReportNotSendableException when a newer copy replaced the report meanwhile
     * @throws LockTimeoutException when another send or a recompile holds it too long
     */
    public function send(ClientReport $report, array $recipients): array
    {
        $sentBefore = $report->sent_to ?? [];

        // One send per report at a time: a double click, two operators on
        // the same held report, or a hand send during the scheduled run.
        // A send that waited re-reads who got it meanwhile and skips them.
        // Recompiling takes the same lock (see lockKey()), so a report
        // can't be replaced by a newer copy while it is being emailed.
        return $this->whileLocked(self::lockKey($report), function () use ($report, $recipients, $sentBefore) {
            // Read the row as it is now, not as this request loaded it: a
            // recompile that finished while this send waited has marked it
            // superseded, and its newer copy is the one to send.
            $current = DB::transaction(fn () => ClientReport::query()->lockForUpdate()->find($report->id));
            if ($current === null || $current->status === ClientReport::STATUS_SUPERSEDED) {
                throw new ReportNotSendableException('A newer report for this period replaced this one while it waited to be sent. Nothing was sent; send the newer one instead.');
            }
            $report->setRawAttributes($current->getAttributes(), true);

            $sentMeanwhile = ClientReport::addressesWithout($report->sent_to ?? [], $sentBefore);

            return $this->deliver($report, ClientReport::addressesWithout(ClientReport::uniqueAddresses($recipients), $sentMeanwhile));
        });
    }

    /**
     * The lock that sending and recompiling a report share. A scheduled
     * report's copies (one live, any number superseded) share one key per
     * schedule and period, so sending copy X and compiling its replacement
     * Y can never overlap. A hand-generated report has no other copies.
     */
    public static function lockKey(ClientReport $report): string
    {
        return $report->schedule_id !== null
            ? self::periodLockKey((int) $report->schedule_id, $report->period_start, $report->period_end)
            : 'client-report-send:'.$report->id;
    }

    public static function periodLockKey(int $scheduleId, CarbonInterface $start, CarbonInterface $end): string
    {
        return "client-report-period:{$scheduleId}:{$start->toDateString()}:{$end->toDateString()}";
    }

    /**
     * Run $callback holding $key, waiting up to lockWaitSeconds() for it.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException
     */
    public function whileLocked(string $key, callable $callback): mixed
    {
        return Cache::lock($key, self::LOCK_SECONDS)->block($this->lockWaitSeconds(), $callback);
    }

    protected function lockWaitSeconds(): int
    {
        return self::LOCK_WAIT_SECONDS;
    }

    /**
     * @param  list<string>  $recipients
     * @return list<string>
     */
    protected function deliver(ClientReport $report, array $recipients): array
    {
        $failed = [];

        foreach ($recipients as $email) {
            try {
                Mail::to($email)->send(new ClientReportMail($report));
            } catch (Throwable $e) {
                $failed[] = $email;
                Log::error("Client report #{$report->id} failed to send to {$email}: {$e->getMessage()}", [
                    'report_id' => $report->id,
                    'site_id' => $report->site_id,
                    'exception' => $e,
                ]);

                continue;
            }

            $report->update([
                'sent_to' => ClientReport::uniqueAddresses([...($report->sent_to ?? []), $email]),
            ]);
        }

        if ($failed === []) {
            $report->update([
                'status' => 'sent',
                'sent_at' => now(),
            ]);
        }

        return $failed;
    }
}
