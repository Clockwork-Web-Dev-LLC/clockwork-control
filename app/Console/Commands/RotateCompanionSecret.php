<?php

namespace App\Console\Commands;

use App\Models\ActionLog;
use App\Models\Site;
use App\Services\ActionLog\ActionLogger;
use App\Services\Companion\ClockworkCompanionClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Rotates the per-site HMAC secret on Companion-equipped sites.
 *
 * Flow per site:
 *   1. Sign POST /secret/rotate with the OLD secret.
 *   2. The plugin generates a NEW secret and returns it. Current plugins
 *      hold it as pending and keep accepting the OLD one.
 *   3. We check its format, then persist NEW into sites.companion_secret in
 *      the same DB transaction that records the rotation in action_logs.
 *   4. One signed call with NEW promotes it on the site, retiring OLD.
 *
 * Failure handling:
 *   - secret_pinned (409): site uses wp-config.php constant — counted as
 *     skipped, sites.companion_secret untouched.
 *   - any other refusal (404 older Companion, TLS verification off, a
 *     malformed secret in the response, 5xx) or transport error: counted as
 *     failed, stored secret untouched.
 *   - DB save fails after the site answered: on a two-phase plugin nothing
 *     is lost — the site still accepts OLD, which Control still holds. On an
 *     older plugin that switched immediately, Control and the site now
 *     disagree; recovery is `clockwork:install-companion <site>`.
 *   - the confirming call fails: NEW is stored; the site promotes it on the
 *     next signed request that gets through.
 */
class RotateCompanionSecret extends Command
{
    protected $signature = 'clockwork:rotate-companion-secret
                            {--site= : Limit to a single site domain or ID}
                            {--all : Rotate every Companion-installed site}
                            {--dry-run : List what would be rotated without calling Companion}';

    protected $description = 'Rotate the per-site HMAC secret used for Clockwork → Companion auth.';

    public function handle(ActionLogger $logger): int
    {
        $single = $this->option('site');
        $all = (bool) $this->option('all');

        if (! $single && ! $all) {
            $this->error('Pass --site=<domain|id> for a single rotation, or --all for the fleet.');

            return self::FAILURE;
        }

        $query = Site::query()
            ->where('companion_installed', true)
            ->whereNotNull('companion_secret');

        if ($single) {
            $query->where(function ($q) use ($single) {
                $q->where('id', $single)->orWhere('domain', $single);
            });
        }

        $sites = $query->get();

        if ($sites->isEmpty()) {
            $this->warn('No matching Companion-installed sites.');

            return self::SUCCESS;
        }

        $rotated = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($sites as $site) {
            $this->line("→ {$site->domain}");

            if ($this->option('dry-run')) {
                $rotated++;

                continue;
            }

            try {
                $result = (new ClockworkCompanionClient($site))->rotateSecret();
            } catch (Throwable $e) {
                $this->error("  transport error: {$e->getMessage()}");
                $failed++;

                continue;
            }

            if ($result['ok'] === false) {
                // A pinned secret belongs to whoever edits wp-config.php;
                // not rotating it is the expected outcome, not a failure.
                if ($result['error_code'] === 'secret_pinned') {
                    $this->warn("  skipped ({$result['error_code']}): {$result['error']}");
                    $skipped++;
                } else {
                    $this->error("  not rotated ({$result['error_code']}): {$result['error']}");
                    $failed++;
                }

                continue;
            }

            try {
                DB::transaction(function () use ($site, $result, $logger) {
                    $site->forceFill(['companion_secret' => $result['secret']])->save();

                    $logger->record(
                        actionType: ActionLog::TYPE_COMPANION_SECRET_ROTATED,
                        summary: "Rotated Companion secret on {$site->domain}",
                        site: $site,
                        ok: true,
                        actor: 'manual',
                    );
                });
            } catch (Throwable $e) {
                $this->error($result['pending']
                    ? '  DB save failed; the site still accepts the old secret, nothing to repair: '.$e->getMessage()
                    : '  DB save failed AFTER Companion rotated — reinstall needed: '.$e->getMessage());
                $failed++;

                continue;
            }

            try {
                (new ClockworkCompanionClient($site))->confirmRotatedSecret();
                $this->info('  rotated');
            } catch (Throwable $e) {
                $this->warn('  rotated and stored, but the confirming call failed — the site will switch to the new secret on its next successful call: '.$e->getMessage());
            }
            $rotated++;
        }

        $this->info("Rotated: {$rotated} | Skipped: {$skipped} | Failed: {$failed} | Total: ".$sites->count());

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
