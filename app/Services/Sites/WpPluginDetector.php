<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Ssh\SshClient;

class WpPluginDetector
{
    public const RESULT_DETECTED = 'detected';

    public const RESULT_FAILED = 'failed';

    public const RESULT_SKIPPED = 'skipped';

    /** Plugin slugs we care about right now. */
    private const SLUGS = [
        'llar' => 'limit-login-attempts-reloaded',
        'wordfence' => 'wordfence',
    ];

    public function __construct(private readonly SshClient $ssh) {}

    /**
     * SSH into a site, ask wp-cli which of our tracked security plugins are
     * active, and write the result to llar_enabled / wordfence_enabled +
     * wp_plugins_detected_at.
     *
     * "Active" — not "installed" — is the right semantic: an installed-but-
     * inactive plugin isn't doing anything for the site.
     *
     * @return array{result: string, message: string, llar: ?bool, wordfence: ?bool}
     */
    public function detect(Site $site): array
    {
        if (! $site->is_wordpress) {
            return ['result' => self::RESULT_SKIPPED, 'message' => 'Not a WordPress site.', 'llar' => null, 'wordfence' => null];
        }
        if (! $site->server || $site->server->is_ignored) {
            return ['result' => self::RESULT_SKIPPED, 'message' => 'No server / server is ignored.', 'llar' => null, 'wordfence' => null];
        }
        if (! $site->site_user || ! $site->server->hasSudoAccess()) {
            return ['result' => self::RESULT_FAILED, 'message' => 'Missing site_user or sudo password.', 'llar' => null, 'wordfence' => null];
        }

        $wpPath = $site->resolveWpPath();
        if ($wpPath === null) {
            return ['result' => self::RESULT_FAILED, 'message' => 'No wp_path recorded and this hosting provider has no known on-disk convention.', 'llar' => null, 'wordfence' => null];
        }

        // One wp-cli invocation lists every active plugin matching either slug.
        // Single SSH connect, single wp-cli boot — much cheaper than two probes.
        $sentinel = '__CLOCKWORK_WP_EXIT__';
        // `echo` (not `printf %s`) for the sudo password feed — printf omits
        // the trailing newline, so sudo -S waits on EOF rather than seeing a
        // complete line, and some wp-cli subcommands start before sudo's
        // stdin handler unblocks, producing empty output. `-p ""` suppresses
        // sudo's password prompt so it can't leak into the captured output.
        // See CompanionInstaller::runAsSiteUser()'s docblock for the same fix.
        //
        // The sentinel carries wp-cli's own exit status, captured before the
        // grep: a `wp ... | grep ... || true` pipeline always exits 0, which
        // used to turn a wp-cli fatal, a rejected sudo password or a missing
        // `wp` into "neither plugin active" and switch the lockout pullers
        // off for the site.
        $inner = sprintf(
            'OUT=$(echo "$CW_SUDO_PW" | sudo -S -p "" -u %s /usr/local/bin/wp --path=%s plugin list --status=active --field=name --format=csv 2>&1); RC=$?; '
            .'if [ "$RC" -eq 0 ]; then printf "%%s\n" "$OUT" | grep -xE %s; else printf "%%s\n" "$OUT"; fi; echo "%s:$RC"',
            escapeshellarg($site->site_user),
            escapeshellarg($wpPath),
            escapeshellarg('('.implode('|', array_map('preg_quote', self::SLUGS)).')'),
            $sentinel,
        );

        try {
            $raw = $this->ssh->execPrivileged($site->server, $inner);
        } catch (\Throwable $e) {
            return [
                'result' => self::RESULT_FAILED,
                'message' => 'SSH connection failed: '.$e->getMessage(),
                'llar' => null,
                'wordfence' => null,
                'output' => '',
            ];
        }

        $exit = -1;
        if (preg_match('/'.$sentinel.':(\d+)/', $raw, $m)) {
            $exit = (int) $m[1];
            $raw = (string) preg_replace('/\s*'.$sentinel.':\d+\s*$/', '', $raw);
        }

        if ($exit !== 0) {
            return [
                'result' => self::RESULT_FAILED,
                'message' => 'wp-cli probe failed (exit '.$exit.').',
                'llar' => null,
                'wordfence' => null,
                'output' => trim($raw),
            ];
        }

        // grep prints one matching slug per line. Empty output = neither active.
        $activeSlugs = array_filter(array_map('trim', explode("\n", $raw)));
        $llar = in_array(self::SLUGS['llar'], $activeSlugs, true);
        $wordfence = in_array(self::SLUGS['wordfence'], $activeSlugs, true);

        $site->llar_enabled = $llar;
        $site->wordfence_enabled = $wordfence;
        $site->wp_plugins_detected_at = now();
        $site->save();

        return [
            'result' => self::RESULT_DETECTED,
            'message' => sprintf('LLAR=%s, Wordfence=%s.', $llar ? 'on' : 'off', $wordfence ? 'on' : 'off'),
            'llar' => $llar,
            'wordfence' => $wordfence,
        ];
    }
}
