{{-- The fixed price of a statue of the size on the slider (App\Domain\Farm\StatuePrice, resources/js/calc/figure.ts keeps it in
     step with the slider). Shown only where the print on our farm is offered (a closed farm shows no print prices, NextStep::mode)
     and while the setting has tiers. The amounts come ready in the visitor's currency (Money::price), so the script only picks.
     $mm: the size the slider starts at. --}}
@php
    $statueTiers = \App\Support\NextStep::mode() === \App\Support\NextStep::FARM ? app(\App\Domain\Farm\StatuePrice::class)->tiers() : [];
    if ($statueTiers) {
        $shown = array_map(fn ($t) => [$t[0], \App\Support\Money::price($t[1])->format()], $statueTiers);
        $over = __('figure.price.from', ['price' => \App\Support\Money::price(end($statueTiers)[1])->format()]);
        $first = collect($shown)->first(fn ($t) => $mm <= $t[0] + 1e-6)[1] ?? $over;
    }
@endphp
@if($statueTiers)
    <p id="figure-price" class="mt-2 text-sm text-ink" data-tiers="{{ json_encode($shown) }}" data-over="{{ $over }}" data-label="{{ __('figure.price', ['price' => ':price']) }}" aria-live="polite">
        <span data-price-text class="font-semibold">{{ __('figure.price', ['price' => $first]) }}</span>
        <span class="block text-xs text-muted">{{ __('figure.price.note') }}</span>
    </p>
@endif
