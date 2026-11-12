<?php

namespace App\Services\Fail2ban;

use App\Models\Server;
use App\Services\Cloudflare\CloudflareDetector;

/**
 * Produces the value of fail2ban's `ignoreip` directive — IPs/CIDRs that
 * the daemon must never ban regardless of how many lockouts they trigger.
 *
 * Sources, all load-bearing:
 *
 * 1. Cloudflare's published edge IP ranges. Without this, CF-proxied sites
 *    end up with their CF edge IPs banned (LLAR sees REMOTE_ADDR which is
 *    the CF edge, not the visitor) and the site flaps with 521s.
 * 2. Every server in our own fleet's public IP. Without this, one of our
 *    servers calling another (wp-cron callback, internal API, etc.) can
 *    rack up lockouts and ban itself out of the fleet. Servers recorded by
 *    DNS name are resolved (A + AAAA); a name that fails to resolve adds
 *    nothing rather than breaking the list.
 * 3. Control's own egress IPs (config clockwork.bans.control_egress_ips).
 *    Lockouts are reported by the sites themselves, so without this a site
 *    (or anyone who can trip its login limiter from Control's address)
 *    could get Control banned on every port of every server.
 *
 * NOTE: we do NOT whitelist all of DigitalOcean. Attackers rent DO droplets
 * too, so a blanket DO whitelist would be dangerous. Only IPs we own.
 *
 * Always includes the standard loopback entries (127.0.0.1/8 + ::1/128)
 * which fail2ban normally has by default but we set explicitly so the
 * directive is self-contained.
 */
class IgnoreIpListBuilder
{
    public function __construct(
        private readonly CloudflareDetector $cf,
        private readonly HostnameResolver $resolver,
    ) {}

    /**
     * Build the full whitelist as a flat array of CIDRs and IPs.
     *
     * @return array<int, string>
     */
    public function build(): array
    {
        $entries = ['127.0.0.1/8', '::1'];

        foreach ($this->cf->ranges() as $cidr) {
            $entries[] = $cidr;
        }
        foreach ($this->cf->rangesV6() as $cidr) {
            $entries[] = $cidr;
        }

        // Every non-ignored server's public address. hostname is the public
        // IP for SpinupWP-managed boxes per architecture decision #1, but some
        // providers record a DNS name instead — resolve those.
        $hostnames = Server::query()
            ->monitored()
            ->pluck('hostname')
            ->filter(fn ($h) => is_string($h) && trim($h) !== '')
            ->map(fn (string $h) => trim($h))
            ->unique()
            ->values()
            ->all();

        foreach ($hostnames as $hostname) {
            if (filter_var($hostname, FILTER_VALIDATE_IP)) {
                $entries[] = $hostname;

                continue;
            }

            foreach ($this->resolver->resolve($hostname) as $ip) {
                $entries[] = $ip;
            }
        }

        foreach ((array) config('clockwork.bans.control_egress_ips', []) as $entry) {
            if (is_string($entry) && self::isValidEntry(trim($entry))) {
                $entries[] = trim($entry);
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * An exact IPv4/IPv6 address, or a CIDR block with a sane prefix length.
     */
    private static function isValidEntry(string $entry): bool
    {
        if (! str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$subnet, $mask] = explode('/', $entry, 2);
        if (! ctype_digit($mask)) {
            return false;
        }

        $max = filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32
            : (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : 0);

        return $max > 0 && (int) $mask >= 1 && (int) $mask <= $max;
    }

    /**
     * Render as the single space-separated string that goes into the
     * `ignoreip = ...` line of the jail config.
     */
    public function render(): string
    {
        return implode(' ', $this->build());
    }
}
