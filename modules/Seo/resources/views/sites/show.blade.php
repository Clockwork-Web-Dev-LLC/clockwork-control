@extends('layouts.app')

@section('title', 'Overview · '.$site->domain.' · Clockwork')

@php
    $rows = [
        ['Search Console', 'Clicks', $numbers['gsc']['clicks'], 'int'],
        ['Search Console', 'Impressions', $numbers['gsc']['impressions'], 'int'],
        ['Search Console', 'CTR', $numbers['gsc']['ctr'], 'pct'],
        ['Search Console', 'Average position', $numbers['gsc']['position'], 'dec'],
        ['Search Console', 'Non-branded clicks', $numbers['gsc']['nonbranded_clicks'], 'int'],
        ['Search Console', 'Non-branded impressions', $numbers['gsc']['nonbranded_impressions'], 'int'],
        ['Search Console', 'Organic keywords (queries with impressions)', $numbers['gsc']['organic_keywords'], 'int'],
        ['GA4', 'Organic sessions', $numbers['ga4']['organic_sessions'], 'int'],
        ['GA4', 'Organic engaged sessions', $numbers['ga4']['organic_engaged_sessions'], 'int'],
        ['GA4', 'Organic engagement rate', $numbers['ga4']['organic_engagement_rate'], 'pct'],
        ['GA4', 'AI assistant sessions', $numbers['ga4']['ai_assistant_sessions'], 'int'],
    ];
    foreach ($numbers['ga4']['key_events'] as $event => $metric) {
        $rows[] = ['GA4', 'Key events: '.$event, $metric, 'int'];
    }

    $fmt = function ($value, string $kind): string {
        if ($value === null) {
            return '—';
        }

        return match ($kind) {
            'pct' => number_format((float) $value, $value == (int) $value ? 0 : 1).'%',
            'dec' => number_format((float) $value, 1),
            default => number_format((float) $value),
        };
    };
    $change = function (array $metric, string $baseline): string {
        if (! $metric[$baseline.'_comparable']) {
            return 'not comparable';
        }
        if ($metric[$baseline.'_change_pct'] !== null) {
            return ($metric[$baseline.'_change_pct'] > 0 ? '+' : '').$metric[$baseline.'_change_pct'].'%';
        }
        if ($metric[$baseline.'_change'] !== null) {
            return ($metric[$baseline.'_change'] > 0 ? '+' : '').$metric[$baseline.'_change'];
        }

        return '—';
    };
    // A tile's comparison line: the change and whether it is good news.
    $delta = function (array $tile, string $baseline) use ($change): array {
        $m = $tile['metric'];
        if (! $m[$baseline.'_comparable']) {
            return ['text' => 'not comparable', 'tone' => 'muted', 'badge' => true];
        }
        $diff = $m[$baseline.'_change'];
        if ($diff === null) {
            return ['text' => '—', 'tone' => 'muted', 'badge' => false];
        }
        $good = $tile['lower_is_better'] ? $diff < 0 : $diff > 0;

        return ['text' => $change($m, $baseline), 'tone' => (float) $diff === 0.0 ? 'muted' : ($good ? 'good' : 'bad'), 'badge' => false];
    };
    $tone = ['good' => 'text-[var(--color-status-green)]', 'bad' => 'text-[var(--color-status-red)]', 'muted' => 'text-[var(--color-ink-soft)]'];
    $monthName = \Carbon\CarbonImmutable::parse($numbers['month'].'-01')->format('F Y');
    $pagePath = fn (string $url): string => (parse_url($url, PHP_URL_PATH) ?: '/').(parse_url($url, PHP_URL_QUERY) ? '?'.parse_url($url, PHP_URL_QUERY) : '');
    $stateLabel = ['final' => ['status-green', 'Final'], 'provisional' => ['status-yellow', 'Provisional'], 'not_synced' => ['status-unknown', 'Not synced']][$numbers['data_state']];
@endphp

@section('content')
@inject('freshness', \Modules\Seo\Services\Freshness::class)
<x-page-header :title="$site->domain" subtitle="Overview: how this client is doing in search, from the nightly Search Console and GA4 sync." />

@include('seo::_nav')
@include('seo::sites._tabs')
@include('seo::_flash')

{{-- Month picker and the month's state, for everything month-based below. --}}
<div class="flex flex-wrap items-center justify-between gap-3 mb-4" data-overview-month>
    <div class="flex flex-wrap items-center gap-2">
        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]">{{ $monthName }}</h2>
        <span class="status-pill {{ $stateLabel[0] }} text-[10px]" data-month-state="{{ $numbers['data_state'] }}">{{ $stateLabel[1] }}</span>
        @if ($numbers['data_state'] === 'provisional')
            <span class="text-xs text-[var(--color-ink-soft)]">final after {{ $numbers['final_after'] }}</span>
        @endif
        @include('seo::sites._freshness', ['lines' => $freshness->google($profile), 'class' => 'basis-full'])
    </div>
    @if ($months !== [])
        <form method="GET" class="flex items-center gap-2 text-sm">
            <label for="month" class="text-[var(--color-ink-muted)]">Month</label>
            <select id="month" name="month" onchange="this.form.submit()" class="text-sm px-2 py-1 bg-[var(--color-surface)] border border-[var(--color-border)] rounded font-data">
                @foreach ($months as $m)
                    <option value="{{ $m }}" @selected($m === $numbers['month'])>{{ $m }}</option>
                @endforeach
            </select>
            <noscript><button type="submit" class="btn-pill-nav text-xs">Show</button></noscript>
        </form>
    @endif
</div>

@if ($numbers['data_state'] === 'not_synced')
    <div class="mb-4 p-4 rounded-xl border border-dashed border-[var(--color-border)] text-sm text-[var(--color-ink-muted)]" data-overview-empty>
        Nothing is stored for {{ $monthName }} yet, so the tiles show a dash rather than a zero.
        @if ($months === [])
            A new client's first sync pulls 16 months and takes a few minutes; the status in the header above says where it is.
        @else
            Pick a month that has data, or press Sync now above.
        @endif
    </div>
@endif

<div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-6" data-overview-tiles>
    @foreach ($tiles as $tile)
        @php
            $m = $tile['metric'];
            $prev = $delta($tile, 'previous');
            $yoy = $delta($tile, 'yoy');
        @endphp
        <div class="card p-4" data-tile="{{ $tile['key'] }}">
            <p class="text-xs text-[var(--color-ink-muted)] flex items-center justify-between gap-2">
                <span>{{ $tile['label'] }}</span>
                <span class="text-[10px] text-[var(--color-ink-soft)] whitespace-nowrap">{{ $tile['source'] }}</span>
            </p>
            <p class="mt-1 font-display text-2xl font-semibold text-[var(--color-ink-strong)]" data-tile-value>{{ $fmt($m['value'], $tile['kind']) }}</p>
            @if ($numbers['data_state'] === 'provisional' && $m['value'] !== null)
                <span class="status-pill status-yellow text-[9px]" title="Google keeps filling in late data until {{ $numbers['final_after'] }}.">provisional</span>
            @endif
            <dl class="mt-2 text-xs space-y-0.5">
                <div class="flex justify-between gap-2">
                    <dt class="text-[var(--color-ink-soft)]">vs month before</dt>
                    <dd class="font-data {{ $tone[$prev['tone']] }}" data-tile-previous>{{ $prev['text'] }}</dd>
                </div>
                <div class="flex justify-between gap-2">
                    <dt class="text-[var(--color-ink-soft)]">vs last year</dt>
                    <dd class="font-data {{ $tone[$yoy['tone']] }}" data-tile-yoy>{{ $yoy['text'] }}</dd>
                </div>
            </dl>
        </div>
    @endforeach
</div>

<section class="card mb-6" data-overview-chart>
    <div class="px-5 py-4 border-b border-[var(--color-border-light)]">
        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]">
            <i class="fa-solid fa-chart-line text-[var(--color-ink-soft)] mr-2"></i>Last {{ count($daily['days']) }} days
        </h2>
        <p class="text-xs text-[var(--color-ink-soft)] mt-0.5">
            Daily Google Search clicks and impressions, {{ \Carbon\CarbonImmutable::parse($daily['start'])->format('M j') }} to {{ \Carbon\CarbonImmutable::parse($daily['end'])->format('M j, Y') }}.
            The last few days can still change.
        </p>
        @include('seo::sites._freshness', ['lines' => $freshness->searchConsole($profile)])
    </div>
    @include('seo::sites._daily-chart')
</section>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6" data-overview-movers>
    @foreach ([['pages', 'page', 'Top pages', 'fa-file-lines', 'page_drops'], ['queries', 'query', 'Top queries', 'fa-magnifying-glass', 'query_drops']] as [$key, $dimension, $title, $icon, $dropsKey])
        <section class="card" data-movers="{{ $key }}">
            <div class="px-5 py-4 border-b border-[var(--color-border-light)]">
                <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]"><i class="fa-solid {{ $icon }} text-[var(--color-ink-soft)] mr-2"></i>{{ $title }}</h2>
                <p class="text-xs text-[var(--color-ink-soft)] mt-0.5">By clicks in {{ $monthName }}, with the change from the month before.</p>
                @include('seo::sites._freshness', ['lines' => $freshness->searchConsole($profile)])
            </div>
            @if ($movers[$key] === [])
                <p class="px-5 py-8 text-sm text-[var(--color-ink-muted)] text-center">No {{ $dimension === 'page' ? 'page' : 'query' }} rows are stored for {{ $monthName }}.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-xs uppercase tracking-wider text-[var(--color-ink-muted)]">
                            <tr>
                                <th class="px-5 py-2 font-semibold">{{ $dimension === 'page' ? 'Page' : 'Query' }}</th>
                                <th class="px-3 py-2 font-semibold text-right">Clicks</th>
                                <th class="px-3 py-2 font-semibold text-right">Change</th>
                                <th class="px-5 py-2 font-semibold text-right">Position</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--color-border-light)]">
                            @foreach ($movers[$key] as $r)
                                <tr>
                                    <td class="px-5 py-1.5 max-w-[16rem] truncate {{ $dimension === 'page' ? 'font-data text-xs' : '' }}" title="{{ $r[$dimension] }}">{{ $dimension === 'page' ? $pagePath($r[$dimension]) : $r[$dimension] }}</td>
                                    <td class="px-3 py-1.5 text-right font-data">{{ number_format($r['clicks']) }}</td>
                                    <td class="px-3 py-1.5 text-right font-data {{ $r['change'] === null || $r['change'] === 0 ? $tone['muted'] : ($r['change'] > 0 ? $tone['good'] : $tone['bad']) }}">{{ $r['change'] === null ? '—' : ($r['change'] > 0 ? '+' : '').number_format($r['change']) }}</td>
                                    <td class="px-5 py-1.5 text-right font-data text-[var(--color-ink-muted)]">{{ $r['position'] !== null ? number_format($r['position'], 1) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="px-5 py-3 border-t border-[var(--color-border-light)]" data-drops="{{ $key }}">
                <h3 class="text-xs uppercase tracking-wider font-semibold text-[var(--color-ink-muted)] mb-1.5">Biggest drops</h3>
                @if (! $movers['compared'])
                    <p class="text-xs text-[var(--color-ink-soft)]">The month before isn't synced, so there is nothing to compare with.</p>
                @elseif ($movers[$dropsKey] === [])
                    <p class="text-xs text-[var(--color-ink-soft)]">Nothing lost clicks since the month before.</p>
                @else
                    <ul class="text-xs space-y-1">
                        @foreach ($movers[$dropsKey] as $r)
                            <li class="flex justify-between gap-3">
                                <span class="truncate {{ $dimension === 'page' ? 'font-data' : '' }}" title="{{ $r[$dimension] }}">{{ $dimension === 'page' ? $pagePath($r[$dimension]) : $r[$dimension] }}</span>
                                <span class="font-data whitespace-nowrap"><span class="{{ $tone['bad'] }}">{{ number_format($r['change']) }}</span> <span class="text-[var(--color-ink-soft)]">({{ number_format($r['prev_clicks']) }} → {{ number_format($r['clicks']) }})</span></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    @endforeach
</div>

{{-- The full plain table, folded away: the one to copy into a report. --}}
<details class="card" data-overview-table>
    <summary class="px-5 py-4 cursor-pointer select-none">
        <span class="font-display text-lg font-semibold text-[var(--color-ink-strong)]"><i class="fa-solid fa-table text-[var(--color-ink-soft)] mr-2"></i>All numbers for {{ $numbers['month'] }}</span>
        <span class="block text-xs text-[var(--color-ink-soft)] mt-0.5">Every metric against the month before and the same month last year, with the caveats. Open to copy into a report.</span>
    </summary>

    <div class="overflow-x-auto">
        <table class="w-full text-sm" data-search-numbers>
            <thead class="text-left text-xs uppercase tracking-wider text-[var(--color-ink-muted)]">
                <tr>
                    <th class="px-5 py-2 font-semibold">Metric</th>
                    <th class="px-5 py-2 font-semibold text-right">{{ $numbers['month'] }}</th>
                    <th class="px-5 py-2 font-semibold text-right">{{ $numbers['previous_month'] }}</th>
                    <th class="px-5 py-2 font-semibold text-right">Change</th>
                    <th class="px-5 py-2 font-semibold text-right">{{ $numbers['yoy_month'] }}</th>
                    <th class="px-5 py-2 font-semibold text-right">YoY</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--color-border-light)]">
                @foreach ($rows as [$source, $label, $metric, $kind])
                    <tr data-metric="{{ $label }}">
                        <td class="px-5 py-2"><span class="text-xs text-[var(--color-ink-soft)] mr-1">{{ $source }}</span> {{ $label }}</td>
                        <td class="px-5 py-2 text-right font-data">{{ $fmt($metric['value'], $kind) }}</td>
                        <td class="px-5 py-2 text-right font-data text-[var(--color-ink-muted)]">{{ $fmt($metric['previous'], $kind) }}</td>
                        <td class="px-5 py-2 text-right font-data">{{ $change($metric, 'previous') }}</td>
                        <td class="px-5 py-2 text-right font-data text-[var(--color-ink-muted)]">{{ $fmt($metric['yoy'], $kind) }}</td>
                        <td class="px-5 py-2 text-right font-data">{{ $change($metric, 'yoy') }}</td>
                    </tr>
                @endforeach
                <tr data-metric="AI impressions">
                    <td class="px-5 py-2"><span class="text-xs text-[var(--color-ink-soft)] mr-1">Search Console</span> AI impressions (Generative AI report)</td>
                    <td class="px-5 py-2 text-right font-data">
                        @if ($numbers['ai']['status'] === 'entered')
                            {{ number_format((int) $numbers['ai']['ai_impressions']) }}
                        @elseif ($numbers['ai']['status'] === 'not_available')
                            not available
                        @else
                            not entered
                        @endif
                    </td>
                    <td colspan="4" class="px-5 py-2 text-xs text-[var(--color-ink-soft)]">
                        @if ($numbers['ai']['ai_share_pct'] !== null)
                            AI share {{ $numbers['ai']['ai_share_pct'] }}% of web impressions
                        @else
                            <a href="{{ route('seo.sites.profile', $site) }}" class="text-[var(--color-primary-600)] hover:underline">Enter on the profile page</a>
                        @endif
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="px-5 py-4 border-t border-[var(--color-border-light)]">
        <h3 class="text-xs uppercase tracking-wider font-semibold text-[var(--color-ink-muted)] mb-2">Caveats</h3>
        <ul class="text-xs text-[var(--color-ink)] space-y-1 list-disc pl-5" data-caveats>
            @foreach ($numbers['caveats'] as $caveat)
                <li data-caveat="{{ $caveat['code'] }}">{{ $caveat['message'] }}</li>
            @endforeach
        </ul>
    </div>
</details>
@endsection
