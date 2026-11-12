@extends('layouts.app')

@section('title', 'Monitoring settings · Clockwork')

@section('content')
    <x-page-header title="Monitoring"
        subtitle="Global settings applied to every monitored site. Disable monitoring on individual sites from the per-site Settings tab." />

    @include('monitoring._tabs')

    @if (session('status'))
        <div class="card p-4 mb-6 flex items-start gap-2 border-l-4 border-[var(--color-status-green)]">
            <i class="fa-solid fa-circle-check text-[var(--color-status-green)] mt-0.5"></i>
            <span class="text-sm text-[var(--color-ink-strong)]">{{ session('status') }}</span>
        </div>
    @endif

    <form method="POST" action="{{ route('monitoring.settings.update') }}" class="card p-6 max-w-3xl mb-6">
        <fieldset @disabled(! auth()->user()?->isAdmin()) data-admin-readonly class="contents">
        @csrf
        @method('PATCH')

        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)] mb-4">General</h2>

        {{-- Probe interval --}}
        <div class="mb-6">
            <label class="block text-sm font-medium text-[var(--color-ink-strong)] mb-2">Monitoring interval</label>
            @php $intervals = [1, 5, 10, 15]; @endphp
            <div class="flex flex-wrap gap-2">
                @foreach ($intervals as $opt)
                    <label class="cursor-pointer">
                        <input type="radio" name="interval_minutes" value="{{ $opt }}" class="peer sr-only" {{ $intervalMin === $opt ? 'checked' : '' }}>
                        <span class="inline-block px-4 py-2 rounded-md border text-sm font-medium font-data
                                     border-[var(--color-border)] text-[var(--color-ink-muted)]
                                     peer-checked:border-[var(--color-primary-600)] peer-checked:bg-[var(--color-primary-600)] peer-checked:text-white">
                            {{ $opt === 1 ? 'Every minute' : "Every {$opt} minutes" }}
                        </span>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-[var(--color-ink-muted)] mt-2">
                How often Clockwork probes each site. <strong>Changes apply on the next scheduler restart</strong>
                (<code class="font-data">php artisan schedule:work</code>). Default: every 5 minutes.
            </p>
        </div>

        {{-- Failure threshold --}}
        <div class="mb-6">
            <label class="block text-sm font-medium text-[var(--color-ink-strong)] mb-2">Failure threshold before alerting</label>
            @php $thresholds = [1, 2, 3, 4, 5, 6]; @endphp
            <div class="flex flex-wrap gap-2">
                @foreach ($thresholds as $opt)
                    <label class="cursor-pointer">
                        <input type="radio" name="failure_threshold" value="{{ $opt }}" class="peer sr-only" {{ $failureThreshold === $opt ? 'checked' : '' }}>
                        <span class="inline-block px-4 py-2 rounded-md border text-sm font-medium font-data
                                     border-[var(--color-border)] text-[var(--color-ink-muted)]
                                     peer-checked:border-[var(--color-primary-600)] peer-checked:bg-[var(--color-primary-600)] peer-checked:text-white">
                            {{ $opt }} failure{{ $opt === 1 ? '' : 's' }}
                        </span>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-[var(--color-ink-muted)] mt-2">
                A site has to fail this many probes in a row before transitioning to "down" and firing a Mattermost
                alert. At a 5-minute interval, 2 failures ≈ 10 minutes of real downtime. Lower = more sensitive
                (but more false alerts on transient blips); higher = fewer alerts. Recovery is always instant on
                the first successful probe. Default: 2.
            </p>
        </div>

        {{-- Probe-blocked notice --}}
        <div class="mb-6">
            <label for="probe_blocked_alert_hours" class="block text-sm font-medium text-[var(--color-ink-strong)] mb-2">Notify when a site blocks the probe for</label>
            <div class="flex items-center gap-2">
                <input type="number" id="probe_blocked_alert_hours" name="probe_blocked_alert_hours" min="1" max="168" step="1"
                       value="{{ old('probe_blocked_alert_hours', $probeBlockedAlertHours ?? 6) }}"
                       class="w-24 rounded-md border border-[var(--color-border)] bg-[var(--color-surface)] text-sm font-data text-[var(--color-ink-strong)] px-3 py-2 focus:outline-none focus:ring-2 focus:ring-[var(--color-primary-600)]">
                <span class="text-sm text-[var(--color-ink-muted)]">hours</span>
            </div>
            @error('probe_blocked_alert_hours')
                <p class="text-xs text-[var(--color-status-red)] mt-2">{{ $message }}</p>
            @enderror
            <p class="text-xs text-[var(--color-ink-muted)] mt-2">
                A site that answers the probe with HTTP 429 (Too Many Requests) is rate-limiting the monitor, not down.
                It shows as "blocked", never counts as downtime, and never fires a down alert. If it keeps blocking
                for this many hours in a row, one chat notice is sent so someone can allowlist the monitor or check
                whether real visitors are being throttled too. Default: 6.
            </p>
        </div>

        {{-- Domain ignore list --}}
        <div class="mb-6">
            <label for="ignored_domains" class="block text-sm font-medium text-[var(--color-ink-strong)] mb-2">Ignored domains</label>
            <textarea id="ignored_domains" name="ignored_domains" rows="4"
                      class="w-full rounded-md border border-[var(--color-border)] bg-[var(--color-surface)] text-sm font-data text-[var(--color-ink-strong)] px-3 py-2 focus:outline-none focus:ring-2 focus:ring-[var(--color-primary-600)]"
                      placeholder="*.mystagingwebsite.com&#10;*.builtlikeclockwork.com&#10;staging.example.com">{{ old('ignored_domains', implode("\n", $ignoredPatterns)) }}</textarea>
            @error('ignored_domains')
                <p class="text-xs text-[var(--color-status-red)] mt-2">{{ $message }}</p>
            @enderror
            <p class="text-xs text-[var(--color-ink-muted)] mt-2">
                One pattern per line. <code class="font-data">*</code> matches anything, so
                <code class="font-data">*.mystagingwebsite.com</code> covers every staging clone at once.
                Matching sites are skipped by the probe runner — no checks, no alerts — and hidden from the
                monitoring board and the Issues down list. They stay fully managed everywhere else
                (updates, scans, backups). Takes effect on the next probe.
            </p>
            @if ($ignoredMatchedSites->isNotEmpty())
                <div class="mt-3 rounded-md border border-[var(--color-border-light)] bg-[var(--color-surface-alt)] p-3">
                    <p class="text-xs font-medium text-[var(--color-ink-strong)] mb-2">
                        Currently ignoring {{ $ignoredMatchedSites->count() }} {{ Str::plural('site', $ignoredMatchedSites->count()) }}:
                    </p>
                    <ul class="space-y-1">
                        @foreach ($ignoredMatchedSites as $site)
                            <li>
                                <a href="{{ route('sites.show', $site) }}" class="text-xs text-[var(--color-primary-600)] hover:underline font-data">{{ $site->domain }}</a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        <div class="flex justify-end pt-2 border-t border-[var(--color-border-light)]">
            <button type="submit" class="px-4 py-2 rounded-md bg-[var(--color-primary-600)] text-white text-sm font-medium hover:bg-[var(--color-primary-700)]">
                Save settings
            </button>
        </div>
        </fieldset>
    </form>

    <div class="card p-6 max-w-3xl mb-6">
        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)] mb-2">Scheduler heartbeat</h2>
        <p class="text-sm text-[var(--color-ink-muted)] mb-3">
            crontab runs <code class="font-data">php artisan schedule:run</code> every minute. Each run writes a timestamp.
            If that timestamp is older than {{ $schedulerHeartbeat->thresholdMinutes }} minutes, this panel is no longer updating in the background.
        </p>
        <p class="text-sm text-[var(--color-ink-strong)] font-data">
            Last tick:
            @if ($schedulerHeartbeat->lastAt)
                {{ $schedulerHeartbeat->lastAt->format('M j, Y H:i:s') }}
                ({{ $schedulerHeartbeat->ageLabel() }})
            @else
                never
            @endif
        </p>
        <p class="text-xs text-[var(--color-ink-soft)] mt-2">
            <a href="{{ route('docs.show', 'runbooks/scheduler-stuck') }}" class="text-[var(--color-primary-600)] hover:underline">Scheduler stuck runbook</a>
        </p>
    </div>

    <div class="card p-6 max-w-3xl">
        <h2 class="font-display text-lg font-semibold text-[var(--color-ink-strong)] mb-2">Per-site overrides</h2>
        <p class="text-sm text-[var(--color-ink-muted)] mb-4">
            Sites with monitoring disabled. The probe runner skips these entirely — no checks, no alerts.
            Re-enable from each site's Settings tab.
        </p>
        @if ($disabledSites->isEmpty())
            <p class="text-sm text-[var(--color-ink-muted)]">All monitored sites are active. Nothing's been opted out.</p>
        @else
            <ul class="space-y-2">
                @foreach ($disabledSites as $site)
                    <li class="flex items-center justify-between gap-3 py-2 border-b border-[var(--color-border-light)] last:border-b-0">
                        <div>
                            <a href="{{ route('sites.show', [$site, 'settings']) }}" class="text-sm text-[var(--color-primary-600)] hover:underline font-data">{{ $site->domain }}</a>
                            <span class="text-xs text-[var(--color-ink-muted)] ml-2">{{ $site->server?->name }}</span>
                        </div>
                        <span class="text-xs text-[var(--color-ink-muted)]">Disabled</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection
