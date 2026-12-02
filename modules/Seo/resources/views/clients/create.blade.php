@extends('layouts.app')

@section('title', 'Add SEO client · Clockwork')

@section('content')
<x-page-header title="Add an SEO client" subtitle="A domain is enough to start. Everything else can be filled in or changed later on the client's profile.">
    <x-slot:actions>
        <a href="{{ route('seo.clients.index') }}" class="btn-pill-nav text-sm"><i class="fa-solid fa-arrow-left"></i> Clients</a>
    </x-slot:actions>
</x-page-header>

@include('seo::_nav')
@include('seo::_flash')

@php
    $inputClass = 'mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full';
@endphp

<form method="POST" action="{{ route('seo.clients.store') }}" class="max-w-3xl space-y-6" data-add-client
      x-data="{
          suggestion: '',
          brand: @js(old('brand_terms', '')),
          async suggest(domain) {
              this.suggestion = '';
              if (! domain.trim()) { return; }
              try {
                  const r = await fetch(@js(route('seo.clients.brand-suggestion')) + '?domain=' + encodeURIComponent(domain), { headers: { Accept: 'application/json' } });
                  if (r.ok) { this.suggestion = (await r.json()).brand_terms || ''; }
              } catch (e) { /* the suggestion is a convenience; typing still works */ }
          },
      }">
    @csrf

    <x-card title="Website" icon="fa-globe">
        <label class="block text-sm mb-4">
            <span class="font-medium text-[var(--color-ink-strong)]">Domain</span>
            <input type="text" name="domain" required maxlength="255" value="{{ old('domain') }}" placeholder="example.com" list="existing-sites" autocomplete="off" class="{{ $inputClass }} font-data"
                   @change="suggest($event.target.value)" @blur="suggest($event.target.value)">
            <datalist id="existing-sites">
                @foreach ($existingSites as $s)
                    <option value="{{ $s->domain }}"></option>
                @endforeach
            </datalist>
            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Any website works, on any host and any platform. If the site is already in Control it is reused; otherwise it is added as a monitored site.</span>
        </label>

        @if ($clients->isNotEmpty())
            {{-- Type to search. Organisations first, A to Z. The plain select
                 underneath is what works with scripts off. --}}
            <div class="block text-sm" data-client-picker
                 x-data="{
                     options: @js($clients),
                     open: false,
                     query: '',
                     selected: @js(old('client_id') !== null && old('client_id') !== '' ? (int) old('client_id') : null),
                     active: 0,
                     init() { const o = this.options.find(o => o.id === this.selected); if (o) { this.query = o.label; } },
                     get matches() {
                         const q = this.query.trim().toLowerCase();
                         const chosen = this.options.find(o => o.id === this.selected);
                         if (! q || (chosen && chosen.label === this.query)) { return this.options; }
                         return this.options.filter(o => (o.label + ' ' + (o.detail || '')).toLowerCase().includes(q));
                     },
                     pick(o) { this.selected = o.id; this.query = o.label; this.open = false; },
                     clear() { this.selected = null; this.query = ''; this.open = false; },
                 }"
                 @click.outside="open = false">
                <label for="client-search" class="font-medium text-[var(--color-ink-strong)]">Client <span class="font-normal text-[var(--color-ink-soft)]">(optional)</span></label>
                <div class="relative" x-cloak x-show="true">
                    <input type="text" id="client-search" x-model="query" autocomplete="off" placeholder="Search {{ $clients->count() }} clients…"
                           role="combobox" aria-autocomplete="list" aria-controls="client-options" :aria-expanded="open"
                           class="{{ $inputClass }} pr-8"
                           @focus="open = true" @input="open = true; selected = null; active = 0"
                           @keydown.arrow-down.prevent="open = true; active = Math.min(active + 1, matches.length - 1)"
                           @keydown.arrow-up.prevent="active = Math.max(active - 1, 0)"
                           @keydown.enter.prevent="if (open && matches[active]) { pick(matches[active]); }"
                           @keydown.escape="open = false">
                    <button type="button" x-show="selected !== null" @click="clear()" aria-label="Clear the client"
                            class="absolute right-2 top-1/2 -translate-y-1/2 mt-0.5 text-[var(--color-ink-soft)] hover:text-[var(--color-ink-strong)] cursor-pointer">
                        <i class="fa-solid fa-xmark text-xs"></i>
                    </button>
                    <ul id="client-options" role="listbox" x-show="open"
                        class="absolute z-20 mt-1 w-full max-h-64 overflow-y-auto rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] shadow-lg py-1">
                        <template x-for="(o, i) in matches" :key="o.id">
                            <li role="option" :aria-selected="o.id === selected" @click="pick(o)" @mouseenter="active = i"
                                class="px-3 py-1.5 cursor-pointer flex items-baseline justify-between gap-3"
                                :class="i === active ? 'bg-[var(--color-surface-alt)]' : ''">
                                <span x-text="o.label" class="text-[var(--color-ink-strong)]"></span>
                                <span x-text="o.detail || ''" class="text-xs text-[var(--color-ink-soft)] truncate"></span>
                            </li>
                        </template>
                        <li x-show="matches.length === 0" class="px-3 py-2 text-xs text-[var(--color-ink-soft)]">No client matches. Leave it empty to add the site unlinked.</li>
                    </ul>
                    <input type="hidden" name="client_id" :value="selected ?? ''">
                </div>
                <noscript>
                    <select name="client_id" class="{{ $inputClass }}">
                        <option value="">Not linked</option>
                        @foreach ($clients as $c)
                            <option value="{{ $c['id'] }}" @selected((string) old('client_id') === (string) $c['id'])>{{ $c['label'] }}{{ $c['detail'] ? ' ('.$c['detail'].')' : '' }}</option>
                        @endforeach
                    </select>
                </noscript>
                <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Links the site to a client record, so its organisation name shows on the Clients list.</span>
            </div>
        @endif
    </x-card>

    <x-card title="Google data" icon="fa-magnifying-glass">
        <label class="block text-sm mb-4" data-gsc-field="{{ $connection === null ? 'no_connection' : ($connection->isRevoked() ? 'revoked' : 'ready') }}">
            <span class="font-medium text-[var(--color-ink-strong)]">Search Console property</span>
            @if ($connection === null || $connection->isRevoked())
                {{-- No list to choose from without the connection: say so here, not with an empty select. --}}
                <select disabled class="{{ $inputClass }} font-data opacity-60 cursor-not-allowed">
                    <option>{{ $connection === null ? 'Connect Google first' : 'Reconnect Google first' }}</option>
                </select>
                <span class="block text-xs text-[var(--color-ink-muted)] mt-1">
                    {{ $connection === null ? 'Connect Google first' : 'The Google connection was revoked; reconnect it first' }}; you can pick the property later on the Profile tab.
                    @if (auth()->user()?->isAdmin())
                        <a href="{{ route('seo.settings') }}#google" class="text-[var(--color-primary-600)] hover:underline">Open SEO → Settings</a>
                    @endif
                </span>
            @else
                <select name="gsc_site_url" class="{{ $inputClass }} font-data">
                    <option value="">Automatic: match the domain</option>
                    @foreach ($properties as $p)
                        <option value="{{ $p->property }}" @selected(old('gsc_site_url') === $p->property)>{{ $p->property }} ({{ $p->permission_level ?? 'unknown access' }})</option>
                    @endforeach
                </select>
                <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Automatic picks the property the connected Google account can see for this domain. If it can't see one, share the property with that account, then choose it on the client's profile.</span>
            @endif
        </label>

        <label class="block text-sm mb-4">
            <span class="font-medium text-[var(--color-ink-strong)]">GA4 property ID <span class="font-normal text-[var(--color-ink-soft)]">(optional)</span></span>
            <input type="text" name="ga4_property_id" value="{{ old('ga4_property_id') }}" placeholder="123456789" maxlength="2048" class="{{ $inputClass }} font-data">
            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">The number from GA4 Admin → Property details. Pasting <span class="font-data">properties/123456789</span> or the address of any page in that GA4 property works too. Leave blank to track search data only.</span>
        </label>

        <label class="block text-sm mb-4">
            <span class="font-medium text-[var(--color-ink-strong)]">Brand terms <span class="font-normal text-[var(--color-ink-soft)]">(optional)</span></span>
            <input type="text" name="brand_terms" maxlength="2048" x-model="brand" placeholder="acme plumbing, acme" class="{{ $inputClass }}">
            <span x-cloak x-show="suggestion && suggestion !== brand" class="block text-xs mt-1" data-brand-suggestion>
                Suggested from the domain: <span class="font-data text-[var(--color-ink-strong)]" x-text="suggestion"></span>
                <button type="button" class="ml-1 text-[var(--color-primary-600)] hover:underline cursor-pointer" @click="brand = suggestion">Use this</button>
            </span>
            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Comma separated. Searches containing these count as branded, so reports can show non-brand growth on its own.</span>
        </label>

        <label class="flex items-center gap-2 text-sm">
            <input type="hidden" name="compare_yoy" value="0">
            <input type="checkbox" name="compare_yoy" value="1" @checked(old('compare_yoy'))>
            <span>Compare with the same month last year instead of the month before (for seasonal businesses)</span>
        </label>
    </x-card>

    <x-card title="Keyword research" icon="fa-key">
        @include('seo::clients._market', ['profile' => null, 'inputClass' => $inputClass])
    </x-card>

    <div class="flex items-center gap-3">
        <button type="submit" class="btn-primary text-sm"><i class="fa-solid fa-plus"></i> Add client</button>
        <a href="{{ route('seo.clients.index') }}" class="text-sm text-[var(--color-ink-muted)] hover:underline">Cancel</a>
    </div>
</form>

@if ($bulkResults)
    <section class="card max-w-3xl mt-8" data-bulk-results>
        <div class="px-5 py-4 border-b border-[var(--color-border-light)]">
            <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)]"><i class="fa-solid fa-list-check text-[var(--color-ink-soft)] mr-2"></i>What happened to each line</h2>
        </div>
        <ul class="divide-y divide-[var(--color-border-light)] text-sm">
            @foreach ($bulkResults as $r)
                @php
                    [$pill, $word] = match ($r['outcome']) {
                        'added' => ['status-green', 'Added'],
                        'exists' => ['status-unknown', 'Already a client'],
                        default => ['status-red', 'Not added'],
                    };
                @endphp
                <li class="px-5 py-2.5 flex flex-wrap items-baseline gap-x-3 gap-y-1" data-bulk-line="{{ $r['line'] }}" data-outcome="{{ $r['outcome'] }}">
                    <span class="text-xs text-[var(--color-ink-soft)] w-10">Line {{ $r['line'] }}</span>
                    <span class="status-pill {{ $pill }} text-[10px] whitespace-nowrap">{{ $word }}</span>
                    @if ($r['site_id'])
                        <a href="{{ route('seo.sites.profile', $r['site_id']) }}" class="font-data text-[var(--color-primary-600)] hover:underline">{{ $r['domain'] }}</a>
                    @else
                        <span class="font-data break-all">{{ $r['input'] }}</span>
                    @endif
                    <span class="text-xs text-[var(--color-ink-muted)] basis-full sm:basis-auto sm:flex-1">{{ $r['message'] }}</span>
                </li>
            @endforeach
        </ul>
    </section>
@endif

<details class="card max-w-3xl mt-8 p-5" data-bulk-add @if ($errors->has('lines') || $bulkResults) open @endif>
    <summary class="cursor-pointer select-none">
        <span class="font-display text-lg font-semibold text-[var(--color-ink-strong)]"><i class="fa-solid fa-layer-group text-[var(--color-ink-soft)] text-sm mr-2"></i>Add several at once</span>
        <span class="block text-xs text-[var(--color-ink-muted)] mt-0.5">Paste one client per line. Free: nothing here spends anything.</span>
    </summary>
    <form method="POST" action="{{ route('seo.clients.bulk') }}" class="mt-4">
        @csrf
        <label class="block text-sm">
            <span class="font-medium text-[var(--color-ink-strong)]">One client per line: <span class="font-data font-normal">domain, GA4 ID, brand terms</span></span>
            <textarea name="lines" rows="6" required maxlength="20000" spellcheck="false"
                      placeholder="example.com, 123456789, acme plumbing, acme&#10;example.org&#10;example.net, , example"
                      class="{{ $inputClass }} font-data text-xs">{{ old('lines') }}</textarea>
            <span class="block text-xs text-[var(--color-ink-soft)] mt-1">
                Only the domain is needed. Leave the GA4 ID empty to skip it (<span class="font-data">example.net, , example</span>). Everything after the second comma is brand terms.
                Each line is checked the same way as the form above, the Search Console property is matched automatically, and the keyword market is United States, English: change any of it on the client's profile. Up to {{ \Modules\Seo\Http\Controllers\SeoClientsController::BULK_LIMIT }} lines.
            </span>
        </label>
        <button type="submit" class="btn-primary text-sm mt-4"><i class="fa-solid fa-plus"></i> Add these clients</button>
    </form>
</details>
@endsection
