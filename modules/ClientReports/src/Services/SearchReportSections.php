<?php

namespace Modules\ClientReports\Services;

use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Modules\Core\ModuleStateResolver;
use Modules\Seo\Models\RankCheck;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Models\TrackedKeyword;
use Modules\Seo\Services\SearchNumbers;
use Modules\Seo\Services\SearchRows;

/**
 * The SEO and Analytics sections of a client report, read from the SEO
 * module's stored Search Console, GA4 and rank-tracking data. Nothing here
 * calls Google or DataForSEO.
 *
 * Both sections cover the calendar month the report period starts in, as
 * the SEO module stores whole months. Each carries a status: 'ok' when there
 * is something true to show, 'not_set_up' when the site has no SEO profile
 * (or the SEO module is off), 'no_data' when the month hasn't synced.
 *
 * Any enabled profile counts, whether the site is an SEO client or only has
 * Google data set for its report: is_seo_client is deliberately not read here.
 */
class SearchReportSections
{
    public const TOP_ROWS = 10;

    public const TREND_MONTHS = 12;

    public const KEYWORD_ROWS = 25;

    public function __construct(
        private readonly ModuleStateResolver $modules,
        private readonly SearchNumbers $numbers,
        private readonly SearchRows $rows,
    ) {}

    /** @return array<string, mixed> */
    public function seo(Site $site, Carbon $periodStart, Carbon $periodEnd): array
    {
        $profile = $this->profile($site, 'gsc');
        if ($profile === null) {
            return ['status' => 'not_set_up'];
        }

        $month = CarbonImmutable::parse($periodStart->toDateString())->startOfMonth();
        $n = $this->numbers->month($profile, $month);
        $keywords = $this->keywords($site, $periodStart, $periodEnd);
        $hasSearch = ($n['gsc']['clicks']['value'] ?? null) !== null;

        return [
            'status' => $hasSearch || $keywords['rows'] !== [] ? 'ok' : 'no_data',
            'month' => $n['month'],
            'previous_month' => $n['previous_month'],
            'data_state' => $n['data_state'],
            'has_search' => $hasSearch,
            'clicks' => $this->metric($n['gsc']['clicks']),
            'impressions' => $this->metric($n['gsc']['impressions']),
            'ctr' => $this->metric($n['gsc']['ctr']),
            'position' => $this->metric($n['gsc']['position']),
            'organic_keywords' => $this->metric($n['gsc']['organic_keywords']),
            'top_queries' => $hasSearch ? $this->rows->top($site->id, 'query', $month, self::TOP_ROWS) : [],
            'keywords' => $keywords,
        ];
    }

    /** @return array<string, mixed> */
    public function analytics(Site $site, Carbon $periodStart): array
    {
        $profile = $this->profile($site, 'ga4');
        if ($profile === null) {
            return ['status' => 'not_set_up'];
        }

        $month = CarbonImmutable::parse($periodStart->toDateString())->startOfMonth();
        $n = $this->numbers->month($profile, $month);
        $channels = $this->numbers->channels($profile, $month);
        $hasGa4 = ($n['ga4']['organic_sessions']['value'] ?? null) !== null || $channels !== [];

        $keyEvents = [];
        foreach ($n['ga4']['key_events'] as $event => $metric) {
            if (($metric['value'] ?? null) !== null) {
                $keyEvents[] = ['event' => (string) $event] + $this->metric($metric);
            }
        }

        $prevTotal = null;
        if ($channels !== [] && collect($channels)->every(fn (array $c) => $c['prev_sessions'] !== null)) {
            $prevTotal = (int) collect($channels)->sum('prev_sessions');
        }
        $total = (int) collect($channels)->sum('sessions');

        return [
            'status' => $hasGa4 ? 'ok' : 'no_data',
            'month' => $n['month'],
            'previous_month' => $n['previous_month'],
            'data_state' => $n['data_state'],
            'sessions' => [
                'value' => $channels === [] ? null : $total,
                'previous' => $prevTotal,
                'previous_change_pct' => $prevTotal === null || $prevTotal === 0 ? null : round(($total - $prevTotal) / $prevTotal * 100, 1),
            ],
            'organic_sessions' => $this->metric($n['ga4']['organic_sessions']),
            'organic_engaged_sessions' => $this->metric($n['ga4']['organic_engaged_sessions']),
            'organic_engagement_rate' => $this->metric($n['ga4']['organic_engagement_rate']),
            'ai_assistant_sessions' => $this->metric($n['ga4']['ai_assistant_sessions']),
            'key_events' => $keyEvents,
            'channels' => array_slice($channels, 0, 6),
            // Oldest first, for the chart. A month with no stored data is null, never 0.
            'trend' => array_map(fn (array $row) => [
                'month' => $row['month'],
                'organic_sessions' => $row['organic_sessions'],
                'clicks' => $row['clicks'],
            ], $this->numbers->trend($profile, $month, self::TREND_MONTHS)),
            // Top pages by Google Search clicks (Search Console), the one page list Control stores.
            'top_pages' => $this->rows->monthSynced($site->id, $month)
                ? array_map(fn (array $r) => $r + ['path' => self::path((string) ($r['page'] ?? ''))], $this->rows->top($site->id, 'page', $month, self::TOP_ROWS))
                : [],
        ];
    }

    /**
     * Tracked keywords: the last position checked on or before the period's
     * end, against the last one before the period began.
     *
     * @return array{rows: list<array<string, mixed>>, summary: array{tracked: int, top3: int, top10: int, improved: int, declined: int}}
     */
    public function keywords(Site $site, Carbon $periodStart, Carbon $periodEnd): array
    {
        $empty = ['rows' => [], 'summary' => ['tracked' => 0, 'top3' => 0, 'top10' => 0, 'improved' => 0, 'declined' => 0]];
        if (! $this->modules->isEnabled('seo')) {
            return $empty;
        }

        $keywords = TrackedKeyword::query()->where('site_id', $site->id)->where('is_active', true)->get()->keyBy('id');
        if ($keywords->isEmpty()) {
            return $empty;
        }

        $start = $periodStart->toDateString();
        $checks = RankCheck::query()
            ->where('site_id', $site->id)
            ->where('checked_on', '<=', $periodEnd->toDateString())
            ->where('checked_on', '>=', $periodStart->copy()->subDays(120)->toDateString())
            ->orderByDesc('checked_on')
            ->get()
            ->groupBy('tracked_keyword_id');

        $rows = [];
        $summary = $empty['summary'];

        foreach ($keywords as $id => $keyword) {
            $history = $checks->get($id, collect());
            $now = $history->first(fn (RankCheck $c) => $c->checked_on->toDateString() >= $start);
            if ($now === null) {
                continue;
            }
            $before = $history->first(fn (RankCheck $c) => $c->checked_on->toDateString() < $start);

            $change = $now->position !== null && $before?->position !== null ? $before->position - $now->position : null;
            $movement = match (true) {
                $before === null => 'new',
                $now->position !== null && $before->position === null => 'entered',
                $now->position === null && $before->position !== null => 'dropped_out',
                default => null,
            };

            $summary['tracked']++;
            $summary['top3'] += (int) ($now->position !== null && $now->position <= 3);
            $summary['top10'] += (int) ($now->position !== null && $now->position <= 10);
            $summary['improved'] += (int) (($change !== null && $change > 0) || $movement === 'entered');
            $summary['declined'] += (int) (($change !== null && $change < 0) || $movement === 'dropped_out');

            $rows[] = [
                'keyword' => $keyword->keyword,
                'device' => $keyword->device,
                'place' => $keyword->location_name,
                'position' => $now->position,
                'previous_position' => $before?->position,
                'change' => $change,
                'movement' => $movement,
                'checked_on' => $now->checked_on->toDateString(),
            ];
        }

        // Best positions first, keywords not found last.
        usort($rows, fn (array $a, array $b) => [$a['position'] === null, $a['position'] ?? 0, $a['keyword']] <=> [$b['position'] === null, $b['position'] ?? 0, $b['keyword']]);

        return ['rows' => array_slice($rows, 0, self::KEYWORD_ROWS), 'summary' => $summary];
    }

    /** The site's SEO profile when it's enabled and has the given Google source, else null. */
    private function profile(Site $site, string $source): ?SiteProfile
    {
        if (! $this->modules->isEnabled('seo')) {
            return null;
        }

        $profile = SiteProfile::query()->with('site')->where('site_id', $site->id)->where('is_enabled', true)->first();
        if ($profile === null) {
            return null;
        }

        return match ($source) {
            'gsc' => $profile->hasGsc() || TrackedKeyword::query()->where('site_id', $site->id)->exists() ? $profile : null,
            'ga4' => $profile->hasGa4() ? $profile : null,
            default => null,
        };
    }

    /**
     * Value, previous month and change from SearchNumbers' metric shape.
     *
     * @param  array<string, mixed>  $m
     * @return array{value: mixed, previous: mixed, change: ?float, change_pct: ?float}
     */
    private function metric(array $m): array
    {
        return [
            'value' => $m['value'] ?? null,
            'previous' => $m['previous'] ?? null,
            'change' => ($m['previous_comparable'] ?? true) ? ($m['previous_change'] ?? null) : null,
            'change_pct' => ($m['previous_comparable'] ?? true) ? ($m['previous_change_pct'] ?? null) : null,
        ];
    }

    /** A page URL as a short path for the report ("/about/"), "/" for the home page. */
    public static function path(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $query = parse_url($url, PHP_URL_QUERY);

        return $query ? $path.'?'.$query : $path;
    }
}
