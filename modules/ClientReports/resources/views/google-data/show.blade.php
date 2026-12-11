@extends('layouts.app')

@section('title', 'Google data · '.$site->domain.' · Clockwork')

@section('content')
<div class="mb-6 flex items-center justify-between flex-wrap gap-4">
    <div>
        <h1 class="display-heading text-3xl text-[var(--color-ink-strong)] flex items-center gap-2">
            <i class="fa-solid fa-file-lines text-[var(--color-brand)]"></i>
            Client Reports
        </h1>
        <p class="text-xs text-[var(--color-ink-soft)] mt-1">
            Google data for <span class="font-mono">{{ $site->domain }}</span>: the Search Console and Google Analytics numbers its monthly report can show.
        </p>
    </div>
    <div class="flex items-center gap-2">
        @if ($schedule && auth()->user()?->isAdmin())
            <a href="{{ route('client-reports.schedules.edit', $schedule) }}" class="btn-pill-nav text-xs"><i class="fa-solid fa-clock mr-1"></i> Schedule</a>
        @endif
        <a href="{{ route('client-reports.schedules.index') }}" class="btn-pill-nav text-xs">
            <i class="fa-solid fa-arrow-left mr-1"></i> Back to Schedules
        </a>
    </div>
</div>

@include('client-reports::_nav')
@include('client-reports::partials.flash')

@php
    $inputClass = 'mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full';
    $isAdmin = (bool) auth()->user()?->isAdmin();
    $isSeoClient = $profile->exists && $profile->is_seo_client;
    $state = $profile->exists ? $profile->state() : 'not_set_up';
    $pill = ['ok' => 'status-green', 'syncing' => 'status-yellow', 'sync_error' => 'status-red'][$state] ?? 'status-unknown';
    $latestGscSeen = $gscProperties->max('last_seen_at');
    $currentGsc = old('gsc_site_url', $profile->gsc_site_url ?? $suggestedProperty);
    $currentGa4 = old('ga4_property_id', $profile->ga4_property_id);
@endphp

@if (! $seoEnabled)
    <div class="card p-5 max-w-3xl" data-google-data="seo-off">
        <p class="text-sm text-[var(--color-ink)]">
            Google data comes from the SEO module, which holds the Google connection and runs the nightly sync. The SEO module is turned off, so reports have no SEO or Google Analytics sections.
        </p>
    </div>
@else
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6" data-google-data="{{ $isSeoClient ? 'seo-client' : 'report-only' }}">
    <div class="lg:col-span-2 space-y-6">
        <x-card title="Google data" icon="fa-chart-line" subtitle="One Google connection and one nightly sync feed both the SEO module and client reports.">
            @if ($connection === null)
                <p class="text-sm text-[var(--color-ink-muted)] mb-4">
                    Google isn't connected yet, so there is no property list and nothing syncs. An admin can connect it on SEO → Settings.
                </p>
            @elseif ($connection->isRevoked())
                <p class="text-sm text-[var(--color-status-red)] mb-4">The Google connection was revoked. Syncing is stopped until an admin reconnects it on SEO → Settings.</p>
            @endif

            @if ($isSeoClient)
                <p class="text-sm text-[var(--color-ink)] mb-4">
                    This site is an SEO client, so its Google properties are set on its SEO profile. Its report reads the same data.
                </p>
                <dl class="text-sm grid grid-cols-[11rem_1fr] gap-y-1 mb-4">
                    <dt class="text-[var(--color-ink-muted)]">Search Console property</dt><dd class="font-data break-all">{{ $profile->gsc_site_url ?? 'Not set' }}</dd>
                    <dt class="text-[var(--color-ink-muted)]">GA4 property</dt><dd class="font-data">{{ $profile->ga4_property_id ? $profile->ga4_property_id.($profile->ga4_property_name ? ' · '.$profile->ga4_property_name : '') : 'Not set' }}</dd>
                </dl>
                <a href="{{ route('seo.sites.profile', $site) }}" class="btn-pill-nav text-xs"><i class="fa-solid fa-arrow-up-right-from-square"></i> Open the SEO profile</a>
            @else
                <form method="POST" action="{{ route('client-reports.sites.google-data.update', $site) }}" class="space-y-4">
                    @csrf
                    @method('PUT')

                    @if ($errors->any())
                        <div class="card p-4 status-red text-xs space-y-1" role="alert">
                            @foreach ($errors->all() as $error)
                                <p>{{ $error }}</p>
                            @endforeach
                        </div>
                    @endif

                    <label class="block text-sm">
                        <span class="font-medium text-[var(--color-ink-strong)]">Search Console property</span>
                        <select name="gsc_site_url" class="{{ $inputClass }} font-data" @disabled(! $isAdmin)>
                            <option value="">Not set</option>
                            @foreach ($gscProperties as $p)
                                @php($unseen = $latestGscSeen !== null && $p->last_seen_at !== null && $p->last_seen_at->lt($latestGscSeen->copy()->subHour()))
                                <option value="{{ $p->property }}" @selected($currentGsc === $p->property)>
                                    {{ $p->property }} ({{ $p->permission_level ?? 'unknown access' }}){{ in_array($p->property, $suggested, true) ? ' · matches this site' : '' }}{{ $unseen ? ' · no longer visible to Google connection' : '' }}
                                </option>
                            @endforeach
                            @if ($profile->gsc_site_url && ! $gscProperties->contains('property', $profile->gsc_site_url))
                                <option value="{{ $profile->gsc_site_url }}" selected>{{ $profile->gsc_site_url }} (not in the list)</option>
                            @endif
                        </select>
                        <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Feeds the report's SEO section: clicks, impressions, top searches. A URL-prefix property and a domain (sc-domain) property are separate.</span>
                    </label>

                    @if ($ga4Properties->isNotEmpty())
                        <label class="block text-sm">
                            <span class="font-medium text-[var(--color-ink-strong)]">GA4 property</span>
                            <select name="ga4_property_id" class="{{ $inputClass }}" @disabled(! $isAdmin)>
                                <option value="">Not set</option>
                                @foreach ($ga4Properties as $p)
                                    <option value="{{ $p->property }}" @selected($currentGa4 === $p->property)>{{ $p->display_name ?? $p->property }} · {{ $p->property }}</option>
                                @endforeach
                                @if ($currentGa4 && ! $ga4Properties->contains('property', $currentGa4))
                                    <option value="{{ $currentGa4 }}" selected>{{ $currentGa4 }} (not in the list)</option>
                                @endif
                            </select>
                            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Feeds the report's Google Analytics section. These are the {{ $ga4Properties->count() }} GA4 {{ Str::plural('property', $ga4Properties->count()) }} the connected account can see.</span>
                        </label>
                        <label class="block text-sm">
                            <span class="font-medium text-[var(--color-ink-strong)]">Or enter a GA4 property ID</span>
                            <input type="text" name="ga4_property_id_typed" inputmode="numeric" value="{{ old('ga4_property_id_typed') }}" placeholder="123456789" class="{{ $inputClass }} font-data sm:max-w-xs" @disabled(! $isAdmin)>
                            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Only for a property the list doesn't show. When filled in, it is used instead of the choice above.</span>
                        </label>
                    @else
                        <label class="block text-sm">
                            <span class="font-medium text-[var(--color-ink-strong)]">GA4 property ID</span>
                            <input type="text" name="ga4_property_id" inputmode="numeric" value="{{ $currentGa4 }}" placeholder="123456789" class="{{ $inputClass }} font-data sm:max-w-xs" @disabled(! $isAdmin)>
                            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">
                                Feeds the report's Google Analytics section. The number is in GA4 Admin → Property details.
                                @if ($connection)
                                    A list to pick from shows here once the Google Analytics Admin API is enabled in your Google Cloud project and the list is refreshed.
                                @endif
                            </span>
                        </label>
                    @endif

                    @if ($profile->exists)
                        <label class="flex items-start gap-2 text-sm p-4 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)]">
                            <input type="hidden" name="confirm_purge" value="0">
                            <input type="checkbox" name="confirm_purge" value="1" class="mt-1" @disabled(! $isAdmin)>
                            <span>
                                <strong>Confirm history changes.</strong>
                                Changing or clearing a property deletes this site's stored history for it. A new property re-pulls 16 months.
                            </span>
                        </label>
                    @endif

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($isAdmin)
                            <button type="submit" class="btn-primary text-sm px-4 py-2">Save Google data</button>
                        @else
                            <p class="text-xs text-[var(--color-ink-muted)]">Only an admin can change the Google properties.</p>
                        @endif
                        @if ($connection)
                            <button type="submit" form="refresh-google-properties" class="btn-pill-nav text-xs"><i class="fa-solid fa-rotate"></i> Refresh lists</button>
                        @endif
                    </div>
                </form>
                <form id="refresh-google-properties" method="POST" action="{{ route('client-reports.sites.google-data.refresh', $site) }}">@csrf</form>
            @endif
        </x-card>
    </div>

    <div class="space-y-6">
        <x-card title="Sync" icon="fa-rotate">
            <p class="mb-3"><span class="status-pill {{ $pill }} text-[10px] whitespace-nowrap">{{ $profile->exists ? $profile->stateLabel() : 'Not set up' }}</span></p>
            @if ($profile->exists)
                <dl class="text-sm grid grid-cols-[8rem_1fr] gap-y-1">
                    <dt class="text-[var(--color-ink-muted)]">History from</dt><dd>{{ $profile->history_starts_on?->toDateString() ?? 'not set' }}</dd>
                    <dt class="text-[var(--color-ink-muted)]">Search Console</dt><dd>{{ $profile->hasGsc() ? ($profile->last_gsc_synced_at?->diffForHumans() ?? 'not yet') : 'not set' }}</dd>
                    <dt class="text-[var(--color-ink-muted)]">GA4</dt><dd>{{ $profile->hasGa4() ? ($profile->last_ga4_synced_at?->diffForHumans() ?? 'not yet') : 'not set' }}</dd>
                </dl>
                @if ($profile->last_sync_error)
                    <p class="text-xs text-[var(--color-status-red)] mt-2">{{ $profile->last_sync_error }}</p>
                @endif
                @if (! $profile->is_enabled)
                    <p class="text-xs text-[var(--color-ink-muted)] mt-2">Nightly sync is switched off for this site on its SEO profile.</p>
                @endif
                <form method="POST" action="{{ route('client-reports.sites.google-data.sync', $site) }}" class="mt-3">
                    @csrf
                    <button type="submit" class="btn-pill-nav text-xs" @disabled(! $profile->is_enabled || (! $profile->hasGsc() && ! $profile->hasGa4()))><i class="fa-solid fa-rotate"></i> Sync now</button>
                </form>
            @else
                <p class="text-sm text-[var(--color-ink-muted)]">Choose a property and save. The first sync pulls 16 months, then it runs every night.</p>
            @endif
        </x-card>

        <x-card title="In the report" icon="fa-file-lines">
            <p class="text-xs text-[var(--color-ink-muted)]">
                The SEO and Google Analytics sections show only when the report's template has them ticked and the month has synced.
                @unless ($isSeoClient)
                    Setting Google data here does not make this site an SEO client: it stays off the SEO clients list, and nothing is rank tracked or crawled.
                @endunless
            </p>
            <a href="{{ route('client-reports.templates.index') }}" class="btn-pill-nav text-xs mt-3"><i class="fa-solid fa-layer-group"></i> Templates</a>
        </x-card>
    </div>
</div>
@endif
@endsection
