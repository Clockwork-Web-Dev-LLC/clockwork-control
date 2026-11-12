<?php

use App\Models\Site;
use App\Services\DigitalOcean\SpacesClient;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;

/** Calls SpacesClient's protected disk() accessor. */
function spacesClientResolvedDisk(SpacesClient $client): mixed
{
    return (fn () => $this->disk())->call($client);
}

describe('SpacesClient credentials', function () {
    it('talks to Spaces with the credentials it was given, not only the .env-built disk', function () {
        // Nothing in .env; the key lives in Settings (database) and reaches
        // the client through the credential resolver.
        config([
            'filesystems.disks.do_spaces.key' => null,
            'filesystems.disks.do_spaces.secret' => null,
            'filesystems.disks.do_spaces.bucket' => '',
        ]);

        $client = new SpacesClient(
            key: 'settings-key',
            secret: 'settings-secret',
            region: 'ams3',
            bucket: 'settings-bucket',
            prefixTemplate: '{domain}/',
        );

        $disk = spacesClientResolvedDisk($client);

        expect($disk)->toBeInstanceOf(AwsS3V3Adapter::class);
        $credentials = $disk->getClient()->getCredentials()->wait();
        expect($credentials->getAccessKeyId())->toBe('settings-key')
            ->and($credentials->getSecretKey())->toBe('settings-secret')
            ->and($disk->getConfig()['bucket'])->toBe('settings-bucket')
            ->and((string) $disk->getClient()->getEndpoint())->toContain('ams3.digitaloceanspaces.com');
    });

    it('reports a listing failure instead of returning an empty backup list', function () {
        Storage::shouldReceive('disk')->with('do_spaces')->andThrow(new RuntimeException('S3 credentials rejected'));

        $client = new SpacesClient(key: 'k', secret: 's', region: 'nyc3', bucket: 'b', prefixTemplate: '{domain}/');

        expect(fn () => $client->listSiteBackupObjects(Site::factory()->make(['domain' => 'example.com'])))
            ->toThrow(RuntimeException::class, 'S3 credentials rejected');
    });
});
