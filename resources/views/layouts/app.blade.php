@php
    $themeCookie = null;
    try {
        $themeCookie = request()->cookie('cw_theme');
    } catch (\Throwable) {
        $themeCookie = $_COOKIE['cw_theme'] ?? null;
    }
    $initialTheme = ($themeCookie && $themeCookie !== 'system')
        ? $themeCookie
        : (auth()->check() && auth()->user()->theme && auth()->user()->theme !== 'system' ? auth()->user()->theme : 'light');
    if ($initialTheme === 'midnight') {
        $initialTheme = 'dark';
    }
    if (! in_array($initialTheme, ['light', 'dark', 'high-contrast'], true)) {
        $initialTheme = 'light';
    }
@endphp
<!DOCTYPE html>
<html lang="en" data-theme="{{ $initialTheme }}" data-layout-style="modern">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Clockwork Control')</title>
    @include('partials.favicon')
    <script>
        (function () {
            try {
                // 1. Theme pre-application (zero-FOUC)
                var theme = null;
                try {
                    theme = localStorage.getItem('cw_theme');
                } catch (e) {}
                if (!theme) {
                    var themeMatch = document.cookie.match(/(?:^|; )cw_theme=([^;]*)/);
                    theme = themeMatch ? decodeURIComponent(themeMatch[1]) : null;
                }
                var resolvedTheme = theme;
                if (!resolvedTheme || resolvedTheme === 'system') {
                    resolvedTheme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                }
                if (resolvedTheme === 'midnight') {
                    resolvedTheme = 'dark';
                }
                if (resolvedTheme !== 'dark' && resolvedTheme !== 'light' && resolvedTheme !== 'high-contrast') {
                    resolvedTheme = 'light';
                }
                document.documentElement.setAttribute('data-theme', resolvedTheme);

                // 2. Root font-scale pre-application (zero-FOUT)
                var scale = localStorage.getItem('cw_font_scale');
                if (!scale) {
                    var scaleMatch = document.cookie.match(/(?:^|; )cw_font_scale=([^;]*)/);
                    scale = scaleMatch ? decodeURIComponent(scaleMatch[1]) : null;
                }
                if (scale) {
                    var parsed = parseInt(scale, 10);
                    if (!isNaN(parsed) && parsed >= 85 && parsed <= 125) {
                        document.documentElement.style.fontSize = parsed + '%';
                    }
                }

                // 3. Layout style pre-application (modern vs command-center)
                var layout = localStorage.getItem('cw_layout_style');
                if (!layout) {
                    var layoutMatch = document.cookie.match(/(?:^|; )cw_layout_style=([^;]*)/);
                    layout = layoutMatch ? decodeURIComponent(layoutMatch[1]) : null;
                }
                if (!layout || !['modern', 'command-center'].includes(layout)) {
                    layout = 'modern';
                }
                document.documentElement.setAttribute('data-layout-style', layout);
            } catch (e) {}
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-[var(--color-surface)] text-[var(--color-ink)] antialiased font-sans"
      x-data="appChrome()"
      @keydown.window.cmd.k.prevent="paletteOpen = true"
      @keydown.window.ctrl.k.prevent="paletteOpen = true"
      @keydown.window.cmd.b.prevent="if (style === 'command-center') toggleSidebar()"
      @keydown.window.ctrl.b.prevent="if (style === 'command-center') toggleSidebar()"
      @keydown.escape="paletteOpen = false; userMenuOpen = false; sidebarUserMenuOpen = false; mobileNavOpen = false">

    <!-- ================================================================= -->
    <!-- FLOATING TOAST PILL (Layout Switch Feedback)                      -->
    <!-- ================================================================= -->
    <div x-show="toastVisible"
         x-transition:enter="transition ease-out duration-350"
         x-transition:enter-start="opacity-0 -translate-y-6 scale-75"
         x-transition:enter-end="opacity-100 translate-y-0 scale-100"
         x-transition:leave="transition ease-in duration-200"
         x-transition:leave-start="opacity-100 translate-y-0 scale-100"
         x-transition:leave-end="opacity-0 -translate-y-4 scale-90"
         x-cloak
         class="fixed top-6 left-1/2 -translate-x-1/2 z-50 pointer-events-none select-none">
        <div class="cw-layout-toast flex items-center gap-4 px-7 py-3.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface)]/95 backdrop-blur-md shadow-2xl">
            <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0 bg-[var(--color-surface-alt)] border border-[var(--color-border-light)] shadow-xs"
                 :class="toastData.color">
                <i class="fa-solid text-xl" :class="toastData.icon"></i>
            </div>
            <span class="text-xl font-bold tracking-tight text-[var(--color-ink-strong)]" x-text="toastData.title"></span>
        </div>
    </div>

    @php
        // Module nav items (sidebar + drawer). A module item is "active" for its whole route
        // family (client-reports.index -> client-reports.*). When one is active, the broader
        // parent item (Settings, Security) is not highlighted too: only the most specific match.
        $navModuleItems = array_values(array_filter(
            app(\Modules\Core\ModuleRegistry::class)->navItems(),
            fn ($item) => $item->isVisible(),
        ));
        $navModuleActiveRoute = null;
        foreach ($navModuleItems as $navModuleItem) {
            $navModuleFamily = preg_replace('/\.index$/', '', $navModuleItem->route).'.*';
            if (request()->routeIs($navModuleItem->route, $navModuleFamily)) {
                $navModuleActiveRoute = $navModuleItem->route;
                break;
            }
        }
        $navModuleIsActive = fn ($item) => $navModuleActiveRoute === $item->route;
        // Sidebar/drawer list the module items separately, so the parent defers to them there.
        $navRailSecurityActive = request()->routeIs('security.*', 'bans.*', 'email-auth.*') && $navModuleActiveRoute === null;
        $navRailSettingsActive = request()->routeIs('settings.*') && $navModuleActiveRoute === null;
    @endphp
    <div class="flex min-h-screen">
        <!-- ================================================================= -->
        <!-- COMMAND RAIL (Left Sidebar - Command Center Layout Only)          -->
        <!-- ================================================================= -->
        <aside class="cw-sidebar-rail hidden lg:flex flex-col justify-between sticky top-0 h-screen border-r border-[var(--color-border-light)] bg-[var(--color-surface)] z-40 transition-all duration-200 select-none shrink-0"
               :class="sidebarOpen ? 'w-64' : 'w-18'">

            <!-- Top Sidebar Header & Navigation -->
            <div class="flex flex-col min-h-0 overflow-y-auto px-3 py-4 space-y-6">
                <!-- Brand Header -->
                <div :class="sidebarOpen ? 'flex items-center justify-between px-2' : 'flex flex-col items-center gap-2.5 py-1 px-1'">
                    <a href="{{ route('dashboard') }}"
                       class="flex items-center gap-2.5 min-w-0"
                       :class="sidebarOpen ? '' : 'justify-center'"
                       title="Clockwork Control">
                        <div class="w-8 h-8 rounded-xl bg-gradient-to-tr from-[var(--color-brand)] to-sky-400 flex items-center justify-center shrink-0 text-white shadow-xs">
                            <i class="fa-solid fa-clock text-sm"></i>
                        </div>
                        <div x-show="sidebarOpen" x-transition.opacity class="flex flex-col min-w-0 leading-tight">
                            <span class="font-display font-bold text-sm tracking-tight text-[var(--color-ink-strong)] truncate">CLOCKWORK</span>
                            <span class="text-[9px] uppercase tracking-widest font-mono text-[var(--color-ink-soft)] font-semibold">CONTROL</span>
                        </div>
                    </a>
                    <button type="button"
                            @click="toggleSidebar()"
                            class="rounded-md text-[var(--color-ink-soft)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] transition-colors cursor-pointer flex items-center justify-center"
                            :class="sidebarOpen ? 'p-1.5' : 'w-7 h-7'"
                            :title="sidebarOpen ? 'Collapse rail (⌘B)' : 'Expand rail (⌘B)'"
                            :aria-label="sidebarOpen ? 'Collapse rail (⌘B)' : 'Expand rail (⌘B)'">
                        <i class="fa-solid text-xs" :class="sidebarOpen ? 'fa-angles-left' : 'fa-angles-right'"></i>
                    </button>
                </div>

                <!-- Primary Workspaces Navigation -->
                <div class="space-y-1">
                    <div x-show="sidebarOpen" x-transition.opacity class="px-2 text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)]">
                        Workspaces
                    </div>

                    <a href="{{ route('dashboard') }}"
                       class="cmd-nav-item {{ request()->routeIs('dashboard') || (request()->routeIs('servers.*') && ! request()->routeIs('servers.credentials.*') && ! request()->routeIs('servers.create')) ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Servers' : ''">
                        <i class="fa-solid fa-server w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Servers</span>
                    </a>

                    <a href="{{ route('sites.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('sites.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Sites' : ''">
                        <i class="fa-solid fa-globe w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Sites</span>
                    </a>

                    <a href="{{ route('issues.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('issues.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Issues' : ''">
                        <i class="fa-solid fa-triangle-exclamation w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Issues</span>
                        @isset($issueCount)
                            @if ($issueCount > 0)
                                <span class="inline-flex items-center justify-center min-w-[1.25rem] h-4 px-1 rounded-full text-[10px] font-bold bg-[var(--color-status-red)] text-white" title="{{ $issueCount }} urgent (emergency + pressing) issues. The Issues page also lists lower-priority items.">{{ $issueCount }}</span>
                            @endif
                        @endisset
                    </a>

                    <a href="{{ route('updates.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('updates.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Updates' : ''">
                        <i class="fa-solid fa-rotate w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Updates</span>
                        @isset($updatesPendingCount)
                            @if ($updatesPendingCount > 0)
                                <span class="inline-flex items-center justify-center min-w-[1.25rem] h-4 px-1 rounded-full text-[10px] font-bold bg-[var(--color-status-yellow)] text-white">{{ $updatesPendingCount }}</span>
                            @endif
                        @endisset
                    </a>

                    <a href="{{ route('monitoring.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('monitoring.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Monitoring' : ''">
                        <i class="fa-solid fa-heart-pulse w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Monitoring</span>
                    </a>

                    <a href="{{ route('security.scans') }}"
                       class="cmd-nav-item {{ $navRailSecurityActive ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Security' : ''">
                        <i class="fa-solid fa-shield-halved w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Security</span>
                    </a>
                </div>

                <!-- Operations Navigation — collapsible, closed by default (see railGroup) -->
                @php
                    $railOpsActive = request()->routeIs('capacity.*', 'operations.server-updates.*', 'maintenance-history.*', 'servers.credentials.*', 'ai-remedy.*');
                @endphp
                <div class="space-y-1" x-data="railGroup('operations', @js($railOpsActive))">
                    <button type="button"
                            x-show="sidebarOpen"
                            @click="toggleGroup()"
                            :aria-expanded="open.toString()"
                            class="w-full flex items-center gap-1.5 px-2 py-0.5 rounded-md text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)] hover:text-[var(--color-ink-strong)] transition-colors cursor-pointer">
                        <span class="flex-1 text-left">Operations</span>
                        @isset($aiRemedyReviewCount)
                            @if ($aiRemedyReviewCount > 0)
                                <span x-show="!open" class="inline-flex items-center justify-center min-w-[1.25rem] h-4 px-1 rounded-full text-[10px] font-bold normal-case tracking-normal bg-[var(--color-brand-cyan)] text-slate-900" title="{{ $aiRemedyReviewCount }} Copilot runs pending review">{{ $aiRemedyReviewCount }}</span>
                            @endif
                        @endisset
                        <i class="fa-solid fa-chevron-right text-[8px] transition-transform duration-150" :class="open && 'rotate-90'"></i>
                    </button>

                    <div class="space-y-1" x-show="!sidebarOpen || open" @unless ($railOpsActive) style="display: none" @endunless>

                    <a href="{{ route('capacity.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('capacity.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Capacity' : ''">
                        <i class="fa-solid fa-gauge-high w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Capacity</span>
                    </a>

                    <a href="{{ route('operations.server-updates.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('operations.server-updates.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Fleet Updates' : ''">
                        <i class="fa-solid fa-cube w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Fleet Updates</span>
                    </a>

                    <a href="{{ route('maintenance-history.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('maintenance-history.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Maintenance History' : ''">
                        <i class="fa-solid fa-clock-rotate-left w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Maintenance History</span>
                    </a>

                    @if (auth()->user()?->isAdmin())
                    <a href="{{ route('servers.credentials.bulk') }}"
                       class="cmd-nav-item {{ request()->routeIs('servers.credentials.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'SSH Credentials' : ''">
                        <i class="fa-solid fa-key w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">SSH Credentials</span>
                    </a>
                    @endif

                    @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('ai-remedy'))
                        <a href="{{ route('ai-remedy.index') }}"
                           class="cmd-nav-item {{ request()->routeIs('ai-remedy.*') ? 'is-active' : '' }}"
                           :title="!sidebarOpen ? 'AiRemedy' : ''">
                            <i class="fa-solid fa-wand-magic-sparkles w-4 text-center shrink-0"></i>
                            <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">AiRemedy</span>
                            @isset($aiRemedyReviewCount)
                                @if ($aiRemedyReviewCount > 0)
                                    <span class="inline-flex items-center justify-center min-w-[1.25rem] h-4 px-1 rounded-full text-[10px] font-bold bg-[var(--color-brand-cyan)] text-slate-900" title="{{ $aiRemedyReviewCount }} Copilot runs pending review">{{ $aiRemedyReviewCount }}</span>
                                @endif
                            @endisset
                        </a>
                    @endif
                    </div>
                </div>

                <!-- Configuration Navigation — collapsible, closed by default -->
                @php
                    $railConfigActive = request()->routeIs('settings.*', 'docs.*');
                @endphp
                <div class="space-y-1" x-data="railGroup('configuration', @js($railConfigActive))">
                    <button type="button"
                            x-show="sidebarOpen"
                            @click="toggleGroup()"
                            :aria-expanded="open.toString()"
                            class="w-full flex items-center gap-1.5 px-2 py-0.5 rounded-md text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)] hover:text-[var(--color-ink-strong)] transition-colors cursor-pointer">
                        <span class="flex-1 text-left">Configuration</span>
                        <i class="fa-solid fa-chevron-right text-[8px] transition-transform duration-150" :class="open && 'rotate-90'"></i>
                    </button>

                    <div class="space-y-1" x-show="!sidebarOpen || open" @unless ($railConfigActive) style="display: none" @endunless>

                    <a href="{{ route('settings.index') }}"
                       class="cmd-nav-item {{ $navRailSettingsActive ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Settings Hub' : ''">
                        <i class="fa-solid fa-sliders w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Settings</span>
                    </a>

                    <a href="{{ route('docs.index') }}"
                       class="cmd-nav-item {{ request()->routeIs('docs.*') ? 'is-active' : '' }}"
                       :title="!sidebarOpen ? 'Documentation' : ''">
                        <i class="fa-solid fa-book-bookmark w-4 text-center shrink-0"></i>
                        <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">Docs &amp; Runbooks</span>
                    </a>
                    </div>
                </div>

                <!-- Modules Navigation — same list as the mobile drawer's Modules group. AiRemedy
                     is skipped because it already lives under Operations. -->
                @php
                    $railModuleNavItems = array_filter(
                        $navModuleItems,
                        fn ($item) => $item->route !== 'ai-remedy.index',
                    );
                    $railModulesActive = collect($railModuleNavItems)->contains(fn ($item) => $navModuleIsActive($item));
                @endphp
                @if (! empty($railModuleNavItems))
                    <div class="space-y-1" x-data="railGroup('modules', @js($railModulesActive))">
                        <button type="button"
                            x-show="sidebarOpen"
                            @click="toggleGroup()"
                            :aria-expanded="open.toString()"
                            class="w-full flex items-center gap-1.5 px-2 py-0.5 rounded-md text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)] hover:text-[var(--color-ink-strong)] transition-colors cursor-pointer">
                        <span class="flex-1 text-left">Modules</span>
                        <i class="fa-solid fa-chevron-right text-[8px] transition-transform duration-150" :class="open && 'rotate-90'"></i>
                    </button>

                        <div class="space-y-1" x-show="!sidebarOpen || open" @unless ($railModulesActive) style="display: none" @endunless>

                        @foreach ($railModuleNavItems as $moduleNavItem)
                            <a href="{{ route($moduleNavItem->route) }}"
                               class="cmd-nav-item {{ $navModuleIsActive($moduleNavItem) ? 'is-active' : '' }}"
                               :title="!sidebarOpen ? @js($moduleNavItem->label) : ''">
                                <i class="{{ $moduleNavItem->icon }} w-4 text-center shrink-0"></i>
                                <span x-show="sidebarOpen" x-transition.opacity class="truncate flex-1">{{ $moduleNavItem->label }}</span>
                            </a>
                        @endforeach
                        </div>
                    </div>
                @endif
            </div>

            <!-- Bottom Sidebar Footer (User & Popover Menu) -->
            <div class="p-3 border-t border-[var(--color-border-light)] relative"
                 @click.outside="sidebarUserMenuOpen = false">
                <button type="button"
                        @click="sidebarUserMenuOpen = !sidebarUserMenuOpen"
                        class="w-full flex items-center gap-2.5 p-1.5 rounded-xl hover:bg-[var(--color-surface-alt)] transition-colors cursor-pointer group text-left"
                        :class="[
                            sidebarUserMenuOpen ? 'bg-[var(--color-surface-alt)]' : '',
                            sidebarOpen ? 'justify-between' : 'justify-center'
                        ]"
                        aria-label="User menu"
                        :title="!sidebarOpen ? '{{ auth()->user()?->name ?? 'Operator' }}' : ''">
                    <div class="flex items-center gap-2.5 min-w-0" :class="sidebarOpen ? '' : 'justify-center'">
                        <div class="w-8 h-8 rounded-full bg-[var(--color-surface-alt)] border border-[var(--color-border)] group-hover:border-[var(--color-brand)] transition-colors flex items-center justify-center font-bold text-xs text-[var(--color-ink-strong)] shrink-0 overflow-hidden">
                            @if (auth()->check())
                                <img src="{{ auth()->user()->avatarUrl(64) }}"
                                     alt="{{ auth()->user()->name }}"
                                     class="w-full h-full object-cover rounded-full"
                                     loading="lazy"
                                     referrerpolicy="no-referrer"
                                     onerror="this.onerror=null; this.classList.add('hidden'); if(this.nextElementSibling) this.nextElementSibling.classList.remove('hidden');">
                                <span class="hidden font-bold text-xs text-[var(--color-ink-strong)]">
                                    {{ auth()->user()->initials() }}
                                </span>
                            @else
                                OP
                            @endif
                        </div>
                        <div x-show="sidebarOpen" x-transition.opacity class="min-w-0 leading-tight">
                            <p class="text-xs font-semibold text-[var(--color-ink-strong)] truncate">{{ auth()->user()?->name ?? 'Operator' }}</p>
                            <p class="text-[10px] text-[var(--color-ink-soft)] truncate">{{ auth()->user()?->email ?? 'admin@lan' }}</p>
                        </div>
                    </div>
                    <div x-show="sidebarOpen" x-transition.opacity class="text-[var(--color-ink-soft)] group-hover:text-[var(--color-ink-strong)] transition-colors shrink-0 pr-1">
                        <i class="fa-solid fa-ellipsis-vertical text-xs"></i>
                    </div>
                </button>

                <!-- Upward Popover Menu -->
                <div x-show="sidebarUserMenuOpen"
                     x-cloak
                     x-transition:enter="transition ease-out duration-100"
                     x-transition:enter-start="opacity-0 translate-y-2"
                     x-transition:enter-end="opacity-100 translate-y-0"
                     x-transition:leave="transition ease-in duration-75"
                     x-transition:leave-start="opacity-100 translate-y-0"
                     x-transition:leave-end="opacity-0 translate-y-2"
                     class="absolute bottom-full left-2 mb-2 w-60 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl z-50 py-1 text-xs">
                    <div class="px-3 py-2 border-b border-[var(--color-border-light)] flex items-center gap-2.5">
                        <div class="w-8 h-8 rounded-full bg-[var(--color-surface-alt)] border border-[var(--color-border)] flex items-center justify-center font-bold text-xs text-[var(--color-ink-strong)] shrink-0 overflow-hidden">
                            @if (auth()->check())
                                <img src="{{ auth()->user()->avatarUrl(64) }}"
                                     alt="{{ auth()->user()->name }}"
                                     class="w-full h-full object-cover rounded-full"
                                     loading="lazy"
                                     referrerpolicy="no-referrer"
                                     onerror="this.onerror=null; this.classList.add('hidden'); if(this.nextElementSibling) this.nextElementSibling.classList.remove('hidden');">
                                <span class="hidden font-bold text-xs text-[var(--color-ink-strong)]">
                                    {{ auth()->user()->initials() }}
                                </span>
                            @else
                                OP
                            @endif
                        </div>
                        <div class="min-w-0 flex-1 leading-tight">
                            <p class="font-semibold text-[var(--color-ink-strong)] truncate">{{ auth()->user()?->name ?? 'Operator' }}</p>
                            <p class="text-[10px] text-[var(--color-ink-soft)] truncate">{{ auth()->user()?->email ?? 'admin@lan' }}</p>
                        </div>
                    </div>
                    @if (auth()->user()?->isAdmin())
                    <a href="{{ route('settings.users.index') }}" class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]">
                        <i class="fa-solid fa-user-gear text-[var(--color-ink-muted)]"></i> Account &amp; Team
                    </a>
                    @endif
                    <a href="{{ route('settings.index') }}" class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]">
                        <i class="fa-solid fa-sliders text-[var(--color-ink-muted)]"></i> Settings Hub
                    </a>
                    @foreach (app(\Modules\Core\ModuleRegistry::class)->navItems() as $moduleNavItem)
                        @if ($moduleNavItem->isVisible())
                            <a href="{{ route($moduleNavItem->route) }}" class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]">
                                <i class="{{ $moduleNavItem->icon }} text-[var(--color-ink-muted)]"></i> {{ $moduleNavItem->label }}
                            </a>
                        @endif
                    @endforeach

                    <form method="POST" action="{{ route('logout') }}" class="border-t border-[var(--color-border-light)] mt-1">
                        @csrf
                        <button type="submit" class="w-full text-left flex items-center gap-2 px-3 py-2 text-[var(--color-status-red)] hover:bg-[var(--color-surface-alt)] cursor-pointer">
                            <i class="fa-solid fa-arrow-right-from-bracket"></i> Sign out
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <!-- ================================================================= -->
        <!-- MAIN CANVAS COLUMN                                                -->
        <!-- ================================================================= -->
        <div class="flex-1 flex flex-col min-w-0">
            <!-- Global Top Navigation Header -->
            <header class="cw-top-header border-b border-[var(--color-border)] bg-[var(--color-surface)] sticky top-0 z-40 shadow-xs">
                <!-- Tier 1: Primary Toolbar -->
                <div class="cw-toolbar-inner max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
                    <!-- Left: Brand (Modern Studio) or Command Search (Command Center) -->
                    <div class="flex items-center gap-3 min-w-0">
                        <a href="{{ route('dashboard') }}" class="cw-top-brand flex items-center gap-2.5 shrink-0">
                            <div class="w-8 h-8 rounded-xl bg-gradient-to-tr from-[var(--color-brand)] to-sky-400 flex items-center justify-center text-white shadow-xs">
                                <i class="fa-solid fa-clock text-sm"></i>
                            </div>
                            <span class="hidden sm:inline font-display text-lg font-bold tracking-tight text-[var(--color-ink-strong)]">Clockwork Control</span>
                        </a>

                        <div class="cw-top-cmd-search items-center gap-2">
                            <button type="button"
                                    @click="paletteOpen = true"
                                    class="flex items-center justify-between px-3 py-2 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface-alt)]/60 text-xs text-[var(--color-ink-muted)] hover:border-[var(--color-brand)] focus:outline-none transition-all cursor-pointer shadow-2xs w-64 sm:w-80">
                                <div class="flex items-center gap-2 truncate">
                                    <i class="fa-solid fa-magnifying-glass text-[var(--color-ink-soft)] text-xs"></i>
                                    <span class="truncate">Search fleet, commands, servers…</span>
                                </div>
                                <kbd class="cmd-kbd">⌘K</kbd>
                            </button>
                        </div>
                    </div>

                    <!-- Right Controls: ⌘K Palette, Layout Switcher, Font Stepper, Theme, Profile -->
                    <div class="flex items-center gap-2 sm:gap-3">
                        <!-- Phone: search icon opens the same palette (the Jump button is md+) -->
                        <button type="button"
                                @click="paletteOpen = true"
                                class="md:hidden p-2 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] transition-colors text-xs cursor-pointer"
                                title="Search"
                                aria-label="Search servers, sites and commands">
                            <i class="fa-solid fa-magnifying-glass"></i>
                        </button>

                        <!-- Quick Jump / Command Palette Button (Modern Studio) -->
                        <button type="button"
                                @click="paletteOpen = true"
                                class="cw-top-jump-btn hidden md:inline-flex items-center gap-2 px-2.5 py-1.5 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] hover:bg-[var(--color-surface-alt)] text-xs text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] transition-colors cursor-pointer"
                                title="Quick Command Palette (⌘K)">
                            <i class="fa-solid fa-terminal text-[11px]"></i>
                            <span>Jump</span>
                            <kbd class="cmd-kbd">⌘K</kbd>
                        </button>

                        <!-- Layout Style Switcher (Command Center vs Modern Studio) -->
                        <button type="button"
                                @click="toggleLayoutStyle()"
                                class="cw-layout-switcher-btn hidden lg:inline-flex relative p-2 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] transition-colors text-xs cursor-pointer select-none"
                                :class="{ 'cw-jelly-squish': buttonSquish }"
                                :title="style === 'command-center' ? 'Switch to Modern Studio layout' : 'Switch to Command Center layout'"
                                :aria-label="style === 'command-center' ? 'Switch to Modern Studio layout' : 'Switch to Command Center layout'">
                            <span class="inline-flex items-center justify-center pointer-events-none"
                                  :class="{ 'cw-icon-spin': iconSpinning }">
                                <i :class="style === 'command-center' ? 'fa-solid fa-gauge-high' : 'fa-solid fa-table-columns'" class="text-[var(--color-brand)]"></i>
                            </span>
                        </button>

                        <!-- Font Size Stepper (+ / -) -->
                        <div class="hidden md:inline-flex cw-font-stepper text-xs" x-data="fontScaler" title="Adjust application font size">
                            <button type="button" @click="decrease()" :disabled="scale <= min" aria-label="Decrease font size" title="Smaller text (A-)">
                                <i class="fa-solid fa-minus text-[10px]"></i>
                            </button>
                            <span class="cw-font-value" @click="reset()" x-text="scale + '%'" title="Click to reset font size to 100%"></span>
                            <button type="button" @click="increase()" :disabled="scale >= max" aria-label="Increase font size" title="Larger text (A+)">
                                <i class="fa-solid fa-plus text-[10px]"></i>
                            </button>
                        </div>

                        <!-- Dark / Light Theme Toggle -->
                        <button type="button"
                                @click="toggleDark()"
                                class="p-2 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] transition-colors text-xs cursor-pointer"
                                :title="isDark ? 'Switch to Light mode' : 'Switch to Dark mode'"
                                :aria-label="isDark ? 'Switch to Light mode' : 'Switch to Dark mode'">
                            <i :class="isDark ? 'fa-solid fa-sun text-amber-400' : 'fa-solid fa-moon text-indigo-500'"></i>
                        </button>

                        <!-- Profile Dropdown Menu (Modern Studio Layout / Mobile) -->
                        <div class="relative cw-top-profile" @click.outside="userMenuOpen = false">
                            <button type="button"
                                    @click="userMenuOpen = !userMenuOpen"
                                    class="w-8 h-8 rounded-full bg-[var(--color-surface-alt)] border border-[var(--color-border)] flex items-center justify-center font-bold text-xs text-[var(--color-ink-strong)] hover:border-[var(--color-brand)] transition-colors cursor-pointer overflow-hidden"
                                    aria-label="User menu">
                                @if (auth()->check())
                                    <img src="{{ auth()->user()->avatarUrl(64) }}"
                                         alt="{{ auth()->user()->name }}"
                                         class="w-full h-full object-cover rounded-full"
                                         loading="lazy"
                                         referrerpolicy="no-referrer"
                                         onerror="this.onerror=null; this.classList.add('hidden'); if(this.nextElementSibling) this.nextElementSibling.classList.remove('hidden');">
                                    <span class="hidden font-bold text-xs text-[var(--color-ink-strong)]">
                                        {{ auth()->user()->initials() }}
                                    </span>
                                @else
                                    OP
                                @endif
                            </button>

                            <div x-show="userMenuOpen"
                                 x-cloak
                                 class="absolute right-0 mt-2 w-60 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xl z-50 py-1 text-xs">
                                <div class="px-3 py-2 border-b border-[var(--color-border-light)] flex items-center gap-2.5">
                                    <div class="w-8 h-8 rounded-full bg-[var(--color-surface-alt)] border border-[var(--color-border)] flex items-center justify-center font-bold text-xs text-[var(--color-ink-strong)] shrink-0 overflow-hidden">
                                        @if (auth()->check())
                                            <img src="{{ auth()->user()->avatarUrl(64) }}"
                                                 alt="{{ auth()->user()->name }}"
                                                 class="w-full h-full object-cover rounded-full"
                                                 loading="lazy"
                                                 referrerpolicy="no-referrer"
                                                 onerror="this.onerror=null; this.classList.add('hidden'); if(this.nextElementSibling) this.nextElementSibling.classList.remove('hidden');">
                                            <span class="hidden font-bold text-xs text-[var(--color-ink-strong)]">
                                                {{ auth()->user()->initials() }}
                                            </span>
                                        @else
                                            OP
                                        @endif
                                    </div>
                                    <div class="min-w-0 flex-1 leading-tight">
                                        <p class="font-semibold text-[var(--color-ink-strong)] truncate">{{ auth()->user()?->name ?? 'Operator' }}</p>
                                        <p class="text-[10px] text-[var(--color-ink-soft)] truncate">{{ auth()->user()?->email ?? 'admin@lan' }}</p>
                                    </div>
                                </div>
                                @if (auth()->user()?->isAdmin())
                                <a href="{{ route('settings.users.index') }}" class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]">
                                    <i class="fa-solid fa-user-gear text-[var(--color-ink-muted)]"></i> Account &amp; Team
                                </a>
                                @endif
                                <a href="{{ route('settings.index') }}" class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]">
                                    <i class="fa-solid fa-sliders text-[var(--color-ink-muted)]"></i> Settings Hub
                                </a>
                                @foreach (app(\Modules\Core\ModuleRegistry::class)->navItems() as $moduleNavItem)
                                    @if ($moduleNavItem->isVisible())
                                        <a href="{{ route($moduleNavItem->route) }}" class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]">
                                            <i class="{{ $moduleNavItem->icon }} text-[var(--color-ink-muted)]"></i> {{ $moduleNavItem->label }}
                                        </a>
                                    @endif
                                @endforeach

                                <form method="POST" action="{{ route('logout') }}" class="border-t border-[var(--color-border-light)] mt-1">
                                    @csrf
                                    <button type="submit" class="w-full text-left flex items-center gap-2 px-3 py-2 text-[var(--color-status-red)] hover:bg-[var(--color-surface-alt)] cursor-pointer">
                                        <i class="fa-solid fa-arrow-right-from-bracket"></i> Sign out
                                    </button>
                                </form>
                            </div>
                        </div>

                        <!-- Mobile Menu Button -->
                        <button type="button"
                                @click="mobileNavOpen = !mobileNavOpen"
                                class="cw-nav-drawer-only relative p-2 rounded-lg text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-alt)] cursor-pointer"
                                :aria-expanded="mobileNavOpen.toString()"
                                aria-controls="cw-mobile-drawer"
                                aria-label="Toggle navigation drawer">
                            <i :class="mobileNavOpen ? 'fa-solid fa-xmark' : 'fa-solid fa-bars'"></i>
                            @if (($aiRemedyReviewCount ?? 0) > 0 || ($issueCount ?? 0) > 0)
                                <span class="absolute top-1.5 right-1.5 w-2 h-2 rounded-full bg-[var(--color-brand-cyan)] ring-2 ring-[var(--color-surface)]"></span>
                            @endif
                        </button>
                    </div>
                </div>

                <!-- Tier 2: Sub-navigation Segmented Tabs (Modern Studio, md+) -->
                <div class="cw-subnav-tier hidden md:block border-t border-[var(--color-border-light)] bg-[var(--color-surface)]/60 backdrop-blur-xs">
                    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                        <nav class="flex items-center gap-1 overflow-x-auto py-2 scrollbar-none text-xs">
                            <a href="{{ route('dashboard') }}"
                               class="studio-nav-tab {{ request()->routeIs('dashboard') || (request()->routeIs('servers.*') && ! request()->routeIs('servers.credentials.*') && ! request()->routeIs('servers.create')) ? 'is-active' : '' }}">
                                <i class="fa-solid fa-server"></i> Servers
                            </a>
                            <a href="{{ route('sites.index') }}"
                               class="studio-nav-tab {{ request()->routeIs('sites.*') ? 'is-active' : '' }}">
                                <i class="fa-solid fa-globe"></i> Sites
                            </a>
                            <a href="{{ route('issues.index') }}"
                               class="studio-nav-tab {{ request()->routeIs('issues.*') ? 'is-active' : '' }}">
                                <i class="fa-solid fa-triangle-exclamation"></i> Issues
                                @isset($issueCount)
                                    @if ($issueCount > 0)
                                        <span class="ml-1 inline-flex items-center justify-center min-w-[1.25rem] h-4.5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-status-red)] text-white" title="{{ $issueCount }} urgent (emergency + pressing) issues. The Issues page also lists lower-priority items.">{{ $issueCount }}</span>
                                    @endif
                                @endisset
                            </a>
                            <a href="{{ route('updates.index') }}"
                               class="studio-nav-tab {{ request()->routeIs('updates.*') ? 'is-active' : '' }}">
                                <i class="fa-solid fa-rotate"></i> Updates
                                @isset($updatesPendingCount)
                                    @if ($updatesPendingCount > 0)
                                        <span class="ml-1 inline-flex items-center justify-center min-w-[1.25rem] h-4.5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-status-yellow)] text-white">{{ $updatesPendingCount }}</span>
                                    @endif
                                @endisset
                            </a>
                            <a href="{{ route('monitoring.index') }}"
                               class="studio-nav-tab {{ request()->routeIs('monitoring.*') ? 'is-active' : '' }}">
                                <i class="fa-solid fa-heart-pulse"></i> Monitoring
                                @isset($monitoringDownCount)
                                    @if ($monitoringDownCount > 0)
                                        <span class="ml-1 inline-flex items-center justify-center min-w-[1.25rem] h-4.5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-status-red)] text-white">{{ $monitoringDownCount }}</span>
                                    @endif
                                @endisset
                            </a>
                            <a href="{{ route('security.scans') }}"
                               class="studio-nav-tab {{ (request()->routeIs('security.*') || request()->routeIs('bans.*') || request()->routeIs('email-auth.*')) ? 'is-active' : '' }}">
                                <i class="fa-solid fa-shield-halved"></i> Security
                            </a>
                            {{-- Operations dropdown — same grouping as the mobile drawer. Teleported to <body>
                                 because this nav is overflow-x-auto and would clip an absolutely positioned menu. --}}
                            <div x-data="{
                                    open: false,
                                    top: 0,
                                    left: 0,
                                    place() {
                                        const r = this.$refs.opsBtn.getBoundingClientRect();
                                        this.top = r.bottom + 6;
                                        this.left = Math.max(8, Math.min(r.left, window.innerWidth - 232));
                                    },
                                    toggle() {
                                        if (this.open) { this.open = false; return; }
                                        this.place();
                                        this.open = true;
                                    },
                                 }"
                                 class="shrink-0"
                                 @keydown.escape.window="open = false"
                                 @resize.window="open && place()"
                                 @scroll.window="open && place()">
                                <button type="button"
                                        x-ref="opsBtn"
                                        @click="toggle()"
                                        :aria-expanded="open.toString()"
                                        aria-haspopup="menu"
                                        aria-controls="cw-ops-menu"
                                        class="studio-nav-tab cursor-pointer {{ request()->routeIs('operations.*', 'capacity.*', 'maintenance-history.*', 'servers.credentials.*', 'ai-remedy.*') ? 'is-active' : '' }}">
                                    <i class="fa-solid fa-cube"></i> Operations
                                    @isset($aiRemedyReviewCount)
                                    @if ($aiRemedyReviewCount > 0)
                                        <span class="ml-1 inline-flex items-center justify-center min-w-[1.25rem] h-4.5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-brand-cyan)] text-slate-900" title="{{ $aiRemedyReviewCount }} Copilot runs pending review">{{ $aiRemedyReviewCount }}</span>
                                    @endif
                                @endisset
                                    <i class="fa-solid fa-chevron-down text-[9px] ml-0.5 transition-transform" :class="open && 'rotate-180'"></i>
                                </button>
                                <template x-teleport="body">
                                    <div id="cw-ops-menu"
                                         x-show="open"
                                         x-cloak
                                         x-transition.opacity.duration.100ms
                                         @click.outside="if (! $refs.opsBtn.contains($event.target)) open = false"
                                         role="menu"
                                         :style="`top: ${top}px; left: ${left}px`"
                                         class="fixed z-[70] w-56 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xl py-1 text-xs">
                                        <a href="{{ route('capacity.index') }}" role="menuitem"
                                           class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] {{ request()->routeIs('capacity.*') ? 'font-semibold bg-[var(--color-surface-alt)]' : '' }}">
                                            <i class="fa-solid fa-gauge-high w-4 text-center text-[var(--color-brand)]"></i> Capacity
                                        </a>
                                        <a href="{{ route('operations.server-updates.index') }}" role="menuitem"
                                           class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] {{ request()->routeIs('operations.server-updates.*') ? 'font-semibold bg-[var(--color-surface-alt)]' : '' }}">
                                            <i class="fa-solid fa-cube w-4 text-center text-[var(--color-brand)]"></i> Fleet Updates
                                        </a>
                                        <a href="{{ route('maintenance-history.index') }}" role="menuitem"
                                           class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] {{ request()->routeIs('maintenance-history.*') ? 'font-semibold bg-[var(--color-surface-alt)]' : '' }}">
                                            <i class="fa-solid fa-clock-rotate-left w-4 text-center text-[var(--color-brand)]"></i> Maintenance History
                                        </a>
                                        @if (auth()->user()?->isAdmin())
                                        <a href="{{ route('servers.credentials.bulk') }}" role="menuitem"
                                           class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] {{ request()->routeIs('servers.credentials.*') ? 'font-semibold bg-[var(--color-surface-alt)]' : '' }}">
                                            <i class="fa-solid fa-key w-4 text-center text-[var(--color-brand)]"></i> SSH Credentials
                                        </a>
                                        @endif
                                        @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('ai-remedy'))
                                            <a href="{{ route('ai-remedy.index') }}" role="menuitem"
                                               class="flex items-center gap-2 px-3 py-2 text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)] {{ request()->routeIs('ai-remedy.*') ? 'font-semibold bg-[var(--color-surface-alt)]' : '' }}">
                                                <i class="fa-solid fa-wand-magic-sparkles w-4 text-center text-[var(--color-brand)]"></i>
                                                <span class="flex-1">AiRemedy</span>
                                                @isset($aiRemedyReviewCount)
                                                    @if ($aiRemedyReviewCount > 0)
                                                        <span class="inline-flex items-center justify-center min-w-[1.25rem] h-4.5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-brand-cyan)] text-slate-900" title="{{ $aiRemedyReviewCount }} Copilot runs pending review">{{ $aiRemedyReviewCount }}</span>
                                                    @endif
                                                @endisset
                                            </a>
                                        @endif
                                    </div>
                                </template>
                            </div>
                            <a href="{{ route('settings.index') }}"
                               class="studio-nav-tab {{ request()->routeIs('settings.*') ? 'is-active' : '' }}">
                                <i class="fa-solid fa-sliders"></i> Settings
                            </a>
                            <a href="{{ route('docs.index') }}"
                               class="studio-nav-tab {{ request()->routeIs('docs.*') ? 'is-active' : '' }}">
                                <i class="fa-solid fa-book-bookmark"></i> Docs
                            </a>
                        </nav>
                    </div>
                </div>

            </header>

            <!-- Navigation drawer: the primary nav whenever neither the studio tabs (modern, md+)
                 nor the sidebar rail (command-center, lg+) is on screen. See .cw-nav-drawer-only. -->
            <div x-show="mobileNavOpen"
                 x-cloak
                 class="cw-nav-drawer-only">
                <div class="fixed inset-0 z-[60] bg-black/50 backdrop-blur-xs"
                     @click="closeMobileNav()"
                     x-transition:enter="ease-out duration-200"
                     x-transition:enter-start="opacity-0"
                     x-transition:enter-end="opacity-100"
                     x-transition:leave="ease-in duration-150"
                     x-transition:leave-start="opacity-100"
                     x-transition:leave-end="opacity-0"></div>
                <nav id="cw-mobile-drawer"
                     class="cw-mobile-drawer fixed inset-y-0 right-0 z-[61] w-[min(20rem,88vw)] flex flex-col"
                     role="dialog"
                     aria-modal="true"
                     aria-label="Navigation"
                     x-transition:enter="transform ease-out duration-250"
                     x-transition:enter-start="translate-x-full"
                     x-transition:enter-end="translate-x-0"
                     x-transition:leave="transform ease-in duration-200"
                     x-transition:leave-start="translate-x-0"
                     x-transition:leave-end="translate-x-full">
                    <div class="flex items-center justify-between px-4 h-16 border-b border-[var(--color-border-light)] shrink-0">
                        <span class="font-display text-sm font-bold tracking-tight text-[var(--color-ink-strong)]">Menu</span>
                        <button type="button"
                                @click="closeMobileNav()"
                                class="p-2 rounded-lg text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-alt)] cursor-pointer"
                                aria-label="Close navigation">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <div class="flex-1 overflow-y-auto px-3 py-3 space-y-4">
                        <!-- Workspaces Navigation -->
                        <div class="space-y-1">
                            <div class="px-2 pb-1 text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)]">
                                Workspaces
                            </div>
                            <a href="{{ route('dashboard') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('dashboard') || (request()->routeIs('servers.*') && ! request()->routeIs('servers.credentials.*') && ! request()->routeIs('servers.create')) ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-server mr-2 text-[var(--color-brand)]"></i> Servers</span>
                            </a>
                            <a href="{{ route('sites.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('sites.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-globe mr-2 text-[var(--color-brand)]"></i> Sites</span>
                            </a>
                            <a href="{{ route('issues.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('issues.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-triangle-exclamation mr-2 text-[var(--color-brand)]"></i> Issues</span>
                                @isset($issueCount)
                                    @if ($issueCount > 0)
                                        <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-status-red)] text-white" title="{{ $issueCount }} urgent (emergency + pressing) issues. The Issues page also lists lower-priority items.">{{ $issueCount }}</span>
                                    @endif
                                @endisset
                            </a>
                            <a href="{{ route('updates.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('updates.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-rotate mr-2 text-[var(--color-brand)]"></i> Updates</span>
                                @isset($updatesPendingCount)
                                    @if ($updatesPendingCount > 0)
                                        <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-status-yellow)] text-white">{{ $updatesPendingCount }}</span>
                                    @endif
                                @endisset
                            </a>
                            <a href="{{ route('monitoring.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('monitoring.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-heart-pulse mr-2 text-[var(--color-brand)]"></i> Monitoring</span>
                                @isset($monitoringDownCount)
                                    @if ($monitoringDownCount > 0)
                                        <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-status-red)] text-white">{{ $monitoringDownCount }}</span>
                                    @endif
                                @endisset
                            </a>
                            <a href="{{ route('security.scans') }}"
                               class="cw-mobile-nav-link {{ $navRailSecurityActive ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-shield-halved mr-2 text-[var(--color-brand)]"></i> Security</span>
                            </a>
                        </div>

                        <!-- Operations Navigation -->
                        <div class="space-y-1">
                            <div class="px-2 pb-1 text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)]">
                                Operations
                            </div>
                            <a href="{{ route('capacity.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('capacity.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-gauge-high mr-2 text-[var(--color-brand)]"></i> Capacity</span>
                            </a>
                            <a href="{{ route('operations.server-updates.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('operations.server-updates.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-cube mr-2 text-[var(--color-brand)]"></i> Fleet Updates</span>
                            </a>
                            <a href="{{ route('maintenance-history.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('maintenance-history.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-clock-rotate-left mr-2 text-[var(--color-brand)]"></i> Maintenance History</span>
                            </a>
                            @if (auth()->user()?->isAdmin())
                            <a href="{{ route('servers.credentials.bulk') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('servers.credentials.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-key mr-2 text-[var(--color-brand)]"></i> SSH Credentials</span>
                            </a>
                            @endif
                            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('ai-remedy'))
                                <a href="{{ route('ai-remedy.index') }}"
                                   class="cw-mobile-nav-link {{ request()->routeIs('ai-remedy.*') ? 'is-active' : '' }}">
                                    <span><i class="fa-solid fa-wand-magic-sparkles mr-2 text-[var(--color-brand)]"></i> AiRemedy</span>
                                    @isset($aiRemedyReviewCount)
                                        @if ($aiRemedyReviewCount > 0)
                                            <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[10px] font-bold bg-[var(--color-brand-cyan)] text-slate-900" title="{{ $aiRemedyReviewCount }} Copilot runs pending review">{{ $aiRemedyReviewCount }}</span>
                                        @endif
                                    @endisset
                                </a>
                            @endif
                        </div>

                        <!-- Configuration Navigation -->
                        <div class="space-y-1">
                            <div class="px-2 pb-1 text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)]">
                                Configuration
                            </div>
                            <a href="{{ route('settings.index') }}"
                               class="cw-mobile-nav-link {{ $navRailSettingsActive ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-sliders mr-2 text-[var(--color-brand)]"></i> Settings</span>
                            </a>
                            <a href="{{ route('docs.index') }}"
                               class="cw-mobile-nav-link {{ request()->routeIs('docs.*') ? 'is-active' : '' }}">
                                <span><i class="fa-solid fa-book-bookmark mr-2 text-[var(--color-brand)]"></i> Docs &amp; Runbooks</span>
                            </a>
                        </div>

                        @php
                            $mobileModuleNavItems = $navModuleItems;
                        @endphp
                        @if (! empty($mobileModuleNavItems))
                            <div class="space-y-1">
                                <div class="px-2 pb-1 text-[10px] uppercase tracking-wider font-semibold text-[var(--color-ink-soft)]">
                                    Modules
                                </div>
                                @foreach ($mobileModuleNavItems as $moduleNavItem)
                                    @if ($moduleNavItem->route !== 'ai-remedy.index')
                                        <a href="{{ route($moduleNavItem->route) }}"
                                           class="cw-mobile-nav-link {{ $navModuleIsActive($moduleNavItem) ? 'is-active' : '' }}">
                                            <span><i class="{{ $moduleNavItem->icon }} mr-2 text-[var(--color-brand)]"></i> {{ $moduleNavItem->label }}</span>
                                        </a>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                    <div class="px-4 py-3 border-t border-[var(--color-border-light)] shrink-0 flex items-center justify-between gap-3">
                        <span class="text-xs font-semibold text-[var(--color-ink-muted)]">Font size</span>
                        <div class="inline-flex cw-font-stepper" x-data="fontScaler">
                            <button type="button" @click="decrease()" :disabled="scale <= min" aria-label="Decrease font size">
                                <i class="fa-solid fa-minus text-[10px]"></i>
                            </button>
                            <span class="cw-font-value" @click="reset()" x-text="scale + '%'"></span>
                            <button type="button" @click="increase()" :disabled="scale >= max" aria-label="Increase font size">
                                <i class="fa-solid fa-plus text-[10px]"></i>
                            </button>
                        </div>
                    </div>

                    @if (auth()->check())
                        <div class="px-4 py-3 border-t border-[var(--color-border-light)] shrink-0 flex items-center justify-between gap-3 text-xs bg-[var(--color-surface-alt)]/50">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <div class="w-7 h-7 rounded-full bg-[var(--color-surface)] border border-[var(--color-border)] flex items-center justify-center font-bold text-[11px] text-[var(--color-ink-strong)] shrink-0 overflow-hidden">
                                    <img src="{{ auth()->user()->avatarUrl(56) }}"
                                         alt="{{ auth()->user()->name }}"
                                         class="w-full h-full object-cover rounded-full"
                                         loading="lazy"
                                         referrerpolicy="no-referrer"
                                         onerror="this.onerror=null; this.classList.add('hidden'); if(this.nextElementSibling) this.nextElementSibling.classList.remove('hidden');">
                                    <span class="hidden font-bold text-[11px] text-[var(--color-ink-strong)]">
                                        {{ auth()->user()->initials() }}
                                    </span>
                                </div>
                                <span class="font-semibold text-[var(--color-ink-strong)] truncate">{{ auth()->user()->name }}</span>
                            </div>
                            <form method="POST" action="{{ route('logout') }}" class="shrink-0">
                                @csrf
                                <button type="submit" class="text-[var(--color-status-red)] hover:underline cursor-pointer font-medium flex items-center gap-1">
                                    <i class="fa-solid fa-arrow-right-from-bracket text-[10px]"></i> Sign out
                                </button>
                            </form>
                        </div>
                    @endif
                </nav>
            </div>

            <!-- Stale scheduler warning -->
            @isset($schedulerHeartbeat)
                @if ($schedulerHeartbeat->needsAttention())
                    <div class="border-b {{ $schedulerHeartbeat->isStale() ? 'bg-[var(--color-status-red)]/10 border-[var(--color-status-red)]/30' : 'bg-[var(--color-status-yellow)]/10 border-[var(--color-status-yellow)]/30' }}">
                        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-3 flex items-center justify-between gap-3 text-sm">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <i class="fa-solid {{ $schedulerHeartbeat->isStale() ? 'fa-clock text-[var(--color-status-red)]' : 'fa-triangle-exclamation text-[var(--color-status-yellow)]' }}"></i>
                                <span class="font-semibold text-[var(--color-ink-strong)]">Scheduler alert:</span>
                                <span class="text-[var(--color-ink-muted)] truncate">Crontab has not executed schedule:run in {{ $schedulerHeartbeat->ageLabel() }}. Fleet metrics may lag.</span>
                            </div>
                            <a href="{{ route('docs.show', 'runbooks/scheduler-stuck') }}" class="text-xs font-semibold text-[var(--color-brand)] hover:underline shrink-0">Runbook &rarr;</a>
                        </div>
                    </div>
                @endif
            @endisset

            <!-- Main Content Canvas -->
            <main class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 flex-1 w-full">
                @yield('content')
            </main>

            <!-- Clean Clockwork Control Footer -->
            <footer class="border-t border-[var(--color-border)] bg-[var(--color-surface)] text-xs text-[var(--color-ink-muted)] py-6 mt-16">
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex items-center justify-between flex-wrap gap-4">
                    <div class="flex items-center gap-3">
                        <span class="font-semibold text-[var(--color-ink-strong)]">Clockwork Control</span>
                        <span>·</span>
                        <a href="{{ route('settings.updates.index') }}" class="text-[var(--color-brand)] hover:underline">v{{ config('clockwork.version', '1.0.0') }}</a>
                        <span>·</span>
                        <a href="{{ route('docs.index') }}" class="hover:text-[var(--color-ink-strong)]">Documentation</a>
                    </div>
                    <div>
                        Self-hosted fleet control panel
                    </div>
                </div>
            </footer>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- QUICK JUMP / COMMAND PALETTE MODAL (⌘K)                               -->
    <!-- ===================================================================== -->
    <script>
        window.cwQuickJumpItems = [
            { id: 'servers', section: 'Quick Jump', label: 'Servers Fleet', code: 'GS', kbd: 'G S', icon: 'fa-solid fa-server text-[var(--color-brand)]', url: '{{ route('dashboard') }}', keywords: ['servers', 'fleet', 'droplets', 'boxes', 'vps', 'host'] },
            { id: 'sites', section: 'Quick Jump', label: 'Sites Directory', code: 'GT', kbd: 'G T', icon: 'fa-solid fa-globe text-[var(--color-brand)]', url: '{{ route('sites.index') }}', keywords: ['sites', 'domains', 'websites', 'wordpress'] },
            { id: 'issues', section: 'Quick Jump', label: 'Issues Console', code: 'GI', kbd: 'G I', icon: 'fa-solid fa-triangle-exclamation text-[var(--color-status-yellow)]', url: '{{ route('issues.index') }}', keywords: ['issues', 'alerts', 'warnings', 'down', 'problems'] },
            { id: 'monitoring', section: 'Quick Jump', label: 'Uptime Monitoring', code: 'GM', kbd: 'G M', icon: 'fa-solid fa-heart-pulse text-[var(--color-status-green)]', url: '{{ route('monitoring.index') }}', keywords: ['monitoring', 'uptime', 'status', 'health', 'response time'] },
            { id: 'updates', section: 'Quick Jump', label: 'Updates Manager', code: 'GU', kbd: 'G U', icon: 'fa-solid fa-rotate text-[var(--color-brand)]', url: '{{ route('updates.index') }}', keywords: ['updates', 'plugins', 'themes', 'core', 'wordpress updates'] },
            { id: 'security', section: 'Quick Jump', label: 'Security Scans', code: 'GX', kbd: 'G X', icon: 'fa-solid fa-shield-halved text-[var(--color-brand)]', url: '{{ route('security.scans') }}', keywords: ['security', 'scans', 'malware', 'checksums', 'blacklist', 'sucuri'] },
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('ai-remedy'))
                { id: 'ai-remedy', section: 'Operations', label: 'AiRemedy Triage & Forensics', code: 'GA', kbd: 'G A', icon: 'fa-solid fa-wand-magic-sparkles text-indigo-500', url: '{{ route('ai-remedy.index') }}', keywords: ['airemedy', 'ai remedy', 'ai', 'remedy', 'triage', 'incidents', 'forensics', 'shadow mode', 'spike', 'auto-heal', 'healing'] },
                @if (auth()->user()?->isAdmin())
                { id: 'ai-remedy-settings', section: 'Configuration', label: 'AiRemedy Settings (OpenRouter)', code: null, kbd: null, icon: 'fa-solid fa-brain text-indigo-400', url: '{{ route('ai-remedy.settings') }}', keywords: ['airemedy settings', 'openrouter', 'ai config', 'api key', 'claude', 'gpt'] },
                @endif
            @endif
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('gatekeeper'))
                { id: 'gatekeeper', section: 'Security', label: 'Gatekeeper Login Protection', code: 'GG', kbd: 'G G', icon: 'fa-solid fa-user-shield text-emerald-500', url: '{{ route('settings.gatekeeper.index') }}', keywords: ['gatekeeper', 'llar', 'lockouts', 'login protection', 'brute force', 'ip bans'] },
            @endif
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('email-auth'))
                { id: 'email-auth', section: 'Security', label: 'Email Authentication', code: 'GE', kbd: 'G E', icon: 'fa-solid fa-envelope-circle-check text-indigo-500', url: '{{ route('email-auth.index') }}', keywords: ['email', 'auth', 'spf', 'dkim', 'dmarc', 'dns', 'mx'] },
            @endif
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('feedback'))
                { id: 'feedback', section: 'Operations', label: 'Feedback Backlog & Notes', code: 'GF', kbd: 'G F', icon: 'fa-solid fa-comment-dots text-purple-500', url: '{{ route('feedback.index') }}', keywords: ['feedback', 'bugs', 'tweaks', 'notes', 'claude prompt', 'pins', 'collaboration'] },
            @endif
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('code-snippets'))
                { id: 'snippets', section: 'Operations', label: 'Code Snippets', code: null, kbd: null, icon: 'fa-solid fa-code text-cyan-500', url: '{{ route('snippets.index') }}', keywords: ['snippets', 'code snippets', 'php', 'scripts'] },
            @endif
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('client-management'))
                { id: 'clients', section: 'Operations', label: 'Clients Directory', code: 'GC', kbd: 'G C', icon: 'fa-solid fa-address-book text-sky-500', url: '{{ route('clients.index') }}', keywords: ['clients', 'customer', 'accounts', 'crm'] },
            @endif
            @if (app(\Modules\Core\ModuleStateResolver::class)->isEnabled('client_reports'))
                { id: 'client-reports', section: 'Operations', label: 'Client Reports', code: null, kbd: null, icon: 'fa-solid fa-file-invoice text-sky-400', url: '{{ route('client-reports.index') }}', keywords: ['reports', 'client reports', 'monthly', 'pdf', 'executive'] },
            @endif
            { id: 'capacity', section: 'Operations', label: 'Capacity Dashboard', code: null, kbd: null, icon: 'fa-solid fa-gauge-high text-[var(--color-ink-muted)]', url: '{{ route('capacity.index') }}', keywords: ['capacity', 'ram', 'cpu', 'disk', 'resources', 'sizing'] },
            { id: 'server-updates', section: 'Operations', label: 'Fleet OS Updates', code: null, kbd: null, icon: 'fa-solid fa-cube text-[var(--color-ink-muted)]', url: '{{ route('operations.server-updates.index') }}', keywords: ['server updates', 'os updates', 'apt', 'ubuntu', 'packages', 'reboot'] },
            { id: 'maintenance-history', section: 'Operations', label: 'Maintenance History', code: null, kbd: null, icon: 'fa-solid fa-clock-rotate-left text-[var(--color-ink-muted)]', url: '{{ route('maintenance-history.index') }}', keywords: ['maintenance history', 'logs', 'audit', 'completed updates'] },
            @if (auth()->user()?->isAdmin())
            { id: 'credentials', section: 'Operations', label: 'Bulk SSH Passwords', code: null, kbd: null, icon: 'fa-solid fa-key text-[var(--color-ink-muted)]', url: '{{ route('servers.credentials.bulk') }}', keywords: ['credentials', 'ssh', 'passwords', 'keys'] },
            @endif
            { id: 'scheduled-jobs', section: 'Operations', label: 'Scheduled Jobs & Heartbeat', code: 'GJ', kbd: 'G J', icon: 'fa-solid fa-clock text-amber-500', url: '{{ route('settings.scheduled-jobs.index') }}', keywords: ['scheduled jobs', 'cron', 'heartbeat', 'scheduler', 'background tasks'] },
            { id: 'review-queue', section: 'Security', label: 'Security Review Queue', code: 'GQ', kbd: 'G Q', icon: 'fa-solid fa-shield-virus text-rose-500', url: '{{ route('review-queue.index') }}', keywords: ['review queue', 'threats', 'security', 'blocked ips', 'bans', 'fail2ban'] },
            { id: 'settings', section: 'Configuration', label: 'Global Settings Hub', code: null, kbd: null, icon: 'fa-solid fa-sliders text-[var(--color-ink-muted)]', url: '{{ route('settings.index') }}', keywords: ['settings', 'preferences', 'configuration', 'config'] },
            @if (auth()->user()?->isAdmin())
            { id: 'users', section: 'Configuration', label: 'Users & Access Control', code: null, kbd: null, icon: 'fa-solid fa-users text-[var(--color-ink-muted)]', url: '{{ route('settings.users.index') }}', keywords: ['users', 'team', 'roles', 'admin', 'operator', 'accounts', 'allowlist'] },
            @endif
            { id: 'modules', section: 'Configuration', label: 'Module Directory', code: null, kbd: null, icon: 'fa-solid fa-cubes text-[var(--color-ink-muted)]', url: '{{ route('settings.modules.index') }}', keywords: ['modules', 'plugins', 'directory', 'catalog', 'extensions', 'features'] },
            { id: 'updates-platform', section: 'Configuration', label: 'Platform Version & Updates', code: null, kbd: null, icon: 'fa-solid fa-cloud-arrow-up text-[var(--color-ink-muted)]', url: '{{ route('settings.updates.index') }}', keywords: ['platform updates', 'version', 'release', 'upgrade', 'git pull'] },
            { id: 'notifications', section: 'Configuration', label: 'Notification Channels', code: null, kbd: null, icon: 'fa-solid fa-bell text-[var(--color-ink-muted)]', url: '{{ route('settings.notifications.index') }}', keywords: ['notifications', 'alerts', 'slack', 'mattermost', 'twilio', 'channels'] },
            @if (auth()->user()?->isAdmin())
            { id: 'integrations', section: 'Configuration', label: 'Integration Credentials', code: null, kbd: null, icon: 'fa-solid fa-plug text-[var(--color-ink-muted)]', url: '{{ route('settings.integrations.index') }}', keywords: ['integrations', 'credentials', 'api keys', 'tokens', 'cloud', 'digitalocean', 'vultr', 'hetzner'] },
            @endif
            { id: 'docs', section: 'Configuration', label: 'Documentation & Runbooks', code: 'GD', kbd: 'G D', icon: 'fa-solid fa-book-bookmark text-[var(--color-brand)]', url: '{{ route('docs.index') }}', keywords: ['documentation', 'docs', 'runbooks', 'api', 'help', 'guides'] }
        ];
    </script>
    <div id="cw-quick-jump-modal"
         x-show="paletteOpen"
         x-cloak
         class="fixed inset-0 z-50 overflow-y-auto p-4 sm:p-6 md:p-20 flex items-start justify-center"
         role="dialog"
         aria-modal="true"
         aria-label="Quick Jump Palette"
         @keydown.escape.prevent="paletteOpen = false">
        <div class="fixed inset-0 bg-black/60 backdrop-blur-xs transition-opacity" @click="paletteOpen = false"></div>

        <div class="relative w-full max-w-xl transform overflow-hidden rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl transition-all"
             @click.outside="paletteOpen = false">
            <div class="relative">
                <i class="fa-solid fa-terminal pointer-events-none absolute left-4 top-3.5 text-[var(--color-ink-soft)] text-sm"></i>
                <input type="text"
                       x-model="paletteQuery"
                       @input="onPaletteInput()"
                       @keydown.down.prevent="paletteDown()"
                       @keydown.up.prevent="paletteUp()"
                       @keydown.enter.prevent="selectCurrent()"
                       class="h-12 w-full border-0 bg-transparent pl-11 pr-10 text-[var(--color-ink-strong)] placeholder:text-[var(--color-ink-soft)] focus:ring-0 text-sm font-sans"
                       placeholder="Search servers, sites, features, settings, or jump codes… (Esc to exit)"
                       x-ref="paletteInput">
                <div x-show="searchLoading" class="absolute right-4 top-3.5 pointer-events-none text-xs text-[var(--color-brand)]">
                    <i class="fa-solid fa-circle-notch fa-spin"></i>
                </div>
            </div>

            <div class="border-t border-[var(--color-border-light)] max-h-80 overflow-y-auto p-2 text-xs divide-y divide-[var(--color-border-light)]">
                <template x-for="group in groupedPaletteItems" :key="group.section">
                    <div class="py-1">
                        <div class="px-3 py-1.5 text-[10px] uppercase font-semibold text-[var(--color-ink-soft)] tracking-wider" x-text="group.section"></div>
                        <template x-for="item in group.items" :key="item.id">
                            <a :href="item.url"
                               :id="'cw-palette-item-' + getItemGlobalIndex(item)"
                               @click.prevent="navigateTo(item.url)"
                               @mouseenter="paletteSelectedIndex = getItemGlobalIndex(item)"
                               class="flex items-center justify-between px-3 py-2 rounded-lg transition-colors cursor-pointer select-none"
                               :class="paletteSelectedIndex === getItemGlobalIndex(item) ? 'bg-[var(--color-surface-alt)] text-[var(--color-ink-strong)] ring-1 ring-[var(--color-border-light)] font-medium' : 'text-[var(--color-ink-strong)] hover:bg-[var(--color-surface-alt)]'">
                                <span class="flex items-center gap-2.5 truncate">
                                    <i :class="item.icon" class="w-4 text-center shrink-0"></i>
                                    <span class="truncate flex items-center gap-2">
                                        <span x-text="item.label" class="truncate font-medium"></span>
                                        <template x-if="item.sublabel">
                                            <span class="text-[11px] text-[var(--color-ink-muted)] truncate" x-text="item.sublabel"></span>
                                        </template>
                                    </span>
                                </span>
                                <template x-if="item.kbd">
                                    <kbd class="cmd-kbd shrink-0" x-text="item.kbd"></kbd>
                                </template>
                            </a>
                        </template>
                    </div>
                </template>

                <div x-show="filteredPaletteItems.length === 0 && !searchLoading" class="py-8 text-center text-xs text-[var(--color-ink-muted)]">
                    No destinations, servers, or sites matching "<span class="font-medium text-[var(--color-ink-strong)]" x-text="paletteQuery"></span>"
                </div>
            </div>

            <div class="p-2.5 border-t border-[var(--color-border-light)] bg-[var(--color-surface-alt)]/50 text-[10px] text-[var(--color-ink-soft)] flex items-center justify-between">
                <span>Navigate with <kbd class="cmd-kbd">↑</kbd> <kbd class="cmd-kbd">↓</kbd> · Select with <kbd class="cmd-kbd">↵</kbd></span>
            </div>
        </div>
    </div>
    {{-- Global Confirmation & Prompt Modal --}}
    <x-confirm-modal />

    @if (auth()->check() && app(\Modules\Core\ModuleStateResolver::class)->isEnabled('feedback'))
        @include('feedback::_overlay')
    @endif

    @if (auth()->check() && app(\Modules\Core\ModuleStateResolver::class)->isEnabled('ai-remedy'))
        @include('ai-remedy::_server_modal')
    @endif
</body>
</html>
