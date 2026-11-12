<?php

namespace Modules\EmailAuth\Services;

use Modules\EmailAuth\Contracts\DnsTxtResolver;
use Modules\EmailAuth\Support\DnsLookupFailed;
use Throwable;

class NativeDnsTxtResolver implements DnsTxtResolver
{
    public function query(string $domain, string $type = 'TXT'): array
    {
        $domain = strtolower(trim($domain));
        $upperType = strtoupper($type);

        $dnsType = match ($upperType) {
            'TXT' => DNS_TXT,
            'MX' => DNS_MX,
            default => DNS_ANY,
        };

        try {
            $rawRecords = @dns_get_record($domain, $dnsType);

            if ($rawRecords === false) {
                return [
                    'status' => self::STATUS_ERROR,
                    'records' => [],
                    'error' => 'Native DNS resolution failed',
                ];
            }

            if (empty($rawRecords)) {
                return [
                    'status' => self::STATUS_NO_DATA,
                    'records' => [],
                    'error' => null,
                ];
            }

            $records = [];
            foreach ($rawRecords as $rec) {
                if ($upperType === 'TXT' && isset($rec['txt'])) {
                    // In PHP dns_get_record, 'entries' array contains split strings if present
                    if (! empty($rec['entries'])) {
                        $records[] = implode('', $rec['entries']);
                    } else {
                        $records[] = (string) $rec['txt'];
                    }
                } elseif ($upperType === 'MX' && isset($rec['target'])) {
                    $records[] = [
                        'priority' => (int) ($rec['pri'] ?? 0),
                        'target' => rtrim((string) $rec['target'], '.'),
                    ];
                }
            }

            if (empty($records)) {
                return [
                    'status' => self::STATUS_NO_DATA,
                    'records' => [],
                    'error' => null,
                ];
            }

            return [
                'status' => self::STATUS_OK,
                'records' => $records,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'status' => self::STATUS_ERROR,
                'records' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    public function resolveTxt(string $domain): array
    {
        return $this->recordsOrFail($domain, 'TXT');
    }

    public function resolveMx(string $domain): array
    {
        return $this->recordsOrFail($domain, 'MX');
    }

    /**
     * A failed lookup is not an empty answer: reporting it as one recorded
     * "no SPF, no DMARC, no MX" for every domain whenever the resolver timed out.
     *
     * @return array<int, mixed>
     */
    private function recordsOrFail(string $domain, string $type): array
    {
        $res = $this->query($domain, $type);
        if ($res['status'] === self::STATUS_ERROR) {
            throw DnsLookupFailed::for($domain, $type, $res['error']);
        }

        return $res['status'] === self::STATUS_OK ? $res['records'] : [];
    }
}
