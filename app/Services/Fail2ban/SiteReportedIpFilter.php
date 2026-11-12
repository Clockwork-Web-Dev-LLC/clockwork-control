<?php

namespace App\Services\Fail2ban;

use App\Models\Site;
use Illuminate\Support\Facades\Log;

/**
 * Cleans the lockout / block rows a site reports before Control acts on
 * them. Sites are not trusted input: an old plugin version, a misconfigured
 * proxy or a compromised site can report anything, and every row can end
 * up as an all-ports firewall ban.
 *
 * - `ip` must be a valid, publicly routable address. A private or reserved
 *   address is never the visitor (it is a proxy or load balancer in front
 *   of the site), and banning it would cut the site off from its own front
 *   end. Anything else that fails validation (including values too long for
 *   the 45-character column) is dropped.
 * - At most `clockwork.bans.max_lockouts_per_site` rows are accepted from one
 *   site per pull; the rest are dropped and the overflow is logged.
 */
class SiteReportedIpFilter
{
    public const DEFAULT_MAX_PER_SITE = 200;

    /**
     * @template T of array{ip: mixed}
     *
     * @param  array<int, T>  $rows
     * @return array<int, T>
     */
    public function filter(array $rows, Site $site, string $source): array
    {
        $max = (int) config('clockwork.bans.max_lockouts_per_site', self::DEFAULT_MAX_PER_SITE);
        if ($max < 1) {
            $max = self::DEFAULT_MAX_PER_SITE;
        }

        $accepted = [];
        $invalid = 0;
        $overflow = 0;

        foreach ($rows as $row) {
            $ip = is_array($row) && is_scalar($row['ip'] ?? null) ? trim((string) $row['ip']) : '';

            if (! self::isBannable($ip)) {
                $invalid++;

                continue;
            }

            if (count($accepted) >= $max) {
                $overflow++;

                continue;
            }

            $row['ip'] = $ip;
            $accepted[] = $row;
        }

        if ($invalid > 0) {
            Log::warning("{$source}.pull.invalid_ips_dropped", [
                'site' => $site->domain,
                'dropped' => $invalid,
            ]);
        }

        if ($overflow > 0) {
            Log::warning("{$source}.pull.per_site_cap_exceeded", [
                'site' => $site->domain,
                'reported' => count($accepted) + $overflow,
                'accepted' => count($accepted),
                'dropped' => $overflow,
                'cap' => $max,
            ]);
        }

        return $accepted;
    }

    public static function isBannable(string $ip): bool
    {
        return $ip !== ''
            && strlen($ip) <= 45
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
