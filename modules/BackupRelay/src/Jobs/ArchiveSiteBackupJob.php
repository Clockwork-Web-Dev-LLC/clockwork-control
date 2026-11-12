<?php

namespace Modules\BackupRelay\Jobs;

use App\Models\Site;
use App\Models\SiteBackup;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\BackupRelay\Services\GlacierUploader;
use Modules\BackupRelay\Services\RelayAttemptRecorder;
use Modules\Core\Contracts\BackupRef;
use Modules\Core\Contracts\BackupRelayAdapter;
use Modules\Core\Contracts\DirectS3BackupRelayAdapter;
use Modules\Core\Contracts\HostingProvider;
use RuntimeException;
use Throwable;

class ArchiveSiteBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 360;

    public int $tries = 1;

    public function __construct(
        public Site|int $site,
        public bool $force = false,
    ) {}

    /**
     * Execute the archival job for the site.
     *
     * @return string 'archived' | 'skipped'
     */
    public function handle(GlacierUploader $uploader): string
    {
        $site = $this->site instanceof Site ? $this->site : Site::query()->findOrFail($this->site);

        try {
            return $this->archive($site, $uploader);
        } catch (Throwable $e) {
            // Keep the failure on the site row so it is visible without log
            // access. Queued runs never reach RunBackupRelayNow's own catch.
            RelayAttemptRecorder::recordFailure($site, $e->getMessage());

            throw $e;
        }
    }

    /**
     * @return string 'archived' | 'skipped'
     */
    private function archive(Site $site, GlacierUploader $uploader): string
    {
        $host = $site->host();
        if (! $host->supports(HostingProvider::CAP_BACKUP_RELAY)) {
            Log::info("BackupRelay: Provider {$host->id()} does not support CAP_BACKUP_RELAY for {$site->domain}.");

            return 'skipped';
        }

        $adapter = $host->backupRelayAdapter();
        if ($adapter === null) {
            Log::warning("BackupRelay: No backup relay adapter for {$host->id()} on {$site->domain}.");

            return 'skipped';
        }

        $ref = $adapter->latestBackupRef($site);
        if ($ref === null) {
            Log::info("BackupRelay: No backup found to archive for {$site->domain}.");

            return 'skipped';
        }

        $frequency = $site->backupRelayFrequency();

        if (! $this->force && $site->backup_relay_last_archived_at !== null) {
            if ($frequency === 'daily') {
                if ($site->backup_relay_last_archived_at->isSameDay(now())) {
                    Log::info("BackupRelay: Site {$site->domain} already archived today, skipping.");

                    return 'skipped';
                }
            } else {
                $minIntervalHours = $site->backupRelayMinIntervalHours();
                $hoursSinceLast = (int) now()->diffInHours($site->backup_relay_last_archived_at);
                if ($hoursSinceLast < $minIntervalHours) {
                    Log::info("BackupRelay: Site {$site->domain} archived {$hoursSinceLast}h ago (frequency={$frequency}, min={$minIntervalHours}h), skipping.");

                    return 'skipped';
                }
            }
        }

        $destinationKey = $this->destinationKey($adapter, $site, $ref);

        $disk = Storage::disk($uploader->diskName());
        if ($this->objectExists($disk, $destinationKey) && ! $this->discardIfEmpty($disk, $destinationKey, $site)) {
            // Direct-to-S3: a leftover object from a timed-out HMAC request is
            // success — mark archived so retries do not mint a second key.
            // Host-stream adapters keep the previous skip (already uploaded).
            // An empty leftover was deleted above and is uploaded again.
            if ($adapter instanceof DirectS3BackupRelayAdapter) {
                $this->markArchived($site, [
                    'size_bytes' => $this->objectSize($disk, $destinationKey),
                ], $disk, $destinationKey);
                Log::info("BackupRelay: {$destinationKey} already in S3 for {$site->domain}; treating as archived.");

                return 'archived';
            }

            Log::info("BackupRelay: Backup {$destinationKey} already exists in S3 for {$site->domain}, skipping.");

            return 'skipped';
        }

        if (
            ! $this->force
            && $site->backup_relay_last_archived_at !== null
            && $ref->createdAt->getTimestamp() <= $site->backup_relay_last_archived_at->getTimestamp()
        ) {
            $refDateStr = $ref->createdAt->format(DateTimeInterface::ATOM);
            $lastArchivedStr = $site->backup_relay_last_archived_at->toIso8601String();
            Log::info("BackupRelay: Backup from {$refDateStr} is not newer than last archived ({$lastArchivedStr}) for {$site->domain}, skipping.");

            return 'skipped';
        }

        if ($adapter instanceof DirectS3BackupRelayAdapter) {
            $presigned = $uploader->presignedUploadUrl($destinationKey, ttlMinutes: 120);
            $directResult = $adapter->uploadDirectToS3($site, $destinationKey, $presigned);
            if (! ($directResult['ok'] ?? false)) {
                $errorMsg = (string) ($directResult['error'] ?? 'Direct S3 upload failed');

                // Timed-out request (or upstream 502/504/524 while ignore_user_abort(true)
                // continues uploading in the background on the WP host) may still complete
                // the PUT to S3. Check immediately, and in production poll briefly when
                // the failure was a gateway/curl timeout.
                $isGatewayTimeout = (bool) preg_match('/\b(502|504|524)\b|timed out|cURL error 28/i', $errorMsg);
                $maxChecks = ($isGatewayTimeout && ! app()->runningUnitTests()) ? 6 : 1;

                for ($attempt = 1; $attempt <= $maxChecks; $attempt++) {
                    if ($this->objectExists($disk, $destinationKey) && ($this->objectSize($disk, $destinationKey) ?? 0) > 0) {
                        $this->markArchived($site, [
                            'size_bytes' => $this->objectSize($disk, $destinationKey),
                            'sha256' => $directResult['sha256'] ?? null,
                            'manifest' => $directResult['manifest'] ?? null,
                        ], $disk, $destinationKey);
                        Log::warning("BackupRelay: Companion reported failure for {$site->domain} but {$destinationKey} exists in S3 (attempt {$attempt}); treating as archived.");

                        return 'archived';
                    }
                    if ($attempt < $maxChecks) {
                        sleep(10);
                    }
                }

                throw new RuntimeException("BackupRelay: Failed direct backup for {$site->domain}: {$errorMsg}");
            }

            // The site saying ok:true is not proof the object landed. Every
            // archive marked here becomes a site_backups row, and the client
            // report says that day was backed up off-site, so check it is
            // really there, non-empty, and the size the site sent.
            $storedBytes = $this->requireStoredObject($disk, $destinationKey, $site, $ref, isset($directResult['size_bytes']) ? (int) $directResult['size_bytes'] : null);

            $this->markArchived($site, [
                'size_bytes' => $storedBytes,
                'sha256' => $directResult['sha256'] ?? null,
                'manifest' => $directResult['manifest'] ?? null,
            ], $disk, $destinationKey);
        } else {
            $stream = $adapter->openBackupStream($site, $ref);
            if ($stream === null) {
                throw new RuntimeException("BackupRelay: Failed to open backup stream for {$site->domain} ({$ref->externalId}).");
            }

            try {
                $uploader->uploadStream($stream, $destinationKey, [
                    'Metadata' => [
                        'site_id' => (string) $site->id,
                        'domain' => (string) $site->domain,
                        'provider' => (string) $ref->provider,
                        'external_id' => (string) $ref->externalId,
                        'created_at' => $ref->createdAt->format(DateTimeInterface::ATOM),
                    ],
                ]);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            // A download that stalls past the stream timeout ends early
            // without an error, so a truncated copy would otherwise be
            // stored as the backup. Only SpinupWP reports the source's exact
            // size (its S3 listing); Pressable's is parsed from a rounded,
            // human-readable title and can't be compared byte for byte.
            $expectedBytes = $ref->provider === Site::HOSTING_PROVIDER_SPINUPWP ? $ref->sizeBytes : null;
            $uploadedBytes = $this->requireStoredObject($disk, $destinationKey, $site, $ref, $expectedBytes);

            $this->markArchived($site, [
                'size_bytes' => $uploadedBytes,
            ]);
        }

        Log::info("BackupRelay: Successfully archived {$site->domain} ({$ref->externalId}) to {$destinationKey}.");

        return 'archived';
    }

    private function destinationKey(BackupRelayAdapter $adapter, Site $site, BackupRef $ref): string
    {
        $archivePrefix = rtrim((string) config('clockwork.backup_relay.archive_prefix', 'archives'), '/');
        $dateStr = $ref->createdAt->format('Y-m-d');

        if ($adapter instanceof DirectS3BackupRelayAdapter) {
            if ($this->force) {
                return "{$archivePrefix}/{$site->domain}/".now()->format('Y-m-d_H-i-s').'.zip';
            }

            return "{$archivePrefix}/{$site->domain}/".now()->format('Y-m-d').'.zip';
        }

        $cleanId = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $ref->externalId);
        if ($this->force) {
            return "{$archivePrefix}/{$site->domain}/{$dateStr}_{$cleanId}_".now()->format('His').'.archive';
        }

        return "{$archivePrefix}/{$site->domain}/{$dateStr}_{$cleanId}.archive";
    }

    /**
     * When $disk and $destinationKey are given and a sha256 or manifest is present,
     * also writes the sidecars ({key}.sha256.json and {key}.manifest.json).
     *
     * @param  array{size_bytes?: int|null, sha256?: string|null, manifest?: array<string, mixed>|null}  $meta
     */
    private function markArchived(Site $site, array $meta = [], mixed $disk = null, ?string $destinationKey = null): void
    {
        $updates = [
            'backup_relay_last_archived_at' => now(),
            ...RelayAttemptRecorder::successAttributes(),
        ];

        if (array_key_exists('size_bytes', $meta) && $meta['size_bytes'] !== null) {
            $updates['backup_relay_last_size_bytes'] = (int) $meta['size_bytes'];
        }

        // The stored hash describes the newest archive only. When this archive
        // came without one, clear it: keeping the previous archive's hash would
        // pair it with the new key, and restore would fail the checksum.
        $sha = isset($meta['sha256']) ? trim((string) $meta['sha256']) : '';
        $updates['backup_relay_last_sha256'] = $sha !== '' ? $sha : null;

        $manifest = isset($meta['manifest']) && is_array($meta['manifest']) ? $meta['manifest'] : null;
        if ($manifest !== null) {
            $updates['backup_relay_last_manifest'] = $manifest;
        }

        $site->update($updates);

        if ($sha !== '' && $disk !== null && $destinationKey !== null) {
            $this->writeSha256Sidecar($disk, $destinationKey, $sha, (int) ($meta['size_bytes'] ?? 0));
        }

        if ($manifest !== null && $disk !== null && $destinationKey !== null) {
            $this->writeManifestSidecar($disk, $destinationKey, $manifest);
        }

        if ($destinationKey !== null) {
            $this->recordSiteBackup($site, $destinationKey, (int) ($meta['size_bytes'] ?? 0), $manifest);
        }
    }

    private function writeManifestSidecar(mixed $disk, string $destinationKey, array $manifest): void
    {
        try {
            $sidecarKey = "{$destinationKey}.manifest.json";
            $payload = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $disk->put($sidecarKey, $payload);
        } catch (Throwable $e) {
            Log::warning("BackupRelay: Failed writing manifest sidecar for {$destinationKey}: {$e->getMessage()}");
        }
    }

    private function recordSiteBackup(Site $site, string $destinationKey, int $sizeBytes, ?array $manifest): void
    {
        try {
            $isManual = (bool) preg_match('/\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}/', basename($destinationKey));
            SiteBackup::query()->updateOrCreate(
                [
                    'site_id' => $site->id,
                    'source' => SiteBackup::SOURCE_S3_ARCHIVE,
                    'kind' => SiteBackup::KIND_FULL,
                    'external_ref' => $destinationKey,
                ],
                [
                    'backup_at' => now(),
                    'bytes' => $sizeBytes > 0 ? $sizeBytes : null,
                    'is_manual' => $isManual,
                    'manifest' => $manifest,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]
            );
        } catch (Throwable $e) {
            Log::warning("BackupRelay: Failed creating SiteBackup record for {$site->domain}: {$e->getMessage()}");
        }
    }

    /**
     * The archived object's size, after checking it exists, is not empty
     * and, when the source said how big it is, matches that. Otherwise the
     * object is deleted (so a retry uploads it again rather than treating
     * the bad copy as done) and the archive fails.
     */
    private function requireStoredObject(mixed $disk, string $destinationKey, Site $site, BackupRef $ref, ?int $expectedBytes): int
    {
        $problem = null;
        $size = null;
        if (! $this->objectExists($disk, $destinationKey)) {
            $problem = 'the object is not in storage';
        } else {
            $size = $this->objectSize($disk, $destinationKey);
            if ($size === null) {
                $problem = 'its size could not be read';
            } elseif ($size <= 0) {
                $problem = 'it is empty (0 bytes)';
            } elseif ($expectedBytes !== null && $expectedBytes > 0 && $size !== $expectedBytes) {
                $problem = "it is {$size} bytes but the source reported {$expectedBytes} (incomplete transfer)";
            }
        }

        if ($problem === null && $size !== null) {
            return $size;
        }

        if ($size !== null) {
            try {
                $disk->delete($destinationKey);
            } catch (Throwable) {
                // Best-effort cleanup; the next run checks the object again.
            }
        }

        throw new RuntimeException("BackupRelay: Refusing to mark {$site->domain} ({$ref->externalId}) archived: {$problem} at {$destinationKey}.");
    }

    /**
     * Delete an empty object left at the destination (a failed earlier
     * upload), so it is uploaded again instead of counting as a backup.
     *
     * @return bool whether it was empty and removed
     */
    private function discardIfEmpty(mixed $disk, string $destinationKey, Site $site): bool
    {
        if (($this->objectSize($disk, $destinationKey) ?? 1) > 0) {
            return false;
        }

        try {
            $disk->delete($destinationKey);
        } catch (Throwable) {
            // Best-effort; requireStoredObject() still refuses an empty one.
        }
        Log::warning("BackupRelay: Removed an empty leftover object {$destinationKey} for {$site->domain}; uploading again.");

        return true;
    }

    /**
     * S3 object presence can change between calls (Companion PUT during this
     * request, leftover from a timed-out HMAC). Not a pure lookup.
     *
     * @phpstan-impure
     */
    private function objectExists(mixed $disk, string $destinationKey): bool
    {
        try {
            return $disk->exists($destinationKey);
        } catch (Throwable) {
            return false;
        }
    }

    private function objectSize(mixed $disk, string $destinationKey): ?int
    {
        try {
            return $disk->size($destinationKey);
        } catch (Throwable) {
            return null;
        }
    }

    private function writeSha256Sidecar(mixed $disk, string $destinationKey, string $sha256, int $sizeBytes): void
    {
        try {
            $sidecarKey = "{$destinationKey}.sha256.json";
            $payload = json_encode([
                'sha256' => $sha256,
                'size_bytes' => $sizeBytes,
                'created_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            $disk->put($sidecarKey, $payload);
        } catch (Throwable $e) {
            Log::warning("BackupRelay: Failed writing sha256 sidecar for {$destinationKey}: {$e->getMessage()}");
        }
    }
}
