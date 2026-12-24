@extends('layouts.app', ['title' => $initial ? ($initial['file']['name'] ?? 'matplace') . ' · matplace' : 'matplace', 'tool' => $initial ? null : 'calc', 'ogImage' => \App\Http\Controllers\OgController::url('site', 'home')])

@php
    $mode = $mode ?? 'public';
    $formats = strtoupper(implode(', ', $config['formats']));
    // the calculator's constants and the texts its scripts say come as one JSON the browser keeps for a day (App\Support\CalculatorTexts, docs/AN.md §12.4), not inline
    $cfgUrl = \App\Support\CalculatorTexts::url($config);
@endphp

@push('head')
<script>
    window.MP_CONFIG_URL = @json($cfgUrl);
    window.MP_INITIAL = @json($initial);
    window.MP_MODE = @json($mode);
    window.MP_OWN_PROFILE_ID = @json($ownProfileId ?? null);
    window.MP_ROUTES = { home: @json(route('home')), uploads: @json(route('api.uploads.store')), calculations: @json(route('api.calculations.store')), calcShow: @json(url('/api/calculations')), plate: @json(route('api.calc.plate')), files: @json(url('/api/files')), search: @json(route('api.search')), describe: @json(route('api.describe')), refused: @json(route('api.refused')), shared: @json(route('api.shared')), inquiries: @json(route('api.inquiries.store')), generate: @json(route('api.generate.store')), generateShow: @json(url('/api/generate')), paramPart: @json(url('/api/tools/param')), printers: @json(route('api.printers')), printerShow: @json(url('/printers/id')), quoteStore: @json(auth()->check() && auth()->user()->isPrinter() ? route('printer.quotes.store') : null), csrf: @json(csrf_token()) };
</script>
{{-- the calculator chunk travels while app.ts fetches the JSON above; the chunk is imported once the JSON is here --}}
<link rel="modulepreload" href="{{ \Illuminate\Support\Facades\Vite::asset('resources/js/calc/boot.ts') }}">
@endpush

@push('head')
{{-- who we are and where the site's search box leads: once, on the home page --}}
<x-jsonld :data="\App\Support\Schema::organization()" />
{{-- the site says about itself what the home page's title and description say (docs/AN.md §23.6) --}}
<x-jsonld :data="\App\Support\Schema::website() + array_filter(['description' => \App\Support\ToolSeo::texts('calc')['description'] ?? null])" />
@endpush

@section('content')
{{-- shown by app.ts only when the calculator's JSON could not be fetched twice --}}
<p id="mp-config-error" class="note-warn mb-3 hidden text-sm" role="alert">{{ __('calc.config_failed') }}</p>
<div id="calculator" data-state="idle" data-mode="{{ $mode }}">
    @if(session('status') || session('error'))<div class="mx-auto mb-4 max-w-3xl">@include('partials.flash')</div>@endif
    @if($mode === 'printer')
        <div class="mb-4">@include('printer.nav')</div>
    @endif

    {{-- ── Hero: one field ──────────────────────────────────────────── --}}
    @if($mode === 'printer')
    <section id="hero" class="calc-hero">
        <h1 class="text-2xl font-extrabold leading-tight sm:text-3xl">{{ __('printer.calc.title') }}</h1>
        <p class="mt-2 text-slate-600">{{ __('printer.calc.lead') }}</p>
        @include('calculator.inputs')
        @include('calculator.search_results')
    </section>
    @else
        @include('calculator.home')
    @endif

    {{-- a 3D file from the home page on its way straight to the order (`go=1`, docs/AN.md §27.3, calculator.ts GoPanel): what is
         being done, so nobody leaves; the calculator itself shows only when the order cannot be made or the visitor asks for it --}}
    <section id="go-panel" class="mx-auto mt-4 hidden max-w-xl scroll-mt-24 rounded-2xl border border-line bg-white p-5 sm:p-6" data-read="{{ __('go.step.read') }}" data-read-painted="{{ __('go.step.read_3mf') }}" data-eta="{{ __('go.eta') }}" data-soon="{{ __('go.soon') }}">
        <h2 class="text-xl font-extrabold leading-tight text-ink">{{ __('go.title') }}</h2>
        <p class="mt-1 truncate text-sm text-muted" data-go-name></p>
        <div class="mt-4 h-2 overflow-hidden rounded-full bg-studio" aria-hidden="true"><div data-go-bar class="h-full rounded-full bg-action transition-[width] duration-700 ease-out" style="width:8%"></div></div>
        <ol class="mt-4 grid gap-2 text-sm text-slate-500" aria-live="polite">
            @foreach(['sent', 'read', 'analyse', 'order'] as $step)
                <li data-go-step="{{ $step }}" class="flex items-center gap-2"><span data-go-mark class="inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full border-2 border-line"></span><span data-go-text>{{ __('go.step.'.$step) }}</span></li>
            @endforeach
        </ol>
        <p class="mt-4 min-h-5 text-sm font-semibold text-ink" data-go-eta></p>
        <p class="mt-1 text-sm text-muted">{{ __('go.note') }}</p>
        <p class="mt-2"><button type="button" id="go-stay" class="text-sm font-semibold text-action-dark underline underline-offset-2">{{ __('go.stay') }}</button></p>
    </section>

    {{-- ── Result: viewer + controls + price ─────────────────────────── --}}
    <section id="result" class="hidden">
        {{-- from lg the grid fills the window under the header (stick-fit, --fit-top from calculator.ts showResult): the viewer
             stands on the left, the column on the right scrolls inside its frame (docs/AN.md §20) --}}
        {{-- a free design of the home page (`/?design=<generation>&wish=<intake>`, docs/AN.md §24.4, calculator.ts openDesign): the words
             of the wish, what a free design is and is not, the way back; shown by the script only for such a design --}}
        <div id="design-line" class="mb-3 hidden rounded-2xl bg-studio px-4 py-3 text-sm leading-snug text-ink" role="note"
             data-show-url="{{ route('intake.show', '__TOKEN__') }}" data-waiting="{{ __('router.design.waiting') }}" data-failed="{{ __('router.design.failed') }}" data-unprintable="{{ __('router.design.unprintable') }}">
            <p><span class="font-semibold">{{ __('router.design.line') }}</span><span class="hidden">: „<span data-design-text></span>“</span>
                <a data-design-back id="design-back" href="{{ route('home') }}" class="ml-1 whitespace-nowrap font-semibold text-action-dark underline underline-offset-2">{{ __('router.got.back') }}</a></p>
            <p class="mt-1 text-muted" data-design-note>{{ __('router.design.note') }}</p>
            <p class="mt-1 hidden text-ink" data-design-fit>{{ __('router.design.fit') }}</p>
            {{-- a technical part of the AI designer (docs/AV.md, calculator.ts showScadParams): a slider per parameter of its script, what was made, the honest limits --}}
            <div id="design-params" class="mt-3 hidden">
                <p class="font-semibold" data-params-title></p>
                <div class="mt-2 grid gap-3" data-params-list></div>
                <div class="mt-3 hidden text-sm" data-params-echoes><p class="font-semibold">{{ __('design.echoes') }}</p><p class="mt-1 whitespace-pre-line text-muted" data-params-echoes-list></p></div>
                <p class="mt-2 text-xs text-muted" data-params-msg role="status" aria-live="polite"></p>
                <p class="mt-3 text-ink" data-params-summary></p>
                <p class="mt-1 text-muted" data-params-notes></p>
                <p class="mt-2"><a data-params-source class="hidden font-semibold text-action-dark underline underline-offset-2"></a></p>
            </div>
            <div id="design-failed" class="mt-2 hidden" role="alert">
                <p class="font-semibold text-danger" data-design-error></p>
                <p class="mt-2 flex flex-wrap gap-2"><a data-design-back href="{{ route('home') }}" class="btn-primary">{{ __('router.design.retry') }}</a><a data-design-back href="{{ route('home') }}" class="btn-secondary">{{ __('router.act.rather_designer') }}</a></p>
            </div>
        </div>
        <div id="calc-grid" class="stick-fit grid grid-cols-1 gap-4 lg:grid-cols-[1.2fr_1fr] lg:grid-rows-[minmax(0,1fr)]">
            <div id="calc-stage" class="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white lg:flex lg:h-full lg:flex-col">
                <div class="relative lg:min-h-0 lg:flex-1">
                <canvas id="viewer" class="block h-[45vh] w-full touch-none lg:h-full"></canvas>
                {{-- the page's own heading: the name of the model (audit 10/2026, AH §5 #8: the only h1 of /c/<code> was the hidden slogan);
                     on the home page the slogan stays the one heading --}}
                @php $badgeTag = $initial ? 'h1' : 'div'; @endphp
                <{{ $badgeTag }} class="absolute left-3 top-3 max-w-[calc(100%-1.5rem)] truncate rounded-full bg-white/90 px-3 py-1 text-xs font-medium text-slate-700 shadow" id="file-badge">{{ $initial['file']['name'] ?? '' }}</{{ $badgeTag }}>
                <div class="absolute bottom-3 left-3 rounded-full bg-white/95 px-3 py-1.5 text-sm font-semibold text-ink shadow" id="dims-badge" aria-live="polite"></div>
                </div>
                <p id="kind-tip" class="hidden border-t border-slate-100 bg-action-soft px-4 py-2 text-sm text-action-dark"></p>
                {{-- a design built face down (file.face_down): the preview shows it motif up, this line says how it prints (calculator.ts showKindTip) --}}
                <p id="face-down-note" class="hidden border-t border-slate-100 px-4 py-2 text-xs text-slate-600">{{ __('farm.face_down_note') }}</p>
                <div id="edit-design" class="hidden flex-wrap items-center gap-3 border-t border-slate-100 px-4 py-3">
                    <a id="edit-design-link" href="{{ route('tools') }}" class="btn-secondary text-sm">{{ __('calc.edit_design') }}</a>
                    <span id="edit-design-hint" class="text-xs text-slate-500">{{ __('calc.edit_design.hint') }}</span>
                    {{-- any ready model can be coloured (file.paint_url, docs/AS.md): the tool opens with this very model --}}
                    <a id="paint-model-link" href="{{ route('tools') }}" class="btn-secondary hidden gap-1.5 text-sm" data-label="{{ __('paint.calc.link') }}" data-label-edit="{{ __('paint.calc.link.edit') }}"><x-icon name="palette" class="h-4 w-4" /><span data-text>{{ __('paint.calc.link') }}</span></a>
                </div>
            </div>

            {{-- on a phone the price card comes first and the viewer under it (Z.md N11: the price was on the second
                 screen); the column dissolves into the grid there, so the card can be ordered before the viewer.
                 From lg the column is one window that scrolls inside a faint frame, so it shows that it scrolls (Roman, 29 Oct 2026) --}}
            <div id="calc-panel" class="stick-scroll flex flex-col gap-4 max-lg:contents lg:rounded-2xl lg:border lg:border-slate-200 lg:pb-3 lg:pl-3">
                {{-- the price with the way on stays at the top of the window from lg (docs/AN.md §18, §20); the settings scroll under it --}}
                <div id="price-card" class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 max-lg:order-first lg:sticky lg:top-0 lg:z-10 lg:mt-3">
                    <div class="flex items-center justify-between gap-2 text-sm">
                        <span id="status" class="font-medium text-slate-600">{{ __('calc.status.reading') }}</span>
                        <span id="status-spinner" class="h-4 w-4 animate-spin rounded-full border-2 border-action border-t-transparent"></span>
                    </div>
                    @php
                        // a price is shown with the marketplace and also when the farm's single list prices the model (calculator.ts farmPriced())
                        // only the marketplace headlines a price; the farm's list is an orientation line under the print time (calculator.ts orientPrice)
        $priced = (bool) $config['marketplace'];
                    @endphp
                    <div class="mt-2 flex flex-wrap items-end gap-x-2">
                        <span id="price-main" class="text-4xl font-extrabold tracking-tight">—</span>
                        @if($priced)<span class="pb-1 text-slate-500">{{ \App\Support\Money::symbol($config['currency']) }}</span>@else<span class="pb-1 text-slate-500">{{ __('calc.time') }}</span>@endif
                    </div>
                    <div id="price-sub" class="mt-1 text-sm text-slate-500"></div>
                    <p id="price-orient" class="mt-1 hidden text-sm text-slate-600"><span id="price-orient-amount"></span></p>
                    {{-- what delivery adds (config/farm.php shipping, the visitor's currency): the price above is for the print alone --}}
                    <p id="price-shipping" class="hidden text-xs text-slate-500"></p>
                    {{-- the words written next to the file on the home page's router (?open=…&note=…, site/intake.ts; docs/AN.md §22 F); the order's note starts with them --}}
                    <p id="calc-note" class="mt-2 hidden rounded-xl bg-studio px-3 py-2 text-sm text-ink"><span class="font-semibold">{{ __('router.note') }}:</span> <span data-note-text></span></p>
                    {{-- colours painted in a slicer (docs/AN.md §19): the line with the dots, the price in one colour and in colour; filled by calculator.ts renderColors --}}
                    <div id="calc-colors" class="mt-3 hidden rounded-xl bg-slate-50 p-3 text-sm" aria-live="polite">
                        <p id="calc-colors-line" class="flex flex-wrap items-center gap-2 font-medium text-ink"></p>
                        <p id="calc-colors-prices" class="mt-1 hidden text-slate-700"></p>
                    </div>
                    @if($mode !== 'printer')<div class="mt-3">@include('farm.cta')</div>
                        {{-- a painted file is ordered in colour by the farm's button; this one keeps the one-colour print (data-colors read by farm.ts) --}}
                        @if(\App\Domain\Farm\FarmGate::offered(auth()->user()))<button type="button" id="cta-farm-one" data-colors="one" class="btn-secondary mt-2 hidden w-full">{{ __('calc.colors.order_one') }}</button>@endif
                    @endif
                </div>

                {{-- generated busts and figures: another base, the height of the cut and the lean, without a new generation.
                 Its own card right under the price, ABOVE the size, material and colours: the owner did not find it at the bottom (24 Nov 2026) --}}
                {{-- data-named: the bases that carry a name; an option with data-hidden is a bust style the owner has hidden
                     (BustStyles, /admin/ai): it is offered only to a model that already has it --}}
                <form id="pedestal-box" class="hidden min-w-0 rounded-2xl border border-slate-200 bg-white p-4" data-named="{{ implode(',', \App\Domain\Generation\PedestalChanger::NAMED) }}">
                    <div class="text-sm font-semibold text-slate-700">{{ __('pedestal.title') }}</div>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <label class="block text-xs font-semibold text-slate-600">{{ __('pedestal.type') }}
                            <select id="pedestal-type" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal">
                                @foreach(\App\Domain\Generation\PedestalChanger::TYPES as $pk)<option value="{{ $pk }}" @if(in_array($pk, app(\App\Domain\Generation\BustStyles::class)->hidden(), true)) data-hidden @endif>{{ __('figure.pedestal.'.$pk) }}</option>@endforeach
                            </select>
                        </label>
                        <label class="block text-xs font-semibold text-slate-600">{{ __('pedestal.front') }}
                            <select id="pedestal-front" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal">
                                @foreach(\App\Domain\Generation\PedestalChanger::FRONTS as $fk)<option value="{{ $fk }}">{{ __('pedestal.front.'.$fk) }}</option>@endforeach
                            </select>
                        </label>
                        <label class="block text-xs font-semibold text-slate-600 sm:col-span-2">{{ __('pedestal.sink') }}
                            <select id="pedestal-sink" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal">
                                @foreach(\App\Domain\Generation\PedestalChanger::SINKS as $sk)<option value="{{ $sk }}">{{ $sk === 0 ? __('pedestal.sink.none') : __('pedestal.sink.by', ['n' => $sk]) }}</option>@endforeach
                            </select>
                        </label>
                        {{-- a bust made with its whole figure kept: where the chest is cut and how far it leans. Big step buttons, no sliders: a thumb on a phone hits them --}}
                        @include('partials.cut-controls', ['class' => 'sm:col-span-2'])
                        <label class="flex items-center gap-2 text-xs text-slate-700 sm:col-span-2"><input id="pedestal-tidy" type="checkbox" class="accent-action"> {{ __('pedestal.tidy') }}</label>
                        <label data-pedestal-name class="hidden text-xs font-semibold text-slate-600">{{ __('figure.pedestal.name') }}
                            <input id="pedestal-name" maxlength="24" placeholder="{{ __('figure.pedestal.name_ph') }}" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 px-2 py-2 text-sm font-normal">
                        </label>
                        <label data-pedestal-dedication class="hidden text-xs font-semibold text-slate-600">{{ __('figure.pedestal.dedication') }}
                            <input id="pedestal-dedication" maxlength="40" placeholder="{{ __('figure.pedestal.dedication_ph') }}" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 px-2 py-2 text-sm font-normal">
                        </label>
                    </div>
                    <div class="mt-2 flex items-center gap-3">
                        <button id="pedestal-apply" class="btn-ink min-h-11 px-4 py-2 text-sm">{{ __('pedestal.apply') }}</button>
                        <p id="pedestal-msg" class="text-xs text-slate-500" role="status">{{ __('pedestal.hint') }}</p>
                    </div>
                </form>

                <div class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4">
                    {{-- size and quantity first: what the customer decides, right under the price they decide it by --}}
                    <div class="mt-3 rounded-xl bg-slate-50 p-3">
                        <div class="flex items-baseline justify-between gap-2">
                            <span class="text-sm font-semibold text-slate-700">{{ __('calc.size.title') }}</span>
                            <span class="flex items-center gap-2"><span id="scale-val" class="text-sm font-semibold text-action-dark">100 %</span><button id="size-reset" type="button" class="hidden text-xs font-semibold text-action-dark underline">{{ __('calc.size.reset') }}</button></span>
                        </div>
                        <p id="size-generated" class="mt-1 hidden text-xs text-action-dark">{{ __('calc.size.generated') }}</p>
                        <div class="mt-2 grid grid-cols-3 gap-2">
                            @foreach(['x', 'y', 'z'] as $axis)
                                <label class="text-xs font-semibold text-slate-600">{{ __('calc.size.'.$axis) }} <span class="font-normal text-slate-500">mm</span>
                                    <input id="size-{{ $axis }}" type="number" inputmode="decimal" min="1" step="any" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base font-semibold text-ink">
                                </label>
                            @endforeach
                        </div>
                        <input id="scale" type="range" min="25" max="{{ (int) ($config['max_scale'] * 100) }}" step="5" value="100" class="mt-2 w-full accent-action" aria-label="{{ __('calc.scale') }}">
                        <p class="mt-1 text-xs text-slate-500">{{ __('calc.size.hint') }} <span id="size-limit" class="hidden text-amber-700">{{ __('calc.size.limit', ['n' => rtrim(rtrim(number_format($config['max_scale'], 1, ',', ''), '0'), ',')]) }}</span></p>
                        {{-- side by side, under each other once the text is large (200 %) --}}
                        <div class="mt-3 flex flex-wrap items-end gap-3">
                            <label class="w-24 text-sm font-semibold text-slate-700">{{ __('calc.quantity') }}
                                <input id="quantity" type="number" inputmode="numeric" min="1" max="1000" value="1" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base font-normal">
                            </label>
                            <p id="bed-fit" class="min-w-0 flex-1 basis-40 pb-2 text-xs text-slate-500" aria-live="polite"></p>
                        </div>
                    </div>

                    <dl class="mt-3 grid grid-cols-3 gap-2 text-sm">
                        <div><dt class="text-slate-500">{{ __('calc.weight') }}</dt><dd id="stat-grams" class="font-semibold">—</dd></div>
                        <div><dt class="text-slate-500">{{ $priced ? __('calc.time') : __('calc.facts.length') }}</dt><dd id="stat-time" class="font-semibold">—</dd></div>
                        <div><dt class="text-slate-500">{{ $priced ? __('calc.lead') : __('calc.facts.layers') }}</dt><dd id="stat-lead" class="font-semibold">—</dd></div>
                    </dl>
                    <ul id="warnings" class="mt-3 space-y-1 text-sm text-amber-700"></ul>
                    <details class="mt-1 text-sm"><summary class="cursor-pointer py-3 text-action-dark">{{ __('check.title') }}</summary><div id="model-check" class="mt-2 hidden rounded-xl bg-slate-50 p-3"></div><div id="model-advice"></div></details>
                    <form id="refine-box" class="mt-3 hidden rounded-xl bg-slate-50 p-3">
                        <label class="block text-sm font-semibold text-slate-700" for="refine-text">{{ __('refine.title') }}</label>
                        <div class="mt-1 flex gap-2">
                            <input id="refine-text" maxlength="300" placeholder="{{ __('refine.placeholder') }}" class="min-w-0 flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <button class="btn-ink px-3 py-2 text-sm">{{ __('refine.submit') }}</button>
                        </div>
                        <p id="refine-msg" class="mt-1 text-xs text-slate-500">{{ __('refine.hint') }}</p>
                    </form>
                    {{-- any ready model: a two-part casting mold around it --}}
                    <form id="mold-box" class="mt-3 hidden rounded-xl bg-slate-50 p-3">
                        {{-- folded by default: a rare wish that otherwise pushes the size and material settings below the fold on a phone --}}
                        <details>
                        <summary class="cursor-pointer py-2 text-sm font-semibold text-slate-700">{{ __('mold.title') }}</summary>
                        <p class="mt-1 text-xs text-slate-500">{{ __('mold.lead') }}</p>
                        <div class="mt-2 grid gap-2 sm:grid-cols-3">
                            <label class="block text-xs font-semibold text-slate-600">{{ __('mold.wall') }}
                                <select id="mold-wall" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal">
                                    @foreach(\App\Domain\Tools\MoldGenerator::WALLS as $w)<option value="{{ $w }}" @selected($w === 8)>{{ $w }} mm</option>@endforeach
                                </select>
                            </label>
                            <label class="block text-xs font-semibold text-slate-600">{{ __('mold.axis') }}
                                <select id="mold-axis" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal">
                                    @foreach(\App\Domain\Tools\MoldGenerator::AXES as $a)<option value="{{ $a }}">{{ __('mold.axis.'.$a) }}</option>@endforeach
                                </select>
                            </label>
                            <label class="block text-xs font-semibold text-slate-600">{{ __('mold.split') }}
                                <select id="mold-split" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal">
                                    <option value="">{{ __('mold.split.auto') }}</option>
                                    @foreach(\App\Domain\Tools\MoldGenerator::SPLITS as $s)<option value="{{ $s }}">{{ __('mold.split.at', ['n' => $s]) }}</option>@endforeach
                                </select>
                            </label>
                        </div>
                        <div class="mt-2 flex items-center gap-3">
                            <button class="btn-ink px-3 py-2 text-sm">{{ __('mold.apply') }}</button>
                            <p id="mold-msg" class="text-xs text-slate-500" role="status">{{ __('mold.hint') }}</p>
                        </div>
                        </details>
                    </form>
                    <p id="mold-report" class="mt-3 hidden rounded-xl bg-slate-50 p-3 text-xs text-slate-700" role="status"></p>
                    <details class="mt-1 text-sm" open>
                        <summary class="cursor-pointer py-3 text-action-dark">{{ $config['marketplace'] ? __('calc.breakdown') : __('calc.facts.title') }}</summary>
                        <div id="breakdown" class="mt-2 space-y-2"></div>
                    </details>
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4">
                    <div class="text-sm font-semibold text-slate-700">{{ __('calc.material') }}</div>
                    <div id="materials" class="mt-2 flex flex-wrap gap-2"></div>
                    <p id="material-hint" class="mt-1 text-xs text-slate-500"></p>
                    {{-- the question customers ask most: which material, and what does it change --}}
                    <details id="mat-compare" class="mt-2 text-sm">
                        <summary class="cursor-pointer py-3 text-action-dark">{{ __('compare.title') }}</summary>
                        <div class="mt-2 overflow-x-auto"><table class="w-full min-w-[30rem] text-left text-xs"><thead id="mat-compare-head" class="text-slate-500"></thead><tbody id="mat-compare-body"></tbody></table></div>
                        <p class="mt-2 text-xs text-slate-500">{{ __('compare.note') }}</p>
                    </details>

                    <div class="mt-4 text-sm font-semibold text-slate-700">{{ __('calc.quality') }}</div>
                    <div id="quality" class="mt-2 grid grid-cols-3 gap-2">
                        @foreach ($config['qualities'] as $q)
                            <button type="button" data-quality="{{ $q }}" class="seg {{ $q === 'standard' ? 'seg-on' : '' }}">{{ __('calc.quality.'.$q) }}<span class="block text-xs font-normal text-slate-500">{{ $config['rough']['quality_layer_mm'][$q] }} mm</span></button>
                        @endforeach
                    </div>

                    <div class="mt-4 flex items-center justify-between text-sm font-semibold text-slate-700">
                        <span>{{ __('calc.infill') }}</span><span id="infill-val" class="text-action-dark">15 %</span>
                    </div>
                    <input id="infill" type="range" min="5" max="100" step="5" value="15" class="mt-1 w-full accent-action">
                    <div class="flex justify-between text-xs text-slate-500"><span>{{ __('calc.infill.light') }}</span><span>{{ __('calc.infill.solid') }}</span></div>

                    <details class="mt-1 text-sm">
                        <summary class="cursor-pointer py-3 text-action-dark">{{ __('calc.more') }}</summary>
                        <div class="mt-2 text-sm font-semibold text-slate-700">{{ __('calc.supports') }}</div>
                        <div id="supports" class="mt-2 grid grid-cols-3 gap-2">
                            <button type="button" data-supports="auto" class="seg seg-on">{{ __('calc.supports.auto') }}</button>
                            <button type="button" data-supports="1" class="seg">{{ __('calc.supports.yes') }}</button>
                            <button type="button" data-supports="0" class="seg">{{ __('calc.supports.no') }}</button>
                        </div>
                    </details>
                    {{-- settings change the model at once, the numbers on request: a slice is real work for the server.
                         Under the last setting, so nobody scrolls back up for it --}}
                    {{-- ink, not orange: the orange belongs to "print it with us" (Z.md N2, N14) --}}
                    <button id="cta-recalc" type="button" class="btn-ink mt-4 w-full">{{ __('calc.recalc') }}</button>
                    <p class="mt-1 text-xs text-slate-500">{{ __('calc.recalc.hint') }}</p>
                </div>

                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    @if($mode === 'printer')
                        <form method="post" action="{{ route('printer.quotes.store') }}" id="quote-form" class="sm:col-span-2">@csrf<input type="hidden" name="calculation" id="quote-calc-token" value=""><button id="cta-quote" type="submit" class="w-full rounded-xl bg-action px-4 py-3 font-semibold text-white disabled:opacity-50" disabled>{{ __('printer.calc.create_quote') }}</button></form>
                    @elseif($config['marketplace'])
                        <button id="cta-make" type="button" class="rounded-xl bg-action px-4 py-3 font-semibold text-white disabled:opacity-60" title="{{ __('calc.cta.make.soon') }}">{{ __('calc.cta.make') }}</button>
                    @endif
                    <button id="cta-download" type="button" class="rounded-xl border border-action px-4 py-3 text-center font-semibold text-action-dark aria-disabled:opacity-50" aria-disabled="true" data-account="{{ __('download.account') }}">{{ __('calc.cta.download') }}</button>
                    <button id="cta-share" type="button" class="rounded-xl border border-slate-300 bg-white px-4 py-3 font-semibold text-slate-700">{{ __('calc.cta.share') }}</button>
                    <button id="cta-new" type="button" class="rounded-xl border border-slate-300 bg-white px-4 py-3 font-semibold text-slate-700 {{ $mode === 'printer' ? 'sm:col-span-2' : '' }}">{{ __('calc.cta.new') }}</button>
                </div>
                <p id="make-note" class="hidden text-sm text-slate-500">{{ __('inquiry.wait_precise') }}</p>
                <div id="download-panel" class="hidden rounded-2xl border border-slate-200 bg-white p-4">
                    <div id="dl-picker">
                        <div class="font-bold">{{ __('download.title') }}</div>
                        <p class="text-sm text-slate-600">{{ __('download.lead') }}</p>
                        <div class="mt-3 grid gap-2 sm:grid-cols-2">
                            <label class="text-sm font-semibold">{{ __('download.vendor') }}<select id="dl-vendor" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-normal"></select></label>
                            <label class="text-sm font-semibold">{{ __('download.model') }}<select id="dl-model" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-normal"></select></label>
                        </div>
                        <p id="dl-note" class="mt-2 hidden rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" data-too-big="{{ __('download.too_big') }}" data-no-material="{{ __('download.no_material') }}"></p>
                        <a id="dl-project" aria-disabled="true" class="mt-3 block rounded-xl bg-action px-4 py-3 text-center font-semibold text-white aria-disabled:opacity-50">{{ __('download.project') }}</a>
                        <p id="dl-how" class="mt-2 text-xs text-slate-500" data-orca="{{ __('download.how') }}" data-prusa="{{ __('download.how_prusa') }}">{{ __('download.how') }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ __('download.check') }}</p>
                        <p id="dl-color" class="mt-2 hidden rounded-lg bg-action-soft px-3 py-2 text-sm text-ink" data-text="{{ __('download.color_change') }}"></p>
                    </div>
                    <a id="dl-stl" class="mt-3 block text-center text-sm text-action-dark underline">{{ __('download.stl') }}</a>
                    <div id="dl-parts" class="mt-2 hidden text-center text-sm"></div>
                </div>
                @if($mode !== 'printer' && $config['marketplace'])
                <div id="inquiry-panel" class="hidden rounded-2xl border border-line bg-action-soft p-4">
                    <div class="font-bold">{{ __('inquiry.form.title') }}</div>
                    <p class="text-sm text-slate-600">{{ __('inquiry.form.hint') }}</p>
                    <form id="inquiry-form" class="mt-3 grid gap-2 sm:grid-cols-2">
                        <input type="text" name="website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true">
                        @guest
                            <input name="email" type="email" required placeholder="{{ __('auth.email') }}" class="rounded-lg border border-slate-300 px-3 py-2">
                            <input name="name" placeholder="{{ __('auth.name') }}" class="rounded-lg border border-slate-300 px-3 py-2">
                        @else
                            <input name="name" value="{{ auth()->user()->name }}" placeholder="{{ __('auth.name') }}" class="rounded-lg border border-slate-300 px-3 py-2">
                            <input name="phone" value="{{ auth()->user()->phone }}" placeholder="{{ __('account.phone') }}" class="rounded-lg border border-slate-300 px-3 py-2">
                        @endguest
                        <input name="zip" required value="{{ auth()->user()?->zip }}" placeholder="{{ __('account.zip') }}" class="rounded-lg border border-slate-300 px-3 py-2">
                        <input name="city" value="{{ auth()->user()?->city }}" placeholder="{{ __('account.city') }}" class="rounded-lg border border-slate-300 px-3 py-2">
                        <label class="text-sm text-slate-600">{{ __('calc.quantity') }}<input name="quantity" type="number" min="1" max="1000" value="1" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="text-sm text-slate-600">{{ __('inquiry.form.color') }}<input name="color" maxlength="40" list="inquiry-colors" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <datalist id="inquiry-colors">@foreach(['white','black','grey','brown','red','blue','green','yellow','orange','any'] as $c)<option value="{{ __('color.'.$c) }}">@endforeach</datalist>
                        <label class="text-sm text-slate-600">{{ __('inquiry.form.wanted_by') }}<input name="wanted_by" type="date" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <select name="delivery_pref" class="rounded-lg border border-slate-300 px-3 py-2 sm:col-span-2">
                            <option value="any">{{ __('inquiry.delivery.any') }}</option><option value="pickup">{{ __('inquiry.delivery.pickup') }}</option><option value="shipping">{{ __('inquiry.delivery.shipping') }}</option>
                        </select>
                        <textarea name="note" rows="2" placeholder="{{ __('inquiry.form.note') }}" class="rounded-lg border border-slate-300 px-3 py-2 sm:col-span-2"></textarea>
                        <p id="inquiry-error" class="hidden text-sm text-red-700 sm:col-span-2"></p>
                        <button type="submit" class="rounded-xl bg-action px-4 py-3 font-semibold text-white sm:col-span-2">{{ __('inquiry.form.submit') }}</button>
                        <p class="text-xs text-slate-500 sm:col-span-2">{{ __('inquiry.form.promise') }}</p>
                    </form>
                </div>
                @endif
                {{-- trust, only from things that are true (docs/AN.md §5): the farm's numbers, one video, prices of real calculations --}}
                @if($mode !== 'printer')@include('calculator._trust')@endif
            </div>
        </div>
    </section>
    {{-- a phone: the farm's price and the way on in a bar fixed to the bottom, shown with the result (calculator.ts showResult; docs/AN.md §18) --}}
    @if($mode !== 'printer' && \App\Domain\Farm\FarmGate::offered(auth()->user()))
        <x-action-bar id="calc-bar" for="cta-farm" :price="$config['marketplace'] ? 'price-main' : 'price-orient-amount'" :suffix="$config['marketplace'] ? ' '.\App\Support\Money::symbol($config['currency']) : ''" :sub="$config['marketplace'] ? 'price-sub' : 'price-main'" class="lg:hidden" hidden />
    @endif
</div>
@endsection
