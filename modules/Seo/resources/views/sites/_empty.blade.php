{{--
    What a client page shows when it has nothing yet: what is missing, and
    the one thing to do about it.

    key     short name, for data-empty-state
    icon    Font Awesome class
    title   what is missing
    body    one or two sentences on what doing the action gives
    action  the button's words
    href    where the action goes (a form on this page, or another page), or
    form    ['action' => url, 'fields' => [name => value], 'confirm' => ?string,
             'feature' => ?string, 'cost' => ?float, 'kind' => ?string, 'disabled' => bool]
            for an action that posts; it is drawn as a priced button
    compact true inside a card that already has a heading
--}}
<div class="{{ ($compact ?? false) ? 'py-4' : 'px-5 py-10' }} text-center" data-empty-state="{{ $key }}">
    @unless ($compact ?? false)
        <div class="mx-auto mb-3 w-10 h-10 rounded-full bg-[var(--color-surface-alt)] flex items-center justify-center text-[var(--color-ink-soft)]">
            <i class="{{ $icon ?? 'fa-solid fa-inbox' }}"></i>
        </div>
    @endunless
    <p class="text-sm font-medium text-[var(--color-ink-strong)]">{{ $title }}</p>
    @isset($body)
        <p class="text-sm text-[var(--color-ink-muted)] mt-1 max-w-xl mx-auto">{{ $body }}</p>
    @endisset
    @if (isset($form))
        <form method="POST" action="{{ $form['action'] }}" class="mt-4" data-empty-action
              @if (! empty($form['confirm'])) onsubmit="return confirm(@js($form['confirm']))" @endif>
            @csrf
            @foreach (($form['fields'] ?? []) as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            @include('seo::sites._priced-button', [
                'label' => $action, 'feature' => $form['feature'] ?? null, 'cost' => $form['cost'] ?? null, 'kind' => $form['kind'] ?? 'about',
                'class' => 'btn-primary text-sm px-4 py-2', 'disabled' => $form['disabled'] ?? false,
            ])
        </form>
    @elseif (isset($href))
        <a href="{{ $href }}" class="btn-primary text-sm px-4 py-2 mt-4 inline-flex items-center gap-2" data-empty-action>{{ $action }}</a>
    @endif
</div>
