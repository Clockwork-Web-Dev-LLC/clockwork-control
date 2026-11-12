<?php

namespace Tests\Feature\Companion;

use App\Services\Companion\CompanionTarballBuilder;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/*
| What gets deployed to sites: only the files a plugin release ships, and a
| downloaded release only after its checksum is verified.
*/

function releaseContentsCheckout(string $loader, array $extra = []): string
{
    $dir = sys_get_temp_dir().'/cw-release-contents-'.bin2hex(random_bytes(6));
    $files = array_merge([
        $loader => "<?php\n// loader\n",
        'src/Plugin.php' => "<?php\n",
        'assets/admin.css' => "body{}\n",
        'LICENSE' => "MIT\n",
        // Never shipped:
        'tests/PluginTest.php' => "<?php\n",
        'bin/build-release-zip.sh' => "#!/bin/sh\n",
        '.github/workflows/release.yml' => "on: push\n",
        '.githooks/pre-commit' => "#!/bin/sh\n",
        'dist/old-build.zip' => 'PK',
        'composer.json' => '{}',
        'notes-with-credentials.txt' => "do not ship\n",
        'src/.DS_Store' => '',
    ], $extra);
    foreach ($files as $relative => $contents) {
        @mkdir(dirname($dir.'/'.$relative), 0755, true);
        file_put_contents($dir.'/'.$relative, $contents);
    }
    // A symlink inside an allowed directory must not be followed.
    symlink('/etc/hosts', $dir.'/src/linked-hosts');

    return $dir;
}

function releaseContentsRemove(string $dir): void
{
    exec('rm -rf '.escapeshellarg($dir));
}

/** @return list<string> */
function releaseContentsZipEntries(string $bytes): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'cw_zip_');
    file_put_contents($tmp, $bytes);
    $zip = new ZipArchive;
    $zip->open($tmp);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = (string) $zip->getNameIndex($i);
    }
    $zip->close();
    unlink($tmp);
    sort($names);

    return $names;
}

it('tars only the release allow-list from a Companion checkout', function () {
    $dir = releaseContentsCheckout('clockwork-companion.php', ['README.md' => "# x\n", 'CHANGELOG.md' => "# y\n"]);

    $bytes = (new CompanionTarballBuilder)->buildLocalTarballBytes($dir);
    $tgz = tempnam(sys_get_temp_dir(), 'cw_tgz_');
    file_put_contents($tgz, $bytes);
    exec('tar -tzf '.escapeshellarg($tgz), $listing);
    unlink($tgz);
    $files = array_values(array_filter(array_map(fn ($l) => ltrim($l, './'), $listing), fn ($l) => $l !== '' && ! str_ends_with($l, '/')));
    sort($files);

    expect($files)->toBe([
        'clockwork-companion.php',
        'clockwork-companion/CHANGELOG.md',
        'clockwork-companion/LICENSE',
        'clockwork-companion/README.md',
        'clockwork-companion/assets/admin.css',
        'clockwork-companion/src/Plugin.php',
    ]);

    releaseContentsRemove($dir);
});

it('zips only the release allow-list for both plugins', function () {
    $companion = releaseContentsCheckout('clockwork-companion.php');
    $renegade = releaseContentsCheckout('clockwork-renegade.php', ['readme.txt' => "=== x ===\n", 'uninstall.php' => "<?php\n", 'languages/x.pot' => '']);
    $builder = new CompanionTarballBuilder;

    expect(releaseContentsZipEntries($builder->buildPluginZipBytes($companion)))->toBe([
        'clockwork-companion/LICENSE',
        'clockwork-companion/assets/admin.css',
        'clockwork-companion/clockwork-companion.php',
        'clockwork-companion/src/Plugin.php',
    ]);
    expect(releaseContentsZipEntries($builder->buildRenegadeZipBytes($renegade)))->toBe([
        'clockwork-renegade/LICENSE',
        'clockwork-renegade/assets/admin.css',
        'clockwork-renegade/clockwork-renegade.php',
        'clockwork-renegade/languages/x.pot',
        'clockwork-renegade/readme.txt',
        'clockwork-renegade/src/Plugin.php',
        'clockwork-renegade/uninstall.php',
    ]);

    releaseContentsRemove($companion);
    releaseContentsRemove($renegade);
});

describe('release zip verification', function () {
    beforeEach(function () {
        $this->releaseSource = releaseContentsCheckout('clockwork-companion.php');
        $this->releaseZip = (new CompanionTarballBuilder)->buildPluginZipBytes($this->releaseSource);
        config([
            'clockwork.companion.local_path' => '/nonexistent/'.bin2hex(random_bytes(6)),
            'clockwork.companion.release_zip_url' => 'https://github.com/example-org/clockwork-companion/releases/latest/download/clockwork-companion.zip',
            'clockwork.companion.release_zip_sha256' => null,
            'clockwork.companion.release_zip_require_checksum' => true,
        ]);
    });

    afterEach(function () {
        releaseContentsRemove($this->releaseSource);
    });

    it('accepts a release whose published .sha256 matches', function () {
        Http::fake([
            '*.zip.sha256' => Http::response(hash('sha256', $this->releaseZip)."  clockwork-companion.zip\n", 200),
            '*.zip' => Http::response($this->releaseZip, 200),
        ]);

        expect((new CompanionTarballBuilder)->acquire())->not->toBe('');
    });

    it('refuses a release whose published .sha256 does not match', function () {
        Http::fake([
            '*.zip.sha256' => Http::response(str_repeat('0', 64)."  clockwork-companion.zip\n", 200),
            '*.zip' => Http::response($this->releaseZip, 200),
        ]);

        expect(fn () => (new CompanionTarballBuilder)->acquire())->toThrow(\RuntimeException::class, 'mismatch');
    });

    it('refuses a release with no checksum at all by default', function () {
        Http::fake([
            '*.zip.sha256' => Http::response('Not Found', 404),
            '*.zip' => Http::response($this->releaseZip, 200),
        ]);

        expect(fn () => (new CompanionTarballBuilder)->acquire())->toThrow(\RuntimeException::class, 'no published .sha256');
    });

    it('accepts an unverified release only when the operator turned the requirement off', function () {
        config(['clockwork.companion.release_zip_require_checksum' => false]);
        Http::fake([
            '*.zip.sha256' => Http::response('Not Found', 404),
            '*.zip' => Http::response($this->releaseZip, 200),
        ]);

        expect((new CompanionTarballBuilder)->acquire())->not->toBe('');
    });

    it('checks a pinned hash first, and a pin overrides the sidecar', function () {
        Http::fake([
            '*.zip.sha256' => Http::response(hash('sha256', $this->releaseZip)."  clockwork-companion.zip\n", 200),
            '*.zip' => Http::response($this->releaseZip, 200),
        ]);

        config(['clockwork.companion.release_zip_sha256' => str_repeat('a', 64)]);
        expect(fn () => (new CompanionTarballBuilder)->acquire())->toThrow(\RuntimeException::class, 'pinned hash');

        config(['clockwork.companion.release_zip_sha256' => hash('sha256', $this->releaseZip)]);
        expect((new CompanionTarballBuilder)->acquire())->not->toBe('');
    });

    it('fails closed when the checksum cannot be fetched', function () {
        Http::fake([
            '*.zip.sha256' => Http::response('oops', 502),
            '*.zip' => Http::response($this->releaseZip, 200),
        ]);

        expect(fn () => (new CompanionTarballBuilder)->acquire())->toThrow(\RuntimeException::class, 'checksum fetch failed');
    });
});
