<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Seo\IndexabilityChecker;
use App\Services\Uptime\ProberNetworkGuard;
use App\Services\Uptime\UptimeProber;
use App\Services\Uptime\UptimeProbeResult;
use App\Services\Uptime\UptimeStateUpdater;
use App\Support\RecordLookup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Probes every monitored site every 5 minutes. Drives the uptime state
 * machine that fires Mattermost alerts on transitions.
 *
 * Sequential probing — at 150 sites × ~1s per probe, the whole pass takes
 * ~2-3 minutes. Well under the 5-minute scheduler tick. Parallel probing
 * isn't needed at this fleet size; if it becomes one, switch to PoolHttp
 * with a small concurrency cap (~10).
 *
 * Probes that get no HTTP answer at all are applied after the loop, and only
 * when the run as a whole doesn't look like the prober's own network
 * failing — see ProberNetworkGuard.
 *
 * Skips: archived sites (default Site scope), sites on ignored servers,
 * sites with uptime_monitoring_enabled=false, and sites matching the
 * Monitoring → Settings domain ignore list (e.g. *.mystagingwebsite.com).
 */
class CheckSiteUptime extends Command
{
    protected $signature = 'clockwork:check-site-uptime
                            {--site= : Limit to a single site ID (manual smoke test)}';

    protected $description = 'Probe every monitored site, transition uptime state, fire Mattermost alerts on changes.';

    public function handle(UptimeProber $prober, UptimeStateUpdater $updater, IndexabilityChecker $seoChecker, ProberNetworkGuard $networkGuard): int
    {
        $query = Site::query()
            ->where('uptime_monitoring_enabled', true)
            ->hostMonitored()
            ->notDomainIgnored();

        if ($siteId = $this->option('site')) {
            RecordLookup::whereIdOr($query, $siteId);
        }

        $sites = $query->get();
        $this->line("Probing {$sites->count()} sites...");

        $up = 0;
        $down = 0;
        $blocked = 0;
        $seoFailures = 0;
        $seoLastError = null;
        $start = microtime(true);

        // Probes that got no HTTP answer at all, held back until the whole
        // run is in: if the prober's own network is the problem they must
        // not count against the sites (see ProberNetworkGuard). Only the
        // site and the small result are kept, never a response body.
        /** @var list<array{0: Site, 1: UptimeProbeResult}> $heldBack */
        $heldBack = [];

        foreach ($sites as $site) {
            $url = 'https://'.$site->domain.'/';
            try {
                $probe = $prober->probe($url, requireKeyword: $site->uptime_require_keyword, skipBodyLengthCheck: $site->uptime_skip_body_check);
            } catch (Throwable $e) {
                // Synthesize a transport-failed probe so consecutive_failures
                // still ticks up — a bare catch+continue would let DNS
                // NXDOMAIN or socket errors slip past the down-alert
                // threshold forever.
                $this->error("  {$site->domain}: probe threw: {$e->getMessage()} — recording as transport-failed");
                $probe = UptimeProbeResult::transportFailed(substr($e->getMessage(), 0, 500));
            }

            if ($probe->isTransportFailure()) {
                $heldBack[] = [$site, $probe];
                $down++;

                continue;
            }

            try {
                $updater->update($site, $probe);
            } catch (Throwable $e) {
                // Log and move on so the rest of the fleet still gets probed.
                $this->error("  {$site->domain}: state-updater threw: {$e->getMessage()}");
            }

            try {
                $seoChecker->checkFromProbeResult($site, $probe);
            } catch (Throwable $seoError) {
                // SEO check failure must not fail the uptime monitoring
                // pass — but it must not be invisible either. A schema
                // drift here once killed the whole watchdog for a week
                // with zero log lines; count and report below.
                $seoFailures++;
                $seoLastError = $seoError->getMessage();
            }

            if ($probe->isProbeBlocked) {
                $blocked++;
            } elseif ($probe->succeeded) {
                $up++;
            } else {
                $down++;
            }
        }

        $inconclusive = $networkGuard->inconclusiveReason(count($heldBack), $sites->count());

        if ($inconclusive !== null) {
            $this->warn('Prober network problem — '.count($heldBack)." unanswered probe(s) not counted: {$inconclusive}");
            $networkGuard->reportInconclusive($inconclusive, count($heldBack));
        } else {
            foreach ($heldBack as [$site, $probe]) {
                try {
                    $updater->update($site, $probe);
                } catch (Throwable $e) {
                    $this->error("  {$site->domain}: state-updater threw: {$e->getMessage()}");
                }
            }
        }

        $elapsed = (int) round(microtime(true) - $start);
        $this->info("Done. up={$up} down={$down} blocked={$blocked} elapsed={$elapsed}s");

        if ($seoFailures > 0) {
            $this->warn("SEO indexability piggyback failed on {$seoFailures} of {$sites->count()} sites. Last error: {$seoLastError}");
            Log::warning('check_site_uptime.seo_piggyback_failures', [
                'failed' => $seoFailures,
                'total' => $sites->count(),
                'last_error' => $seoLastError,
            ]);
        }

        return self::SUCCESS;
    }
}
