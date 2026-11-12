@extends('layouts.app')

@section('title', 'WordPress admins · Clockwork')

@section('content')
    @php $activeTab = 'admins'; @endphp

    @include('security._tabs', ['intro' => 'Every administrator-role WordPress user across Companion-installed sites. Flags default logins and, once you set an allowlist, unknown emails.'])

    @if (session('status'))
        <div class="mb-4 px-4 py-2 rounded-md bg-[var(--color-status-green)]/10 text-[var(--color-status-green)] text-sm">
            {{ session('status') }}
        </div>
    @endif

    <div class="card p-5 mb-6">
        <h2 class="font-display text-base font-semibold text-[var(--color-ink-strong)] mb-1">Approved emails</h2>
        <p class="text-xs text-[var(--color-ink-muted)] mb-3">
            Leave empty to only flag the default <code>admin</code> login. Once domains or emails are set, any other administrator email is flagged.
        </p>
        <form method="POST" action="{{ route('security.admins.allowlist') }}" class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <fieldset @disabled(! auth()->user()?->isAdmin()) data-admin-readonly class="contents">
            @csrf
            @method('PATCH')
            <label class="block text-xs">
                <span class="font-medium text-[var(--color-ink-strong)]">Approved email domains</span>
                <input type="text" name="approved_domains" value="{{ $approvedDomains }}"
                       placeholder="agency.com, ops.agency.com"
                       class="mt-1 w-full px-2 py-1.5 rounded border border-[var(--color-border)] text-xs bg-[var(--color-surface)]">
            </label>
            <label class="block text-xs">
                <span class="font-medium text-[var(--color-ink-strong)]">Approved emails</span>
                <input type="text" name="approved_emails" value="{{ $approvedEmails }}"
                       placeholder="owner@client.com"
                       class="mt-1 w-full px-2 py-1.5 rounded border border-[var(--color-border)] text-xs bg-[var(--color-surface)]">
            </label>
            <div class="md:col-span-2">
                <button type="submit" class="btn-pill-primary text-xs">Save allowlist</button>
                @unless ($allowlistConfigured)
                    <span class="ml-2 text-[11px] text-[var(--color-ink-muted)]">Allowlist empty — client owners are not flagged.</span>
                @endunless
            </div>
            </fieldset>
        </form>
    </div>

    <div class="mb-3 text-sm text-[var(--color-ink-muted)]">
        {{ number_format(count($rows)) }} administrators
        @if ($flaggedCount > 0)
            · <span class="text-amber-700 font-medium">{{ $flaggedCount }} flagged</span>
        @endif
    </div>

    <div class="card overflow-hidden">
        <div class="overflow-x-auto cw-sticky-actions">
            <table class="w-full text-sm min-w-[620px]" x-data="sortableTable()">
            <thead class="bg-[var(--color-surface-alt)] text-[var(--color-ink-muted)] text-xs uppercase tracking-wide">
                <tr>
                    <x-sort-th key="site" class="px-4 py-2">Site</x-sort-th>
                    <x-sort-th key="login" class="px-4 py-2">Login</x-sort-th>
                    <x-sort-th key="email" class="px-4 py-2">Email</x-sort-th>
                    <x-sort-th key="last_seen" class="px-4 py-2">Last seen</x-sort-th>
                    <x-sort-th key="flags" class="px-4 py-2">Flags</x-sort-th>
                    <th class="px-4 py-2"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--color-border-light)]">
                @forelse ($rows as $row)
                    @php
                        $lastSeenTs = '';
                        if (! empty($row['last_seen_at'])) {
                            try {
                                $lastSeenTs = \Illuminate\Support\Carbon::parse($row['last_seen_at'])->getTimestamp();
                            } catch (\Throwable) {
                                $lastSeenTs = '';
                            }
                        }
                        $flagSort = '';
                        if ($row['flagged']) {
                            $flagSort = in_array('unapproved_email', $row['flags'] ?? [])
                                ? '1_unapproved_email'
                                : '2_default_login';
                        } elseif ($row['ignored']) {
                            $flagSort = '3_acknowledged';
                        }
                    @endphp
                    <tr class="{{ $row['flagged'] ? 'bg-amber-500/5' : '' }}"
                        data-sort-site="{{ strtolower($row['domain'] ?? '') }}"
                        data-sort-login="{{ strtolower($row['login'] ?? '') }}"
                        data-sort-email="{{ strtolower($row['email'] ?? '') }}"
                        data-sort-last_seen="{{ $lastSeenTs }}"
                        data-sort-flags="{{ $flagSort }}">
                        <td class="px-4 py-2">
                            <a href="{{ route('sites.show', $row['site_id']) }}" class="block max-w-[14rem] xl:max-w-[18rem] truncate text-[var(--color-primary-600)] hover:underline" title="{{ $row['domain'] }}">{{ $row['domain'] }}</a>
                        </td>
                        <td class="px-4 py-2 font-data text-xs"><div class="max-w-[10rem] truncate" title="{{ $row['login'] }}">{{ $row['login'] ?: '—' }}</div></td>
                        <td class="px-4 py-2 text-xs"><div class="max-w-[14rem] xl:max-w-[16rem] truncate" title="{{ $row['email'] }}">{{ $row['email'] ?: '—' }}</div></td>
                        <td class="px-4 py-2 text-xs text-[var(--color-ink-muted)] whitespace-nowrap">{{ $row['last_seen_at'] ? \Illuminate\Support\Carbon::parse($row['last_seen_at'])->diffForHumans(['short' => true]) : '—' }}</td>
                        <td class="px-4 py-2 text-xs whitespace-nowrap">
                            @if ($row['ignored'])
                                <span class="status-pill status-unknown">Acknowledged</span>
                            @elseif ($row['flagged'])
                                @foreach ($row['flags'] as $flag)
                                    <span class="status-pill status-yellow">{{ $flag === 'default_login' ? 'default login' : 'unapproved email' }}</span>
                                @endforeach
                            @else
                                <span class="text-[var(--color-ink-muted)]">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right whitespace-nowrap">
                            @if ($row['ignored'])
                                @if (auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('security.admins.unignore', [$row['site_id'], $row['ignored_id']]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-xs text-[var(--color-ink-muted)] hover:underline">Restore</button>
                                </form>
                                @endif
                            @elseif ($row['flagged'])
                                @if (auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('security.admins.ignore', $row['site_id']) }}">
                                    @csrf
                                    <input type="hidden" name="subject" value="{{ $row['subject'] }}">
                                    <button type="submit" class="text-xs text-[var(--color-primary-600)] hover:underline">Acknowledge</button>
                                </form>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-8 text-center text-sm text-[var(--color-ink-muted)]">
                            No administrator snapshots yet. Refresh Companion on a site to populate this list.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </div>
@endsection
