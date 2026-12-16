{{-- The trophy (/tools/trophy, docs/AX.md): a figure on a base with a name, alone or as a series with names. The page of the bust (tools/figure.blade.php) and of
     the giant statue (tools/giant.blade.php) in one: the window in the viewer offers our ready-made figures first and, smaller, three more ways (a photo, a model file of
     the visitor's own, a description), then asks for the lettering; the tiles are the lettering, the style, the size and the base; under them the names of a series and the price (one piece = the fixed
     price of its figure's height, from two pieces × that same band: TrophySeriesPrice, docs/AX.md §19). resources/js/calc/trophy.ts drives it. --}}
@php
    $keys = ['trophy.quick.retry', 'trophy.quick.colors', 'trophy.quick.total', 'trophy.quick.estimate', 'trophy.quick.quantity', 'trophy.quick.gold', 'trophy.quick.silver', 'trophy.quick.bronze', 'trophy.quick.changed', 'trophy.need_photo', 'trophy.need_consent', 'trophy.photo.working', 'trophy.photo.failed', 'trophy.photo.rejected', 'trophy.upload.working', 'trophy.upload.failed', 'trophy.making', 'trophy.error.failed',
        'trophy.error.name_too_long', 'trophy.error.too_many', 'trophy.series.long', 'trophy.series.count', 'trophy.series.none', 'trophy.series.hint', 'trophy.series.piece', 'trophy.price.one', 'trophy.price.series', 'trophy.price.discount',
        'trophy.price.none', 'trophy.price.working', 'trophy.inquiry.we_send', 'trophy.inquiry.sent', 'trophy.inquiry.failed', 'param.go.buy', 'trophy.go.inquiry', 'trophy.go.preparing', 'trophy.go.working', 'trophy.order.done',
        'trophy.describe.working', 'trophy.describe.failed', 'trophy.describe.need', 'trophy.done',
        'trophy.error.side_too_long', 'trophy.error.side_long', 'trophy.side.back.on', 'trophy.side.left.on', 'trophy.side.right.on', 'trophy.side.width', 'trophy.side.hint', 'trophy.side.hint.many',
        'trophy.color.gold', 'trophy.color.silver', 'trophy.color.bronze', 'trophy.color.out', 'trophy.color.missing', 'trophy.side.front.on',
        'trophy.places.at.front', 'trophy.places.at.back', 'trophy.places.at.left', 'trophy.places.at.right', 'trophy.places.preview', 'trophy.places.preview.front', 'trophy.places.height',
        'trophy.tint.missing', 'trophy.series.preview', 'trophy.series.preview.one', 'trophy.series.tint', 'trophy.series_order.default_colors',
        'trophy.set.total', 'trophy.set.total.one', 'trophy.set.last', 'trophy.view.gold', 'trophy.view.silver', 'trophy.view.bronze', 'trophy.view.crowd',
        'trophy.regen.hint', 'trophy.height.auto', 'trophy.faces.value', 'trophy.text.limit', 'trophy.status.size', 'toolpage.status.empty', 'figure.limit.tomorrow'];
    $i18n = collect($keys)->mapWithKeys(fn ($k) => [$k => __($k, ['color' => ':color', 'place' => ':place', 'where' => ':where', 'n' => ':n', 'm' => ':m', 'max' => ':max', 'price' => ':price', 'amount' => ':amount', 'total' => ':total', 'name' => ':name', 'what' => ':what', 'mm' => ':mm', 'faces' => ':faces', 'count' => ':count', 'which' => ':which', 'side' => ':side'])])->all()
        + ['photo.too_big' => __('photo.too_big', ['mb' => \App\Http\Controllers\Api\GenerationController::PHOTO_MB])];
    $choice = 'cursor-pointer rounded-lg border border-slate-300 bg-white text-center text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action';
    $bases = ['figure' => \App\Domain\Tools\TrophyMaker::OFFERED, 'pet' => ['plaque', 'oval', 'round', 'none']];
    // the participants' colours of the tournament set (docs/AX.md §20)
    $bands = \App\Support\PricesShown::hidden() || \App\Domain\Farm\ProductPrice::enabled() ? [] : app(\App\Domain\Farm\TrophySeriesPrice::class)->tiers();
    $others = \App\Domain\Tools\TrophyColors::others();
@endphp

@extends('tools.page', ['tool' => 'trophy', 'module' => 'trophy', 'lead' => __('trophy.lead'), 'available' => true, 'sample' => __('trophy.sample'), 'more' => true, 'barPrice' => 'trophy-price-amount', 'noQty' => true,
    'sections' => ['text' => __('trophy.section.text'), 'style' => __('trophy.section.style'), 'base' => __('trophy.section.base'), 'series' => __('trophy.section.series')]])

@push('head')
<script>
    {{-- the shared upload helper (resources/js/calc/api.ts) reads its routes from here, as on the giant statue page --}}
    window.MP_ROUTES = { home: @json(route('home')), uploads: @json(route('api.uploads.store')), files: @json(url('/api/files')) };
    {{-- the sentences of a model that was not started, in the words of this page (App\Domain\Generation\Refusals, resources/js/calc/refusal.ts) --}}
    window.MP_REFUSALS = @json(\App\Domain\Generation\Refusals::forPage('trophy'));
    window.MP_TROPHY = { api: @json(url('/api/trophy')), generate: @json(route('api.generate.store')), show: @json(url('/api/generate')), files: @json(url('/api/files')), home: @json(route('home')),
        bands: @json($bands), tolerance: @json(\App\Domain\Farm\TrophySeriesPrice::TOLERANCE),
        maxMb: {{ \App\Http\Controllers\Api\GenerationController::PHOTO_MB }}, generator: @json($generator), min: {{ \App\Domain\Tools\TrophyMaker::MIN_MM }}, max: {{ \App\Domain\Tools\TrophyMaker::MAX_MM }},
        def: {{ \App\Domain\Tools\TrophyMaker::DEFAULT_MM }}, defBase: @json(\App\Domain\Tools\TrophyMaker::DEFAULT_TYPE), defHeight: {{ (int) \App\Domain\Tools\TrophyMaker::DEFAULT_PEDESTAL_MM }},
        named: @json(\App\Domain\Tools\TrophyMaker::NAMED), sides: @json(\App\Domain\Tools\TrophyMaker::SIDES), textMin: {{ \App\Domain\Tools\TrophyMaker::TEXT_MIN }}, textMax: {{ \App\Domain\Tools\TrophyMaker::TEXT_MAX }},
        {{-- the base of a whole series whose front carries a placing over the name and the second line (docs/AX.md §18.2) --}}
        placedHeight: @json(\App\Domain\Tools\TrophyMaker::MIN_HEIGHT_PLACED), maxPieces: {{ \App\Domain\Tools\TrophySeries::MAX_PIECES }}, bases: @json($bases),
        {{-- the colours of a placing (App\Domain\Tools\TrophyColors, docs/AX.md §18): which the farm has a spool for now, the words a row names them by, the colour of the base --}}
        colors: @json(\App\Domain\Tools\TrophyColors::offer()), colorWords: @json(\App\Domain\Tools\TrophyColors::WORDS), others: @json($others), baseHex: @json(strtolower((string) (config('engines.paint.auto_palette_lowpoly')[1] ?? '#1b1b1d'))),
        go: @json(\App\Support\NextStep::text('param.go', [], 'trophy')), i18n: @json($i18n) };
</script>
@endpush

@section('viewer-empty'){{ __('trophy.window.title') }}@endsection

@section('viewer-drop')
    @include('tools._trophy_drop', ['generator' => $generator, 'tiles' => $tiles])
@endsection

@section('panel')
    <aside id="trophy-start" class="card hidden p-3">
        <h2 class="font-semibold text-ink">{{ __('prints.trophy.title') }}</h2>
        <div class="mt-2 grid grid-cols-2 gap-2">
            @foreach(['rook', 'king'] as $piece)
                <button type="button" data-open-prints aria-haspopup="dialog" aria-controls="print-samples" class="rounded-xl text-sm font-semibold text-ink hover:underline">
                    <span class="print-frame print-{{ $piece }} mb-1 rounded-xl"><img src="{{ asset('media/tool-prints/'.$piece.'.webp') }}" alt="" decoding="async"></span>
                    {{ __('prints.'.$piece.'.name') }}
                </button>
            @endforeach
        </div>
        <button type="button" class="btn-quiet mt-2 w-full gap-2 text-sm" data-open-prints aria-haspopup="dialog" aria-controls="print-samples">
            <span aria-hidden="true">▶</span> {{ __('prints.trophy.open') }}
        </button>
        <p class="mt-2 text-sm text-muted">{{ __('trophy.start.parts') }}</p>
    </aside>
{{-- step 1 (the owner, 3 Dec 2026: "až si zákazník vybere trofej, ještě neví, že si na ni může nechat něco napsat"): the lettering comes first; the window asks
     for it before the trophy is made and here it is changed afterwards. The examples are placeholders only: nothing is ever put on the model for the visitor. --}}
<x-tool-section id="text" :title="__('trophy.ask.title')">
    <p class="text-xs text-muted">{{ __('trophy.text.included') }}</p>
    {{-- the tournament set (docs/AX.md §20; the owner, 6 Dec 2026): gold, silver and bronze for the winners, each with its own two lines (gold is on
         from the start: one trophy is the gold one), and any number of identical pieces for the participants with their common lines and a colour
         of the farm's (never black). All the same size and base, one order; the switch over the stage shows each kind as it will be made. --}}
    <div id="trophy-set" class="space-y-3">
        <fieldset>
            <legend class="text-sm font-semibold text-ink">{{ __('trophy.set.medals') }}</legend>
            <div class="mt-1 grid grid-cols-3 gap-2">
                @foreach (\App\Domain\Tools\TrophyColors::KEYS as $k)
                    <button type="button" data-medal="{{ $k }}" aria-pressed="{{ $k === 'gold' ? 'true' : 'false' }}" class="rounded-lg border border-slate-300 bg-white px-1 py-2 text-center text-xs text-ink aria-pressed:border-ink aria-pressed:ring-1 aria-pressed:ring-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-action aria-[pressed=false]:opacity-70"><span class="flex items-center justify-center gap-1 font-medium"><span class="h-3 w-3 shrink-0 rounded-full border border-slate-300" style="background: {{ \App\Domain\Tools\TrophyColors::HEX[$k] }}" aria-hidden="true"></span>{{ ucfirst(__('trophy.color.'.$k)) }}</span><span class="hidden text-[11px] text-muted" data-medal-out>{{ __('trophy.color.out') }}</span></button>
                @endforeach
            </div>
            <p class="mt-1 text-xs text-muted">{{ __('trophy.set.medals.note') }}</p>
        </fieldset>
        @foreach (\App\Domain\Tools\TrophyColors::KEYS as $k)
            <div data-medal-box="{{ $k }}" class="{{ $k === 'gold' ? '' : 'hidden' }} space-y-2 rounded-lg border border-line p-3">
                <p class="flex items-center gap-1.5 text-xs font-semibold text-ink"><span class="h-3 w-3 shrink-0 rounded-full border border-slate-300" style="background: {{ \App\Domain\Tools\TrophyColors::HEX[$k] }}" aria-hidden="true"></span>{{ __('trophy.set.medal.'.$k) }}</p>
                <label class="lbl">{{ __('trophy.text.name') }}
                    <input id="{{ $k === 'gold' ? 'trophy-name' : 'trophy-name-'.$k }}" data-group="{{ $k }}" type="text" maxlength="24" class="field mt-1" placeholder="{{ __('trophy.text.name.ph') }}" autocomplete="off">
                </label>
                <label class="lbl">{{ __('trophy.text.dedication') }}
                    <input id="{{ $k === 'gold' ? 'trophy-ded' : 'trophy-ded-'.$k }}" data-group="{{ $k }}" type="text" maxlength="40" class="field mt-1" placeholder="{{ __('trophy.text.dedication.ph') }}" autocomplete="off">
                </label>
            </div>
        @endforeach
        <div id="trophy-crowd" class="space-y-2 rounded-lg border border-line p-3">
            <label class="lbl">{{ __('trophy.set.count') }}
                <input id="trophy-count" type="number" min="0" max="{{ \App\Domain\Tools\TrophySeries::MAX_PIECES - 1 }}" value="0" inputmode="numeric" data-group="crowd" class="field mt-1 !w-24">
            </label>
            <p class="text-xs text-muted">{{ __('trophy.set.count.note') }}</p>
            <div id="trophy-crowd-box" class="hidden space-y-2">
                <label class="lbl">{{ __('trophy.set.crowd.name') }}
                    <input id="trophy-crowd-name" data-group="crowd" type="text" maxlength="24" class="field mt-1" placeholder="{{ __('trophy.set.crowd.name.ph') }}" autocomplete="off">
                </label>
                <label class="lbl">{{ __('trophy.set.crowd.ded') }}
                    <input id="trophy-crowd-ded" data-group="crowd" type="text" maxlength="40" class="field mt-1" placeholder="{{ __('trophy.set.crowd.ded.ph') }}" autocomplete="off">
                </label>
            </div>
            {{-- the participants' colour: the farm's plain spools a trophy can print from now, black never offered; white chosen when loaded.
                 With names typed in the series it is the colour of the lines without one of their own. --}}
            <fieldset id="trophy-crowd-colors-box" class="hidden">
                <legend class="text-sm font-semibold text-ink"><span data-crowd-legend="set">{{ __('trophy.set.crowd.color') }}</span><span data-crowd-legend="names" class="hidden">{{ __('trophy.set.crowd.color.names') }}</span></legend>
                <div id="trophy-crowd-colors" class="mt-1 flex flex-wrap gap-2" role="radiogroup">
                    @foreach ($others['list'] as $c)
                        <label class="inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-full border border-slate-300 bg-white px-2.5 text-xs font-medium text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><input type="radio" name="trophy_crowd_color" value="{{ $c['key'] }}" @checked($c['key'] === $others['default']) class="sr-only"><span class="h-3.5 w-3.5 shrink-0 rounded-full border border-slate-400" style="background: {{ $c['hex'] }}" aria-hidden="true"></span>{{ $c['name'] }}</label>
                    @endforeach
                </div>
                @if (! $others['list'])
                    <p class="mt-1 text-xs text-muted">{{ __('trophy.set.crowd.color.none') }}</p>
                @endif
            </fieldset>
        </div>
        <p id="trophy-set-total" class="text-xs font-medium text-ink" role="status" aria-live="polite"></p>
    </div>
    {{-- lines typed in the series box: the stage shows their first piece, these fields wait until the lines are gone (docs/AX.md §19.6) --}}
    <p id="trophy-text-series" class="hidden text-xs font-medium text-ink" role="status">{{ __('trophy.text.series') }}</p>
    {{-- the other sides of the base (docs/AX.md §16; the owner, 5 Dec 2026: the place on the front, the club on the back): one side at a time, two lines each --}}
    <div id="trophy-sides" class="space-y-2">
        <button type="button" id="trophy-side-add" class="btn-secondary !min-h-9 px-3 !py-1.5 text-sm" aria-expanded="false" aria-controls="trophy-side-box"><x-icon name="plus" class="h-4 w-4" /> {{ __('trophy.side.add') }}</button>
        <div id="trophy-side-box" class="hidden space-y-2 rounded-lg border border-line p-3">
            <fieldset>
                <legend class="text-sm font-semibold text-ink">{{ __('trophy.side.pick') }}</legend>
                <div class="mt-1 grid grid-cols-3 gap-2" role="radiogroup">
                    @foreach(['back', 'left', 'right'] as $k)
                        <label class="{{ $choice }} p-2 text-xs" data-side-for="{{ $k }}"><input type="radio" name="trophy_side" value="{{ $k }}" @checked($k === 'back') class="sr-only"><div class="font-medium">{{ __('trophy.side.'.$k) }} <span data-side-mark class="hidden text-action-dark" aria-hidden="true">●</span></div></label>
                    @endforeach
                </div>
            </fieldset>
            <p id="trophy-side-only" class="hidden text-xs text-muted">{{ __('trophy.side.only_back') }}</p>
            <label class="lbl">{{ __('trophy.side.line1') }}
                <input id="trophy-side-1" type="text" maxlength="24" class="field mt-1" placeholder="{{ __('trophy.side.line1.ph') }}" autocomplete="off">
            </label>
            <label class="lbl">{{ __('trophy.side.line2') }}
                <input id="trophy-side-2" type="text" maxlength="40" class="field mt-1" placeholder="{{ __('trophy.side.line2.ph') }}" autocomplete="off">
            </label>
            <p id="trophy-side-msg" class="hidden text-xs font-medium text-danger" role="alert"></p>
            <p class="text-xs text-muted">{{ __('trophy.set.sides') }} {{ __('trophy.side.note') }} <span id="trophy-side-width"></span></p>
            <div class="flex flex-wrap gap-2">
                <button type="button" id="trophy-side-show" class="btn-secondary !min-h-8 px-2 !py-1 text-xs">{{ __('trophy.side.show') }}</button>
                <button type="button" id="trophy-side-front" class="btn-secondary !min-h-8 px-2 !py-1 text-xs">{{ __('trophy.side.front') }}</button>
                <button type="button" id="trophy-side-clear" class="btn-secondary !min-h-8 px-2 !py-1 text-xs">{{ __('trophy.side.clear') }}</button>
            </div>
        </div>
    </div>
    <p id="trophy-text-limit" class="text-xs text-muted">{{ __('trophy.text.limit', ['mm' => (int) \App\Domain\Tools\TrophySeries::FACE_MAX_MM]) }}</p>
    <p class="text-xs text-muted">{{ __('trophy.colors.note') }}</p>
</x-tool-section>

<x-tool-section id="style" :title="__('trophy.section.style')">
    <fieldset>
        <legend class="text-sm font-semibold text-ink">{{ __('trophy.style') }}</legend>
        <div class="mt-1 grid grid-cols-2 gap-2" role="radiogroup">
            {{-- smooth first and chosen (the owner, 6 Dec 2026: "udělej výchozí hladký styl") --}}
            @foreach(['smooth', 'lowpoly'] as $k)
                <label class="{{ $choice }} p-2 text-sm"><input type="radio" name="trophy_style" value="{{ $k }}" @checked($k === \App\Domain\Tools\TrophyMaker::DEFAULT_STYLE) class="sr-only"><div class="font-medium">{{ __('trophy.style.'.$k) }}</div><div class="text-xs text-muted">{{ __('trophy.style.'.$k.'.hint') }}</div></label>
            @endforeach
        </div>
    </fieldset>
    <label id="trophy-faces-row" class="lbl">{{ __('trophy.faces') }} <span id="trophy-faces-val" class="num font-normal text-muted"></span>
        <input id="trophy-faces" type="range" min="{{ \App\Domain\Generation\PedestalChanger::FACES_MIN }}" max="{{ \App\Domain\Generation\PedestalChanger::FACES_MAX }}" step="100" value="{{ \App\Domain\Tools\TrophyMaker::FACES_DEFAULT }}" class="mt-1 w-full accent-ink">
    </label>
    <label class="lbl">{{ __('trophy.size') }} <span id="trophy-size-val" class="num font-normal text-muted">{{ \App\Domain\Tools\TrophyMaker::DEFAULT_MM }} mm</span>
        <input id="trophy-size" type="range" min="{{ \App\Domain\Tools\TrophyMaker::MIN_MM }}" max="{{ \App\Domain\Tools\TrophyMaker::MAX_MM }}" step="5" value="{{ \App\Domain\Tools\TrophyMaker::DEFAULT_MM }}" class="mt-1 w-full accent-ink">
    </label>
    <p class="text-xs text-muted">{{ __(\App\Domain\Farm\ProductPrice::enabled() ? 'trophy.size.note.closed' : 'trophy.size.note') }}</p>
    <p id="trophy-regen" class="hidden rounded-lg bg-slate-50 p-2 text-xs text-ink"><span data-regen-text></span> <button type="button" id="trophy-regen-go" class="btn-secondary !min-h-8 mt-1 px-2 !py-1 text-xs">{{ __('trophy.regen.go') }}</button></p>
</x-tool-section>

<x-tool-section id="base" :title="__('trophy.section.base')">
    <fieldset>
        <legend class="text-sm font-semibold text-ink">{{ __('trophy.base') }}</legend>
        <div id="trophy-bases" class="mt-1 grid grid-cols-3 gap-2" role="radiogroup">
            @foreach($bases['figure'] as $k)
                <label class="{{ $choice }} p-2 text-xs" data-base-for="{{ $k }}"><input type="radio" name="trophy_base" value="{{ $k }}" @checked($k === \App\Domain\Tools\TrophyMaker::DEFAULT_TYPE) class="sr-only"><div class="font-medium">{{ __('trophy.base.'.$k) }}</div></label>
            @endforeach
            <label class="{{ $choice }} hidden p-2 text-xs" data-base-for="oval"><input type="radio" name="trophy_base" value="oval" class="sr-only"><div class="font-medium">{{ __('trophy.base.oval') }}</div></label>
            {{-- the plaque is a base of an animal only: under a trophy it is the square plinth (docs/AX.md §12) --}}
            <label class="{{ $choice }} order-first hidden p-2 text-xs" data-base-for="plaque"><input type="radio" name="trophy_base" value="plaque" class="sr-only"><div class="font-medium">{{ __('trophy.base.plaque') }}</div></label>
        </div>
    </fieldset>
    {{-- 0 = the automatic height; a trophy starts at 30 mm (the owner, 3 Dec 2026) --}}
    <label class="lbl">{{ __('trophy.height') }} <span id="trophy-height-val" class="num font-normal text-muted">{{ (int) \App\Domain\Tools\TrophyMaker::DEFAULT_PEDESTAL_MM }} mm</span>
        <input id="trophy-height" type="range" min="0" max="40" step="1" value="{{ (int) \App\Domain\Tools\TrophyMaker::DEFAULT_PEDESTAL_MM }}" class="mt-1 w-full accent-ink" aria-describedby="trophy-height-note">
    </label>
    <p id="trophy-height-note" class="text-xs text-muted">{{ __('trophy.height.note') }}</p>
</x-tool-section>

<x-tool-section id="series" :title="__('trophy.section.series')">
    <label class="lbl">{{ __('trophy.series.label') }}
        <textarea id="trophy-names" rows="4" class="field mt-1 font-mono text-sm" placeholder="{{ __('trophy.series.placeholder') }}" aria-describedby="trophy-names-note"></textarea>
    </label>
    <p id="trophy-names-note" class="text-xs text-muted">{{ __('trophy.series.hint', ['max' => \App\Domain\Tools\TrophySeries::MAX_PIECES]) }}</p>
    <p class="text-xs text-muted">{{ __('trophy.series.replaces') }}</p>
    <p id="trophy-series-sides" class="hidden text-xs text-muted">{{ __('trophy.series.sides') }}</p>
    {{-- what the stage shows once lines are typed: their first piece with its text and colour; the colour of the pieces without one of their own (docs/AX.md §19.6) --}}
    <p id="trophy-series-preview" class="hidden rounded-lg bg-slate-50 p-2 text-xs font-medium text-ink" role="status" aria-live="polite"></p>
    <p id="trophy-series-tint" class="hidden text-xs text-ink" role="status"></p>
    {{-- a row with a placing or a colour (docs/AX.md §18; the owner, 5 Dec 2026): the colours by the placing in one switch (on from the start), the side the
         placing is lettered on (the front unless chosen otherwise: the owner, 6 Dec 2026), and the colours of the rows as a legend whose dots show each on the
         model without making the pieces --}}
    <div id="trophy-places" class="hidden space-y-2 rounded-lg border border-line p-3">
        <label class="flex cursor-pointer items-start gap-2 text-sm">
            <input id="trophy-by-place" type="checkbox" checked class="mt-0.5 h-4 w-4 shrink-0 accent-ink" aria-describedby="trophy-by-place-note">
            <span><span class="font-medium text-ink">{{ __('trophy.places.by_place') }}</span><span id="trophy-by-place-note" class="block text-xs text-muted">{{ __('trophy.places.by_place.note') }}</span></span>
        </label>
        <div id="trophy-place-side-row">
            <label class="lbl">{{ __('trophy.places.side') }}
                <select id="trophy-place-side" class="field mt-1" aria-describedby="trophy-place-side-note">
                    <option value="front" selected>{{ __('trophy.places.side.front') }}</option>
                    @foreach (['back', 'left', 'right'] as $s)
                        <option value="{{ $s }}">{{ __('trophy.side.'.$s) }}</option>
                    @endforeach
                </select>
            </label>
            {{-- what the chosen side means: in front one more line over the name, elsewhere the first line of that side --}}
            <p id="trophy-place-side-note" class="mt-1 text-xs text-muted"><span data-place-note="front">{{ __('trophy.places.side.note.front') }}</span><span data-place-note="side" class="hidden">{{ __('trophy.places.side.note') }}</span></p>
            {{-- a row with a placing, a name and a second line in front: the whole series stands on the taller base (the page fills in its height) --}}
            <p id="trophy-place-height" class="mt-1 hidden text-xs font-medium text-ink" role="status"></p>
        </div>
        <p id="trophy-place-none" class="hidden text-xs text-muted">{{ __('trophy.places.no_side') }}</p>
        <div id="trophy-legend-row" class="hidden flex-wrap items-center gap-2 text-xs text-muted">
            <span>{{ __('trophy.places.show') }}</span>
            <span id="trophy-legend" class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('trophy.places.show') }}"></span>
        </div>
        <p id="trophy-color-missing" class="hidden text-xs font-medium text-danger" role="status"></p>
    </div>
    <ol id="trophy-list" class="space-y-1 text-sm" aria-live="polite"></ol>
</x-tool-section>

{{-- the price right under the tiles: one piece is the fixed price of its size, a series pieces × the price of one piece by the height of the
     figure (docs/AX.md §19); one trophy may go to its order in gold, silver or bronze with the colours already chosen --}}
{{-- a closed farm names no price to a visitor who is not an admin (PricesShown, docs/AL.md §23.9): the card stays for the script, never shown --}}
<div id="trophy-price" class="card mt-3 p-4 @if(\App\Support\PricesShown::hidden()) !hidden @endif">
    <div class="text-xs text-muted">{{ __('trophy.price.label') }}</div>
    <div class="num text-lg font-semibold text-ink" id="trophy-price-amount" aria-live="polite">–</div>
    <button type="button" class="mt-2 hidden text-sm underline" id="trophy-retry">{{ __('trophy.quick.retry') }}</button>
    <p id="trophy-price-note" class="mt-1 text-xs text-muted"></p>
    <p id="trophy-discount" data-words="{{ json_encode(trans('product')) }}" class="num mt-1 hidden text-sm font-medium text-ok"></p>
    <p id="trophy-inquiry-note" class="mt-1 hidden text-sm font-medium text-ink"></p>
    <p class="mt-2 text-xs text-muted">{{ __('trophy.price.approval') }}</p>
</div>
@endsection

@section('price-note'){{ __('trophy.go.hint') }}@endsection

@section('stage')
{{-- the hint at the base of a trophy made without a line (trophy.ts moves it over the viewer): gone once a line is typed or it is closed --}}
<div id="trophy-hint" class="absolute bottom-3 left-1/2 z-10 hidden w-max max-w-[94%] -translate-x-1/2 items-center gap-1.5 rounded-full border border-line bg-card py-1 pl-3 pr-1 text-xs font-medium text-ink shadow-md" role="note">
    <x-icon name="arrow-up" class="h-4 w-4 text-action-dark" /><span class="max-lg:hidden">{{ __('trophy.hint.here') }}</span><span class="lg:hidden">{{ __('trophy.hint.here.phone') }}</span>
    <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-full text-muted hover:bg-slate-100 hover:text-ink" aria-label="{{ __('trophy.hint.close') }}"><x-icon name="x" class="h-4 w-4" /></button>
</div>
{{-- a colour of the legend shown on the model: where its placing will be (the model shows the colour only; the piece with the placing is made at the
     order). trophy.ts moves it over the viewer; on a phone it stands under the view button, off the base it talks about --}}
<div id="trophy-place-preview" class="absolute left-1/2 top-16 z-10 hidden lg:bottom-3 lg:top-auto w-max max-w-[94%] -translate-x-1/2 items-center gap-1.5 rounded-2xl border border-line bg-card px-3 py-1.5 text-xs font-medium text-ink shadow-md" role="status" aria-live="polite"></div>
{{-- which piece of the tournament set the stage shows (docs/AX.md §20): each as it will be made, its lines and its colour; trophy.ts moves it over the
     viewer and shows only the kinds the set has, when it has two or more --}}
<div id="trophy-view" class="absolute left-3 top-16 z-10 hidden max-w-[94%] flex-wrap items-center gap-1 rounded-2xl border border-line bg-card p-1 text-xs font-medium text-ink shadow-md" role="radiogroup" aria-label="{{ __('trophy.view.label') }}">
    <span class="px-1.5 text-muted">{{ __('trophy.view.label') }}</span>
    @foreach (['gold', 'silver', 'bronze', 'crowd'] as $k)
        <button type="button" data-view="{{ $k }}" role="radio" aria-checked="false" class="hidden min-h-8 items-center gap-1 rounded-full border border-transparent px-2.5 hover:border-ink aria-checked:border-ink aria-checked:bg-ink aria-checked:text-white"><span data-view-dot class="h-2.5 w-2.5 shrink-0 rounded-full border border-slate-300" style="background: {{ \App\Domain\Tools\TrophyColors::HEX[$k] ?? '#ffffff' }}" aria-hidden="true"></span>{{ __('trophy.view.'.$k) }}</button>
    @endforeach
</div>
{{-- lettering on another side of the base: the hint says where it is and turns the model there and back (trophy.ts moves it over the viewer) --}}
<div id="trophy-side-hint" class="absolute left-1/2 top-14 z-10 lg:top-3 hidden w-max max-w-[94%] -translate-x-1/2 items-center gap-2 rounded-full border border-line bg-card py-1 pl-3 pr-1 text-xs font-medium text-ink shadow-md" role="note">
    <span data-side-hint-text></span>
    <button type="button" class="inline-flex min-h-8 items-center rounded-full bg-ink px-3 text-xs font-semibold text-white hover:opacity-90">{{ __('trophy.side.hint.turn') }}</button>
</div>
{{-- what the series says while its pieces are made, and the orders once they exist --}}
<div id="trophy-work" class="card hidden p-4 text-sm" role="status" aria-live="polite"><p id="trophy-work-text" class="text-ink"></p></div>
<div id="trophy-done" class="card hidden p-4 text-sm" role="status"><p class="font-medium text-ink">{{ __('trophy.order.done') }}</p><ul id="trophy-orders" class="mt-2 space-y-1"></ul></div>
<div id="trophy-inquiry" class="card hidden p-4 text-sm">
    <p class="font-medium text-ink">{{ __('trophy.inquiry.we_send') }}</p>
    <div class="mt-2 space-y-2">
        <label class="block text-xs font-medium text-ink">{{ __('trophy.inquiry.email') }}<input id="trophy-inq-email" type="email" maxlength="190" autocomplete="email" value="{{ auth()->user()?->email }}" class="field !mt-1 text-sm"></label>
        <label class="block text-xs font-medium text-ink">{{ __('trophy.inquiry.phone') }}<input id="trophy-inq-phone" type="tel" maxlength="40" autocomplete="tel" class="field !mt-1 text-sm"></label>
        <label class="flex items-start gap-2 text-xs text-ink"><input id="trophy-inq-consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('trophy.inquiry.consent') }}</span></label>
        <button type="button" id="trophy-inq-send" class="btn-primary text-sm">{{ __('trophy.inquiry.send') }}</button>
        <p id="trophy-inq-msg" class="text-xs" aria-live="polite"></p>
    </div>
</div>
@endsection

@section('more')
<p class="text-xs text-muted">{{ __('trophy.more.note') }}</p>
@endsection
