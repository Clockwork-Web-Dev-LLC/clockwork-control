<?php

namespace App\Services\Security;

use App\Models\Site;
use App\Models\SiteSecurityScan;
use App\Services\Ssh\SshClient;
use Modules\Core\Contracts\HostingProvider;
use Modules\Pressable\PressableCommandRunner;
use Throwable;

/**
 * Runs `wp core verify-checksums` over SSH and returns a SecurityScanResult.
 *
 * wp-cli's verify-checksums command compares every file in the WordPress core
 * manifest (wp-admin, wp-includes, top-level loader files) against the SHA256
 * checksums published at api.wordpress.org/core/checksums/1.0/. Any modified
 * or missing core file is flagged on a separate "Warning:" line.
 *
 * Importantly: this catches the canonical hostile-modification cases (PHP
 * shells dropped into wp-includes, base64 backdoors prepended to wp-load.php,
 * tampered wp-cron) that no remote scanner can see — the entire point of
 * doing this server-side rather than relying on Sucuri's HTML-render scan.
 *
 * Output shape (wp-cli 2.x, no --format flag exists for this subcommand):
 *   Warning: File doesn't verify against checksum: wp-includes/load.php
 *   Warning: File should not exist: wp-content/uploads/wp-shell.php
 *   Warning: File is missing: wp-admin/includes/file.php
 *
 * Exit codes: 0 = all files verified, non-zero = at least one warning OR
 * wp-cli could not boot. We discriminate on the output content — a non-zero
 * exit with "Warning: File" lines is a real finding (status=issues_found);
 * a non-zero exit with anything else is wp-cli failure (status=failed).
 */
class WpCoreChecksumVerifier
{
    /**
     * Files WordPress ships but that hosts and hardening guides commonly
     * remove because they leak the WP version. Their absence is intentional,
     * not tampering — silently filter them out of the "missing" list so the
     * scan doesn't flag every hardened site every week.
     *
     * - license.txt / readme.html — disclosure files; Wordfence, iThemes,
     *   and Sucuri all recommend removing them.
     * - wp-config-sample.php — sample file; not used at runtime, often
     *   stripped after install.
     */
    private const EXPECTED_ABSENT = [
        'license.txt',
        'readme.html',
        'wp-config-sample.php',
    ];

    /**
     * Files WordPress 7.0+ ships in wp-includes that wp-cli's verify-checksums
     * flags as "should not exist" because the checksum manifest at
     * api.wordpress.org/core/checksums/1.0/ doesn't list them.
     *
     * wp-includes/php-ai-client/ — the AI Client SDK bundled since WP 7.0
     *   (make.wordpress.org/core/2026/03/24/introducing-the-ai-client-in-wordpress-7-0/).
     *   A stock 7.1 tree holds autoload.php plus PHP classes under src/ and
     *   third-party/, and nothing else, so only those shapes are exempt.
     *
     * Both exemptions apply only when the site runs WordPress 7.0 or later:
     * on 6.x neither exists in core, so a file at one of these paths is
     * exactly what an attacker hiding a shell would plant, and must be
     * reported.
     */
    private const KNOWN_SAFE_UNEXPECTED_AI_CLIENT_PATTERN = '#^wp-includes/php-ai-client/(?:autoload\.php|(?:src|third-party)/(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*/)*[A-Za-z0-9_-]+\.php)$#';

    /**
     * `.htaccess` deny-execution stubs (blocking .php/.phtml/etc.) found
     * throughout wp-includes/ on WP 7.x sites — the opposite of tampering.
     * Scattered across hundreds of subdirectories, so matched by pattern.
     * Same WordPress 7.0+ gate as above.
     */
    private const KNOWN_SAFE_UNEXPECTED_HTACCESS_PATTERN = '#^wp-includes/(?:[^/]+/)*\.htaccess$#';

    /** The first WordPress release that ships the files above. */
    private const KNOWN_SAFE_UNEXPECTED_MIN_WP = '7.0';

    /** Pressable's fixed document root — see PressableCompanionInstaller::DOCROOT. */
    private const PRESSABLE_DOCROOT = '/srv/htdocs';

    /** Reported files hashed per scan over SSH or a command runner. */
    private const MAX_HASHED_PATHS = 200;

    /** Files hashed per scan on Pressable (output budget, see verifyViaPressable()). */
    private const PRESSABLE_PROBE_MAX_PATHS = 5;

    public function __construct(
        private readonly SshClient $ssh,
        private readonly PressableCommandRunner $pressableRunner,
    ) {}

    /**
     * Whether verify() has any way to run wp-cli on this site: root SSH to a
     * tracked server, Pressable's command API, or the host's own command
     * runner. Mirrors verify()'s dispatch. A site with none of these (a
     * standalone site on a host we have no shell access to) can never be
     * checked, so the nightly run skips it instead of recording a failure.
     */
    public function hasTransport(Site $site): bool
    {
        $host = $site->host();

        return $host->supports(HostingProvider::CAP_SSH)
            || $site->isPressable()
            || $host->commandRunner() !== null;
    }

    public function verify(Site $site): SecurityScanResult
    {
        $started = (int) (microtime(true) * 1000);

        if (! $site->is_wordpress) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Skipped — site is not flagged as WordPress.',
                error: 'not_wordpress',
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        // Dispatch on the CAP_SSH capability rather than isPressable() for
        // the root-SSH branch — this is the actual question ("does this
        // provider give root/sudo SSH against a tracked Server row"), not
        // "is it specifically SpinupWP". CAP_SSH's own contract docblock
        // ties it to server_id being populated — providers with real,
        // direct per-site SSH but no Server row (WP Engine, Kinsta) are
        // CAP_SSH=false despite genuinely having SSH, same as Pressable.
        //
        // Below that split: verifyViaPressable() stays an isPressable()
        // identity check (not capability-based) because its quirks — a
        // fixed docroot, wp-cli's --path bug on Pressable's shim — are
        // genuinely Pressable-specific, not generalizable. Everything else
        // without CAP_SSH goes through verifyViaCommandRunner(), the
        // generic path for a real (but root/Server-less) SSH-shaped
        // SiteCommandRunner.
        if (! $site->host()->supports(HostingProvider::CAP_SSH)) {
            return $site->isPressable()
                ? $this->verifyViaPressable($site, $started)
                : $this->verifyViaCommandRunner($site, $started);
        }

        if (! $site->server || $site->server->is_ignored) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Skipped — server missing or ignored.',
                error: 'server_unavailable',
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        if (! $site->site_user || ! $site->server->hasSudoAccess()) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Skipped — missing site_user or sudo password.',
                error: 'missing_credentials',
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        $wpPath = $site->resolveWpPath();
        if ($wpPath === null) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Skipped — no wp_path recorded and this hosting provider has no known on-disk convention.',
                error: 'unknown_wp_path',
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        $sentinel = '__CLOCKWORK_WP_EXIT__';

        // Feed the password with `echo` (which appends \n) rather than
        // `printf %s` (no trailing newline). The newline matters: sudo -S
        // reads a complete line for the password; without the terminator
        // sudo waits on EOF, and on these SpinupWP-managed Ubuntu hosts
        // wp-cli starts before sudo's stdin handler unblocks for some
        // subcommands (notably `core verify-checksums`), exiting silently
        // with empty output. WpPluginDetector hides this on the same
        // hosts only because its trailing `| grep ... || true` masks the
        // exit code. Always echo here, never printf.
        $inner = sprintf(
            'echo "$CW_SUDO_PW" | sudo -S -u %s /usr/local/bin/wp --path=%s core verify-checksums 2>&1; echo "%s:$?"',
            escapeshellarg($site->site_user),
            escapeshellarg($wpPath),
            $sentinel,
        );

        $cmd = sprintf(
            'CW_SUDO_PW=%s bash -c %s',
            escapeshellarg((string) $site->server->ssh_password),
            escapeshellarg($inner),
        );

        try {
            // verify-checksums hashes every core file; on small VPSes this can
            // run 60-90 seconds. The default 30s read-timeout truncates output
            // and we lose the sentinel, so we extend it for this command.
            $raw = $this->ssh->exec($site->server, $cmd, 180);
        } catch (Throwable $e) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'SSH connection failed.',
                error: substr($e->getMessage(), 0, 480),
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        [$exit, $raw] = self::extractExit($raw, $sentinel);
        // sudo writes "[sudo] password for <user>:" to stderr even with -S;
        // strip it so the parser sees clean "Warning: File..." lines.
        $raw = (string) preg_replace('/\[sudo\] password for [^:]+:\s*/', '', $raw);
        $rawTrim = trim($raw);
        $elapsed = (int) (microtime(true) * 1000) - $started;

        $server = $site->server;
        $siteUser = (string) $site->site_user;
        $probe = function (array $paths) use ($server, $siteUser, $wpPath): ?array {
            // Read-only, so no password: as root, drop to the site user with
            // sudo -n (the file viewer's convention); otherwise read as the
            // SSH user, which can read world-readable core files.
            $script = 'cd '.escapeshellarg($wpPath).' || exit 1; '.self::probeScript($paths);
            $command = $server->ssh_user === 'root' && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/i', $siteUser) === 1
                ? 'sudo -n -u '.escapeshellarg($siteUser).' bash -c '.escapeshellarg($script)
                : 'bash -c '.escapeshellarg($script);
            try {
                return self::parseProbeOutput($this->ssh->exec($server, $command, 60), $paths);
            } catch (Throwable) {
                return null;
            }
        };

        return $this->parseAndRecord($site, $rawTrim, $exit, $wpPath, $elapsed, $probe);
    }

    /**
     * Read the exit code the command appended as its very last line and
     * strip that line. Only a sentinel on the final line counts: wp-cli's
     * output comes first and repeats file paths from the site, so a file
     * named after the sentinel (or a crafted warning line) must not be able
     * to supply the exit code.
     *
     * @return array{0: int, 1: string} [exit (-1 when absent), output without the sentinel line]
     */
    private static function extractExit(string $raw, string $sentinel): array
    {
        if (preg_match('/(?:\A|\n)'.preg_quote($sentinel, '/').':(\d+)\s*\z/', $raw, $m, PREG_OFFSET_CAPTURE)) {
            return [(int) $m[1][0], substr($raw, 0, $m[0][1])];
        }

        return [-1, $raw];
    }

    /**
     * Pressable path: no SSH, no sudo — wp-cli runs directly via
     * PressableCommandRunner's async-command-API wrapper. One caveat vs. the
     * SSH path: that wrapper's output is `tail -c 700`'d (Pressable's activity
     * log truncates around ~1KB total), so a severely compromised site with a
     * long findings list may only show its last few warnings. A clean site
     * (empty output) or a lightly-flagged one is unaffected — this only
     * matters for exact enumeration on a badly-compromised site, where the
     * STATUS_ISSUES_FOUND flag itself still fires correctly either way.
     */
    private function verifyViaPressable(Site $site, int $started): SecurityScanResult
    {
        if ($site->pressable_site_id === null) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Skipped — site has no pressable_site_id.',
                error: 'missing_pressable_site_id',
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        try {
            // Pressable's wp-cli shim doesn't honor --path= the way stock
            // wp-cli does (confirmed live: returns "This does not seem to be
            // a WordPress install" with --path, succeeds with cd) — has to
            // run from inside the docroot, matching PressableCompanionInstaller's
            // own convention for every other wp-cli call on this platform.
            $result = $this->pressableRunner->run(
                $site->pressable_site_id,
                'cd '.self::PRESSABLE_DOCROOT.' && wp core verify-checksums 2>&1',
                120,
            );
        } catch (Throwable $e) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Pressable command failed.',
                error: substr($e->getMessage(), 0, 480),
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        $elapsed = (int) (microtime(true) * 1000) - $started;

        if ($result['exit'] === null) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Pressable command did not complete.',
                details: ['output' => $result['output']],
                error: substr($result['output'], 0, 480),
                elapsedMs: $elapsed,
            );
        }

        $siteId = $site->pressable_site_id;
        $probe = function (array $paths) use ($siteId): ?array {
            // Pressable's activity log keeps about 1KB per command, command
            // text included, so only a handful of paths fit in one call.
            $paths = array_slice($paths, 0, self::PRESSABLE_PROBE_MAX_PATHS);
            try {
                $r = $this->pressableRunner->run($siteId, 'cd '.self::PRESSABLE_DOCROOT.' && { '.self::probeScript($paths).'; }', 60);
            } catch (Throwable) {
                return null;
            }

            return $r['exit'] === null ? null : self::parseProbeOutput($r['output'], $paths);
        };

        return $this->parseAndRecord($site, trim($result['output']), $result['exit'], self::PRESSABLE_DOCROOT, $elapsed, $probe);
    }

    /**
     * Generic path for a hosting provider with real, direct per-site SSH
     * but no Server row and no root/sudo layer (e.g. WP Engine, Kinsta) —
     * SiteCommandRunner fits cleanly here specifically because there's no
     * sudo/privilege-drop wrapping needed: a real per-site SSH gateway
     * already lands you as exactly the right user, unlike SpinupWP's
     * root-then-sudo-to-site_user shape above.
     *
     * SiteCommandRunner::run() returns only a string, no exit code — the
     * sentinel-echo trick recovers one, same technique the root-SSH branch
     * above uses. This only works because SSH-shaped SiteCommandRunner
     * implementations return raw shell output regardless of exit code (see
     * SiteCommandRunner's own docblock) rather than throwing on non-zero
     * exit the way PressableApiCommandRunner does — `wp core
     * verify-checksums` deliberately exits non-zero on every real finding,
     * so a throw-on-nonzero transport would turn every finding into an
     * uncaught exception instead of a parseable result.
     *
     * Assumes the SSH session's working directory is already the site's
     * WordPress root — true for a genuinely per-site-scoped SSH gateway,
     * unlike Pressable's async command layer above (which needs an
     * explicit cd into a fixed docroot). Confirm this assumption against a
     * live account for each new provider before relying on it in
     * production — it's a reasonable default, not a verified fact.
     */
    private function verifyViaCommandRunner(Site $site, int $started): SecurityScanResult
    {
        $runner = $site->host()->commandRunner();
        if ($runner === null) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Skipped — hosting provider has no command runner.',
                error: 'no_command_runner',
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        $sentinel = '__CLOCKWORK_WP_EXIT__';
        $cmd = 'wp core verify-checksums 2>&1; echo "'.$sentinel.':$?"';

        try {
            $raw = $runner->run($site, $cmd, 180);
        } catch (Throwable $e) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'Remote command failed.',
                error: substr($e->getMessage(), 0, 480),
                elapsedMs: (int) (microtime(true) * 1000) - $started,
            );
        }

        [$exit, $raw] = self::extractExit($raw, $sentinel);
        $elapsed = (int) (microtime(true) * 1000) - $started;

        $probe = function (array $paths) use ($runner, $site): ?array {
            try {
                return self::parseProbeOutput($runner->run($site, self::probeScript($paths), 60), $paths);
            } catch (Throwable) {
                return null;
            }
        };

        return $this->parseAndRecord($site, trim($raw), $exit, '(site root)', $elapsed, $probe);
    }

    /**
     * Shared by both transports: parses raw `wp core verify-checksums`
     * output into structured findings and builds the final SecurityScanResult.
     */
    /**
     * @param  ?\Closure(list<string>): ?array{version: ?string, hashes: array<string, string>}  $probe
     *                                                                                                   one extra command over the same transport (see probeCommand())
     */
    private function parseAndRecord(Site $site, string $rawTrim, int $exit, string $wpPath, int $elapsed, ?\Closure $probe = null): SecurityScanResult
    {
        // Parse "Warning: File ..." lines into structured findings. The exact
        // wording varies by wp-cli version — match all known phrasings for
        // "missing": "File is missing:" (older) and "File doesn't exist:"
        // (newer 2.x). Without both, a stripped-readme.html site falls all
        // the way through to the "wp-cli failed" branch and gets recorded
        // as STATUS_FAILED instead of as a parseable finding.
        //
        // Every path wp-cli reports is a finding and is kept. A filter that
        // discarded "unsafe looking" paths here (anything containing "..")
        // made the scan lie: `wp-includes/shell..php` is an ordinary filename,
        // its warning was thrown away, and with only ignored warnings left
        // the site was recorded CLEAN. Path safety is enforced where a path
        // is used — the file viewer checks realpath containment on the
        // server before reading — not by pretending the file was not reported.
        // Only control characters are stripped, so the stored value is safe
        // to display.
        $clean = static function (string $p): string {
            $p = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $p));

            return $p === '' ? '(unnamed file)' : $p;
        };

        $modified = [];
        $missing = [];
        $shouldNotExist = [];
        foreach (preg_split('/\r?\n/', $rawTrim) as $line) {
            if (preg_match('/^(?:Warning:\s+)?File doesn\'t verify against checksum:\s*(.+)$/', $line, $m)) {
                $modified[] = $clean($m[1]);
            } elseif (preg_match('/^(?:Warning:\s+)?File (?:is missing|doesn\'t exist):\s*(.+)$/', $line, $m)) {
                $missing[] = $clean($m[1]);
            } elseif (preg_match('/^(?:Warning:\s+)?File should not exist:\s*(.+)$/', $line, $m)) {
                $shouldNotExist[] = $clean($m[1]);
            }
        }

        // Filter expected-absent disclosure files out of "missing". They're
        // not tampering signal; their removal is a hardening practice. If
        // every parsed "missing" line falls in this list, the scan is clean
        // even though wp-cli's exit code was non-zero.
        $ignoredMissing = [];
        $missing = array_values(array_filter(
            $missing,
            function (string $f) use (&$ignoredMissing) {
                if (in_array($f, self::EXPECTED_ABSENT, true)) {
                    $ignoredMissing[] = $f;

                    return false;
                }

                return true;
            }
        ));

        // Filter known-safe "unexpected" files — legitimate WP 7 additions
        // that the WP-CLI checksum manifest hasn't caught up to yet — but only
        // once the site is known to run 7.0+. The version comes from the
        // Companion snapshot; without one it is read from the site itself.
        //
        // The same single extra command hashes every reported modified or
        // unexpected file, so an allowlist entry can be tied to the content
        // that was approved (CoreChecksumAllowlist) and a later change to an
        // allowlisted file is reported again. It runs only when the scan
        // reported something, so a clean site costs nothing extra.
        $ignoredUnexpected = [];
        $ignoredAiClient = 0;
        $ignoredHtaccess = 0;
        $candidates = array_values(array_filter($shouldNotExist, fn (string $f) => self::knownSafeKind($f) !== null));
        $wpVersion = $candidates !== [] ? self::snapshotWpVersion($site) : null;
        $needVersion = $candidates !== [] && $wpVersion === null;
        $exemptKnown = $wpVersion !== null && self::isAtLeast($wpVersion, self::KNOWN_SAFE_UNEXPECTED_MIN_WP);
        $hashPaths = array_values(array_unique(array_merge(
            $modified,
            $exemptKnown ? array_values(array_diff($shouldNotExist, $candidates)) : $shouldNotExist,
        )));
        $hashPaths = array_slice($hashPaths, 0, self::MAX_HASHED_PATHS);
        $probed = null;
        if ($probe !== null && ($hashPaths !== [] || $needVersion)) {
            $probed = $probe($hashPaths);
        }
        if ($needVersion) {
            $wpVersion = $probed['version'] ?? null;
        }
        $exemptionsApply = $wpVersion !== null && self::isAtLeast($wpVersion, self::KNOWN_SAFE_UNEXPECTED_MIN_WP);
        if ($exemptionsApply) {
            $shouldNotExist = array_values(array_filter(
                $shouldNotExist,
                function (string $f) use (&$ignoredUnexpected, &$ignoredAiClient, &$ignoredHtaccess) {
                    $kind = self::knownSafeKind($f);
                    if ($kind === null) {
                        return true;
                    }
                    $ignoredUnexpected[] = $f;
                    $kind === 'ai_client' ? $ignoredAiClient++ : $ignoredHtaccess++;

                    return false;
                }
            ));
        }

        $totalFlagged = count($modified) + count($missing) + count($shouldNotExist);
        $fileHashes = array_intersect_key($probed['hashes'] ?? [], array_flip(array_merge($modified, $shouldNotExist)));

        if ($totalFlagged > 0) {
            return $this->result($site, SiteSecurityScan::STATUS_ISSUES_FOUND,
                modifiedFilesCount: $totalFlagged,
                summary: $this->buildSummary($modified, $missing, $shouldNotExist),
                details: array_filter([
                    'modified' => $modified,
                    'missing' => $missing,
                    'should_not_exist' => $shouldNotExist,
                    'wp_path' => $wpPath,
                    'exit' => $exit,
                    'wp_version' => $wpVersion,
                    // path => sha256 of the reported file as it is now;
                    // absent when it could not be read.
                    'file_hashes' => $fileHashes,
                ], fn ($v) => $v !== null),
                elapsedMs: $elapsed,
            );
        }

        // wp-cli exits non-zero whenever ANY warning fired, including the
        // expected-absent ones we just filtered out. If the only warnings
        // we saw were ignored disclosure files or known-safe unexpected files,
        // treat the scan as clean — the genuine "wp-cli could not boot"
        // failure path still wins when we couldn't parse any warning at all.
        $sawIgnoredOnly = ($ignoredMissing !== [] || $ignoredUnexpected !== []) && $totalFlagged === 0;
        if ($exit !== 0 && ! $sawIgnoredOnly) {
            return $this->result($site, SiteSecurityScan::STATUS_FAILED,
                summary: 'wp-cli verify-checksums failed (exit '.$exit.').',
                details: ['wp_path' => $wpPath, 'exit' => $exit, 'output' => $rawTrim],
                error: $rawTrim !== '' ? substr($rawTrim, 0, 480) : 'wp_cli_nonzero_exit',
                elapsedMs: $elapsed,
            );
        }

        $ignoredParts = [];
        if ($ignoredMissing !== []) {
            $ignoredParts[] = 'expected-absent: '.implode(', ', $ignoredMissing);
        }
        if ($ignoredAiClient > 0) {
            $ignoredParts[] = 'known-safe WordPress 7 additions: '.$ignoredAiClient.' wp-includes/php-ai-client file(s)';
        }
        if ($ignoredHtaccess > 0) {
            $ignoredParts[] = 'known-safe WordPress 7 additions: '.$ignoredHtaccess.' wp-includes .htaccess file(s)';
        }
        $summary = $sawIgnoredOnly
            ? 'All core files match WordPress.org checksums (ignored '.implode('; ', $ignoredParts).').'
            : 'All core files match WordPress.org checksums.';

        return $this->result($site, SiteSecurityScan::STATUS_CLEAN,
            summary: $summary,
            details: array_filter(['wp_path' => $wpPath, 'exit' => $exit, 'ignored_missing' => $ignoredMissing, 'ignored_unexpected' => $ignoredUnexpected, 'wp_version' => $wpVersion], fn ($v) => $v !== null),
            elapsedMs: $elapsed,
        );
    }

    /**
     * 'ai_client' or 'htaccess' for a path one of the WordPress 7 exemptions
     * covers, null otherwise.
     */
    private static function knownSafeKind(string $path): ?string
    {
        if (in_array('..', explode('/', $path), true)) {
            return null;
        }
        if (preg_match(self::KNOWN_SAFE_UNEXPECTED_AI_CLIENT_PATTERN, $path) === 1) {
            return 'ai_client';
        }
        if (preg_match(self::KNOWN_SAFE_UNEXPECTED_HTACCESS_PATTERN, $path) === 1) {
            return 'htaccess';
        }

        return null;
    }

    /** WordPress core version from the latest Companion snapshot, if any. */
    private static function snapshotWpVersion(Site $site): ?string
    {
        $v = $site->companion_snapshot['wp_core']['current_version'] ?? null;

        return is_string($v) && preg_match('/^\d+\.\d+/', trim($v)) === 1 ? trim($v) : null;
    }

    /** "7.0-RC1" counts as 7.0: pre-releases already ship the new files. */
    private static function isAtLeast(string $version, string $min): bool
    {
        $base = (string) preg_replace('/[-+].*$/', '', trim($version));

        return version_compare($base, $min, '>=');
    }

    /**
     * Shell snippet for the one extra command a scan may run, from the
     * WordPress root: a line "H<index> <sha256>" per path (sha256 "-" when
     * unreadable) and, last, the line defining $wp_version. Paths are
     * numbered rather than echoed so the output stays short (Pressable keeps
     * only the last 700 bytes) and a filename can't forge another's line.
     *
     * @param  list<string>  $paths
     */
    private static function probeScript(array $paths): string
    {
        $script = '';
        if ($paths !== []) {
            $script .= 'i=0; for f in '.implode(' ', array_map('escapeshellarg', $paths)).'; do '
                .'h=$(sha256sum -- "$f" 2>/dev/null | cut -c1-64); echo "H$i ${h:--}"; i=$((i+1)); done; ';
        }

        return $script."echo \"V \$(grep -m1 '^\\\$wp_version' wp-includes/version.php 2>/dev/null)\"";
    }

    /**
     * @param  list<string>  $paths
     * @return array{version: ?string, hashes: array<string, string>}
     */
    private static function parseProbeOutput(string $output, array $paths): array
    {
        $hashes = [];
        $version = null;
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^H(\d+) ([0-9a-f]{64})$/', $line, $m) && isset($paths[(int) $m[1]])) {
                $hashes[$paths[(int) $m[1]]] = $m[2];
            } elseif (preg_match('/^V \$wp_version\s*=\s*[\'"]([0-9][0-9A-Za-z.+-]*)[\'"]/', $line, $m)) {
                $version = $m[1];
            }
        }

        return ['version' => $version, 'hashes' => $hashes];
    }

    /**
     * @param  array<int, string>  $modified
     * @param  array<int, string>  $missing
     * @param  array<int, string>  $shouldNotExist
     */
    private function buildSummary(array $modified, array $missing, array $shouldNotExist): string
    {
        $parts = [];
        if ($modified !== []) {
            $parts[] = count($modified).' modified';
        }
        if ($missing !== []) {
            $parts[] = count($missing).' missing';
        }
        if ($shouldNotExist !== []) {
            $parts[] = count($shouldNotExist).' unexpected';
        }

        return 'Core file integrity issue — '.implode(', ', $parts).'.';
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function result(
        Site $site,
        string $status,
        int $modifiedFilesCount = 0,
        ?string $summary = null,
        ?array $details = null,
        ?string $error = null,
        ?int $elapsedMs = null,
    ): SecurityScanResult {
        return new SecurityScanResult(
            site: $site,
            scanType: SiteSecurityScan::TYPE_CORE_CHECKSUMS,
            status: $status,
            modifiedFilesCount: $modifiedFilesCount,
            summary: $summary,
            details: $details,
            error: $error,
            elapsedMs: $elapsedMs,
        );
    }
}
