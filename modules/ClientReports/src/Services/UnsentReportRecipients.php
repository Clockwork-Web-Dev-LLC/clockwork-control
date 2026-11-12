<?php

namespace Modules\ClientReports\Services;

use App\Models\Site;
use Modules\ClientReports\Models\ClientReport;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\ClientReports\Support\ReviewReasonCategories;

/**
 * Keeps reports that are compiled but not yet sent pointed at the right
 * people.
 *
 * A report stores its own copy of the recipients (client_email) when it is
 * compiled, and Send emails that copy. Between compiling on the 1st and an
 * operator approving it days later, the list can change: an operator edits
 * the schedule, the client removes someone in wp-admin, a CSV import runs,
 * the site moves to another client. Every one of those has to reach the
 * waiting copies, or the report goes to the old list.
 */
class UnsentReportRecipients
{
    /** Why a hand-generated report (no schedule to check) is held after its site's client changed. */
    public const REPORT_CLIENT_CHANGED = 'This site\'s client, or the client\'s contact addresses, changed after this report was compiled. Check who it goes to before sending it.';

    /**
     * Make a schedule's unsent reports match the schedule: its current
     * recipients, and held for review exactly while the schedule's
     * recipients are waiting for an operator's check.
     *
     * A schedule with no recipients leaves its unsent reports with none:
     * Send then asks for an address and a bulk send skips them, rather than
     * emailing a list the schedule no longer has. A partly sent report is
     * included; who already has it stays in sent_to.
     */
    public function bringInLine(ClientReportSchedule $schedule): void
    {
        $recipients = array_values(array_filter((array) $schedule->recipients));
        $clientEmail = $recipients !== [] ? implode(', ', $recipients) : null;
        $reason = $schedule->needsRecipientReview() ? (string) $schedule->recipients_review_reason : null;

        ClientReport::query()
            ->where('schedule_id', $schedule->id)
            ->where('status', ClientReport::STATUS_GENERATED)
            ->get()
            ->each(function (ClientReport $report) use ($clientEmail, $reason) {
                $report->client_email = $clientEmail;
                $report->sections_data = self::withRecipientReason($report->sections_data, $reason);
                $report->save();
            });
    }

    /**
     * Mark a schedule's recipients as needing an operator's check and hold
     * its unsent reports until they have had it. Nothing is guessed: the
     * recipients stay as they are.
     */
    public function flagSchedule(ClientReportSchedule $schedule, string $reason): void
    {
        if ($schedule->recipients_review_reason === $reason) {
            return;
        }

        // The saved hook on the schedule holds its unsent reports.
        $schedule->update(['recipients_review_reason' => $reason]);
    }

    /**
     * A site's client changed (assigned, moved, unassigned), or its client's
     * contact addresses did. The schedule's recipients were copied from the
     * client's contacts when it was set up and nothing has updated them
     * since, so the next report could go to the previous client.
     *
     * When the schedule's recipients differ from the contacts the site has
     * now, the schedule is flagged and its unsent reports are held. A
     * hand-generated report waiting to be sent to other addresses is held
     * too. A schedule that already sends to exactly the current contacts, or
     * to nobody, needs no check.
     *
     * @param  iterable<int>  $siteIds
     * @return int how many schedules were flagged
     */
    public function clientChangedForSites(iterable $siteIds): int
    {
        $ids = collect($siteIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return 0;
        }

        $flagged = 0;
        $sites = Site::query()->withoutGlobalScopes()->whereIn('id', $ids)->with('client')->get();

        foreach ($sites as $site) {
            $contacts = self::normalize($site->client?->allRecipients() ?? []);

            $schedule = ClientReportSchedule::query()->where('site_id', $site->id)->first();
            if ($schedule !== null) {
                $current = self::normalize((array) $schedule->recipients);
                if ($current !== [] && $current !== $contacts) {
                    $already = $schedule->needsRecipientReview();
                    $this->flagSchedule($schedule, ClientReportSchedule::REVIEW_CLIENT_CHANGED);
                    $flagged += $already ? 0 : 1;
                }
            }

            ClientReport::query()
                ->where('site_id', $site->id)
                ->whereNull('schedule_id')
                ->where('status', ClientReport::STATUS_GENERATED)
                ->get()
                ->each(function (ClientReport $report) use ($contacts) {
                    $to = self::normalize($report->recipients());
                    if ($to !== [] && $to !== $contacts) {
                        $report->sections_data = self::withRecipientReason($report->sections_data, self::REPORT_CLIENT_CHANGED);
                        $report->save();
                    }
                });

            // A report nobody has yet belongs to whoever has the site now;
            // anything already sent stays in the history of the client who got it.
            ClientReport::query()
                ->where('site_id', $site->id)
                ->where('status', ClientReport::STATUS_GENERATED)
                ->get()
                ->filter(fn (ClientReport $report) => empty($report->sent_to) && $report->client_id !== $site->client_id)
                ->each(fn (ClientReport $report) => $report->forceFill(['client_id' => $site->client_id])->save());
        }

        return $flagged;
    }

    /**
     * sections_data with the "check the recipients" review reason set to
     * $reason, or removed when null. Other review reasons are left alone.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>
     */
    public static function withRecipientReason(?array $data, ?string $reason): array
    {
        $data ??= [];
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $reasons = array_values(array_filter(
            (array) ($meta['review_reasons'] ?? []),
            fn ($existing) => ! is_string($existing)
                || ReviewReasonCategories::categorize($existing) !== ReviewReasonCategories::RECIPIENTS,
        ));

        if ($reason !== null) {
            array_unshift($reasons, $reason);
        }

        if ($reasons === []) {
            unset($meta['review_reasons']);
        } else {
            $meta['review_reasons'] = $reasons;
        }
        $data['meta'] = $meta;

        return $data;
    }

    /**
     * @param  array<int, mixed>  $addresses
     * @return list<string> lowercased, de-duplicated and sorted, for comparing two lists
     */
    private static function normalize(array $addresses): array
    {
        $clean = [];
        foreach ($addresses as $address) {
            $address = strtolower(trim((string) $address));
            if ($address !== '') {
                $clean[$address] = true;
            }
        }
        $clean = array_keys($clean);
        sort($clean);

        return $clean;
    }
}
