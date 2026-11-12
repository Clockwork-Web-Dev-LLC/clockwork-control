<?php

namespace Modules\ClientSlack;

use App\Models\BlockedIp;
use App\Models\PluginUpdateJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteSecurityScan;
use App\Services\Chat\ChatNotifier;
use App\Support\SsrfGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\AiRemedy\Models\AiRemedyRun;
use Modules\Core\Support\SecretUrlRedactor;

/**
 * Sends plain-English alerts to a per-site Slack webhook configured by the
 * client in their WP admin (Companion → Notifications page).
 *
 * Only fires for events the client cares about: form failures and site-down.
 * All Clockwork-internal events (IP blocks, SSL, plugin updates, etc.) are
 * silently skipped. Messages contain no internal fields — just what broke
 * and where to get help.
 *
 * The webhook URL is read from the site's companion_snapshot JSON so no
 * separate column or migration is required.
 */
class ClientSlackNotifier implements ChatNotifier
{
    public function send(string $text, array $attachments = []): bool
    {
        return false;
    }

    public function ipBlocked(BlockedIp $blocked): bool
    {
        return false;
    }

    public function sslStateChanged(Site $site, string $from, string $to): bool
    {
        return false;
    }

    public function domainExpirationStateChanged(Site $site, string $from, string $to): bool
    {
        return false;
    }

    public function seoIndexabilityBlocked(Site $site, string $reason, string $snippet): bool
    {
        return false;
    }

    public function seoIndexabilityRecovered(Site $site): bool
    {
        return false;
    }

    public function pluginUpdateFailed(Site $site, PluginUpdateJob $job): bool
    {
        return false;
    }

    public function pluginUpdateAutoIgnored(Site $site, PluginUpdateJob $job, int $failures): bool
    {
        return false;
    }

    public function companionUnreachable(Site $site, string $reason): bool
    {
        return false;
    }

    public function companionReachable(Site $site, ?int $stuckForSeconds = null): bool
    {
        return false;
    }

    public function loginProtectionLost(Site $site, string $reason): bool
    {
        return false;
    }

    public function loginProtectionRestored(Site $site, string $reason, ?int $lostForSeconds = null): bool
    {
        return false;
    }

    public function backupRelayStale(int $daysSinceLastRun, ?Carbon $lastRunAt = null): bool
    {
        return false;
    }

    public function backupRelayRecovered(): bool
    {
        return false;
    }

    public function serverUpdateFailed(Server $server, string $reason): bool
    {
        return false;
    }

    public function queueWorkerRestartFailed(string $reason): bool
    {
        return false;
    }

    public function schedulerStale(?int $ageSeconds = null, ?Carbon $lastRunAt = null): bool
    {
        return false;
    }

    public function schedulerRecovered(): bool
    {
        return false;
    }

    public function malwareFindingDetected(Site $site, SiteSecurityScan $scan): bool
    {
        return false;
    }

    public function phpInUploadsDetected(Site $site, SiteSecurityScan $scan, array $paths): bool
    {
        return false;
    }

    public function siteEnteredMaintenance(Site $site, ?int $statusCode, ?string $reason, ?string $retryAfter = null): bool
    {
        return false;
    }

    public function siteExitedMaintenance(Site $site, ?int $maintenanceSec): bool
    {
        return false;
    }

    public function uptimeProbeBlocked(Site $site, int $blockedSec, ?int $statusCode, ?string $retryAfter = null): bool
    {
        return false;
    }

    public function contactFormTestFailed(Site $site, string $reason, int $streak, ?string $formId = null): bool
    {
        $webhook = $this->webhookUrl($site);
        if ($webhook === '') {
            return false;
        }

        $title = sprintf('Your contact form on %s has stopped working.', $site->domain);

        return $this->post($webhook, $title, [
            [
                'fallback' => $title,
                'color' => '#cc3333',
                'title' => $title,
                'text' => sprintf(
                    "A test submission failed and your visitors may not be able to reach you.\n\nPlease contact %s to get it fixed: %s",
                    config('clockwork.operator.name'),
                    config('clockwork.operator.support_url')
                ),
            ],
        ]);
    }

    public function contactFormTestRecovered(Site $site, ?string $formId = null): bool
    {
        $webhook = $this->webhookUrl($site);
        if ($webhook === '') {
            return false;
        }

        $title = sprintf('Your contact form on %s is working again.', $site->domain);

        return $this->post($webhook, $title, [
            [
                'fallback' => $title,
                'color' => '#33aa33',
                'title' => $title,
                'text' => 'The form test is now passing. No further action needed.',
            ],
        ]);
    }

    public function siteWentDown(Site $site, ?int $statusCode, ?string $error, bool $likelyWafBlock = false, ?array $diagnosis = null): bool
    {
        $webhook = $this->webhookUrl($site);
        if ($webhook === '') {
            return false;
        }

        $title = sprintf('Your website %s is currently unreachable.', $site->domain);

        return $this->post($webhook, $title, [
            [
                'fallback' => $title,
                'color' => '#cc3333',
                'title' => $title,
                'text' => sprintf(
                    "Visitors are unable to access your site right now.\n\nPlease contact %s for assistance: %s",
                    config('clockwork.operator.name'),
                    config('clockwork.operator.support_url')
                ),
            ],
        ]);
    }

    public function siteWentUp(Site $site, ?int $downtimeSec): bool
    {
        $webhook = $this->webhookUrl($site);
        if ($webhook === '') {
            return false;
        }

        $title = sprintf('Your website %s is back online.', $site->domain);

        return $this->post($webhook, $title, [
            [
                'fallback' => $title,
                'color' => '#33aa33',
                'title' => $title,
                'text' => 'The site is responding normally again. No further action needed.',
            ],
        ]);
    }

    public function serverWentRed(Server $server, ?float $cpuPct = null, ?string $reason = null): bool
    {
        return false;
    }

    public function serverRecovered(Server $server): bool
    {
        return false;
    }

    public function aiRemedyExecuted(AiRemedyRun $run): bool
    {
        return false;
    }

    public function aiRemedyTriaged(AiRemedyRun $run): bool
    {
        return false;
    }

    public function emailAuthDegraded(string $domain, array $findings, ?string $previousStatus = null): bool
    {
        return false;
    }

    private function webhookUrl(Site $site): string
    {
        $snapshot = $site->companion_snapshot;
        if (! is_array($snapshot)) {
            return '';
        }

        $url = trim((string) ($snapshot['client_notifications']['slack_webhook_url'] ?? ''));

        if ($url === '') {
            return '';
        }

        // Slack's documented webhook shapes: classic incoming webhooks
        // (/services/...), Workflow Builder webhooks (/workflows/...) and
        // workflow triggers (/triggers/...), on hooks.slack.com or the
        // GovSlack host. Anything else is refused, and said so in the log —
        // the client otherwise just never hears from us.
        if (preg_match('#^https://hooks\.slack(?:-gov)?\.com/(?:services|workflows|triggers)/[A-Za-z0-9/_-]+$#', $url) === 1) {
            return $url;
        }

        Log::warning('ClientSlackNotifier webhook URL rejected', [
            'site_id' => $site->id,
            'host' => parse_url($url, PHP_URL_HOST) ?: 'unparseable',
        ]);

        return '';
    }

    private function post(string $webhook, string $text, array $attachments): bool
    {
        try {
            SsrfGuard::assertPublic($webhook);
            $response = Http::timeout(10)
                ->withoutRedirecting()
                ->post($webhook, [
                    'text' => $text,
                    'attachments' => $attachments,
                ]);
        } catch (\Throwable $e) {
            Log::error('ClientSlackNotifier POST failed', ['exception' => SecretUrlRedactor::redact($e->getMessage(), $webhook)]);

            return false;
        }

        if ($response->failed()) {
            Log::warning('ClientSlackNotifier webhook returned non-2xx', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        }

        return true;
    }
}
