<?php

namespace App\Services\Logs;

use App\Models\NginxLogCursor;
use App\Models\Site;
use App\Models\ThreatLog;
use App\Services\Ssh\SshClient;
use Modules\ExploitShield\Services\ExploitShieldManager;
use RuntimeException;

class NginxLogTailer
{
    /**
     * Cap how much we read in one pass. Sites that have been silent for days
     * could otherwise dump tens of MB through SSH on first run.
     */
    private const MAX_BYTES_PER_PASS = 2 * 1024 * 1024; // 2 MB

    /**
     * Where SpinupWP has written per-site nginx logs since it regenerated
     * site configs on 2026-11-12: /var/log/spinupwp/{domain}/access.log,
     * owned by www-data with the site user as group, mode 0640. Before that
     * they lived in /sites/{domain}/logs/, readable by the SSH user.
     */
    public const SPINUPWP_LOG_DIR = '/var/log/spinupwp';

    /** Where TurnkeyWP's nginx writes per-site logs (0750 root:{site user}). */
    public const TURNKEYWP_LOG_DIR = '/var/log/nginx/sites';

    public function __construct(
        private readonly SshClient $ssh,
        private readonly NginxLogParser $parser,
    ) {}

    /**
     * Pull new bytes since the last cursor, parse them, insert ThreatLog rows,
     * and advance the cursor.
     *
     * @return array{bytes: int, parsed: int, inserted: int, log_path: string}
     */
    public function tail(Site $site): array
    {
        $candidates = $this->candidatePaths($site);

        $statOut = $this->ssh->execPrivileged($site->server, self::statScript($candidates));

        if (! preg_match('/^LOG (\d+) (\d+) (\S+)\s*$/m', $statOut, $m) || ! in_array($m[3], $candidates, true)) {
            throw new RuntimeException('Cannot stat log at '.implode(' or ', $candidates)." on {$site->server->name}.");
        }

        $inode = (int) $m[1];
        $size = (int) $m[2];
        $path = $m[3];

        $cursor = NginxLogCursor::firstOrNew([
            'site_id' => $site->id,
            'log_path' => $path,
        ]);

        // A log that moved to another path keeps its inode. Carry the old
        // cursor's offset over so lines already ingested from the old path are
        // not read and inserted a second time.
        $knownInode = $cursor->exists ? $cursor->inode : null;
        $knownOffset = $cursor->exists ? $cursor->offset : 0;
        if (! $cursor->exists) {
            $moved = NginxLogCursor::query()
                ->where('site_id', $site->id)
                ->where('inode', $inode)
                ->where('log_path', '!=', $path)
                ->orderByDesc('last_read_at')
                ->first();
            if ($moved !== null) {
                $knownInode = $moved->inode;
                $knownOffset = $moved->offset;
            }
        }

        $startOffset = 0;
        if ($knownInode === $inode && $knownOffset <= $size) {
            $startOffset = $knownOffset;
        }

        $bytesAvailable = $size - $startOffset;

        if ($bytesAvailable <= 0) {
            $cursor->fill([
                'inode' => $inode,
                'offset' => $startOffset,
                'last_read_at' => now(),
            ])->save();

            return ['bytes' => 0, 'parsed' => 0, 'inserted' => 0, 'log_path' => $path];
        }

        $output = $this->ssh->execPrivileged(
            $site->server,
            self::readScript($path, $startOffset, min($bytesAvailable, self::MAX_BYTES_PER_PASS)),
        );

        // Trim to the last complete line — the tail may have caught an in-flight write.
        $lastNewline = strrpos($output, "\n");
        if ($lastNewline === false) {
            // No complete line yet. Bump last_read_at and try next pass.
            $cursor->fill([
                'inode' => $inode,
                'offset' => $startOffset,
                'last_read_at' => now(),
            ])->save();

            return ['bytes' => 0, 'parsed' => 0, 'inserted' => 0, 'log_path' => $path];
        }

        $consumed = substr($output, 0, $lastNewline + 1);
        $consumedBytes = strlen($consumed);

        $rows = $this->parser->parse($consumed, $site);

        if (function_exists('app') && app()->bound(ExploitShieldManager::class)) {
            rescue(fn () => app(ExploitShieldManager::class)->inspectLogRows($rows, $site), report: false);
        }

        $inserted = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            if (ThreatLog::insert($chunk)) {
                $inserted += count($chunk);
            }
        }

        $cursor->fill([
            'inode' => $inode,
            'offset' => $startOffset + $consumedBytes,
            'last_read_at' => now(),
        ])->save();

        return [
            'bytes' => $consumedBytes,
            'parsed' => count($rows),
            'inserted' => $inserted,
            'log_path' => $path,
        ];
    }

    /**
     * The access log, in the order to look for it: SpinupWP's current layout,
     * then its old one, for the site's own folder — or for the folder named
     * in a path set on the site (a site served from another site's folder).
     * A set path outside the SpinupWP layout is used as it is.
     *
     * @return list<string>
     */
    public function candidatePaths(Site $site): array
    {
        $set = (string) $site->nginx_access_log_path;

        if ($set !== '' && preg_match('#^/sites/([^/]+)/logs/([^/]+)$#', $set, $m) === 1) {
            return [self::SPINUPWP_LOG_DIR.'/'.$m[1].'/'.$m[2], $set];
        }

        if ($set !== '') {
            return [$set];
        }

        // TurnkeyWP writes nginx logs to /var/log/nginx/sites/{domain}/. Its
        // site folder may also hold an old, empty /sites/{domain}/logs/access.log,
        // so that one must come last or it would be read instead.
        if ($site->hosting_provider === Site::HOSTING_PROVIDER_TURNKEYWP) {
            return [
                self::TURNKEYWP_LOG_DIR.'/'.$site->domain.'/access.log',
                '/sites/'.$site->domain.'/logs/access.log',
            ];
        }

        return [
            self::SPINUPWP_LOG_DIR.'/'.$site->domain.'/access.log',
            '/sites/'.$site->domain.'/logs/access.log',
        ];
    }

    public function logPath(Site $site): string
    {
        return $this->candidatePaths($site)[0];
    }

    /**
     * Shell prelude: run a command directly when the file is readable,
     * otherwise through sudo. The current SpinupWP logs are 0640
     * www-data:{site user}, which the SSH user can stat but not read. The
     * password arrives on stdin via SshClient::execPrivileged(); sudo's
     * stderr is discarded so its prompt newline never reaches the output.
     */
    public static function readerPrelude(): string
    {
        return <<<'SH'
if sudo -n true 2>/dev/null; then
    as_root() { sudo -n "$@"; }
else
    as_root() { printf '%s\n' "$CW_SUDO_PW" | sudo -S -p '' "$@" 2>/dev/null; }
fi
read_as() { if [ -r "$1" ]; then shift; "$@"; else shift; as_root "$@"; fi; }
SH;
    }

    /**
     * Prints `LOG <inode> <size> <path>` for the first candidate that exists,
     * or `NOLOG`.
     *
     * @param  list<string>  $candidates
     */
    public static function statScript(array $candidates): string
    {
        $list = implode(' ', array_map('escapeshellarg', $candidates));

        // A log inside a directory the SSH user cannot enter (TurnkeyWP's
        // /var/log/nginx/sites/{domain}/ is 0750 root:{site user}) does not
        // show up to `[ -e ]`; ask through sudo before skipping it.
        $loop = <<<'SH'
    if [ -e "$p" ]; then
        s=$(read_as "$p" stat -c '%i %s' "$p" 2>/dev/null)
    elif as_root test -e "$p" 2>/dev/null; then
        s=$(as_root stat -c '%i %s' "$p" 2>/dev/null)
    else
        continue
    fi
    if [ -n "$s" ]; then echo "LOG $s $p"; exit 0; fi
done
echo NOLOG
SH;

        return self::readerPrelude()."\nfor p in {$list}; do\n".$loop;
    }

    /** Prints up to $length bytes of $path starting after byte $offset. */
    public static function readScript(string $path, int $offset, int $length): string
    {
        // tail -c +N is 1-indexed: +1 = whole file, +K+1 = bytes after byte K.
        return self::readerPrelude()."\n".sprintf(
            'read_as %1$s tail -c +%2$d %1$s | head -c %3$d',
            escapeshellarg($path),
            $offset + 1,
            $length,
        );
    }
}
