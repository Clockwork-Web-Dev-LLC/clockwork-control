@extends('layouts.app')

@section('title', 'Research · '.$site->domain.' · Clockwork')

@section('content')
@inject('freshness', \Modules\Seo\Services\Freshness::class)
<x-page-header :title="$site->domain" subtitle="Research: how many keywords this site and its competitors rank for, which ones, and where the gaps are.">
</x-page-header>

@include('seo::_nav')
@include('seo::sites._tabs')
@include('seo::_flash')

@php
    $buy = function (string $what, string $domain, string $label) use ($site, $prices, $configured) {
        return ['what' => $what, 'domain' => $domain, 'label' => $label, 'cost' => $prices[$what]];
    };
@endphp

<div class="mb-6 p-4 rounded-xl bg-[var(--color-surface)] border border-[var(--color-border-light)] text-xs text-[var(--color-ink-muted)]">
    These figures come from DataForSEO's own keyword database for one country (location {{ $market->locationCode }}, {{ $market->languageCode }}).
    They are not comparable with counts from another tool, each keyword's position can be up to 90 days old, and nothing here is city-level.
    For this client's real clicks use Numbers; for exact positions today use Rankings.
</div>

@unless ($configured)
    @include('seo::sites._needs-dataforseo', [
        'what' => 'Research data can\'t be bought yet. Anything already stored still shows.',
        'cost' => 'A domain overview costs about $'.number_format(\Modules\Seo\DataForSeo\Pricing::LABS_PER_TASK, 3).', and a list of ranking keywords a few cents.',
    ])
@endunless

<section class="card mb-6 scroll-mt-24" id="research-domains">
    <div class="px-5 py-4 border-b border-[var(--color-border-light)]">
        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]"><i class="fa-solid fa-hashtag text-[var(--color-ink-soft)] mr-2"></i>Ranking keywords</h2>
        <p class="text-xs text-[var(--color-ink-soft)] mt-0.5">This client and the competitors named on its Rankings page. Counted automatically on the 6th of each month.</p>
        @include('seo::sites._freshness', ['lines' => $freshness->research($site)])
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-xs uppercase tracking-wider text-[var(--color-ink-muted)]">
                <tr>
                    <th class="px-5 py-2 font-semibold">Domain</th>
                    <th class="px-5 py-2 font-semibold text-right">Keywords</th>
                    <th class="px-5 py-2 font-semibold text-right">vs month before</th>
                    <th class="px-5 py-2 font-semibold text-right">Top 3</th>
                    <th class="px-5 py-2 font-semibold text-right">Top 10</th>
                    <th class="px-5 py-2 font-semibold text-right">Est. traffic</th>
                    <th class="px-5 py-2 font-semibold">Counted</th>
                    <th class="px-5 py-2 font-semibold">Keyword list</th>
                    <th class="px-5 py-2 font-semibold"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--color-border-light)]">
                @foreach ($rows as $row)
                    @php $s = $row['latest']; @endphp
                    <tr data-domain-row="{{ $row['domain'] }}">
                        <td class="px-5 py-2 font-data">{{ $row['domain'] }} @if ($row['is_client'])<span class="status-pill status-green text-[10px]">Client</span>@endif</td>
                        <td class="px-5 py-2 text-right font-data font-semibold" data-keywords>{{ $s?->keywords !== null ? number_format($s->keywords) : '—' }}</td>
                        <td class="px-5 py-2 text-right font-data">
                            @if ($row['change'] === null) <span class="text-[var(--color-ink-soft)]">—</span>
                            @else <span class="{{ $row['change'] >= 0 ? 'text-[var(--color-status-green)]' : 'text-[var(--color-status-red)]' }}">{{ $row['change'] > 0 ? '+' : '' }}{{ number_format($row['change']) }}</span>
                            @endif
                        </td>
                        <td class="px-5 py-2 text-right font-data">{{ $s?->top3 !== null ? number_format($s->top3) : '—' }}</td>
                        <td class="px-5 py-2 text-right font-data">{{ $s?->top10 !== null ? number_format($s->top10) : '—' }}</td>
                        <td class="px-5 py-2 text-right font-data">{{ $s?->estimated_traffic !== null ? number_format($s->estimated_traffic) : '—' }}</td>
                        <td class="px-5 py-2 text-xs text-[var(--color-ink-muted)]">{{ $s?->month->format('M Y') ?? 'Not yet' }}</td>
                        <td class="px-5 py-2 text-xs text-[var(--color-ink-muted)]">
                            @if ($row['list_stored'] > 0)
                                <a href="{{ route('seo.sites.research.keywords', [$site, 'domain' => $row['domain']]) }}" class="underline text-[var(--color-primary-600)]">{{ number_format($row['list_stored']) }} keywords</a> · {{ $row['list_fetched'] }}
                            @else
                                Not bought
                            @endif
                        </td>
                        <td class="px-5 py-2 text-right whitespace-nowrap">
                            @foreach (array_filter([$row['counted_this_month'] ? null : $buy('count', $row['domain'], 'Count'), $buy('ranked_keywords', $row['domain'], $row['list_stored'] > 0 ? 'Refresh list' : 'Buy list')]) as $b)
                                <form method="POST" action="{{ route('seo.sites.research.buy', $site) }}" class="inline"
                                      onsubmit="return confirm('This spends money on DataForSEO. Continue?')">
                                    @csrf
                                    <input type="hidden" name="what" value="{{ $b['what'] }}">
                                    <input type="hidden" name="domain" value="{{ $b['domain'] }}">
                                    @include('seo::sites._priced-button', ['label' => $b['label'], 'feature' => \Modules\Seo\DataForSeo\Feature::RESEARCH, 'cost' => $b['cost'], 'disabled' => ! $configured])
                                </form>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
    <x-card title="Keyword gap" icon="fa-code-compare">
        @if ($gap === null)
            @include('seo::sites._empty', [
                'key' => 'keyword-gap-competitors', 'compact' => true, 'title' => 'No competitors named yet',
                'body' => 'The gap compares this client\'s keywords with its competitors\'. Name up to ten on the Rankings page.',
                'action' => 'Name competitors', 'href' => route('seo.sites.rankings', $site).'#competitors',
            ])
        @elseif ($gap['competitors'] === [])
            @include('seo::sites._empty', [
                'key' => 'keyword-gap-lists', 'compact' => true, 'title' => 'No competitor has a keyword list yet',
                'body' => 'Buy a list for at least one competitor in the table above ("Buy list" on its row), then the gap fills in.',
                'action' => 'Go to the table', 'href' => '#research-domains',
            ])
        @else
            <p class="text-xs text-[var(--color-ink-soft)] mb-3">
                Against {{ implode(', ', $gap['competitors']) }}.
                @if ($gap['without_data']) Left out, no list bought: {{ implode(', ', $gap['without_data']) }}. @endif
                @unless ($gap['client_has_data']) <span class="text-[var(--color-status-red)]">This client's own list is not bought, so everything looks like a gap.</span> @endunless
            </p>
            <div class="grid grid-cols-3 gap-2 mb-4 text-center" data-gap-counts>
                @foreach ($gap['counts'] as $segment => $count)
                    <a href="{{ route('seo.sites.research.gap', [$site, 'group' => $segment]) }}" title="{{ $gapSegments[$segment] }}" data-gap-group="{{ $segment }}"
                       class="block p-2 rounded border border-[var(--color-border-light)] hover:border-[var(--color-ink-muted)] transition-colors">
                        <div class="font-data text-lg font-semibold text-[var(--color-ink-strong)]">{{ number_format($count) }}</div>
                        <div class="text-xs text-[var(--color-ink-muted)]">{{ ucfirst($segment) }}</div>
                    </a>
                @endforeach
            </div>
            @if ($gap['rows'] !== [])
                <p class="text-xs font-semibold text-[var(--color-ink-strong)] mb-1">Missing: every competitor ranks, this client doesn't</p>
                <div class="overflow-x-auto" data-table-scroll>
                <table class="w-full text-xs">
                    <tbody class="divide-y divide-[var(--color-border-light)]">
                        @foreach ($gap['rows'] as $r)
                            <tr><td class="py-1">{{ $r['keyword'] }}</td><td class="py-1 text-right font-data">{{ $r['volume'] !== null ? number_format($r['volume']) : '—' }}</td><td class="py-1 text-right font-data text-[var(--color-ink-soft)]">best #{{ $r['best_competitor_position'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
            <p class="text-xs text-[var(--color-ink-soft)] mt-3">A gap is a lead to check: lists hold each domain's top 1,000 keywords, not all of them. Open a group above for its keywords, or <a href="{{ route('seo.sites.research.gap', [$site, 'group' => 'missing']) }}" class="underline">see every missing keyword</a>.</p>
        @endif
    </x-card>

    <x-card title="Who else ranks for the same keywords" icon="fa-users-viewfinder">
        @if ($discovered->isEmpty())
            <p class="text-sm font-medium text-[var(--color-ink-strong)]" data-empty-state="discovered-competitors">Not looked up yet</p>
            <p class="text-sm text-[var(--color-ink-muted)] mt-1 mb-3">Lists the domains that rank for the most of the same keywords as this client.</p>
        @else
            <div class="overflow-x-auto" data-table-scroll>
            <table class="w-full text-xs mb-3">
                <thead class="text-left uppercase tracking-wider text-[var(--color-ink-muted)]"><tr><th class="py-1 font-semibold">Domain</th><th class="py-1 font-semibold text-right">Shared</th><th class="py-1 font-semibold text-right">Their keywords</th></tr></thead>
                <tbody class="divide-y divide-[var(--color-border-light)]">
                    @foreach ($discovered as $c)
                        <tr><td class="py-1 font-data">{{ $c->competitor_domain }} @if (in_array($c->competitor_domain, $named, true))<span class="status-pill status-unknown text-[10px]">Named</span>@endif</td>
                            <td class="py-1 text-right font-data">{{ $c->shared_keywords !== null ? number_format($c->shared_keywords) : '—' }}</td>
                            <td class="py-1 text-right font-data">{{ $c->competitor_keywords !== null ? number_format($c->competitor_keywords) : '—' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            </div>
            <p class="text-xs text-[var(--color-ink-soft)] mb-3">Directories and publishers show up beside real rivals. Add the real ones on the Rankings page.</p>
        @endif
        <form method="POST" action="{{ route('seo.sites.research.buy', $site) }}" onsubmit="return confirm('This spends money on DataForSEO. Continue?')">
            @csrf
            <input type="hidden" name="what" value="competitors">
            @include('seo::sites._priced-button', ['label' => $discovered->isEmpty() ? 'Find competitors' : 'Look again', 'feature' => \Modules\Seo\DataForSeo\Feature::RESEARCH, 'cost' => $prices['competitors'], 'class' => 'btn-pill-nav text-sm', 'disabled' => ! $configured])
        </form>
    </x-card>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <x-card title="This client's top keywords" icon="fa-list-ol">
        @if ($topKeywords->isEmpty())
            @include('seo::sites._empty', [
                'key' => 'top-keywords', 'compact' => true, 'title' => 'This client\'s keyword list is not bought yet',
                'body' => 'It lists up to 1,000 keywords the site ranks for, with position, volume and estimated traffic.',
                'action' => 'Buy this client\'s list',
                'form' => [
                    'action' => route('seo.sites.research.buy', $site), 'fields' => ['what' => 'ranked_keywords'],
                    'confirm' => 'This spends money on DataForSEO. Continue?',
                    'feature' => \Modules\Seo\DataForSeo\Feature::RESEARCH, 'cost' => $prices['ranked_keywords'], 'disabled' => ! $configured,
                ],
            ])
        @else
            <div class="overflow-x-auto" data-table-scroll>
            <table class="w-full text-xs">
                <thead class="text-left uppercase tracking-wider text-[var(--color-ink-muted)]"><tr><th class="py-1 font-semibold">Keyword</th><th class="py-1 font-semibold text-right">Position</th><th class="py-1 font-semibold text-right">Volume</th></tr></thead>
                <tbody class="divide-y divide-[var(--color-border-light)]">
                    @foreach ($topKeywords as $k)
                        <tr><td class="py-1">{{ $k->keyword }}</td><td class="py-1 text-right font-data">{{ $k->position }}</td><td class="py-1 text-right font-data">{{ $k->volume !== null ? number_format($k->volume) : '—' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            </div>
            <p class="text-xs text-[var(--color-ink-soft)] mt-3">The 25 with the most estimated traffic. <a href="{{ route('seo.sites.research.keywords', $site) }}" class="underline text-[var(--color-primary-600)]">See and filter the full list</a>.</p>
        @endif
    </x-card>

    <x-card title="Keyword ideas" icon="fa-lightbulb">
        @if ($ideaPulls->isEmpty())
            @include('seo::sites._empty', [
                'key' => 'research-ideas', 'compact' => true, 'title' => 'No idea lists yet',
                'body' => 'Get related searches from seed keywords on the Keywords page, or ask Claude; either way the price is shown before anything is bought.',
                'action' => 'Get keyword ideas', 'href' => route('seo.sites.keywords', $site).'#keyword-ideas',
            ])
        @else
            <div class="overflow-x-auto" data-table-scroll>
            <table class="w-full text-xs">
                <thead class="text-left uppercase tracking-wider text-[var(--color-ink-muted)]"><tr><th class="py-1 font-semibold">Seeds</th><th class="py-1 font-semibold">Type</th><th class="py-1 font-semibold text-right">Ideas</th><th class="py-1 font-semibold">Bought</th></tr></thead>
                <tbody class="divide-y divide-[var(--color-border-light)]">
                    @foreach ($ideaPulls as $p)
                        <tr><td class="py-1">{{ Str::limit(implode(', ', $p->seeds), 60) }}</td><td class="py-1">{{ $p->mode }}</td><td class="py-1 text-right font-data">{{ number_format($p->keyword_count) }}</td><td class="py-1 text-[var(--color-ink-muted)]">{{ $p->created_at?->toDateString() }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            </div>
            <p class="text-xs text-[var(--color-ink-soft)] mt-3">Stored lists can be read again through Claude at no cost.</p>
        @endif
    </x-card>
</div>
@endsection
