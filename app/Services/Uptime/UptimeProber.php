<?php

namespace App\Services\Uptime;

use App\Support\SsrfGuard;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Pure HTTP probe — given a URL, returns an UptimeProbeResult. No DB writes,
 * no notifications, no state. Caller (UptimeStateUpdater) decides what to do
 * with the result.
 *
 * Defaults:
 *   - 10s timeout (caller can override)
 *   - GET / (HEAD is faster but a non-trivial fraction of WAFs reject it)
 *   - Up to 5 redirects (WP sites legitimately do `https://foo.com` → `https://www.foo.com`)
 *   - Custom UA: `ClockworkControl/1.0` (overrideable via
 *     `CLOCKWORK_UPTIME_USER_AGENT`) plus the operator's contact email if
 *     `CLOCKWORK_OPERATOR_CONTACT_EMAIL` is set (see config/clockwork.php)
 *     — lets a monitored site's admin identify the probe in nginx logs and
 *     whitelist it in WAF rules, or reach out, if a site starts
 *     rate-limiting probes. Avoids generic scanner words like "Uptime" that
 *     some appliance WAFs (e.g. FortiWeb) reject with HTTP 500.
 *   - `verify => false` — does NOT validate the cert chain. Browsers do AIA
 *     fetching for missing intermediates (common with GoDaddy / Sectigo
 *     installs) so a site can be perfectly reachable for real visitors but
 *     fail strict curl validation. The TLS handshake still has to succeed
 *     (a genuinely broken handshake — wrong protocol, refused, no listener
 *     — still fails). Cert chain validity is `clockwork:check-ssl-certs`'s
 *     job; uptime is reachability only.
 *
 * Treats 2xx, 3xx, and auth-protected 4xx (401 with WWW-Authenticate, a 403
 * from a recognisable WAF) as success; 429 and a plain web-server 403 as
 * "probe blocked" (neither success nor failure — see
 * UptimeProbeResult::blocked()); everything else as failure.
 */
class UptimeProber
{
    private const MAINTENANCE_SAMPLE_CHARS = 8000;

    /**
     * Markers a site's own maintenance page carries, matched
     * case-insensitively:
     *   - WordPress core's wp_maintenance() text (also the Companion
     *     maintenance screen's default title);
     *   - the WP Maintenance Mode / LightStart plugin's markup;
     *   - SeedProd's coming-soon/maintenance page markup;
     *   - the Companion maintenance screen's own styling, which stays the
     *     same when its title and message are customised.
     * A <title> mentioning maintenance is matched separately below.
     */
    public const MAINTENANCE_SIGNATURES = [
        'Briefly unavailable for scheduled maintenance',
        'wp-maintenance-mode',
        'seedprod',
        'background: rgba(20, 86, 240, 0.15)',
    ];

    /**
     * Response headers (lower-case name => value pattern, '' = any value)
     * that mark a 403 as coming from a WAF, CDN or bot shield.
     */
    private const WAF_HEADERS = [
        'cf-ray' => '',
        'cf-mitigated' => '',
        'x-sucuri-id' => '',
        'x-sucuri-block' => '',
        'x-iinfo' => '',
        'x-datadome' => '',
        'x-amz-cf-id' => '',
        'x-amzn-waf-action' => '',
        'server' => '/cloudflare|sucuri|akamai|incapsula|imperva|awselb|cloudfront|ddos-guard|stackpath|bunnycdn|fastly/i',
        'x-cdn' => '/incapsula|imperva/i',
    ];

    /** Block-page text of security plugins and server-side WAFs. */
    private const WAF_BODY_SIGNATURES = [
        'wordfence',
        'mod_security',
        'modsecurity',
        'sucuri website firewall',
        'access denied - sucuri',
        'cloudflare',
        'incapsula incident',
        'request unsuccessful. incapsula',
        'reference&#32;&#35;',
        'solid security',
        'ithemes security',
        'all in one wp security',
        'imunify360',
        'bulletproof security',
        'ninjafirewall',
        'blocked by',
        'the url you requested has been blocked',
        'web page blocked!',
    ];

    /**
     * Extract head + tail slices of a response body for WAF block-page
     * inspection. Some appliance WAFs (notably FortiWeb) inline a ~65 KB
     * base64 header image inside <style> before <title> and <body>, pushing
     * the actual block message past the first 8 KB.
     */
    private static function wafSample(string $body): string
    {
        if (strlen($body) <= self::MAINTENANCE_SAMPLE_CHARS * 2) {
            return $body;
        }

        return substr($body, 0, self::MAINTENANCE_SAMPLE_CHARS)
            ."\n"
            .substr($body, -self::MAINTENANCE_SAMPLE_CHARS);
    }

    /**
     * High-confidence check for WAF appliances (such as FortiWeb) that answer
     * blocked probes with HTTP 500 instead of 403/429. Deliberately strict so
     * a genuine origin 500 error page behind a CDN/WAF is never misclassified
     * as probe_blocked.
     */
    public static function looksLikeWafBlockOn500(string $body): bool
    {
        $sample = self::wafSample($body);

        if (stripos($sample, 'the url you requested has been blocked') !== false) {
            return true;
        }

        return stripos($sample, 'web page blocked!') !== false
            && stripos($sample, 'attack id:') !== false;
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     */
    public static function looksLikeWafBlock(array $headers, string $bodySample): bool
    {
        foreach ($headers as $name => $values) {
            $pattern = self::WAF_HEADERS[strtolower((string) $name)] ?? null;
            if ($pattern === null) {
                continue;
            }
            if ($pattern === '') {
                return true;
            }
            foreach ((array) $values as $value) {
                if (preg_match($pattern, (string) $value) === 1) {
                    return true;
                }
            }
        }

        foreach (self::WAF_BODY_SIGNATURES as $signature) {
            if (stripos($bodySample, $signature) !== false) {
                return true;
            }
        }

        return false;
    }

    public static function hasMaintenanceSignature(string $sample): bool
    {
        foreach (self::MAINTENANCE_SIGNATURES as $signature) {
            if (stripos($sample, $signature) !== false) {
                return true;
            }
        }

        // The page's own title saying "maintenance" (most maintenance
        // plugins and custom maintenance.php pages). A proxy's stock error
        // page is titled "503 Service Unavailable" or similar.
        return preg_match('#<title[^>]*>[^<]*\bmaintenance\b[^<]*</title>#i', $sample) === 1;
    }

    public static function userAgent(): string
    {
        $base = trim((string) config('clockwork.uptime.user_agent', 'ClockworkControl/1.0'));
        if ($base === '') {
            $base = 'ClockworkControl/1.0';
        }

        $contactEmail = trim((string) config('clockwork.operator.contact_email', ''));
        if ($contactEmail !== '' && ! str_contains($base, $contactEmail) && ! str_contains($base, '(+')) {
            return "{$base} (+{$contactEmail})";
        }

        return $base;
    }

    public function probe(string $url, int $timeoutSec = 10, ?string $requireKeyword = null, bool $skipBodyLengthCheck = false): UptimeProbeResult
    {
        $started = microtime(true);

        try {
            // pinnedOptions() runs the public-address check and pins the
            // connection to the addresses it checked (no DNS rebinding
            // between check and connect).
            $pinned = SsrfGuard::pinnedOptions($url);
            $response = Http::timeout($timeoutSec)
                ->withUserAgent(self::userAgent())
                ->withOptions(array_merge($pinned, [
                    'allow_redirects' => [
                        'max' => 5,
                        'strict' => false,
                        'protocols' => ['http', 'https'],
                        'on_redirect' => SsrfGuard::onRedirect(),
                    ],
                    // See class docblock — chain validation is not our job.
                    'verify' => false,
                    // The whole fleet is probed one after another in one
                    // process: keep only the first N bytes of a body so one
                    // site streaming a huge or endless response can't
                    // exhaust memory and stop every later probe. The rest is
                    // read and dropped (not aborted, which would read as a
                    // transport failure). See CappedBodySink.
                    'sink' => CappedBodySink::path(max(65536, (int) config('clockwork.uptime.max_body_bytes', 2 * 1024 * 1024))),
                ]))
                ->get($url);
        } catch (Throwable $e) {
            return UptimeProbeResult::transportFailed($e->getMessage());
        }

        $elapsed = (int) round((microtime(true) - $started) * 1000);
        $status = $response->status();
        $body = $response->body();
        $xRobotsTag = $response->header('X-Robots-Tag') ?: null;

        // 2xx → up (subject to body check for WSOD, fatal errors, and required keyword).
        if ($status >= 200 && $status < 300) {
            // $skipBodyLengthCheck is the site's "skip body check" flag: it
            // now skips the error signatures as well as the length check.
            $bodyFailure = app(HomepageBodyCheck::class)->evaluate($body, $requireKeyword, $skipBodyLengthCheck);
            if ($bodyFailure !== null) {
                return UptimeProbeResult::badStatus($status, $elapsed, $bodyFailure, $body, $xRobotsTag);
            }

            return UptimeProbeResult::success($status, $elapsed, $body, $xRobotsTag);
        }

        // 3xx as final status → up. We follow redirects so 3xx here means redirects
        // stopped or were not followed. The server is responding; skip body checks
        // since redirect stubs are minimal (<title>Moved</title>).
        if ($status >= 300 && $status < 400) {
            return UptimeProbeResult::success($status, $elapsed, $body, $xRobotsTag);
        }

        // Auth-protected sites (HTTP basic auth via .htaccess, IP allowlists,
        // staging gates, WAF challenges) are ALIVE — the server is responding,
        // it just refuses anonymous probes. Treat as up.
        //   - 401: must carry WWW-Authenticate per RFC 7235 §3.1. Servers that
        //     emit 401 without it are malformed; treat those as down so we still
        //     flag a genuinely broken backend.
        //   - 403 from a WAF/CDN/security plugin (recognisable by its headers
        //     or block page): the probe was refused, the site is alive.
        //   - any other 403: the web server itself refused the request. That
        //     is also what an emptied or unreadable docroot looks like
        //     (nginx "directory index forbidden"), so it is not proof of
        //     life. It isn't proof of an outage either — IP allowlists answer
        //     the same way — so it gets the 429 treatment: "probe blocked",
        //     neither up nor down, with an ops notice if it lasts.
        if ($status === 401 && $response->header('WWW-Authenticate') !== '') {
            return UptimeProbeResult::authProtected($status, $elapsed, 'HTTP 401 (auth required)', $body, $xRobotsTag);
        }
        if ($status === 403) {
            if (self::looksLikeWafBlock($response->headers(), self::wafSample($body))
                || ! config('clockwork.uptime.plain_403_is_blocked', true)) {
                return UptimeProbeResult::authProtected($status, $elapsed, 'HTTP 403 (forbidden — likely WAF or allowlist)', $body, $xRobotsTag);
            }

            return UptimeProbeResult::blocked($status, $elapsed, 'HTTP 403 (forbidden by the web server, no WAF signature — probe blocked, or the site\'s files are unreadable)', null, $body, $xRobotsTag);
        }

        // Rate-limited (RFC 6585 §4). A host rate limiter or a security
        // plugin's anti-bot challenge is refusing the probe itself, which
        // tells us nothing about whether real visitors get through. Report it
        // as blocked so the state machine neither opens an outage on it nor
        // treats it as proof the site is up.
        if ($status === 429) {
            // Capped: the header is remote-controlled and the reason lands in
            // a 500-char column.
            $retryAfter = $response->header('Retry-After') !== '' ? mb_substr($response->header('Retry-After'), 0, 64) : null;
            $reason = 'HTTP 429 (rate-limited — probe blocked'.($retryAfter !== null ? " · Retry-After: {$retryAfter}" : '').')';

            return UptimeProbeResult::blocked($status, $elapsed, $reason, $retryAfter, $body, $xRobotsTag);
        }

        // Scheduled maintenance: only on evidence that the site itself is
        // serving a maintenance page (WordPress core's .maintenance response,
        // the Companion's maintenance screen, or a maintenance plugin's
        // page). Retry-After alone proves nothing: reverse proxies and load
        // balancers answer "503 + Retry-After" for a dead backend, and
        // calling that maintenance would hide a real outage (no alert,
        // counted as uptime, an open outage closed). A 503 Control knows it
        // put the site into maintenance for is handled by the state updater.
        if ($status === 503) {
            $rawRetry = $response->header('Retry-After');
            $cleanRetry = $rawRetry !== '' ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawRetry)) : '';
            $retryAfter = $cleanRetry !== '' ? mb_substr($cleanRetry, 0, 64) : null;

            if (self::hasMaintenanceSignature(mb_substr($body, 0, self::MAINTENANCE_SAMPLE_CHARS))) {
                $reason = 'HTTP 503 (scheduled maintenance'.($retryAfter !== null ? " · Retry-After: {$retryAfter}" : '').')';

                return UptimeProbeResult::maintenance($status, $elapsed, $reason, $retryAfter, $body, $xRobotsTag);
            }

            $reason = 'HTTP 503'.($retryAfter !== null ? " (Retry-After: {$retryAfter})" : '');

            return new UptimeProbeResult(false, $status, $elapsed, $reason, $body, $xRobotsTag, retryAfter: $retryAfter);
        }

        if ($status === 500 && self::looksLikeWafBlockOn500($body)) {
            return UptimeProbeResult::blocked($status, $elapsed, 'HTTP 500 (WAF block page — probe blocked)', null, $body, $xRobotsTag);
        }

        return UptimeProbeResult::badStatus($status, $elapsed, "HTTP {$status}", $body, $xRobotsTag);
    }
}
