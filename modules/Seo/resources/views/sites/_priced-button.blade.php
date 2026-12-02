{{--
    A submit button that says what it costs, the same way everywhere:
    the price in the label, what is left of the caps on hover.

    label    the action, e.g. "Buy list"
    feature  a Modules\Seo\DataForSeo\Feature constant, or null for a free action
    cost     USD, or null / 0 for a free action
    kind     'about' (default) or 'up_to' when the cost is a ceiling
    unit     optional, e.g. "a keyword a month"
    class    button classes (default: small pill)
    disabled optional
    icon     optional Font Awesome class
--}}
@php
    $feature = $feature ?? null;
    $cost = isset($cost) ? (float) $cost : null;
    $tag = \Modules\Seo\DataForSeo\PriceTag::tag($feature === null ? null : $cost, $kind ?? 'about', $unit ?? null);
    $free = $tag === 'Free';
@endphp
<button type="submit" class="{{ $class ?? 'btn-pill-nav text-xs' }}" @disabled($disabled ?? false)
        title="{{ $price->hint($feature, $cost) }}" data-priced="{{ $free ? 'free' : ($feature ?? '') }}">
    @isset($icon)<i class="{{ $icon }}"></i> @endisset{{ $label }}
    <span class="font-data font-normal opacity-80 whitespace-nowrap" data-price>· {{ $tag }}</span>
</button>
