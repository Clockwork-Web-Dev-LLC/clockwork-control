<?php

namespace App\Services\Security;

use App\Models\Site;
use App\Models\SiteCoreChecksumAllowlist;
use App\Models\SiteSecurityScan;
use Illuminate\Support\Collection;

/**
 * Applies a site's allowlist to a core-checksums scan result. Single source
 * of truth for "which findings still count as issues?" — used both on the
 * per-site security tab and in the fleet-wide /issues counter so the two
 * stay in agreement.
 *
 * Filtering is bucket-aware: an entry with bucket='*' suppresses the path
 * regardless of which list it appears in; bucket='modified' only suppresses
 * 'modified' findings for that path. See SiteCoreChecksumAllowlist for the
 * bucket constants.
 *
 * Content-aware: an entry that recorded the file's sha256 when it was
 * allowlisted only covers a modified/unexpected finding while the scan saw
 * that same content (scan details.file_hashes). A file allowlisted for a
 * host patch that later changes — a backdoor appended to it — counts as a
 * finding again, and so does one the scan could not hash. Entries without
 * a recorded hash (rows from before hashes existed) cover the path until
 * SecurityScanRecorder records one from the next scan (trust on first use).
 */
class CoreChecksumAllowlist
{
    /**
     * Filter the scan's three buckets against the site's allowlist.
     *
     * @return array{
     *   modified: list<string>,
     *   missing: list<string>,
     *   should_not_exist: list<string>,
     *   allowlisted: array{modified: list<string>, missing: list<string>, should_not_exist: list<string>},
     *   has_unallowlisted: bool,
     *   total_unallowlisted: int,
     * }
     */
    public function filter(Site $site, ?SiteSecurityScan $scan): array
    {
        $modified = $this->bucketFromScan($scan, 'modified');
        $missing = $this->bucketFromScan($scan, 'missing');
        $unexpected = $this->bucketFromScan($scan, 'should_not_exist');

        $allowlist = SiteCoreChecksumAllowlist::query()
            ->where('site_id', $site->id)
            ->get();

        $hashes = $this->hashesFromScan($scan);
        $changed = [];

        $partition = function (array $paths, string $bucket) use ($allowlist, $hashes, &$changed): array {
            $out = ['kept' => [], 'allowlisted' => []];
            foreach ($paths as $p) {
                $result = $this->coverage($allowlist, $p, $bucket, $hashes);
                if ($result === 'covered') {
                    $out['allowlisted'][] = $p;
                } else {
                    $out['kept'][] = $p;
                    if ($result === 'changed') {
                        $changed[] = $p;
                    }
                }
            }

            return $out;
        };

        $m = $partition($modified, SiteCoreChecksumAllowlist::BUCKET_MODIFIED);
        $miss = $partition($missing, SiteCoreChecksumAllowlist::BUCKET_MISSING);
        $u = $partition($unexpected, SiteCoreChecksumAllowlist::BUCKET_UNEXPECTED);

        $totalKept = count($m['kept']) + count($miss['kept']) + count($u['kept']);

        return [
            'modified' => $m['kept'],
            'missing' => $miss['kept'],
            'should_not_exist' => $u['kept'],
            'allowlisted' => [
                'modified' => $m['allowlisted'],
                'missing' => $miss['allowlisted'],
                'should_not_exist' => $u['allowlisted'],
            ],
            'has_unallowlisted' => $totalKept > 0,
            'total_unallowlisted' => $totalKept,
            // Allowlisted paths whose content no longer matches what was
            // allowlisted (or could not be hashed this scan).
            'changed_since_allowlisted' => $changed,
        ];
    }

    /**
     * 'covered', 'changed' (an entry matches the path and bucket but not the
     * file's content), or 'none'.
     *
     * @param  Collection<int, SiteCoreChecksumAllowlist>  $entries
     * @param  array<string, string>  $hashes
     */
    private function coverage(Collection $entries, string $path, string $bucket, array $hashes): string
    {
        $result = 'none';
        foreach ($entries as $e) {
            if ($e->path !== $path || ($e->bucket !== $bucket && $e->bucket !== SiteCoreChecksumAllowlist::BUCKET_ANY)) {
                continue;
            }
            if ($bucket === SiteCoreChecksumAllowlist::BUCKET_MISSING || $e->sha256 === null || $e->sha256 === '') {
                return 'covered';
            }
            if (isset($hashes[$path]) && hash_equals((string) $e->sha256, $hashes[$path])) {
                return 'covered';
            }
            $result = 'changed';
        }

        return $result;
    }

    /**
     * @return array<string, string> path => sha256 the scan read
     */
    private function hashesFromScan(?SiteSecurityScan $scan): array
    {
        $hashes = $scan?->details['file_hashes'] ?? [];

        return is_array($hashes) ? array_filter($hashes, fn ($h, $p) => is_string($p) && is_string($h), ARRAY_FILTER_USE_BOTH) : [];
    }

    /**
     * The hash an operator approves when allowlisting $path now: what the
     * site's latest scan read for it, or null when it wasn't hashed (the
     * next scan then records one).
     */
    public function hashForAllowlisting(Site $site, string $path): ?string
    {
        return $this->hashesFromScan($site->latestChecksumScan)[$path] ?? null;
    }

    /**
     * The site IDs whose latest core_checksums scan is "issues_found" but every
     * finding is allowlisted. These rows should be filtered out of the global
     * Issues page so the operator only sees actionable findings.
     *
     * @param  iterable<SiteSecurityScan>  $scans  latest checksum scan per site
     * @return Collection<int, int> site IDs to suppress
     */
    public function suppressedSiteIds(iterable $scans): Collection
    {
        $siteIds = collect($scans)->pluck('site_id')->unique()->values();

        $allowlistBySite = SiteCoreChecksumAllowlist::query()
            ->whereIn('site_id', $siteIds)
            ->get()
            ->groupBy('site_id');

        return collect($scans)
            ->filter(function (SiteSecurityScan $scan) use ($allowlistBySite) {
                $entries = $allowlistBySite->get($scan->site_id, collect());
                $hashes = $this->hashesFromScan($scan);

                foreach (['modified' => SiteCoreChecksumAllowlist::BUCKET_MODIFIED, 'missing' => SiteCoreChecksumAllowlist::BUCKET_MISSING, 'should_not_exist' => SiteCoreChecksumAllowlist::BUCKET_UNEXPECTED] as $detailKey => $bucket) {
                    foreach ($this->bucketFromScan($scan, $detailKey) as $path) {
                        if ($this->coverage($entries, $path, $bucket, $hashes) !== 'covered') {
                            return false;
                        }
                    }
                }

                return true;
            })
            ->pluck('site_id');
    }

    /**
     * Is this exact (site, path, bucket) in the allowlist? Used to dedupe before
     * inserting a new row and to render the "already allowlisted" badge.
     */
    public function isAllowlisted(Site $site, string $path, string $bucket): bool
    {
        return SiteCoreChecksumAllowlist::query()
            ->where('site_id', $site->id)
            ->where('path', $path)
            ->whereIn('bucket', [$bucket, SiteCoreChecksumAllowlist::BUCKET_ANY])
            ->exists();
    }

    /**
     * Validates that `path` was actually flagged in the site's latest
     * core_checksums scan. Prevents an attacker (or a mis-typed URL) from
     * coercing the SSH viewer into reading arbitrary files. Returns the
     * matched bucket name on success, null if the path isn't in the scan.
     */
    /**
     * True for a path that stays inside the directory it is joined to: not
     * absolute, no backslashes or control characters, and no `..` segment.
     *
     * `..` is tested as a whole path segment. A substring test would also
     * reject `shell..php`, which is a perfectly ordinary (and suspicious)
     * filename an operator needs to be able to open.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        return $path !== ''
            && ! str_starts_with($path, '/')
            && ! str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1
            && ! in_array('..', explode('/', $path), true);
    }

    public function bucketForPathInLatestScan(Site $site, string $path): ?string
    {
        if (! self::isSafeRelativePath($path)) {
            return null;
        }

        $scan = $site->latestChecksumScan;
        if (! $scan) {
            return null;
        }

        $checks = [
            'modified' => SiteCoreChecksumAllowlist::BUCKET_MODIFIED,
            'missing' => SiteCoreChecksumAllowlist::BUCKET_MISSING,
            'should_not_exist' => SiteCoreChecksumAllowlist::BUCKET_UNEXPECTED,
        ];

        foreach ($checks as $detailKey => $bucket) {
            if (in_array($path, $this->bucketFromScan($scan, $detailKey), true)) {
                return $bucket;
            }
        }

        return null;
    }

    /**
     * Read one of the three buckets out of the scan's `details` JSON column.
     * Defensive — the column might be missing or null on older rows.
     *
     * @return list<string>
     */
    private function bucketFromScan(?SiteSecurityScan $scan, string $key): array
    {
        if (! $scan) {
            return [];
        }
        $details = $scan->details ?? [];
        $values = $details[$key] ?? [];

        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }
}
