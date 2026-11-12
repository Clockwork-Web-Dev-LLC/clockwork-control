<?php

namespace App\Services\Fail2ban;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Resolves a fleet server's hostname to its public A/AAAA addresses so the
 * fail2ban ignore list can protect servers that are recorded by DNS name
 * rather than by IP. Failures are tolerated: a name that does not resolve
 * simply adds nothing.
 *
 * Unit tests never perform a real DNS lookup: unless fake() has been
 * called, every name resolves to nothing while tests are running.
 */
class HostnameResolver
{
    private const CACHE_SECONDS = 600;

    /** @var array<string, list<string>>|null */
    private static ?array $fake = null;

    /**
     * @param  array<string, list<string>>  $hostToIps
     */
    public static function fake(array $hostToIps): void
    {
        self::$fake = $hostToIps;
    }

    public static function stopFaking(): void
    {
        self::$fake = null;
    }

    /**
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return [];
        }

        if (self::$fake !== null) {
            return self::$fake[$host] ?? [];
        }

        if (app()->runningUnitTests()) {
            return [];
        }

        $cacheKey = 'clockwork.fail2ban.resolve.'.$host;

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return array_values($cached);
            }

            $records = @dns_get_record($host, DNS_A + DNS_AAAA);
            $ips = is_array($records)
                ? array_values(array_unique(array_filter(
                    array_map(static fn (array $r) => $r['ip'] ?? $r['ipv6'] ?? null, $records),
                    static fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false,
                )))
                : [];

            // Only successful answers are cached, so a transient DNS failure
            // is retried on the next build instead of leaving the server
            // unprotected for the whole cache window.
            if ($ips !== []) {
                Cache::put($cacheKey, $ips, self::CACHE_SECONDS);
            }

            return $ips;
        } catch (Throwable) {
            return [];
        }
    }
}
