<?php

namespace App\Console\Commands;

use App\Models\PluginUpdateJob;
use App\Services\Chat\ChatNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Safety net for two failure modes that can leave plugin_update_jobs rows
 * stuck forever, lying to the dashboard and blocking the batch from
 * "completing" for the operator.
 *
 * Pass 1 — STUCK RUNNING (10 min threshold)
 *   A worker died mid-update — OOM killed, host rebooted, hung in a syscall
 *   the kernel won't interrupt. The row stays 'running', the per-row badge
 *   keeps spinning, no progress.
 *
 * Pass 2 — STUCK PENDING
 *   A pending row whose queue entry was lost (a worker silently dropped
 *   it, or Laravel failed it without its failed() running) never moves on
 *   and keeps the "Batch starting…" banner up on /updates.
 *
 *   Age alone can't tell that apart from a row that is simply waiting its
 *   turn: the nightly batch runs serially on one worker for hours, so its
 *   tail rows are legitimately pending long after they were queued — and
 *   reaping them by age failed them (with a failure ping each) only for the
 *   worker to skip them silently when it got there. So a pending row older
 *   than STUCK_PENDING_THRESHOLD_MINUTES is reaped only when
 *     - the update queue has made no progress (no row started or finished)
 *       for clockwork.site_updates.stalled_queue_minutes, or
 *     - the database queue holds no job for it (database driver only; for
 *       other drivers this signal is unavailable and only a stall reaps).
 *
 *   Site locks are not touched: each is owned by its job row and expires on
 *   its own a little after the job timeout, and force-releasing one here
 *   could let a second update race one that is still running.
 *
 * Scheduled hourly. Idempotent — re-running over an already-reaped row
 * is a no-op (filters require live status + age past threshold).
 *
 * Alerting: a row reaped here never went through AbstractRunUpdate's own
 * failure path (that's precisely why it was orphaned — a dead worker or a
 * silent early-return never reaches the try/catch that would have fired
 * ChatNotifier::pluginUpdateFailed). Confirmed live: these reaps happened
 * completely silently until this was added. Mirrors AbstractRunUpdate's
 * same nightly-only gate so manual bulk-update reaps stay quiet.
 */
class ReapStaleUpdateJobs extends Command
{
    public const STUCK_RUNNING_THRESHOLD_MINUTES = 10;

    public const STUCK_PENDING_THRESHOLD_MINUTES = 60;

    protected $signature = 'clockwork:reap-stale-update-jobs';

    protected $description = 'Flip plugin_update_jobs rows orphaned in running (>10 min) or in pending (lost from a stalled or empty queue) to failed.';

    public function handle(ChatNotifier $chatNotifier): int
    {
        $now = Carbon::now();
        $stuckRunningCutoff = $now->copy()->subMinutes(self::STUCK_RUNNING_THRESHOLD_MINUTES);
        $stuckPendingCutoff = $now->copy()->subMinutes(self::STUCK_PENDING_THRESHOLD_MINUTES);

        // Pass 1: stuck running
        $stuckRunning = PluginUpdateJob::query()
            ->where('status', PluginUpdateJob::STATUS_RUNNING)
            ->where('started_at', '<', $stuckRunningCutoff)
            ->get();

        foreach ($stuckRunning as $row) {
            $row->forceFill([
                'status' => PluginUpdateJob::STATUS_FAILED,
                'error' => 'reaped: worker died or hung past '.self::STUCK_RUNNING_THRESHOLD_MINUTES.' min threshold',
                'completed_at' => $now,
            ])->save();
        }

        // Pass 2: orphaned pending
        $candidates = PluginUpdateJob::query()
            ->where('status', PluginUpdateJob::STATUS_PENDING)
            ->where('queued_at', '<', $stuckPendingCutoff)
            ->get();

        $stuckPending = collect();
        if ($candidates->isNotEmpty()) {
            $stalledMinutes = max(5, (int) config('clockwork.site_updates.stalled_queue_minutes', 30));
            $progressCutoff = $now->copy()->subMinutes($stalledMinutes);
            // Rows pass 1 just reaped are not progress: their worker died.
            $queueStalled = ! PluginUpdateJob::query()
                ->whereNotIn('id', $stuckRunning->pluck('id')->all())
                ->where(fn ($q) => $q->where('started_at', '>=', $progressCutoff)->orWhere('completed_at', '>=', $progressCutoff))
                ->exists();
            $queuedIds = $queueStalled ? null : $this->queuedJobRowIds();

            $stuckPending = $candidates->filter(
                fn (PluginUpdateJob $row) => $queueStalled || ($queuedIds !== null && ! isset($queuedIds[$row->id]))
            )->values();

            foreach ($stuckPending as $row) {
                $row->forceFill([
                    'status' => PluginUpdateJob::STATUS_FAILED,
                    'error' => $queueStalled
                        ? 'reaped: still pending and the update queue made no progress for '.$stalledMinutes.' min (worker stopped?) — re-queue from the UI to retry'
                        : 'reaped: pending but no queued job exists for it (dropped from the queue) — re-queue from the UI to retry',
                    'completed_at' => $now,
                ])->save();
            }
        }

        $totalReaped = $stuckRunning->count() + $stuckPending->count();
        if ($totalReaped === 0) {
            $this->info('No stale jobs to reap.');

            return self::SUCCESS;
        }

        // Same nightly-only gate AbstractRunUpdate uses for its own live
        // failure ping — manual bulk-update reaps stay quiet since the
        // operator is watching the /updates page in real time.
        foreach ($stuckRunning->merge($stuckPending) as $row) {
            if (! is_string($row->batch_id) || ! str_starts_with($row->batch_id, 'nightly-')) {
                continue;
            }
            try {
                $chatNotifier->pluginUpdateFailed($row->site, $row->fresh());
            } catch (Throwable $e) {
                Log::warning('reap_stale_update_jobs.notify_failed', [
                    'job_id' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->warn(sprintf(
            'Reaped %d stale update job(s): %d stuck-running, %d stuck-pending.',
            $totalReaped,
            $stuckRunning->count(),
            $stuckPending->count(),
        ));

        return self::SUCCESS;
    }

    /**
     * plugin_update_jobs ids that still have a job waiting in the database
     * queue, or null when that can't be known (another queue driver).
     *
     * @return ?array<int, true>
     */
    private function queuedJobRowIds(): ?array
    {
        $connection = (string) config('queue.default');
        if (config("queue.connections.{$connection}.driver") !== 'database') {
            return null;
        }

        $table = (string) config("queue.connections.{$connection}.table", 'jobs');
        try {
            $ids = [];
            foreach (DB::connection(config("queue.connections.{$connection}.connection"))->table($table)->where('queue', 'plugin-updates')->pluck('payload') as $payload) {
                $command = json_decode((string) $payload, true)['data']['command'] ?? '';
                if (is_string($command) && preg_match('/jobRowId";i:(\d+);/', $command, $m) === 1) {
                    $ids[(int) $m[1]] = true;
                }
            }

            return $ids;
        } catch (Throwable $e) {
            Log::warning('reap_stale_update_jobs.queue_inspect_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
