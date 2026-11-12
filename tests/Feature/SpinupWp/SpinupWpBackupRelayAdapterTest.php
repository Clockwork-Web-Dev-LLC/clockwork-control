<?php

use App\Models\Site;
use App\Services\DigitalOcean\SpacesClient;
use Illuminate\Support\Facades\Storage;
use Modules\SpinupWp\SpinupWpBackupRelayAdapter;
use Modules\SpinupWp\Support\BackupRunTarStream;

function spinupRelayAdapterUnderTest(): SpinupWpBackupRelayAdapter
{
    return new SpinupWpBackupRelayAdapter(new SpacesClient(
        key: 'k', secret: 's', region: 'nyc3', bucket: 'b', prefixTemplate: '{domain}/',
    ));
}

/**
 * Extract a tar stream with PharData and return [member name => contents].
 *
 * @param  resource  $stream
 * @return array<string, string>
 */
function spinupRelayUntar($stream): array
{
    $dir = sys_get_temp_dir().'/spinup-relay-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $tar = $dir.'/run.tar';
    file_put_contents($tar, stream_get_contents($stream));

    $out = [];
    foreach (new RecursiveIteratorIterator(new PharData($tar)) as $file) {
        $out[$file->getFilename()] = file_get_contents($file->getPathname());
    }
    unlink($tar);
    rmdir($dir);
    ksort($out);

    return $out;
}

describe('SpinupWpBackupRelayAdapter', function () {
    beforeEach(function () {
        Storage::fake('do_spaces');
    });

    it('archives the database and the files of one backup run together', function () {
        $site = Site::factory()->spinupwp()->make(['domain' => 'example.com']);
        $disk = Storage::disk('do_spaces');
        $disk->put('example.com/2026-11-10-07-00-01-siteuser.sql.gz', 'older-db');
        $disk->put('example.com/2026-11-10-07-00-31-files.tar.gz', 'older-files');
        $disk->put('example.com/2026-11-11-07-00-02-siteuser.sql.gz', 'db-dump');
        $disk->put('example.com/2026-11-11-07-00-02-files.tar.gz', str_repeat('f', 1300));

        $adapter = spinupRelayAdapterUnderTest();
        $ref = $adapter->latestBackupRef($site);

        expect($ref)->not->toBeNull()
            ->and($ref->externalId)->toBe('2026-11-11-07-00-02')
            ->and($ref->createdAt->format('Y-m-d H:i:s'))->toBe('2026-11-11 07:00:02')
            ->and($ref->metadata['partial'])->toBeFalse()
            ->and($ref->metadata['members'])->toHaveCount(2);

        $stream = $adapter->openBackupStream($site, $ref);
        $bytes = stream_get_contents($stream);
        expect(strlen($bytes))->toBe($ref->sizeBytes);

        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $bytes);
        rewind($stream);
        expect(spinupRelayUntar($stream))->toBe([
            '2026-11-11-07-00-02-files.tar.gz' => str_repeat('f', 1300),
            '2026-11-11-07-00-02-siteuser.sql.gz' => 'db-dump',
        ]);
    });

    it('prefers the newest complete run over a newer run that is still being written', function () {
        $site = Site::factory()->spinupwp()->make(['domain' => 'example.com']);
        $disk = Storage::disk('do_spaces');
        $disk->put('example.com/2026-11-10-07-00-01-siteuser.sql.gz', 'db');
        $disk->put('example.com/2026-11-10-07-00-01-files.tar.gz', 'files');
        $disk->put('example.com/2026-11-11-07-00-02-siteuser.sql.gz', 'db-only-so-far');

        $ref = spinupRelayAdapterUnderTest()->latestBackupRef($site);

        expect($ref->externalId)->toBe('2026-11-10-07-00-01')
            ->and($ref->metadata['partial'])->toBeFalse();
    });

    it('falls back to a partial run, flagged as such, when no run is complete', function () {
        $site = Site::factory()->spinupwp()->make(['domain' => 'example.com']);
        Storage::disk('do_spaces')->put('example.com/2026-11-11-07-00-02-siteuser.sql.gz', 'db');
        Storage::disk('do_spaces')->put('example.com/2026-11-11-07-00-02-files.tar.gz', '');

        $ref = spinupRelayAdapterUnderTest()->latestBackupRef($site);

        expect($ref->metadata['partial'])->toBeTrue()
            ->and($ref->metadata['members'])->toHaveCount(1);
    });

    it('fails the read when a member delivers fewer bytes than listed', function () {
        $short = fopen('php://memory', 'w+');
        fwrite($short, 'abc');
        rewind($short);

        $stream = BackupRunTarStream::open([
            ['name' => 'db.sql.gz', 'size' => 10, 'open' => fn () => $short],
        ]);

        expect(fn () => stream_get_contents($stream))->toThrow(RuntimeException::class, 'short');
    });
});
