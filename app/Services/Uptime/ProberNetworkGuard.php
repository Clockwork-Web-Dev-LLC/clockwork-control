<?php

namespace App\Services\Uptime;

use App\Services\Chat\ChatNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides whether one uptime run's transport failures can be trusted.
 *
 * Every probe that gets no HTTP answer at all counts toward a site going
 * down. If the Control host itself loses its network or DNS, every site
 * fails that way at once: two runs later the whole fleet would be marked
 * down — each with an SSH diagnosis, an AI triage call, a page, and a
 * permanent downtime row in the uptime statistics and client reports —
 * followed by a recovery alert for each when the network comes back.
 *
 * So CheckSiteUptime holds transport failures back until the run is over and
 * asks this class whether the run looked like the prober's own fault: a
 * large share of the fleet failing without an answer, or every configured
 * control URL being unreachable as well. Probes that did get an HTTP answer
 * are real evidence either way and are never held back.
 */
class ProberNetworkGuard
{
    public const NOTICE_CACHE_KEY = 'uptime:prober_network_notice';

    public function __construct(protected ChatNotifier $chat) {}

    /**
     * @return ?string Why the run is inconclusive, or null when its
     *                 transport failures should be applied as usual.
     */
    public function inconclusiveReason(int $transportFailures, int $totalProbes): ?string
    {
        if ($transportFailures === 0 || $totalProbes === 0) {
            return null;
        }

        $minSites = max(1, (int) config('clockwork.uptime.prober_failure_min_sites', 5));
        $ratio = (float) config('clockwork.uptime.prober_failure_ratio', 0.5);
        // A ratio outside (0, 1] would make every run (or no run) inconclusive.
        if ($ratio <= 0 || $ratio > 1) {
            $ratio = 0.5;
        }

        if ($transportFailures >= $minSites && $transportFailures / $totalProbes >= $ratio) {
            return sprintf(
                '%d of %d probes got no HTTP response (threshold %d%%, minimum %d sites)',
                $transportFailures,
                $totalProbes,
                (int) round($ratio * 100),
                $minSites,
            );
        }

        $controlUrls = array_values(array_filter((array) config('clockwork.uptime.control_urls', []), 'is_string'));
        if ($controlUrls !== [] && ! $this->anyControlUrlReachable($controlUrls)) {
            return sprintf(
                'none of the %d control URL(s) answered either (%d of %d probes got no HTTP response)',
                count($controlUrls),
                $transportFailures,
                $totalProbes,
            );
        }

        return null;
    }

    /**
     * Log every inconclusive run; send ops one chat notice per throttle
     * window so a long network outage doesn't post every five minutes.
     */
    public function reportInconclusive(string $reason, int $heldBack): void
    {
        Log::warning('check_site_uptime.prober_network_problem', [
            'reason' => $reason,
            'held_back' => $heldBack,
        ]);

        $minutes = max(1, (int) config('clockwork.uptime.prober_notice_throttle_minutes', 60));
        if (! Cache::add(self::NOTICE_CACHE_KEY, now()->toIso8601String(), $minutes * 60)) {
            return;
        }

        $title = ':warning: Uptime prober network problem — results not trusted';
        $text = "The uptime run looks like Clockwork's own network failing, not the sites: {$reason}. "
            ."The {$heldBack} unanswered probe(s) were not counted: no site changed state and no down alerts were sent. "
            .'Check the Control host\'s internet connection and DNS. Monitoring resumes normally once probes get answers again.';

        try {
            $this->chat->send($title, [[
                'fallback' => $title,
                'color' => '#e0a800',
                'title' => $title,
                'text' => $text,
            ]]);
        } catch (Throwable $e) {
            Log::warning('check_site_uptime.prober_network_notice_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param  list<string>  $urls
     */
    protected function anyControlUrlReachable(array $urls): bool
    {
        foreach ($urls as $url) {
            try {
                // Any HTTP answer at all proves the prober's network works.
                Http::timeout(5)->withUserAgent(UptimeProber::userAgent())->get($url);

                return true;
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }
}
