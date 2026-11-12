<?php

namespace Tests\Feature\BackupRelay;

use App\Models\Site;
use App\Models\SiteBackup;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\BackupRelay\Jobs\ArchiveSiteBackupJob;
use Modules\BackupRelay\Services\CompanionBackupRelayAdapter;
use Modules\BackupRelay\Services\GlacierUploader;
use Modules\Core\Contracts\DirectS3BackupRelayAdapter;
use Modules\Core\Contracts\HostingProvider;

/**
 * A Companion /backup/create that really PUTs a $bytes-long object to the
 * key it was given (unless $store is false), then reports $response.
 *
 * @param  array<string, mixed>  $response
 */
function companionRelayStoresObject(int $bytes, array $response, bool $store = true): \Closure
{
    return function ($request) use ($bytes, $response, $store) {
        if ($store) {
            Storage::disk('s3-backup-relay')->put((string) $request->data()['destination_key'], str_repeat('z', $bytes));
        }

        return Http::response($response, 200);
    };
}

describe('Companion Backup Relay (S3 Glacier Instant Retrieval)', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        Storage::fake('s3-backup-relay');
        Carbon::setTestNow(Carbon::parse('2026-09-11 15:00:00'));
    });

    afterEach(function () {
        Carbon::setTestNow();
    });

    it('confirms CustomHostingProvider supports CAP_BACKUP_RELAY and provides CompanionBackupRelayAdapter', function () {
        $site = Site::factory()->custom()->create();
        $host = $site->host();

        expect($host->supports(HostingProvider::CAP_BACKUP_RELAY))->toBeTrue()
            ->and($host->backupRelayAdapter())->toBeInstanceOf(CompanionBackupRelayAdapter::class)
            ->and($host->backupRelayAdapter())->toBeInstanceOf(DirectS3BackupRelayAdapter::class);
    });

    it('generates presigned upload URL with GLACIER_IR header for Companion to send', function () {
        $uploader = new GlacierUploader('s3-backup-relay');
        $uploadData = $uploader->presignedUploadUrl('archives/example.com/2026-09-11.zip');

        expect($uploadData)->toBeArray()
            ->and($uploadData)->toHaveKey('url')
            ->and($uploadData['url'])->toContain('archives/example.com/2026-09-11.zip')
            ->and($uploadData['headers'])->toHaveKey('x-amz-storage-class')
            ->and($uploadData['headers']['x-amz-storage-class'])->toBe('GLACIER_IR');
    });

    it('creates a daily backup reference for companion site', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create();
        $adapter = new CompanionBackupRelayAdapter;

        $ref = $adapter->latestBackupRef($site);
        expect($ref)->not->toBeNull()
            ->and($ref->externalId)->toBe('cw_companion_20260911')
            ->and($ref->createdAt->toDateString())->toBe('2026-09-11')
            ->and($ref->provider)->toBe(Site::HOSTING_PROVIDER_CUSTOM);
    });

    it('successfully executes direct S3 Glacier backup via Companion and persists size and sha256', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'wpengine-client.com',
            'companion_capabilities' => ['backup-create'],
            'backup_relay_enabled' => true,
            'backup_relay_last_archived_at' => null,
        ]);

        Http::fake([
            'https://wpengine-client.com/wp-json/clockwork/v1/backup/create*' => companionRelayStoresObject(4096, [
                'ok' => true,
                'size_bytes' => 4096,
                'sha256' => 'abc123def456',
                'duration_ms' => 4500,
            ]),
        ]);

        $uploader = new GlacierUploader('s3-backup-relay');
        $job = new ArchiveSiteBackupJob($site);

        $result = $job->handle($uploader);

        expect($result)->toBe('archived');

        $site->refresh();
        expect($site->backup_relay_last_archived_at)->not->toBeNull()
            ->and($site->backup_relay_last_size_bytes)->toBe(4096)
            ->and($site->backup_relay_last_sha256)->toBe('abc123def456');

        Http::assertSent(function ($request) {
            $data = $request->data();

            return str_contains($request->url(), '/backup/create')
                && ($data['headers']['x-amz-storage-class'] ?? null) === 'GLACIER_IR'
                && str_contains((string) ($data['destination_key'] ?? ''), 'archives/wpengine-client.com/2026-09-11.zip');
        });

        Storage::disk('s3-backup-relay')->assertExists('archives/wpengine-client.com/2026-09-11.zip.sha256.json');
        $sidecar = json_decode((string) Storage::disk('s3-backup-relay')->get('archives/wpengine-client.com/2026-09-11.zip.sha256.json'), true);
        expect($sidecar['sha256'])->toBe('abc123def456')
            ->and($sidecar['size_bytes'])->toBe(4096);

        $secondResult = $job->handle($uploader);
        expect($secondResult)->toBe('skipped');
    });

    it('skips a second scheduled daily run but Backup Now writes a timestamped zip', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'daily-custom.com',
            'companion_capabilities' => ['backup-create'],
            'backup_relay_enabled' => true,
            'backup_relay_frequency' => 'daily',
            'backup_relay_last_archived_at' => null,
        ]);

        Http::fake([
            'https://daily-custom.com/wp-json/clockwork/v1/backup/create*' => companionRelayStoresObject(1024, [
                'ok' => true,
                'size_bytes' => 1024,
                'sha256' => 'deadbeef',
            ]),
        ]);

        $uploader = new GlacierUploader('s3-backup-relay');

        expect((new ArchiveSiteBackupJob($site))->handle($uploader))->toBe('archived');
        expect((new ArchiveSiteBackupJob($site->fresh()))->handle($uploader))->toBe('skipped');

        $forced = new ArchiveSiteBackupJob($site->fresh(), force: true);
        expect($forced->handle($uploader))->toBe('archived');

        Http::assertSent(function ($request) {
            $data = $request->data();

            return str_contains($request->url(), '/backup/create')
                && str_contains((string) ($data['destination_key'] ?? ''), 'archives/daily-custom.com/2026-09-11_15-00-00.zip');
        });
    });

    it('treats an existing daily zip as archived when Companion timed out after the PUT', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'wpengine-timeout.com',
            'backup_relay_enabled' => true,
            'backup_relay_last_archived_at' => null,
        ]);

        Storage::disk('s3-backup-relay')->put(
            'archives/wpengine-timeout.com/2026-09-11.zip',
            str_repeat('a', 2048),
        );

        Http::fake();

        $uploader = new GlacierUploader('s3-backup-relay');
        $job = new ArchiveSiteBackupJob($site);

        expect($job->handle($uploader))->toBe('archived');

        $site->refresh();
        expect($site->backup_relay_last_archived_at)->not->toBeNull()
            ->and($site->backup_relay_last_size_bytes)->toBe(2048);

        Http::assertNothingSent();
    });

    it('does not mark a site archived when Companion says ok but nothing reached storage', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'ok-but-missing.example.com', 'companion_capabilities' => ['backup-create'],
            'backup_relay_enabled' => true, 'backup_relay_last_archived_at' => null,
        ]);
        Http::fake(['https://ok-but-missing.example.com/*' => companionRelayStoresObject(0, ['ok' => true, 'size_bytes' => 2048, 'sha256' => 'abc'], store: false)]);

        expect(fn () => (new ArchiveSiteBackupJob($site))->handle(new GlacierUploader('s3-backup-relay')))
            ->toThrow(\RuntimeException::class, 'the object is not in storage');

        expect($site->fresh()->backup_relay_last_archived_at)->toBeNull()
            ->and(SiteBackup::query()->where('site_id', $site->id)->exists())->toBeFalse();
    });

    it('refuses an empty or short object after Companion says ok, and removes it', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'short-upload.example.com', 'companion_capabilities' => ['backup-create'],
            'backup_relay_enabled' => true, 'backup_relay_last_archived_at' => null,
        ]);
        Http::fake(['https://short-upload.example.com/*' => companionRelayStoresObject(100, ['ok' => true, 'size_bytes' => 2048, 'sha256' => 'abc'])]);

        expect(fn () => (new ArchiveSiteBackupJob($site))->handle(new GlacierUploader('s3-backup-relay')))
            ->toThrow(\RuntimeException::class, 'incomplete transfer');

        Storage::disk('s3-backup-relay')->assertMissing('archives/short-upload.example.com/2026-09-11.zip');
        expect($site->fresh()->backup_relay_last_archived_at)->toBeNull()
            ->and(SiteBackup::query()->where('site_id', $site->id)->exists())->toBeFalse();
    });

    it('uploads again over an empty leftover object instead of counting it as the backup', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'empty-leftover.example.com', 'companion_capabilities' => ['backup-create'],
            'backup_relay_enabled' => true, 'backup_relay_last_archived_at' => null,
        ]);
        Storage::disk('s3-backup-relay')->put('archives/empty-leftover.example.com/2026-09-11.zip', '');
        Http::fake(['https://empty-leftover.example.com/*' => companionRelayStoresObject(512, ['ok' => true, 'size_bytes' => 512, 'sha256' => 'abc'])]);

        expect((new ArchiveSiteBackupJob($site))->handle(new GlacierUploader('s3-backup-relay')))->toBe('archived');

        Http::assertSentCount(1);
        expect($site->fresh()->backup_relay_last_size_bytes)->toBe(512)
            ->and(SiteBackup::query()->where('site_id', $site->id)->value('bytes'))->toBe(512);
    });

    it('handles companion backup generation failures gracefully', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'wpengine-failed.com',
            'companion_capabilities' => ['backup-create'],
            'backup_relay_enabled' => true,
        ]);

        Http::fake([
            'https://wpengine-failed.com/wp-json/clockwork/v1/backup/create*' => Http::response([
                'ok' => false,
                'error' => 'Disk space insufficient on host',
            ], 500),
        ]);

        $uploader = new GlacierUploader('s3-backup-relay');
        $job = new ArchiveSiteBackupJob($site);

        expect(fn () => $job->handle($uploader))->toThrow(\RuntimeException::class, 'Disk space insufficient');
    });

    it('fails with an actionable error and never calls a plugin that lacks backup-create', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'old-companion.example.com',
            'companion_variant' => 'companion',
            'companion_version' => '1.30.3',
            'companion_capabilities' => ['snapshot', 'updates', 'malware-scan'],
            'backup_relay_enabled' => true,
        ]);

        Http::fake();

        $job = new ArchiveSiteBackupJob($site);

        expect(fn () => $job->handle(new GlacierUploader('s3-backup-relay')))->toThrow(
            \RuntimeException::class,
            'old-companion.example.com: Companion 1.30.3 lacks the backup-create capability; update Companion or switch to Renegade.',
        );

        Http::assertNothingSent();
        expect($site->fresh()->backup_relay_last_archived_at)->toBeNull();
    });

    it('still archives a site without backup-create when its object is already in storage', function () {
        $site = Site::factory()->custom()->withCompanionInstalled()->create([
            'domain' => 'old-companion-landed.example.com',
            'companion_capabilities' => [],
            'backup_relay_enabled' => true,
        ]);
        Storage::disk('s3-backup-relay')->put('archives/old-companion-landed.example.com/2026-09-11.zip', 'zip');

        Http::fake();

        expect((new ArchiveSiteBackupJob($site))->handle(new GlacierUploader('s3-backup-relay')))->toBe('archived');
        Http::assertNothingSent();
    });

    it('names the plugin the site actually runs in the missing-capability message', function () {
        $companion = Site::factory()->custom()->make(['companion_variant' => 'companion', 'companion_version' => '1.30.3']);
        $renegade = Site::factory()->custom()->make(['companion_variant' => 'renegade', 'companion_version' => '1.0.0']);
        $unknown = Site::factory()->custom()->make(['companion_variant' => 'companion', 'companion_version' => null]);

        expect(CompanionBackupRelayAdapter::missingBackupCreateMessage($companion))
            ->toBe('Companion 1.30.3 lacks the backup-create capability; update Companion or switch to Renegade.')
            ->and(CompanionBackupRelayAdapter::missingBackupCreateMessage($renegade))
            ->toBe('Renegade 1.0.0 lacks the backup-create capability; update Renegade.')
            ->and(CompanionBackupRelayAdapter::missingBackupCreateMessage($unknown))
            ->toBe('Companion lacks the backup-create capability; update Companion or switch to Renegade.');
    });

    it('blocks enabling relay only for direct-upload sites whose plugin lacks backup-create', function () {
        $withoutCapability = Site::factory()->custom()->withCompanionInstalled()->create([
            'companion_version' => '1.30.3',
            'companion_capabilities' => ['snapshot'],
        ]);
        $neverProbed = Site::factory()->custom()->withCompanionInstalled()->create([
            'companion_capabilities' => null,
        ]);
        $withCapability = Site::factory()->custom()->withCompanionInstalled()->create([
            'companion_capabilities' => ['snapshot', 'backup-create'],
        ]);
        $hostStreamed = Site::factory()->pressable()->create([
            'companion_capabilities' => null,
        ]);

        expect(CompanionBackupRelayAdapter::enableBlockedReason($withoutCapability))
            ->toBe('Companion 1.30.3 lacks the backup-create capability; update Companion or switch to Renegade.')
            ->and(CompanionBackupRelayAdapter::enableBlockedReason($neverProbed))->toContain('lacks the backup-create capability')
            ->and(CompanionBackupRelayAdapter::enableBlockedReason($withCapability))->toBeNull()
            ->and(CompanionBackupRelayAdapter::enableBlockedReason($hostStreamed))->toBeNull();
    });
});
