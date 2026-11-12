<?php

namespace Modules\ClientReports\Services;

use App\Models\Site;
use App\Services\ActionLog\ActionLogger;
use App\Services\Companion\ClockworkCompanionClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\ClientReports\Models\ClientReportTemplate;
use Throwable;

/**
 * Synchronizes per-site Care Plan report recipients, frequency, and enabled
 * status bidirectionally between Clockwork Control (`ClientReportSchedule`)
 * and WordPress (`ClientNotifications` in Companion / Renegade).
 */
class ReportRecipientsSyncService
{
    /**
     * Upper bound on recipients accepted from a site. WordPress is an untrusted
     * source, so a compromised site can't turn report delivery into a mass mailer.
     */
    public const MAX_WP_RECIPIENTS = 10;

    /**
     * Build the payload to push to WordPress `/client-notifications`.
     *
     * @return array{
     *     report_recipients: list<string>,
     *     report_frequency: string,
     *     report_enabled: bool,
     *     report_last_sent_at: ?string,
     *     report_recipients_updated_at: string
     * }
     */
    public function resolvePayloadForSite(Site $site, ?ClientReportSchedule $schedule = null): array
    {
        $schedule ??= ClientReportSchedule::where('site_id', $site->id)->first();

        if ($schedule !== null) {
            return [
                'report_recipients' => $this->sanitizeEmails($schedule->recipients ?? []),
                'report_frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
                'report_enabled' => (bool) $schedule->is_enabled,
                'report_last_sent_at' => $schedule->last_sent_at?->toIso8601String(),
                'report_recipients_updated_at' => ($schedule->recipients_changed_at ?? $schedule->updated_at ?? now())->toIso8601String(),
            ];
        }

        $fallbackRecipients = [];
        if ($site->client) {
            $fallbackRecipients = $this->sanitizeEmails($site->client->allRecipients());
        } elseif (! empty($site->client_email)) {
            $fallbackRecipients = $this->sanitizeEmails([$site->client_email]);
        }

        // No schedule means no report goes out, whatever the care plan says,
        // so WordPress must not show reports as active. The client's
        // addresses are still offered as the recipients to start from.
        return [
            'report_recipients' => $fallbackRecipients,
            'report_frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'report_enabled' => false,
            'report_last_sent_at' => null,
            'report_recipients_updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Push the site's current report schedule settings to WordPress.
     * Best-effort: logs warnings on transport failure without throwing.
     */
    public function pushToSite(Site $site, ?ClientReportSchedule $schedule = null, bool $scheduleRemoved = false): bool
    {
        if (! $site->companion_installed || empty($site->companion_secret)) {
            return false;
        }

        $payload = $this->resolvePayloadForSite($site, $schedule);

        // A deleted schedule means no reports go out, so WordPress must not show "Active".
        if ($scheduleRemoved) {
            $payload['report_enabled'] = false;
        }

        try {
            $client = new ClockworkCompanionClient($site);
            $response = $client->pushClientNotifications($payload);

            // Merged into the snapshot as it is now, not as this Site was
            // loaded: a nightly refresh that landed since (the report run can
            // overlap it) mustn't be overwritten with an older one.
            $current = Site::query()->whereKey($site->id)->first(['id', 'companion_snapshot'])?->companion_snapshot;
            if (is_array($current)) {
                $snapshot = $current;
                $snapshot['client_notifications'] = array_merge(
                    is_array($snapshot['client_notifications'] ?? null) ? $snapshot['client_notifications'] : [],
                    is_array($response['client_notifications'] ?? null) ? $response['client_notifications'] : $payload,
                    ['report_recipients_updated_by' => 'control'],
                );
                $site->forceFill(['companion_snapshot' => $snapshot])->save();
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('client_reports.push_recipients_failed', [
                'site' => $site->domain,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Reconcile the `client_notifications` block from a freshly pulled
     * `/snapshot` payload into `ClientReportSchedule` (or push Control's
     * schedule down to WordPress if WordPress hasn't been initialized yet).
     *
     * @param  array<string, mixed>  $snapshotPayload
     */
    public function reconcileFromSnapshot(Site $site, array $snapshotPayload): void
    {
        $cn = $snapshotPayload['client_notifications'] ?? null;
        if (! is_array($cn) || ! array_key_exists('report_recipients', $cn)) {
            return;
        }

        $wpRecipients = array_slice(
            $this->sanitizeEmails($cn['report_recipients'] ?? []),
            0,
            self::MAX_WP_RECIPIENTS,
        );
        // Reports are monthly. The plugins still offer "weekly"; it is taken
        // as monthly, said so in the sync's log entry, and WordPress is told.
        $weeklyRequested = ($cn['report_frequency'] ?? null) === ClientReportSchedule::FREQUENCY_WEEKLY;
        $wpFrequency = ClientReportSchedule::FREQUENCY_MONTHLY;
        $wpEnabled = array_key_exists('report_enabled', $cn) ? (bool) $cn['report_enabled'] : true;
        // WordPress may pause a schedule but can't enable one for a site without an active care plan.
        $wpEnabled = $wpEnabled && $site->isCarePlanActive();
        $updatedBy = $cn['report_recipients_updated_by'] ?? null;
        $updatedAtRaw = is_string($cn['report_recipients_updated_at'] ?? null) && $cn['report_recipients_updated_at'] !== ''
            ? $cn['report_recipients_updated_at']
            : null;

        $schedule = ClientReportSchedule::where('site_id', $site->id)->first();

        // Case 1: WordPress administrator saved changes in WP Admin
        if ($updatedBy === 'wp_admin') {
            $wpUpdatedAt = null;
            if ($updatedAtRaw !== null) {
                try {
                    $parsed = Carbon::parse($updatedAtRaw);
                    // A stamp from the future cannot be trusted to order
                    // edits. Clamping it to now() still made it newer than
                    // anything in Control, so a site with a fast clock (or
                    // one sending a far-future stamp on purpose) overwrote
                    // Control's recipients on every sync. Treat it as no
                    // timestamp at all: Control's side stands.
                    if ($parsed->gt(now()->addMinutes(5))) {
                        Log::warning('client_reports.recipient_sync.future_timestamp', [
                            'site_id' => $site->id,
                            'reported_at' => $updatedAtRaw,
                        ]);
                    } else {
                        $wpUpdatedAt = $parsed;
                    }
                } catch (Throwable) {
                    $wpUpdatedAt = null;
                }
            }

            if ($schedule === null) {
                if ($wpRecipients === [] && $wpEnabled) {
                    return;
                }

                $defaultTemplate = ClientReportTemplate::query()
                    ->orderByDesc('is_default')
                    ->orderBy('name')
                    ->first();

                $schedule = ClientReportSchedule::create([
                    'site_id' => $site->id,
                    'template_id' => $defaultTemplate?->id,
                    'frequency' => $wpFrequency,
                    'delivery_mode' => $wpRecipients !== []
                        ? ClientReportSchedule::MODE_AUTO
                        : ClientReportSchedule::MODE_DRAFT,
                    'recipients' => $wpRecipients,
                    'is_enabled' => $wpEnabled,
                    'next_run_at' => (new ClientReportSchedule(['frequency' => $wpFrequency]))->computeNextRun(),
                ]);

                $this->logWpSync($site, [], $wpRecipients, $wpFrequency, $schedule->is_enabled, $weeklyRequested);
                if ($this->wordpressDiffers($schedule, $cn)) {
                    $this->pushToSite($site, $schedule);
                }

                return;
            }

            // Compared against when these settings last really changed in
            // Control — not updated_at, which every report run and send
            // bumps. With updated_at, a client who removed a recipient the
            // day before the monthly run had the old list pushed back.
            $controlChangedAt = $schedule->recipients_changed_at;
            $isNewer = $wpUpdatedAt !== null
                && ($controlChangedAt === null || $wpUpdatedAt->gt($controlChangedAt));

            // Every plugin version stamps a wp-admin save with the time, so
            // a wp-admin edit without a usable stamp (missing, garbled, or
            // from a clock running ahead) can't be ordered against Control's.
            // Pushing Control's list would silently undo what the client
            // may have just changed, and keeping Control's would send to a
            // list the client may have just edited: hold for a person.
            if ($wpUpdatedAt === null && $this->recipientsOrEnabledDiffer($schedule, $wpRecipients, $wpEnabled)) {
                Log::warning('client_reports.recipient_sync.unordered_wp_edit', [
                    'site_id' => $site->id,
                    'reported_at' => $updatedAtRaw,
                ]);
                app(UnsentReportRecipients::class)->flagSchedule($schedule, ClientReportSchedule::REVIEW_WORDPRESS_DIFFERS);

                return;
            }

            if (! $isNewer) {
                // Control is newer. If WordPress still shows older values (e.g. an
                // earlier push failed), push Control's state down again.
                if ($this->wordpressDiffers($schedule, $cn)) {
                    $this->pushToSite($site, $schedule);
                }

                return;
            }

            $currentRecipients = $this->sanitizeEmails($schedule->recipients ?? []);
            $recipientsChanged = $currentRecipients !== $wpRecipients;
            $frequencyChanged = $schedule->frequency !== $wpFrequency;
            $enabledChanged = (bool) $schedule->is_enabled !== $wpEnabled;

            if ($recipientsChanged || $frequencyChanged || $enabledChanged) {
                $updates = [
                    'recipients' => $wpRecipients,
                    'frequency' => $wpFrequency,
                    'is_enabled' => $wpEnabled,
                ];

                if ($frequencyChanged) {
                    $updates['next_run_at'] = (new ClientReportSchedule(['frequency' => $wpFrequency]))->computeNextRun();
                }

                if ($wpRecipients === [] && $schedule->delivery_mode === ClientReportSchedule::MODE_AUTO) {
                    $updates['delivery_mode'] = ClientReportSchedule::MODE_DRAFT;
                }

                $schedule->fill($updates);
                $schedule->save();

                $this->logWpSync($site, $currentRecipients, $wpRecipients, $wpFrequency, $wpEnabled, $weeklyRequested);
            }

            // Echo back anything we clamped (recipient cap, care-plan gate,
            // weekly taken as monthly) so WordPress shows the truth.
            if ($this->wordpressDiffers($schedule, $cn)) {
                $this->pushToSite($site, $schedule);
            }

            return;
        }

        // Case 2: WordPress has never been initialized with recipients yet,
        // and Control has a schedule (or client recipients to offer, pushed
        // as not active, since without a schedule nothing sends).
        if ($updatedAtRaw === null && $wpRecipients === []) {
            $resolved = $this->resolvePayloadForSite($site, $schedule);
            if ($schedule !== null || ! empty($resolved['report_recipients'])) {
                $this->pushToSite($site, $schedule);
            }

            return;
        }

        // Case 3: WordPress shows reports as active, set by Control (an
        // earlier push that took a care plan for a schedule), but Control
        // has no schedule, so nothing sends: tell WordPress so.
        if ($schedule === null && ($cn['report_enabled'] ?? false) === true) {
            $this->pushToSite($site);
        }
    }

    /**
     * Whether WordPress's recipients or on/off state differ from Control's
     * (frequency is always monthly, so it isn't a disagreement worth a hold).
     *
     * @param  list<string>  $wpRecipients
     */
    private function recipientsOrEnabledDiffer(ClientReportSchedule $schedule, array $wpRecipients, bool $wpEnabled): bool
    {
        $control = $this->sanitizeEmails($schedule->recipients ?? []);
        $wp = $wpRecipients;
        sort($control);
        sort($wp);

        return $control !== $wp || (bool) $schedule->is_enabled !== $wpEnabled;
    }

    /**
     * Whether the WordPress-reported settings differ from the Control schedule.
     *
     * @param  array<string, mixed>  $cn
     */
    private function wordpressDiffers(ClientReportSchedule $schedule, array $cn): bool
    {
        $wpFrequency = in_array($cn['report_frequency'] ?? 'monthly', ['weekly', 'monthly'], true)
            ? (string) $cn['report_frequency']
            : ClientReportSchedule::FREQUENCY_MONTHLY;

        return $this->sanitizeEmails($cn['report_recipients'] ?? []) !== $this->sanitizeEmails($schedule->recipients ?? [])
            || $wpFrequency !== $schedule->frequency
            || (array_key_exists('report_enabled', $cn) ? (bool) $cn['report_enabled'] : true) !== (bool) $schedule->is_enabled;
    }

    /**
     * @return list<string>
     */
    public function sanitizeEmails(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $item) {
            $email = strtolower(trim((string) $item));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && ! in_array($email, $clean, true)) {
                $clean[] = $email;
            }
        }

        return $clean;
    }

    /**
     * @param  list<string>  $previous
     * @param  list<string>  $current
     */
    private function logWpSync(Site $site, array $previous, array $current, string $frequency, bool $enabled, bool $weeklyRequested = false): void
    {
        try {
            app(ActionLogger::class)->record(
                actionType: 'client_report_recipients_synced',
                summary: sprintf(
                    'Synced Care Plan report settings from WordPress on %s (%s, %s: %s)%s',
                    $site->domain,
                    $enabled ? 'enabled' : 'paused',
                    $frequency,
                    $current !== [] ? implode(', ', $current) : 'no recipients',
                    $weeklyRequested ? '. WordPress asked for weekly reports; reports are monthly, so it was set to monthly.' : '',
                ),
                site: $site,
                target: 'client-notifications',
                details: [
                    'previous_recipients' => $previous,
                    'recipients' => $current,
                    'frequency' => $frequency,
                    'is_enabled' => $enabled,
                    'weekly_requested' => $weeklyRequested,
                    'source' => 'wp_admin',
                ],
            );
        } catch (Throwable) {
            // Non-fatal
        }
    }
}
