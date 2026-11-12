<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Ssh\SshClient;
use RuntimeException;

class WpConfigExtractor
{
    public function __construct(private readonly SshClient $ssh) {}

    /**
     * Read wp-config.php from the site over SSH and parse out DB credentials.
     *
     * @return array{db_name: ?string, db_user: ?string, db_password: ?string, db_host: string, db_port: int, table_prefix: ?string}
     */
    public function extract(Site $site): array
    {
        return $this->parse($this->readWpConfig($site, $this->wpConfigPath($site)));
    }

    /**
     * Read a site's wp-config.php as the site's own system user, never as
     * the (sudo-capable) SSH user or root: whatever a tenant can arrange with
     * symlinks, this can then only read what that tenant could read anyway.
     * On top of that the resolved file must sit inside the site's WordPress
     * directory, or be the wp-config.php one level above it (where WordPress
     * itself also looks, and where some hosts keep it, sometimes reached
     * through a symlink in the docroot).
     *
     * Fails (throws) when the site has no usable system user or no way to
     * become it, instead of falling back to a more privileged read.
     */
    public function readWpConfig(Site $site, string $path): string
    {
        $siteUser = (string) $site->site_user;
        if (! SiteUserName::isValid($siteUser)) {
            throw new RuntimeException("Site {$site->domain} has no valid site_user; refusing to read wp-config.php as another user.");
        }

        $readScript = <<<'SH'
P=$1; W=$2
W_REAL=$(readlink -f -- "$W" 2>/dev/null) || W_REAL=
T_REAL=$(readlink -f -- "$P" 2>/dev/null) || T_REAL=
if [ -z "$W_REAL" ] || [ -z "$T_REAL" ] || [ ! -f "$T_REAL" ] || [ ! -r "$T_REAL" ]; then
    echo "__CW_WPCONFIG_UNREADABLE__"; exit 3
fi
W_PARENT=$(dirname -- "$W_REAL")
case "$T_REAL" in
    "$W_REAL"/*|"$W_PARENT"/wp-config.php) ;;
    *) echo "__CW_WPCONFIG_REFUSED__ $T_REAL"; exit 4 ;;
esac
echo "__CW_WPCONFIG_BEGIN__"
cat -- "$T_REAL"
SH;

        $command = 'sh -c '.escapeshellarg($readScript).' _ '.escapeshellarg($path).' '.escapeshellarg(rtrim($this->wpDirPath($site), '/'));

        if ($site->server->ssh_user === $siteUser) {
            $raw = $this->ssh->exec($site->server, $command);
        } elseif ($site->server->hasSudoAccess()) {
            $raw = $this->ssh->execPrivileged(
                $site->server,
                'printf \'%s\n\' "$CW_SUDO_PW" | sudo -S -p \'\' -u '.escapeshellarg($siteUser).' '.$command,
            );
        } else {
            throw new RuntimeException("Server for {$site->domain} has no sudo access; cannot read wp-config.php as {$siteUser}.");
        }

        $marker = "__CW_WPCONFIG_BEGIN__\n";
        $at = strpos($raw, $marker);
        if ($at === false) {
            if (preg_match('/__CW_WPCONFIG_REFUSED__ (\S+)/', $raw, $m)) {
                throw new RuntimeException("wp-config.php at {$path} resolves to {$m[1]}, outside the site's directory; refusing to read it.");
            }

            throw new RuntimeException("wp-config.php not found or unreadable at {$path}");
        }

        $contents = substr($raw, $at + strlen($marker));
        if ($contents === '') {
            throw new RuntimeException("wp-config.php not found or unreadable at {$path}");
        }

        return $contents;
    }

    public function extractAndStore(Site $site): array
    {
        $parsed = $this->extract($site);

        $site->wp_path = $site->wp_path ?: $this->wpDirPath($site);
        $site->db_name = $parsed['db_name'];
        $site->db_user = $parsed['db_user'];
        $site->db_password = $parsed['db_password'];
        $site->db_host = $parsed['db_host'];
        $site->db_port = $parsed['db_port'];
        if ($parsed['table_prefix'] !== null && $parsed['table_prefix'] !== '') {
            $site->table_prefix = $parsed['table_prefix'];
        }
        $site->save();

        return $parsed;
    }

    /**
     * @return array{db_name: ?string, db_user: ?string, db_password: ?string, db_host: string, db_port: int, table_prefix: ?string}
     */
    public function parse(string $contents): array
    {
        $result = [
            'db_name' => null,
            'db_user' => null,
            'db_password' => null,
            'db_host' => 'localhost',
            'db_port' => 3306,
            'table_prefix' => null,
        ];

        $defines = [
            'DB_NAME' => 'db_name',
            'DB_USER' => 'db_user',
            'DB_PASSWORD' => 'db_password',
            'DB_HOST' => 'db_host',
        ];

        foreach ($defines as $constant => $key) {
            // The value is a PHP string literal; match it escape-aware (so a
            // `\'` inside does not end it) and decode it the way PHP would.
            $pattern = '/define\s*\(\s*[\'"]'.preg_quote($constant, '/').'[\'"]\s*,\s*'
                .'(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")\s*\)/s';
            if (preg_match($pattern, $contents, $m)) {
                $val = isset($m[2]) && $m[2] !== '' ? self::unescapeDoubleQuoted($m[2]) : self::unescapeSingleQuoted($m[1]);
                $result[$key] = str_replace(["\r", "\n", "\0"], '', $val);
            }
        }

        if (preg_match('/\$table_prefix\s*=\s*[\'"](.*?)[\'"]/', $contents, $m)) {
            $prefix = str_replace(["\r", "\n", "\0"], '', $m[1]);
            if (preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
                $result['table_prefix'] = $prefix;
            }
        }

        // DB_HOST may be "host:port" or "host:/path/to/socket" — strip non-numeric ports.
        if (is_string($result['db_host']) && str_contains($result['db_host'], ':')) {
            [$host, $portOrSocket] = explode(':', $result['db_host'], 2);
            $result['db_host'] = $host !== '' ? $host : 'localhost';
            if (ctype_digit($portOrSocket)) {
                $result['db_port'] = (int) $portOrSocket;
            }
        }

        return $result;
    }

    private static function unescapeSingleQuoted(string $v): string
    {
        return (string) preg_replace_callback('/\\\\([\\\\\'])/', fn (array $m) => $m[1], $v);
    }

    private static function unescapeDoubleQuoted(string $v): string
    {
        $map = ['\\' => '\\', '"' => '"', '$' => '$', 'n' => "\n", 't' => "\t", 'r' => "\r"];

        return (string) preg_replace_callback('/\\\\(.)/s', fn (array $m) => $map[$m[1]] ?? '\\'.$m[1], $v);
    }

    /**
     * wp-config.php's location relative to the WP docroot (wp_path) varies by
     * host: SpinupWP keeps it inside the docroot, but GridPane keeps it one
     * directory ABOVE htdocs (WordPress core itself checks both locations at
     * boot for exactly this reason — see wp-load.php). Probe the docroot
     * location first, since that's the more common layout, then fall back to
     * the parent directory before giving up.
     */
    public function wpConfigPath(Site $site): string
    {
        $inDocroot = rtrim($this->wpDirPath($site), '/').'/wp-config.php';

        if ($this->fileExists($site, $inDocroot)) {
            return $inDocroot;
        }

        $aboveDocroot = dirname(rtrim($this->wpDirPath($site), '/')).'/wp-config.php';

        if ($this->fileExists($site, $aboveDocroot)) {
            return $aboveDocroot;
        }

        // Neither confirmed present (e.g. the exists-check itself couldn't
        // reach the server) — return the docroot path so the caller's error
        // message at least points somewhere sensible.
        return $inDocroot;
    }

    private function fileExists(Site $site, string $path): bool
    {
        $escaped = escapeshellarg($path);

        return trim($this->ssh->exec($site->server, "test -f {$escaped} && echo yes")) === 'yes';
    }

    public function wpDirPath(Site $site): string
    {
        return $site->wp_path ?: '/sites/'.$site->domain.'/files';
    }
}
