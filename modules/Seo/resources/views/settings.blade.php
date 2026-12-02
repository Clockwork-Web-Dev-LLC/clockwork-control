@extends('layouts.app')

@section('title', 'SEO settings · Clockwork')

@section('content')
<x-page-header title="SEO" subtitle="Search Console and GA4 sync for SEO clients." />

@include('seo::_nav')
@include('seo::_flash')

@php
    $sections = [
        'google' => ['Google', 'fa-plug'],
        'sync' => ['Sync', 'fa-sliders'],
        'dataforseo' => ['DataForSEO & spending', 'fa-coins'],
        'rank-tracking' => ['Rank tracking', 'fa-ranking-star'],
        'site-audit' => ['Site audit', 'fa-spider'],
        'ai-visibility' => ['AI visibility', 'fa-robot'],
    ];
    $problem = $connectionState['problem'];
    $integrationsUrl = route('settings.integrations.index');
@endphp

{{-- In-page nav. Each section below is its own form and saves on its own. --}}
<nav class="sticky top-16 z-30 -mx-1 mb-6 px-1 py-2 bg-[var(--color-surface)]/95 backdrop-blur border-b border-[var(--color-border-light)] flex gap-2 overflow-x-auto"
     aria-label="Settings sections" data-settings-nav>
    @foreach ($sections as $id => [$label, $icon])
        <a href="#{{ $id }}" class="btn-pill-nav text-xs whitespace-nowrap shrink-0">
            <i class="fa-solid {{ $icon }} text-[10px]"></i> {{ $label }}
        </a>
    @endforeach
</nav>

<div class="max-w-4xl space-y-6">
    <x-card id="google" class="scroll-mt-32" title="Google connection" icon="fa-plug"
        subtitle="One read-only connection for the whole agency. Connect once as a shared agency Google account{{ $loginHint ? ' ('.$loginHint.')' : '' }}: whatever that account sees in Search Console and GA4 is what Control can sync.">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mb-4" data-connection-state="{{ $connectionState['state'] }}">
            <span class="status-pill {{ $connectionState['pill'] }} text-xs">{{ $connectionState['label'] }}</span>
            @if ($connectionState['state'] === 'not_connected')
                <span class="text-xs text-[var(--color-ink-muted)]">Nothing syncs until an admin connects Google.</span>
            @elseif ($connectionState['state'] === 'revoked')
                <span class="text-xs text-[var(--color-ink-muted)]">The nightly sync is stopped. Reconnect below.</span>
            @elseif ($connectionState['state'] === 'error' && $connection)
                <span class="text-xs text-[var(--color-ink-muted)]">Connected as {{ $connection->account_email ?? 'an unknown account' }}, but the last call to Google failed.</span>
            @endif
        </div>

        @if ($problem)
            <div class="mb-5 p-4 rounded-xl bg-red-500/10 border border-red-500/20 text-sm" role="alert" data-connection-problem="{{ $problem['code'] }}">
                <p class="font-semibold text-red-700 dark:text-red-300">
                    <i class="fa-solid fa-circle-exclamation mr-1"></i>
                    {{ $problem['title'] }}
                    <span class="font-data font-normal text-xs opacity-80">({{ $problem['code'] }})</span>
                </p>
                <p class="mt-1 text-[var(--color-ink)]"><span class="font-medium">What to do:</span> {{ $problem['fix'] }}</p>
                @if ($problem['code'] === 'api_not_enabled')
                    <p class="mt-2 text-xs">
                        @foreach ($apis as $name => $url)
                            <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="text-[var(--color-primary-600)] hover:underline mr-3">Enable the {{ $name }} <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i></a>
                        @endforeach
                    </p>
                @endif
                @if ($problem['detail'])
                    <p class="mt-2 text-xs text-[var(--color-ink-muted)] break-words">Google said: <span class="font-data">{{ $problem['detail'] }}</span></p>
                @endif
                @if ($problem['at'])
                    <p class="mt-1 text-xs text-[var(--color-ink-soft)]">{{ \Illuminate\Support\Carbon::parse($problem['at'])->diffForHumans() }}</p>
                @endif
            </div>
        @endif

        @if ($connection)
            <dl class="grid grid-cols-1 sm:grid-cols-[12rem_1fr] gap-x-4 gap-y-2 text-sm mb-5">
                <dt class="text-[var(--color-ink-muted)]">Account</dt>
                <dd class="font-data break-all">{{ $connection->account_email ?? 'unknown' }}</dd>

                <dt class="text-[var(--color-ink-muted)]">Permissions</dt>
                <dd class="text-xs">
                    @foreach ($connection->scopes ?? [] as $scope)
                        <span class="inline-block font-data mr-2">{{ \Illuminate\Support\Str::after($scope, 'auth/') }}</span>
                    @endforeach
                </dd>

                <dt class="text-[var(--color-ink-muted)]">Last token refresh</dt>
                <dd>{{ $connection->last_refreshed_at?->diffForHumans() ?? 'never' }}</dd>

                <dt class="text-[var(--color-ink-muted)]">Search Console properties</dt>
                <dd>{{ $gscPropertyCount }} visible · {{ $profileCount }} {{ \Illuminate\Support\Str::plural('site', $profileCount) }} set up</dd>
            </dl>
        @endif

        <div class="flex flex-wrap gap-2">
            @if ($isConfigured)
                <a href="{{ route('seo.google.connect') }}" class="btn-primary text-sm px-4 py-2">
                    <i class="fa-brands fa-google mr-1"></i>
                    {{ $connection ? 'Reconnect' : 'Connect Google' }}
                </a>
            @endif
            @if ($connection)
                <form method="POST" action="{{ route('seo.google.test') }}">
                    @csrf
                    <button type="submit" class="btn-pill-nav text-sm">Test connection</button>
                </form>
                <form method="POST" action="{{ route('seo.google.disconnect') }}"
                      onsubmit="return confirm('Disconnect Google? The nightly sync stops; stored search data is kept.')">
                    @csrf
                    <button type="submit" class="btn-pill-nav text-sm text-[var(--color-status-red)]">Disconnect</button>
                </form>
            @endif
        </div>
        @if ($connection)
            <p class="text-xs text-[var(--color-ink-soft)] mt-3">
                Reconnect only when needed: Google keeps at most 100 refresh tokens per account and client, and silently drops the oldest.
            </p>
        @endif

        {{-- What Google needs on its side, as three things to tick off. --}}
        <div class="mt-6 pt-5 border-t border-[var(--color-border-light)]" data-oauth-checklist>
            <h3 class="text-xs uppercase tracking-wider font-semibold text-[var(--color-ink-muted)] mb-3">Google Cloud checklist</h3>
            <ol class="space-y-4 text-sm">
                <li class="flex gap-3" data-oauth-client="{{ $clientSource }}">
                    <span class="mt-0.5 w-5 text-center shrink-0">
                        @if ($clientSource === 'unset')
                            <i class="fa-solid fa-circle-xmark text-[var(--color-status-red)]" aria-label="Missing"></i>
                        @else
                            <i class="fa-solid fa-circle-check text-[var(--color-status-green)]" aria-label="Done"></i>
                        @endif
                    </span>
                    <div class="min-w-0">
                        <p class="font-medium text-[var(--color-ink-strong)]">OAuth client</p>
                        <p class="text-xs text-[var(--color-ink-muted)] mt-0.5">
                            @if ($clientSource === 'seo')
                                Using the <strong>SEO client</strong> saved on <a href="{{ $integrationsUrl }}" class="text-[var(--color-primary-600)] hover:underline">Settings → Integrations</a>.
                            @elseif ($clientSource === 'login')
                                Using the <strong>Google sign-in client</strong>, because no separate SEO client is saved. That works if the redirect URI below is added to that client too. To keep the two apart, add an SEO client on <a href="{{ $integrationsUrl }}" class="text-[var(--color-primary-600)] hover:underline">Settings → Integrations</a>.
                            @else
                                <span class="text-[var(--color-status-red)]">No client is set.</span> Create an OAuth client (Web application) in Google Cloud, then enter its ID and secret under SEO on <a href="{{ $integrationsUrl }}" class="text-[var(--color-primary-600)] hover:underline">Settings → Integrations</a>.
                            @endif
                        </p>
                    </div>
                </li>
                <li class="flex gap-3">
                    <span class="mt-0.5 w-5 text-center shrink-0 text-sm font-semibold text-[var(--color-ink-muted)]">2</span>
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-[var(--color-ink-strong)]">Redirect URI to add to that client</p>
                        <div class="mt-1 flex flex-wrap items-center gap-2">
                            <code class="font-data text-xs break-all select-all px-2 py-1 rounded bg-[var(--color-surface-alt)] border border-[var(--color-border-light)]" data-redirect-uri>{{ $redirectUri }}</code>
                            <button type="button" class="btn-pill-nav text-xs" data-copy-redirect-uri
                                    onclick="navigator.clipboard.writeText(@js($redirectUri)).then(() => { this.querySelector('span').textContent = 'Copied'; setTimeout(() => this.querySelector('span').textContent = 'Copy', 2000); })">
                                <i class="fa-regular fa-copy"></i> <span>Copy</span>
                            </button>
                        </div>
                        <p class="text-xs text-[var(--color-ink-muted)] mt-1">Google Cloud → Credentials → the client → Authorized redirect URIs. It must match exactly.</p>
                    </div>
                </li>
                <li class="flex gap-3">
                    <span class="mt-0.5 w-5 text-center shrink-0 text-sm font-semibold text-[var(--color-ink-muted)]">3</span>
                    <div class="min-w-0">
                        <p class="font-medium text-[var(--color-ink-strong)]">Two APIs enabled in the same Google Cloud project</p>
                        <ul class="mt-1 text-xs space-y-0.5">
                            @foreach ($apis as $name => $url)
                                <li><a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="text-[var(--color-primary-600)] hover:underline">{{ $name }} <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i></a></li>
                            @endforeach
                        </ul>
                        <p class="text-xs text-[var(--color-ink-muted)] mt-1">Control can't see whether they are on until it calls them: press Test connection after connecting.</p>
                    </div>
                </li>
            </ol>
        </div>
    </x-card>

    <x-card id="sync" class="scroll-mt-32" title="Sync settings" icon="fa-sliders">
        <form method="POST" action="{{ route('seo.settings.update') }}" class="space-y-4">
            @csrf
            <label class="block text-sm">
                <span class="font-medium text-[var(--color-ink-strong)]">Google account to connect</span>
                <input type="email" name="login_hint" value="{{ old('login_hint', $loginHint) }}" placeholder="seo@your-agency.com"
                       class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full max-w-sm font-data">
                <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Optional. Pre-fills Google's sign-in and limits it to this account's Workspace domain, so nobody connects a personal account by mistake. Use a shared account that already has access to your clients' properties.</span>
            </label>

            <label class="block text-sm">
                <span class="font-medium text-[var(--color-ink-strong)]">Days after month end before numbers are final</span>
                <input type="number" name="final_after_days" min="2" max="15" value="{{ old('final_after_days', $finalAfterDays) }}" required
                       class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-24 font-data">
                <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Search Console keeps filling in late data for about two days. Until then a month is shown as provisional.</span>
            </label>

            <label class="block text-sm">
                <span class="font-medium text-[var(--color-ink-strong)]">AI referrer pattern (GA4 session source)</span>
                <textarea name="ai_referrer_regex" rows="3"
                          class="mt-1 text-xs px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full font-data">{{ old('ai_referrer_regex', $aiReferrerRegex) }}</textarea>
                <span class="block text-xs text-[var(--color-ink-soft)] mt-1">Counts AI assistant visits before GA4's AI Assistant channel existed (2026-05-13). Leave empty for the default.</span>
            </label>

            <button type="submit" class="btn-primary text-sm px-4 py-2">Save</button>
        </form>
    </x-card>

    <x-card id="dataforseo" class="scroll-mt-32" title="DataForSEO &amp; spending" icon="fa-coins"
        subtitle="The paid data source for keyword metrics, rank tracking, site audits, backlinks, local and AI visibility. You pay per call; these caps stop spending before it runs away.">
        <div class="flex items-center justify-between gap-3 flex-wrap mb-4" data-dataforseo-state="{{ $dataForSeo['configured'] ? 'configured' : 'missing' }}">
            <p class="text-sm text-[var(--color-ink)]">
                @if ($dataForSeo['configured'])
                    <span class="status-pill status-green text-[10px] mr-1">Login saved</span>
                    Use Test to check it works and see the balance.
                @else
                    <span class="status-pill status-unknown text-[10px] mr-1">Not set up</span>
                    Add the API login and password under <strong>SEO</strong> on
                    <a href="{{ route('settings.integrations.index') }}" class="text-[var(--color-primary-600)] hover:underline">Settings → Integrations</a>.
                    They are the API ones from DataForSEO's API Access page, not the account sign-in.
                @endif
            </p>
            <form method="POST" action="{{ route('seo.dataforseo.test') }}">
                @csrf
                <button type="submit" class="btn-pill-nav text-sm" @disabled(! $dataForSeo['configured'])>
                    <i class="fa-solid fa-plug-circle-check mr-1.5"></i> Test
                </button>
            </form>
        </div>

        @if ($dataForSeo['sandbox'])
            <p class="text-sm mb-4 p-3 rounded status-yellow">
                <i class="fa-solid fa-flask mr-1"></i>
                Sandbox mode is on. Calls go to DataForSEO's free sandbox, cost nothing, and return sample data, not real data. Turn it off in Control's settings file (CLOCKWORK_SEO_DATAFORSEO_SANDBOX) before relying on any number.
            </p>
        @endif

        @if (! $dataForSeo['configured'])
            <p class="text-sm text-[var(--color-ink-muted)]" data-dataforseo-collapsed>
                Set up DataForSEO to use spending caps, rank tracking, site audits and AI visibility. Nothing here can spend anything until a login is saved.
            </p>
            <details class="mt-3 text-sm">
                <summary class="cursor-pointer text-xs text-[var(--color-primary-600)] hover:underline">Show the spending caps anyway</summary>
                <div class="mt-4">
        @endif
        <form method="POST" action="{{ route('seo.dataforseo.budget') }}">
            @csrf
            @method('PUT')
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-wide text-[var(--color-ink-muted)]">
                        <tr>
                            <th class="py-2 pr-4 font-semibold">Used for</th>
                            <th class="py-2 pr-4 font-semibold text-right">Spent this month</th>
                            <th class="py-2 font-semibold text-right">Monthly cap ($)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--color-border-light)]">
                        @foreach ($dataForSeo['features'] as $row)
                            <tr data-dataforseo-feature="{{ $row['feature'] }}">
                                <td class="py-2 pr-4 text-[var(--color-ink-strong)]">
                                    <label for="cap-{{ $row['feature'] }}">{{ $row['label'] }}</label>
                                </td>
                                <td class="py-2 pr-4 text-right font-data {{ $row['cap'] > 0 && $row['spent'] >= $row['cap'] * 0.8 ? 'text-[var(--color-status-red)]' : 'text-[var(--color-ink)]' }}">
                                    ${{ number_format($row['spent'], 2) }}
                                </td>
                                <td class="py-2 text-right">
                                    <input type="number" step="0.01" min="0" max="5000" id="cap-{{ $row['feature'] }}" name="caps[{{ $row['feature'] }}]"
                                           value="{{ old('caps.'.$row['feature'], number_format($row['cap'], 2, '.', '')) }}"
                                           class="text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-28 text-right font-data">
                                </td>
                            </tr>
                        @endforeach
                        <tr>
                            <td class="py-2 pr-4 font-semibold text-[var(--color-ink-strong)]"><label for="total_cap">Everything together</label></td>
                            <td class="py-2 pr-4 text-right font-data font-semibold text-[var(--color-ink-strong)]">${{ number_format($dataForSeo['spent'], 2) }}</td>
                            <td class="py-2 text-right">
                                <input type="number" step="0.01" min="0" max="5000" id="total_cap" name="total_cap"
                                       value="{{ old('total_cap', number_format($dataForSeo['totalCap'], 2, '.', '')) }}"
                                       class="text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-28 text-right font-data">
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <label class="block text-sm mt-4">
                <span class="font-medium text-[var(--color-ink-strong)]">Monthly allowance per person ($)</span>
                <input type="number" step="0.01" min="0" max="5000" name="person_allowance"
                       value="{{ old('person_allowance', number_format($dataForSeo['personAllowance'], 2, '.', '')) }}"
                       class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-28 font-data">
                <span class="block text-xs text-[var(--color-ink-soft)] mt-1">What someone who isn't an admin can spend on lookups they ask for, through Claude or in Control. Admins and scheduled jobs are held by the caps above only.</span>
            </label>

            <p class="text-xs text-[var(--color-ink-muted)] mt-3">
                "Spent" is what DataForSEO itself reported for each call, from Control's ledger. A call that would pass a cap is not made. When a scheduled job hits its cap it stops and reports the failure, so a cap that is too low for rank tracking leaves gaps in the history: raise it here if that happens.
            </p>

            <button type="submit" class="btn-primary text-sm px-4 py-2 mt-4">Save caps</button>
        </form>
        @if (! $dataForSeo['configured'])
                </div>
            </details>
        @endif
    </x-card>

    @if (! $dataForSeo['configured'])
        {{-- Three sections that only matter once DataForSEO is connected:
             one line each instead of forms for a service that isn't there. --}}
        <details class="card p-5" data-dataforseo-sections="collapsed">
            <summary class="cursor-pointer text-sm text-[var(--color-ink-muted)]">
                <span class="font-medium text-[var(--color-ink-strong)]">Rank tracking, site audit and AI visibility</span>
                need DataForSEO. Set it up above to use these; open to see their settings.
            </summary>
            <div class="mt-5 space-y-6">
    @endif

    <x-card id="rank-tracking" class="scroll-mt-32" title="Rank tracking" icon="fa-ranking-star"
            subtitle="How often tracked keywords are checked on Google, and how far down the results each check looks.">
        <form method="POST" action="{{ route('seo.rank-tracking.update') }}" data-rank-tracking-settings>
            @csrf @method('PUT')
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-3">
                <label class="block text-sm">
                    <span class="font-medium text-[var(--color-ink-strong)]">How often</span>
                    <select name="frequency" class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full">
                        <option value="weekly" @selected(old('frequency', $rankTracking['frequency']) === 'weekly')>Weekly</option>
                        <option value="daily" @selected(old('frequency', $rankTracking['frequency']) === 'daily')>Daily (about 7 times the cost)</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="font-medium text-[var(--color-ink-strong)]">How deep</span>
                    <select name="depth" class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full">
                        @foreach ($rankTracking['depths'] as $depth => $price)
                            <option value="{{ $depth }}" @selected((int) old('depth', $rankTracking['depth']) === $depth)>Top {{ $depth }} (${{ rtrim(rtrim(number_format($price, 5), '0'), '.') }} a check)</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <p class="text-xs text-[var(--color-ink-muted)] mb-4">
                {{ $rankTracking['keywords'] }} tracked {{ Str::plural('keyword', $rankTracking['keywords']) }} across all clients: about ${{ number_format($rankTracking['estimate'], 2) }} a month at the current settings, held by the rank tracking cap above. A site ranking below the depth is recorded as "not in top N". Prices are DataForSEO's published ones and are not yet confirmed by a real call.
            </p>
            <button type="submit" class="btn-primary text-sm px-4 py-2">Save rank tracking</button>
        </form>
    </x-card>

    <x-card id="site-audit" class="scroll-mt-32" title="Site audit" icon="fa-spider"
            subtitle="How often every client's site is crawled for technical problems, and how much of it.">
        <form method="POST" action="{{ route('seo.site-audit.update') }}" data-site-audit-settings>
            @csrf @method('PUT')
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-3">
                <label class="block text-sm">
                    <span class="font-medium text-[var(--color-ink-strong)]">How often</span>
                    <select name="frequency" class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full">
                        @foreach (['monthly' => 'Monthly', 'weekly' => 'Weekly', 'off' => 'Off (only when someone presses Crawl now)'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('frequency', $siteAudit['frequency']) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="font-medium text-[var(--color-ink-strong)]">Pages per crawl, at most</span>
                    <select name="max_pages" class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full">
                        @foreach ($siteAudit['caps'] as $cap => $price)
                            <option value="{{ $cap }}" @selected((int) old('max_pages', $siteAudit['max_pages']) === $cap)>{{ number_format($cap) }} pages (up to ${{ number_format($price, 2) }} a crawl)</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <label class="flex items-start gap-2 text-sm mb-3">
                <input type="hidden" name="javascript" value="0">
                <input type="checkbox" name="javascript" value="1" class="mt-1" @checked(old('javascript', $siteAudit['javascript']))>
                <span>Run each page's JavaScript before checking it <span class="block text-xs text-[var(--color-ink-soft)]">Ten times the price. Only needed for sites whose content or links appear after scripts run.</span></span>
            </label>
            <p class="text-xs text-[var(--color-ink-muted)] mb-4">
                The page cap is also the most a crawl can cost. A site with more pages than the cap is only partly checked, and the audit says so. Spending is held by the site audit cap above. Prices are DataForSEO's published ones and are not yet confirmed by a real crawl.
            </p>
            <button type="submit" class="btn-primary text-sm px-4 py-2">Save site audit</button>
        </form>
    </x-card>

    <x-card id="ai-visibility" class="scroll-mt-32" title="AI visibility" icon="fa-robot"
            subtitle="How often each client's prompts are asked, and of which AI assistants.">
        <form method="POST" action="{{ route('seo.ai-visibility.update') }}" data-ai-visibility-settings>
            @csrf @method('PUT')
            <label class="block text-sm mb-3">
                <span class="font-medium text-[var(--color-ink-strong)]">How often</span>
                <select name="frequency" class="mt-1 text-sm px-3 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded w-full sm:w-64">
                    @foreach (['weekly' => 'Weekly', 'daily' => 'Daily (about 7 times the cost)', 'off' => 'Off'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('frequency', $aiVisibility['frequency']) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="text-sm mb-3">
                <span class="font-medium text-[var(--color-ink-strong)]">Ask</span>
                <div class="flex flex-wrap gap-4 mt-1">
                    @foreach ($aiVisibility['engines'] as $key => $engine)
                        <label class="flex items-center gap-2"><input type="checkbox" name="engines[]" value="{{ $key }}" @checked(in_array($key, old('engines', $aiVisibility['active']), true))> {{ $engine['label'] }} <span class="text-xs text-[var(--color-ink-soft)]">(${{ rtrim(rtrim(number_format($engine['price'], 4), '0'), '.') }} a prompt)</span></label>
                    @endforeach
                </div>
            </div>
            <p class="text-xs text-[var(--color-ink-muted)] mb-4">
                {{ $aiVisibility['prompts'] }} tracked {{ Str::plural('prompt', $aiVisibility['prompts']) }} across all clients: about ${{ number_format($aiVisibility['estimate'], 2) }} a month at the current settings, held by the AI visibility cap above. Answers are those a logged-out person in each client's country would get. Prices are DataForSEO's published ones and are not yet confirmed by a real call.
            </p>
            <button type="submit" class="btn-primary text-sm px-4 py-2">Save AI visibility</button>
        </form>
    </x-card>
    @if (! $dataForSeo['configured'])
            </div>
        </details>
    @endif
</div>
@endsection
