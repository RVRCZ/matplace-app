{{-- The fixed price of a statue of the size on the slider (App\Domain\Farm\StatuePrice, resources/js/calc/figure.ts keeps it in
     step with the slider). Shown only where the print on our farm is offered (a closed farm shows no print prices, NextStep::mode)
     and while the setting has tiers. The amounts come ready in the visitor's currency (Money::price), so the script only picks.
     $mm: the size the slider starts at; $tool: the page's tool. Where the page goes straight to the order (NextStep::direct) the
     main button names the same price, "Objednat za X" (data-buy; over the last tier, where only "from X" is known, it stays
     "Pokračovat"; docs/AN.md §29). --}}
@php
    $statueTiers = \App\Support\NextStep::mode() === \App\Support\NextStep::FARM ? app(\App\Domain\Farm\StatuePrice::class)->tiers() : [];
    if ($statueTiers) {
        $shown = array_map(fn ($t) => [$t[0], \App\Support\Money::price($t[1])->format()], $statueTiers);
        $over = __('figure.price.from', ['price' => \App\Support\Money::price(end($statueTiers)[1])->format()]);
        $first = collect($shown)->first(fn ($t) => $mm <= $t[0] + 1e-6)[1] ?? $over;
    }
@endphp
@if(\App\Domain\Farm\ProductPrice::shown())
    @include('tools._product_price')
@endif
@if($statueTiers && ($tool !== 'pet' || ! \App\Domain\Farm\ProductPrice::enabled()))
    <p id="figure-price" @if(\App\Domain\Farm\ProductPrice::enabled()) hidden @endif class="mt-2 text-sm text-ink" data-tiers="{{ json_encode($shown) }}" data-over="{{ $over }}" data-label="{{ __('figure.price', ['price' => ':price']) }}"
        @if(\App\Support\NextStep::direct($tool ?? null)) data-buy="{{ __('param.go.buy', ['price' => ':price']) }}" @endif aria-live="polite">
        <span data-price-text class="font-semibold">{{ __('figure.price', ['price' => $first]) }}</span>
        <span class="block text-xs text-muted">{{ __('figure.price.note') }}</span>
    </p>
@endif
