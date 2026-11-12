<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\SiteCoreChecksumAllowlist;
use App\Models\SiteSecurityScan;
use App\Services\Chat\ChatNotifier;
use App\Services\Security\CoreChecksumAllowlist;
use App\Services\Security\SecurityScanRecorder;
use App\Services\Security\SecurityScanResult;
use App\Services\Security\WpCoreChecksumVerifier;
use App\Services\Ssh\SshClient;
use Modules\Pressable\PressableCommandRunner;

/*
|--------------------------------------------------------------------------
| Malware/compromise detection safety net
|--------------------------------------------------------------------------
|
| These two classes are the chokepoint between "a scanner found something"
| and "an operator/client actually gets told". A silent bug here means a
| hacked site stays hacked with nobody notified. Transport selection
| (SSH vs Pressable) is already characterized in
| tests/Feature/SiteProviderGatingTest.php — these tests mock the transport
| just enough to drive WpCoreChecksumVerifier's parsing/filtering logic, and
| focus SecurityScanRecorder's coverage on the persist + alert-transition
| behavior.
|
| Verified against the real code (not assumed): SecurityScanRecorder alerts
| ONLY on a has_malware_hit boolean transition from false/absent -> true for
| that (site, scan_type) pair (see the $previouslyHadMalwareHit query and the
| `if ($r->hasMalwareHit && ! $previouslyHadMalwareHit)` gate). A site that
| stays malware-positive across repeated scans does NOT get re-alerted on
| every run.
*/

function fakeSshRawOutput(string $wpCliOutput, int $exit): string
{
    // Mirrors WpCoreChecksumVerifier::verify()'s sentinel-stripping: the real
    // inner command appends "SENTINEL:$?" as its own line after wp-cli's
    // output.
    return trim($wpCliOutput)."\n__CLOCKWORK_WP_EXIT__:{$exit}";
}

function spinupSiteForChecksumVerify(?string $wpVersion = null): Site
{
    $server = Server::factory()->create(['ssh_password' => 'secret']);

    return Site::factory()->spinupwp()->create([
        'server_id' => $server->id,
        'is_wordpress' => true,
        'site_user' => 'siteuser',
        'companion_snapshot' => $wpVersion !== null ? ['wp_core' => ['current_version' => $wpVersion]] : null,
    ]);
}

describe('WpCoreChecksumVerifier checksum-comparison logic', function () {
    it('filters a WordPress 7 php-ai-client class file with no allowlist row needed', function () {
        $site = spinupSiteForChecksumVerify('7.1.2');

        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(
            fakeSshRawOutput('Warning: File should not exist: wp-includes/php-ai-client/src/AiClient.php', 1)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
        expect($result->modifiedFilesCount)->toBe(0);
        expect($result->details['ignored_unexpected'] ?? [])->toContain('wp-includes/php-ai-client/src/AiClient.php')
            ->and($result->summary)->toContain('1 wp-includes/php-ai-client file');
    });

    it('filters WP 7.x wp-includes .htaccess hardening stubs and labels them as .htaccess files', function () {
        $site = spinupSiteForChecksumVerify('7.1');

        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(
            fakeSshRawOutput(
                "Warning: File should not exist: wp-includes/.htaccess\n".
                'Warning: File should not exist: wp-includes/js/tinymce/.htaccess',
                1
            )
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
        expect($result->modifiedFilesCount)->toBe(0);
        expect($result->details['ignored_unexpected'] ?? [])
            ->toContain('wp-includes/.htaccess')
            ->toContain('wp-includes/js/tinymce/.htaccess');
        expect($result->summary)->toContain('2 wp-includes .htaccess file(s)')
            ->and($result->summary)->not->toContain('php-ai-client');
    });

    it('reports php-ai-client and wp-includes .htaccess files on a WordPress 6.x site, where core ships neither', function () {
        $site = spinupSiteForChecksumVerify('6.8.3');

        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput(
                "Warning: File should not exist: wp-includes/php-ai-client/x.php\n".
                'Warning: File should not exist: wp-includes/.htaccess',
                1
            )
        );

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND)
            ->and($result->details['should_not_exist'])->toBe(['wp-includes/php-ai-client/x.php', 'wp-includes/.htaccess']);
    });

    it('reports a non-PHP or out-of-tree file under php-ai-client even on WordPress 7', function () {
        $site = spinupSiteForChecksumVerify('7.1');

        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput(
                "Warning: File should not exist: wp-includes/php-ai-client/shell.phtml\n".
                "Warning: File should not exist: wp-includes/php-ai-client/x.php\n".
                'Warning: File should not exist: wp-includes/php-ai-client/src/.hidden/x.php',
                1
            )
        );

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND)
            ->and($result->details['should_not_exist'])->toHaveCount(3);
    });

    it('reads the WordPress version from the site when there is no snapshot, with one extra command', function () {
        $site = spinupSiteForChecksumVerify();

        $ssh = $this->mock(SshClient::class);
        $ssh->shouldReceive('execPrivileged')->once()->ordered()->andReturn(
            fakeSshRawOutput('Warning: File should not exist: wp-includes/php-ai-client/autoload.php', 1)
        );
        $ssh->shouldReceive('exec')->once()->ordered()
            ->withArgs(fn ($server, string $cmd) => str_contains($cmd, 'wp-includes/version.php') && ! str_contains($cmd, 'secret'))
            ->andReturn("V \$wp_version = '7.0';\n");

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_CLEAN)
            ->and($result->details['wp_version'])->toBe('7.0');
    });

    it('does not exempt anything when the WordPress version cannot be determined', function () {
        $site = spinupSiteForChecksumVerify();

        $ssh = $this->mock(SshClient::class);
        $ssh->shouldReceive('execPrivileged')->once()->ordered()->andReturn(
            fakeSshRawOutput('Warning: File should not exist: wp-includes/php-ai-client/autoload.php', 1)
        );
        $ssh->shouldReceive('exec')->once()->ordered()->andThrow(new RuntimeException('connection reset'));

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
    });

    it('takes the exit code only from the sentinel on the final line', function () {
        $site = spinupSiteForChecksumVerify('6.8');

        // A file named after the sentinel must not decide the exit code.
        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(
            "Error: something broke __CLOCKWORK_WP_EXIT__:0 here\n__CLOCKWORK_WP_EXIT__:1"
        );

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_FAILED)
            ->and($result->details['exit'])->toBe(1);
    });

    it('does NOT filter a should-not-exist file that merely resembles but does not match a known-safe prefix', function () {
        $site = spinupSiteForChecksumVerify();

        // One privileged verify-checksums run, then one read-only probe for
        // the WordPress version and the reported files' hashes.
        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput('Warning: File should not exist: wp-content/uploads/wp-shell.php', 1)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($result->modifiedFilesCount)->toBe(1);
        expect($result->details['should_not_exist'])->toBe(['wp-content/uploads/wp-shell.php']);
    });

    it('filters an EXPECTED_ABSENT disclosure file from the missing list', function () {
        $site = spinupSiteForChecksumVerify();

        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(
            fakeSshRawOutput('Warning: File is missing: license.txt', 1)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
        expect($result->modifiedFilesCount)->toBe(0);
    });

    it('flags a genuinely missing core file that is not in EXPECTED_ABSENT', function () {
        $site = spinupSiteForChecksumVerify();

        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(
            fakeSshRawOutput('Warning: File is missing: wp-admin/includes/file.php', 1)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($result->details['missing'])->toBe(['wp-admin/includes/file.php']);
    });

    it('always flags a modified core file — no allowlist/known-safe filtering applies to the modified bucket', function () {
        $site = spinupSiteForChecksumVerify();

        // One privileged verify-checksums run, then one read-only probe for
        // the WordPress version and the reported files' hashes.
        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput("Warning: File doesn't verify against checksum: wp-includes/load.php", 1)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($result->details['modified'])->toBe(['wp-includes/load.php']);
    });

    it('flags a file whose name merely contains ".." instead of silently dropping it', function () {
        $site = spinupSiteForChecksumVerify();

        // Regression: a path filter discarded any reported path containing
        // "..". Alongside an ignored warning (here the readme every hardened
        // site removes) nothing was left to flag, and a planted file was
        // recorded as "All core files match".
        // One privileged verify-checksums run, then one read-only probe for
        // the WordPress version and the reported files' hashes.
        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput(
                "Warning: File doesn't exist: readme.html\n"
                .'Warning: File should not exist: wp-includes/shell..php',
                1
            )
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($result->details['should_not_exist'])->toBe(['wp-includes/shell..php']);
        expect($result->modifiedFilesCount)->toBe(1);
    });

    it('keeps findings with traversal-shaped, absolute or backslashed paths in their bucket', function () {
        $site = spinupSiteForChecksumVerify();

        // One privileged verify-checksums run, then one read-only probe for
        // the WordPress version and the reported files' hashes.
        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput(
                "Warning: File doesn't verify against checksum: wp-includes/../wp-config.php\n"
                ."Warning: File should not exist: /etc/passwd\n"
                .'Warning: File should not exist: wp-admin\\evil.php',
                1
            )
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($result->details['modified'])->toBe(['wp-includes/../wp-config.php']);
        expect($result->details['should_not_exist'])->toBe(['/etc/passwd', 'wp-admin\\evil.php']);
        expect($result->modifiedFilesCount)->toBe(3);
    });

    it('strips control characters from a reported path but still records the finding', function () {
        $site = spinupSiteForChecksumVerify();

        // One privileged verify-checksums run, then one read-only probe for
        // the WordPress version and the reported files' hashes.
        $this->mock(SshClient::class)->shouldReceive('execPrivileged', 'exec')->once()->andReturn(
            fakeSshRawOutput("Warning: File should not exist: wp-includes/a\x00b\x1b[31m.php", 1)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($result->details['should_not_exist'])->toBe(['wp-includes/ab[31m.php']);
    });

    it('reports clean when wp-cli exits 0 with no warnings at all', function () {
        $site = spinupSiteForChecksumVerify();

        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(
            fakeSshRawOutput('', 0)
        );
        $this->mock(PressableCommandRunner::class)->shouldNotReceive('run');

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
    });
});

describe('CoreChecksumAllowlist::isSafeRelativePath', function () {
    it('accepts ordinary relative paths, including filenames that contain ".."', function (string $path) {
        expect(CoreChecksumAllowlist::isSafeRelativePath($path))->toBeTrue();
    })->with(['wp-includes/load.php', 'wp-includes/shell..php', 'wp-admin/a...b/c.php', '..hidden.php']);

    it('rejects paths that can leave the WordPress root or are not displayable', function (string $path) {
        expect(CoreChecksumAllowlist::isSafeRelativePath($path))->toBeFalse();
    })->with(['', '/etc/passwd', '../wp-config.php', 'wp-includes/../../x', 'wp-includes/..', 'wp-admin\\evil.php', "a\nb", "a\0b"]);
});

describe('CoreChecksumAllowlist bucket suppression', function () {
    it('suppresses a modified finding covered by a matching-bucket allowlist row, but keeps an unallowlisted one', function () {
        $site = Site::factory()->create();

        SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id,
            'path' => 'wp-includes/load.php',
            'bucket' => SiteCoreChecksumAllowlist::BUCKET_MODIFIED,
        ]);

        $scan = SiteSecurityScan::factory()->coreChecksums()->create([
            'site_id' => $site->id,
            'status' => SiteSecurityScan::STATUS_ISSUES_FOUND,
            'modified_files_count' => 2,
            'details' => [
                'modified' => ['wp-includes/load.php', 'wp-includes/functions.php'],
                'missing' => [],
                'should_not_exist' => [],
            ],
        ]);

        $filtered = app(CoreChecksumAllowlist::class)->filter($site, $scan);

        expect($filtered['modified'])->toBe(['wp-includes/functions.php']);
        expect($filtered['allowlisted']['modified'])->toBe(['wp-includes/load.php']);
        expect($filtered['has_unallowlisted'])->toBeTrue();
        expect($filtered['total_unallowlisted'])->toBe(1);
    });

    it('suppresses any bucket for a path allowlisted under the "*" wildcard bucket', function () {
        $site = Site::factory()->create();

        SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id,
            'path' => 'wp-content/mu-plugins/custom.php',
            'bucket' => SiteCoreChecksumAllowlist::BUCKET_ANY,
        ]);

        $scan = SiteSecurityScan::factory()->coreChecksums()->create([
            'site_id' => $site->id,
            'status' => SiteSecurityScan::STATUS_ISSUES_FOUND,
            'modified_files_count' => 1,
            'details' => [
                'modified' => [],
                'missing' => [],
                'should_not_exist' => ['wp-content/mu-plugins/custom.php'],
            ],
        ]);

        $filtered = app(CoreChecksumAllowlist::class)->filter($site, $scan);

        expect($filtered['should_not_exist'])->toBe([]);
        expect($filtered['allowlisted']['should_not_exist'])->toBe(['wp-content/mu-plugins/custom.php']);
        expect($filtered['has_unallowlisted'])->toBeFalse();
    });

    it('does NOT suppress a finding when the allowlist row is for the wrong bucket on the same path', function () {
        $site = Site::factory()->create();

        // Allowlisted only as "missing", but the scan flags this same path as
        // "modified" — a bucket-specific allowlist row must not leak across
        // buckets.
        SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id,
            'path' => 'wp-includes/load.php',
            'bucket' => SiteCoreChecksumAllowlist::BUCKET_MISSING,
        ]);

        $scan = SiteSecurityScan::factory()->coreChecksums()->create([
            'site_id' => $site->id,
            'status' => SiteSecurityScan::STATUS_ISSUES_FOUND,
            'modified_files_count' => 1,
            'details' => [
                'modified' => ['wp-includes/load.php'],
                'missing' => [],
                'should_not_exist' => [],
            ],
        ]);

        $filtered = app(CoreChecksumAllowlist::class)->filter($site, $scan);

        expect($filtered['modified'])->toBe(['wp-includes/load.php']);
        expect($filtered['has_unallowlisted'])->toBeTrue();
    });
});

describe('SecurityScanRecorder', function () {
    it('persists a malware-hit result and fires the malware alert on first detection', function () {
        $site = Site::factory()->create();
        $this->mock(ChatNotifier::class)
            ->shouldReceive('malwareFindingDetected')
            ->once()
            ->withArgs(fn (Site $s, SiteSecurityScan $scan) => $s->is($site) && $scan->has_malware_hit === true)
            ->andReturn(true);

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
            summary: 'Malicious code detected',
        );

        $row = app(SecurityScanRecorder::class)->record($result);

        expect($row)->toBeInstanceOf(SiteSecurityScan::class);
        expect($row->has_malware_hit)->toBeTrue();
        expect($row->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        $this->assertDatabaseHas('site_security_scans', [
            'id' => $row->id,
            'site_id' => $site->id,
            'has_malware_hit' => true,
            'status' => SiteSecurityScan::STATUS_ISSUES_FOUND,
        ]);
    });

    it('persists a clean result with has_malware_hit=false and never calls the malware notifier', function () {
        $site = Site::factory()->create();
        $this->mock(ChatNotifier::class)->shouldNotReceive('malwareFindingDetected');

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_CLEAN,
            hasMalwareHit: false,
            summary: 'No malware detected',
        );

        $row = app(SecurityScanRecorder::class)->record($result);

        expect($row->has_malware_hit)->toBeFalse();
        expect($row->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
    });

    it('alerts on a clean-to-found transition (no prior scan of this type)', function () {
        $site = Site::factory()->create();
        $this->mock(ChatNotifier::class)->shouldReceive('malwareFindingDetected')->once()->andReturn(true);

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
        );

        app(SecurityScanRecorder::class)->record($result);
    });

    it('does NOT re-alert on a second consecutive found scan — only the transition fires the notifier', function () {
        $site = Site::factory()->create();

        // Prior scan of the same type already flagged malware.
        SiteSecurityScan::factory()->malwareFound()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'scanned_at' => now()->subHour(),
        ]);

        $this->mock(ChatNotifier::class)->shouldNotReceive('malwareFindingDetected');

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
            summary: 'Still infected',
        );

        $row = app(SecurityScanRecorder::class)->record($result);

        // The new row is still recorded as a hit — only the notification is
        // suppressed, not the persisted history.
        expect($row->has_malware_hit)->toBeTrue();
        $this->assertDatabaseCount('site_security_scans', 2);
    });

    it('alerts again if a site goes clean and then gets re-infected (found -> clean -> found)', function () {
        $site = Site::factory()->create();

        SiteSecurityScan::factory()->malwareFound()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'scanned_at' => now()->subHours(2),
        ]);
        SiteSecurityScan::factory()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'status' => SiteSecurityScan::STATUS_CLEAN,
            'has_malware_hit' => false,
            'scanned_at' => now()->subHour(),
        ]);

        $this->mock(ChatNotifier::class)->shouldReceive('malwareFindingDetected')->once()->andReturn(true);

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
        );

        app(SecurityScanRecorder::class)->record($result);
    });

    it('swallows a notifier exception so the scan row is still persisted', function () {
        $site = Site::factory()->create();
        $this->mock(ChatNotifier::class)
            ->shouldReceive('malwareFindingDetected')
            ->once()
            ->andThrow(new RuntimeException('webhook down'));

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
        );

        $row = app(SecurityScanRecorder::class)->record($result);

        expect($row)->not->toBeNull();
        $this->assertDatabaseHas('site_security_scans', ['id' => $row->id, 'has_malware_hit' => true]);
    });

    it('downgrades a core_checksums issues_found result to clean when every finding is allowlisted', function () {
        $site = Site::factory()->create();
        $this->mock(ChatNotifier::class)->shouldNotReceive('malwareFindingDetected');

        SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id,
            'path' => 'wp-content/mu-plugins/custom.php',
            'bucket' => SiteCoreChecksumAllowlist::BUCKET_UNEXPECTED,
        ]);

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_CORE_CHECKSUMS,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            modifiedFilesCount: 1,
            summary: 'Core file integrity issue — 1 unexpected.',
            details: [
                'modified' => [],
                'missing' => [],
                'should_not_exist' => ['wp-content/mu-plugins/custom.php'],
            ],
        );

        $row = app(SecurityScanRecorder::class)->record($result);

        expect($row->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
        expect($row->summary)->toContain('every finding allowlisted');
    });

    it('keeps a core_checksums result as issues_found when at least one finding is NOT allowlisted', function () {
        $site = Site::factory()->create();

        SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id,
            'path' => 'wp-content/mu-plugins/custom.php',
            'bucket' => SiteCoreChecksumAllowlist::BUCKET_UNEXPECTED,
        ]);

        $result = new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_CORE_CHECKSUMS,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            modifiedFilesCount: 2,
            summary: 'Core file integrity issue — 2 unexpected.',
            details: [
                'modified' => [],
                'missing' => [],
                'should_not_exist' => ['wp-content/mu-plugins/custom.php', 'wp-content/mu-plugins/backdoor.php'],
            ],
        );

        $row = app(SecurityScanRecorder::class)->record($result);

        expect($row->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND);
        expect($row->summary)->toBe('Core file integrity issue — 2 unexpected.');
    });
});

/**
 * A Companion malware result carrying the given findings. Review-tier only
 * (php_in_uploads etc.), so has_malware_hit stays false and only the
 * new-PHP-in-uploads notice is in play.
 *
 * @param  list<array{kind: string, path: string}>  $findings
 */
function companionMalwareResult(Site $site, array $findings, string $status = SiteSecurityScan::STATUS_WARNING): SecurityScanResult
{
    return new SecurityScanResult(
        site: $site,
        scanType: SiteSecurityScan::TYPE_COMPANION_MALWARE,
        status: $status,
        modifiedFilesCount: count($findings),
        summary: count($findings).' finding(s) via companion',
        details: [
            'transport' => 'companion',
            'findings' => array_map(fn ($f) => $f + ['evidence' => 'PHP file under wp-content/uploads'], $findings),
            'scanned_files_count' => 100,
            'scan_aborted' => false,
            'abort_reason' => null,
        ],
    );
}

function priorCompanionScan(Site $site, array $attributes): SiteSecurityScan
{
    return SiteSecurityScan::factory()->create(array_merge([
        'site_id' => $site->id,
        'scan_type' => SiteSecurityScan::TYPE_COMPANION_MALWARE,
        'status' => SiteSecurityScan::STATUS_WARNING,
        'has_malware_hit' => false,
    ], $attributes));
}

describe('SecurityScanRecorder — failed scans and the malware alert', function () {
    it('does not re-alert when a failed scan sits between two malware hits', function () {
        $site = Site::factory()->create();
        SiteSecurityScan::factory()->malwareFound()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'scanned_at' => now()->subHours(2),
        ]);
        SiteSecurityScan::factory()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'status' => SiteSecurityScan::STATUS_FAILED,
            'has_malware_hit' => false,
            'scanned_at' => now()->subHour(),
        ]);

        $this->mock(ChatNotifier::class)->shouldNotReceive('malwareFindingDetected');

        $row = app(SecurityScanRecorder::class)->record(new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
        ));

        expect($row->has_malware_hit)->toBeTrue();
    });

    it('still alerts on clean → hit when a failed scan sits between them', function () {
        $site = Site::factory()->create();
        SiteSecurityScan::factory()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'status' => SiteSecurityScan::STATUS_CLEAN,
            'scanned_at' => now()->subHours(2),
        ]);
        SiteSecurityScan::factory()->create([
            'site_id' => $site->id,
            'scan_type' => SiteSecurityScan::TYPE_SITECHECK,
            'status' => SiteSecurityScan::STATUS_FAILED,
            'scanned_at' => now()->subHour(),
        ]);

        $this->mock(ChatNotifier::class)->shouldReceive('malwareFindingDetected')->once()->andReturn(true);

        app(SecurityScanRecorder::class)->record(new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            hasMalwareHit: true,
        ));
    });
});

describe('SecurityScanRecorder — new PHP file in uploads notice', function () {
    it('notifies only the paths the previous scan did not report, comparing normalized paths', function () {
        $site = Site::factory()->create();
        // An older row that stored the absolute path a managed host reported.
        priorCompanionScan($site, [
            'scanned_at' => now()->subDay(),
            'details' => ['findings' => [
                ['kind' => 'php_in_uploads', 'path' => '/srv/htdocs/wp-content/uploads/known.php', 'evidence' => 'x'],
            ]],
        ]);

        $this->mock(ChatNotifier::class, function ($mock) use ($site) {
            $mock->shouldNotReceive('malwareFindingDetected');
            $mock->shouldReceive('phpInUploadsDetected')
                ->once()
                ->withArgs(fn (Site $s, SiteSecurityScan $scan, array $paths) => $s->is($site)
                    && $scan->scan_type === SiteSecurityScan::TYPE_COMPANION_MALWARE
                    && $paths === ['wp-content/uploads/2026/01/new.php'])
                ->andReturn(true);
        });

        app(SecurityScanRecorder::class)->record(companionMalwareResult($site, [
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/known.php'],
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/2026/01/new.php'],
        ]));
    });

    it('stays quiet when every path was already on the previous scan', function () {
        $site = Site::factory()->create();
        priorCompanionScan($site, [
            'scanned_at' => now()->subDay(),
            'details' => ['findings' => [
                ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/known.php', 'evidence' => 'x'],
            ]],
        ]);

        $this->mock(ChatNotifier::class)->shouldNotReceive('phpInUploadsDetected');

        app(SecurityScanRecorder::class)->record(companionMalwareResult($site, [
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/known.php'],
        ]));
    });

    it('diffs against the latest non-failed scan, so a failed scan in between does not re-alert', function () {
        $site = Site::factory()->create();
        priorCompanionScan($site, [
            'scanned_at' => now()->subDays(2),
            'details' => ['findings' => [
                ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/known.php', 'evidence' => 'x'],
            ]],
        ]);
        priorCompanionScan($site, [
            'status' => SiteSecurityScan::STATUS_FAILED,
            'scanned_at' => now()->subDay(),
            'details' => ['error' => 'transport unavailable'],
        ]);

        $this->mock(ChatNotifier::class)->shouldNotReceive('phpInUploadsDetected');

        app(SecurityScanRecorder::class)->record(companionMalwareResult($site, [
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/known.php'],
        ]));
    });

    it('notifies every path on a site\'s first scan, since nobody has reviewed them yet', function () {
        $site = Site::factory()->create();

        $this->mock(ChatNotifier::class)->shouldReceive('phpInUploadsDetected')
            ->once()
            ->withArgs(fn (Site $s, SiteSecurityScan $scan, array $paths) => $paths === ['wp-content/uploads/a.php', 'wp-content/uploads/b.php'])
            ->andReturn(true);

        app(SecurityScanRecorder::class)->record(companionMalwareResult($site, [
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/a.php'],
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/b.php'],
        ]));
    });

    it('ignores new paths of other finding kinds', function () {
        $site = Site::factory()->create();

        $this->mock(ChatNotifier::class)->shouldNotReceive('phpInUploadsDetected');

        app(SecurityScanRecorder::class)->record(companionMalwareResult($site, [
            ['kind' => 'preg_replace_e_modifier', 'path' => 'wp-content/plugins/legacy-vendor/x.php'],
            ['kind' => 'wp_config_recently_modified', 'path' => 'wp-config.php'],
        ]));
    });

    it('only applies to Companion malware scans', function () {
        $site = Site::factory()->create();

        $this->mock(ChatNotifier::class)->shouldNotReceive('phpInUploadsDetected');

        app(SecurityScanRecorder::class)->record(new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_SITECHECK,
            status: SiteSecurityScan::STATUS_WARNING,
            details: ['findings' => [['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/a.php']]],
        ));
    });

    it('swallows a notifier exception so the scan row is still persisted', function () {
        $site = Site::factory()->create();
        $this->mock(ChatNotifier::class)
            ->shouldReceive('phpInUploadsDetected')
            ->once()
            ->andThrow(new RuntimeException('webhook down'));

        $row = app(SecurityScanRecorder::class)->record(companionMalwareResult($site, [
            ['kind' => 'php_in_uploads', 'path' => 'wp-content/uploads/a.php'],
        ]));

        $this->assertDatabaseHas('site_security_scans', ['id' => $row->id, 'status' => SiteSecurityScan::STATUS_WARNING]);
    });
});

describe('Core checksum allowlist pinned to file content', function () {
    it('hashes reported files in one extra read-only command and keeps the hashes on the scan', function () {
        $site = spinupSiteForChecksumVerify('6.8');
        $hash = str_repeat('a', 64);

        $ssh = $this->mock(SshClient::class);
        $ssh->shouldReceive('execPrivileged')->once()->ordered()->andReturn(
            fakeSshRawOutput("Warning: File doesn't verify against checksum: wp-includes/load.php", 1)
        );
        $ssh->shouldReceive('exec')->once()->ordered()
            ->withArgs(fn ($server, string $cmd) => str_contains($cmd, 'sha256sum') && str_contains($cmd, 'wp-includes/load.php') && ! str_contains($cmd, 'secret'))
            ->andReturn("H0 {$hash}\nV \$wp_version = '6.8';\n");

        $result = app(WpCoreChecksumVerifier::class)->verify($site->fresh());

        expect($result->details['file_hashes'])->toBe(['wp-includes/load.php' => $hash]);
    });

    it('runs no extra command for a clean scan', function () {
        $site = spinupSiteForChecksumVerify('6.8');
        $this->mock(SshClient::class)->shouldReceive('execPrivileged')->once()->andReturn(fakeSshRawOutput('Success: WordPress installation verifies against checksums.', 0));

        expect(app(WpCoreChecksumVerifier::class)->verify($site->fresh())->status)->toBe(SiteSecurityScan::STATUS_CLEAN);
    });

    it('re-flags an allowlisted file whose content changed since it was allowlisted', function () {
        $site = Site::factory()->create();
        SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id, 'path' => 'wp-includes/load.php', 'bucket' => SiteCoreChecksumAllowlist::BUCKET_MODIFIED,
            'sha256' => str_repeat('a', 64),
        ]);

        $scanWith = fn (?string $hash) => SiteSecurityScan::factory()->coreChecksums()->create([
            'site_id' => $site->id,
            'status' => SiteSecurityScan::STATUS_ISSUES_FOUND,
            'details' => ['modified' => ['wp-includes/load.php'], 'missing' => [], 'should_not_exist' => [], 'file_hashes' => $hash ? ['wp-includes/load.php' => $hash] : []],
        ]);

        $allowlist = app(CoreChecksumAllowlist::class);

        expect($allowlist->filter($site, $scanWith(str_repeat('a', 64)))['has_unallowlisted'])->toBeFalse();

        $changed = $allowlist->filter($site, $scanWith(str_repeat('b', 64)));
        expect($changed['has_unallowlisted'])->toBeTrue()
            ->and($changed['changed_since_allowlisted'])->toBe(['wp-includes/load.php']);

        // Could not be hashed this time: not trusted either.
        expect($allowlist->filter($site, $scanWith(null))['has_unallowlisted'])->toBeTrue();
        expect($allowlist->suppressedSiteIds([$scanWith(str_repeat('b', 64))])->all())->toBe([]);
    });

    it('records the first hash for an allowlist row that predates hashes, then holds it to that content', function () {
        $site = Site::factory()->create();
        $entry = SiteCoreChecksumAllowlist::factory()->create([
            'site_id' => $site->id, 'path' => 'wp-includes/load.php', 'bucket' => SiteCoreChecksumAllowlist::BUCKET_MODIFIED,
        ]);
        $this->mock(ChatNotifier::class);

        $result = fn (string $hash) => new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_CORE_CHECKSUMS,
            status: SiteSecurityScan::STATUS_ISSUES_FOUND,
            modifiedFilesCount: 1,
            details: ['modified' => ['wp-includes/load.php'], 'missing' => [], 'should_not_exist' => [], 'file_hashes' => ['wp-includes/load.php' => $hash]],
        );

        $first = app(SecurityScanRecorder::class)->record($result(str_repeat('c', 64)));
        expect($first->status)->toBe(SiteSecurityScan::STATUS_CLEAN)
            ->and($entry->refresh()->sha256)->toBe(str_repeat('c', 64));

        $second = app(SecurityScanRecorder::class)->record($result(str_repeat('d', 64)));
        expect($second->status)->toBe(SiteSecurityScan::STATUS_ISSUES_FOUND)
            ->and($entry->refresh()->sha256)->toBe(str_repeat('c', 64));
    });
});
