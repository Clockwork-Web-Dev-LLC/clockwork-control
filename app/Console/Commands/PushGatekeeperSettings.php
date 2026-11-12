<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Gatekeeper\GatekeeperSettingsPusher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Core\ModuleStateResolver;

class PushGatekeeperSettings extends Command
{
    protected $signature = 'clockwork:push-gatekeeper-settings
        {--site= : Limit to a single site (id or domain)}';

    protected $description = 'Push Gatekeeper lockout settings to WordPress via Companion or Renegade.';

    public function handle(GatekeeperSettingsPusher $pusher): int
    {
        if (! app(ModuleStateResolver::class)->isEnabled('gatekeeper')) {
            // Not an error: the nightly schedule keeps calling this, and an
            // agency that turned the module off should see a quiet skip, not
            // a red "failed to sync" for every site.
            $this->info('Gatekeeper module is disabled in the Module Directory — skipping push.');

            return self::SUCCESS;
        }

        $siteFilter = $this->option('site');

        $query = Site::query()
            ->where('companion_installed', true)
            ->where('is_inactive', false);

        if ($siteFilter) {
            $query->where(function ($q) use ($siteFilter) {
                if (is_numeric($siteFilter)) {
                    $q->where('id', (int) $siteFilter);
                } else {
                    $q->where('domain', $siteFilter);
                }
            });
        }

        $sites = $query->get();

        if ($sites->isEmpty()) {
            $this->warn('No eligible Companion sites found.');

            return self::SUCCESS;
        }

        $this->info("Pushing Gatekeeper settings to {$sites->count()} site(s)...");

        $ok = 0;
        $skipped = [];
        $failed = 0;

        foreach ($sites as $site) {
            $capabilities = is_array($site->companion_capabilities) ? $site->companion_capabilities : [];
            if (! in_array('gatekeeper', $capabilities, true)) {
                // Named, not just counted: a Companion release without
                // Gatekeeper turns every migrated site into one of these,
                // and a bare count hid that once already.
                $skipped[] = $site;
                $this->warn("  - {$site->domain} skipped: Companion ".($site->companion_version ?: '(unknown version)').' does not advertise the gatekeeper capability.');

                continue;
            }

            if ($pusher->maybePush($site)) {
                $ok++;
                $this->line("  ✓ {$site->domain} synced.");
            } else {
                $failed++;
                $this->error("  ✗ {$site->domain} failed to sync.");
            }
        }

        if ($skipped !== []) {
            Log::warning('gatekeeper.push_skipped_missing_capability', [
                'count' => count($skipped),
                'sites' => array_map(fn (Site $s) => $s->domain, $skipped),
            ]);
        }

        $this->info('Completed: '.$ok.' synced, '.count($skipped).' skipped (capability missing), '.$failed.' failed.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
