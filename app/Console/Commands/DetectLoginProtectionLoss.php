<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Daily check for sites that Control means to protect with Gatekeeper but
 * that have no login limiter at all (Site::withLostLoginProtection()).
 *
 * Sites were moved off Limit Login Attempts Reloaded onto the Companion
 * plugin's Gatekeeper. If a later Companion release stops advertising the
 * `gatekeeper` capability, the nightly settings push just skips those
 * sites, and they sit unprotected with nothing reporting it. This command
 * makes that state visible.
 *
 * State lives on sites.login_protection_lost_at, the same "timestamp,
 * alert only on transition" shape as DetectStuckCompanionState: one alert
 * when a site newly loses protection, one when it recovers, silence while
 * nothing changes. The Issues page lists the current set directly.
 */
class DetectLoginProtectionLoss extends Command
{
    protected $signature = 'clockwork:detect-login-protection-loss
        {--dry-run : Report what would change without writing to sites or sending alerts}';

    protected $description = 'Alert when a site meant to run Gatekeeper has no login limiter at all, and again when it is protected again.';

    public function handle(ChatNotifier $chatNotifier): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $lost = Site::withLostLoginProtection()->keyBy('id');
        $previouslyLost = Site::query()
            ->whereNotNull('login_protection_lost_at')
            ->whereNotIn('id', $lost->keys())
            ->orderBy('domain')
            ->get();

        $newlyLost = 0;
        $stillLost = 0;
        $restored = 0;

        foreach ($lost as $site) {
            if ($site->login_protection_lost_at !== null) {
                $stillLost++;

                continue;
            }

            $newlyLost++;
            $reason = $this->lostReason($site);
            $this->warn("  LOST        {$site->domain} ({$reason})");
            Log::warning('login_protection.lost', ['site_id' => $site->id, 'domain' => $site->domain, 'reason' => $reason]);

            if (! $dryRun) {
                $site->forceFill(['login_protection_lost_at' => Carbon::now()])->save();
                $chatNotifier->loginProtectionLost($site, $reason);
            }
        }

        foreach ($previouslyLost as $site) {
            $restored++;
            $reason = $this->restoredReason($site);
            $lostForSeconds = (int) $site->login_protection_lost_at->diffInSeconds(Carbon::now());
            $this->info("  RESTORED    {$site->domain} ({$reason})");

            if (! $dryRun) {
                $site->forceFill(['login_protection_lost_at' => null])->save();
                $chatNotifier->loginProtectionRestored($site, $reason, $lostForSeconds);
            }
        }

        $prefix = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefix}Done. newly_lost={$newlyLost} still_lost={$stillLost} restored={$restored}");

        return self::SUCCESS;
    }

    private function lostReason(Site $site): string
    {
        if (! $site->companion_installed) {
            return 'Companion is not installed, so Gatekeeper cannot run.';
        }

        return sprintf(
            'Companion %s does not advertise the gatekeeper capability, so the nightly Gatekeeper push skips this site. Upgrade Companion to a release with Gatekeeper, or re-enable another login limiter.',
            $site->companion_version ?: '(unknown version)',
        );
    }

    private function restoredReason(Site $site): string
    {
        return match (true) {
            $site->gatekeeperEnabled() => 'Gatekeeper is running again.',
            (bool) $site->llar_enabled => 'Limit Login Attempts Reloaded is active.',
            (bool) $site->wordfence_enabled => 'Wordfence is active.',
            $site->hasActiveLoginLimiterPlugin() => 'Another login-limiter plugin is active.',
            default => 'Gatekeeper is no longer expected on this site (disabled for it, or the site is no longer monitored).',
        };
    }
}
