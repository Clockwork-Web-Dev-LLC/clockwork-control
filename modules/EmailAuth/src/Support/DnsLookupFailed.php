<?php

namespace Modules\EmailAuth\Support;

use RuntimeException;

/**
 * A DNS lookup failed (timeout, SERVFAIL, both resolvers unreachable), so
 * nothing is known about the record: it is not the same as the domain
 * having no such record (NXDOMAIN / no data), and must not be reported to
 * anyone as "missing".
 */
class DnsLookupFailed extends RuntimeException
{
    public static function for(string $domain, string $type, ?string $reason): self
    {
        return new self("DNS {$type} lookup for {$domain} failed".($reason ? ": {$reason}" : '.'));
    }
}
