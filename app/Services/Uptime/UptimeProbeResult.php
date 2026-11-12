<?php

namespace App\Services\Uptime;

/**
 * Value object capturing the outcome of one HTTP probe.
 *
 * - succeeded=true → server responded as alive: a 2xx/3xx, OR a 401 with a
 *   real auth challenge, OR a 403. All three confirm the origin is up; the
 *   `error` field carries a short reason for non-200 cases ("HTTP 401
 *   (auth required)") so the UI can label it.
 * - succeeded=false → status_code is set if we got a response (4xx/5xx),
 *   or null if the request never completed (timeout / DNS / refused / TLS fail).
 *   In either failure case, `error` carries a short human description.
 * - isProbeBlocked=true (always with succeeded=false) → the site answered
 *   HTTP 429: a rate limiter or anti-bot challenge refused the probe. That
 *   says nothing either way about whether real visitors can reach the site,
 *   so UptimeStateUpdater neither counts it as a failure nor as proof of
 *   life (see blocked()).
 */
final class UptimeProbeResult
{
    public function __construct(
        public readonly bool $succeeded,
        public readonly ?int $statusCode,
        public readonly ?int $responseTimeMs,
        public readonly ?string $error,
        public readonly ?string $body = null,
        public readonly ?string $xRobotsTagHeader = null,
        public readonly bool $isMaintenance = false,
        public readonly ?string $retryAfter = null,
        public readonly bool $isProbeBlocked = false,
    ) {}

    public static function success(int $statusCode, int $responseTimeMs, ?string $body = null, ?string $xRobotsTagHeader = null): self
    {
        return new self(true, $statusCode, $responseTimeMs, null, $body, $xRobotsTagHeader);
    }

    /**
     * Origin intentionally in maintenance mode (typically 503 + Retry-After or
     * standard WordPress/plugin maintenance signatures). The server is alive
     * and deliberately in scheduled maintenance.
     */
    public static function maintenance(int $statusCode, int $responseTimeMs, string $reason, ?string $retryAfter = null, ?string $body = null, ?string $xRobotsTagHeader = null): self
    {
        return new self(
            succeeded: true,
            statusCode: $statusCode,
            responseTimeMs: $responseTimeMs,
            error: $reason,
            body: $body,
            xRobotsTagHeader: $xRobotsTagHeader,
            isMaintenance: true,
            retryAfter: $retryAfter,
        );
    }

    /**
     * Auth-protected origin (401 w/ WWW-Authenticate, or 403). The server is
     * alive — it's just refusing anonymous access. We carry the status code
     * AND a short reason so the UI can render "Up — auth required" rather
     * than a plain green tick.
     */
    public static function authProtected(int $statusCode, int $responseTimeMs, string $error, ?string $body = null, ?string $xRobotsTagHeader = null): self
    {
        return new self(true, $statusCode, $responseTimeMs, $error, $body, $xRobotsTagHeader);
    }

    /**
     * The site rate-limited the probe (HTTP 429). Deliberately NOT a success:
     * a host can throttle real visitors too, so this must not set last-up or
     * clear a failure streak. Deliberately NOT a plain failure either: a rate
     * limiter or anti-bot challenge that singles out automated clients would
     * otherwise read as a multi-day outage. The state updater treats it as
     * "no signal" and tracks it separately.
     */
    public static function blocked(int $statusCode, int $responseTimeMs, string $reason, ?string $retryAfter = null, ?string $body = null, ?string $xRobotsTagHeader = null): self
    {
        return new self(
            succeeded: false,
            statusCode: $statusCode,
            responseTimeMs: $responseTimeMs,
            error: $reason,
            body: $body,
            xRobotsTagHeader: $xRobotsTagHeader,
            retryAfter: $retryAfter,
            isProbeBlocked: true,
        );
    }

    public static function badStatus(int $statusCode, int $responseTimeMs, string $error, ?string $body = null, ?string $xRobotsTagHeader = null): self
    {
        return new self(false, $statusCode, $responseTimeMs, $error, $body, $xRobotsTagHeader);
    }

    public static function transportFailed(string $error): self
    {
        return new self(false, null, null, mb_strimwidth($error, 0, 480, '…'));
    }

    /**
     * The request never got an HTTP answer (timeout, DNS, refused, TLS).
     * These are the failures the prober's own network outage produces, so
     * CheckSiteUptime holds them back until it knows the run was healthy.
     */
    public function isTransportFailure(): bool
    {
        return ! $this->succeeded && ! $this->isProbeBlocked && $this->statusCode === null;
    }

    /**
     * True for an "up" probe whose status was 401 or 403 — UI labels the
     * pill "Up — auth required" instead of a bare "Up".
     */
    public function isAuthProtected(): bool
    {
        return $this->succeeded && in_array($this->statusCode, [401, 403], true);
    }

    /**
     * Retained for the Mattermost notifier copy that still flags 401/403 as
     * ambiguous when they fail (e.g. a 401 without WWW-Authenticate, which
     * we now treat as a real failure).
     */
    public function isLikelyWafBlock(): bool
    {
        return in_array($this->statusCode, [401, 403], true);
    }
}
