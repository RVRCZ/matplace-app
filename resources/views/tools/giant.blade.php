{{-- The giant statue (/tools/giant, docs/AW.md): the page of the bust (tools/figure.blade.php) and of the part (tools/part.blade.php) for a figure up to three
     metres. The window in the viewer takes the figure three ways side by side (a photo, a model file, an earlier design); the panel holds the height, the
     finish, the base and the colour; under them the price (a range at first, the fixed price once the figure is cut) and the way into the order.
     resources/js/calc/giant.ts drives it. Every number (the heights, the limit of pieces, the share of the deposit) comes from config/farm.php `giant`. --}}
@php
    $giant = config('farm.giant');
    $keys = ['giant.need_photo', 'giant.need_consent', 'giant.photo.working', 'giant.photo.done', 'giant.photo.failed', 'giant.photo.rejected', 'giant.upload.working', 'giant.upload.failed', 'giant.mine.pick',
        'giant.status.parts.one', 'giant.status.parts.few', 'giant.status.parts.other', 'giant.status.cut.one', 'giant.status.cut.few', 'giant.status.cut.other', 'giant.status.days.one', 'giant.status.days.few', 'giant.status.days.other',
        'giant.status.kg', 'giant.status.cutting', 'giant.stage.loading', 'giant.stage.thinning', 'giant.stage.repairing', 'giant.stage.cutting', 'giant.stage.joints', 'giant.stage.numbers', 'giant.stage.layout',
        'giant.stage.hollowing', 'giant.stage.measuring', 'giant.stage.done', 'giant.price.range', 'giant.price.note.range', 'giant.price.note.fixed', 'param.go.buy', 'giant.go.preparing',
        'giant.days.one', 'giant.days.few', 'giant.days.other', 'giant.days.range.one', 'giant.days.range.few', 'giant.days.range.other', 'giant.days.note', 'giant.deposit', 'giant.ship.parcel', 'giant.ship.pallet',
        'giant.warn.thin_parts', 'giant.warn.small_pieces_dropped', 'giant.error.too_many_pieces', 'giant.error.too_big', 'giant.error.edit_failed', 'giant.error.thin', 'giant.error.price',
        'giant.later.sent', 'giant.later.failed', 'toolpage.status.empty', 'figure.limit.tomorrow',
        'giant.inquiry.price', 'giant.inquiry.note', 'giant.inquiry.go', 'giant.inquiry.sending', 'giant.inquiry.sent', 'giant.inquiry.failed', 'giant.inquiry.done_go'];
    $i18n = collect($keys)->mapWithKeys(fn ($k) => [$k => __($k, ['n' => ':n', 'm' => ':m', 'kg' => ':kg', 'd' => ':d', 'price' => ':price', 'from' => ':from', 'to' => ':to', 'amount' => ':amount', 'rest' => ':rest', 'percent' => ':percent', 'max' => ':max', 'cm' => ':cm'])])->all()
        + ['photo.too_big' => __('photo.too_big', ['mb' => \App\Http\Controllers\Api\GenerationController::PHOTO_MB])];
    $bust = app(\App\Domain\Generation\BustStyles::class);
    // the figure is stood on a round base or on nothing: what the owner has not hidden (BustStyles)
    $pedestal = in_array('round', $bust->allowed(), true) ? 'round' : 'none';
    $choice = 'cursor-pointer rounded-lg border border-slate-300 bg-white text-center text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action';
@endphp

@extends('tools.page', ['tool' => 'giant', 'module' => 'giant', 'lead' => __('giant.lead'), 'available' => true, 'sample' => __('giant.sample'), 'more' => true, 'noQty' => true, 'barPrice' => 'giant-price-amount', 'barPrice' => 'giant-price-amount',
    'sections' => ['size' => __('giant.section.size'), 'color' => __('giant.section.color')]])

@push('head')
<script>
    {{-- the shared upload helper (resources/js/calc/api.ts) reads its routes from here, as on the edit tools; without it "Soubor" failed with "uploads" undefined (Roman, 1 Dec 2026) --}}
    {{-- the sentences of a model that was not started, in the words of this page (App\Domain\Generation\Refusals, resources/js/calc/refusal.ts) --}}
    window.MP_REFUSALS = @json(\App\Domain\Generation\Refusals::forPage('giant'));
    window.MP_ROUTES = { home: @json(route('home')), uploads: @json(route('api.uploads.store')), files: @json(url('/api/files')) };
    window.MP_GIANT = { plan: @json(route('api.giant.plan')), mine: @json(route('api.giant.mine')), cut: @json(route('api.giant.cut')), later: @json(route('api.giant.later')), quote: @json(url('/api/giant')),
        generate: @json(route('api.generate.store')), show: @json(url('/api/generate')), files: @json(url('/api/files')), home: @json(route('home')), maxMb: {{ \App\Http\Controllers\Api\GenerationController::PHOTO_MB }},
        register: @json(auth()->guest() && \Illuminate\Support\Facades\Route::has('register') ? route('register') : null), generator: @json($generator),
        min: {{ (int) $giant['min_height_cm'] }}, max: {{ (int) $giant['max_height_cm'] }}, def: {{ (int) $giant['default_height_cm'] }}, max_parts: {{ (int) $giant['max_parts'] }},
        pedestal: @json($pedestal), target_mm: 250, go: @json(\App\Support\NextStep::text('param.go', [], 'giant')), color_default: @json((string) config('farm.figure_color.hex', '#a9713f')), i18n: @json($i18n) };
</script>
@endpush

@section('viewer-empty'){{ __('giant.window.title') }}@endsection

@section('viewer-drop')
    @include('tools._giant_drop', ['generator' => $generator])
@endsection

@section('panel')
<x-tool-section id="size" :title="__('giant.section.size')">
    <label class="lbl">{{ __('giant.height') }} <span id="giant-height-val" class="num font-normal text-muted">{{ (int) $giant['default_height_cm'] }} cm</span>
        <input id="giant-height" type="range" min="{{ (int) $giant['min_height_cm'] }}" max="{{ (int) $giant['max_height_cm'] }}" step="10" value="{{ (int) $giant['default_height_cm'] }}" class="mt-1 w-full accent-ink" aria-describedby="giant-height-note">
    </label>
    <p id="giant-height-note" class="text-xs text-muted">{{ __('giant.height.note', ['cm' => (int) $giant['default_height_cm']]) }}</p>

    <fieldset class="mt-3">
        <legend class="text-sm font-semibold text-ink">{{ __('giant.finish') }}</legend>
        <div class="mt-1 grid grid-cols-2 gap-2" role="radiogroup">
            @foreach(['smooth', 'supports'] as $k)
                <label class="{{ $choice }} p-2 text-sm"><input type="radio" name="giant_finish" value="{{ $k }}" @checked($k === 'smooth') class="sr-only"><div class="font-medium">{{ __('giant.finish.'.$k) }}</div><div class="text-xs text-muted">{{ __('giant.finish.'.$k.'.hint') }}</div></label>
            @endforeach
        </div>
    </fieldset>

    <fieldset class="mt-3">
        <legend class="text-sm font-semibold text-ink">{{ __('giant.base') }}</legend>
        <div class="mt-1 grid grid-cols-2 gap-2" role="radiogroup">
            @foreach(['none', 'plate'] as $k)
                <label class="{{ $choice }} p-2 text-sm"><input type="radio" name="giant_base" value="{{ $k }}" @checked($k === 'none') class="sr-only"><div class="font-medium">{{ __('giant.base.'.$k) }}</div><div class="text-xs text-muted">{{ __('giant.base.'.$k.'.hint') }}</div></label>
            @endforeach
        </div>
    </fieldset>
</x-tool-section>

<x-tool-section id="color" :title="__('giant.section.color')">
    <div class="tool-swatch-row">
        <button type="button" class="tool-swatch" id="giant-color" aria-label="{{ __('giant.color.pick') }}"></button>
        <span class="text-sm text-ink">{{ __('giant.color.pick') }}</span>
    </div>
    <p class="text-xs text-muted">{{ __('giant.color.hint') }}</p>
</x-tool-section>

{{-- the price right under the tiles: a range until the figure is cut, the fixed price after it; never "we will count it after you press" --}}
{{-- a closed farm names no price to a visitor who is not an admin (PricesShown, docs/AL.md §23.9): the card stays for the script, never shown --}}
<div id="giant-price" class="card mt-3 p-4 @if(\App\Support\PricesShown::hidden()) !hidden @endif">
    <div class="text-xs text-muted">{{ __('giant.price.label') }}</div>
    <div class="num text-lg font-semibold text-ink" id="giant-price-amount" aria-live="polite">–</div>
    <p id="giant-price-note" class="mt-1 text-xs text-muted">{{ __('giant.price.note.range') }}</p>
    <p id="giant-days" class="mt-2 hidden text-sm text-ink"></p>
    <p id="giant-deposit" class="mt-1 hidden text-sm font-medium text-ink"></p>
    <p id="giant-ship" class="mt-1 hidden text-xs text-muted"></p>
    <p id="giant-warn" class="mt-1 hidden text-xs text-muted"></p>
    <p id="giant-approval" class="mt-2 text-xs text-muted">{{ __('giant.price.approval') }}</p>
    {{-- above the inquiry line no price is shown (App\Domain\Tools\GiantInquiries, Roman 5 Dec 2026): the visitor leaves an e-mail and gets the offer --}}
    <div id="giant-inquiry" class="mt-3 hidden space-y-2 border-t border-line pt-3">
        <p class="text-sm text-ink">{{ __('giant.inquiry.lead') }}</p>
        <label class="block text-xs font-medium text-ink">{{ __('giant.inquiry.email') }}<input id="giant-inquiry-email" type="email" maxlength="190" autocomplete="email" class="field !mt-1 text-sm" value="{{ auth()->user()?->email }}"></label>
        <div class="grid grid-cols-2 gap-2">
            <label class="block text-xs font-medium text-ink">{{ __('giant.inquiry.name') }}<input id="giant-inquiry-name" type="text" maxlength="120" autocomplete="name" class="field !mt-1 text-sm" value="{{ auth()->user()?->name }}"></label>
            <label class="block text-xs font-medium text-ink">{{ __('giant.inquiry.phone') }}<input id="giant-inquiry-phone" type="tel" maxlength="40" autocomplete="tel" class="field !mt-1 text-sm"></label>
        </div>
        <label class="block text-xs font-medium text-ink">{{ __('giant.inquiry.note_label') }}<textarea id="giant-inquiry-note" rows="2" maxlength="2000" class="field !mt-1 text-sm" placeholder="{{ __('giant.inquiry.note_ph') }}"></textarea></label>
        <label class="flex items-start gap-2 text-xs text-ink"><input id="giant-inquiry-consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('giant.inquiry.consent') }}</span></label>
        <button type="button" id="giant-inquiry-send" class="btn-primary w-full text-sm">{{ __('giant.inquiry.send') }}</button>
        <p id="giant-inquiry-msg" class="text-xs" aria-live="polite"></p>
    </div>
</div>
@endsection

@section('price-note'){{ __('giant.go.hint') }}@endsection

@section('stage')
{{-- the cut: what it says while it runs, when it is done, and when it could not be made --}}
<div id="giant-cut" class="card hidden p-4 text-sm" role="status" aria-live="polite">
    <p id="giant-cut-text" class="text-ink"></p>
    <button type="button" id="giant-show-parts" class="btn-secondary mt-2 hidden text-sm">{{ __('giant.show_parts') }}</button>
</div>
<div id="giant-fail" class="card hidden p-4 text-sm" role="alert">
    <p class="font-medium text-ink" data-fail-text></p>
    <div class="mt-2 flex flex-wrap gap-2">
        <button type="button" id="giant-other" class="btn-secondary gap-1.5 text-sm"><x-icon name="upload" class="h-4 w-4" />{{ __('giant.fail.other') }}</button>
        <button type="button" id="giant-later-open" class="btn-secondary gap-1.5 text-sm">{{ __('giant.fail.later') }}</button>
    </div>
    <div id="giant-later" class="mt-3 hidden space-y-2">
        <label class="block text-xs font-medium text-ink">{{ __('giant.later.email') }}<input id="giant-later-email" type="email" maxlength="190" autocomplete="email" class="field !mt-1 text-sm"></label>
        <label class="flex items-start gap-2 text-xs text-ink"><input id="giant-later-consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('giant.later.consent') }}</span></label>
        <button type="button" id="giant-later-send" class="btn-primary text-sm">{{ __('giant.later.send') }}</button>
        <p id="giant-later-msg" class="text-xs" aria-live="polite"></p>
    </div>
</div>
@endsection

@section('more')
<div class="grid gap-3">
    <label class="lbl">{{ __('giant.wall') }}
        <select id="giant-wall" class="field">
            <option value="0">{{ __('giant.wall.auto') }}</option>
            @foreach([3, 4, 5] as $mm)<option value="{{ $mm }}">{{ $mm }} mm</option>@endforeach
        </select>
    </label>
    <label class="lbl">{{ __('giant.joint') }}
        <select id="giant-joint" class="field">
            <option value="pins">{{ __('giant.joint.pins') }}</option>
            <option value="dovetail">{{ __('giant.joint.dovetail') }}</option>
        </select>
    </label>
    <label class="flex items-start gap-2 text-sm text-ink"><input id="giant-numbers" type="checkbox" checked class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('giant.numbers') }}</span></label>
    <p class="text-xs text-muted">{{ __('giant.more.note') }}</p>
</div>
@endsection
