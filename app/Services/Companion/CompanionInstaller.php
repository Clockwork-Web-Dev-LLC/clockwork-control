<?php

namespace App\Services\Companion;

use App\Models\Site;
use App\Services\Gatekeeper\GatekeeperSettingsPusher;
use App\Services\Sites\SiteUserName;
use App\Services\Ssh\SshClient;
use App\Services\Updates\UpdateFailureStreakRecorder;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Contracts\CompanionInstaller as CompanionInstallerContract;
use Throwable;

/**
 * Deploys the Clockwork Companion mu-plugin onto a site.
 *
 * Two source modes:
 *   - dist_url:   fetch a published .zip, verify sha256, push base64
 *   - local_path: tar the dev repo at ~/Projects/clockwork-companion (default)
 *
 * Transport: ssh exec only (no rsync/scp dependency). The tarball is
 * shaped so that extracting at wp-content/mu-plugins/ produces:
 *   wp-content/mu-plugins/clockwork-companion.php   (loader)
 *   wp-content/mu-plugins/clockwork-companion/src/  (rest of source)
 *
 * Atomicity: extraction lands in a temp staging dir, then we rm the old
 * loader + dir and mv the staged ones into place. A failure mid-extract
 * leaves the previous version intact; a failure mid-swap is the only
 * window where mu-plugins is half-loaded (small, no easy way around it
 * without reload-tolerant code on the WP side).
 */
class CompanionInstaller implements CompanionInstallerContract
{
    public const RESULT_INSTALLED = 'installed';

    public const RESULT_UPDATED = 'updated';

    public const RESULT_ALREADY_CURRENT = 'already-current';

    public const RESULT_FAILED = 'failed';

    public const RESULT_SKIPPED_NOT_WP = 'skipped-not-wp';

    /** Upper bound on one install: upload, extract, secret push, health probe. */
    private const LOCK_SECONDS = 600;

    /** The extract step boots wp-cli twice (deactivate, activate). */
    private const EXTRACT_TIMEOUT_SECONDS = 120;

    public function __construct(
        private readonly SshClient $ssh,
        private readonly CompanionTarballBuilder $tarballBuilder,
    ) {}

    /**
     * @return array{result: string, message: string, output?: string, version?: string}
     */
    public function installOrUpdate(Site $site, bool $rotateSecret = false): array
    {
        $preflight = $this->preflight($site);
        if ($preflight !== null) {
            return $preflight;
        }

        // One install/update per site at a time. Two overlapping runs (a
        // double-clicked rotate, a fleet deploy meeting a UI install) would
        // each pick a secret and each push theirs, leaving the database and
        // the site disagreeing about which one is current.
        $lock = Cache::lock('companion_install:'.$site->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return [
                'result' => self::RESULT_FAILED,
                'message' => "Another Companion install or update is already running for {$site->domain}; try again when it finishes.",
            ];
        }

        try {
            // Re-read under the lock: a run that just finished may have
            // stored the secret this one should reuse.
            $site->refresh();

            return $this->installOrUpdateLocked($site, $rotateSecret);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{result: string, message: string, output?: string, version?: string}
     */
    private function installOrUpdateLocked(Site $site, bool $rotateSecret): array
    {
        try {
            $tarball = $this->tarballBuilder->acquire();
        } catch (Throwable $e) {
            return ['result' => self::RESULT_FAILED, 'message' => 'Could not acquire plugin source: '.$e->getMessage()];
        }

        // Decide secret BEFORE pushing anything — if rotating, the new value
        // is the one we'll persist + push; if not, reuse the existing one or
        // generate a fresh one if the site has none yet.
        $secret = $rotateSecret || ! is_string($site->companion_secret) || $site->companion_secret === ''
            ? bin2hex(random_bytes(32))
            : $site->companion_secret;

        $wpPath = $site->wp_path ?: '/sites/'.$site->domain.'/files';
        $extract = $this->extractOnRemote($site, $wpPath, $tarball);
        if ($extract['exit'] !== 0) {
            return [
                'result' => self::RESULT_FAILED,
                'message' => 'Remote extract failed (exit '.$extract['exit'].').',
                'output' => $extract['output'],
            ];
        }

        $pushSecret = $this->pushSecret($site, $wpPath, $secret);
        if ($pushSecret['exit'] !== 0) {
            return [
                'result' => self::RESULT_FAILED,
                'message' => 'wp-cli secret push failed (exit '.$pushSecret['exit'].').',
                'output' => $pushSecret['output'],
            ];
        }

        // Persist the secret before the verify call — the verify call ITSELF
        // signs with $site->companion_secret, so it has to be set on the model
        // first.
        $previouslyInstalled = (bool) $site->companion_installed;
        $site->companion_variant = 'companion';
        $site->companion_secret = $secret;
        $site->save();

        try {
            $health = (new ClockworkCompanionClient($site->fresh()))->health();
        } catch (Throwable $e) {
            return [
                'result' => self::RESULT_FAILED,
                'message' => 'Plugin extracted + secret stored, but /health probe failed: '.$e->getMessage(),
            ];
        }

        $version = (string) ($health['version'] ?? '');
        $capabilities = (array) ($health['capabilities'] ?? []);
        $previousVersion = $site->companion_version;

        $site->forceFill([
            'companion_installed' => true,
            'companion_version' => $version,
            'companion_capabilities' => $capabilities,
            'companion_last_seen_at' => now(),
        ])->save();

        // Push active white-label branding if configured (best-effort, non-blocking)
        try {
            app(CompanionBrandingManager::class)->syncSite($site->fresh());
        } catch (Throwable) {
            // Non-blocking on install
        }

        try {
            app(UpdateFailureStreakRecorder::class)->maybePushExceptions($site->fresh());
        } catch (Throwable) {
            // Non-blocking on install
        }

        try {
            app(GatekeeperSettingsPusher::class)->maybePush($site->fresh());
        } catch (Throwable) {
            // Non-blocking on install
        }

        if (! $previouslyInstalled) {
            $result = self::RESULT_INSTALLED;
            $message = "Companion {$version} installed on {$site->domain}.";
        } elseif ($previousVersion !== $version) {
            $result = self::RESULT_UPDATED;
            $message = "Companion upgraded {$previousVersion} → {$version} on {$site->domain}.";
        } else {
            $result = self::RESULT_ALREADY_CURRENT;
            $message = "Companion {$version} already current on {$site->domain}; secret refreshed.";
        }

        return [
            'result' => $result,
            'message' => $message,
            'version' => $version,
        ];
    }

    /**
     * @return null|array{result: string, message: string}
     */
    private function preflight(Site $site): ?array
    {
        if (! $site->is_wordpress) {
            return ['result' => self::RESULT_SKIPPED_NOT_WP, 'message' => 'Not a WordPress site.'];
        }
        if (! $site->server) {
            return ['result' => self::RESULT_FAILED, 'message' => 'Site has no linked server.'];
        }
        if (! SiteUserName::isValid($site->site_user)) {
            return ['result' => self::RESULT_FAILED, 'message' => 'Site has no valid site_user; cannot drop privileges to install.'];
        }
        if (! $site->server->hasSudoAccess()) {
            return ['result' => self::RESULT_FAILED, 'message' => 'Server has no sudo password stored; cannot run wp-cli as the site user.'];
        }

        return null;
    }

    /**
     * @return array{output: string, exit: int}
     */
    private function extractOnRemote(Site $site, string $wpPath, string $base64Tarball): array
    {
        // The base64 payload is too large to inline in a single `bash -c` call
        // — at ~130 KB it crosses Linux's ARG_MAX once the sudo+escapeshellarg
        // wrapping doubles it. Stream it up in chunks to a /tmp staging file
        // first (as the SSH user, no sudo needed — /tmp is world-writable),
        // then the extract script reads the file and pipes through base64 -d.
        $remoteB64Path = '/tmp/clockwork-companion-stage-'.bin2hex(random_bytes(8)).'.b64';
        $upload = $this->uploadBase64ToRemote($site, $remoteB64Path, $base64Tarball);
        if ($upload['exit'] !== 0) {
            return $upload;
        }

        $escapedB64Path = escapeshellarg($remoteB64Path);
        $escapedWpPath = escapeshellarg($wpPath);
        // A fresh name per run, so a run can never delete another's stage.
        $stage = '.clockwork-stage-'.bin2hex(random_bytes(6));

        // Atomic swap pattern: stage in .clockwork-stage inside wp-content/plugins,
        // move clockwork-companion.php into clockwork-companion/ so it runs as a
        // standard WordPress plugin (eligible for GitHub Releases self-updates),
        // swap into wp-content/plugins/clockwork-companion, remove any legacy
        // mu-plugins copy, and activate via wp-cli. All as the site_user so file
        // ownership is right by construction. The /tmp staging file is owned by
        // clockwork-deploy (the SSH user), so cleanup happens OUTSIDE the sudo'd
        // block — the site_user can't delete a file it doesn't own.
        $script = <<<BASH
set -euo pipefail
WP_PATH={$escapedWpPath}
PLUGINS="\$WP_PATH/wp-content/plugins"
MU="\$WP_PATH/wp-content/mu-plugins"
mkdir -p "\$PLUGINS"
cd "\$PLUGINS"
STAGE={$stage}
trap 'rm -rf "\$STAGE"' EXIT
mkdir "\$STAGE"
base64 -d < {$escapedB64Path} | tar -xzf - -C "\$STAGE"
if [ -f "\$STAGE/clockwork-companion.php" ] && [ -d "\$STAGE/clockwork-companion" ]; then
    mv "\$STAGE/clockwork-companion.php" "\$STAGE/clockwork-companion/clockwork-companion.php"
fi
rm -rf clockwork-companion
mv "\$STAGE/clockwork-companion" .
rm -f "\$MU/clockwork-companion.php"
rm -rf "\$MU/clockwork-companion"
rm -f "\$MU/clockwork-renegade.php"
rm -rf "\$MU/clockwork-renegade"
rm -rf clockwork-renegade
/usr/local/bin/wp --path="\$WP_PATH" --skip-plugins --skip-themes plugin deactivate clockwork-renegade >/dev/null 2>&1 || true
/usr/local/bin/wp --path="\$WP_PATH" --skip-plugins --skip-themes plugin activate clockwork-companion >/dev/null 2>&1 || true
echo "OK: companion staged at \$PLUGINS/clockwork-companion"
BASH;

        $result = $this->runAsSiteUser($site, $script, timeoutSeconds: self::EXTRACT_TIMEOUT_SECONDS);

        // Best-effort cleanup of the /tmp staging file regardless of extract
        // success — leaking these would slowly fill /tmp on busy fleets. The
        // file is owned by clockwork-deploy, so cleanup runs without sudo.
        $this->ssh->exec($site->server, 'rm -f '.$escapedB64Path);

        return $result;
    }

    /**
     * Chunk-upload a base64 string to a remote file. Each chunk fits well
     * under ARG_MAX (~128 KB on Linux). First chunk truncates the file,
     * subsequent chunks append. Uses `printf %s` (not echo) to avoid the
     * trailing newline that would corrupt the concatenation.
     *
     * @return array{output: string, exit: int}
     */
    private function uploadBase64ToRemote(Site $site, string $remotePath, string $base64): array
    {
        $chunkSize = 50_000;
        $chunks = str_split($base64, $chunkSize);
        $escPath = escapeshellarg($remotePath);

        foreach ($chunks as $i => $chunk) {
            $redirect = $i === 0 ? '>' : '>>';
            $cmd = 'printf %s '.escapeshellarg($chunk).' '.$redirect.' '.$escPath;
            $out = trim($this->ssh->exec($site->server, $cmd));
            if ($out !== '') {
                // Any non-empty output from a pure write is a failure (no
                // success message, no shell prompt). Surface the message.
                return [
                    'exit' => 1,
                    'output' => "uploadBase64ToRemote chunk {$i} of ".count($chunks)." failed: {$out}",
                ];
            }
        }

        return ['exit' => 0, 'output' => 'uploaded '.count($chunks).' chunk(s)'];
    }

    /**
     * Pushes the HMAC secret into wp_options. Three-step to handle a Redis
     * object-cache trap on SpinupWP-managed sites:
     *
     * **The trap.** SpinupWP installs a Redis object-cache drop-in
     * (`wp-content/object-cache.php`). If we ever drop the row from wp_options
     * directly via SQL — cleanup path, partial uninstall — without flushing
     * the cache, the Redis cache still holds the old value. A bare `wp option
     * update` then calls update_option(), which reads cache (value X),
     * tries UPDATE on the DB row (finds none), returns false → "Could not
     * update option" with exit 1. `wp option delete` SHOULD invalidate the
     * cache, but in practice the alloptions blob (where autoloaded options
     * live) keeps the stale value across wp-cli invocations.
     *
     * **The fix.** `wp cache flush` first — clears Redis entirely. Then the
     * NEXT wp-cli boot re-runs Companion's `Secret::ensure()` which sees a
     * truly empty option (cache miss + DB miss), auto-creates a fresh random
     * value via add_option (which inserts into BOTH DB and cache cleanly),
     * and our `option update` then overwrites that with OUR secret value
     * (cache says fresh-auto-value, OUR value differs → UPDATE succeeds).
     *
     * Cost of cache flush: a brief cold-cache page load on this site for
     * the next visitor — measured in tens of ms, invisible to humans. Worth
     * it for installer reliability.
     *
     * **Idempotency.** WP's `update_option()` returns false when the new
     * value equals the existing value — long-standing quirk. wp-cli surfaces
     * that false as exit 1 with "Could not update option", which we used to
     * treat as a hard failure. On re-installs (where $site->companion_secret
     * already matches what's stored remotely) that meant every re-install
     * after the first one looked broken. Fix: read the current value first
     * and skip the write entirely when it's already what we want.
     *
     * @return array{output: string, exit: int}
     */
    private function pushSecret(Site $site, string $wpPath, string $secret): array
    {
        // Read first. If the remote already has our exact secret, skip the
        // write entirely — saves a Redis cache flush on every re-install.
        $readScript = sprintf(
            '/usr/local/bin/wp --path=%s option get clockwork_companion_secret 2>/dev/null',
            escapeshellarg($wpPath),
        );
        $read = $this->runAsSiteUser($site, $readScript);
        if ($read['exit'] === 0 && trim($read['output']) === $secret) {
            return ['output' => 'OK: secret already matches; no write needed', 'exit' => 0];
        }

        // **The bulletproof path.** Skip wp-cli's `option update` (which
        // routes through WP's update_option, which on Redis-backed sites
        // sometimes returns false for reasons that are hard to debug
        // remotely — stale alloptions cache, hook vetoes, value-comparison
        // false-negatives). Instead: a direct SQL upsert via `wp db query`,
        // then a cache flush so the next request reads our row fresh.
        //
        // Why upsert (INSERT ... ON DUPLICATE KEY UPDATE) over delete+add:
        // delete+add briefly leaves the option missing, and a Companion REST
        // request landing in that window would 401. Upsert is one statement,
        // atomic at the row level — no missing-secret window.
        //
        // `wp db query` runs against the same DB connection wp-cli uses,
        // so prefix is correct (it reads $table_prefix from wp-config) and
        // sudo-context credentials apply. The autoload='no' matches what
        // option update --autoload=no would have set.
        //
        // We read the table_prefix LIVE from wp-config via wp-cli rather
        // than trusting `$site->table_prefix` because the cached value drifts
        // after a migration (we saw a site whose new server had a custom
        // prefix while our DB still had the default 'wp_', producing a
        // misleading "Table 'db.wp_options' doesn't exist" error).
        $prefixScript = sprintf(
            '/usr/local/bin/wp --path=%s config get table_prefix 2>/dev/null',
            escapeshellarg($wpPath),
        );
        $prefixRead = $this->runAsSiteUser($site, $prefixScript);
        if ($prefixRead['exit'] !== 0 || trim($prefixRead['output']) === '') {
            return [
                'output' => "Could not read table_prefix from wp-config (exit {$prefixRead['exit']}): ".$prefixRead['output'],
                'exit' => 1,
            ];
        }
        $tablePrefix = trim($prefixRead['output']);
        if (! preg_match('/^[a-z0-9_]+$/i', $tablePrefix)) {
            return ['output' => "table_prefix '{$tablePrefix}' contains invalid characters; refusing to interpolate", 'exit' => 1];
        }
        // Refresh our cache so future operations (this same controller hit,
        // future scheduled jobs) work with the actual prefix.
        if ($site->table_prefix !== $tablePrefix) {
            $site->forceFill(['table_prefix' => $tablePrefix])->save();
        }
        $optionsTable = $tablePrefix.'options';

        // The SQL carries the secret, so it goes to `wp db query` on stdin
        // rather than as an argument: a command line is readable by every
        // local user in /proc/<pid>/cmdline while it runs.
        //
        // The plugin also accepts a not-yet-confirmed secret stored under
        // clockwork_companion_secret_pending (two-phase rotation). Writing the
        // secret directly here bypasses that handshake, so drop any pending
        // value in the same transaction; otherwise a stale pending secret
        // would stay valid alongside the new one.
        $sqlEsc = str_replace(['\\', "'"], ['\\\\', "''"], $secret);
        $sql = "START TRANSACTION;\n"
            ."INSERT INTO `{$optionsTable}` (option_name, option_value, autoload) "
            ."VALUES ('clockwork_companion_secret', '{$sqlEsc}', 'no') "
            ."ON DUPLICATE KEY UPDATE option_value = '{$sqlEsc}', autoload = 'no';\n"
            ."DELETE FROM `{$optionsTable}` WHERE option_name = 'clockwork_companion_secret_pending';\n"
            ."COMMIT;\n";

        $script = sprintf(
            '/usr/local/bin/wp --path=%s db query && echo OK: secret upserted',
            escapeshellarg($wpPath),
        );

        $result = $this->runAsSiteUser($site, $script, $sql);

        // Best-effort cache flush, run separately and its result ignored —
        // chaining it with && used to fail this whole step whenever the
        // flush itself failed (seen live on a site with no active object
        // cache), even though the SQL write above had already succeeded,
        // and swallowing its output into /dev/null hid the real cause
        // behind the db query's own unrelated success message.
        $this->runAsSiteUser($site, sprintf('/usr/local/bin/wp --path=%s cache flush', escapeshellarg($wpPath)));

        return $result;
    }

    /**
     * Run an arbitrary bash script as the site_user via sudo. The sudo
     * password reaches the remote shell on stdin (SshClient::execPrivileged),
     * never on the command line.
     *
     * `echo` (not `printf %s`) for the password feed: `printf %s` omits the
     * trailing newline, so sudo -S waits on EOF rather than seeing a
     * line-terminator. On these SpinupWP-managed Ubuntu hosts, that timing
     * makes some wp subcommands (notably `option update` and `core
     * verify-checksums`) start before sudo's stdin handler unblocks,
     * exiting silently with empty output. `echo` adds the newline so sudo
     * sees a complete line and accepts the password cleanly.
     *
     * `-p ''` suppresses sudo's password prompt. Without it, sudo emits
     * "[sudo] password for clockwork-deploy: " on stderr, which gets folded into
     * the captured output by the `2>&1` below. That contamination breaks
     * any code that does string comparison or value-extraction on the
     * captured stdout (e.g. reading back wp option values, parsing
     * `wp config get` output for table_prefix).
     *
     * @return array{output: string, exit: int}
     */
    /**
     * SSH `wp cache flush` for Spinup sites whose Companion is too old to
     * advertise cache-flush. Best-effort; callers treat a non-zero exit as skip.
     *
     * @return array{output: string, exit: int}
     */
    public function flushWpCache(Site $site): array
    {
        $wpPath = (string) $site->wp_path;
        if ($wpPath === '' || ! $site->site_user || ! $site->server) {
            return ['output' => 'missing SSH path or site user', 'exit' => 1];
        }

        $script = sprintf(
            '/usr/local/bin/wp --path=%s cache flush',
            escapeshellarg($wpPath),
        );

        return $this->runAsSiteUser($site, $script);
    }

    /**
     * $input, when given, becomes the script's stdin. It travels over the
     * SSH channel's stdin, never in a command line, so it can carry secrets.
     */
    private function runAsSiteUser(Site $site, string $script, ?string $input = null, ?int $timeoutSeconds = null): array
    {
        $sentinel = '__CLOCKWORK_COMPANION_EXIT__';

        if ($site->server && $site->server->ssh_user === $site->site_user) {
            $cmd = sprintf('bash -c %s 2>&1; echo "%s:$?"', escapeshellarg($script), $sentinel);

            $raw = $input === null
                ? $this->ssh->exec($site->server, $cmd, $timeoutSeconds)
                : $this->ssh->execWithStdin($site->server, $cmd, $input, $timeoutSeconds);

            return $this->parseSentinelOutput($raw, $sentinel);
        }

        if ($input !== null) {
            $inner = SshClient::asUserWithStdin((string) $site->site_user, 'bash -c '.escapeshellarg($script).' 2>&1')
                .'; echo "'.$sentinel.':$?"';

            return $this->parseSentinelOutput($this->ssh->execPrivileged($site->server, $inner, $timeoutSeconds, stdin: $input), $sentinel);
        }

        $inner = sprintf(
            'echo "$CW_SUDO_PW" | sudo -S -p "" -u %s bash -c %s 2>&1; echo "%s:$?"',
            escapeshellarg((string) $site->site_user),
            escapeshellarg($script),
            $sentinel,
        );

        return $this->parseSentinelOutput($this->ssh->execPrivileged($site->server, $inner, $timeoutSeconds), $sentinel);
    }

    /**
     * @return array{output: string, exit: int}
     */
    private function parseSentinelOutput(string $raw, string $sentinel): array
    {
        $exit = -1;
        if (preg_match('/'.$sentinel.':(\d+)/', $raw, $m)) {
            $exit = (int) $m[1];
            $raw = (string) preg_replace('/\s*'.$sentinel.':\d+\s*$/', '', $raw);
        }

        return ['output' => trim($raw), 'exit' => $exit];
    }
}
