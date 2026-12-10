{{-- The tool page of a technical part (docs/AV.md, round 2): the shape of the bust's page (tools/figure.blade.php) with the AI designer behind it.
     The window in the viewer takes up to three photos and a sentence, asks for two or three dimensions with an estimate, and designs the part;
     the panel then holds the dimensions as sliders, the colour, the range of the price and the way into the order. resources/js/calc/part.ts drives it. --}}
@php
    $keys = ['part.need_input', 'part.rejected', 'part.create', 'part.creating', 'part.block.input', 'part.block.consent', 'part.block.asking', 'part.generating', 'part.done', 'part.failed',
        'part.later.sent', 'part.later.failed', 'part.refine.working', 'part.price.range', 'part.price.note', 'part.price.note.quote', 'param.go.buy', 'part.restored', 'part.gone', 'part.fits', 'part.slot.part', 'part.slot.place',
        'part.slot.ruler', 'part.slot.remove', 'part.unavailable',
        'design.params.hint', 'design.source', 'design.params.rendering', 'design.params.failed', 'design.source.given', 'design.source.photo', 'design.source.default', 'ai_designer.failed', 'figure.consent.change',
        'photo.too_big', 'figure.limit.register', 'figure.limit.tomorrow'];
    $i18n = collect($keys)->mapWithKeys(fn ($k) => [$k => __($k, ['n' => ':n', 'm' => ':m', 'price' => ':price', 'from' => ':from', 'to' => ':to'])])->all()
        + ['photo.too_big' => __('photo.too_big', ['mb' => \App\Http\Controllers\Api\GenerationController::PHOTO_MB])];
@endphp

@extends('tools.page', ['tool' => 'part', 'module' => 'part', 'lead' => __('part.lead'), 'available' => $available, 'unavailable' => __('part.unavailable'), 'sample' => __('part.generating'),
    'more' => true, 'barPrice' => 'part-price-amount',
    'sections' => ['dims' => __('part.section.dims'), 'color' => __('part.section.color')]])

@push('head')
<script>
    {{-- the sentences of a model that was not started, in the words of this page (App\Domain\Generation\Refusals, resources/js/calc/refusal.ts) --}}
    window.MP_REFUSALS = @json(\App\Domain\Generation\Refusals::forPage('part'));
    window.MP_PART = { ask: @json(route('api.part.ask')), design: @json(route('api.part.design')), later: @json(route('api.part.later')), color: @json(url('/api/part')), show: @json(url('/api/generate')),
        home: @json(route('home')), maxMb: {{ \App\Http\Controllers\Api\GenerationController::PHOTO_MB }}, register: @json(auth()->guest() && \Illuminate\Support\Facades\Route::has('register') ? route('register') : null),
        color_default: @json((string) config('farm.figure_color.hex', '#a9713f')), i18n: @json($i18n) };
</script>
@endpush

@section('viewer-empty'){{ __('part.dims.empty') }}@endsection

@section('viewer-drop')
@if($available)
    @include('tools._part_drop', ['freeGuest' => $freeGuest])
@endif
@endsection

@section('panel')
{{-- the dimensions: a slider and a number for every parameter of the script, as the calculator's page of a part has them (calculator.ts showScadParams) --}}
<x-tool-section id="dims" :title="__('part.section.dims')">
    <p id="part-dims-empty" class="text-sm text-muted">{{ __('part.dims.empty') }}</p>
    <div id="part-dims" class="hidden space-y-3">
        <p id="part-summary" class="text-sm text-ink"></p>
        <div id="part-dims-list" class="space-y-3"></div>
        <p id="part-dims-msg" class="text-xs text-muted" aria-live="polite"></p>
        <div id="part-echoes" class="hidden">
            <h3 class="text-xs font-semibold text-ink">{{ __('design.echoes') }}</h3>
            <pre id="part-echoes-list" class="mt-1 whitespace-pre-wrap font-sans text-xs text-muted"></pre>
        </div>
        <p id="part-notes" class="hidden text-xs text-muted"></p>
        <p class="text-xs text-muted">{{ __('part.fits') }}</p>
        <a id="part-source" href="#" class="hidden text-xs font-medium text-action-dark underline"></a>
    </div>
</x-tool-section>

<x-tool-section id="color" :title="__('part.section.color')">
    <div class="tool-swatch-row">
        <button type="button" class="tool-swatch" id="part-color" aria-label="{{ __('part.color.pick') }}"></button>
        <span class="text-sm text-ink">{{ __('part.color.pick') }}</span>
    </div>
    <p class="text-xs text-muted">{{ __('part.color.hint') }}</p>
</x-tool-section>

{{-- the range of the price from the estimate, right under the tiles; never "we will count it after you press" --}}
{{-- a closed farm names no price to a visitor who is not an admin (PricesShown, docs/AL.md §23.9): the card stays for the script, never shown --}}
<div id="part-price" class="card mt-3 hidden p-4 @if(\App\Support\PricesShown::hidden()) !hidden @endif">
    <div class="text-xs text-muted">{{ __('part.price.label') }}</div>
    <div class="num text-lg font-semibold text-ink" id="part-price-amount" aria-live="polite"></div>
    {{-- the range's note, or the binding price's once the farm gave one (part.ts quoted) --}}
    <p id="part-price-note" class="mt-1 text-xs text-muted">{{ __('part.price.note') }}</p>
</div>

{{-- "Want to change something?": the wish in words, as the bust has its wish (the designer writes a new script from the old one) --}}
<form id="part-refine" class="card mt-3 hidden p-4" novalidate>
    <label for="part-refine-text" class="block text-sm font-semibold text-ink">{{ __('part.refine.title') }}</label>
    <input id="part-refine-text" type="text" maxlength="300" class="field" placeholder="{{ __('part.refine.ph') }}">
    <button type="submit" class="btn-secondary mt-2 w-full text-sm">{{ __('part.refine.send') }}</button>
    <p id="part-refine-msg" class="mt-1 text-xs text-muted" aria-live="polite"></p>
</form>
@endsection

@section('more')
<p class="text-xs text-muted">{{ __('part.more.note') }}</p>
@endsection
