<?php

namespace App\Services\Security;

use App\Models\ActionLog;
use App\Models\SiteCoreChecksumAllowlist;
use App\Models\SiteSecurityScan;
use App\Services\ActionLog\ActionLogger;
use App\Services\Chat\ChatNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Single chokepoint for persisting a SecurityScanResult: writes one
 * site_security_scans row + one action_logs row via ActionLogger. Same role
 * `WpPluginDetector::detect()`'s tail plays today — concentrate the write
 * pattern so the artisan commands stay slim.
 *
 * The action_logs row records "we ran a scan on <site>" — one row per scan,
 * not one per finding. The Recent activity card surfaces it; the cross-site
 * maintenance-history page (planned) will too.
 *
 * Also the chokepoint for the clean → malware-hit alert: every scan type
 * that can set has_malware_hit (SiteCheck, Companion in-WP probe) flows
 * through record(), so the transition check lives here once rather than
 * being duplicated in each artisan command. The Companion probe's
 * new-PHP-in-uploads notice lives here for the same reason.
 */
class SecurityScanRecorder
{
    public function __construct(
        private readonly ActionLogger $logger,
        private readonly CoreChecksumAllowlist $allowlist,
        private readonly ChatNotifier $chat,
    ) {}

    public function record(SecurityScanResult $r): SiteSecurityScan
    {
        $now = Carbon::now();

        // Stamp a core_checksums row as clean when every finding it carries is
        // already covered by the site's allowlist. Without this, the Security
        // tab's Card said "Clean (allowlisted)" (it filters at render time)
        // while the same scan's row in the history table said "Issues found"
        // — same data, two different verdicts. Other scan types are passed
        // through unchanged; only core_checksums uses the allowlist.
        $effectiveStatus = $r->status;
        $effectiveSummary = $r->summary;
        if (
            $r->scanType === SiteSecurityScan::TYPE_CORE_CHECKSUMS
            && $r->status === SiteSecurityScan::STATUS_ISSUES_FOUND
            && $r->modifiedFilesCount > 0
        ) {
            $proxy = new SiteSecurityScan([
                'site_id' => $r->site->id,
                'scan_type' => $r->scanType,
                'status' => $r->status,
                'details' => $r->details,
            ]);
            $filtered = $this->allowlist->filter($r->site, $proxy);
            if (! $filtered['has_unallowlisted']) {
                $effectiveStatus = SiteSecurityScan::STATUS_CLEAN;
                $effectiveSummary = 'All core files match WordPress.org checksums (every finding allowlisted).';
            }
        }

        // Captured before the new row exists so it's genuinely the PREVIOUS
        // scan of this type for this site — used below to alert only on the
        // clean → malware-hit transition, not on every re-scan of a site
        // that's still infected. Failed scans are skipped: they carry no
        // verdict (has_malware_hit is always false on them), so counting one
        // as "clean" would re-alert on the next hit after every transport
        // outage.
        $previous = SiteSecurityScan::query()
            ->where('site_id', $r->site->id)
            ->where('scan_type', $r->scanType)
            ->where('status', '!=', SiteSecurityScan::STATUS_FAILED)
            ->orderByDesc('scanned_at')
            ->orderByDesc('id')
            ->first();
        $previouslyHadMalwareHit = (bool) $previous?->has_malware_hit;

        $row = SiteSecurityScan::create([
            'site_id' => $r->site->id,
            'scan_type' => $r->scanType,
            'scanned_at' => $now,
            'status' => $effectiveStatus,
            'has_malware_hit' => $r->hasMalwareHit,
            'blacklist_hit' => $r->blacklistHit,
            'modified_files_count' => $r->modifiedFilesCount,
            'summary' => $effectiveSummary,
            'details' => $r->details,
            'error' => $r->error,
            'elapsed_ms' => $r->elapsedMs,
        ]);

        if ($r->scanType === SiteSecurityScan::TYPE_CORE_CHECKSUMS) {
            $this->recordFirstAllowlistHashes($r);
        }

        if ($r->hasMalwareHit && ! $previouslyHadMalwareHit) {
            try {
                $this->chat->malwareFindingDetected($r->site, $row);
            } catch (Throwable $e) {
                Log::warning('security_scan.malware_alert_failed', [
                    'site_id' => $r->site->id,
                    'scan_id' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($r->scanType === SiteSecurityScan::TYPE_COMPANION_MALWARE && ! $r->isFailed()) {
            $this->notifyNewPhpInUploads($r, $previous, $row);
        }

        // Forward the operator-actionable subset of the full scan details
        // into the action_log payload so that Companion's Security page can
        // expand each row to show kind/path/evidence per finding (mirrors the
        // disclosure UI on the agency-side Security tab). Bounded by the
        // scanner's MAX_FINDINGS so the JSON payload stays under the
        // Companion endpoint's body limit; safer than blasting the entire
        // SecurityScanResult::$details across the wire.
        $detailsPayload = [
            'scan_id' => $row->id,
            'status' => $r->status,
            'has_malware_hit' => $r->hasMalwareHit,
            'blacklist_hit' => $r->blacklistHit,
            'modified_files_count' => $r->modifiedFilesCount,
        ];

        $scanDetails = is_array($r->details) ? $r->details : [];
        if (isset($scanDetails['transport'])) {
            $detailsPayload['transport'] = $scanDetails['transport'];
        }
        if (isset($scanDetails['scanned_files_count'])) {
            $detailsPayload['scanned_files_count'] = $scanDetails['scanned_files_count'];
        }
        if (! empty($scanDetails['scan_aborted'])) {
            $detailsPayload['scan_aborted'] = (bool) $scanDetails['scan_aborted'];
            $detailsPayload['abort_reason'] = $scanDetails['abort_reason'] ?? null;
        }
        if (! empty($scanDetails['findings']) && is_array($scanDetails['findings'])) {
            $detailsPayload['findings'] = $scanDetails['findings'];
        }

        $this->logger->record(
            actionType: ActionLog::TYPE_SECURITY_SCAN,
            summary: $effectiveSummary ?? ucfirst(str_replace('_', ' ', $r->scanType)).' scan completed.',
            site: $r->site,
            target: $r->scanType,
            details: $detailsPayload,
            ok: ! $r->isFailed(),
            error: $r->error,
            elapsedMs: $r->elapsedMs,
            actor: 'system',
            ranAt: $now,
        );

        return $row;
    }

    /**
     * Allowlist entries from before content hashes existed have none. Take
     * the first hash a scan reads for such a path as the approved content
     * (trust on first use); from then on a change to the file is reported.
     */
    private function recordFirstAllowlistHashes(SecurityScanResult $r): void
    {
        $hashes = $r->details['file_hashes'] ?? null;
        if (! is_array($hashes) || $hashes === []) {
            return;
        }

        $buckets = [
            SiteCoreChecksumAllowlist::BUCKET_MODIFIED => (array) ($r->details['modified'] ?? []),
            SiteCoreChecksumAllowlist::BUCKET_UNEXPECTED => (array) ($r->details['should_not_exist'] ?? []),
        ];

        $entries = SiteCoreChecksumAllowlist::query()
            ->where('site_id', $r->site->id)
            ->whereNull('sha256')
            ->whereIn('path', array_keys($hashes))
            ->get();

        foreach ($entries as $entry) {
            $hash = $hashes[$entry->path] ?? null;
            if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
                continue;
            }
            $inBucket = $entry->bucket === SiteCoreChecksumAllowlist::BUCKET_ANY
                ? in_array($entry->path, array_merge(...array_values($buckets)), true)
                : in_array($entry->path, $buckets[$entry->bucket] ?? [], true);
            if ($inBucket) {
                $entry->forceFill(['sha256' => $hash, 'sha256_recorded_at' => Carbon::now()])->save();
            }
        }
    }

    /**
     * php_in_uploads is a review-tier finding, so it never sets
     * has_malware_hit and the clean → hit alert above never covers it. A
     * PHP file newly dropped into uploads is still the most common sign of
     * a compromise, so post a notice for each path the previous non-failed
     * scan of this site did not report. Paths are compared normalized
     * (CompanionMalwareScanner::normalizeFindingPath), so older rows that
     * stored absolute paths don't make known files look new, and each file
     * alerts once — on the scan where it first appears — while long-standing
     * files stay quiet. With no earlier scan to compare against, every path
     * counts as new: nobody has reviewed them yet.
     */
    private function notifyNewPhpInUploads(SecurityScanResult $r, ?SiteSecurityScan $previous, SiteSecurityScan $row): void
    {
        $normalize = CompanionMalwareScanner::findingPathNormalizer($r->site);

        $current = $this->uploadsPhpPaths($r->details['findings'] ?? null, $normalize);
        if ($current === []) {
            return;
        }

        $before = $previous !== null
            ? $this->uploadsPhpPaths($previous->details['findings'] ?? null, $normalize)
            : [];

        $new = array_values(array_diff($current, $before));
        if ($new === []) {
            return;
        }

        try {
            $this->chat->phpInUploadsDetected($r->site, $row, $new);
        } catch (Throwable $e) {
            Log::warning('security_scan.php_in_uploads_alert_failed', [
                'site_id' => $r->site->id,
                'scan_id' => $row->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  \Closure(string): string  $normalize
     * @return list<string> unique normalized php_in_uploads paths
     */
    private function uploadsPhpPaths(mixed $findings, \Closure $normalize): array
    {
        if (! is_array($findings)) {
            return [];
        }

        $paths = [];
        foreach ($findings as $f) {
            if (! is_array($f) || ($f['kind'] ?? null) !== 'php_in_uploads') {
                continue;
            }
            $path = is_string($f['path'] ?? null) ? $normalize($f['path']) : '';
            if ($path !== '') {
                $paths[$path] = true;
            }
        }

        // strval: PHP turns numeric-string array keys into ints.
        return array_map('strval', array_keys($paths));
    }
}
