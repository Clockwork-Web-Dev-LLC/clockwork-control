<?php

namespace App\Services\Companion;

use App\Models\Site;
use App\Support\SsrfGuard;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * HMAC-signed REST client for the Clockwork Companion mu-plugin.
 *
 * One instance per Site. Each call signs the request payload with the
 * site's stored companion_secret and posts to https://{domain}/wp-json/clockwork/v1/...
 *
 * Signature scheme MUST match src/Auth/HmacVerifier.php in the plugin repo:
 *   payload = METHOD + "\n" + "/wp-json/clockwork/v1<route>" + "\n" + ts + "\n" + body
 *   signature = hex hmac_sha256(payload, secret)
 * plus, when the request has query params, X-Clockwork-Signature-V2 over
 * the same payload with "?" + canonicalQuery() appended to the path.
 *
 * Replay window on the plugin side is 5 minutes — clock drift larger than
 * that will cause stale_timestamp 401s. (`time()` is fine.)
 */
class ClockworkCompanionClient
{
    public const ROUTE_NAMESPACE = 'clockwork/v1';

    public const RENEGADE_ROUTE_NAMESPACE = 'clockwork-renegade/v1';

    public function routeNamespace(): string
    {
        return ($this->site->companion_variant === 'renegade')
            ? self::RENEGADE_ROUTE_NAMESPACE
            : self::ROUTE_NAMESPACE;
    }

    /**
     * Identifies our HMAC-signed REST calls in nginx logs and gives operators
     * a single string to allowlist in Cloudflare WAF rules when a site's
     * default security posture (Bot Fight Mode, high Security Level, custom
     * tautological WAF rules — we've fixed three of those this week) starts
     * challenging the call. Pair with a Skip rule keyed on this UA or on the
     * `/wp-json/clockwork/v1/` URI prefix; either works.
     *
     * Deliberately no contact email — keeps the string short and avoids
     * publishing a personal address in every site's access log.
     */
    public const USER_AGENT = 'Clockwork-Web-Dev-Companion/1.0';

    public function __construct(
        protected Site $site,
        protected ?int $timeout = null,
    ) {
        if ($this->timeout === null) {
            // WP multisite REST endpoints cold-boot the entire network on every
            // request — observed 30-50s on a ~10-blog network with many plugins.
            // The default 30s timeout is too tight for short calls (SSO mint,
            // /snapshot, /action-log/append) on those sites. Long-running
            // operations (plugin/theme/core update) override per-call so
            // they're unaffected either way.
            $this->timeout = $site->is_multisite
                ? (int) config('clockwork.companion.timeout_multisite', 60)
                : (int) config('clockwork.companion.timeout', 30);
        }
    }

    /**
     * Whether calls to this site validate its TLS certificate: the fleet-wide
     * setting and the site's own switch must both be on.
     */
    public function verifiesTls(): bool
    {
        return (bool) config('clockwork.companion.verify_tls', true)
            && ($this->site->companion_tls_verify ?? true);
    }

    /**
     * Refuse a call whose response carries a credential when the connection
     * to the site is not authenticated. With certificate validation off,
     * anyone on the network path can answer in the site's place and read the
     * reply, so a rotated secret or an SSO login link would be handed to them.
     */
    private function assertAuthenticatedChannel(string $what): void
    {
        if ($this->verifiesTls()) {
            return;
        }

        throw new RuntimeException(
            "{$what} is unavailable for {$this->site->domain} while TLS certificate verification is turned off: "
            .'the response would travel over a connection that cannot be authenticated. '
            ."Fix the site's certificate chain and switch verification back on."
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return $this->getJson('/health');
    }

    /**
     * @return array<string, mixed>
     */
    public function detect(): array
    {
        return $this->getJson('/detect');
    }

    /**
     * Pull the local admin user's chosen form-test subscriptions. Companion
     * exposes the wp_options-backed list that the wp-admin Forms tab writes
     * to when the user flips a Monitor toggle. Used by
     * `clockwork:sync-companion-form-subscriptions` for reconciliation.
     *
     * @return array<string, mixed> { ok: bool, max: int, subscriptions: list<...> }
     */
    public function formSubscriptions(): array
    {
        return $this->getJson('/form-subscriptions');
    }

    /**
     * @return array<string, mixed>
     */
    public function testContactForm(string $plugin, string $formId, string $marker, string $mode = 'lab'): array
    {
        return $this->postJson('/test-contact-form', [
            'plugin' => $plugin,
            'form_id' => $formId,
            'marker' => $marker,
            'mode' => $mode,
        ]);
    }

    /**
     * Full Round-1 snapshot — single HMAC call returns plugins + admins +
     * wp_cron + comments_summary. Used by `clockwork:refresh-companion-snapshot`
     * to populate the per-site `companion_snapshot` cache.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return $this->getJson('/snapshot');
    }

    /**
     * Pull hourly CPU/memory rollups for the per-site capacity leaderboard.
     * `$since` is the inclusive lower bound — Clockwork tracks its last-pulled
     * bucket on `sites.resource_metrics_cursor_at` and re-pulls overlapping
     * windows safely (the Clockwork-side ingest is UPSERT).
     *
     * Requires Companion 1.17.0+ and the `resource-sampler` capability.
     *
     * Query params are signed separately via X-Clockwork-Signature-V2 —
     * see signedRequest().
     *
     * @return array<string, mixed> shape: { ok, version, now, rows: [{bucket_at, cpu_us_total, wall_us_total, mem_peak_max, requests}] }
     */
    public function resourceReport(?string $sinceIso = null, int $limit = 200): array
    {
        $query = ['limit' => $limit];
        if ($sinceIso !== null && $sinceIso !== '') {
            $query['since'] = $sinceIso;
        }

        return $this->getJson('/resource-report', $query);
    }

    /**
     * Flip the per-request resource sampler on or off remotely. Companion
     * stores the flag in wp_options; takes effect on the next request after
     * this POST completes.
     *
     * Requires Companion 1.17.1+ and the `resource-sampler-toggle` capability.
     *
     * @return array<string, mixed> shape: { ok, version, enabled }
     */
    public function setResourceSamplerEnabled(bool $enabled): array
    {
        return $this->postJson('/resource-sampler-config', ['enabled' => $enabled]);
    }

    /**
     * Push a backups report to the site's Companion. Stored in
     * wp_options['clockwork_companion_backups_report']; rendered by the
     * Backups admin page. Last-write-wins.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function pushBackupsReport(array $report): array
    {
        return $this->postJson('/backups-report', $report);
    }

    /**
     * Trigger a backup generation on the remote WordPress site.
     * When upload_url is provided (e.g. S3 presigned PUT URL with GLACIER_IR),
     * the Companion plugin streams the archive directly to S3 and cleans up
     * the temporary local archive.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createBackup(array $payload = []): array
    {
        return $this->postJson('/backup/create', $payload, [
            'timeout' => 300,
            'retries' => 0,
        ]);
    }

    /**
     * Stage an off-site archive restore on the site.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function stageBackupRestore(array $payload): array
    {
        return $this->postJson('/backup/restore/stage', $payload, [
            'timeout' => 55,
            'retries' => 0,
        ]);
    }

    /**
     * Poll live status of an in-flight or completed backup restore.
     * Uses GET so the HMAC signature is not consumed by the replay guard.
     *
     * @return array<string, mixed>
     */
    public function backupRestoreStatus(): array
    {
        return $this->getJson('/backup/restore/status');
    }

    /**
     * Apply a staged backup restore on the site. Companion cross-checks
     * archive_key against its staged state and 409s on mismatch, so a stale
     * staged restore can never be applied under the wrong archive.
     *
     * @return array<string, mixed>
     */
    public function applyBackupRestore(string $stagedId, ?string $archiveKey = null): array
    {
        $payload = ['staged_id' => $stagedId];
        if ($archiveKey !== null && $archiveKey !== '') {
            $payload['archive_key'] = $archiveKey;
        }

        return $this->postJson('/backup/restore/apply', $payload, [
            'timeout' => 55,
            'retries' => 0,
        ]);
    }

    /**
     * Push a 30-day traffic rollup to the site's Companion. Stored in
     * wp_options['clockwork_companion_traffic_report']; rendered by the
     * Traffic admin page (1.16.0+). Last-write-wins.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function pushTrafficReport(array $report): array
    {
        return $this->postJson('/traffic-report', $report);
    }

    /**
     * Push Pressable-only vulnerability alerts + Defensive Mode status.
     * Stored in wp_options['clockwork_companion_pressable_security_summary'];
     * rendered by the Security admin page (1.31.6+). Last-write-wins.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function pushSecuritySummaryReport(array $report): array
    {
        return $this->postJson('/security-summary-report', $report);
    }

    /**
     * Push white-label branding configuration to the site's Companion.
     * Stored in wp_options['clockwork_companion_branding']; used to dynamically
     * filter plugin header, company/author info, admin menu label/icon, support email, and custom logos.
     *
     * @param  array<string, mixed>  $branding
     * @return array<string, mixed>
     */
    public function pushBranding(array $branding): array
    {
        return $this->postJson('/branding', $branding);
    }

    /**
     * Branding currently active on the site (Companion/Renegade `GET /branding`).
     *
     * @return array<string, mixed>
     */
    public function branding(): array
    {
        $res = $this->getJson('/branding');

        return (array) ($res['branding'] ?? $res);
    }

    /**
     * Push active update exceptions to WordPress.
     * Stored in wp_options['clockwork_update_exceptions']; rendered in
     * wp-admin under Update coverage for manage_options users.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function pushUpdateExceptions(array $payload): array
    {
        return $this->postJson('/update-exceptions', $payload);
    }

    /**
     * Push Gatekeeper lockout settings to WordPress.
     * Stored in wp_options['clockwork_gatekeeper_settings'].
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function pushGatekeeperSettings(array $payload): array
    {
        return $this->postJson('/gatekeeper-settings', $payload);
    }

    /**
     * Pull client-configured notification settings (report recipients, frequency,
     * enabled state, and Slack webhook URL).
     *
     * @return array<string, mixed>
     */
    public function clientNotifications(): array
    {
        return $this->getJson('/client-notifications');
    }

    /**
     * Push Care Plan report schedule settings (recipients, frequency, enabled
     * state, last_sent_at) to WordPress so site administrators can view and edit
     * where their reports are delivered on the Clockwork → Notifications page.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function pushClientNotifications(array $payload): array
    {
        return $this->postJson('/client-notifications', $payload);
    }

    /**
     * Flush object / page caches on the origin (Companion cache-flush capability).
     *
     * @return array<string, mixed>
     */
    public function flushCache(): array
    {
        return $this->postJson('/cache/flush', []);
    }

    /**
     * Installed plugin inventory. See PluginsRoute for shape.
     *
     * @return array<string, mixed>
     */
    public function plugins(): array
    {
        return $this->getJson('/plugins');
    }

    /**
     * Installed theme inventory. See ThemesRoute for shape.
     *
     * @return array<string, mixed>
     */
    public function themes(): array
    {
        return $this->getJson('/themes');
    }

    /**
     * Administrator-role users. See AdminsRoute for shape.
     *
     * @return array<string, mixed>
     */
    public function admins(): array
    {
        return $this->getJson('/admins');
    }

    /**
     * WP-Cron health snapshot. See CronRoute for shape.
     *
     * @return array<string, mixed>
     */
    public function cron(): array
    {
        return $this->getJson('/wp-cron');
    }

    /**
     * Comment counts + discussion settings + antispam status. See
     * CommentsSummaryRoute for shape.
     *
     * @return array<string, mixed>
     */
    public function commentsSummary(): array
    {
        return $this->getJson('/comments-summary');
    }

    /**
     * Database bloat summary (revisions, drafts, spam comments, expired transients, table overhead).
     *
     * @return array<string, mixed>
     */
    public function getDatabaseSummary(): array
    {
        return $this->getJson('/database/summary');
    }

    /**
     * Run selective or full database cleanup and table optimization.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function optimizeDatabase(array $options = []): array
    {
        return $this->postJson('/database/optimize', $options, [
            'timeout' => 60,
        ]);
    }

    /**
     * Activate or deactivate a plugin remotely.
     *
     * @return array<string, mixed>
     */
    public function togglePlugin(string $slug, string $action, bool $networkWide = false): array
    {
        CompanionProtectedPlugins::guardDestructive($slug, $action, $this->site);

        return $this->postJson('/plugins/toggle', [
            'slug' => $slug,
            'action' => $action,
            'network_wide' => $networkWide,
        ]);
    }

    /**
     * Safely delete an uninstalled or inactive plugin remotely.
     *
     * @return array<string, mixed>
     */
    public function deletePlugin(string $slug, bool $networkWide = false): array
    {
        CompanionProtectedPlugins::guardDestructive($slug, 'delete', $this->site);

        return $this->postJson('/plugins/delete', [
            'slug' => $slug,
            'network_wide' => $networkWide,
        ]);
    }

    /**
     * Install a plugin remotely from WordPress.org directory.
     *
     * @return array<string, mixed>
     */
    public function installPlugin(string $slug, bool $activate = false, bool $networkWide = false): array
    {
        return $this->postJson('/plugins/install', [
            'slug' => $slug,
            'activate' => $activate,
            'network_wide' => $networkWide,
        ], [
            'timeout' => 120,
        ]);
    }

    /**
     * Inspect recent entries from the remote WordPress debug log with path masking.
     *
     * @return array<string, mixed>
     */
    public function getDebugLog(int $lines = 100): array
    {
        return $this->getJson('/debug-log', [
            'lines' => $lines,
        ]);
    }

    /**
     * Truncate/clear the remote WordPress debug log file.
     *
     * @return array<string, mixed>
     */
    public function clearDebugLog(): array
    {
        return $this->deleteJson('/debug-log');
    }

    /**
     * Telemetry on server environment, PHP, database, and object cache.
     *
     * @return array<string, mixed>
     */
    public function getEnvironment(): array
    {
        return $this->getJson('/environment');
    }

    /**
     * Fetch paginated, filtered comments for the moderation UI.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     comments: array<int, array<string, mixed>>,
     *     total: int,
     *     total_pages: int,
     *     page: int,
     *     per_page: int,
     *     counts: array<string, int>,
     * }
     */
    public function comments(array $filters = []): array
    {
        $res = $this->getJson('/comments', $filters);
        $rawItems = $res['comments'] ?? $res['items'] ?? [];
        if (is_array($rawItems)) {
            $normalized = [];
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $author = (string) ($item['author_name'] ?? $item['author'] ?? '');
                $date = (string) ($item['date'] ?? $item['date_gmt'] ?? '');
                $item['author_name'] = $author;
                $item['author'] = $author;
                $item['date'] = $date;
                $normalized[] = $item;
            }
            $res['comments'] = $normalized;
            $res['items'] = $normalized;
        }

        return $res;
    }

    /**
     * Perform moderation action on one or more comments.
     * Actions: approve, hold, spam, trash, delete.
     *
     * @param  array<int, int>  $commentIds
     * @return array{
     *     action: string,
     *     success_count: int,
     *     fail_count: int,
     *     results: array<int, array{id: int, ok: bool, error?: string}>,
     * }
     */
    public function moderateComments(array $commentIds, string $action): array
    {
        $ids = array_values(array_map('intval', $commentIds));
        $res = $this->postJson('/comments/moderate', [
            'ids' => $ids,
            'comment_ids' => $ids,
            'action' => $action,
        ]);

        $res['success_count'] = (int) ($res['success_count'] ?? $res['updated'] ?? 0);
        $res['fail_count'] = (int) ($res['fail_count'] ?? $res['failed_count'] ?? count((array) ($res['failed'] ?? [])));

        return $res;
    }

    /**
     * Purge spam and trash comments older than the specified number of days.
     *
     * @return array{
     *     purged_spam: int,
     *     purged_trash: int,
     *     total_purged: int,
     *     older_than_days: int,
     * }
     */
    public function cleanupComments(int $olderThanDays = 30): array
    {
        $res = $this->postJson('/comments/cleanup', [
            'older_than_days' => max(0, $olderThanDays),
        ]);

        $purgedSpam = (int) ($res['purged_spam'] ?? 0);
        $purgedTrash = (int) ($res['purged_trash'] ?? 0);
        $res['purged_spam'] = $purgedSpam;
        $res['purged_trash'] = $purgedTrash;
        $res['total_purged'] = (int) ($res['total_purged'] ?? $res['deleted'] ?? ($purgedSpam + $purgedTrash));

        return $res;
    }

    /**
     * Get maintenance mode status and configuration.
     *
     * @return array{
     *     enabled: bool,
     *     title: string,
     *     message: string,
     *     bypass_param: string,
     *     bypass_key_configured: bool,
     *     updated_at: ?string,
     * }
     */
    public function maintenanceMode(): array
    {
        $res = $this->getJson('/maintenance-mode');
        if (isset($res['maintenance_mode']) && is_array($res['maintenance_mode'])) {
            return array_merge($res['maintenance_mode'], $res);
        }

        return $res;
    }

    /**
     * Enable or disable maintenance mode.
     *
     * @return array{
     *     enabled: bool,
     *     title: string,
     *     message: string,
     *     bypass_param: string,
     *     bypass_key_configured: bool,
     *     updated_at: ?string,
     * }
     */
    public function setMaintenanceMode(bool $enabled, ?string $title = null, ?string $message = null, ?string $secretKey = null): array
    {
        $body = ['enabled' => $enabled];
        if ($title !== null) {
            $body['title'] = $title;
        }
        if ($message !== null) {
            $body['message'] = $message;
        }
        if ($secretKey !== null) {
            $body['secret_key'] = $secretKey;
        }

        $res = $this->postJson('/maintenance-mode', $body);
        if (isset($res['maintenance_mode']) && is_array($res['maintenance_mode'])) {
            return array_merge($res['maintenance_mode'], $res);
        }

        return $res;
    }

    /**
     * Execute arbitrary PHP code in a sandboxed output-buffered context on the WordPress site.
     *
     * @return array{
     *     ok: bool,
     *     output: string,
     *     return_value: mixed,
     *     duration_ms: float,
     *     memory_used_bytes: int,
     *     error?: string,
     *     file?: string,
     *     line?: int,
     * }
     */
    public function executeCodeSnippet(string $code, int $timeout = 30): array
    {
        return $this->postJson('/code-snippet', [
            'code' => $code,
            'timeout' => $timeout,
        ], [
            'timeout' => $timeout + 5,
            'retries' => 1,
        ]);
    }

    /**
     * Mint a one-time SSO magic-link URL on the WP side. The URL, when
     * visited in a browser, logs the named user in via wp_set_auth_cookie
     * and redirects to $redirectTo.
     *
     * Default TTL of 60s is enough for the round-trip + a redirect; the
     * Companion's hard ceiling is 300s.
     *
     * @return array{url: string, expires_at: string}
     */
    public function generateSsoLink(string $userLogin, int $ttlSeconds = 60, string $redirectTo = '/wp-admin/'): array
    {
        $this->assertAuthenticatedChannel('SSO login');

        $payload = $this->postJson('/sso/magic-link', [
            'user_login' => $userLogin,
            'ttl_seconds' => $ttlSeconds,
            'redirect_to' => $redirectTo,
        ]);

        try {
            $url = $this->trustedSsoUrl((string) ($payload['url'] ?? ''));
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                "Companion on {$this->site->domain} returned an untrusted SSO URL: {$e->getMessage()}."
            );
        }

        return [
            'url' => $url,
            'expires_at' => (string) ($payload['expires_at'] ?? ''),
        ];
    }

    /**
     * Turn the login URL a site returned into one that is safe to send a
     * browser, or this app's own HTTP client, to.
     *
     * The URL is part of the site's response, so a compromised or
     * misconfigured site chooses it. It is never followed as returned: it is
     * checked, then rebuilt from its parts, so the result is always
     * `https://<a host Control has on record for this site><path>?<query>`.
     *
     * Hosts accepted are the site's own domain and the domains of the site
     * rows an operator consolidated into it, each with or without `www.`.
     * Control records nothing else about where a site's WordPress home URL
     * points (the stored snapshot carries no home/site URL), and taking the
     * site's word for it would defeat the check. A site whose home host is
     * something else is refused with a message naming that host.
     *
     * @throws RuntimeException saying why the URL was refused
     */
    public function trustedSsoUrl(string $returnedUrl): string
    {
        if ($returnedUrl === '') {
            throw new RuntimeException('no login URL in the response');
        }

        // Browsers read "\" as "/" in an https URL and drop tabs and newlines,
        // parse_url() does neither: "https://evil.example\@site.example/"
        // parses with the site as its host and navigates to evil.example.
        // Refuse every character the two disagree on rather than trying to
        // parse the way a browser does.
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $returnedUrl) === 1) {
            throw new RuntimeException('the login URL contains a backslash, whitespace or control character');
        }

        if (preg_match('~^https://([^/?#]*)([^#]*)~i', $returnedUrl, $parts) !== 1) {
            throw new RuntimeException('the login URL is not an https:// URL');
        }

        // The authority must be a bare hostname, optionally with the default
        // port. That rules out credentials ("user@host"), other ports, IP
        // literals in brackets and percent-escapes in one test.
        if (preg_match('/^([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::443)?$/i', $parts[1], $authority) !== 1) {
            throw new RuntimeException('the login URL host is not a plain hostname (it carries credentials, a port or unexpected characters)');
        }

        $host = strtolower($authority[1]);
        if (! $this->isKnownSiteHost($host)) {
            throw new RuntimeException(
                "the login URL points at {$host}, which is not a domain on record for this site "
                ."(its WordPress home URL differs from {$this->site->domain})"
            );
        }

        $pathAndQuery = $parts[2];
        if ($pathAndQuery === '' || $pathAndQuery[0] !== '/') {
            $pathAndQuery = '/'.$pathAndQuery;
        }

        return 'https://'.$host.$pathAndQuery;
    }

    /**
     * Whether $host is this site's domain or one of the domains consolidated
     * into it, ignoring a leading `www.`.
     */
    private function isKnownSiteHost(string $host): bool
    {
        $known = [(string) $this->site->domain];
        if ($this->site->exists) {
            $known = array_merge($known, $this->site->aliasDomains());
        }

        foreach ($known as $domain) {
            if (self::isSameSiteHost($host, (string) $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upgrade a single plugin to the latest available version. Synchronous —
     * the call returns when the upgrade has finished (or failed). The Clockwork
     * UI loops over selected slugs client-side rather than batching, so each
     * call is short and the user gets per-plugin live progress.
     *
     * Long timeout (120s) because Plugin_Upgrader has to download, unzip, and
     * copy files. Retries disabled because a "lost response after success"
     * retry would attempt the same upgrade twice — Companion handles "already
     * up to date" gracefully but it's still cleaner not to ask twice.
     *
     * @return array{
     *     ok: bool,
     *     slug: string,
     *     before_version: string,
     *     after_version: ?string,
     *     was_active: bool,
     *     reactivated: bool,
     *     messages: array<int, string>,
     *     elapsed_ms: int,
     *     error?: string,
     * }
     */
    public function updatePlugin(string $slug): array
    {
        $result = $this->postJson('/plugins/update', ['slug' => $slug], [
            'timeout' => 120,
            'retries' => 1,
        ]);

        $combinedErrorText = (string) ($result['error'] ?? '')."\n".implode("\n", (array) ($result['messages'] ?? []));
        $alreadyUpToDateNoOp = ($result['ok'] ?? false) === true
            && ($result['before_version'] ?? '') !== ''
            && ($result['before_version'] ?? '') === ($result['after_version'] ?? '')
            && str_contains($combinedErrorText, 'Plugin is already up to date.');

        if (
            $this->site->companion_variant === 'renegade'
            && (str_contains($combinedErrorText, 'Could not copy file.') || $alreadyUpToDateNoOp)
        ) {
            $fallback = $this->updatePluginViaAdminAjax($slug);
            if (($fallback['ok'] ?? false) === true) {
                return $fallback;
            }

            $fallbackErr = (string) ($fallback['error'] ?? '');
            if (
                str_contains($combinedErrorText, 'Could not copy file.')
                && $fallbackErr !== ''
                && ! str_starts_with($fallbackErr, 'admin_ajax_fallback_')
            ) {
                return $fallback;
            }

            $result = self::withFallbackReason($result, $fallback);
        }

        return $result;
    }

    /**
     * Fallback for managed hosts (e.g. WP Engine) whose front-end Disk Write
     * Protection blocks `/index.php` (`/wp-json/...`) from writing `.php` files
     * under `wp-content/plugins/`, while permitting authenticated requests to
     * `/wp-admin/admin-ajax.php` (`action=update-plugin`).
     *
     * @return array{
     *     ok: bool,
     *     upgrade_completed?: bool,
     *     slug: string,
     *     before_version: string,
     *     after_version: ?string,
     *     was_active: bool,
     *     reactivated: bool,
     *     messages: array<int, string>,
     *     elapsed_ms: int,
     *     error?: string,
     * }
     */
    protected function updatePluginViaAdminAjax(string $slug): array
    {
        $start = microtime(true);

        try {
            $beforeList = $this->plugins()['plugins'] ?? [];
            $beforePlugin = collect($beforeList)->firstWhere('slug', $slug);
            $beforeVersion = (string) ($beforePlugin['version'] ?? '');
            $wasActive = (bool) ($beforePlugin['active'] ?? false);

            $session = $this->openAdminAjaxSession('/wp-admin/plugins.php');
            if (isset($session['error'])) {
                return ['ok' => false, 'slug' => $slug, 'before_version' => $beforeVersion, 'after_version' => null, 'was_active' => $wasActive, 'reactivated' => false, 'messages' => [$session['detail']], 'elapsed_ms' => 0, 'error' => $session['error']];
            }
            $jar = $session['jar'];
            $pinned = $session['pinned'];
            $nonce = $session['nonce'];
            $baseUrl = $session['base_url'];

            $slugDir = explode('/', $slug)[0];
            $up = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                ->withOptions($pinned + [
                    'cookies' => $jar,
                    'verify' => $this->verifiesTls(),
                    'allow_redirects' => [
                        'max' => 5,
                        'strict' => true,
                        'protocols' => ['https'],
                        'on_redirect' => SsrfGuard::onRedirect(),
                    ],
                ])
                ->asForm()
                ->timeout(120)
                ->post($baseUrl.'/wp-admin/admin-ajax.php', [
                    'action' => 'update-plugin',
                    'plugin' => $slug,
                    'slug' => $slugDir,
                    '_ajax_nonce' => $nonce,
                ]);

            $json = $this->salvageJsonBody($up);

            $afterList = $this->plugins()['plugins'] ?? [];
            $afterPlugin = collect($afterList)->firstWhere('slug', $slug);
            $afterVersion = (string) ($afterPlugin['version'] ?? $beforeVersion);
            $activeNow = (bool) ($afterPlugin['active'] ?? false);
            $versionAdvanced = $beforeVersion !== '' && $afterVersion !== '' && version_compare($afterVersion, $beforeVersion, '>');

            if ((! is_array($json) || ($json['success'] ?? false) !== true) && ! $versionAdvanced) {
                $errMsg = (string) ($json['data']['errorMessage'] ?? 'admin-ajax update-plugin returned false');

                return ['ok' => false, 'slug' => $slug, 'before_version' => $beforeVersion, 'after_version' => null, 'was_active' => $wasActive, 'reactivated' => false, 'messages' => [], 'elapsed_ms' => (int) round((microtime(true) - $start) * 1000), 'error' => 'upgrade_failed: '.$errMsg];
            }

            if ($wasActive && ! $activeNow) {
                try {
                    $this->togglePlugin($slug, 'activate');
                    $activeNow = true;
                } catch (\Throwable) {
                    $activeNow = false;
                }
            }

            return [
                'ok' => ! $wasActive || $activeNow,
                'upgrade_completed' => true,
                'slug' => $slug,
                'before_version' => $beforeVersion,
                'after_version' => $afterVersion,
                'was_active' => $wasActive,
                'reactivated' => ! $wasActive || $activeNow,
                'messages' => ['Updated via wp-admin/admin-ajax.php fallback.'],
                'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'slug' => $slug,
                'before_version' => '',
                'after_version' => null,
                'was_active' => false,
                'reactivated' => false,
                'messages' => [],
                'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
                'error' => 'admin_ajax_fallback_exception: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Log in to wp-admin through a one-time SSO link and return what an
     * admin-ajax call needs: the session cookies, the page's ajax nonce and
     * the origin to post to.
     *
     * The session belongs to a real WordPress administrator, so the account
     * is chosen deliberately: only one whose email is on the agency's own
     * domain (see agencyEmailDomain()). A site's administrators also include
     * the client's own people, and acting as one of them would attribute
     * our plugin and theme changes to a person who never made them. With no
     * agency account on the site there is no fallback to "the first admin".
     *
     * @return array{jar: CookieJar, pinned: array<string, mixed>, nonce: string, base_url: string}|array{error: string, detail: string}
     */
    private function openAdminAjaxSession(string $landingPath): array
    {
        $admins = $this->admins()['admins'] ?? [];
        if (! is_array($admins) || $admins === []) {
            return ['error' => 'admin_ajax_fallback_no_admins', 'detail' => 'wp-admin fallback skipped: the site reported no administrators.'];
        }

        $agencyDomain = $this->agencyEmailDomain();
        if ($agencyDomain === '') {
            return [
                'error' => 'admin_ajax_fallback_no_agency_domain',
                'detail' => 'wp-admin fallback skipped: no agency domain is configured (Settings → Companion → Agency Primary Hub Domain), '
                    .'so there is no way to tell an agency account from a client account.',
            ];
        }

        $logins = [];
        foreach ($admins as $admin) {
            $login = is_array($admin) ? (string) ($admin['login'] ?? '') : '';
            if ($login !== '' && self::emailIsOnDomain((string) ($admin['email'] ?? ''), $agencyDomain)) {
                $logins[] = $login;
            }
        }
        if ($logins === []) {
            return [
                'error' => 'admin_ajax_fallback_no_agency_admin',
                'detail' => "wp-admin fallback skipped: no administrator on {$this->site->domain} has an @{$agencyDomain} email address, "
                    .'and Control does not log in as a client account. Add an agency administrator to the site, or correct the '
                    .'Agency Primary Hub Domain under Settings → Companion.',
            ];
        }

        $lastFailure = 'no wp-admin page with an ajax nonce was returned';
        foreach ($logins as $login) {
            try {
                $ssoUrl = $this->generateSsoLink($login, 90, $landingPath)['url'];
            } catch (\Throwable $e) {
                $lastFailure = $e->getMessage();

                continue;
            }

            $pinned = SsrfGuard::pinnedOptions($ssoUrl);

            $jar = new CookieJar;
            $page = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                ->withOptions($pinned + [
                    'cookies' => $jar,
                    'verify' => $this->verifiesTls(),
                    'allow_redirects' => [
                        'max' => 5,
                        'strict' => true,
                        'protocols' => ['https'],
                        'on_redirect' => SsrfGuard::onRedirect(),
                    ],
                ])
                ->timeout(45)
                ->get($ssoUrl);

            if (preg_match('/"ajax_nonce":"([a-f0-9]+)"/i', $page->body(), $m)) {
                return [
                    'jar' => $jar,
                    'pinned' => $pinned,
                    'nonce' => $m[1],
                    // generateSsoLink() only returns URLs on a host Control
                    // has on record for this site, so this is one of ours.
                    'base_url' => 'https://'.parse_url($ssoUrl, PHP_URL_HOST),
                ];
            }
        }

        return ['error' => 'admin_ajax_fallback_no_nonce', 'detail' => "wp-admin fallback failed: {$lastFailure}."];
    }

    /**
     * The domain the agency's own WordPress accounts use, lowercase and
     * without "www." — the "Agency Primary Hub Domain" from the Companion
     * branding settings, which is the one place Control records who the
     * agency is, and which the plugins already use to recognise agency staff
     * by email address.
     */
    private function agencyEmailDomain(): string
    {
        $hub = (string) (app(CompanionBrandingManager::class)->get()['unlock_hub_domain'] ?? '');
        $hub = strtolower(trim($hub));
        $hub = (string) preg_replace('#^https?://#', '', $hub);
        $hub = (string) preg_replace('/^www\./', '', explode('/', $hub)[0]);

        return preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/', $hub) === 1 ? $hub : '';
    }

    /**
     * True when the address is at $domain or at a subdomain of it
     * (ops@mail.agency.example for agency.example).
     */
    private static function emailIsOnDomain(string $email, string $domain): bool
    {
        $at = strrpos($email, '@');
        if ($at === false || $domain === '') {
            return false;
        }
        $emailDomain = strtolower(substr($email, $at + 1));

        return $emailDomain === $domain || str_ends_with($emailDomain, '.'.$domain);
    }

    /**
     * Update a single theme to its latest version. Companion-side wraps
     * `Theme_Upgrader::upgrade()`. Same response shape as updatePlugin().
     *
     * Requires Companion v1.15.0+ (mu-plugin endpoint added in that
     * release). Older Companion responds 404; the caller surfaces that.
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   before_version: string,
     *   after_version: ?string,
     *   was_active: bool,
     *   reactivated: bool,
     *   messages: array<int, string>,
     *   elapsed_ms: int,
     *   error?: string,
     * }
     */
    public function updateTheme(string $slug): array
    {
        $result = $this->postJson('/themes/update', ['slug' => $slug], [
            'timeout' => 120,
            'retries' => 1,
        ]);

        $combinedErrorText = (string) ($result['error'] ?? '')."\n".implode("\n", (array) ($result['messages'] ?? []));

        if (
            $this->site->companion_variant === 'renegade'
            && str_contains($combinedErrorText, 'Could not copy file.')
        ) {
            $fallback = $this->updateThemeViaAdminAjax($slug);
            if (($fallback['ok'] ?? false) === true) {
                return $fallback;
            }

            $fallbackErr = (string) ($fallback['error'] ?? '');
            if ($fallbackErr !== '' && ! str_starts_with($fallbackErr, 'admin_ajax_fallback_')) {
                return $fallback;
            }

            $result = self::withFallbackReason($result, $fallback);
        }

        return $result;
    }

    /**
     * When the wp-admin fallback could not run, the caller gets the original
     * REST result back. Carry the fallback's reason along in `messages` so
     * the operator sees why the second route was not taken instead of only
     * the first failure.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    private static function withFallbackReason(array $result, array $fallback): array
    {
        $reasons = array_values(array_filter((array) ($fallback['messages'] ?? []), 'is_string'));
        if ($reasons === [] && ($fallback['error'] ?? '') !== '') {
            $reasons = ['wp-admin fallback failed: '.$fallback['error']];
        }
        $result['messages'] = array_merge(array_values((array) ($result['messages'] ?? [])), $reasons);

        return $result;
    }

    /**
     * Fallback for managed hosts (e.g. WP Engine) whose front-end Disk Write
     * Protection blocks `/index.php` (`/wp-json/...`) from writing `.php` files
     * under `wp-content/themes/`, while permitting authenticated requests to
     * `/wp-admin/admin-ajax.php` (`action=update-theme`).
     *
     * @return array{
     *   ok: bool,
     *   slug: string,
     *   before_version: string,
     *   after_version: ?string,
     *   was_active: bool,
     *   reactivated: bool,
     *   messages: array<int, string>,
     *   elapsed_ms: int,
     *   error?: string,
     * }
     */
    protected function updateThemeViaAdminAjax(string $slug): array
    {
        $start = microtime(true);

        try {
            $beforePayload = $this->getJson('/themes');
            $beforeList = $beforePayload['items'] ?? $beforePayload['themes'] ?? [];
            $beforeTheme = collect($beforeList)->firstWhere('slug', $slug);
            $beforeVersion = (string) ($beforeTheme['version'] ?? '');
            $wasActive = (bool) ($beforeTheme['active'] ?? false);

            $session = $this->openAdminAjaxSession('/wp-admin/themes.php');
            if (isset($session['error'])) {
                return ['ok' => false, 'slug' => $slug, 'before_version' => $beforeVersion, 'after_version' => null, 'was_active' => $wasActive, 'reactivated' => false, 'messages' => [$session['detail']], 'elapsed_ms' => 0, 'error' => $session['error']];
            }
            $jar = $session['jar'];
            $pinned = $session['pinned'];
            $nonce = $session['nonce'];
            $baseUrl = $session['base_url'];

            $up = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                ->withOptions($pinned + [
                    'cookies' => $jar,
                    'verify' => $this->verifiesTls(),
                    'allow_redirects' => [
                        'max' => 5,
                        'strict' => true,
                        'protocols' => ['https'],
                        'on_redirect' => SsrfGuard::onRedirect(),
                    ],
                ])
                ->asForm()
                ->timeout(120)
                ->post($baseUrl.'/wp-admin/admin-ajax.php', [
                    'action' => 'update-theme',
                    'slug' => $slug,
                    '_ajax_nonce' => $nonce,
                ]);

            $json = $this->salvageJsonBody($up);

            $afterPayload = $this->getJson('/themes');
            $afterList = $afterPayload['items'] ?? $afterPayload['themes'] ?? [];
            $afterTheme = collect($afterList)->firstWhere('slug', $slug);
            $afterVersion = (string) ($afterTheme['version'] ?? $beforeVersion);
            $versionAdvanced = $beforeVersion !== '' && $afterVersion !== '' && version_compare($afterVersion, $beforeVersion, '>');

            if ((! is_array($json) || ($json['success'] ?? false) !== true) && ! $versionAdvanced) {
                $errMsg = (string) ($json['data']['errorMessage'] ?? 'admin-ajax update-theme returned false');

                return ['ok' => false, 'slug' => $slug, 'before_version' => $beforeVersion, 'after_version' => null, 'was_active' => $wasActive, 'reactivated' => false, 'messages' => [], 'elapsed_ms' => (int) round((microtime(true) - $start) * 1000), 'error' => 'upgrade_failed: '.$errMsg];
            }

            return [
                'ok' => true,
                'slug' => $slug,
                'before_version' => $beforeVersion,
                'after_version' => $afterVersion,
                'was_active' => $wasActive,
                'reactivated' => $wasActive,
                'messages' => ['Updated via wp-admin/admin-ajax.php fallback.'],
                'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'slug' => $slug,
                'before_version' => '',
                'after_version' => null,
                'was_active' => false,
                'reactivated' => false,
                'messages' => [],
                'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
                'error' => 'admin_ajax_fallback_exception: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Update the WordPress core. Companion-side wraps Core_Upgrader::upgrade().
     *
     * Major-version bumps (6.x → 7.x) require explicit confirm_major=true in
     * the body so we never silently major-bump a site. Companion enforces
     * the same check server-side; this is belt-and-suspenders.
     *
     * Bigger timeout (300s) than plugins/themes — the core download is
     * larger and the in-place file copy is slower.
     *
     * @return array{
     *   ok: bool,
     *   before_version: string,
     *   after_version: ?string,
     *   messages: array<int, string>,
     *   elapsed_ms: int,
     *   error?: string,
     * }
     */
    public function updateCore(bool $confirmMajor = false): array
    {
        return $this->postJson('/wp-core/update', ['confirm_major' => $confirmMajor], [
            'timeout' => 300,
            'retries' => 1,
        ]);
    }

    /**
     * Update everything pending in the translations queue. Companion-side
     * wraps Language_Pack_Upgrader::bulk_upgrade(). No per-language partial —
     * the whole pending set goes at once because that's how WP wants to ship
     * them.
     *
     * @return array{
     *   ok: bool,
     *   updated_count: int,
     *   messages: array<int, string>,
     *   elapsed_ms: int,
     *   error?: string,
     * }
     */
    public function updateTranslations(): array
    {
        return $this->postJson('/translations/update', [], [
            'timeout' => 120,
            'retries' => 1,
        ]);
    }

    /**
     * Mirror an action_log entry to Companion. Companion stores its own
     * copy in wp_clockwork_action_log so the Tools → Clockwork "Activity"
     * admin page can show clients what we've done.
     *
     * Push-once-from-Clockwork: we don't retry on transport failure beyond
     * the default policy. Clockwork's local action_logs is the authoritative
     * record; the Companion mirror is a courtesy to the client. Drift is
     * tolerated for first cut.
     *
     * @param  array<string, mixed>  $payload  Already-shaped row matching the endpoint contract.
     * @return array<string, mixed>
     */
    public function appendActionLog(array $payload): array
    {
        return $this->postJson('/action-log/append', $payload);
    }

    /**
     * Called after every successful update to verify that active plugins and
     * the active theme match the pre-update state. Companion re-activates any
     * plugin that went inactive and restores the theme if it changed.
     *
     * Requires Companion 1.21.3+ (capability: post-update-verify).
     *
     * `network_active_plugins` (Companion 1.22.2+) carries multisite
     * network-active plugins separately so Companion can re-activate them
     * with `$network_wide=true`. Pre-1.22.2 sites ignore the key. Pre-1.22.2
     * Clockwork snapshots don't surface the data — those sites continue to
     * lose network-active plugins on updates (the pre-fix behavior) until
     * Companion is upgraded and the snapshot refreshes.
     *
     * @param  array{active_plugins: list<string>, network_active_plugins?: list<string>, stylesheet: string, template: string}  $stateBefore
     * @return array{ok: bool, repairs: list<array{type: string, slug: string, detail: string}>}
     */
    public function verifyAndRepair(array $stateBefore): array
    {
        return $this->postJson('/post-update-verify', [
            'active_plugins' => $stateBefore['active_plugins'] ?? [],
            'network_active_plugins' => $stateBefore['network_active_plugins'] ?? [],
            'stylesheet' => $stateBefore['stylesheet'] ?? '',
            'template' => $stateBefore['template'] ?? '',
        ], ['timeout' => 60]);
    }

    /**
     * Run the in-WP malware probe. Bypasses Cloudflare so it works on sites
     * where Sucuri SiteCheck gets 403'd at the edge. Endpoint is allowed a
     * generous timeout because the scan walks every PHP file under the doc
     * root; on a large multisite this can be 30s+.
     *
     * Returns ok:false with error_code `http_404` when the site has no such
     * route (Companion before 1.16), so the caller can fall back to SSH.
     * Every other failure — transport, 5xx, other 4xx — throws, as before.
     *
     * @return array{ok: bool, findings?: list<array{kind: string, path: string, evidence: string}>, scanned_files_count?: int, scanned_at?: string, wall_seconds?: float, scan_aborted?: bool, abort_reason?: ?string, error_code?: string, error?: string}
     */
    public function malwareScan(): array
    {
        $response = $this->sendPost('/malware-scan', [], ['timeout' => 90, 'retries' => 0]);
        $body = $this->salvageJsonBody($response) ?? [];

        if ($response->status() === 404) {
            return [
                'ok' => false,
                'error_code' => 'http_404',
                'error' => (string) ($body['message'] ?? 'this Companion version has no malware-scan route'),
            ];
        }

        $this->guard($response, 'POST', '/malware-scan');

        if ($body['ok'] ?? false) {
            return [
                'ok' => true,
                'findings' => is_array($body['findings'] ?? null) ? $body['findings'] : [],
                'scanned_files_count' => (int) ($body['scanned_files_count'] ?? 0),
                'scanned_at' => (string) ($body['scanned_at'] ?? ''),
                'wall_seconds' => (float) ($body['wall_seconds'] ?? 0),
                'scan_aborted' => (bool) ($body['scan_aborted'] ?? false),
                'abort_reason' => $body['abort_reason'] ?? null,
            ];
        }

        return [
            'ok' => false,
            'error_code' => (string) ($body['code'] ?? 'http_'.$response->status()),
            'error' => (string) ($body['message'] ?? 'malware scan failed'),
        ];
    }

    /**
     * The only secret format the plugins issue: bin2hex(random_bytes(32)),
     * see Auth\Secret::generate() in Companion and Renegade.
     */
    public const SECRET_FORMAT = '/^[0-9a-f]{64}$/D';

    /**
     * Rotate the per-site HMAC secret. Signed with the CURRENT secret; the
     * response carries the NEW secret, which the caller persists into
     * sites.companion_secret.
     *
     * Current plugins rotate in two phases: the new secret comes back with
     * `pending: true` and the site keeps accepting the old one until the
     * first request signed with the new one, which promotes it. So a lost
     * response or a failed save no longer strands the site — and after
     * storing the new secret the caller should make one signed call (see
     * confirmRotatedSecret()) so the old secret stops being accepted. Older
     * plugins switch immediately and return no `pending` key.
     *
     * Outcomes (never throws for an HTTP answer; a transport error throws):
     *   - ok:true                           : secret matches SECRET_FORMAT.
     *   - error_code secret_pinned (409)    : CLOCKWORK_COMPANION_SECRET is
     *                                         defined in wp-config.php.
     *   - error_code http_404               : Companion older than the route.
     *   - error_code invalid_secret_format  : 2xx, but the "secret" is not
     *                                         one the plugin could have
     *                                         generated; nothing is returned
     *                                         to store.
     *   - anything else                     : the site's error code, or
     *                                         http_<status>.
     *
     * @return array{ok: true, secret: string, rotated_at: string, pending: bool}|array{ok: false, error_code: string, error: string}
     */
    public function rotateSecret(): array
    {
        if (! $this->verifiesTls()) {
            return [
                'ok' => false,
                'error_code' => 'tls_verification_disabled',
                'error' => 'Secret rotation over HTTP is refused while TLS certificate verification is turned off for this site: '
                    .'the new secret would be returned over a connection that cannot be authenticated.',
            ];
        }

        $response = $this->sendPost('/secret/rotate', [], ['retries' => 0]);

        // MUST salvage-parse, not raw ->json(): on a site that injects output
        // before REST JSON (the timezone-redirect case), a raw parse fails
        // and the new secret in the body would be thrown away. With a plugin
        // that switches immediately, that desyncs the site (seen live: an
        // affected site went silent for 3 days).
        $body = $this->salvageJsonBody($response) ?? [];

        if ($response->successful() && array_key_exists('secret', $body)) {
            $secret = $body['secret'];
            if (! is_string($secret) || preg_match(self::SECRET_FORMAT, $secret) !== 1) {
                return [
                    'ok' => false,
                    'error_code' => 'invalid_secret_format',
                    'error' => 'The site answered the rotation with a value that is not a secret the plugin generates '
                        .'(64 lowercase hex characters); it was not stored.',
                ];
            }

            return [
                'ok' => true,
                'secret' => $secret,
                'rotated_at' => (string) ($body['rotated_at'] ?? ''),
                'pending' => ($body['pending'] ?? false) === true,
            ];
        }

        return [
            'ok' => false,
            'error_code' => (string) ($body['code'] ?? 'http_'.$response->status()),
            'error' => (string) ($body['message'] ?? 'rotate failed: HTTP '.$response->status()),
        ];
    }

    /**
     * Make one request signed with the site's stored (newly rotated) secret.
     * On a two-phase plugin this promotes the pending secret, so the old one
     * stops working; on an older plugin it simply proves the new one works.
     * Throws when the site does not accept the stored secret.
     */
    public function confirmRotatedSecret(): void
    {
        $this->health();
    }

    /**
     * Active LLAR lockouts. Shape matches LlarLockoutPuller::activeLockouts() exactly
     * so the puller can use this as a drop-in replacement for the SSH+SQL path.
     *
     * @return array<int, array{ip: string, unlock_at: ?Carbon, source_table: string}>
     */
    public function lockouts(): array
    {
        $payload = $this->getJson('/lockouts');
        $rows = is_array($payload['lockouts'] ?? null) ? $payload['lockouts'] : [];

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['ip'])) {
                continue;
            }
            $out[] = [
                'ip' => (string) $row['ip'],
                'unlock_at' => ! empty($row['unlock_at']) ? Carbon::parse($row['unlock_at']) : null,
                'source_table' => (string) ($row['source_table'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Active Wordfence blocks. Shape matches WordfenceBlocksPuller::activeBlocks() exactly.
     *
     * @return array<int, array{ip: string, expires_at: ?Carbon, source_table: string, reason: ?string, type: ?string}>
     */
    public function wordfenceBlocks(): array
    {
        $payload = $this->getJson('/wordfence-blocks');
        $rows = is_array($payload['blocks'] ?? null) ? $payload['blocks'] : [];

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['ip'])) {
                continue;
            }
            $out[] = [
                'ip' => (string) $row['ip'],
                'expires_at' => ! empty($row['expires_at']) ? Carbon::parse($row['expires_at']) : null,
                'source_table' => (string) ($row['source_table'] ?? ''),
                'reason' => isset($row['reason']) ? (string) $row['reason'] : null,
                'type' => isset($row['type']) ? (string) $row['type'] : null,
            ];
        }

        return $out;
    }

    /**
     * Per-admin/editor 2FA enrollment status plus the site-level WFLS
     * migration picture. See TwoFactorStatusRoute in the Companion repo for
     * the authoritative response shape — notably `users[].state` (
     * 'clockwork' | 'wfls' | 'none') is what a migration caller filters on,
     * and `users` only covers administrator/editor roles even though
     * `wfls_unmigrated_total` counts all roles.
     *
     * Requires Companion 1.28.0+ (route added alongside the 2FA feature).
     *
     * @return array<string, mixed>
     */
    public function twoFactorStatus(): array
    {
        return $this->getJson('/two-factor');
    }

    /**
     * Migrate one user's 2FA from Wordfence Login Security to Companion's
     * own TOTP secret, in place — same underlying key, so their existing
     * authenticator app entry keeps working. Deletes the WFLS DB row for
     * that user and issues 8 fresh Companion backup codes. Companion-side
     * this is WflsMigrator::migrate(); no-ops (ok=true, migrated=false) if
     * the user is already enrolled in Companion 2FA or has no WFLS secret.
     *
     * Requires Companion 1.29.6+ (route built specifically for this —
     * "monitoring-app-driven WFLS migrations"). Unlike the wp-admin
     * migrate button (which only ever acts on the logged-in user), this
     * route takes any user id, which is what makes fleet automation
     * possible at all.
     *
     * @return array{ok: bool, migrated: bool}
     */
    public function migrateTwoFactorUser(int $userId): array
    {
        return $this->postJson('/two-factor/migrate', ['user_id' => $userId]);
    }

    /**
     * Query params are passed through to the URL but NOT included in the
     * HMAC payload — the signature is computed over the registered route
     * pattern only ($request->get_route() on the WP side strips them).
     *
     * @param  array<string, scalar>  $query
     */
    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    protected function getJson(string $route, array $query = []): array
    {
        return $this->decodeJsonBody($this->get($route, $query), 'GET', $route);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array{timeout?: int, retries?: int}  $options
     * @return array<string, mixed>
     */
    protected function postJson(string $route, array $body, array $options = []): array
    {
        return $this->decodeJsonBody($this->post($route, $body, $options), 'POST', $route);
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array{timeout?: int, retries?: int}  $options
     * @return array<string, mixed>
     */
    protected function deleteJson(string $route, array $query = [], array $options = []): array
    {
        return $this->decodeJsonBody($this->delete($route, $query, $options), 'DELETE', $route);
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array{timeout?: int, retries?: int}  $options
     */
    protected function delete(string $route, array $query = [], array $options = []): Response
    {
        $body = '';
        $request = $this->signedRequest('DELETE', $route, $body, $options, $query);
        $url = $this->buildUrl($route);
        $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        $response = $request->delete($url);

        if ($this->missedRestHandler($response, $route)) {
            $retryRequest = $this->signedRequest('DELETE', $route, $body, $options, $query);
            $retryUrl = $this->buildQueryRouteUrl($route);
            if ($query !== []) {
                $retryUrl .= '&'.http_build_query($query);
            }
            $response = $retryRequest->delete($retryUrl);
        }

        return $this->guard($response, 'DELETE', $route);
    }

    /**
     * A 2xx response with a body that doesn't decode to an array — either
     * genuinely non-JSON (a broken nginx rewrite serving the homepage for
     * every path, isNonJsonResponse()'s retry already exhausted) or JSON
     * corrupted by something on the site injecting output before it (a
     * timezone-redirect snippet wrapping every response, observed live
     * 2026-09-04 on auctioneersite.example). Salvage by decoding from the
     * first '{' or '[' onward before giving up — cheap, and recovers the
     * corrupted-prefix case without risking a false match (json_decode
     * fails outright if anything trails the value, so stray braces earlier
     * in an HTML/CSS blob can't produce a bogus success).
     *
     * Throwing a clear RuntimeException here (instead of letting `: array`
     * return types coerce null into a TypeError) turns a cryptic crash into
     * an actionable message with the actual body content.
     *
     * @return array<string, mixed>
     */
    private function decodeJsonBody(Response $response, string $method, string $route): array
    {
        $decoded = $this->salvageJsonBody($response);
        if ($decoded !== null) {
            return $decoded;
        }

        $excerpt = self::sanitizeBodyExcerpt((string) $response->body());
        throw new RuntimeException(
            "Clockwork Companion {$method} {$route} on {$this->site->domain} returned a non-JSON or malformed body: {$excerpt}"
        );
    }

    /**
     * Best-effort decode shared by decodeJsonBody() and the raw-Response
     * consumers (malwareScan, rotateSecret): plain ->json() first, then the
     * corrupted-prefix salvage described on decodeJsonBody(). Returns null
     * when nothing decodable is found so callers choose throw vs default.
     *
     * @return array<string, mixed>|null
     */
    private function salvageJsonBody(Response $response): ?array
    {
        $decoded = $response->json();
        if (is_array($decoded)) {
            return $decoded;
        }

        $body = (string) $response->body();
        $start = null;
        foreach (['{', '['] as $char) {
            $pos = strpos($body, $char);
            if ($pos !== false && ($start === null || $pos < $start)) {
                $start = $pos;
            }
        }
        if ($start !== null) {
            $salvaged = json_decode(substr($body, $start), true);
            if (is_array($salvaged)) {
                return $salvaged;
            }
        }

        return null;
    }

    protected function get(string $route, array $query = []): Response
    {
        // Some hosts cache signed GET responses — SpinupWP's fastcgi cache keys on
        // the path alone, and several standalone hosts cache /wp-json/* at the
        // edge — so a read could return what the site said hours ago (seen
        // 2026-10-14: /branding reported pre-push values on 6 Renegade sites).
        // A unique query param defeats path-keyed caches.
        $query['_cw'] = (string) hrtime(true);

        $body = '';
        $request = $this->signedRequest('GET', $route, $body, [], $query)->withHeaders(['Cache-Control' => 'no-cache']);
        $url = $this->buildUrl($route);
        $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        $response = $request->get($url);

        if ($this->isNonJsonResponse($response)) {
            // Some sites' nginx vhost is missing the standard WordPress REST
            // API rewrite (confirmed live 2026-08-29 on floristclient.example) —
            // /wp-json/... resolves to the site's homepage HTML instead of
            // dispatching to WordPress's REST handler at all, with a 200
            // status that guard() would otherwise treat as success. The
            // query-string form (?rest_route=) bypasses that rewrite
            // entirely. Signature is unaffected — it's computed over the
            // logical route string, which $request->get_route() returns
            // identically regardless of which URL form reached it, and
            // Companion drops rest_route from the signed query.
            $retryRequest = $this->signedRequest('GET', $route, $body, [], $query)->withHeaders(['Cache-Control' => 'no-cache']);
            $retryUrl = $this->buildQueryRouteUrl($route).'&'.http_build_query($query);
            $response = $retryRequest->get($retryUrl);
        }

        return $this->guard($response, 'GET', $route);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array{timeout?: int, retries?: int}  $options  per-call overrides for the few routes (e.g. plugin upgrades) that need a longer timeout or different retry policy than the defaults
     */
    protected function post(string $route, array $body, array $options = []): Response
    {
        return $this->guard($this->sendPost($route, $body, $options), 'POST', $route);
    }

    /**
     * post() without guard(): the raw response, for the callers that have
     * documented non-2xx outcomes to inspect (rotateSecret, malwareScan).
     *
     * @param  array<string, mixed>  $body
     * @param  array{timeout?: int, retries?: int}  $options
     */
    private function sendPost(string $route, array $body, array $options = []): Response
    {
        $jsonBody = json_encode($body, JSON_THROW_ON_ERROR);
        $request = $this->signedRequest('POST', $route, $jsonBody, $options);

        // withBody sends the exact JSON we signed; using ->post($url, $array)
        // would re-encode and could drift from the signed payload (key order,
        // unicode escaping, etc.).
        $response = $request
            ->withBody($jsonBody, 'application/json')
            ->post($this->buildUrl($route));

        if ($this->missedRestHandler($response, $route)) {
            // Same missing-rewrite fallback as get() — see its comment.
            $retryRequest = $this->signedRequest('POST', $route, $jsonBody, $options);
            $response = $retryRequest
                ->withBody($jsonBody, 'application/json')
                ->post($this->buildQueryRouteUrl($route));
        }

        return $response;
    }

    /**
     * Whether a 2xx answer to a mutating request shows that WordPress never
     * dispatched it to our handler, so sending it again via ?rest_route= is
     * safe. The Content-Type alone cannot tell: a site that prints something
     * before the REST output, or labels it text/html, has still run the
     * handler, and sending /code-snippet, /wp-core/update or /backup/create a
     * second time would do the work twice. So: if our JSON can be recovered
     * from the body the handler ran; only an HTML page (the homepage served
     * for an unrewritten /wp-json/ path) counts as a miss.
     *
     * Never for /secret/rotate: a rotate that ran issues a new secret, and a
     * second request could not be told apart from the first.
     */
    private function missedRestHandler(Response $response, string $route): bool
    {
        if (! $this->isNonJsonResponse($response) || $route === '/secret/rotate') {
            return false;
        }
        if ($this->salvageJsonBody($response) !== null) {
            return false;
        }

        return preg_match('/<(!doctype\s+html|html[\s>])/i', (string) $response->body()) === 1;
    }

    /**
     * True when a 200-status response is clearly NOT the JSON we expected —
     * the case guard()'s failed()-only check can't catch, since a
     * misconfigured rewrite serving the homepage is still HTTP 200.
     */
    private function isNonJsonResponse(Response $response): bool
    {
        if ($response->failed()) {
            return false; // guard() handles genuine HTTP failures; not our concern here.
        }

        return ! str_contains((string) $response->header('Content-Type'), 'json');
    }

    private function buildQueryRouteUrl(string $route): string
    {
        return 'https://'.$this->site->domain.'/?rest_route='.rawurlencode('/'.$this->routeNamespace().$route);
    }

    /**
     * Companion's get_route() excludes the query string, so the V1
     * signature doesn't cover it. When there are query params we also send
     * X-Clockwork-Signature-V2 over the same payload with the path extended
     * by "?" + the canonical query (sorted by key, RFC 3986) — Companion
     * 1.40.0+ requires it for any request with query params. Older
     * Companions ignore the extra header and keep checking V1.
     *
     * @param  array{timeout?: int, retries?: int}  $options
     * @param  array<string, scalar>  $query
     */
    protected function signedRequest(string $method, string $route, string $body, array $options = [], array $query = []): PendingRequest
    {
        $secret = $this->site->companion_secret;
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException(
                "Site #{$this->site->id} ({$this->site->domain}) has no companion_secret. Run clockwork:install-companion first."
            );
        }

        $routeNamespace = $this->routeNamespace();
        $sign = function (int $timestamp) use ($method, $route, $body, $secret, $routeNamespace): string {
            $payload = strtoupper($method)
                ."\n".'/wp-json/'.$routeNamespace.$route
                ."\n".$timestamp
                ."\n".$body;

            return hash_hmac('sha256', $payload, $secret);
        };

        $timestamp = time();
        $headers = [
            'X-Clockwork-Signature' => $sign($timestamp),
            'X-Clockwork-Timestamp' => (string) $timestamp,
        ];

        $canonicalQuery = self::canonicalQuery($query);
        $signV2 = null;
        if ($canonicalQuery !== '') {
            $signV2 = function (int $timestamp) use ($method, $route, $canonicalQuery, $body, $secret, $routeNamespace): string {
                $payloadV2 = strtoupper($method)
                    ."\n".'/wp-json/'.$routeNamespace.$route.'?'.$canonicalQuery
                    ."\n".$timestamp
                    ."\n".$body;

                return hash_hmac('sha256', $payloadV2, $secret);
            };
            $headers['X-Clockwork-Signature-V2'] = $signV2($timestamp);
        }

        // Http::retry($n, ...) treats $n as total attempts (1 = no retries,
        // 2 = one retry after first failure). Default 2 = single retry.
        $retries = max(1, (int) ($options['retries'] ?? 2));

        // Connect to the addresses just checked rather than letting cURL
        // resolve the name again (see SsrfGuard::pinnedOptions()). Covers the
        // ?rest_route= fallback too: same host and port.
        $pinned = SsrfGuard::pinnedOptions($this->buildUrl($route));

        return Http::timeout($options['timeout'] ?? $this->timeout)
            ->withUserAgent(self::USER_AGENT)
            ->withHeaders($headers)
            ->acceptJson()
            // The certificate is validated unless verification has been
            // switched off for this site (see verifiesTls()). The signature
            // in X-Clockwork-Signature only proves to the site that the
            // request is ours; nothing proves to us that the response is the
            // site's except the TLS certificate.
            ->withOptions($pinned + [
                'verify' => $this->verifiesTls(),
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,
                    'protocols' => ['https'],
                    'on_redirect' => SsrfGuard::onRedirect(),
                ],
            ])
            // Each retry attempt MUST be re-signed with a fresh timestamp.
            // The HmacVerifier on the WP side consumes a mutating request's
            // signature the moment it verifies — before the route handler
            // runs — so replaying the identical signature is guaranteed a
            // 401 replayed_request, which then MASKS whatever actually
            // failed on the first attempt (found live 2026-09-11: a plain
            // 400 missing_config surfaced as replayed_request). time() can
            // return the same second on a fast retry, so bump past the last
            // used timestamp to force a distinct signature.
            ->retry($retries, 500, function ($exception, $request) use ($method, $sign, $signV2, &$timestamp) {
                if (! self::isSafeToRetry($method, $exception)) {
                    return false;
                }

                $timestamp = max(time(), $timestamp + 1);
                $retryHeaders = [
                    'X-Clockwork-Signature' => $sign($timestamp),
                    'X-Clockwork-Timestamp' => (string) $timestamp,
                ];
                if ($signV2 !== null) {
                    $retryHeaders['X-Clockwork-Signature-V2'] = $signV2($timestamp);
                }
                // replaceHeaders, not withHeaders: withHeaders() merges
                // recursively, so the retry would carry both the old and the
                // new signature in one header and fail verification.
                $request->replaceHeaders($retryHeaders);

                return true;
            });
    }

    /**
     * A GET can always be sent again. Anything else only when the first
     * attempt provably never reached the site: the name did not resolve or
     * the TCP connection was refused/unreachable. A timeout, a dropped
     * connection or any HTTP error response may come after the handler ran
     * (an install, a toggle, a comment moderation), and repeating it would
     * apply the change twice or mask the real error with a replay 401.
     */
    private static function isSafeToRetry(string $method, mixed $exception): bool
    {
        if (strtoupper($method) === 'GET') {
            return true;
        }
        if (! $exception instanceof ConnectionException) {
            return false;
        }

        $errno = null;
        $previous = $exception->getPrevious();
        if ($previous instanceof ConnectException) {
            $errno = $previous->getHandlerContext()['errno'] ?? null;
        }
        if ($errno === null && preg_match('/cURL error (\d+)/', $exception->getMessage(), $m) === 1) {
            $errno = (int) $m[1];
        }

        // 6 = could not resolve host, 7 = could not connect.
        return in_array((int) $errno, [6, 7], true);
    }

    /**
     * Must match HmacVerifier::canonicalQuery() in the Companion repo.
     *
     * @param  array<string, scalar>  $query
     */
    public static function canonicalQuery(array $query): string
    {
        unset($query['rest_route']);
        if ($query === []) {
            return '';
        }
        ksort($query, SORT_STRING);

        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    protected function buildUrl(string $route): string
    {
        return 'https://'.$this->site->domain.'/wp-json/'.$this->routeNamespace().$route;
    }

    protected function guard(Response $response, string $method, string $route): Response
    {
        if ($response->failed()) {
            $excerpt = self::sanitizeBodyExcerpt((string) $response->body());
            throw new RuntimeException(
                "Clockwork Companion {$method} {$route} on {$this->site->domain} failed: HTTP {$response->status()} {$excerpt}"
            );
        }

        return $response;
    }

    public static function isSameSiteHost(string $candidateHost, string $siteDomain): bool
    {
        $a = preg_replace('/^www\./i', '', strtolower(trim($candidateHost, '.')));
        $b = preg_replace('/^www\./i', '', strtolower(trim($siteDomain, '.')));

        return $a !== '' && $a === $b;
    }

    private static function sanitizeBodyExcerpt(string $raw): string
    {
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw);

        return mb_strimwidth(trim($clean), 0, 200, '…');
    }
}
