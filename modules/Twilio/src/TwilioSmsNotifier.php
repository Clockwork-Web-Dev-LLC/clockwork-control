<?php

namespace Modules\Twilio;

use App\Mail\SiteDownClientMail;
use App\Mail\SiteUpClientMail;
use App\Models\NotificationLog;
use App\Models\NotificationRecipient;
use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use App\Services\Twilio\OnCallResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Contracts\SmsNotifier;
use Throwable;

/**
 * High-level SMS dispatcher for site-down / site-up alerts on care-plan
 * sites. Implements the modular SmsNotifier contract so the core app
 * resolves this via the container without knowing Twilio exists.
 *
 * Behavior:
 *   - Care-plan-only filter at the entry point. Non-care-plan sites
 *     skip SMS (chat notifications still fire from the existing path).
 *   - Resolves on-call recipients via OnCallResolver — every recipient
 *     where enabled=true and no off-window currently matches.
 *   - Sends an SMS to each on-call recipient via Twilio.
 *   - If zero recipients are on-call, falls back to email
 *     (clockwork.alerts.email) AND a chat @channel "no on-call
 *     available" warning so the alert is never silently dropped.
 *   - Records each attempt in notification_log for audit.
 */
class TwilioSmsNotifier implements SmsNotifier
{
    public function __construct(
        protected TwilioClient $twilio,
        protected OnCallResolver $resolver,
        protected ChatNotifier $mattermost,
    ) {}

    public function isConfigured(): bool
    {
        return $this->twilio->isConfigured();
    }

    public function fromNumber(): string
    {
        return $this->twilio->fromNumber();
    }

    public function siteWentDown(Site $site, ?int $statusCode, ?string $error): bool
    {
        $teamSent = false;
        if ($site->care_plan_enabled) {
            $body = $this->formatDownBody($site, $statusCode, $error);
            $teamSent = $this->dispatch($site, NotificationLog::EVENT_SITE_DOWN, $body);
        }

        $clientSent = $this->dispatchClients($site, NotificationLog::EVENT_SITE_DOWN, $statusCode, $error);

        return $teamSent || $clientSent;
    }

    public function siteWentUp(Site $site, ?int $downtimeSec): bool
    {
        $teamSent = false;
        if ($site->care_plan_enabled) {
            $body = $this->formatUpBody($site, $downtimeSec);
            $teamSent = $this->dispatch($site, NotificationLog::EVENT_SITE_UP, $body, $downtimeSec);
        }

        $clientSent = $this->dispatchClients($site, NotificationLog::EVENT_SITE_UP, $downtimeSec);

        return $teamSent || $clientSent;
    }

    /**
     * Dispatch notifications to active client recipients explicitly subscribed to this site.
     */
    protected function dispatchClients(Site $site, string $event, ?int $statusCodeOrDowntime, ?string $error = null): bool
    {
        $clientRecipients = $this->resolver->clientRecipientsForSite($site);

        if ($clientRecipients->isEmpty()) {
            return false;
        }

        // Clients get their own breaker: a monitoring fault or a shared
        // outage that marks many sites down at once must not text and email
        // every client on the fleet. Recoveries follow the down alert — a
        // client who was never told "down" is not told "back online".
        $downtimeSec = $event === NotificationLog::EVENT_SITE_DOWN ? null : $statusCodeOrDowntime;
        if ($this->audienceSuppressed($site, $event, NotificationRecipient::TYPE_CLIENT, $downtimeSec)) {
            if ($event === NotificationLog::EVENT_SITE_DOWN) {
                $this->logAttempt(null, $site, self::EVENT_CLIENT_ALERT_SUPPRESSED, $this->formatClientDownBody($site), true, null, null);
                $this->announceClientStorm($site);
            }

            return false;
        }

        $anySuccess = false;

        foreach ($clientRecipients as $recipient) {
            // SMS channel
            if ($recipient->notify_sms && ! empty($recipient->phone) && $this->twilio->isConfigured()) {
                $clientSmsBody = $event === NotificationLog::EVENT_SITE_DOWN
                    ? $this->formatClientDownBody($site)
                    : $this->formatClientUpBody($site, $statusCodeOrDowntime);

                try {
                    $result = $this->twilio->sms($recipient->phone, $clientSmsBody);
                    $this->logAttempt($recipient, $site, $event, $clientSmsBody, true, null, $result['sid'] ?? null);
                    $anySuccess = true;
                } catch (Throwable $e) {
                    $this->logAttempt($recipient, $site, $event, $clientSmsBody, false, $e->getMessage(), null);
                    Log::warning('sms.client_send_failed', [
                        'recipient_id' => $recipient->id,
                        'site_id' => $site->id,
                        'event' => $event,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Email channel
            $email = $recipient->resolvedEmail();
            if ($recipient->notify_email && ! empty($email)) {
                try {
                    if ($event === NotificationLog::EVENT_SITE_DOWN) {
                        Mail::to($email)->send(new SiteDownClientMail($site, Carbon::now()));
                    } else {
                        Mail::to($email)->send(new SiteUpClientMail($site, $statusCodeOrDowntime, Carbon::now()));
                    }
                    $this->logAttempt($recipient, $site, $event.'_email', "Email alert sent to {$email}", true, null, null, $email);
                    $anySuccess = true;
                } catch (Throwable $e) {
                    $this->logAttempt($recipient, $site, $event.'_email', "Email alert to {$email} failed", false, $e->getMessage(), null, $email);
                    Log::warning('email.client_send_failed', [
                        'recipient_id' => $recipient->id,
                        'site_id' => $site->id,
                        'email' => $email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $anySuccess;
    }

    public function formatClientDownBody(Site $site): string
    {
        $line = "Clockwork Alert: https://{$site->domain} is temporarily unreachable. Our team has been notified and is investigating.";

        return mb_strimwidth($line, 0, 320, '…');
    }

    public function formatClientUpBody(Site $site, ?int $downtimeSec): string
    {
        $duration = $downtimeSec !== null ? ' after '.$this->humanize($downtimeSec) : '';
        $line = "Clockwork Notice: https://{$site->domain} is back online{$duration}.";

        return mb_strimwidth($line, 0, 320, '…');
    }

    /**
     * Send a one-off test SMS to a specific recipient. Returns true on
     * success. Used by the "Test SMS" button on /settings/notifications.
     */
    public function test(NotificationRecipient $recipient, string $body = 'Clockwork test message — your phone is configured correctly.'): bool
    {
        try {
            $result = $this->twilio->sms($recipient->phone, $body);
            $this->logAttempt($recipient, null, NotificationLog::EVENT_TEST, $body, true, null, $result['sid'] ?? null);

            return true;
        } catch (Throwable $e) {
            $this->logAttempt($recipient, null, NotificationLog::EVENT_TEST, $body, false, $e->getMessage(), null);

            return false;
        }
    }

    /**
     * Default number of OTHER sites that must have been alerted "down" inside
     * the window before the storm breaker pauses further alerts. The breaker
     * counts incidents (distinct sites), not messages: one ordinary outage
     * produces several messages (each on-call recipient, down and up) and
     * must never be enough to silence the page for the next site.
     *
     * Overridable via clockwork.twilio.storm_site_threshold (on-call path)
     * and clockwork.twilio.client_storm_site_threshold (client path).
     */
    public const SMS_STORM_THRESHOLD = 4;

    public const SMS_STORM_WINDOW_MINUTES = 10;

    /** Slack added when matching a recovery to the alerts of its own outage. */
    public const OUTAGE_LOOKBACK_MARGIN_MINUTES = 10;

    /** One row per on-call page withheld by the storm breaker. */
    public const EVENT_TEAM_PAGE_SUPPRESSED = 'sms_storm_suppressed';

    /** Once per window: operators were told client alerts are paused. */
    public const EVENT_CLIENT_STORM_PAUSED = 'client_storm_paused';

    /** One row per client "down" alert withheld by the client breaker. */
    public const EVENT_CLIENT_ALERT_SUPPRESSED = 'client_storm_suppressed';

    /**
     * Common dispatch path for site_down and site_up events. Returns
     * true if AT LEAST ONE recipient was successfully texted; false
     * if every channel (SMS, email, chat) failed.
     */
    protected function dispatch(Site $site, string $event, string $body, ?int $downtimeSec = null): bool
    {
        if (! $this->twilio->isConfigured()) {
            // SMS path not enabled. Don't fall through to email — chat
            // is already firing from UptimeStateUpdater's existing path, and
            // this method is purely additive.
            return false;
        }

        // Storm circuit-breaker: once enough different sites have paged
        // on-call inside the window, further sites are not texted. The page
        // is never dropped silently — on-call gets one summary SMS and a chat
        // warning per window, and every withheld page goes to the alerts
        // mailbox instead.
        if ($this->audienceSuppressed($site, $event, NotificationRecipient::TYPE_TEAM, $downtimeSec)) {
            if ($event === NotificationLog::EVENT_SITE_DOWN) {
                $this->logAttempt(null, $site, self::EVENT_TEAM_PAGE_SUPPRESSED, $body, true, null, null);
                $this->announceTeamStorm($site);
            }
            $this->emailAlertsMailbox($site, $body, '[Clockwork SMS paused] '.$event.' — '.$site->domain);

            return false;
        }

        $onCall = $this->resolver->activeAt(Carbon::now());

        if ($onCall->isEmpty()) {
            $this->fallback($site, $event, $body);

            return false;
        }

        $anySuccess = false;
        foreach ($onCall as $recipient) {
            try {
                $result = $this->twilio->sms($recipient->phone, $body);
                $this->logAttempt($recipient, $site, $event, $body, true, null, $result['sid'] ?? null);
                $anySuccess = true;
            } catch (Throwable $e) {
                $this->logAttempt($recipient, $site, $event, $body, false, $e->getMessage(), null);
                Log::warning('sms.send_failed', [
                    'recipient_id' => $recipient->id,
                    'site_id' => $site->id,
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // If every recipient errored (e.g. all numbers invalid, account
        // suspended), fall through to email so the alert isn't lost.
        if (! $anySuccess) {
            $this->fallback($site, $event, $body);
        }

        return $anySuccess;
    }

    /**
     * Email + chat fallback when SMS can't reach anyone — either
     * because no recipient is on-call right now, or because every send
     * failed. Records both as separate notification_log rows so the
     * audit trail captures the chain of attempts.
     */
    protected function fallback(Site $site, string $event, string $body): void
    {
        $email = $this->emailAlertsMailbox($site, $body, '[Clockwork on-call fallback] '.$event.' — '.$site->domain);

        try {
            $this->mattermost->send(
                "🔕 No on-call SMS recipient available for site_event=`{$event}` on **{$site->domain}**. "
                .($email !== '' ? "Email fallback sent to `{$email}`." : 'No email fallback configured.')
            );
            $this->logAttempt(null, $site, NotificationLog::EVENT_ALL_OFF_WARNING, $body, true, null, null);
        } catch (Throwable $e) {
            $this->logAttempt(null, $site, NotificationLog::EVENT_ALL_OFF_WARNING, $body, false, $e->getMessage(), null);
        }
    }

    /**
     * Send $body to the operator alerts mailbox (clockwork.alerts.email) and
     * record the attempt. Returns the address used, or '' when none is
     * configured.
     */
    protected function emailAlertsMailbox(Site $site, string $body, string $subject): string
    {
        $email = (string) config('clockwork.alerts.email');
        if ($email === '') {
            return '';
        }

        try {
            Mail::raw($body, function ($m) use ($email, $subject) {
                $m->to($email);
                $m->subject($subject);
            });
            $this->logAttempt(null, $site, NotificationLog::EVENT_FALLBACK_EMAIL, $body, true, null, null, $email);
        } catch (Throwable $e) {
            $this->logAttempt(null, $site, NotificationLog::EVENT_FALLBACK_EMAIL, $body, false, $e->getMessage(), null, $email);
            Log::error('sms.fallback_email_failed', ['error' => $e->getMessage()]);
        }

        return $email;
    }

    /**
     * Whether the storm breaker withholds this alert from the given audience
     * ('team' = on-call SMS, 'client' = client SMS + email).
     *
     * - site_down: withheld when at least the threshold number of OTHER
     *   sites were already alerted "down" to that audience inside the
     *   window. The site itself is excluded so a flapping site, or the
     *   several messages one outage produces, can never trip the breaker.
     * - site_up: follows the down alert. Withheld only when the "down" for
     *   this same outage was itself withheld, so a recovery is always
     *   delivered to people who were told about the outage, and never to
     *   people who were not. With an unknown downtime the recovery is sent.
     */
    protected function audienceSuppressed(Site $site, string $event, string $audience, ?int $downtimeSec = null): bool
    {
        $suppressedEvent = $audience === NotificationRecipient::TYPE_TEAM
            ? self::EVENT_TEAM_PAGE_SUPPRESSED
            : self::EVENT_CLIENT_ALERT_SUPPRESSED;

        if ($event !== NotificationLog::EVENT_SITE_DOWN) {
            if ($downtimeSec === null) {
                return false;
            }

            // Only rows from this outage count; the margin covers the gap
            // between the outage starting and its alert being written.
            $outageStart = now()->subSeconds(max(0, $downtimeSec))->subMinutes(self::OUTAGE_LOOKBACK_MARGIN_MINUTES);

            $lastSuppressed = NotificationLog::where('site_id', $site->id)
                ->where('event', $suppressedEvent)
                ->where('sent_at', '>=', $outageStart)
                ->max('id');
            if ($lastSuppressed === null) {
                return false;
            }
            $lastDelivered = $this->deliveredDownAlerts($audience)
                ->where('site_id', $site->id)
                ->max('id');

            return $lastDelivered === null || $lastSuppressed > $lastDelivered;
        }

        $otherSites = $this->deliveredDownAlerts($audience)
            ->where('site_id', '!=', $site->id)
            ->where('sent_at', '>=', now()->subMinutes($this->stormWindowMinutes()))
            ->distinct()
            ->count('site_id');

        return $otherSites >= $this->stormSiteThreshold($audience);
    }

    /**
     * Successful "site down" alerts delivered to one audience. Client email
     * alerts are logged as "site_down_email" and count for the client
     * audience; team recipients only ever receive SMS.
     *
     * @return Builder<NotificationLog>
     */
    protected function deliveredDownAlerts(string $audience): Builder
    {
        $events = $audience === NotificationRecipient::TYPE_TEAM
            ? [NotificationLog::EVENT_SITE_DOWN]
            : [NotificationLog::EVENT_SITE_DOWN, NotificationLog::EVENT_SITE_DOWN.'_email'];

        return NotificationLog::query()
            ->where('ok', true)
            ->whereIn('event', $events)
            ->whereNotNull('site_id')
            ->whereHas('recipient', fn (Builder $q) => $q->where('type', $audience));
    }

    protected function stormWindowMinutes(): int
    {
        return max(1, (int) config('clockwork.twilio.storm_window_minutes', self::SMS_STORM_WINDOW_MINUTES));
    }

    protected function stormSiteThreshold(string $audience): int
    {
        $key = $audience === NotificationRecipient::TYPE_TEAM
            ? 'clockwork.twilio.storm_site_threshold'
            : 'clockwork.twilio.client_storm_site_threshold';

        return max(1, (int) config($key, self::SMS_STORM_THRESHOLD));
    }

    /**
     * Tell on-call, once per storm window, that SMS paging is paused: one
     * summary SMS to everyone on-call (so the pause itself is never silent)
     * plus a chat warning. Individual withheld pages go to the alerts
     * mailbox from dispatch().
     */
    protected function announceTeamStorm(Site $site): void
    {
        $window = $this->stormWindowMinutes();

        $alreadyWarned = NotificationLog::where('event', NotificationLog::EVENT_SMS_STORM_PAUSED)
            ->where('sent_at', '>=', now()->subMinutes($window))
            ->exists();
        if ($alreadyWarned) {
            return;
        }

        $threshold = $this->stormSiteThreshold(NotificationRecipient::TYPE_TEAM);
        $summary = "Clockwork: {$threshold}+ sites went down within {$window} min. "
            .'SMS paging is paused for further sites until it calms down — check chat, email and /issues.';

        // Written first so concurrent probes don't each announce the storm.
        $this->logAttempt(null, $site, NotificationLog::EVENT_SMS_STORM_PAUSED, $summary, true, null, null);

        foreach ($this->resolver->activeAt(Carbon::now()) as $recipient) {
            try {
                $result = $this->twilio->sms($recipient->phone, $summary);
                $this->logAttempt($recipient, $site, NotificationLog::EVENT_SMS_STORM_PAUSED, $summary, true, null, $result['sid'] ?? null);
            } catch (Throwable $e) {
                $this->logAttempt($recipient, $site, NotificationLog::EVENT_SMS_STORM_PAUSED, $summary, false, $e->getMessage(), null);
                Log::warning('sms.storm_summary_failed', ['recipient_id' => $recipient->id, 'error' => $e->getMessage()]);
            }
        }

        try {
            $this->mattermost->send(
                "⚠️ SMS storm detected: {$threshold} or more sites went down in the last "
                .$window.' minutes. Pausing SMS pages for further sites to prevent flooding. '
                .'A mass-outage or DNS failure may be in progress — check /issues. '
                .'SMS will resume automatically once the storm window passes.'
            );
        } catch (Throwable $e) {
            Log::warning('sms.storm_mattermost_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Tell operators, once per storm window, that client down-alerts are
     * being withheld so someone can decide whether clients need a manual
     * update.
     */
    protected function announceClientStorm(Site $site): void
    {
        $window = $this->stormWindowMinutes();

        $alreadyWarned = NotificationLog::where('event', self::EVENT_CLIENT_STORM_PAUSED)
            ->where('sent_at', '>=', now()->subMinutes($window))
            ->exists();
        if ($alreadyWarned) {
            return;
        }

        $threshold = $this->stormSiteThreshold(NotificationRecipient::TYPE_CLIENT);
        $message = "⚠️ Client down-alerts paused: {$threshold} or more sites with client subscribers went down in the last "
            .$window.' minutes. Further client SMS/email alerts are withheld until the window passes, '
            .'so a fleet-wide or false outage does not message every client. Check /issues and contact clients manually if needed.';

        $this->logAttempt(null, $site, self::EVENT_CLIENT_STORM_PAUSED, $message, true, null, null);

        try {
            $this->mattermost->send($message);
        } catch (Throwable $e) {
            Log::warning('sms.client_storm_chat_failed', ['error' => $e->getMessage()]);
        }

        $this->emailAlertsMailbox($site, $message, '[Clockwork] Client down-alerts paused');
    }

    protected function formatDownBody(Site $site, ?int $statusCode, ?string $error): string
    {
        $tail = $statusCode ? " (HTTP {$statusCode})" : ($error ? " — {$error}" : '');
        // Use the full https:// URL so the SMS client auto-linkifies the
        // domain. Bare domains don't reliably tap-through on most clients.
        $line = "Clockwork: https://{$site->domain} is DOWN{$tail}.";

        // Cap at 320 chars — well within a 2-segment GSM-7 SMS.
        return mb_strimwidth($line, 0, 320, '…');
    }

    protected function formatUpBody(Site $site, ?int $downtimeSec): string
    {
        $duration = $downtimeSec !== null ? ' after '.$this->humanize($downtimeSec) : '';
        $line = "Clockwork: https://{$site->domain} recovered{$duration}.";

        return mb_strimwidth($line, 0, 320, '…');
    }

    protected function humanize(int $seconds): string
    {
        if ($seconds < 60) {
            return "{$seconds}s";
        }
        $minutes = (int) round($seconds / 60);
        if ($minutes < 60) {
            return "{$minutes}m";
        }
        $hours = (int) floor($minutes / 60);
        $remainder = $minutes % 60;

        return $remainder === 0 ? "{$hours}h" : "{$hours}h {$remainder}m";
    }

    protected function logAttempt(
        ?NotificationRecipient $recipient,
        ?Site $site,
        string $event,
        string $body,
        bool $ok,
        ?string $error,
        ?string $sid,
        ?string $phoneOverride = null,
    ): void {
        try {
            NotificationLog::create([
                'recipient_id' => $recipient?->id,
                'site_id' => $site?->id,
                'event' => $event,
                // The column is 32 chars wide and also carries the address for
                // email rows; clip so a long address can't make the insert
                // fail and leave the alert out of the log the breakers read.
                'phone' => mb_substr((string) ($phoneOverride ?? $recipient?->phone), 0, 32) ?: null,
                'ok' => $ok,
                'error' => $error,
                'body' => $body,
                'twilio_sid' => $sid,
                'sent_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Logging failure mustn't break the notification path itself.
            Log::error('sms.log_write_failed', ['error' => $e->getMessage()]);
        }
    }
}
