<?php

namespace Modules\SpinupWp;

use App\Models\Site;
use App\Services\DigitalOcean\SpacesClient;
use Carbon\Carbon;
use Modules\Core\Contracts\BackupRef;
use Modules\Core\Contracts\BackupRelayAdapter;
use Modules\SpinupWp\Support\BackupRunTarStream;

class SpinupWpBackupRelayAdapter implements BackupRelayAdapter
{
    public function __construct(
        protected SpacesClient $spacesClient
    ) {}

    /**
     * Identify the newest backup run for a site without downloading it.
     *
     * A SpinupWP backup run is two bucket objects written ~30 seconds apart,
     * `<domain>/<YYYY-MM-DD-HH-MM-SS>-<site_user>.sql.gz` and
     * `<domain>/<YYYY-MM-DD-HH-MM-SS>-files.tar.gz`, sharing the timestamp
     * token. The ref covers the whole run so the archive holds both the
     * database and the files. The newest run with both members wins; a run
     * with only one member (still being written, or half failed) is used only
     * when no complete run exists, and is flagged `partial` in the metadata.
     *
     * Listing failures propagate so the relay records a failure instead of
     * "no backup found".
     */
    public function latestBackupRef(Site $site): ?BackupRef
    {
        if (! $this->spacesClient->isConfigured() || ! $site->domain) {
            return null;
        }

        $runs = [];
        foreach ($this->spacesClient->listSiteBackupObjects($site) as $object) {
            $parsed = self::parseKey($object['key']);
            // A zero-byte object is a failed upload, not a backup member.
            if ($parsed === null || (int) ($object['size'] ?? 0) <= 0) {
                continue;
            }
            [$token, $kind] = $parsed;
            $runs[$token][$kind] = $object;
        }

        if ($runs === []) {
            return null;
        }

        krsort($runs); // fixed-width timestamp tokens sort lexically

        $complete = array_filter($runs, fn (array $members) => isset($members['database'], $members['files']));
        $token = (string) array_key_first($complete !== [] ? $complete : $runs);
        $members = array_values(array_filter([$runs[$token]['database'] ?? null, $runs[$token]['files'] ?? null]));

        $createdAt = self::tokenToCarbon($token)
            ?? Carbon::createFromTimestamp(max(array_map(fn ($m) => (int) ($m['last_modified'] ?? time()), $members)));

        return new BackupRef(
            provider: Site::HOSTING_PROVIDER_SPINUPWP,
            externalId: $token,
            createdAt: $createdAt,
            sizeBytes: BackupRunTarStream::archiveSize(array_map(fn ($m) => [
                'name' => basename($m['key']),
                'size' => (int) $m['size'],
                'open' => fn () => null,
            ], $members)),
            metadata: [
                'format' => 'tar',
                'partial' => count($members) < 2,
                'members' => array_map(fn ($m) => [
                    'key' => $m['key'],
                    'size' => (int) $m['size'],
                    'last_modified' => $m['last_modified'] ?? null,
                ], $members),
            ],
        );
    }

    /**
     * Open a readable stream for the specified backup run: an uncompressed
     * tar holding each member object of the run, streamed straight from the
     * bucket.
     *
     * @return resource|null
     */
    public function openBackupStream(Site $site, BackupRef $ref)
    {
        $members = $ref->metadata['members'] ?? null;
        if (! is_array($members) || $members === []) {
            $key = $ref->metadata['key'] ?? null;

            return is_string($key) && $key !== '' ? $this->spacesClient->readStream($key) : null;
        }

        return BackupRunTarStream::open(array_map(fn (array $m) => [
            'name' => basename((string) $m['key']),
            'size' => (int) $m['size'],
            'mtime' => isset($m['last_modified']) ? (int) $m['last_modified'] : null,
            'open' => fn () => $this->spacesClient->readStream((string) $m['key']),
        ], array_values($members)));
    }

    /**
     * Same naming convention as SpacesClient's history parser.
     *
     * @return array{0: string, 1: 'database'|'files'}|null
     */
    private static function parseKey(string $key): ?array
    {
        if (! preg_match('/^(\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2})-(.+)$/', basename($key), $m)) {
            return null;
        }

        if (str_ends_with($m[2], '.sql.gz')) {
            return [$m[1], 'database'];
        }
        if ($m[2] === 'files.tar.gz' || str_ends_with($m[2], '-files.tar.gz')) {
            return [$m[1], 'files'];
        }

        return null;
    }

    private static function tokenToCarbon(string $token): ?Carbon
    {
        $parsed = Carbon::createFromFormat('Y-m-d-H-i-s', $token, 'UTC');

        return $parsed instanceof Carbon ? $parsed : null;
    }
}
