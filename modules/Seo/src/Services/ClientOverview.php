<?php

namespace Modules\Seo\Services;

use App\Models\SiteUptimeEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Seo\Models\Annotation;
use Modules\Seo\Models\SiteProfile;
use Modules\Seo\Support\GscDates;

/**
 * What a client's Overview page shows on top of the numbers table: the
 * headline tiles, the daily chart and the top movers. Every figure is read
 * from stored rows; nothing here calls Google or DataForSEO.
 */
class ClientOverview
{
    public const CHART_DAYS = 90;

    /** Search Console can still revise this many of the latest days. */
    public const MAY_CHANGE_DAYS = 5;

    public function __construct(private readonly SearchRows $rows) {}

    /**
     * The headline tiles, from the same array the numbers table uses, so a
     * tile can never disagree with the table.
     *
     * @param  array<string, mixed>  $numbers  SearchNumbers::month()
     * @return list<array{key: string, label: string, source: string, kind: string, lower_is_better: bool, metric: array<string, mixed>}>
     */
    public function tiles(array $numbers): array
    {
        $tile = fn (string $key, string $label, string $source, string $kind, array $metric, bool $lowerIsBetter = false): array => [
            'key' => $key,
            'label' => $label,
            'source' => $source,
            'kind' => $kind,
            'lower_is_better' => $lowerIsBetter,
            'metric' => $metric,
        ];

        return [
            $tile('clicks', 'Clicks', 'Search Console', 'int', $numbers['gsc']['clicks']),
            $tile('impressions', 'Impressions', 'Search Console', 'int', $numbers['gsc']['impressions']),
            $tile('ctr', 'CTR', 'Search Console', 'pct', $numbers['gsc']['ctr']),
            $tile('position', 'Average position', 'Search Console', 'dec', $numbers['gsc']['position'], true),
            $tile('nonbranded_clicks', 'Non-branded clicks', 'Search Console', 'int', $numbers['gsc']['nonbranded_clicks']),
            $tile('organic_sessions', 'Organic sessions', 'GA4', 'int', $numbers['ga4']['organic_sessions']),
            $tile('key_events', 'Key events', 'GA4', 'int', $this->keyEvents($numbers['ga4']['key_events'])),
        ];
    }

    /**
     * Every key event added up into one metric. A period where any event is
     * unknown is unknown: adding the rest would understate it.
     *
     * @param  array<string, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function keyEvents(array $events): array
    {
        $sum = function (string $field) use ($events): int|float|null {
            $values = array_column($events, $field);

            return $values === [] || in_array(null, $values, true) ? null : array_sum($values);
        };

        $out = ['value' => $sum('value')];
        foreach (['previous', 'yoy'] as $baseline) {
            $base = $sum($baseline);
            $comparable = ! in_array(false, array_column($events, $baseline.'_comparable'), true);
            $known = $comparable && $out['value'] !== null && $base !== null;

            $out[$baseline] = $base;
            $out[$baseline.'_comparable'] = $comparable;
            $out[$baseline.'_change'] = $known ? round($out['value'] - $base, 4) : null;
            $out[$baseline.'_change_pct'] = $known && (float) $base !== 0.0 ? round(($out['value'] - $base) / $base * 100, 1) : null;
        }

        return $out;
    }

    /**
     * Daily clicks and impressions for the 90 days up to the latest stored
     * day, with the annotations and outages that fall inside them. A day with
     * no stored row is null, not 0.
     *
     * @return array{start: string, end: string, synced: bool, may_change_from: string, days: list<array{date: string, clicks: ?int, impressions: ?int}>, annotations: list<array{starts_on: string, ends_on: string, kind: string, label: string}>, outages: list<array{down_on: string, up_on: ?string}>}
     */
    public function daily(SiteProfile $profile, int $days = self::CHART_DAYS): array
    {
        $latest = DB::table('seo_gsc_daily')->where('site_id', $profile->site_id)->where('segment', 'all')->max('date');
        $end = $latest !== null ? CarbonImmutable::parse(substr((string) $latest, 0, 10)) : GscDates::yesterday();
        $start = $end->subDays($days - 1);

        $stored = DB::table('seo_gsc_daily')
            ->where('site_id', $profile->site_id)
            ->where('segment', 'all')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get(['date', 'clicks', 'impressions'])
            ->keyBy(fn (object $r) => substr((string) $r->date, 0, 10));

        $series = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $row = $stored->get($day->toDateString());
            $series[] = [
                'date' => $day->toDateString(),
                'clicks' => $row !== null ? (int) $row->clicks : null,
                'impressions' => $row !== null ? (int) $row->impressions : null,
            ];
        }

        return [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'synced' => $latest !== null,
            'may_change_from' => GscDates::today()->subDays(self::MAY_CHANGE_DAYS)->toDateString(),
            'days' => $series,
            'annotations' => Annotation::query()->forSite($profile->site_id)
                ->where('starts_on', '<=', $end->toDateString())
                ->where('ends_on', '>=', $start->toDateString())
                ->orderBy('starts_on')
                ->get()
                ->map(fn (Annotation $a) => [
                    'starts_on' => $a->starts_on->toDateString(),
                    'ends_on' => $a->ends_on->toDateString(),
                    'kind' => (string) $a->kind,
                    'label' => (string) $a->label,
                ])->all(),
            'outages' => $this->outages($profile->site_id, $start, $end),
        ];
    }

    /**
     * The month's top pages and queries by clicks, and the ones that lost
     * the most clicks since the month before.
     *
     * @return array{pages: list<array<string, mixed>>, queries: list<array<string, mixed>>, page_drops: list<array<string, mixed>>, query_drops: list<array<string, mixed>>, compared: bool}
     */
    public function movers(int $siteId, CarbonImmutable $month, int $limit = 10, int $drops = 5): array
    {
        $month = $month->startOfMonth();

        return [
            'pages' => $this->rows->top($siteId, 'page', $month, $limit),
            'queries' => $this->rows->top($siteId, 'query', $month, $limit),
            'page_drops' => $this->drops($siteId, 'page', $month, $drops),
            'query_drops' => $this->drops($siteId, 'query', $month, $drops),
            'compared' => $this->rows->monthSynced($siteId, $month->subMonthNoOverflow()),
        ];
    }

    /**
     * Biggest click losses first, including rows that fell to nothing. Empty
     * unless both months are synced: an unsynced month is unknown, not a drop.
     *
     * @param  'page'|'query'  $dimension
     * @return list<array{page?: string, query?: string, clicks: int, prev_clicks: int, change: int}>
     */
    private function drops(int $siteId, string $dimension, CarbonImmutable $month, int $limit): array
    {
        $previousMonth = $month->subMonthNoOverflow();
        if (! $this->rows->monthSynced($siteId, $month) || ! $this->rows->monthSynced($siteId, $previousMonth)) {
            return [];
        }

        $current = $this->rows->aggregate($siteId, $dimension, [$month])['rows'];
        $previous = $this->rows->aggregate($siteId, $dimension, [$previousMonth])['rows'];

        $out = [];
        foreach ($previous as $key => $before) {
            if ($dimension === 'query' && QueryFilters::isJunk((string) $before['query'])) {
                continue;
            }
            $now = (int) ($current[$key]['clicks'] ?? 0);
            if ($now < $before['clicks']) {
                $out[] = [
                    $dimension => (string) $before[$dimension],
                    'clicks' => $now,
                    'prev_clicks' => $before['clicks'],
                    'change' => $now - $before['clicks'],
                ];
            }
        }

        usort($out, fn (array $a, array $b) => [$a['change'], $b['prev_clicks']] <=> [$b['change'], $a['prev_clicks']]);

        return array_slice($out, 0, $limit);
    }

    /**
     * @return list<array{down_on: string, up_on: ?string}>
     */
    private function outages(int $siteId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $events = SiteUptimeEvent::query()
            ->where('site_id', $siteId)
            ->whereIn('event_type', ['down', 'up'])
            ->whereBetween('event_at', [$start->startOfDay(), $end->endOfDay()])
            ->orderBy('event_at')
            ->limit(400)
            ->get(['event_type', 'event_at']);

        $outages = [];
        $downAt = null;
        foreach ($events as $event) {
            if ($event->event_type === 'down') {
                $downAt ??= $event->event_at;
            } elseif ($downAt !== null) {
                $outages[] = ['down_on' => $downAt->toDateString(), 'up_on' => $event->event_at->toDateString()];
                $downAt = null;
            }
        }
        if ($downAt !== null) {
            $outages[] = ['down_on' => $downAt->toDateString(), 'up_on' => null];
        }

        return array_slice($outages, -50);
    }
}
