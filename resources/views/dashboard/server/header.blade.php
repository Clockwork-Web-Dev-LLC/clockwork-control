@php
    use App\Models\Server;
    use App\Services\CloudProvider\CloudProviderRegistry;

    $statusMeta = [
        Server::STATUS_GREEN => ['label' => 'Healthy', 'class' => 'status-green'],
        Server::STATUS_YELLOW => ['label' => 'Watch', 'class' => 'status-yellow'],
        Server::STATUS_RED => ['label' => 'Alert', 'class' => 'status-red'],
        Server::STATUS_UNKNOWN => ['label' => 'Unknown', 'class' => 'status-unknown'],
    ];
    $meta = $statusMeta[$server->status] ?? $statusMeta[Server::STATUS_UNKNOWN];

    $tier = app(CloudProviderRegistry::class)->resolve($server->provider)->sizeTier($server->size_slug);
    $hasSpecs = $server->vcpus || $server->memory_mb || $server->disk_gb;

    // Which control panel actually owns this server's fleet inventory —
    // determines which "Refresh from X" action/label is correct. A server
    // can only ever be managed by one panel, so spinupwp_id (the field
    // clockwork:import-spinupwp itself sets and cross-references) takes
    // priority; GridPane-provisioned servers are identified by provider
    // instead, since GridPane has no separate server-level id column.
    //
    // Also requires the owning module still be enabled — a server's
    // provider/spinupwp_id can be leftover from before the integration was
    // turned off in Setup, and the button shouldn't resurrect it.
    $moduleState = app(\Modules\Core\ModuleStateResolver::class);
    $refreshPanel = match (true) {
        $server->spinupwp_id !== null && $moduleState->isEnabled('spinupwp') => 'spinupwp',
        $server->provider === Server::PROVIDER_GRIDPANE && $moduleState->isEnabled('gridpane') => 'gridpane',
        $server->turnkeywp_server_id !== null && $moduleState->isEnabled('turnkeywp') => 'turnkeywp',
        default => null,
    };
@endphp

<div class="mb-6">
    <a href="{{ route('dashboard') }}" class="inline-flex items-center gap-2 text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] mb-6">
        <i class="fa-solid fa-arrow-left"></i>
        All servers
    </a>

    @if (session('status'))
        <div class="card p-4 mb-6 status-green flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i>
            {{ session('status') }}
        </div>
    @endif
    @if (session('status_error'))
        <div class="card p-4 mb-6 status-red flex items-center gap-2">
            <i class="fa-solid fa-triangle-exclamation"></i>
            {{ session('status_error') }}
        </div>
    @endif

    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
        <div class="min-w-0">
            <h1 class="display-heading text-3xl text-[var(--color-ink-strong)] mb-1" title="{{ $server->name }}">{{ $server->display_name }}</h1>
            <div class="text-[var(--color-ink-muted)] font-data text-sm">
                {{ $server->hostname }}<span class="text-[var(--color-ink-soft)]">:{{ $server->ssh_port }}</span>
            </div>
            <div class="mt-2 flex items-center gap-1.5 flex-wrap">
                @forelse ($server->tags as $tag)
                    <a href="{{ route('dashboard', ['tag' => $tag->slug]) }}"
                       class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium border hover:opacity-80 transition-opacity"
                       style="border-color: {{ $tag->color }}; background: {{ $tag->color }}15; color: {{ $tag->color }};"
                       title="{{ $tag->description ?: 'Filter dashboard to ' . $tag->name }}">
                        <span class="inline-flex w-1.5 h-1.5 rounded-full" style="background: {{ $tag->color }}"></span>
                        {{ $tag->name }}
                    </a>
                @empty
                    <span class="text-xs text-[var(--color-ink-soft)] italic">No tags</span>
                @endforelse
                @if (auth()->user()?->isAdmin())
                <a href="{{ route('servers.credentials.edit', $server) }}#tags"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]"
                   title="Add or remove tags">
                    <i class="fa-solid fa-pen-to-square text-[10px]"></i>
                    {{ $server->tags->isEmpty() ? 'Add tag' : 'Edit' }}
                </a>
                @endif
                @if (auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('servers.destroy', $server) }}" class="inline-flex"
                      data-confirm="Permanently remove {{ $server->display_name }} from Clockwork?"
                      data-confirm-details="This cascade-deletes {{ $server->sites()->count() }} site(s) and all related server metrics and ban records. This cannot be undone."
                      data-confirm-match="{{ $server->display_name }}"
                      data-confirm-btn="Delete Server"
                      data-confirm-variant="danger">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="confirm_name" value="{{ $server->display_name }}">
                    <button type="submit"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] text-[var(--color-status-red)] hover:bg-red-500/10 cursor-pointer"
                            title="Permanently remove this server from Clockwork">
                        <i class="fa-solid fa-trash text-[10px]"></i>
                        Delete
                    </button>
                </form>
                @endif
                @if ($server->isStaging())
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium border border-[var(--color-border-light)] bg-[var(--color-surface-alt)] text-[var(--color-ink-soft)] italic"
                          title="Tagged staging — sites on this server are excluded from uptime probes, security scans, plugin checks, and alerts.">
                        <i class="fa-solid fa-eye-slash text-[10px]"></i>
                        Not monitored
                    </span>
                @endif
            </div>
        </div>
        <div class="flex flex-col items-start sm:items-end gap-2">
            @if ($hasSpecs)
                {{-- Server specs at a glance. Populated daily by
                     clockwork:import-spinupwp from whichever cloud provider
                     owns this server (DigitalOcean, Hetzner, …). --}}
                <div class="text-xs text-[var(--color-ink-muted)] font-data flex items-center gap-2 flex-wrap justify-start sm:justify-end"
                     title="From the {{ $server->provider_label }} payload — refreshed daily on the SpinupWP import.">
                    @if ($tier)
                        <span class="text-[var(--color-ink-strong)] font-medium">{{ $tier }}</span>
                        <span class="text-[var(--color-ink-soft)]">·</span>
                    @endif
                    @if ($server->vcpus)
                        <span>{{ $server->vcpus }} vCPU{{ $server->vcpus === 1 ? '' : 's' }}</span>
                    @endif
                    @if ($server->memory_mb)
                        <span class="text-[var(--color-ink-soft)]">·</span>
                        <span>{{ number_format($server->memory_mb / 1024, ($server->memory_mb % 1024 === 0 ? 0 : 1)) }} GB RAM</span>
                    @endif
                    @if ($server->disk_gb)
                        <span class="text-[var(--color-ink-soft)]">·</span>
                        <span>{{ $server->disk_gb }} GB Disk</span>
                    @endif
                </div>
            @endif
            <div class="flex items-center gap-3">
            {{-- SSH/jail badges link to the Settings tab where they're actionable. --}}
            <a href="{{ route('servers.show', ['server' => $server, 'tab' => 'settings']) }}"
               title="SSH: {{ $server->last_ssh_ok_at ? 'verified ' . $server->last_ssh_ok_at->diffForHumans() : 'never tested' }}"
               class="inline-flex items-center gap-1 h-6 text-[11px] font-semibold"
               aria-label="SSH: {{ $server->last_ssh_ok_at ? 'verified' : 'never tested' }}"
               style="color: {{ $server->last_ssh_ok_at ? 'var(--color-status-green)' : 'var(--color-ink-soft)' }}">
                <i class="fa-solid fa-key text-xs"></i><span>SSH</span>
            </a>
            <a href="{{ route('servers.show', ['server' => $server, 'tab' => 'settings']) }}"
               title="Jail: {{ $server->clockwork_jail_provisioned_at ? 'provisioned ' . $server->clockwork_jail_provisioned_at->diffForHumans() : 'not provisioned' }}"
               class="inline-flex items-center gap-1 h-6 text-[11px] font-semibold"
               aria-label="Jail: {{ $server->clockwork_jail_provisioned_at ? 'provisioned' : 'not provisioned' }}"
               style="color: {{ $server->clockwork_jail_provisioned_at ? 'var(--color-status-green)' : 'var(--color-ink-soft)' }}">
                <i class="fa-solid fa-shield-halved text-xs"></i><span>Jail</span>
            </a>
            {{-- Patch / reboot indicators — link to Updates tab so the user can act. --}}
            @unless ($server->is_ignored)
                @php
                    $hasPatches = ($server->updateSnapshot && $server->updateSnapshot->poll_status === \App\Models\ServerUpdateSnapshot::STATUS_OK)
                        ? ($server->updateSnapshot->total_updates > 0)
                        : (bool) $server->upgrade_required;
                @endphp
                @if ($hasPatches)
                    <a href="{{ route('servers.show', ['server' => $server, 'tab' => 'updates']) }}"
                       class="status-pill status-yellow text-[10px]"
                       title="Patches available — click to run updates">
                        <i class="fa-solid fa-cube"></i> Patches
                    </a>
                @endif
                @if ($server->reboot_required)
                    <a href="{{ route('servers.show', ['server' => $server, 'tab' => 'updates']) }}"
                       class="status-pill status-yellow text-[10px]"
                       title="Reboot required — click to schedule">
                        <i class="fa-solid fa-power-off"></i> Reboot
                    </a>
                @endif
            @endunless
            @if ($server->is_ignored)
                <span class="status-pill status-unknown">
                    <i class="fa-solid fa-eye-slash"></i>
                    Ignored
                </span>
            @else
                <span class="status-pill {{ $meta['class'] }}">
                    <span class="status-dot"></span>
                    {{ $meta['label'] }}
                </span>
            @endif
            </div>
            {{-- On-demand fleet-inventory refresh from whichever control panel
                 actually manages this server — picks up newly-added servers and
                 site moves between servers. Same command the scheduler runs
                 daily, just triggered now. Takes 10–30 seconds. Hidden entirely
                 for servers with no owning panel (added manually, or a cloud-VPS
                 provider with no panel of its own) — there's nothing to refresh. --}}
            <div class="flex items-center gap-2 flex-wrap sm:justify-end empty:hidden">
            @if ($refreshPanel === 'spinupwp')
                <form method="POST" action="{{ route('servers.refreshFromSpinupWp') }}">
                    @csrf
                    <button type="submit" class="btn-pill-nav text-xs"
                            title="Re-pull servers + sites from SpinupWP API. Reflects new servers and site moves immediately."
                            onclick="this.disabled=true; this.querySelector('i').classList.add('fa-spin'); this.querySelector('span').textContent = 'Refreshing…';">
                        <i class="fa-solid fa-rotate"></i> <span>Refresh from SpinupWP</span>
                    </button>
                </form>
            @elseif ($refreshPanel === 'gridpane')
                <form method="POST" action="{{ route('servers.refreshFromGridPane') }}">
                    @csrf
                    <button type="submit" class="btn-pill-nav text-xs"
                            title="Re-pull servers + sites from GridPane API. Reflects new servers and site moves immediately."
                            onclick="this.disabled=true; this.querySelector('i').classList.add('fa-spin'); this.querySelector('span').textContent = 'Refreshing…';">
                        <i class="fa-solid fa-rotate"></i> <span>Refresh from GridPane</span>
                    </button>
                </form>
            @elseif ($refreshPanel === 'turnkeywp')
                <form method="POST" action="{{ route('servers.refreshFromTurnkeyWp') }}">
                    @csrf
                    <button type="submit" class="btn-pill-nav text-xs"
                            title="Re-pull servers + sites from TurnkeyWP API. Reflects new servers and site moves immediately."
                            onclick="this.disabled=true; this.querySelector('i').classList.add('fa-spin'); this.querySelector('span').textContent = 'Refreshing…';">
                        <i class="fa-solid fa-rotate"></i> <span>Refresh from TurnkeyWP</span>
                    </button>
                </form>
            @endif

            {{-- Diagnosing calls the LLM and offers fixes to run: admin-only routes. --}}
            @if ($moduleState->isEnabled('ai-remedy') && auth()->user()?->isAdmin())
                <button type="button"
                        @click="$dispatch('open-ai-remedy', { serverId: {{ $server->id }}, serverName: '{{ addslashes($server->name) }}', reason: 'Manual server health audit' })"
                        class="btn-pill-nav text-xs text-[var(--color-brand)] border-[var(--color-brand)]/30 hover:bg-[var(--color-brand)]/10 font-semibold cursor-pointer"
                        title="Run an AI-powered diagnostic and fix performance issues with AiRemedy">
                    <i class="fa-solid fa-wand-magic-sparkles text-[10px]"></i>
                    <span>Diagnose with AiRemedy</span>
                </button>
            @endif
            </div>
        </div>
    </div>

    @if ($server->provider_missing_since)
        <div class="mt-4 p-4 rounded-[var(--radius-card)] status-red flex flex-col sm:flex-row sm:items-start gap-3">
            <div class="flex items-start gap-3 min-w-0 flex-1">
                <i class="fa-solid fa-triangle-exclamation mt-0.5 shrink-0"></i>
                <div class="min-w-0">
                    <div class="font-medium text-[var(--color-ink-strong)] mb-0.5">This server no longer exists at {{ $server->provider_label }}</div>
                    <div>Missing from {{ $server->provider_label }}'s own inventory since {{ $server->provider_missing_since->diffForHumans() }} — it was likely decommissioned there. If that's expected, remove it from Clockwork below; it'll keep failing every poll until then.</div>
                </div>
            </div>
            @if (auth()->user()?->isAdmin())
            <form method="POST" action="{{ route('servers.destroy', $server) }}"
                  class="w-full sm:w-auto sm:shrink-0"
                  data-confirm="Permanently remove {{ $server->display_name }} from Clockwork?"
                  data-confirm-details="This cascade-deletes {{ $server->sites()->count() }} site(s) and all related data. This cannot be undone."
                  data-confirm-match="{{ $server->display_name }}"
                  data-confirm-btn="Delete Server"
                  data-confirm-variant="danger">
                @csrf
                @method('DELETE')
                <input type="hidden" name="confirm_name" value="{{ $server->display_name }}">
                <button type="submit" class="btn-pill-nav w-full sm:w-auto justify-center" style="color: var(--color-status-red); border-color: var(--color-status-red);">
                    <i class="fa-solid fa-trash"></i> Remove from Clockwork
                </button>
            </form>
            @endif
        </div>
    @endif

    @if ($server->is_ignored)
        <div class="mt-4 p-4 rounded-[var(--radius-card)] bg-[var(--color-surface-alt)] text-sm text-[var(--color-ink-muted)] flex flex-col sm:flex-row sm:items-start gap-3">
            <div class="flex items-start gap-3 min-w-0 flex-1">
                <i class="fa-solid fa-circle-info text-[var(--color-ink-soft)] mt-0.5 shrink-0"></i>
                <div class="min-w-0">
                    <div class="font-medium text-[var(--color-ink-strong)] mb-0.5">This server is excluded from monitoring</div>
                    <div>{{ $server->ignore_reason ?: 'Manually ignored — not polled, not counted in stats.' }}</div>
                </div>
            </div>
            <div class="flex flex-col sm:flex-row gap-2 w-full sm:w-auto sm:shrink-0">
                @if (auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('servers.toggleIgnore', $server) }}" class="w-full sm:w-auto">
                    @csrf
                    <button type="submit" class="btn-pill-nav w-full sm:w-auto justify-center">
                        <i class="fa-solid fa-eye"></i> Stop ignoring
                    </button>
                </form>
                @endif
                @if (auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('servers.destroy', $server) }}"
                      class="w-full sm:w-auto"
                      data-confirm="Permanently remove {{ $server->display_name }} from Clockwork?"
                      data-confirm-details="This cascade-deletes {{ $server->sites()->count() }} site(s) and all related server metrics and ban records. This cannot be undone."
                      data-confirm-match="{{ $server->display_name }}"
                      data-confirm-btn="Delete Server"
                      data-confirm-variant="danger">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="confirm_name" value="{{ $server->display_name }}">
                    <button type="submit" class="btn-pill-nav w-full sm:w-auto justify-center" style="color: var(--color-status-red); border-color: var(--color-status-red);">
                        <i class="fa-solid fa-trash"></i> Remove from Clockwork
                    </button>
                </form>
                @endif
            </div>
        </div>
    @endif
</div>
