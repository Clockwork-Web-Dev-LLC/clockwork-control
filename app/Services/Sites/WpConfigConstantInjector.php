<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Ssh\SshClient;
use RuntimeException;

/**
 * Idempotently ensures a `define('NAME', value);` line exists in a site's
 * wp-config.php. Inserted just BEFORE the `require_once ... wp-settings.php`
 * line — anything after that include never executes during a request, so
 * appending to EOF wouldn't take effect.
 *
 * Atomic: the new contents go to a temp file next to wp-config.php, which
 * is then `mv`ed into place (filesystem-local, atomic per POSIX). A copy of
 * the original is kept only while the write is in progress, mode 0600, and
 * is removed once the new file is checked; nothing is left behind.
 * wp-config.php often sits inside the docroot, and a non-.php copy of it
 * there would be served as plain text by the web server — database
 * credentials and salts included.
 *
 * Everything runs as the site's own system user (never root), so the file
 * keeps its owner; the mode is copied from the original with
 * `chmod --reference=`.
 */
class WpConfigConstantInjector
{
    public const PROVENANCE_COMMENT = '// added by Clockwork — see clockwork-companion CHANGELOG 1.16.9';

    public function __construct(
        private readonly SshClient $ssh,
        private readonly WpConfigExtractor $wpConfig,
    ) {}

    /**
     * Returns true if a write happened, false if the constant was already defined.
     *
     * @param  bool|int|string  $value  emitted as a PHP literal (true/false, integer, single-quoted string)
     */
    public function ensureDefined(Site $site, string $name, bool|int|string $value): bool
    {
        if (! preg_match('/^[A-Z][A-Z0-9_]*$/', $name)) {
            throw new RuntimeException("Invalid constant name: {$name}");
        }

        $path = $this->wpConfig->wpConfigPath($site);
        $contents = $this->readWpConfig($site, $path);

        if ($this->isAlreadyDefined($contents, $name)) {
            return false;
        }

        if (! preg_match('/^[ \t]*require_once[ \t(].*wp-settings\.php/m', $contents)) {
            throw new RuntimeException(
                "wp-config.php at {$path} has no `require_once ... wp-settings.php` marker — "
                ."refusing to inject {$name} (don't know where it'd take effect)."
            );
        }

        $newContents = $this->insertBeforeWpSettings($contents, $name, $value);

        $this->writeAtomically($site, $path, $newContents, $name);

        // Re-read and verify the constant is now present. Closes the loop on
        // any silent SSH/sudo failure that would otherwise leave us thinking
        // we wrote successfully.
        $verify = $this->readWpConfig($site, $path);
        if (! $this->isAlreadyDefined($verify, $name)) {
            throw new RuntimeException("Inject of {$name} into {$path} appeared to succeed but post-read doesn't show it.");
        }

        return true;
    }

    private function isAlreadyDefined(string $contents, string $name): bool
    {
        $pattern = '/define\s*\(\s*[\'"]'.preg_quote($name, '/').'[\'"]\s*,/';

        return (bool) preg_match($pattern, $contents);
    }

    private function insertBeforeWpSettings(string $contents, string $name, bool|int|string $value): string
    {
        if (is_string($value) && str_contains($value, "\0")) {
            throw new RuntimeException('NUL bytes are not allowed in wp-config constant values.');
        }

        $literal = $this->phpLiteral($value);
        $injection = self::PROVENANCE_COMMENT."\ndefine('{$name}', {$literal});\n\n";

        $new = preg_replace_callback(
            '/^([ \t]*require_once[ \t(].*wp-settings\.php.*)$/m',
            static fn (array $m): string => $injection.$m[1],
            $contents,
            1,
            $count
        );

        if ($count !== 1 || $new === null) {
            throw new RuntimeException('preg_replace_callback failed to insert before wp-settings marker.');
        }

        return $new;
    }

    private function phpLiteral(bool|int|string $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            default => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'",
        };
    }

    private function readWpConfig(Site $site, string $path): string
    {
        return $this->wpConfig->readWpConfig($site, $path);
    }

    /**
     * Back up, stage, swap and check in one script, run as the site user.
     * The new contents travel on stdin, never in the command line (they hold
     * the database password).
     *
     * The backup (`.wp-config.php.clockwork-bak.<random>`, 0600 via umask) is
     * removed as soon as the swapped-in file is confirmed to contain the
     * constant; if that check fails the original contents are written back
     * and the backup removed. Any failure before the swap leaves the live
     * file untouched and deletes the staging files. A permanent
     * `wp-config.php.clockwork-bak` left by older versions is deleted on the
     * way.
     */
    private function writeAtomically(Site $site, string $path, string $newContents, string $name): void
    {
        $siteUser = (string) $site->site_user;
        if (! SiteUserName::isValid($siteUser)) {
            throw new RuntimeException("Site {$site->domain} has no valid site_user; refusing to write wp-config.php as another user.");
        }

        $script = <<<'SH'
set -e
umask 077
P=$1; W=$2; RAND=$3; NEEDLE=$4
W_REAL=$(readlink -f -- "$W")
T_REAL=$(readlink -f -- "$P")
W_PARENT=$(dirname -- "$W_REAL")
case "$T_REAL" in
    "$W_REAL"/*|"$W_PARENT"/wp-config.php) ;;
    *) echo "refusing: $T_REAL is outside the site directory"; exit 4 ;;
esac
test -f "$T_REAL"
D=$(dirname -- "$T_REAL"); F=$(basename -- "$T_REAL")
cd -- "$D"
BAK=".$F.clockwork-bak.$RAND"
TMP=".$F.clockwork-tmp.$RAND"
SWAPPED=0
cleanup() {
    rm -f -- "$TMP"
    if [ "$SWAPPED" = 0 ]; then rm -f -- "$BAK"; fi
}
trap cleanup EXIT
if [ -f "$F.clockwork-bak" ] && [ ! -L "$F.clockwork-bak" ]; then rm -f -- "$F.clockwork-bak"; fi
cp -- "$F" "$BAK"
cat > "$TMP"
test -s "$TMP"
chmod --reference="$F" -- "$TMP"
mv -f -- "$TMP" "$F"
SWAPPED=1
if grep -qF -- "$NEEDLE" "$F"; then
    rm -f -- "$BAK"
    echo "__CW_WPCONFIG_WRITTEN__"
else
    cat -- "$BAK" > "$F"
    rm -f -- "$BAK"
    echo "constant missing after write; original restored"
    exit 5
fi
SH;

        $command = 'sh -c '.escapeshellarg($script).' _ '
            .escapeshellarg($path).' '
            .escapeshellarg(rtrim($this->wpConfig->wpDirPath($site), '/')).' '
            .bin2hex(random_bytes(6)).' '
            .escapeshellarg("define('{$name}',");

        if ($site->server->ssh_user === $siteUser) {
            $output = $this->ssh->execWithStdin($site->server, $command, $newContents);
        } elseif ($site->server->hasSudoAccess()) {
            $output = $this->ssh->execPrivileged(
                $site->server,
                SshClient::asUserWithStdin($siteUser, $command),
                stdin: $newContents,
            );
        } else {
            throw new RuntimeException("Server for {$site->domain} has no sudo access; cannot write wp-config.php as {$siteUser}.");
        }

        if (! str_contains($output, '__CW_WPCONFIG_WRITTEN__')) {
            throw new RuntimeException('wp-config write failed: '.trim($output));
        }
    }
}
