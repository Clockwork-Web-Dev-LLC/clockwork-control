{{-- One client's header and tabs. Included on every /seo/sites/{site}/... page.
     $clientHeader comes from Modules\Seo\Http\View\ClientHeader. Routes and URLs
     are unchanged: the ten pages are only grouped. --}}
@php
    $tabGroups = [
        ['Overview', 'fa-gauge-high', [
            ['Overview', 'seo.sites.show', ['seo.sites.show']],
        ]],
        ['Visibility', 'fa-eye', [
            ['Rankings', 'seo.sites.rankings', ['seo.sites.rankings']],
            ['AI visibility', 'seo.sites.ai-visibility', ['seo.sites.ai-visibility']],
        ]],
        ['Content', 'fa-file-lines', [
            ['Keyword map', 'seo.sites.keyword-map', ['seo.sites.keyword-map', 'seo.sites.keyword-map.*']],
            ['Page audit', 'seo.sites.page-audit', ['seo.sites.page-audit']],
        ]],
        ['Research', 'fa-binoculars', [
            ['Keywords', 'seo.sites.keywords', ['seo.sites.keywords', 'seo.sites.keywords.*']],
            ['Research', 'seo.sites.research', ['seo.sites.research', 'seo.sites.research.*']],
            ['Backlinks', 'seo.sites.backlinks', ['seo.sites.backlinks']],
        ]],
        ['Technical', 'fa-spider', [
            ['Site audit', 'seo.sites.site-audit', ['seo.sites.site-audit']],
        ]],
        ['Settings', 'fa-sliders', [
            ['Profile', 'seo.sites.profile', ['seo.sites.profile']],
        ]],
    ];
    $activeGroup = null;
    foreach ($tabGroups as $i => [, , $tabs]) {
        foreach ($tabs as [, , $patterns]) {
            if (request()->routeIs(...$patterns)) {
                $activeGroup = $i;
            }
        }
    }
    $header = $clientHeader ?? null;
    $status = $header['status'] ?? null;
@endphp

@if ($header)
    <section class="card px-5 py-3 mb-4 flex flex-wrap items-center gap-x-4 gap-y-2" data-client-header>
        <div class="min-w-0 flex-1">
            <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <a href="{{ route('sites.show', $site) }}" class="font-data font-semibold text-[var(--color-ink-strong)] hover:underline break-all"
                   title="Open this site in Control">{{ $site->domain }}</a>
                @if ($status)
                    <span class="status-pill {{ $status['pill'] }} text-[10px] whitespace-nowrap" data-client-status="{{ $status['state'] }}"
                          @if ($status['detail']) title="{{ $status['detail'] }}" @endif>{{ $status['label'] }}</span>
                @else
                    <span class="status-pill status-unknown text-[10px] whitespace-nowrap" data-client-status="no_profile">Not an SEO client yet</span>
                @endif
                @if ($header['blocking'])
                    <span class="status-pill status-red text-[10px] whitespace-nowrap" title="This site is telling search engines not to index it.">Blocking search</span>
                @endif
            </p>
            <p class="text-xs text-[var(--color-ink-muted)] mt-0.5">
                @if ($header['client_name'])
                    <span data-client-name>{{ $header['client_name'] }}</span> ·
                @endif
                @if ($header['profile'])
                    Last sync {{ $header['last_sync']?->diffForHumans() ?? 'never' }}
                @else
                    Save its profile to start
                @endif
                @if ($status && $status['reason'])
                    · <span @if ($status['detail']) title="{{ $status['detail'] }}" @endif>{{ $status['reason'] }}</span>
                @endif
            </p>
        </div>
        @if ($header['can_sync'])
            <form method="POST" action="{{ route('seo.sites.sync', $site) }}" class="shrink-0">
                @csrf
                <button type="submit" class="btn-pill-nav text-xs" data-sync-now title="Pull the latest Search Console and GA4 data now. Free."><i class="fa-solid fa-rotate"></i> Sync now</button>
            </form>
        @endif
    </section>
@endif

<div class="mb-6" data-site-tabs>
    {{-- Six groups: one row on a wide screen, two tidy rows of three on a phone. --}}
    <nav class="cw-tab-bar seo-tab-groups" aria-label="This client's SEO pages">
        @foreach ($tabGroups as $i => [$groupLabel, $icon, $tabs])
            @php $active = $activeGroup === $i; @endphp
            <a href="{{ route($tabs[0][1], $site) }}" @if ($active) aria-current="{{ count($tabs) === 1 ? 'page' : 'true' }}" @endif
               data-tab-group="{{ $groupLabel }}"
               class="inline-flex items-center justify-center sm:justify-start gap-2 px-2 sm:px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors whitespace-nowrap
                      {{ $active
                            ? 'border-[var(--color-ink-strong)] text-[var(--color-ink-strong)]'
                            : 'border-transparent text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:border-[var(--color-border)]' }}">
                <i class="fa-solid {{ $icon }} text-xs"></i><span>{{ $groupLabel }}</span>
            </a>
        @endforeach
    </nav>

    {{-- Second row: the pages inside the open group, when it has more than one. --}}
    @if ($activeGroup !== null && count($tabGroups[$activeGroup][2]) > 1)
        <nav class="flex flex-wrap gap-2 mt-3" aria-label="{{ $tabGroups[$activeGroup][0] }} pages" data-site-subtabs>
            @foreach ($tabGroups[$activeGroup][2] as [$label, $routeName, $patterns])
                @php $active = request()->routeIs(...$patterns); @endphp
                <a href="{{ route($routeName, $site) }}" @if ($active) aria-current="page" @endif
                   class="inline-flex items-center px-3 py-1 text-sm rounded-full border transition-colors
                          {{ $active
                                ? 'border-[var(--color-ink-strong)] bg-[var(--color-ink-strong)] text-[var(--color-surface)]'
                                : 'border-[var(--color-border)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:border-[var(--color-ink-muted)]' }}">
                    {{ $label }}
                </a>
            @endforeach
        </nav>
    @endif
</div>
