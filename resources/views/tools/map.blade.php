@php
    $ownSide = \App\Domain\Tools\MapBuilder::OWN_SIDE;
    // the 3D map of a city or a landscape (session B, docs/W.md): a place, its area from above, the settings, the colours
    $unit = fn (string $k) => $k === 'exaggeration' ? '×' : ($k === 'default_h' ? 'm' : 'mm');
    $i18n = collect(['param.working', 'param.failed', 'param.preview_failed', 'param.too_fast', 'param.creating', 'toolpage.color.pick', 'toolpage.color.out', 'param.go'])->mapWithKeys(fn ($k) => [$k => \App\Support\NextStep::text($k, [], 'map')])
        ->merge(collect(['place.searching', 'place.none', 'place.pick', 'place.others', 'place.chosen', 'empty.chosen', 'place.preview.loading', 'place.preview.facts', 'place.preview.facts.landscape', 'scale', 'facts.city', 'facts.landscape',
            'part.base', 'part.roads', 'part.buildings', 'part.water', 'part.terrain', 'go', 'creating', 'queued', 'failed',
            'stage.queued', 'stage.osm', 'stage.terrain', 'stage.reading', 'stage.buildings', 'stage.roads', 'stage.terrain_mesh', 'stage.writing', 'stage.done',
            'stage.heights', 'stage.photo', 'stage.outlines', 'stage.monument', 'stage.roofs', 'stage.monuments', 'stage.trees', 'stage.grid', 'stage.solid',
            'queued.place', 'facts.place', 'facts.place.monuments', 'method.measured', 'method.osm', 'method.osm.outside', 'place.preview.facts.place', 'place.preview.facts.osm', 'place.moved', 'project.colours',
            'part.ground', 'part.houses', 'part.trees', 'part.field', 'part.paved', 'part.roof_red', 'part.roof_brown', 'part.roof_dark', 'part.roof_light', 'part.monuments', 'tiles.order', 'warn.partly_outside', 'error.cuzk_down', 'error.no_measurements', 'kind.address', 'kind.point', 'kind.place', 'kind.city', 'kind.town', 'kind.village', 'kind.hamlet', 'kind.suburb', 'kind.quarter', 'kind.neighbourhood', 'kind.municipality', 'kind.city_district', 'kind.road', 'kind.house_number', 'kind.building', 'kind.amenity', 'kind.tourism', 'kind.historic', 'kind.peak', 'kind.county', 'kind.state', 'kind.country', 'kind.natural', 'kind.water', 'kind.leisure', 'kind.railway', 'kind.shop', 'kind.postcode', 'credits.photos',
            'place.preview.facts.tiles', 'place.preview.facts.tiles.one', 'place.preview.facts.tiles.few', 'facts.tiles.one', 'facts.tiles.few', 'tiles.price.one', 'tiles.price.few', 'tiles.go.one', 'tiles.go.few', 'stage.tile_data', 'stage.tile', 'stage.composing', 'stage.tile_files', 'queued.tiles', 'facts.tiles', 'tiles.price', 'tiles.price.none', 'tiles.go', 'tiles.colours', 'tiles.go.colours', 'tiles.go.colours.one', 'tiles.go.colours.few', 'tiles.colours.preparing', 'tiles.pick.first', 'tiles.ordering', 'tiles.ordered', 'tiles.open',
            'go.colours', 'colours.preparing', 'move.centre', 'move.outside', 'move.moving', 'error.no_village', 'error.too_many_tiles', 'kind.part', 'place.none.cuzk', 'link.reading', 'error.cuzk_search_down',
            'error.osm_down', 'error.dem_down', 'error.places_down', 'error.busy', 'error.area_too_big', 'error.daily_limit', 'error.map_failed', 'error.empty_result', 'error.frame_too_wide', 'error.osm_unreadable', 'error.not_yet',
            'warn.no_buildings', 'warn.no_roads', 'warn.flat'])->mapWithKeys(fn ($k) => ['map.'.$k => $k === 'error.daily_limit' ? \App\Domain\Tools\MapBuilder::many('map.'.$k, (int) $daily['anon'], ['h' => 24]) : __('map.'.$k)]))->all();      // (only the limit's text has numbers: ":n" would eat ":name")
    $sections = ['place' => __('map.step.place'), 'settings' => __('map.step.settings'), 'colors' => __('map.step.colors')];
@endphp

@extends('tools.page', ['tool' => 'map', 'module' => 'map', 'lead' => \App\Domain\Tools\MapVillage::text('map.lead'), 'sections' => $sections, 'available' => $available, 'unavailable' => __('map.unavailable'), 'goLabel' => __('map.go')])

@push('head')
{{-- the viewer keeps a height from lg when the notes under the actions are unfolded (the stage then scrolls): a strip of 61 px at 1280 × 650 otherwise --}}
<style>@media (min-width: 1024px) { #tool-stage { overflow-y: auto; } #tool-viewer-card { min-height: 300px; } }
    #map-preview-frame.map-large { position: fixed; inset: 0; z-index: 80; margin: 0; border-radius: 0; display: flex; align-items: center; justify-content: center; background: rgb(20 30 50 / .92); }
    #map-preview-frame.map-large #map-preview { width: auto; height: min(94vh, 80vw); max-width: 96vw; object-fit: fill; }</style>
<script>
    window.MP_MAP = {
        places: @json(route('api.tools.map.places')),
        suggest: @json(route('api.tools.map.suggest')),
        pick: @json(route('api.tools.map.pick')),
        locate: @json(route('api.tools.map.locate')),
        move: @json(route('api.tools.map.move')),
        preview: @json(route('api.tools.map.preview')),
        create: @json(route('api.tools.map')),
        home: @json(route('home')),
        files: @json(url('/api/files')),
        from: @json($from),
        sides: {{ \Illuminate\Support\Js::from($sides) }},
        parts: {{ \Illuminate\Support\Js::from($parts) }},
        colors: {{ \Illuminate\Support\Js::from($colors) }},
        design: {{ \Illuminate\Support\Js::from($design) }},
        bigBed: {{ \Illuminate\Support\Js::from($bigBed ?? null) }},
        tileAdmin: @json($tileAdmin ?? false),
        ownSide: {{ \Illuminate\Support\Js::from($ownSide) }},
        i18n: {{ \Illuminate\Support\Js::from($i18n) }},
    };
</script>
@endpush

@section('viewer-empty'){{ __('map.place.hint') }}@endsection

@section('stage')
    {{-- kept short on purpose: the stage shares the window's height with the viewer (tools/page), so every line here is taken
         from the model's picture. What must be read stays in sight (facts, warnings, one colour, a composition's price);
         the rest is folded under "details" and a composition folds it by itself (map.ts) --}}
    <p id="map-facts" class="hidden text-sm text-ink"></p>
    {{-- what the map could not show (a window over the border…): said next to the result too, the panel's own list is out of sight by then --}}
    <p id="map-warnings" class="note-warn hidden text-sm" role="status" aria-live="polite"></p>
    <p id="map-one-colour" class="hidden text-sm font-medium text-ink">{{ __('map.one_colour') }}</p>
    {{-- a single map of a place: ordered in its colours on the tool changer (MapColours), or in one colour by the link --}}
    <p id="map-colour-order" class="hidden text-sm text-ink @if(\App\Support\PricesShown::hidden()) !hidden @endif">{{ __('map.colours.note') }} <a id="map-order-one" class="whitespace-nowrap font-medium underline" href="#">{{ __('map.order.one') }}</a></p>
    {{-- a composition of tiles: what they cost together, and the order once it is made --}}
    <div id="map-tiles" class="hidden space-y-1 text-sm">
        <p id="map-tiles-price" class="font-medium text-ink @if(\App\Support\PricesShown::hidden()) !hidden @endif" aria-live="polite"></p>
        <p id="map-tiles-done" class="note-ok hidden text-sm" role="status" aria-live="polite"></p>
        <ul id="map-tiles-orders" class="hidden space-y-1"></ul>
        @if($tileAdmin)<p class="text-ink">{{ __('map.tiles.colours.note') }}</p>@endif
    </div>
    <details id="map-more" class="rounded-xl border border-line bg-white px-3 py-2 text-sm" open>
        <summary class="cursor-pointer text-xs font-medium text-muted">{{ \App\Domain\Tools\MapVillage::text('map.more') }}</summary>
        <div class="mt-2 max-h-[30vh] space-y-1.5 overflow-y-auto">
            <p id="map-method" class="hidden text-sm text-ink"></p>
            {{-- a place from measurements: what each colour of the design is --}}
            <div id="map-legend" class="hidden space-y-1.5 text-sm">
                <ul class="flex flex-wrap gap-x-4 gap-y-1">
                    @foreach($design as $part => $hex)
                        <li class="flex items-center gap-1.5" data-legend="{{ $part }}"><span class="inline-block h-3.5 w-3.5 rounded-sm border border-line" style="background: {{ $hex }}"></span>{{ __('map.part.'.$part) }}</li>
                    @endforeach
                </ul>
                <a id="map-project" class="hidden text-xs text-muted underline" href="#" download>{{ __('map.project.colours') }}</a>
            </div>
            {{-- a composition's tiles: what they are, each one to open --}}
            <div id="map-tiles-detail" class="hidden space-y-1.5">
                <div class="font-medium text-ink">{{ __('map.tiles.title') }}</div>
                <p class="text-xs text-muted">{{ __($tileAdmin ? 'map.tiles.hint.colours' : 'map.tiles.hint') }}</p>
                <ul id="map-tiles-list" class="flex flex-wrap gap-1.5"></ul>
                @if($tileAdmin)
                    <div class="pt-1 font-medium text-ink">{{ __('map.tiles.colours.title') }}</div>
                    <p class="text-xs text-muted">{{ __('map.tiles.colours.hint') }}</p>
                    <ul id="map-tiles-colours" class="flex flex-wrap gap-1.5"></ul>
                @endif
            </div>
            <p id="map-credits" class="hidden text-xs text-muted"></p>
            @unless($tileAdmin)<p class="hidden text-xs text-muted" data-map-tip="tiles">{{ __('map.tip.tiles') }}</p>@endunless
            <p class="text-xs text-muted" data-map-tip="city">{{ \App\Support\NextStep::text('map.tip') }}</p>
            <p class="hidden text-xs text-muted" data-map-tip="place">{{ __('map.tip.place') }}</p>
            <p class="text-xs text-muted">{{ __('map.attribution') }}</p>
            {{-- the source line the ČÚZK licence asks for: the year, the terms linked, the change described (App\Support\CuzkCredit) --}}
            <p class="text-xs text-muted" data-cuzk-credit>{{ \App\Support\CuzkCredit::line() }} · <a class="underline" href="{{ \App\Support\CuzkCredit::TERMS }}" target="_blank" rel="noopener">{{ __('map.attribution.cuzk.terms') }}</a> · {{ __('map.attribution.monuments') }}</p>
        </div>
    </details>
@endsection

@section('panel')
<form id="map-form" novalidate>
    {{-- 1 · the place: a name or coordinates, the places it may mean, the kind of map, the range, and the area from above --}}
    <x-tool-section id="place" :title="__('map.step.place')">
        <label class="block text-sm font-medium text-ink" for="map-place">{{ __('map.place.label') }}</label>
        <div class="mt-1 flex gap-2">
            <input id="map-place" type="text" class="field !mt-0 min-w-0 flex-1" placeholder="{{ __('map.place.placeholder') }}" autocomplete="off" maxlength="120">
            <button type="button" id="map-search" class="btn-quiet !min-h-10 shrink-0 gap-1.5 !px-3 !py-2 text-sm"><x-icon name="search" class="h-4 w-4" />{{ __('map.place.search') }}</button>
        </div>
        {{-- a place from measurements is looked up in the Czech register by the survey's own search (suggestions while typing);
             a city or a landscape, which may lie anywhere, by the general search as before --}}
        <p class="hint !text-xs" data-when="type=place">{{ __('map.place.hint.cuzk') }}</p>
        <p class="hint !text-xs" data-when="type=city,landscape">{{ __('map.place.hint') }}</p>
        <p id="map-place-state" class="hidden text-sm text-muted" aria-live="polite"></p>
        <div id="map-places" class="hidden space-y-1" role="listbox"></div>
        {{-- the other way to the same centre: a link copied from a map site or coordinates; only its text is read (MapPlaceLink) --}}
        <div>
            <label class="block text-sm font-medium text-ink" for="map-link">{{ __('map.link.label') }}</label>
            <div class="mt-1 flex gap-2">
                <input id="map-link" type="text" inputmode="url" class="field !mt-0 min-w-0 flex-1" placeholder="{{ __('map.link.placeholder') }}" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="2000">
                <button type="button" id="map-link-use" class="btn-quiet !min-h-10 shrink-0 !px-3 !py-2 text-sm">{{ __('map.link.use') }}</button>
            </div>
            <p class="hint !text-xs">{{ __('map.link.hint') }}</p>
            <p id="map-link-state" class="hidden text-sm text-ink" aria-live="polite"></p>
        </div>
        <p id="map-chosen" class="hidden rounded-lg bg-page px-3 py-2 text-sm font-medium text-ink" aria-live="polite"></p>

        <fieldset>
            <legend class="lbl">{{ __('map.c.type') }}</legend>
            <div class="mt-2 grid gap-2" role="radiogroup">
                {{-- the faithful model of a place first: it is what the page opens with --}}
                @foreach(['place', 'city', 'landscape'] as $i => $o)
                    <label class="tool-choice !justify-start !text-left">
                        <input type="radio" name="c-type" data-choice="type" value="{{ $o }}" class="sr-only" @checked($i === 0)>
                        <span class="block"><span class="block font-medium">{{ __('map.o.type.'.$o) }}</span><span class="block text-xs font-normal opacity-80">{{ __('map.o.type.'.$o.'.hint') }}</span></span>
                    </label>
                @endforeach
            </div>
        </fieldset>
        <fieldset>
            <legend class="lbl">{{ __('map.c.side') }}</legend>
            <div id="map-sides" class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                @foreach($choices['side'] as $o)
                    <label class="tool-choice" data-side-for="{{ implode(',', array_keys(array_filter($sides, fn ($list) => in_array((int) $o, $list, true)))) }}">
                        <input type="radio" name="c-side" data-choice="side" value="{{ $o }}" class="sr-only" @checked($o === '1000')>{{ __('map.o.side.'.$o) }}
                    </label>
                @endforeach
                {{-- a place's one window: a side of its own in whole metres (MapBuilder::OWN_SIDE; the server clamps it too) --}}
                <label class="tool-choice hidden" data-side-own>
                    <input type="radio" name="c-side" data-choice="side" value="{{ $ownSide['max'] }}" class="sr-only" id="map-side-own-pick">{{ __('map.o.side.own') }}
                </label>
                <span class="hidden items-center gap-1.5 text-sm" data-side-own-field>
                    <input id="map-side-own" type="number" inputmode="numeric" class="field !mt-0 w-24 !py-1.5" min="{{ $ownSide['min'] }}" max="{{ $ownSide['max'] }}" step="{{ $ownSide['step'] }}" value="{{ $ownSide['max'] }}" aria-label="{{ __('map.c.side.own') }}">
                    <span class="text-muted">m</span>
                </span>
            </div>
            <p class="hint mt-1 !text-xs" data-when="type=city,landscape">{{ __('map.c.side.hint') }}</p>
            <div data-when="type=place">
                <p class="hint mt-1 !text-xs" data-when="area=window">{{ __('map.c.side.hint.place') }} {{ \App\Domain\Tools\MapBuilder::ownSideHint() }}</p>
                <p id="map-sides-hint" class="hint mt-1 !text-xs" data-when="area=village,rect">{{ __('map.c.side.hint.tiles') }}</p>
            </div>
        </fieldset>
        {{-- a place from measurements: one window, or a composition of tiles (the whole village, a rectangle) --}}
        {{-- maps of tiles switched off (config maps.compositions): no choice is shown, the one window stays picked (the
             blocks marked area=window read it) --}}
        @unless($compositions)<input type="radio" name="c-area" data-choice="area" value="window" class="hidden" checked>@else
        <fieldset class="!max-h-none" data-when="type=place">
            <legend class="lbl">{{ __('map.c.area') }}</legend>
            <div class="mt-2 grid gap-2" role="radiogroup">
                @foreach($choices['area'] as $i => $o)
                    <label class="tool-choice !justify-start !text-left">
                        <input type="radio" name="c-area" data-choice="area" value="{{ $o }}" class="sr-only" @checked($i === 0)>
                        <span class="block"><span class="block font-medium">{{ __('map.o.area.'.$o) }}</span><span class="block text-xs font-normal opacity-80">{{ __('map.o.area.'.$o.'.hint') }}</span></span>
                    </label>
                @endforeach
            </div>
            @if($tileAdmin)
                {{-- the admin only: a scale instead of the metres a tile shows, and every house of the village --}}
                <div class="mt-3 space-y-3 !max-h-none" data-when="area=village,rect">
                    <div>
                        <div class="text-sm font-medium text-ink">{{ __('map.c.scale') }}</div>
                        <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.scale') }}">
                            @foreach(['side', ...\App\Domain\Tools\MapVillage::SCALES] as $i => $o)
                                <label class="tool-choice"><input type="radio" name="c-scale" data-choice="scale" value="{{ $o }}" class="sr-only" @checked($i === 0)>{{ $o === 'side' ? __('map.o.scale.side') : '1 : '.number_format((int) $o, 0, ',', ' ') }}</label>
                            @endforeach
                            @php($ownScale = \App\Domain\Tools\MapVillage::OWN_SCALE)
                            <label class="tool-choice"><input type="radio" name="c-scale" data-choice="scale" value="800" class="sr-only" id="map-scale-own-pick">{{ __('map.o.scale.own') }}</label>
                            <span id="map-scale-own-field" class="hidden items-center gap-1.5 text-sm">
                                <span class="text-muted">1 :</span>
                                <input id="map-scale-own" type="number" inputmode="numeric" class="field !mt-0 w-24 !py-1.5" min="{{ $ownScale['min'] }}" max="{{ $ownScale['max'] }}" step="{{ $ownScale['step'] }}" value="800" aria-label="{{ __('map.c.scale') }}">
                            </span>
                        </div>
                        <p class="hint mt-1 !text-xs">{{ __('map.c.scale.hint') }}</p>
                    </div>
                    <div data-when="area=village">
                        <div class="text-sm font-medium text-ink">{{ __('map.c.edge') }}</div>
                        <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.edge') }}">
                            @foreach(['all', 'dense'] as $i => $o)
                                <label class="tool-choice"><input type="radio" name="c-edge" data-choice="edge" value="{{ $o }}" class="sr-only" @checked($i === 0)>{{ __('map.o.edge.'.$o) }}</label>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
            <div class="mt-3 grid grid-cols-2 gap-3" data-when="area=rect">
                @foreach(['cols', 'rows'] as $key)
                    <div>
                        <div class="text-sm font-medium text-ink">{{ __('map.c.'.$key) }}</div>
                        <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.'.$key) }}">
                            @foreach(range(1, $tileAdmin ? \App\Domain\Tools\MapVillage::MAX_SPAN : 4) as $o)
                                <label class="tool-choice"><input type="radio" name="c-{{ $key }}" data-choice="{{ $key }}" value="{{ $o }}" class="sr-only" @checked($o === 2)>{{ $o }}</label>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </fieldset>
        @endunless

        {{-- the area from above, drawn by the server from the same data the model is built from --}}
        <div id="map-preview-box" class="hidden">
            <div class="lbl">{{ __('map.place.preview') }}</div>
            <div id="map-preview-frame" class="relative mt-2 overflow-hidden rounded-xl border border-line bg-white">
                <img id="map-preview" alt="" class="block aspect-square w-full cursor-move touch-none select-none" draggable="false">
                <div id="map-preview-busy" class="absolute inset-0 hidden items-center justify-center bg-white/70 text-sm text-muted">{{ __('map.place.preview.loading') }}</div>
                @if($tileAdmin)<button type="button" id="map-preview-close" class="btn-quiet absolute right-3 top-3 hidden bg-white">{{ __('map.tiles.pick.close') }}</button>@endif
            </div>
            @if($tileAdmin)<button type="button" id="map-preview-large" class="btn-quiet mt-2 !min-h-9 !px-3 !py-1 text-sm" data-when="area=village,rect">{{ __('map.tiles.pick.large') }}</button>@endif
            <p id="map-preview-facts" class="mt-1 text-xs text-muted" aria-live="polite"></p>
            {{-- a place's one window moved before it is built: dragged in the photograph, or a quarter of the side by an arrow --}}
            <div class="mt-2" data-when="type=place"><div data-when="area=window">
                <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('map.move.label') }}">
                    <span class="text-sm font-medium text-ink">{{ __('map.move.label') }}</span>
                    @foreach(['n' => '↑', 's' => '↓', 'w' => '←', 'e' => '→'] as $way => $arrow)
                        <button type="button" class="btn-quiet !min-h-9 gap-1 !px-2.5 !py-1 text-sm" data-map-move="{{ $way }}"><span aria-hidden="true">{{ $arrow }}</span>{{ __('map.move.'.$way) }}</button>
                    @endforeach
                </div>
                <p id="map-move-centre" class="mt-1 text-xs text-muted" aria-live="polite"></p>
            </div></div>
            <p class="hint !text-xs" data-when="type=city,landscape">{{ __('map.place.preview.hint') }}</p>
            <div data-when="type=place">
                <p class="hint !text-xs" data-when="area=window">{{ __('map.place.preview.hint.place') }} {{ __('map.move.hint') }}</p>
                <p class="hint !text-xs" data-when="area=village,rect">{{ __('map.place.preview.hint.tiles') }}</p>
                @if($tileAdmin)
                    <p class="hint !text-xs" data-when="area=village,rect">{{ __('map.tiles.pick.hint') }} <button type="button" id="map-pick-none" class="font-medium underline">{{ __('map.tiles.pick.none') }}</button> <button type="button" id="map-pick-all" class="hidden font-medium underline">{{ __('map.tiles.pick.all') }}</button></p>
                @endif
            </div>
        </div>
    </x-tool-section>

    {{-- 2 · the settings: the style, then the plate, the buildings (a landscape: the relief), and what the map shows.
         Each conditional block gets !max-h-none: the shared [data-when] style caps a block at 20rem, which a block of
         several fields overflows on a phone (round 3). --}}
    <x-tool-section id="settings" :title="__('map.step.settings')">
        {{-- a place from measurements: the plate, the ground's heights, trees, monuments, the name in front --}}
        <fieldset class="space-y-3 !max-h-none" data-when="type=place">
            <legend class="lbl mb-2">{{ __('map.g.plate') }}</legend>
            <div>
                <div class="text-sm font-medium text-ink">{{ __('map.c.plate') }}</div>
                <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.plate') }}">
                    @foreach($choices['plate'] as $i => $o)
                        <label class="tool-choice"><input type="radio" name="c-plate" data-choice="plate" value="{{ $o }}" class="sr-only" @checked($i === 0)>{{ $o }} mm</label>
                    @endforeach
                </div>
                <p class="hint mt-1.5 !text-xs">{{ __('map.c.plate.hint') }} <span id="map-scale-place" class="font-medium text-ink"></span></p>
            </div>
            <div>
                <div class="text-sm font-medium text-ink">{{ __('map.c.ground') }}</div>
                <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.ground') }}">
                    @foreach(['1', '1.5', '2'] as $o)
                        <label class="tool-choice"><input type="radio" name="c-ground" data-choice="ground" value="{{ $o }}" class="sr-only" @checked($o === '1.5')>{{ str_replace('.', __('map.decimal'), $o) }}×</label>
                    @endforeach
                </div>
                <p class="hint mt-1.5 !text-xs">{{ __('map.c.ground.hint') }}</p>
            </div>
            @foreach(['trees', 'monuments'] as $flag)
                <label class="flex items-start gap-3 text-sm text-ink">
                    <input data-flag="{{ $flag }}" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array($flag, $flagsOn, true))>
                    <span><span class="font-medium">{{ __('map.flag.'.$flag) }}</span><br><span class="text-muted">{{ __('map.flag.'.$flag.'.hint') }}</span></span>
                </label>
            @endforeach
            <label class="block text-sm font-medium text-ink" data-when="area=window">{{ __('map.t.name.place') }}
                <input id="map-place-name" maxlength="40" class="field">
                <span class="block text-xs font-normal text-muted">{{ __('map.t.name.place.hint') }} {{ __('map.scale.strip') }}</span>
            </label>
        </fieldset>

        <fieldset class="!max-h-none" data-when="type=city,landscape">
            <legend class="lbl">{{ __('map.c.style') }}</legend>
            <div class="mt-2 grid gap-2" role="radiogroup">
                @foreach($choices['style'] as $i => $o)
                    <label class="tool-choice !justify-start !text-left">
                        <input type="radio" name="c-style" data-choice="style" value="{{ $o }}" class="sr-only" @checked($i === 0)>
                        <span class="block"><span class="block font-medium">{{ __('map.o.style.'.$o) }}</span><span class="block text-xs font-normal opacity-80">{{ __('map.o.style.'.$o.'.hint') }}</span></span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <fieldset class="space-y-3 !max-h-none" data-when="type=city,landscape">
            <legend class="lbl mb-2">{{ __('map.g.plate') }}</legend>
            @include('tools._num', ['key' => 'size', 'f' => $fields['size'], 'label' => __('map.f.size'), 'unit' => $unit('size'), 'when' => ''])
            <p class="hint !-mt-1 !text-xs">{{ __('map.f.size.hint') }} <span id="map-scale" class="font-medium text-ink"></span></p>
            @include('tools._num', ['key' => 'base_h', 'f' => $fields['base_h'], 'label' => __('map.f.base_h'), 'unit' => $unit('base_h'), 'when' => ''])
            <label class="flex items-start gap-3 text-sm text-ink">
                <input data-flag="frame" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array('frame', $flagsOn, true))>
                <span><span class="font-medium">{{ __('map.flag.frame') }}</span><br><span class="text-muted">{{ __('map.flag.frame.hint') }}</span></span>
            </label>
            <div class="space-y-3 !max-h-none" data-when="frame=on">
                @include('tools._num', ['key' => 'frame_mm', 'f' => $fields['frame_mm'], 'label' => __('map.f.frame_mm'), 'unit' => $unit('frame_mm'), 'when' => ''])
                <label class="block text-sm font-medium text-ink">{{ __('map.t.name') }}
                    <input data-text="name" maxlength="40" class="field">
                    <span class="block text-xs font-normal text-muted">{{ __('map.t.name.hint') }}</span>
                </label>
            </div>
        </fieldset>

        <fieldset class="space-y-3 !max-h-none" data-when="type=city">
            <legend class="lbl mb-2">{{ __('map.g.buildings') }}</legend>
            @include('tools._num', ['key' => 'default_h', 'f' => $fields['default_h'], 'label' => __('map.f.default_h'), 'unit' => $unit('default_h'), 'when' => ''])
            <p class="hint !-mt-1 !text-xs">{{ __('map.f.default_h.hint') }}</p>
            <div>
                <div class="text-sm font-medium text-ink">{{ __('map.c.roofs') }}</div>
                <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.roofs') }}">
                    @foreach($choices['roofs'] as $i => $o)
                        <label class="tool-choice"><input type="radio" name="c-roofs" data-choice="roofs" value="{{ $o }}" class="sr-only" @checked($i === 0)>{{ __('map.o.roofs.'.$o) }}</label>
                    @endforeach
                </div>
                <p class="hint mt-1.5 !text-xs">{{ __('map.c.roofs.hint') }}</p>
            </div>
        </fieldset>

        <fieldset class="space-y-3 !max-h-none" data-when="type=landscape">
            <legend class="lbl mb-2">{{ __('map.g.relief') }}</legend>
            @include('tools._num', ['key' => 'exaggeration', 'f' => $fields['exaggeration'], 'label' => __('map.f.exaggeration'), 'unit' => $unit('exaggeration'), 'when' => ''])
            <p class="hint !-mt-1 !text-xs">{{ __('map.f.exaggeration.hint') }}</p>
            <label class="flex items-start gap-3 text-sm text-ink">
                <input data-flag="towns" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array('towns', $flagsOn, true))>
                <span><span class="font-medium">{{ __('map.flag.towns') }}</span><br><span class="text-muted">{{ __('map.flag.towns.hint') }}</span></span>
            </label>
        </fieldset>

        <fieldset class="space-y-3 !max-h-none" data-when="type=city,landscape">
            <legend class="lbl mb-2">{{ __('map.g.features') }}</legend>
            <div>
                <div class="text-sm font-medium text-ink">{{ __('map.c.roads') }}</div>
                <div class="mt-1.5 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('map.c.roads') }}">
                    @foreach($choices['roads'] as $i => $o)
                        <label class="tool-choice"><input type="radio" name="c-roads" data-choice="roads" value="{{ $o }}" class="sr-only" @checked($i === 0)>{{ __('map.o.roads.'.$o) }}</label>
                    @endforeach
                </div>
                <p class="hint mt-1.5 !text-xs">{{ __('map.c.roads.hint') }}</p>
            </div>
            @foreach(['water' => 'city,landscape', 'rail' => 'city', 'green' => 'city'] as $flag => $types)
                <label class="flex items-start gap-3 text-sm text-ink !max-h-none" data-when="type={{ $types }}">
                    <input data-flag="{{ $flag }}" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array($flag, $flagsOn, true))>
                    <span><span class="font-medium">{{ __('map.flag.'.$flag) }}</span><br><span class="text-muted">{{ __('map.flag.'.$flag.'.hint') }}</span></span>
                </label>
            @endforeach
        </fieldset>
    </x-tool-section>

    {{-- 3 · the colours: one per part, printed one above the other by height --}}
    <x-tool-section id="colors" :title="__('map.step.colors')">
        <div id="map-parts" class="space-y-2"></div>
        <p class="hint !text-xs" data-when="type=city">{{ __('map.colors.hint') }}</p>
        <p class="hint !text-xs" data-when="type=landscape">{{ __('map.colors.hint.landscape') }}</p>
        <div class="space-y-2 !max-h-none" data-when="type=place">
            <ul class="grid grid-cols-2 gap-x-4 gap-y-1.5 text-sm text-ink">
                @foreach($design as $part => $hex)
                    <li class="flex items-center gap-2"><span class="inline-block h-4 w-4 rounded-sm border border-line" style="background: {{ $hex }}"></span>{{ __('map.part.'.$part) }}</li>
                @endforeach
            </ul>
            <p class="text-sm font-medium text-ink">{{ __('map.one_colour') }}</p>
            <p class="hint !text-xs">{{ __('map.colors.hint.place') }}</p>
        </div>
        <p id="map-wait" class="note-warn hidden text-sm" role="status" aria-live="polite"></p>
    </x-tool-section>
</form>
@endsection
