<div x-data="siteSettingsCardManager(@js($settingsLayout), @js(\App\Models\Site::DEFAULT_SETTINGS_LAYOUT), '{{ route('sites.settings-layout.update', $site) }}', '{{ csrf_token() }}')">
    {{-- Reorder helper and controls bar --}}
    <div class="flex items-center justify-between flex-wrap gap-2 mb-4 px-1 text-xs text-[var(--color-ink-muted)]">
        <div class="flex items-center gap-2">
            <span class="inline-flex items-center gap-1.5 font-medium text-[var(--color-ink-strong)]">
                <i class="fa-solid fa-grip-vertical text-gray-400"></i> Settings Modules
            </span>
            <span class="text-[var(--color-border)]">|</span>
            <span class="text-[11px] text-[var(--color-ink-soft)] flex items-center gap-1">
                <i class="fa-solid fa-arrows-up-down-left-right text-[10px]"></i> Drag handle or use arrows on any card to customize layout
            </span>
        </div>

        <div class="flex items-center gap-3">
            <span x-show="savedToast" x-cloak class="text-emerald-600 dark:text-emerald-400 font-medium text-xs flex items-center gap-1.5 transition-opacity">
                <i class="fa-solid fa-circle-check text-[11px]"></i> <span x-text="savedMessage || 'Layout saved'"></span>
            </span>
            <button type="button"
                    x-show="isCustom"
                    x-cloak
                    @click="resetOrder()"
                    class="text-[11px] text-[var(--color-ink-muted)] hover:text-rose-600 dark:hover:text-rose-400 transition-colors flex items-center gap-1.5 cursor-pointer">
                <i class="fa-solid fa-arrow-rotate-left text-[10px]"></i> Reset default layout
            </button>
        </div>
    </div>

    {{-- 3-Column Settings Grid — styled consistently with Overview Command Center cards --}}
    <div id="site-settings-cards-grid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5 mb-8">

    {{-- Card 1: Cert Details --}}
    <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200" id="cert-detail"
         data-card-id="cert"
         @dragover.prevent="onDragOver($event, 'cert')"
         @dragleave="onDragLeave($event)"
         @drop="onDrop($event, 'cert')"
         :class="{
             'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'cert',
             'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'cert' && draggedCard !== 'cert'
         }">
        <div>
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                    <i class="fa-solid fa-certificate text-[var(--color-ink-muted)]"></i>
                    Cert details
                </h3>
                @php
                    $certStatusClass = 'status-unknown';
                    $certStatusText = 'No SSL';
                    if ($site->cert_source === 'redirect_only') {
                        $certStatusClass = 'status-unknown';
                        $certStatusText = 'Redirect only';
                    } elseif ($site->cert_expires_at) {
                        $daysRemaining = (int) now()->diffInDays($site->cert_expires_at, false);
                        if ($site->cert_expires_at->isPast() || $daysRemaining < 0) {
                            $certStatusClass = 'status-red';
                            $certStatusText = 'Expired';
                        } elseif ($daysRemaining < 14) {
                            $certStatusClass = 'status-red';
                            $certStatusText = 'Expires soon';
                        } elseif ($daysRemaining < 30) {
                            $certStatusClass = 'status-yellow';
                            $certStatusText = 'Expiring';
                        } else {
                            $certStatusClass = 'status-green';
                            $certStatusText = 'Valid SSL';
                        }
                    }
                @endphp
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    <span class="status-pill {{ $certStatusClass }} text-[10px]">
                        <span class="status-dot"></span> {{ $certStatusText }}
                    </span>
                    <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                        <button type="button"
                                @click="moveCard('cert', -1)"
                                :disabled="order.indexOf('cert') === 0"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card earlier"
                                aria-label="Move card earlier">
                            <i class="fa-solid fa-arrow-up text-[9px]"></i>
                        </button>
                        <button type="button"
                                @click="moveCard('cert', 1)"
                                :disabled="order.indexOf('cert') === order.length - 1"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card later"
                                aria-label="Move card later">
                            <i class="fa-solid fa-arrow-down text-[9px]"></i>
                        </button>
                        <div draggable="true"
                             @dragstart.stop="onDragStart($event, 'cert')"
                             @dragend="onDragEnd()"
                             class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                             title="Drag to reorder"
                             aria-label="Drag to reorder">
                            <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div id="cert-recheck-result" class="hidden mb-3 text-xs"></div>

            <div id="cert-view" class="space-y-2">
                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-1.5">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Source:</span>
                        <span class="font-mono font-medium text-[var(--color-ink-strong)]">{{ $site->cert_source }}</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Expires:</span>
                        <span class="font-medium text-[var(--color-ink-strong)]">{{ $site->cert_expires_at?->format('M j, Y H:i') ?: '—' }}</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Renews:</span>
                        <span class="font-medium text-[var(--color-ink-strong)]">{{ $site->cert_renews_at?->format('M j, Y H:i') ?: '—' }}</span>
                    </div>
                </div>

                @if ($site->cert_notes)
                    <div class="text-[11px] text-[var(--color-ink-muted)] p-2 rounded bg-[var(--color-surface-alt)]/40 truncate" title="{{ $site->cert_notes }}">
                        <i class="fa-regular fa-note-sticky text-gray-400 mr-1"></i> {{ $site->cert_notes }}
                    </div>
                @endif

                @if ($site->cert_source === 'spinupwp_le')
                    <div class="text-[10px] text-[var(--color-ink-soft)] flex items-center gap-1 mt-1">
                        <i class="fa-solid fa-circle-info"></i>
                        <span>Auto-synced via SpinupWP API</span>
                    </div>
                @endif
            </div>

            <form id="cert-form" method="POST" action="{{ route('sites.cert.update', $site) }}" class="hidden space-y-2.5 text-xs">
                @csrf
                @method('PATCH')

                <div>
                    <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Source</label>
                    <select name="cert_source" class="block w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                        <option value="none" @selected($site->cert_source === 'none')>None</option>
                        <option value="spinupwp_le" @selected($site->cert_source === 'spinupwp_le')>SpinupWP / Let's Encrypt</option>
                        <option value="external" @selected($site->cert_source === 'external')>External (3rd-party)</option>
                        <option value="redirect_only" @selected($site->cert_source === 'redirect_only')>Redirect-only / parked</option>
                    </select>
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Expires</label>
                        <input type="datetime-local" name="cert_expires_at"
                               value="{{ $site->cert_expires_at?->format('Y-m-d\TH:i') }}"
                               class="block w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs">
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Renews</label>
                        <input type="datetime-local" name="cert_renews_at"
                               value="{{ $site->cert_renews_at?->format('Y-m-d\TH:i') }}"
                               class="block w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs">
                    </div>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Notes</label>
                    <textarea name="cert_notes" rows="2" placeholder="Issuer, renewal portal URL, etc."
                              class="block w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-[11px] font-data">{{ $site->cert_notes }}</textarea>
                </div>

                <div class="flex items-center gap-2 pt-1">
                    <button type="submit" class="btn-primary text-xs py-1 px-3">Save</button>
                    <button type="button" id="cert-cancel" class="btn-pill-nav text-xs py-1 px-2.5">Cancel</button>
                </div>
            </form>
        </div>

        <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between">
            <div>
                @unless ($site->isPressable())
                    <button type="button" id="cert-recheck"
                            data-url="{{ route('sites.cert.recheck', $site) }}"
                            class="text-xs text-[var(--color-ink-soft)] hover:text-[var(--color-ink)] disabled:opacity-50 flex items-center gap-1">
                        <i class="fa-solid fa-rotate text-[10px]"></i> Recheck now
                    </button>
                @else
                    <span class="text-[11px] text-[var(--color-ink-muted)]">Managed SSL</span>
                @endunless
            </div>
            <button type="button" id="cert-edit-toggle" class="btn-pill-nav text-xs flex items-center gap-1">
                <i class="fa-solid fa-pen-to-square text-[10px]"></i> Edit
            </button>
        </div>
    </div>

    {{-- Card 2: Cloudflare --}}
    <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
         data-card-id="cloudflare"
         @dragover.prevent="onDragOver($event, 'cloudflare')"
         @dragleave="onDragLeave($event)"
         @drop="onDrop($event, 'cloudflare')"
         :class="{
             'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'cloudflare',
             'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'cloudflare' && draggedCard !== 'cloudflare'
         }">
        <div>
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                    <i class="fa-brands fa-cloudflare text-[var(--color-ink-muted)] text-base"></i>
                    Cloudflare
                </h3>
                @php
                    $cfPill = match ($site->cloudflare_state) {
                        'proxied' => ['class' => 'status-green', 'text' => 'Proxied'],
                        'dns_only' => ['class' => 'status-yellow', 'text' => 'DNS Only'],
                        'not_using' => ['class' => 'status-unknown', 'text' => 'Direct Origin'],
                        default => ['class' => 'status-unknown', 'text' => 'Unchecked'],
                    };
                @endphp
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    <span class="status-pill {{ $cfPill['class'] }} text-[10px]">
                        <span class="status-dot"></span> {{ $cfPill['text'] }}
                    </span>
                    <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                        <button type="button"
                                @click="moveCard('cloudflare', -1)"
                                :disabled="order.indexOf('cloudflare') === 0"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card earlier"
                                aria-label="Move card earlier">
                            <i class="fa-solid fa-arrow-up text-[9px]"></i>
                        </button>
                        <button type="button"
                                @click="moveCard('cloudflare', 1)"
                                :disabled="order.indexOf('cloudflare') === order.length - 1"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card later"
                                aria-label="Move card later">
                            <i class="fa-solid fa-arrow-down text-[9px]"></i>
                        </button>
                        <div draggable="true"
                             @dragstart.stop="onDragStart($event, 'cloudflare')"
                             @dragend="onDragEnd()"
                             class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                             title="Drag to reorder"
                             aria-label="Drag to reorder">
                            <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>

            @php
                $stateMessage = match ($site->cloudflare_state) {
                    'proxied' => 'Traffic flows through Cloudflare proxy. WAF & bot protection active before origin.',
                    'dns_only' => 'DNS is managed, but proxy is OFF (grey cloud). Traffic reaches origin directly.',
                    'not_using' => 'Domain is not using Cloudflare. All traffic reaches origin nginx directly.',
                    default => 'Cloudflare state has not been determined yet.',
                };
            @endphp
            <p class="text-xs text-[var(--color-ink-muted)] mb-3 leading-relaxed">
                {{ $stateMessage }}
            </p>

            <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-1.5">
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)] uppercase tracking-wider text-[10px]">A Record:</span>
                    <span class="font-mono font-medium text-[var(--color-ink-strong)] truncate max-w-[140px]" title="{{ $site->resolved_a_record }}">{{ $site->resolved_a_record ?? '—' }}</span>
                </div>
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)] uppercase tracking-wider text-[10px]">First NS:</span>
                    <span class="font-mono font-medium text-[var(--color-ink-strong)] truncate max-w-[140px]" title="{{ $site->resolved_ns_record }}">{{ $site->resolved_ns_record ?? '—' }}</span>
                </div>
            </div>
        </div>

        <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between">
            <span class="text-[11px] text-[var(--color-ink-muted)] flex items-center gap-1">
                <i class="fa-regular fa-clock text-[10px]"></i>
                {{ $site->cloudflare_checked_at?->diffForHumans() ?? 'never checked' }}
            </span>
            <span class="text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)]">
                DNS & Proxy
            </span>
        </div>
    </div>

    {{-- Card 3: WordPress Security --}}
    @if ($site->is_wordpress)
        <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
             data-card-id="security"
             @dragover.prevent="onDragOver($event, 'security')"
             @dragleave="onDragLeave($event)"
             @drop="onDrop($event, 'security')"
             :class="{
                 'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'security',
                 'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'security' && draggedCard !== 'security'
             }">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                        <i class="fa-solid fa-shield-halved text-[var(--color-ink-muted)]"></i>
                        WordPress security
                    </h3>
                    @php
                        $lockoutActive = $site->gatekeeperEnabled();
                        $secPill = ($site->wordfence_enabled && $lockoutActive)
                            ? ['class' => 'status-green', 'text' => 'Hardened']
                            : (($site->wordfence_enabled || $lockoutActive)
                                ? ['class' => 'status-yellow', 'text' => 'Partial']
                                : ['class' => 'status-unknown', 'text' => 'Unconfigured']);
                    @endphp
                    <div class="flex items-center gap-1.5 flex-shrink-0">
                        <span class="status-pill {{ $secPill['class'] }} text-[10px]">
                            <span class="status-dot"></span> {{ $secPill['text'] }}
                        </span>
                        <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                            <button type="button"
                                    @click="moveCard('security', -1)"
                                    :disabled="order.indexOf('security') === 0"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card earlier"
                                    aria-label="Move card earlier">
                                <i class="fa-solid fa-arrow-up text-[9px]"></i>
                            </button>
                            <button type="button"
                                    @click="moveCard('security', 1)"
                                    :disabled="order.indexOf('security') === order.length - 1"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card later"
                                    aria-label="Move card later">
                                <i class="fa-solid fa-arrow-down text-[9px]"></i>
                            </button>
                            <div draggable="true"
                                 @dragstart.stop="onDragStart($event, 'security')"
                                 @dragend="onDragEnd()"
                                 class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                                 title="Drag to reorder"
                                 aria-label="Drag to reorder">
                                <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-2 mb-3">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Wordfence:</span>
                        @if ($site->wordfence_enabled)
                            <span class="text-emerald-600 font-medium text-[11px] flex items-center gap-1">
                                <i class="fa-solid fa-circle-check text-[10px]"></i> Enabled
                            </span>
                        @else
                            <span class="text-[var(--color-ink-soft)] text-[11px]">Not enabled</span>
                        @endif
                    </div>

                    @if ($site->gatekeeperEnabled())
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="text-[var(--color-ink-muted)]">Gatekeeper:</span>
                            <div class="flex items-center gap-2">
                                <span class="text-emerald-600 font-medium text-[11px] flex items-center gap-1">
                                    <i class="fa-solid fa-circle-check text-[10px]"></i> Active
                                </span>
                                <a href="#gatekeeper-card" class="btn-pill-nav text-[10px] py-0.5 px-2" title="View or edit Gatekeeper settings">
                                    <i class="fa-solid fa-sliders text-[9px]"></i> Settings
                                </a>
                            </div>
                        </div>
                    @else
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="text-[var(--color-ink-muted)]">Gatekeeper:</span>
                            <div class="flex items-center gap-2">
                                <span class="text-[var(--color-ink-soft)] text-[11px]">Disabled</span>
                                @if ($site->companion_installed)
                                    @if (auth()->user()?->isAdmin())
                                    <form method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="inline">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="enabled" value="1">
                                        <button type="submit"
                                                class="btn-pill-nav text-[10px] py-0.5 px-2 text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 flex items-center gap-1 font-medium"
                                                title="Enable native Gatekeeper login brute-force lockouts on this site">
                                            <i class="fa-solid fa-shield-halved text-[9px]"></i> Enable Gatekeeper
                                        </button>
                                    </form>
                                    @endif
                                @else
                                    <a href="#companion-card"
                                       class="btn-pill-nav text-[10px] py-0.5 px-2 text-violet-600 hover:text-violet-700 flex items-center gap-1 font-medium"
                                       title="Install Clockwork Companion to enable Gatekeeper and security tools">
                                        <i class="fa-solid fa-puzzle-piece text-[9px]"></i> Install Companion
                                    </a>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>

                <div class="text-[11px] text-[var(--color-ink-soft)] flex items-start gap-1.5 leading-tight">
                    <i class="fa-solid fa-database text-[10px] mt-0.5 shrink-0"></i>
                    <span>
                        DB credentials
                        @if ($site->db_password)
                            are <span class="text-[var(--color-status-green)] font-medium">configured</span>.
                        @else
                            are <span class="text-[var(--color-ink-soft)]">missing</span>.
                        @endif
                    </span>
                </div>
            </div>

            <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
                <span class="text-[var(--color-ink-muted)]">Brute-force Protection</span>
                <span class="text-[var(--color-ink-soft)] font-mono text-[10px]">Companion / Gatekeeper</span>
            </div>
        </div>
    @endif

    {{-- Card 4: Pressable Server Tools --}}
    @if ($site->isPressable())
        <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
             data-card-id="server_tools"
             @dragover.prevent="onDragOver($event, 'server_tools')"
             @dragleave="onDragLeave($event)"
             @drop="onDrop($event, 'server_tools')"
             x-data="{
                flushing: false,
                flushResult: null,
                async flushObjectCache() {
                    if (this.flushing) return;
                    this.flushing = true;
                    this.flushResult = null;
                    try {
                        const r = await fetch('{{ route('sites.pressable.flush-object-cache', $site) }}', {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                        });
                        const d = await r.json();
                        this.flushResult = { ok: d.ok === true, message: d.message || d.error || 'Unknown error' };
                    } catch (e) {
                        this.flushResult = { ok: false, message: 'Request failed: ' + e.message };
                    } finally {
                        this.flushing = false;
                    }
                },
                loadingMetrics: false,
                metricsError: null,
                metricsLoaded: false,
                async loadResourceMetrics() {
                    if (this.loadingMetrics) return;
                    this.loadingMetrics = true;
                    this.metricsError = null;
                    try {
                        const r = await fetch('{{ route('sites.pressable.resource-metrics', $site) }}', { headers: { 'Accept': 'application/json' } });
                        const d = await r.json();
                        if (!d.ok) { this.metricsError = d.error || 'Unknown error'; return; }
                        this.metricsLoaded = true;
                        this.$nextTick(() => renderPressableResourceCharts(d.cpu, d.mysql));
                    } catch (e) {
                        this.metricsError = 'Request failed: ' + e.message;
                    } finally {
                        this.loadingMetrics = false;
                    }
                },
             }"
             :class="[metricsLoaded ? 'md:col-span-2 lg:col-span-3' : '', {
                 'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'server_tools',
                 'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'server_tools' && draggedCard !== 'server_tools'
             }]">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                        <i class="fa-solid fa-server text-[var(--color-ink-muted)]"></i>
                        Pressable tools
                    </h3>
                    <div class="flex items-center gap-1.5 flex-shrink-0">
                        <span class="status-pill status-green text-[10px]">
                            <span class="status-dot"></span> Connected
                        </span>
                        <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                            <button type="button"
                                    @click="moveCard('server_tools', -1)"
                                    :disabled="order.indexOf('server_tools') === 0"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card earlier"
                                    aria-label="Move card earlier">
                                <i class="fa-solid fa-arrow-up text-[9px]"></i>
                            </button>
                            <button type="button"
                                    @click="moveCard('server_tools', 1)"
                                    :disabled="order.indexOf('server_tools') === order.length - 1"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card later"
                                    aria-label="Move card later">
                                <i class="fa-solid fa-arrow-down text-[9px]"></i>
                            </button>
                            <div draggable="true"
                                 @dragstart.stop="onDragStart($event, 'server_tools')"
                                 @dragend="onDragEnd()"
                                 class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                                 title="Drag to reorder"
                                 aria-label="Drag to reorder">
                                <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <p class="text-xs text-[var(--color-ink-muted)] mb-3">
                    Direct server controls straight from Pressable's cloud metrics API.
                </p>

                <div class="space-y-2">
                    <div>
                        <button type="button" class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5" :disabled="flushing" @click="flushObjectCache()">
                            <i class="fa-solid" :class="flushing ? 'fa-spinner fa-spin' : 'fa-broom'"></i>
                            <span x-text="flushing ? 'Flushing object cache…' : 'Flush object cache'"></span>
                        </button>
                        <template x-if="flushResult">
                            <div class="text-[11px] mt-1 text-center" :class="flushResult.ok ? 'text-[var(--color-status-green)]' : 'text-[var(--color-status-red)]'" x-text="flushResult.message"></div>
                        </template>
                    </div>

                    <div>
                        <button type="button" class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5" :disabled="loadingMetrics" @click="loadResourceMetrics()">
                            <i class="fa-solid" :class="loadingMetrics ? 'fa-spinner fa-spin' : 'fa-chart-line'"></i>
                            <span x-text="loadingMetrics ? 'Loading metrics…' : (metricsLoaded ? 'Reload resource metrics' : 'Load resource metrics (24h)')"></span>
                        </button>
                        <template x-if="metricsError">
                            <div class="text-[11px] mt-1 text-center text-[var(--color-status-red)]" x-text="metricsError"></div>
                        </template>
                    </div>
                </div>

                <div x-show="metricsLoaded" x-cloak class="mt-4 pt-4 border-t border-[var(--color-border-light)]">
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <div>
                            <div class="text-xs uppercase tracking-wide text-[var(--color-ink-soft)] mb-1">CPU usage (per PHP pool)</div>
                            <div id="pressable-cpu-chart" style="height: 220px;"></div>
                        </div>
                        <div>
                            <div class="text-xs uppercase tracking-wide text-[var(--color-ink-soft)] mb-1">MySQL connections</div>
                            <div id="pressable-mysql-chart" style="height: 220px;"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
                <span class="text-[var(--color-ink-muted)]">Pressable Hosting</span>
                <span class="text-[var(--color-ink-soft)]">15m resolution</span>
            </div>
        </div>

        <script>
            function renderPressableResourceCharts(cpuPeriods, mysqlPeriods) {
                if (! window.echarts) return;

                const toSeries = (periods, pick) => (periods || []).map(p => [Number(p.timestamp) * 1000, pick(p)]);
                const poolKeys = new Set();
                (cpuPeriods || []).forEach(p => {
                    const bucket = p.dimension || {};
                    Object.keys(bucket).forEach(k => poolKeys.add(k));
                });
                const cpuSeries = Array.from(poolKeys).map(pool => ({
                    name: pool,
                    type: 'line',
                    showSymbol: false,
                    data: toSeries(cpuPeriods, p => Number((p.dimension || {})[pool] ?? 0)),
                }));

                const cpuEl = document.getElementById('pressable-cpu-chart');
                if (cpuEl) {
                    const cpuChart = window.echarts.init(cpuEl);
                    cpuChart.setOption({
                        tooltip: { trigger: 'axis' },
                        legend: { top: 0, textStyle: { fontSize: 10 } },
                        grid: { left: 40, right: 10, top: 28, bottom: 24 },
                        xAxis: { type: 'time' },
                        yAxis: { type: 'value' },
                        series: cpuSeries,
                    });
                    window.addEventListener('resize', () => cpuChart.resize());
                }

                const sumPoolValues = (obj) => Object.values(obj || {}).reduce((sum, v) => sum + Number(v || 0), 0);
                const mysqlSeries = [{
                    name: 'Connections',
                    type: 'line',
                    showSymbol: false,
                    data: toSeries(mysqlPeriods, p => sumPoolValues((p.server || {}).mysql_total_connections)),
                }];

                const mysqlEl = document.getElementById('pressable-mysql-chart');
                if (mysqlEl) {
                    const mysqlChart = window.echarts.init(mysqlEl);
                    mysqlChart.setOption({
                        tooltip: { trigger: 'axis' },
                        grid: { left: 40, right: 10, top: 16, bottom: 24 },
                        xAxis: { type: 'time' },
                        yAxis: { type: 'value' },
                        series: mysqlSeries,
                    });
                    window.addEventListener('resize', () => mysqlChart.resize());
                }
            }
        </script>
    @endif

    @if (\App\Models\Site::areCarePlansEnabled())
        {{-- Card 5: Care Plan --}}
        <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
             data-card-id="care_plan"
             @dragover.prevent="onDragOver($event, 'care_plan')"
             @dragleave="onDragLeave($event)"
             @drop="onDrop($event, 'care_plan')"
             :class="{
                 'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'care_plan',
                 'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'care_plan' && draggedCard !== 'care_plan'
             }">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                        <i class="fa-solid fa-shield-heart text-[var(--color-ink-muted)]"></i>
                        Care plan
                    </h3>
                    <div class="flex items-center gap-1.5 flex-shrink-0">
                        @if ($site->care_plan_enabled)
                            <span class="status-pill status-green text-[10px]">
                                <span class="status-dot"></span> On care plan
                            </span>
                        @else
                            <span class="status-pill status-unknown text-[10px]">
                                <span class="status-dot"></span> No care plan
                            </span>
                        @endif
                        <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                            <button type="button"
                                    @click="moveCard('care_plan', -1)"
                                    :disabled="order.indexOf('care_plan') === 0"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card earlier"
                                    aria-label="Move card earlier">
                                <i class="fa-solid fa-arrow-up text-[9px]"></i>
                            </button>
                            <button type="button"
                                    @click="moveCard('care_plan', 1)"
                                    :disabled="order.indexOf('care_plan') === order.length - 1"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card later"
                                    aria-label="Move card later">
                                <i class="fa-solid fa-arrow-down text-[9px]"></i>
                            </button>
                            <div draggable="true"
                                 @dragstart.stop="onDragStart($event, 'care_plan')"
                                 @dragend="onDragEnd()"
                                 class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                                 title="Drag to reorder"
                                 aria-label="Drag to reorder">
                                <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-2 mb-3">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Plan status:</span>
                        <span class="font-medium text-[var(--color-ink-strong)] flex items-center gap-1">
                            @if ($site->care_plan_enabled)
                                <i class="fa-solid fa-shield-heart text-emerald-600"></i> Maintenance included
                            @else
                                <i class="fa-regular fa-circle text-[var(--color-ink-soft)]"></i> Not enrolled
                            @endif
                        </span>
                    </div>

                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Sync source:</span>
                        <span class="text-[var(--color-ink-soft)] flex items-center gap-1">
                            @if ($site->care_plan_override !== null)
                                <i class="fa-solid fa-hand text-amber-500"></i> Manual override
                            @else
                                <i class="fa-solid fa-rotate text-gray-400"></i> Automated sync
                            @endif
                        </span>
                    </div>

                    @if ($site->bill_com_customer_id)
                        <div class="flex items-center justify-between text-[11px] pt-1 border-t border-[var(--color-border-light)]">
                            <span class="text-[var(--color-ink-muted)]">Customer:</span>
                            <span class="font-medium text-[var(--color-ink-strong)] truncate max-w-[130px]" title="{{ $site->bill_com_customer_name ?: $site->bill_com_customer_id }}">
                                {{ $site->bill_com_customer_name ?: $site->bill_com_customer_id }}
                            </span>
                        </div>
                    @endif
                </div>

                <div class="space-y-2">
                    <div class="flex items-center gap-2">
                        @if (auth()->user()?->isAdmin())
                        <form method="POST" action="{{ route('sites.care-plan', $site) }}" class="flex-1">
                            @csrf
                            <input type="hidden" name="enabled" value="{{ $site->care_plan_enabled ? '0' : '1' }}">
                            <button type="submit" class="btn-pill-nav text-xs w-full justify-center">
                                @if ($site->care_plan_enabled)
                                    <i class="fa-solid fa-toggle-on text-emerald-600"></i> Mark NOT on care plan
                                @else
                                    <i class="fa-solid fa-toggle-off text-gray-400"></i> Mark on care plan
                                @endif
                            </button>
                        </form>
                        @endif

                        @if ($site->care_plan_override !== null)
                            @if (auth()->user()?->isAdmin())
                            <form method="POST" action="{{ route('sites.care-plan.clear-override', $site) }}">
                                @csrf
                                <button type="submit" class="btn-pill-nav text-xs" title="Clear manual override and restore automated sync">
                                    <i class="fa-solid fa-rotate"></i>
                                </button>
                            </form>
                            @endif
                        @endif
                    </div>

                    @if ($site->care_plan_enabled)
                        @php $autoOn = ! $site->auto_updates_paused; @endphp
                        <div class="p-2 rounded bg-[var(--color-surface-alt)]/40 flex items-center justify-between gap-2 text-xs">
                            <div>
                                <div class="text-[11px] font-medium text-[var(--color-ink-strong)] flex items-center gap-1">
                                    <i class="fa-solid fa-moon text-indigo-500 text-[10px]"></i> Auto-updates
                                </div>
                                <div class="text-[10px] text-[var(--color-ink-soft)]">
                                    {{ $autoOn ? 'Nightly (2–6 AM)' : 'Paused' }}
                                </div>
                            </div>
                            <form method="POST" action="{{ route('sites.auto-updates.toggle', $site) }}">
                                @csrf
                                <input type="hidden" name="paused" value="{{ $autoOn ? '1' : '0' }}">
                                <button type="submit" class="btn-pill-nav text-[10px] py-1 px-2">
                                    {{ $autoOn ? 'Pause' : 'Enable' }}
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            </div>

            <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
                <span class="text-[var(--color-ink-muted)]">Care Plan Contract</span>
                <span class="text-[10px] text-[var(--color-ink-soft)]">Bill.com</span>
            </div>
        </div>
    @else
        {{-- Card 5: Nightly Auto-Updates (when Care Plans are disabled globally) --}}
        <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
             data-card-id="care_plan"
             @dragover.prevent="onDragOver($event, 'care_plan')"
             @dragleave="onDragLeave($event)"
             @drop="onDrop($event, 'care_plan')"
             :class="{
                 'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'care_plan',
                 'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'care_plan' && draggedCard !== 'care_plan'
             }">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                        <i class="fa-solid fa-moon text-[var(--color-ink-muted)]"></i>
                        Nightly auto-updates
                    </h3>
                    @php $autoOn = ! $site->auto_updates_paused; @endphp
                    <div class="flex items-center gap-1.5 flex-shrink-0">
                        <span class="status-pill {{ $autoOn ? 'status-green' : 'status-yellow' }} text-[10px]">
                            <span class="status-dot"></span> {{ $autoOn ? 'Active' : 'Paused' }}
                        </span>
                        <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                            <button type="button"
                                    @click="moveCard('care_plan', -1)"
                                    :disabled="order.indexOf('care_plan') === 0"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card earlier"
                                    aria-label="Move card earlier">
                                <i class="fa-solid fa-arrow-up text-[9px]"></i>
                            </button>
                            <button type="button"
                                    @click="moveCard('care_plan', 1)"
                                    :disabled="order.indexOf('care_plan') === order.length - 1"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card later"
                                    aria-label="Move card later">
                                <i class="fa-solid fa-arrow-down text-[9px]"></i>
                            </button>
                            <div draggable="true"
                                 @dragstart.stop="onDragStart($event, 'care_plan')"
                                 @dragend="onDragEnd()"
                                 class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                                 title="Drag to reorder"
                                 aria-label="Drag to reorder">
                                <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <p class="text-xs text-[var(--color-ink-muted)] mb-3 leading-relaxed">
                    Automated plugin updates run nightly across the fleet. You can pause updates for this site below.
                </p>

                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs flex items-center justify-between mb-3">
                    <div>
                        <div class="text-[11px] font-medium text-[var(--color-ink-strong)]">Update schedule:</div>
                        <div class="text-[10px] text-[var(--color-ink-soft)]">{{ $autoOn ? 'Nightly (2–6 AM)' : 'Paused for this site' }}</div>
                    </div>
                    <form method="POST" action="{{ route('sites.auto-updates.toggle', $site) }}">
                        @csrf
                        <input type="hidden" name="paused" value="{{ $autoOn ? '1' : '0' }}">
                        <button type="submit" class="btn-pill-nav text-[10px] py-1 px-2.5">
                            {{ $autoOn ? 'Pause auto-updates' : 'Enable auto-updates' }}
                        </button>
                    </form>
                </div>
            </div>

            <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
                <span class="text-[var(--color-ink-muted)]">Routine Maintenance</span>
                <span class="text-[10px] text-[var(--color-ink-soft)] font-mono">2:00–6:00 AM</span>
            </div>
        </div>
    @endif

    {{-- Card 6: Uptime Monitoring & Alerts --}}
    <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
         id="uptime-card"
         data-card-id="uptime"
         x-data="{ uptimeModalOpen: false, uptimeActiveTab: 'probe' }"
         @dragover.prevent="onDragOver($event, 'uptime')"
         @dragleave="onDragLeave($event)"
         @drop="onDrop($event, 'uptime')"
         :class="{
             'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'uptime',
             'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'uptime' && draggedCard !== 'uptime'
         }">
        <div>
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                    <i class="fa-solid fa-heart-pulse text-[var(--color-ink-muted)]"></i>
                    Uptime monitoring
                </h3>
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    @if (! $site->uptime_monitoring_enabled)
                        <span class="status-pill status-unknown text-[10px]"><span class="status-dot"></span> Off</span>
                    @elseif ($site->isUptimeIgnored())
                        <span class="status-pill status-yellow text-[10px]"><span class="status-dot"></span> Ignored</span>
                    @else
                        <span class="status-pill status-green text-[10px]"><span class="status-dot"></span> Active</span>
                    @endif
                    <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                        <button type="button"
                                @click="moveCard('uptime', -1)"
                                :disabled="order.indexOf('uptime') === 0"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card earlier"
                                aria-label="Move card earlier">
                            <i class="fa-solid fa-arrow-up text-[9px]"></i>
                        </button>
                        <button type="button"
                                @click="moveCard('uptime', 1)"
                                :disabled="order.indexOf('uptime') === order.length - 1"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card later"
                                aria-label="Move card later">
                            <i class="fa-solid fa-arrow-down text-[9px]"></i>
                        </button>
                        <div draggable="true"
                             @dragstart.stop="onDragStart($event, 'uptime')"
                             @dragend="onDragEnd()"
                             class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                             title="Drag to reorder"
                             aria-label="Drag to reorder">
                            <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-1.5 mb-3">
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">5-min Probe:</span>
                    <span class="font-medium text-[var(--color-ink-strong)]">
                        @if ($site->uptime_monitoring_enabled)
                            <span class="text-emerald-600 flex items-center gap-1"><i class="fa-solid fa-eye text-[10px]"></i> Probing</span>
                        @else
                            <span class="text-[var(--color-ink-soft)] flex items-center gap-1"><i class="fa-solid fa-eye-slash text-[10px]"></i> Disabled</span>
                        @endif
                    </span>
                </div>

                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Alert routing:</span>
                    <span class="font-medium">
                        @if ($site->isUptimeIgnored())
                            @if ($site->isUptimeSlaExempt())
                                <button type="button" @click="uptimeActiveTab = 'outage'; uptimeModalOpen = true" class="text-amber-600 flex items-center gap-1 hover:underline cursor-pointer" title="{{ $site->uptime_ignore_reason }}">
                                    <i class="fa-solid fa-shield-halved text-[10px]"></i> SLA Exempt
                                </button>
                            @else
                                <button type="button" @click="uptimeActiveTab = 'outage'; uptimeModalOpen = true" class="text-amber-600 flex items-center gap-1 hover:underline cursor-pointer" title="{{ $site->uptime_ignore_reason }}">
                                    <i class="fa-solid fa-bell-slash text-[10px]"></i> Silenced
                                </button>
                            @endif
                        @else
                            <span class="text-emerald-600 flex items-center gap-1">
                                <i class="fa-solid fa-bell text-[10px]"></i> Active
                            </span>
                        @endif
                    </span>
                </div>

                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Keyword check:</span>
                    <span class="font-medium text-[var(--color-ink-strong)] truncate max-w-[140px]" title="{{ $site->uptime_require_keyword ?: 'None' }}">
                        {{ $site->uptime_require_keyword ?: 'None' }}
                    </span>
                </div>

                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Body check:</span>
                    <span class="font-medium {{ $site->uptime_skip_body_check ? 'text-amber-600' : 'text-emerald-600' }}">
                        {{ $site->uptime_skip_body_check ? 'Skipped' : 'Enforced' }}
                    </span>
                </div>

                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Alert subscribers:</span>
                    <button type="button" @click="uptimeActiveTab = 'subscribers'; uptimeModalOpen = true" class="font-medium text-[var(--color-primary-600)] hover:underline flex items-center gap-1 cursor-pointer">
                        <i class="fa-solid fa-users text-[10px]"></i>
                        {{ $siteSubscribers->count() }} {{ \Illuminate\Support\Str::plural('contact', $siteSubscribers->count()) }}
                    </button>
                </div>
            </div>

            <div class="space-y-2">
                @if (auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('sites.uptime-monitoring.toggle', $site) }}">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $site->uptime_monitoring_enabled ? '0' : '1' }}">
                    <button type="submit" class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5">
                        @if ($site->uptime_monitoring_enabled)
                            <i class="fa-solid fa-toggle-on text-emerald-600"></i> Disable monitoring probe
                        @else
                            <i class="fa-solid fa-toggle-off text-gray-400"></i> Enable monitoring probe
                        @endif
                    </button>
                </form>
                @endif
            </div>
        </div>

        <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
            <span class="text-[var(--color-ink-muted)]">Current: <strong class="text-[var(--color-ink-strong)] uppercase">{{ $site->uptime_state ?? 'UP' }}</strong></span>
            <button type="button" @click="uptimeModalOpen = true" class="btn-pill-nav text-xs flex items-center gap-1 cursor-pointer">
                <i class="fa-solid fa-sliders text-[10px]"></i> Configure
            </button>
        </div>

        {{-- Uptime Configuration Modal --}}
        <template x-teleport="body">
            <div x-show="uptimeModalOpen"
                 x-cloak
                 @keydown.escape.window="uptimeModalOpen = false"
                 class="fixed inset-0 z-50 overflow-y-auto"
                 role="dialog"
                 aria-modal="true"
                 style="display: none;">
                <div class="fixed inset-0 bg-black/50 backdrop-blur-xs transition-opacity"
                     @click="uptimeModalOpen = false"></div>

                <div class="flex min-h-full items-center justify-center p-4">
                    <div class="relative w-full max-w-2xl rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] shadow-2xl p-6 transition-all"
                         @click.stop>
                        {{-- Modal Header --}}
                        <div class="flex items-center justify-between pb-4 border-b border-[var(--color-border-light)] mb-4">
                            <div class="flex items-center gap-2.5">
                                <div class="w-9 h-9 rounded-xl bg-[var(--color-surface-alt)] text-[var(--color-ink-muted)] flex items-center justify-center shrink-0">
                                    <i class="fa-solid fa-heart-pulse text-base"></i>
                                </div>
                                <div>
                                    <h3 class="font-display font-semibold text-base text-[var(--color-ink-strong)]">
                                        Uptime Monitoring &amp; Alerts
                                    </h3>
                                    <p class="text-xs text-[var(--color-ink-muted)] font-data">
                                        {{ $site->domain }}
                                    </p>
                                </div>
                            </div>
                            <button type="button"
                                    @click="uptimeModalOpen = false"
                                    class="w-8 h-8 rounded-full flex items-center justify-center text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] cursor-pointer"
                                    aria-label="Close modal">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>

                        {{-- Tab Navigation --}}
                        <div class="flex items-center gap-1.5 border-b border-[var(--color-border-light)] pb-2 mb-4 text-xs">
                            <button type="button"
                                    @click="uptimeActiveTab = 'probe'"
                                    class="px-3 py-1.5 rounded-lg font-medium transition-colors flex items-center gap-1.5 cursor-pointer"
                                    :class="uptimeActiveTab === 'probe' ? 'bg-[var(--color-surface-alt)] text-[var(--color-ink-strong)] font-semibold' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)]'">
                                <i class="fa-solid fa-satellite-dish text-[10px]"></i>
                                Probe &amp; Checks
                            </button>
                            <button type="button"
                                    @click="uptimeActiveTab = 'outage'"
                                    class="px-3 py-1.5 rounded-lg font-medium transition-colors flex items-center gap-1.5 cursor-pointer"
                                    :class="uptimeActiveTab === 'outage' ? 'bg-[var(--color-surface-alt)] text-[var(--color-ink-strong)] font-semibold' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)]'">
                                <i class="fa-solid fa-shield-halved text-[10px]"></i>
                                Outage &amp; SLA
                                @if ($site->isUptimeIgnored())
                                    <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                                @endif
                            </button>
                            <button type="button"
                                    @click="uptimeActiveTab = 'subscribers'"
                                    class="px-3 py-1.5 rounded-lg font-medium transition-colors flex items-center gap-1.5 cursor-pointer"
                                    :class="uptimeActiveTab === 'subscribers' ? 'bg-[var(--color-surface-alt)] text-[var(--color-ink-strong)] font-semibold' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)]'">
                                <i class="fa-solid fa-users text-[10px]"></i>
                                Alert Subscribers
                                <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-[var(--color-surface-alt)] text-[var(--color-ink-soft)] font-mono font-medium">
                                    {{ $siteSubscribers->count() }}
                                </span>
                            </button>
                        </div>

                        {{-- Tab 1: Probe & Checks --}}
                        <div x-show="uptimeActiveTab === 'probe'" class="space-y-4">
                            <div class="p-3.5 rounded-xl border border-[var(--color-border-light)] bg-[var(--color-surface-alt)]/40 space-y-3 text-xs">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <div class="font-semibold text-xs text-[var(--color-ink-strong)] flex items-center gap-1.5">
                                            <i class="fa-solid fa-satellite-dish text-emerald-600"></i>
                                            5-Minute Health Probe
                                        </div>
                                        <div class="text-[11px] text-[var(--color-ink-muted)] mt-0.5">
                                            Periodic automated HTTP GET requests to verify site responsiveness.
                                        </div>
                                    </div>
                                    @if (auth()->user()?->isAdmin())
                                    <form method="POST" action="{{ route('sites.uptime-monitoring.toggle', $site) }}">
                                        @csrf
                                        <input type="hidden" name="enabled" value="{{ $site->uptime_monitoring_enabled ? '0' : '1' }}">
                                        <button type="submit" class="btn-pill-nav text-xs flex items-center gap-1.5">
                                            @if ($site->uptime_monitoring_enabled)
                                                <i class="fa-solid fa-toggle-on text-emerald-600"></i> Enabled
                                            @else
                                                <i class="fa-solid fa-toggle-off text-gray-400"></i> Disabled
                                            @endif
                                        </button>
                                    </form>
                                    @endif
                                </div>
                            </div>

                            <form method="POST" action="{{ route('sites.uptime-keyword.update', $site) }}" class="p-3.5 rounded-xl border border-[var(--color-border-light)] bg-[var(--color-surface-alt)]/40 space-y-2 text-xs">
                                @csrf
                                @method('PATCH')
                                <div>
                                    <label class="block text-xs font-semibold text-[var(--color-ink-strong)]">Required homepage keyword</label>
                                    <p class="text-[11px] text-[var(--color-ink-muted)] mt-0.5">Optional text verification. A 200 OK that does not contain this string is treated as down.</p>
                                </div>
                                <div class="flex items-center gap-2">
                                    <input type="text" name="uptime_require_keyword" maxlength="120" value="{{ $site->uptime_require_keyword }}"
                                           placeholder="e.g. Acme Corp"
                                           class="px-2.5 py-1.5 rounded-lg border border-[var(--color-border)] text-xs flex-1 bg-[var(--color-surface)] text-[var(--color-ink-strong)] focus:outline-none focus:border-[var(--color-brand)]">
                                    <button type="submit" class="btn-primary text-xs py-1.5 px-3">Save Keyword</button>
                                </div>
                            </form>

                            <form method="POST" action="{{ route('sites.uptime-body-check.toggle', $site) }}" class="p-3.5 rounded-xl border border-[var(--color-border-light)] bg-[var(--color-surface-alt)]/40 space-y-2 text-xs">
                                @csrf
                                <input type="hidden" name="skip" value="{{ $site->uptime_skip_body_check ? '0' : '1' }}">
                                <div>
                                    <div class="flex items-center justify-between">
                                        <div class="font-semibold text-xs text-[var(--color-ink-strong)]">White-screen body check</div>
                                        <span class="status-pill {{ $site->uptime_skip_body_check ? 'status-yellow' : 'status-green' }} text-[10px]">
                                            {{ $site->uptime_skip_body_check ? 'Skipped' : 'Enforced' }}
                                        </span>
                                    </div>
                                    <p class="text-[11px] text-[var(--color-ink-muted)] mt-1 leading-relaxed">
                                        A 200 OK with near-empty visible text, or one showing a PHP fatal error or WordPress's
                                        "critical error" page, is normally treated as down. Skipping turns off both checks. Use it for sites
                                        that are legitimately near-blank on a logged-out request (a static parked page, a JS-rendered SPA shell,
                                        or a gated/private homepage) or that print error-like text on purpose. A required keyword, if set, is
                                        still enforced.
                                    </p>
                                </div>
                                <div class="pt-1">
                                    <button type="submit" class="btn-pill-nav text-xs flex items-center gap-1.5">
                                        @if ($site->uptime_skip_body_check)
                                            <i class="fa-solid fa-toggle-on text-amber-600"></i> Body check skipped &mdash; re-enable enforcement
                                        @else
                                            <i class="fa-solid fa-toggle-off text-gray-400"></i> Skip body check for this site
                                        @endif
                                    </button>
                                </div>
                            </form>
                        </div>

                        {{-- Tab 2: Outage Classification & Silencing --}}
                        <div x-show="uptimeActiveTab === 'outage'" class="space-y-4" style="display: none;">
                            @if (auth()->user()?->isAdmin())
                            <form method="POST" action="{{ route('sites.uptime-ignore.toggle', $site) }}" class="space-y-3">
                                @csrf
                                @if ($site->isUptimeIgnored())
                                    <input type="hidden" name="ignore" value="0">
                                    <div class="p-3.5 rounded-xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-700 dark:text-amber-300">
                                        <div class="font-semibold flex items-center gap-1.5 text-sm">
                                            <i class="fa-solid fa-shield-halved text-amber-500"></i>
                                            {{ $site->isUptimeSlaExempt() ? 'SLA Protected (Not Our Fault)' : 'Alerts Silenced' }}
                                        </div>
                                        @if ($site->uptime_ignore_reason)
                                            <div class="text-xs mt-1 text-amber-600 dark:text-amber-400 font-data">{{ $site->uptime_ignore_reason }}</div>
                                        @endif
                                        <p class="text-[11px] text-[var(--color-ink-muted)] mt-2">
                                            Outage alerting is currently suppressed for this site. Click below to resume normal alert routing.
                                        </p>
                                    </div>
                                    <button type="submit" class="btn-primary text-xs flex items-center gap-1.5 py-1.5 px-3">
                                        <i class="fa-solid fa-bell"></i> Stop ignoring &amp; reset SLA exemption
                                    </button>
                                @else
                                    <input type="hidden" name="ignore" value="1">
                                    <div class="p-3.5 rounded-xl border border-[var(--color-border-light)] bg-[var(--color-surface-alt)]/50 space-y-3 text-xs">
                                        <div>
                                            <div class="font-semibold text-xs text-[var(--color-ink-strong)]">Outage Classification</div>
                                            <p class="text-[11px] text-[var(--color-ink-muted)] mt-0.5">
                                                Select how current downtime should be treated for alert dispatch and SLA metrics.
                                            </p>
                                        </div>
                                        <div class="space-y-2">
                                            <label class="flex items-start gap-2.5 p-2 rounded-lg bg-[var(--color-surface)] border border-[var(--color-border-light)] cursor-pointer">
                                                <input type="radio" name="is_sla_exempt" value="1" checked class="mt-0.5">
                                                <div>
                                                    <span class="font-semibold text-amber-600 dark:text-amber-400">Not Our Fault (SLA Exempt)</span>
                                                    <p class="text-[11px] text-[var(--color-ink-muted)] mt-0.5">Exclude downtime from uptime ratings and fleet SLA (client DNS, expired domain, client request, etc.)</p>
                                                </div>
                                            </label>
                                            <label class="flex items-start gap-2.5 p-2 rounded-lg bg-[var(--color-surface)] border border-[var(--color-border-light)] cursor-pointer">
                                                <input type="radio" name="is_sla_exempt" value="0" class="mt-0.5">
                                                <div>
                                                    <span class="font-semibold text-[var(--color-ink-strong)]">Legit Outage</span>
                                                    <p class="text-[11px] text-[var(--color-ink-muted)] mt-0.5">Silence alerts only; downtime still counts against uptime record</p>
                                                </div>
                                            </label>
                                        </div>

                                        <div class="space-y-2 pt-2 border-t border-[var(--color-border-light)]">
                                            <label class="block text-[11px] font-medium text-[var(--color-ink-soft)] uppercase tracking-wide">Exemption Reason</label>
                                            <select name="exemption_reason" class="w-full px-2.5 py-1.5 rounded-lg border border-[var(--color-border)] text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                                                <option value="client_dns">Client DNS / Nameserver change</option>
                                                <option value="domain_expired">Domain expired / Registrar hold</option>
                                                <option value="third_party">Third-party / Upstream outage</option>
                                                <option value="client_requested">Client requested downtime</option>
                                                <option value="other">Other (not our fault)</option>
                                            </select>
                                            <div>
                                                <input type="text" name="reason" maxlength="255" placeholder="Reason / notes (optional)"
                                                       class="w-full px-2.5 py-1.5 rounded-lg border border-[var(--color-border)] text-xs focus:outline-none focus:border-[var(--color-brand)] bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                                            </div>
                                            <div class="pt-1">
                                                <button type="submit" class="btn-primary text-xs flex items-center gap-1.5 py-1.5 px-3">
                                                    <i class="fa-solid fa-shield-halved text-amber-300"></i> Silence Alerts &amp; Apply Exemption
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            </form>
                            @endif
                        </div>

                        {{-- Tab 3: Alert Subscribers --}}
                        <div x-show="uptimeActiveTab === 'subscribers'" class="space-y-4" style="display: none;">
                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <div class="font-semibold text-xs text-[var(--color-ink-strong)]">
                                        Client Alert Subscribers ({{ $siteSubscribers->count() }})
                                    </div>
                                    <a href="{{ route('settings.notifications.index') }}" class="text-[11px] text-[var(--color-primary-600)] hover:underline flex items-center gap-1" target="_blank">
                                        Manage all recipients &rarr;
                                    </a>
                                </div>
                                <p class="text-[11px] text-[var(--color-ink-muted)] leading-relaxed">
                                    Client contacts who receive non-technical outage and recovery notices for this site.
                                </p>
                            </div>

                            @if ($siteSubscribers->isEmpty())
                                <div class="p-4 rounded-xl bg-[var(--color-surface-alt)]/50 border border-[var(--color-border-light)] text-xs text-[var(--color-ink-soft)] text-center">
                                    No client contacts subscribed to alerts for this site yet.
                                </div>
                            @else
                                <ul class="space-y-2 max-h-56 overflow-y-auto pr-1">
                                    @foreach ($siteSubscribers as $sub)
                                        <li class="flex items-center justify-between gap-3 p-2.5 rounded-xl bg-[var(--color-surface-alt)]/50 border border-[var(--color-border-light)] text-xs">
                                            <div class="min-w-0">
                                                <div class="font-semibold text-[var(--color-ink-strong)] truncate">
                                                    {{ $sub->name }}
                                                    @if ($sub->company)
                                                        <span class="text-[11px] text-[var(--color-ink-soft)] font-normal">({{ $sub->company }})</span>
                                                    @endif
                                                </div>
                                                <div class="flex items-center gap-3 text-[11px] text-[var(--color-ink-muted)] font-data mt-0.5">
                                                    @if ($sub->notify_sms && $sub->phone)
                                                        <span title="SMS enabled" class="inline-flex items-center gap-1">
                                                            <i class="fa-solid fa-mobile-screen text-sky-500"></i> {{ $sub->phone }}
                                                        </span>
                                                    @endif
                                                    @if ($sub->notify_email && $sub->resolvedEmail())
                                                        <span title="Email enabled" class="inline-flex items-center gap-1">
                                                            <i class="fa-solid fa-envelope text-violet-500"></i> {{ $sub->resolvedEmail() }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                            @if (auth()->user()?->isAdmin())
                                            <form method="POST" action="{{ route('sites.notifications.sync', $site) }}" class="shrink-0"
                                                  data-confirm="Unsubscribe {{ $sub->name }} from {{ $site->domain }}?"
                                                  data-confirm-btn="Unsubscribe"
                                                  data-confirm-variant="danger">
                                                @csrf
                                                @foreach ($siteSubscribers as $otherSub)
                                                    @if ($otherSub->id !== $sub->id)
                                                        <input type="hidden" name="recipient_ids[]" value="{{ $otherSub->id }}">
                                                    @endif
                                                @endforeach
                                                <button type="submit" class="text-[var(--color-ink-soft)] hover:text-[var(--color-status-red)] text-xs p-1 cursor-pointer" title="Unsubscribe {{ $sub->name }}">
                                                    <i class="fa-solid fa-xmark"></i>
                                                </button>
                                            </form>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            {{-- Attach Existing Subscriber --}}
                            @php
                                $unattached = $availableClientRecipients->whereNotIn('id', $siteSubscribers->pluck('id'));
                            @endphp
                            @if ($unattached->isNotEmpty())
                                @if (auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('sites.notifications.sync', $site) }}" class="flex items-center gap-2 pt-2 border-t border-[var(--color-border-light)]">
                                    @csrf
                                    @foreach ($siteSubscribers as $existing)
                                        <input type="hidden" name="recipient_ids[]" value="{{ $existing->id }}">
                                    @endforeach
                                    <select name="recipient_ids[]" class="text-xs px-2.5 py-1.5 rounded-lg border border-[var(--color-border)] flex-1 bg-[var(--color-surface)] text-[var(--color-ink-strong)]" required>
                                        <option value="">Attach existing contact...</option>
                                        @foreach ($unattached as $avail)
                                            <option value="{{ $avail->id }}">
                                                {{ $avail->name }} {{ $avail->company ? "({$avail->company})" : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn-primary text-xs py-1.5 px-3 shrink-0 font-medium">
                                        <i class="fa-solid fa-plus text-[10px]"></i> Attach Contact
                                    </button>
                                </form>
                                @endif
                            @endif

                            {{-- Quick Add New Client Contact --}}
                            <details class="text-xs pt-2 border-t border-[var(--color-border-light)]">
                                <summary class="text-xs text-[var(--color-primary-600)] hover:underline cursor-pointer flex items-center gap-1 font-medium">
                                    <i class="fa-solid fa-user-plus text-[10px]"></i> Quick add new contact
                                </summary>
                                @if (auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('sites.notifications.store', $site) }}" class="mt-2.5 p-3 rounded-xl border border-[var(--color-border-light)] bg-[var(--color-surface-alt)]/50 space-y-2.5">
                                    @csrf
                                    <div>
                                        <span class="text-[10px] text-[var(--color-ink-soft)] block uppercase font-medium mb-0.5">Contact Name</span>
                                        <input type="text" name="name" placeholder="e.g. John Doe" class="text-xs px-2.5 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded-lg w-full text-[var(--color-ink-strong)]" required>
                                    </div>
                                    <div>
                                        <span class="text-[10px] text-[var(--color-ink-soft)] block uppercase font-medium mb-0.5">Company (optional)</span>
                                        <input type="text" name="company" placeholder="e.g. Acme Corp" class="text-xs px-2.5 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded-lg w-full text-[var(--color-ink-strong)]">
                                    </div>
                                    <div>
                                        <span class="text-[10px] text-[var(--color-ink-soft)] block uppercase font-medium mb-0.5">Phone (E.164)</span>
                                        <input type="text" name="phone" placeholder="+1..." class="text-xs px-2.5 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded-lg w-full font-data text-[var(--color-ink-strong)]" pattern="\+\d{8,15}">
                                    </div>
                                    <div>
                                        <span class="text-[10px] text-[var(--color-ink-soft)] block uppercase font-medium mb-0.5">Email Address</span>
                                        <input type="email" name="email" placeholder="contact@example.com" class="text-xs px-2.5 py-1.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded-lg w-full font-data text-[var(--color-ink-strong)]">
                                    </div>
                                    <div class="space-y-1.5 pt-1.5 border-t border-[var(--color-border-light)] text-[11px]">
                                        <label class="flex items-center gap-1.5 cursor-pointer">
                                            <input type="checkbox" name="notify_sms" value="1" checked>
                                            <span class="text-[var(--color-ink)]">Send SMS alerts</span>
                                        </label>
                                        <label class="flex items-center gap-1.5 cursor-pointer">
                                            <input type="checkbox" name="notify_email" value="1" checked>
                                            <span class="text-[var(--color-ink)]">Send Email alerts</span>
                                        </label>
                                    </div>
                                    <button type="submit" class="btn-primary text-xs w-full justify-center py-1.5">
                                        Save &amp; Subscribe to {{ $site->domain }}
                                    </button>
                                </form>
                                @endif
                            </details>
                        </div>

                        {{-- Modal Footer --}}
                        <div class="mt-6 pt-4 border-t border-[var(--color-border-light)] flex items-center justify-between">
                            <span class="text-xs text-[var(--color-ink-muted)]">
                                Probe: <strong class="{{ $site->uptime_monitoring_enabled ? 'text-emerald-600' : 'text-[var(--color-ink-soft)]' }}">{{ $site->uptime_monitoring_enabled ? 'Probing' : 'Disabled' }}</strong>
                            </span>
                            <button type="button"
                                    @click="uptimeModalOpen = false"
                                    class="btn-primary text-xs py-1.5 px-4 cursor-pointer">
                                Done
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>

    {{-- Card 7: Site Status (Active / Inactive) --}}
    <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
         id="status-card"
         data-card-id="status"
         @dragover.prevent="onDragOver($event, 'status')"
         @dragleave="onDragLeave($event)"
         @drop="onDrop($event, 'status')"
         :class="{
             'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'status',
             'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'status' && draggedCard !== 'status'
         }">
        <div>
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                    <i class="fa-solid fa-circle-nodes text-[var(--color-ink-muted)]"></i>
                    Site status
                </h3>
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    @if ($site->is_inactive)
                        <span class="status-pill status-unknown text-[10px]"><span class="status-dot"></span> Inactive</span>
                    @else
                        <span class="status-pill status-green text-[10px]"><span class="status-dot"></span> Active</span>
                    @endif
                    <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                        <button type="button"
                                @click="moveCard('status', -1)"
                                :disabled="order.indexOf('status') === 0"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card earlier"
                                aria-label="Move card earlier">
                            <i class="fa-solid fa-arrow-up text-[9px]"></i>
                        </button>
                        <button type="button"
                                @click="moveCard('status', 1)"
                                :disabled="order.indexOf('status') === order.length - 1"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card later"
                                aria-label="Move card later">
                            <i class="fa-solid fa-arrow-down text-[9px]"></i>
                        </button>
                        <div draggable="true"
                             @dragstart.stop="onDragStart($event, 'status')"
                             @dragend="onDragEnd()"
                             class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                             title="Drag to reorder"
                             aria-label="Drag to reorder">
                            <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>

            <p class="text-xs text-[var(--color-ink-muted)] mb-3 leading-relaxed">
                @if ($site->is_inactive)
                    Site is winding down. Routine maintenance alerts are silenced, but active incidents still alert.
                @else
                    Site is fully active. All health checks, issues, and maintenance alerts fire normally.
                @endif
            </p>

            @if ($site->is_inactive && $site->inactive_reason)
                <div class="p-2 rounded bg-[var(--color-surface-alt)]/60 text-[11px] text-[var(--color-ink-muted)] italic mb-3 truncate" title="{{ $site->inactive_reason }}">
                    "{{ $site->inactive_reason }}"
                </div>
            @endif

            @if (auth()->user()?->isAdmin())
            <form method="POST" action="{{ route('sites.inactive.toggle', $site) }}" class="space-y-2">
                @csrf
                @if ($site->is_inactive)
                    <input type="hidden" name="inactive" value="0">
                    <button type="submit" class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5">
                        <i class="fa-solid fa-sun text-amber-500"></i> Reactivate site
                    </button>
                @else
                    <input type="hidden" name="inactive" value="1">
                    <div class="space-y-1.5">
                        <input type="text" name="reason" maxlength="255" placeholder="Reason (e.g. client winding down)"
                               class="w-full px-2 py-1 rounded border border-[var(--color-border)] text-xs focus:outline-none focus:border-[var(--color-brand)]">
                        <button type="submit" class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5">
                            <i class="fa-solid fa-moon text-indigo-500"></i> Mark inactive
                        </button>
                    </div>
                @endif
            </form>
            @endif
        </div>

        <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
            <span class="text-[var(--color-ink-muted)]">Fleet Visibility</span>
            <span class="text-[var(--color-ink-soft)]">Always searchable</span>
        </div>
    </div>

    {{-- Card 8: Companion Plugin --}}
    <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
         id="companion-card"
         data-card-id="companion"
         @dragover.prevent="onDragOver($event, 'companion')"
         @dragleave="onDragLeave($event)"
         @drop="onDrop($event, 'companion')"
         :class="{
             'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'companion',
             'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'companion' && draggedCard !== 'companion'
         }">
        <div>
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                    <i class="fa-solid fa-puzzle-piece text-[var(--color-ink-muted)]"></i>
                    {{ $site->isRenegade() ? 'Clockwork Renegade' : 'Companion mu-plugin' }}
                </h3>
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    @if ($site->companion_installed)
                        <span class="status-pill status-green text-[10px]"><span class="status-dot"></span> v{{ $site->companion_version }}</span>
                    @else
                        <span class="status-pill status-unknown text-[10px]"><span class="status-dot"></span> Not installed</span>
                    @endif
                    <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                        <button type="button"
                                @click="moveCard('companion', -1)"
                                :disabled="order.indexOf('companion') === 0"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card earlier"
                                aria-label="Move card earlier">
                            <i class="fa-solid fa-arrow-up text-[9px]"></i>
                        </button>
                        <button type="button"
                                @click="moveCard('companion', 1)"
                                :disabled="order.indexOf('companion') === order.length - 1"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card later"
                                aria-label="Move card later">
                            <i class="fa-solid fa-arrow-down text-[9px]"></i>
                        </button>
                        <div draggable="true"
                             @dragstart.stop="onDragStart($event, 'companion')"
                             @dragend="onDragEnd()"
                             class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                             title="Drag to reorder"
                             aria-label="Drag to reorder">
                            <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-1.5 mb-3">
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Edition:</span>
                    <span class="font-medium text-[var(--color-ink-strong)]">
                        {{ $site->isRenegade() ? 'Renegade (WordPress.org)' : 'Companion (Private mu-plugin)' }}
                    </span>
                </div>
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Status:</span>
                    <span class="font-medium text-[var(--color-ink-strong)]">
                        @if ($site->companion_installed)
                            Installed & Active
                        @else
                            Not installed
                        @endif
                    </span>
                </div>
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Last seen:</span>
                    <span class="text-[var(--color-ink-strong)]">
                        {{ $site->companion_last_seen_at?->diffForHumans() ?? 'never' }}
                    </span>
                </div>
                @php $companionTlsVerify = (bool) ($site->companion_tls_verify ?? true); @endphp
                <div class="flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]"
                          title="Whether Control validates this site's TLS certificate on Companion calls. Turn it off only for an origin whose certificate chain is incomplete; SSO and secret rotation over HTTP are unavailable while it is off.">
                        TLS certificate:
                    </span>
                    <span class="flex items-center gap-2">
                        <span class="font-medium {{ $companionTlsVerify ? 'text-[var(--color-ink-strong)]' : 'text-amber-600' }}">
                            {{ $companionTlsVerify ? 'Verified' : 'Not verified' }}
                        </span>
                        @if (auth()->user()?->isAdmin())
                            <form method="POST" action="{{ route('sites.companion.tls-verify', $site) }}" class="inline"
                                  @if ($companionTlsVerify) onsubmit="return confirm('Turn off TLS certificate verification for Companion calls to this site? SSO and secret rotation over HTTP will be unavailable until it is back on.');" @endif>
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="verify" value="{{ $companionTlsVerify ? 0 : 1 }}">
                                <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2">
                                    {{ $companionTlsVerify ? 'Turn off' : 'Turn on' }}
                                </button>
                            </form>
                        @endif
                    </span>
                </div>
            </div>

            @if ($site->companion_installed)
                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-2 mb-3">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)] flex items-center gap-1.5">
                            <i class="fa-solid fa-shield-halved text-blue-600 text-[10px]"></i> Gatekeeper:
                        </span>
                        <div class="flex items-center gap-2">
                            @if ($site->gatekeeperEnabled())
                                <span class="text-emerald-600 font-medium text-[11px] flex items-center gap-1">
                                    <i class="fa-solid fa-circle-check text-[10px]"></i> On
                                </span>
                                @if (auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="inline">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="enabled" value="0">
                                    <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2 text-[var(--color-ink-muted)] hover:text-rose-600" title="Turn Gatekeeper off for this site">
                                        Disable
                                    </button>
                                </form>
                                @endif
                            @else
                                <span class="text-[var(--color-ink-soft)] text-[11px]">Off</span>
                                @if (auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="inline">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="enabled" value="1">
                                    <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2 text-emerald-600 hover:text-emerald-700 font-medium" title="Turn Gatekeeper on for this site">
                                        <i class="fa-solid fa-power-off text-[9px]"></i> Enable
                                    </button>
                                </form>
                                @endif
                            @endif
                            <a href="#gatekeeper-card" class="text-[10px] text-blue-600 hover:underline" title="Configure Gatekeeper">
                                Settings &rarr;
                            </a>
                        </div>
                    </div>

                    @php
                        $caps = is_array($site->companion_capabilities) ? $site->companion_capabilities : [];
                        $hasSso = in_array('sso', $caps, true);
                    @endphp
                    @if ($hasSso)
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="text-[var(--color-ink-muted)] flex items-center gap-1.5">
                                <i class="fa-solid fa-key text-amber-600 text-[10px]"></i> Admin SSO:
                            </span>
                            <form method="POST" action="{{ route('sites.companion.sso', $site) }}" target="_blank" class="inline">
                                @csrf
                                <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2 text-indigo-600 hover:text-indigo-800 flex items-center gap-1" title="Log directly into WordPress admin as an administrator">
                                    <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i> Launch SSO
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            @endif

            <div class="space-y-2">
                @if ($site->companion_installed)
                    <button type="button"
                            id="companion-push-update-btn"
                            class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5"
                            data-url="{{ route('sites.companion.push-update', $site) }}"
                            title="Force-refresh snapshot and push fresh backups report">
                        <i class="fa-solid fa-rotate"></i> Push update
                    </button>
                @endif

                @if ($site->host()->supports(\Modules\Core\Contracts\HostingProvider::CAP_COMPANION))
                    @if (auth()->user()?->isAdmin())
                    <button type="button"
                            id="companion-install-btn"
                            class="btn-pill-nav text-xs w-full justify-center flex items-center gap-1.5"
                            data-url="{{ route('sites.contact-form.install-companion', $site) }}"
                            title="Install or upgrade Clockwork Companion over SSH">
                        <i class="fa-solid fa-download"></i>
                        {{ $site->companion_installed ? 'Reinstall Companion' : 'Install Companion' }}
                    </button>
                    @endif
                @else
                    <div class="text-[10px] text-[var(--color-ink-soft)] text-center">
                        <i class="fa-solid fa-circle-info"></i> Install unavailable ({{ $site->host()->label() }} View-Only)
                    </div>
                @endif
            </div>

            <div id="companion-install-result" class="hidden text-xs mt-2"></div>
            <div id="companion-push-update-result" class="hidden text-xs mt-2"></div>
        </div>

        <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between text-[11px]">
            <a href="{{ route('settings.companion.index') }}" class="text-[11px] text-[var(--color-ink-muted)] hover:text-violet-600 flex items-center gap-1" title="Fleet Companion branding, reports, and email settings">
                <i class="fa-solid fa-gear text-[10px]"></i> Companion Settings
            </a>
            <span class="text-[var(--color-ink-soft)] font-mono text-[10px]">mu-plugin</span>
        </div>
    </div>

    {{-- Card 9: Contact Form Testing --}}
    @if ($site->isCarePlanActive() && app(\Modules\Core\ModuleStateResolver::class)->isEnabled('contact-forms'))
        <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
             id="forms-card"
             data-card-id="forms"
             @dragover.prevent="onDragOver($event, 'forms')"
             @dragleave="onDragLeave($event)"
             @drop="onDrop($event, 'forms')"
             :class="{
                 'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'forms',
                 'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'forms' && draggedCard !== 'forms'
             }">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                        <i class="fa-solid fa-envelope-circle-check text-[var(--color-ink-muted)]"></i>
                        Contact forms
                    </h3>
                    <div class="flex items-center gap-1.5 flex-shrink-0">
                        <span class="status-pill status-green text-[10px]">
                            <span class="status-dot"></span> Dedicated Tab
                        </span>
                        <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                            <button type="button"
                                    @click="moveCard('forms', -1)"
                                    :disabled="order.indexOf('forms') === 0"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card earlier"
                                    aria-label="Move card earlier">
                                <i class="fa-solid fa-arrow-up text-[9px]"></i>
                            </button>
                            <button type="button"
                                    @click="moveCard('forms', 1)"
                                    :disabled="order.indexOf('forms') === order.length - 1"
                                    class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                    title="Move card later"
                                    aria-label="Move card later">
                                <i class="fa-solid fa-arrow-down text-[9px]"></i>
                            </button>
                            <div draggable="true"
                                 @dragstart.stop="onDragStart($event, 'forms')"
                                 @dragend="onDragEnd()"
                                 class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                                 title="Drag to reorder"
                                 aria-label="Drag to reorder">
                                <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <p class="text-xs text-[var(--color-ink-muted)] mb-3 leading-relaxed">
                    Automated synthetic submission tests verify that lead capture and notification delivery work continuously.
                </p>

                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs flex items-center justify-between text-[11px]">
                    <span class="text-[var(--color-ink-muted)]">Max forms:</span>
                    <span class="font-medium text-[var(--color-ink-strong)]">Up to {{ \App\Models\ContactFormTest::MAX_PER_SITE }} forms</span>
                </div>
            </div>

            <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between">
                <span class="text-[11px] text-[var(--color-ink-muted)]">Forms Testing</span>
                <a href="{{ route('sites.show', ['site' => $site, 'tab' => 'forms']) }}" class="btn-pill-nav text-xs font-medium text-indigo-600 hover:text-indigo-800 flex items-center gap-1">
                    Manage forms <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </a>
            </div>
        </div>
    @endif

    {{-- Card 10: Gatekeeper Login Lockouts --}}
    @php
        $siteOverrides = $siteGatekeeper ?? [];
        $hasCustomOverrides = ! empty($siteOverrides);
        $isOverriddenEnabled = isset($siteOverrides['enabled']) && $siteOverrides['enabled'] !== null;
        $effectiveEnabled = $isOverriddenEnabled ? (bool) $siteOverrides['enabled'] : (bool) ($fleetGatekeeper['enabled'] ?? false);
        $effectiveThreshold = $siteOverrides['threshold'] ?? $fleetGatekeeper['threshold'] ?? 4;
        $effectiveLockout = $siteOverrides['lockout_seconds'] ?? $fleetGatekeeper['lockout_seconds'] ?? 1200;
        $effectiveHeadline = $siteOverrides['headline'] ?? $fleetGatekeeper['headline'] ?? 'Too many failed login attempts';
        $effectiveSupportLabel = $siteOverrides['support_label'] ?? $fleetGatekeeper['support_label'] ?? 'IT Helpdesk';
        $effectiveSupportEmail = $siteOverrides['support_email'] ?? $fleetGatekeeper['support_email'] ?? '';
    @endphp
    <div class="card p-5 flex flex-col justify-between h-full transition-all duration-200"
         id="gatekeeper-card"
         data-card-id="gatekeeper"
         @dragover.prevent="onDragOver($event, 'gatekeeper')"
         @dragleave="onDragLeave($event)"
         @drop="onDrop($event, 'gatekeeper')"
         :class="{
             'opacity-40 scale-[0.99] border-dashed border-2 border-[var(--color-brand)] shadow-lg': draggedCard === 'gatekeeper',
             'ring-2 ring-[var(--color-brand)] ring-offset-2 ring-offset-[var(--color-surface)]': dragOverCard === 'gatekeeper' && draggedCard !== 'gatekeeper'
         }">
        <div>
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-display font-semibold text-sm text-[var(--color-ink-strong)] flex items-center gap-2">
                    <i class="fa-solid fa-shield-halved text-[var(--color-ink-muted)]"></i>
                    Login lockouts (Gatekeeper)
                </h3>
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    @if ($hasCustomOverrides)
                        <span class="status-pill status-blue text-[10px]"><span class="status-dot"></span> Custom override</span>
                    @else
                        <span class="status-pill {{ $effectiveEnabled ? 'status-green' : 'status-unknown' }} text-[10px]">
                            <span class="status-dot"></span> Inherit fleet ({{ $effectiveEnabled ? 'On' : 'Off' }})
                        </span>
                    @endif
                    <div class="flex items-center gap-0.5 pl-1.5 border-l border-[var(--color-border-light)] text-[var(--color-ink-muted)]">
                        <button type="button"
                                @click="moveCard('gatekeeper', -1)"
                                :disabled="order.indexOf('gatekeeper') === 0"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card earlier"
                                aria-label="Move card earlier">
                            <i class="fa-solid fa-arrow-up text-[9px]"></i>
                        </button>
                        <button type="button"
                                @click="moveCard('gatekeeper', 1)"
                                :disabled="order.indexOf('gatekeeper') === order.length - 1"
                                class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] disabled:opacity-20 disabled:cursor-not-allowed transition-colors cursor-pointer"
                                title="Move card later"
                                aria-label="Move card later">
                            <i class="fa-solid fa-arrow-down text-[9px]"></i>
                        </button>
                        <div draggable="true"
                             @dragstart.stop="onDragStart($event, 'gatekeeper')"
                             @dragend="onDragEnd()"
                             class="w-5 h-5 rounded flex items-center justify-center text-xs hover:bg-[var(--color-surface-alt)] hover:text-[var(--color-ink-strong)] cursor-grab active:cursor-grabbing transition-colors"
                             title="Drag to reorder"
                             aria-label="Drag to reorder">
                            <i class="fa-solid fa-grip-vertical text-gray-400 text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>

            <p class="text-xs text-[var(--color-ink-muted)] mb-3 leading-relaxed">
                Native login brute-force throttling and custom enterprise lockout page copy.
            </p>

            <div id="gatekeeper-view" class="space-y-2">
                <div class="p-2.5 rounded-lg bg-[var(--color-surface-alt)]/60 text-xs space-y-1.5">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Enforcement:</span>
                        <span class="font-medium {{ $effectiveEnabled ? 'text-emerald-600' : 'text-[var(--color-ink-soft)]' }}">
                            {{ $effectiveEnabled ? 'Active (Locking brute-force)' : 'Disabled' }}
                            @if ($isOverriddenEnabled)
                                <span class="text-[10px] text-[var(--color-ink-soft)]">(Site Override)</span>
                            @else
                                <span class="text-[10px] text-[var(--color-ink-soft)]">(Fleet Policy)</span>
                            @endif
                        </span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Threshold:</span>
                        <span class="font-medium text-[var(--color-ink-strong)]">{{ $effectiveThreshold }} attempts</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Lockout:</span>
                        <span class="font-medium text-[var(--color-ink-strong)]">{{ round($effectiveLockout / 60) }}m duration</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-[var(--color-ink-muted)]">Headline:</span>
                        <span class="font-medium text-[var(--color-ink-strong)] truncate max-w-[160px]" title="{{ $effectiveHeadline }}">{{ $effectiveHeadline }}</span>
                    </div>
                    @if ($effectiveSupportEmail)
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="text-[var(--color-ink-muted)]">Support:</span>
                            <span class="font-medium text-[var(--color-ink-strong)] truncate max-w-[160px]">{{ $effectiveSupportLabel }} &lt;{{ $effectiveSupportEmail }}&gt;</span>
                        </div>
                    @endif
                </div>

                {{-- Quick Policy Action Bar --}}
                <div class="flex items-center justify-between pt-1 pb-1">
                    <span class="text-[11px] text-[var(--color-ink-muted)]">Quick toggle:</span>
                    <div class="flex items-center gap-1.5">
                        @if ($effectiveEnabled)
                            @if (auth()->user()?->isAdmin())
                            <form method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="inline">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="enabled" value="0">
                                <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2 text-rose-600 hover:text-rose-700" title="Force-disable Gatekeeper on this site">
                                    <i class="fa-solid fa-power-off text-[9px]"></i> Force Disable
                                </button>
                            </form>
                            @endif
                        @else
                            @if (auth()->user()?->isAdmin())
                            <form method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="inline">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="enabled" value="1">
                                <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2 text-emerald-600 hover:text-emerald-700 font-medium" title="Force-enable Gatekeeper on this site">
                                    <i class="fa-solid fa-shield-halved text-[9px]"></i> Force Enable
                                </button>
                            </form>
                            @endif
                        @endif
                        @if ($isOverriddenEnabled)
                            @if (auth()->user()?->isAdmin())
                            <form method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="inline">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="enabled" value="default">
                                <button type="submit" class="btn-pill-nav text-[10px] py-0.5 px-2 text-[var(--color-ink-soft)] hover:text-[var(--color-ink)]" title="Reset site to inherit fleet default ({{ ($fleetGatekeeper['enabled'] ?? false) ? 'Enabled' : 'Disabled' }})">
                                    Inherit Fleet
                                </button>
                            </form>
                            @endif
                        @endif
                    </div>
                </div>
            </div>

            @if (auth()->user()?->isAdmin())
            <form id="gatekeeper-form" method="POST" action="{{ route('sites.gatekeeper.update', $site) }}" class="hidden space-y-2.5 text-xs">
                @csrf
                @method('PATCH')

                <div>
                    <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Policy Mode</label>
                    <select name="enabled" class="block w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                        <option value="default" @selected(! isset($siteOverrides['enabled']) || $siteOverrides['enabled'] === null)>Inherit Fleet Default ({{ ($fleetGatekeeper['enabled'] ?? false) ? 'Enabled' : 'Disabled' }})</option>
                        <option value="1" @selected(isset($siteOverrides['enabled']) && $siteOverrides['enabled'] === true)>Force Enable on Site</option>
                        <option value="0" @selected(isset($siteOverrides['enabled']) && $siteOverrides['enabled'] === false)>Force Disable on Site</option>
                    </select>
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Threshold</label>
                        <input type="number" name="threshold" min="3" max="20"
                               placeholder="Fleet: {{ $fleetGatekeeper['threshold'] ?? 4 }}"
                               value="{{ $siteOverrides['threshold'] ?? '' }}"
                               class="w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Lockout (sec)</label>
                        <input type="number" name="lockout_seconds" min="60" max="86400"
                               placeholder="Fleet: {{ $fleetGatekeeper['lockout_seconds'] ?? 1200 }}"
                               value="{{ $siteOverrides['lockout_seconds'] ?? '' }}"
                               class="w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                    </div>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Custom Headline</label>
                    <input type="text" name="headline" maxlength="255"
                           placeholder="Fleet: {{ $fleetGatekeeper['headline'] ?? '' }}"
                           value="{{ $siteOverrides['headline'] ?? '' }}"
                           class="w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Custom Body Text</label>
                    <input type="text" name="body" maxlength="1000"
                           placeholder="Fleet: {{ $fleetGatekeeper['body'] ?? '' }}"
                           value="{{ $siteOverrides['body'] ?? '' }}"
                           class="w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                    <span class="text-[10px] text-[var(--color-ink-soft)]">Supports <code>{duration}</code>. Empty = inherit fleet.</span>
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Support Label</label>
                        <input type="text" name="support_label" maxlength="100"
                               placeholder="Fleet: {{ $fleetGatekeeper['support_label'] ?? '' }}"
                               value="{{ $siteOverrides['support_label'] ?? '' }}"
                               class="w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                    </div>
                    <div>
                        <label class="block text-[10px] uppercase font-medium tracking-wide text-[var(--color-ink-soft)] mb-0.5">Support Email</label>
                        <input type="email" name="support_email" maxlength="255"
                               placeholder="Fleet: {{ $fleetGatekeeper['support_email'] ?? '' }}"
                               value="{{ $siteOverrides['support_email'] ?? '' }}"
                               class="w-full border border-[var(--color-border-light)] rounded px-2 py-1 text-xs bg-[var(--color-surface)] text-[var(--color-ink-strong)]">
                    </div>
                </div>

                <div class="flex items-center justify-between pt-1">
                    <button type="submit" class="btn-primary text-xs">Save Overrides</button>
                    <button type="button" id="gatekeeper-cancel-toggle" class="btn-pill-nav text-xs">Cancel</button>
                </div>
            </form>
            @endif
        </div>

        <div class="mt-4 pt-3 border-t border-[var(--color-border-light)] flex items-center justify-between">
            <div class="flex items-center gap-3">
                @if (auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('sites.gatekeeper.push', $site) }}" class="inline">
                    @csrf
                    <button type="submit" class="text-xs text-[var(--color-ink-soft)] hover:text-[var(--color-ink)] flex items-center gap-1"
                            title="Push current effective Gatekeeper settings to this site immediately">
                        <i class="fa-solid fa-arrows-rotate text-[10px]"></i> Push to site
                    </button>
                </form>
                @endif
                <a href="{{ route('settings.gatekeeper.index') }}" class="text-[11px] text-[var(--color-ink-soft)] hover:text-blue-600 flex items-center gap-1" title="Fleet-wide Gatekeeper policy settings">
                    <i class="fa-solid fa-globe text-[10px]"></i> Fleet Policy
                </a>
            </div>
            @if (auth()->user()?->isAdmin())
            <button type="button" id="gatekeeper-edit-toggle" class="btn-pill-nav text-xs flex items-center gap-1">
                <i class="fa-solid fa-pen-to-square text-[10px]"></i> Edit Overrides
            </button>
            @endif
        </div>
    </div>
</div>
</div>

{{-- Archiving a site is admin-only. --}}
@if (auth()->user()?->isAdmin())
{{-- Danger Zone: Remove from Monitoring --}}
<div class="card p-5 border border-[var(--color-status-red)]/30 bg-rose-50/10 mb-8">
    <div class="flex items-start justify-between gap-4 flex-wrap">
        <div class="max-w-xl">
            <h3 class="font-display text-base font-semibold text-[var(--color-ink-strong)] flex items-center gap-2 mb-1">
                <i class="fa-solid fa-triangle-exclamation text-[var(--color-status-red)]"></i>
                Remove from monitoring
            </h3>
            <p class="text-xs text-[var(--color-ink-muted)] leading-relaxed">
                @if ($site->isSpinupWp() || $site->isPressable())
                    Removes this site from Clockwork. It will disappear from every listing, and SpinupWP / Pressable import will not bring it back. This does not delete the WordPress site on the host, and it does not uninstall Companion.
                @else
                    Use this when the site has been deleted from the host, moved away, or should no longer appear in dashboards. The row is hidden from every listing (Sites, monitoring, issues), while historical scans and logs are retained for audit trail.
                @endif
            </p>
        </div>
        <button type="button" id="archive-site-toggle" class="btn-pill-nav text-xs text-[var(--color-status-red)] border-[var(--color-status-red)]/40 hover:bg-rose-50 flex items-center gap-1.5">
            <i class="fa-solid fa-trash-can text-[11px]"></i> Remove site
        </button>
    </div>

    <form id="archive-site-form" method="POST" action="{{ route('sites.archive', $site) }}" class="mt-4 hidden pt-3 border-t border-rose-200/50">
        @csrf
        <p class="text-xs text-[var(--color-ink-muted)] mb-2">
            Type <code class="bg-[var(--color-surface-alt)] px-1.5 py-0.5 rounded text-[var(--color-ink-strong)] font-data">{{ $site->domain }}</code> below to confirm.
        </p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <input type="text" name="confirm_domain" autocomplete="off" spellcheck="false"
                   placeholder="{{ $site->domain }}"
                   class="w-full font-data text-xs border border-[var(--color-border)] rounded-md px-3 py-1.5 focus:outline-none focus:ring-2 focus:ring-[var(--color-status-red)]/30">
            <input type="text" name="reason" autocomplete="off"
                   placeholder="Reason (optional, e.g. 'moved to new host')"
                   class="w-full text-xs border border-[var(--color-border)] rounded-md px-3 py-1.5 focus:outline-none focus:ring-2 focus:ring-[var(--color-status-red)]/30">
        </div>
        <div class="mt-3 flex items-center gap-2">
            <button type="submit" class="btn-primary text-xs py-1.5 px-3 bg-[var(--color-status-red)] hover:bg-[var(--color-status-red)]/90 flex items-center gap-1.5">
                <i class="fa-solid fa-check"></i> Confirm removal
            </button>
            <button type="button" id="archive-site-cancel" class="btn-pill-nav text-xs py-1.5 px-3">Cancel</button>
        </div>
    </form>
</div>
@endif

{{-- Scripts --}}
<script>
    (function () {
        // Cert toggle & edit
        const certToggle = document.getElementById('cert-edit-toggle');
        const certCancel = document.getElementById('cert-cancel');
        const certView = document.getElementById('cert-view');
        const certForm = document.getElementById('cert-form');

        function showCertEdit(editing) {
            certView.classList.toggle('hidden', editing);
            certForm.classList.toggle('hidden', !editing);
            certToggle.classList.toggle('hidden', editing);
        }

        certToggle?.addEventListener('click', () => showCertEdit(true));
        certCancel?.addEventListener('click', () => showCertEdit(false));

        const escHtml = (s) => String(s ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');

        // Cert recheck
        const certRecheck = document.getElementById('cert-recheck');
        const certResult = document.getElementById('cert-recheck-result');
        certRecheck?.addEventListener('click', async () => {
            certRecheck.disabled = true;
            certRecheck.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Checking…';
            certResult.className = 'mb-3 text-xs text-[var(--color-ink-muted)]';
            certResult.textContent = 'Asking SpinupWP for latest cert info…';
            certResult.classList.remove('hidden');
            try {
                const r = await fetch(certRecheck.dataset.url, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                });
                const data = await r.json();
                if (data.ok) {
                    certResult.className = 'mb-3 text-xs status-pill status-green inline-block';
                    certResult.innerHTML = '<i class="fa-solid fa-circle-check"></i> ' + escHtml(data.message) + ' Reloading…';
                    setTimeout(() => location.reload(), 800);
                } else {
                    certResult.className = 'mb-3 text-xs status-pill status-red inline-block';
                    certResult.innerHTML = '<i class="fa-solid fa-circle-xmark"></i> ' + escHtml(data.message || 'Failed.');
                }
            } catch (e) {
                certResult.className = 'mb-3 text-xs status-pill status-red inline-block';
                certResult.textContent = 'Network error: ' + e.message;
            } finally {
                certRecheck.disabled = false;
                certRecheck.innerHTML = '<i class="fa-solid fa-rotate"></i> Recheck now';
            }
        });


        // Companion Push Update
        const companionPushBtn = document.getElementById('companion-push-update-btn');
        const companionPushResult = document.getElementById('companion-push-update-result');
        companionPushBtn?.addEventListener('click', async () => {
            const original = companionPushBtn.innerHTML;
            companionPushBtn.disabled = true;
            companionPushBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Pushing…';
            companionPushResult.className = 'mt-2 text-xs text-[var(--color-ink-muted)]';
            companionPushResult.textContent = 'Refreshing snapshot + pushing backups report…';
            companionPushResult.classList.remove('hidden');

            try {
                const r = await fetch(companionPushBtn.dataset.url, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                });
                const data = await r.json();
                const cls = data.all_ok ? 'status-green' : (data.ok ? 'status-yellow' : 'status-red');
                const icon = data.all_ok ? 'fa-circle-check' : (data.ok ? 'fa-circle-info' : 'fa-circle-xmark');
                companionPushResult.className = 'mt-2 status-pill ' + cls + ' inline-block text-xs';
                companionPushResult.innerHTML = '<i class="fa-solid ' + icon + '"></i> ' + escHtml(data.message || 'Done.');
            } catch (e) {
                companionPushResult.className = 'mt-2 status-pill status-red inline-block text-xs';
                companionPushResult.textContent = 'Network error: ' + e.message;
            } finally {
                companionPushBtn.disabled = false;
                companionPushBtn.innerHTML = original;
            }
        });

        // Companion Install
        const companionInstallBtn = document.getElementById('companion-install-btn');
        const companionInstallResult = document.getElementById('companion-install-result');
        companionInstallBtn?.addEventListener('click', async () => {
            const original = companionInstallBtn.innerHTML;
            companionInstallBtn.disabled = true;
            companionInstallBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Installing…';
            companionInstallResult.className = 'text-xs mt-2 text-[var(--color-ink-muted)]';
            companionInstallResult.textContent = 'Pushing plugin over SSH and verifying via /health…';
            companionInstallResult.classList.remove('hidden');
            try {
                const r = await fetch(companionInstallBtn.dataset.url, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                });
                const data = await r.json();
                if (r.ok) {
                    companionInstallResult.className = 'text-xs mt-2 text-[var(--color-status-green)]';
                    companionInstallResult.innerHTML = `<i class="fa-solid fa-circle-check"></i> ${escHtml(data.message ?? 'Installed.')} Refreshing…`;
                    setTimeout(() => window.location.reload(), 1500);
                } else {
                    companionInstallResult.className = 'text-xs mt-2 text-[var(--color-status-red)]';
                    let html = `<i class="fa-solid fa-circle-xmark"></i> ${escHtml(data.message ?? 'Failed')}`;
                    if (data.output) {
                        const escaped = escHtml(data.output);
                        html += `
                            <details class="mt-2">
                                <summary class="cursor-pointer text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">Show wp-cli / SSH output</summary>
                                <pre class="mt-1 p-2 bg-[var(--color-surface-alt)] rounded text-[10px] text-[var(--color-ink-muted)] whitespace-pre-wrap break-words">${escaped}</pre>
                            </details>`;
                    }
                    companionInstallResult.innerHTML = html;
                    companionInstallBtn.disabled = false;
                    companionInstallBtn.innerHTML = original;
                }
            } catch (e) {
                companionInstallResult.className = 'text-xs mt-2 text-[var(--color-status-red)]';
                companionInstallResult.textContent = 'Network error: ' + e.message;
                companionInstallBtn.disabled = false;
                companionInstallBtn.innerHTML = original;
            }
        });

        // Archive toggle
        const archiveToggle = document.getElementById('archive-site-toggle');
        const archiveForm   = document.getElementById('archive-site-form');
        const archiveCancel = document.getElementById('archive-site-cancel');
        if (archiveToggle && archiveForm && archiveCancel) {
            archiveToggle.addEventListener('click', () => {
                archiveForm.classList.remove('hidden');
                archiveToggle.classList.add('hidden');
                archiveForm.querySelector('input[name="confirm_domain"]')?.focus();
            });
            archiveCancel.addEventListener('click', () => {
                archiveForm.classList.add('hidden');
                archiveToggle.classList.remove('hidden');
                archiveForm.reset();
            });
        }

        // Gatekeeper toggle
        const gatekeeperEditToggle = document.getElementById('gatekeeper-edit-toggle');
        const gatekeeperForm = document.getElementById('gatekeeper-form');
        const gatekeeperView = document.getElementById('gatekeeper-view');
        const gatekeeperCancel = document.getElementById('gatekeeper-cancel-toggle');
        if (gatekeeperEditToggle && gatekeeperForm && gatekeeperView && gatekeeperCancel) {
            gatekeeperEditToggle.addEventListener('click', () => {
                gatekeeperForm.classList.remove('hidden');
                gatekeeperView.classList.add('hidden');
                gatekeeperEditToggle.classList.add('hidden');
            });
            gatekeeperCancel.addEventListener('click', () => {
                gatekeeperForm.classList.add('hidden');
                gatekeeperView.classList.remove('hidden');
                gatekeeperEditToggle.classList.remove('hidden');
                gatekeeperForm.reset();
            });
        }
    })();
</script>
