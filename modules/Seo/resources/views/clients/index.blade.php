@extends('layouts.app')

@section('title', 'SEO clients · Clockwork')

@section('content')
<x-page-header title="SEO clients" subtitle="Every site with an SEO profile, with last month's Google clicks and whether its data is syncing.">
    <x-slot:actions>
        @if ($setupComplete && ! $setupReopened)
            {{-- The checklist is hidden once setup is done; this reopens it. --}}
            <a href="{{ route('seo.clients.index', ['setup' => 1]) }}#setup" class="text-xs text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:underline whitespace-nowrap mr-1" data-setup-link
               title="{{ $setupOptionalLeft > 0 ? $setupOptionalLeft.' optional '.Str::plural('step', $setupOptionalLeft).' not done' : 'Every setup step is done' }}">
                <i class="fa-solid fa-list-check"></i> Setup{{ $setupOptionalLeft > 0 ? ' · '.$setupOptionalLeft.' optional left' : '' }}
            </a>
        @endif
        @if (auth()->user()?->isAdmin())
        <a href="{{ route('seo.clients.create') }}" class="btn-primary text-sm"><i class="fa-solid fa-plus"></i> Add client</a>
        @endif
    </x-slot:actions>
</x-page-header>

@include('seo::_nav')
@include('seo::_flash')

{{-- One broken connection is one problem: say it once here, not on every row. --}}
@if ($rows->isNotEmpty() && $googleState !== 'ok')
    <div class="mb-6 p-4 rounded-xl bg-red-500/10 border border-red-500/20 text-red-700 dark:text-red-300 text-sm flex items-start gap-3" role="alert"
         data-google-blocker="{{ $googleState }}" @if ($googleState === 'revoked') data-google-revoked @endif>
        <i class="fa-solid fa-plug-circle-xmark text-base mt-0.5"></i>
        <span>
            @if ($googleState === 'revoked')
                The Google connection was revoked, so no client can sync and the nightly Search Console and GA4 sync is stopped.
            @else
                Google isn't connected, so no client can sync.
            @endif
            @if (auth()->user()?->isAdmin())
                <a href="{{ route('seo.settings') }}#google" class="underline font-semibold">{{ $googleState === 'revoked' ? 'Reconnect on Settings.' : 'Connect on Settings.' }}</a>
            @else
                Ask an admin to {{ $googleState === 'revoked' ? 'reconnect' : 'connect' }} it on SEO → Settings.
            @endif
            Stored numbers stay as they are.
        </span>
    </div>
@endif

@if ($showSetup)
    <section class="card mb-6 scroll-mt-24" id="setup" data-setup-checklist="{{ $setupReopened ? 'reopened' : 'open' }}">
        <div class="px-5 py-4 border-b border-[var(--color-border-light)] flex items-start justify-between gap-3">
            <div>
                <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]">
                    <i class="fa-solid fa-list-check text-[var(--color-ink-soft)] mr-2"></i>
                    Getting started
                </h2>
                <p class="text-xs text-[var(--color-ink-soft)] mt-0.5">
                    @if ($setupReopened)
                        The required steps are done{{ $setupOptionalLeft > 0 ? '; '.$setupOptionalLeft.' optional '.Str::plural('step', $setupOptionalLeft).' left' : ', and so are the optional ones' }}.
                    @else
                        Do these in order. Everything uses your own accounts and keys. This list goes away once the required steps are done.
                    @endif
                </p>
            </div>
            @if ($setupReopened)
                <a href="{{ route('seo.clients.index') }}" class="btn-pill-nav text-xs whitespace-nowrap" data-setup-hide><i class="fa-solid fa-xmark"></i> Hide</a>
            @endif
        </div>
        <ol class="divide-y divide-[var(--color-border-light)]">
            @foreach ($steps as $i => $step)
                <li class="px-5 py-3 flex flex-wrap sm:flex-nowrap items-start gap-x-3 gap-y-2" data-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}">
                    <span class="mt-0.5 w-5 text-center">
                        @if ($step['done'])
                            <i class="fa-solid fa-circle-check text-[var(--color-status-green)]" aria-label="Done"></i>
                        @else
                            <span class="text-sm font-semibold text-[var(--color-ink-muted)]">{{ $i + 1 }}</span>
                        @endif
                    </span>
                    <div class="flex-1 min-w-0 basis-[calc(100%-2.5rem)] sm:basis-0">
                        <p class="text-sm font-medium text-[var(--color-ink-strong)]">
                            {{ $step['title'] }}
                            @if ($step['optional'])
                                <span class="font-normal text-xs text-[var(--color-ink-soft)]">optional</span>
                            @endif
                        </p>
                        <p class="text-xs text-[var(--color-ink-muted)] mt-0.5">{{ $step['detail'] }}</p>
                    </div>
                    @if (! $step['done'] && $step['url'])
                        @if (! $step['admin'] || auth()->user()?->isAdmin())
                            <a href="{{ $step['url'] }}" class="btn-pill-nav text-xs whitespace-nowrap ml-8 sm:ml-0">{{ $step['action'] }}</a>
                        @else
                            <span class="text-xs text-[var(--color-ink-soft)] whitespace-nowrap">Ask an admin</span>
                        @endif
                    @endif
                </li>
            @endforeach
        </ol>
    </section>
@endif

<section class="card">
    <div class="px-5 py-4 border-b border-[var(--color-border-light)]">
        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]">
            <i class="fa-solid fa-users text-[var(--color-ink-soft)] mr-2"></i>
            Clients
        </h2>
        <p class="text-xs text-[var(--color-ink-soft)] mt-0.5">
            {{ $rows->count() }} {{ Str::plural('client', $rows->count()) }} · clients needing attention first, then by clicks · clicks are Google Search clicks for {{ $month->format('F Y') }}.
        </p>
    </div>

    @if ($rows->isEmpty())
        <div class="px-5 py-10 text-center">
            <p class="text-sm text-[var(--color-ink-muted)] mb-4">No SEO clients yet. Add one with just its domain.</p>
            @if (auth()->user()?->isAdmin())
            <a href="{{ route('seo.clients.create') }}" class="btn-primary text-sm"><i class="fa-solid fa-plus"></i> Add your first client</a>
            @endif
        </div>
    @else
        {{-- relative: keeps the header's screen-reader-only label inside the
             scroll box, so the table scrolls sideways and the page does not. --}}
        <div class="overflow-x-auto relative" data-table-scroll>
            <table class="w-full text-sm min-w-[760px]" data-clients-table>
                <thead class="text-left text-xs uppercase tracking-wider text-[var(--color-ink-muted)]">
                    <tr>
                        <th class="px-5 py-2 font-semibold">Site</th>
                        <th class="px-5 py-2 font-semibold">Status</th>
                        <th class="px-5 py-2 font-semibold">Setup</th>
                        <th class="px-5 py-2 font-semibold text-right">Clicks</th>
                        <th class="px-5 py-2 font-semibold text-right">vs month before</th>
                        <th class="px-5 py-2 font-semibold">Last sync</th>
                        <th class="px-5 py-2 font-semibold"><span class="sr-only">More</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--color-border-light)]">
                    @foreach ($rows as $row)
                        @php
                            $site = $row['site'];
                            $status = $row['status'];
                            $openUrl = route('seo.sites.show', $site);
                            $profileUrl = route('seo.sites.profile', $site);
                        @endphp
                        {{-- The whole row opens the client; links and the menu inside it keep their own clicks. --}}
                        <tr data-client-row="{{ $site->id }}" data-state="{{ $status['state'] }}" data-href="{{ $openUrl }}"
                            class="cursor-pointer hover:bg-[var(--color-surface-alt)]/50 transition-colors"
                            onclick="if (! event.target.closest('a, button, form, [data-row-menu]')) { window.location = this.dataset.href; }">
                            <td class="px-5 py-2.5 align-top">
                                <a href="{{ $openUrl }}" class="font-data text-[var(--color-primary-600)] hover:underline">{{ $site->domain }}</a>
                                @if ($row['client_name'])
                                    <span class="block text-xs text-[var(--color-ink-soft)]" data-client-name>{{ $row['client_name'] }}</span>
                                @endif
                                @if ($row['blocking'])
                                    <a href="{{ route('sites.show', $site) }}" class="status-pill status-red text-[10px] whitespace-nowrap mt-1 inline-block" data-blocking-search
                                       title="This site is telling search engines not to index it. Open the site to see why.">Blocking search</a>
                                @endif
                            </td>
                            <td class="px-5 py-2.5 align-top max-w-xs">
                                <span class="status-pill {{ $status['pill'] }} text-[10px] whitespace-nowrap" @if ($status['detail']) title="{{ $status['detail'] }}" @endif>{{ $status['label'] }}</span>
                                @if ($status['reason'])
                                    <span class="block text-xs text-[var(--color-ink-muted)] mt-1 break-words" data-status-reason @if ($status['detail']) title="{{ $status['detail'] }}" @endif>{{ $status['reason'] }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-2.5 align-top whitespace-nowrap" data-setup>
                                @foreach ($row['setup'] as $item)
                                    <a href="{{ $profileUrl }}" title="{{ $item['hint'] }}" aria-label="{{ $item['hint'] }}"
                                       data-setup-item="{{ $item['key'] }}" data-done="{{ $item['done'] ? '1' : '0' }}"
                                       class="inline-flex items-center justify-center w-6 h-6 rounded-full text-[11px] border
                                              {{ $item['done']
                                                    ? 'border-transparent text-[var(--color-status-green)]'
                                                    : 'border-dashed border-[var(--color-border)] text-[var(--color-ink-soft)] opacity-60 hover:opacity-100' }}">
                                        <i class="fa-solid {{ $item['icon'] }}"></i>
                                    </a>
                                @endforeach
                            </td>
                            <td class="px-5 py-2.5 align-top text-right font-data">{{ $row['clicks'] !== null ? number_format($row['clicks']) : '—' }}</td>
                            <td class="px-5 py-2.5 align-top text-right font-data">
                                @if ($row['change'] === null)
                                    <span class="text-[var(--color-ink-soft)]">—</span>
                                @else
                                    <span class="{{ $row['change'] >= 0 ? 'text-[var(--color-status-green)]' : 'text-[var(--color-status-red)]' }}">{{ $row['change'] > 0 ? '+' : '' }}{{ $row['change'] }}%</span>
                                @endif
                            </td>
                            <td class="px-5 py-2.5 align-top text-xs text-[var(--color-ink-muted)] whitespace-nowrap">{{ $row['last_sync']?->diffForHumans() ?? 'Never' }}</td>
                            <td class="px-3 py-2.5 align-top text-right">
                                {{-- Fixed, not absolute: the table scrolls sideways, which would clip a menu inside it. --}}
                                <div data-row-menu x-data="{ open: false, top: 0, left: 0, toggle(e) { const r = e.currentTarget.getBoundingClientRect(); this.top = r.bottom + 4; this.left = Math.max(8, r.right - 192); this.open = ! this.open; } }"
                                     @keydown.escape.window="open = false" @scroll.window="open = false" @resize.window="open = false">
                                    <button type="button" @click="toggle($event)" :aria-expanded="open" aria-haspopup="menu"
                                            aria-label="More pages for {{ $site->domain }}"
                                            class="w-8 h-8 inline-flex items-center justify-center rounded-full text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] cursor-pointer">
                                        <i class="fa-solid fa-ellipsis"></i>
                                    </button>
                                    <div x-show="open" x-cloak @click.outside="open = false" role="menu"
                                         :style="`top: ${top}px; left: ${left}px`"
                                         class="fixed z-50 w-48 py-1 text-left rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] shadow-lg">
                                        @foreach ([
                                            ['Overview', 'fa-gauge-high', 'seo.sites.show'],
                                            ['Rankings', 'fa-ranking-star', 'seo.sites.rankings'],
                                            ['Keyword map', 'fa-map', 'seo.sites.keyword-map'],
                                            ['Research', 'fa-binoculars', 'seo.sites.research'],
                                            ['Site audit', 'fa-spider', 'seo.sites.site-audit'],
                                            ['Profile', 'fa-sliders', 'seo.sites.profile'],
                                        ] as [$label, $icon, $routeName])
                                            <a href="{{ route($routeName, $site) }}" role="menuitem"
                                               class="flex items-center gap-2 px-3 py-1.5 text-sm text-[var(--color-ink)] hover:bg-[var(--color-surface-alt)]">
                                                <i class="fa-solid {{ $icon }} text-xs w-4 text-[var(--color-ink-soft)]"></i>{{ $label }}
                                            </a>
                                        @endforeach
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection
