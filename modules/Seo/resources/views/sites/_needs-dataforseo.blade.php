{{-- Shown on a client page whose feature is bought from DataForSEO, while no
     DataForSEO login is saved. $what says what the page can't do yet, $cost
     what it costs once it can. Nothing here spends anything. --}}
<div class="mb-6 p-5 rounded-xl border border-dashed border-[var(--color-border)] bg-[var(--color-surface-alt)]/40 flex flex-wrap items-center gap-4" data-needs-dataforseo>
    <i class="fa-solid fa-coins text-2xl text-[var(--color-ink-soft)]"></i>
    <div class="min-w-0 flex-1 basis-56 text-sm">
        <p class="font-medium text-[var(--color-ink-strong)]">{{ $what }}</p>
        <p class="text-xs text-[var(--color-ink-muted)] mt-1">
            This comes from DataForSEO, a pay-as-you-go data source that isn't set up yet. {{ $cost }}
            Spending is held by the monthly caps on SEO → Settings.
        </p>
    </div>
    @if (auth()->user()?->isAdmin())
        <a href="{{ route('seo.settings') }}#dataforseo" class="btn-pill-nav text-xs whitespace-nowrap">Set up on Settings</a>
    @else
        <span class="text-xs text-[var(--color-ink-soft)] whitespace-nowrap">Ask an admin to set it up</span>
    @endif
</div>
