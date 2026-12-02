{{--
    How current a block's data is: "Search Console through Nov 30 · synced 2 h ago".
    lines  from Modules\Seo\Services\Freshness
    class  optional extra classes
--}}
@if (($lines ?? []) !== [])
    <p class="text-xs text-[var(--color-ink-soft)] {{ $class ?? 'mt-1' }}" data-freshness>
        <i class="fa-regular fa-clock mr-1"></i>
        @foreach ($lines as $line)
            <span data-freshness-source="{{ $line['source'] }}" @if ($line['stale']) data-stale class="text-[var(--color-status-yellow)]" title="Older than expected. Check the status in the header above." @endif>{{ $line['text'] }}</span>@unless ($loop->last)<span class="mx-1.5 opacity-50">|</span>@endunless
        @endforeach
    </p>
@endif
