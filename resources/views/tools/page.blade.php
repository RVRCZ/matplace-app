{{--
    The one page every tool lives on: the viewer over the full height on the left with its views, x-ray, spread view,
    print bed and status line, and under it the two ways on (continue to the order / download); on the right a 340 px
    panel of numbered sections (all visible, the current one is marked as the page scrolls). The model on the left and
    the controls on the right, as on the order page and the calculation (the owner, 5 Dec 2026; docs/AN.md §29).

    A tool's own view extends this one and fills:
      @section('panel')        its sections, each <x-tool-section id="input" …> (resources/views/components/tool-section.blade.php)
      @section('stage')        optional extra blocks under the buttons (reports, a second viewer)
      @section('price-note')   optional text under the buttons (every tool has the same one today: what the next step shows)
    and passes: tool (key in config/tools.php), module (which script drives the page: resources/js/calc/tool_page.ts),
    lead (one sentence), sections (id => label, in order: the tool's own steps; the last one, "print" = the material and
    the number of pieces, is added here for every tool), available + unavailable (the tool's engine is missing),
    sample (a tool that starts from a photo: the sentence shown over a printed piece of it until there is a model);
    with @section('viewer-drop') the photos are picked right there, over the printed piece;
    fileInput (the id of the panel's file field of a tool that takes a model: the empty viewer takes the file too).
    Scripts: window.MP_TOOL (shared) next to the tool's own window.MP_<TOOL>.
--}}
@extends('layouts.app', ['title' => __('tools.'.$tool.'.title').' · matplace', 'tool' => $tool, 'wide' => true])

@php
    $available = $available ?? true;
    // In-house samples, independent of the customer photos under the editor.
    $printSamples = match ($tool) {
        'charm' => ['front', 'back'],
        'trophy' => ['rook', 'king'],
        'pet' => ['max'],
        default => [],
    };
    $sampleDrop = ! empty($sample) && trim($__env->yieldContent('viewer-drop')) !== '';
    $next = \App\Support\NextStep::mode();
    // a closed farm for a visitor who is not an admin (PricesShown, docs/AL.md §23.9): no main button into the calculation or the
    // order, no phone bar, no price, no delivery line; the download is the one main action. An admin sees the page of an open farm
    $closedFarm = \App\Support\PricesShown::hidden();
    $bed = config('pricing.bed_mm');
    $petBed = $tool === 'pet' && $next === \App\Support\NextStep::FARM && ! $closedFarm
        ? app(\App\Domain\Farm\OrderService::class)->largestBed()?->toArray()
        : null;
    if ($petBed) {
        $standardBed = $bed;
        $bed = $petBed;
    }
    // the last step of every tool is the same: the material and how many pieces (the tool names only its own steps)
    $materials = $config['materials'] ?? [];
    // `more`: a tool whose page keeps the last step folded under "More settings" (the part, docs/AV.md round 2) has no numbered step for it
    $folded = ! empty($more);
    $sections = ($sections ?? []) + ($materials && ! $folded ? ['print' => \App\Support\NextStep::text('param.step.inquiry')] : []);
    $shared = [
        'tool' => $tool, 'module' => $module, 'locale' => app()->getLocale(), 'next' => $next, 'closed' => $closedFarm,
        'home' => route('home'), 'files' => url('/api/files'), 'tools' => route('tools'),
        'bed' => ['x' => (float) $bed['x'], 'y' => (float) $bed['y'], 'z' => (float) $bed['z'], 'margin' => (float) ($config['bed_margin_mm'] ?? 0)],
        'colors' => $config['colors'] ?? app(\App\Domain\Farm\Palette::class)->payload(),
        // what the rough price is counted from (resources/js/calc/rough.ts); a tool without it shows no estimate
        'price' => isset($config['rough']) && ! $closedFarm ? \Illuminate\Support\Arr::only($config, ['rough', 'orientation_profiles', 'round_to', 'materials', 'default_material']) : null,
        'artwork' => ['upload' => route('api.tools.artwork'), 'library' => route('api.artwork.library'), 'mine' => route('api.artwork.mine'), 'file' => url('/api/artwork/file')],
        // the picture-upload window (imgwindow.ts); clean = the "Clean the photo" button is offered (AI_CLEAN_ARTWORK)
        'imgwin' => in_array($tool, \App\Domain\Tools\ParametricGenerator::IMAGE_WINDOW, true) ? ['clean' => \App\Domain\Tools\ArtworkCleaner::enabled(), 'clean_url' => route('api.tools.artwork.clean'), 'max_mb' => 5] : null,
        'zip' => route('api.tools.param.zip'),
        'shared' => route('api.shared'),   // the share event (ShareController)
        // the main button makes the order itself and opens its page, the calculation left out (NextStep::direct, docs/AN.md
        // §26; tool_page.ts Stage.leave). null = the calculation as before
        'order' => \App\Support\NextStep::direct($tool) ? ['store' => route('farm.orders.store'), 'busy' => __('farm.cta_busy'), 'max_copies' => \App\Domain\Farm\PlateLayout::MAX_COPIES] : null,
        // opened from the home page's router with ?intake=<token> (App\Http\Middleware\IntakeHandoff, docs/AN.md §22): the photo's address and the parameters
        'intake' => request()->attributes->get('intake'),
        'i18n' => collect(\Illuminate\Support\Arr::dot(['toolpage' => trans('toolpage')]))->all() + collect(['imgwin.title', 'imgwin.lead', 'imgwin.drop', 'imgwin.formats', 'imgwin.choose', 'imgwin.camera', 'imgwin.paste', 'imgwin.tip', 'imgwin.qty', 'imgwin.clean', 'imgwin.clean_hint', 'imgwin.cleaning', 'imgwin.clean_failed', 'imgwin.use', 'imgwin.skip', 'imgwin.close', 'imgwin.sending', 'imgwin.failed', 'imgwin.not_image', 'imgwin.too_big', 'imgwin.mode_layers', 'imgwin.mode_relief'])->mapWithKeys(fn ($k) => [$k => __($k)])->all() + ['farm.finish' => collect((array) trans('farm.finish'))->all()],
    ];
    if ($petBed) {
        $shared['standardBed'] = $standardBed;
        $shared['i18n']['toolpage.status.fits'] = __('product.fits');
    }
@endphp

@push('head')
<script>window.MP_TOOL = {{ \Illuminate\Support\Js::from($shared) }};</script>
@endpush

@section('content')
{{-- Under lg one column in the order a visitor from a search needs it: the name and the sentence, the model, the way on,
     then the steps (docs/AF.md §1). On lg the stage over both rows on the left, the name and the panel on the right
     (docs/AN.md §29). The DOM keeps the panel before the stage, so the keyboard still goes through the form before the buttons. --}}
{{-- From lg the grid fills the window under the header (stick-fit, docs/AN.md §18): the panel scrolls inside its row, the stage
     fills both rows, so the preview and the buttons stay while the options move; the text about the tool follows below the grid. --}}
<div id="tool-page" data-tool="{{ $tool }}" data-module="{{ $module }}" class="stick-fit grid gap-3 lg:grid-cols-[minmax(0,1fr)_340px] lg:grid-rows-[auto_minmax(0,1fr)] lg:items-start lg:gap-x-4 lg:gap-y-0">
    {{-- ── the name and what it is ── --}}
    <header id="tool-head" class="order-1 min-w-0 lg:col-start-2 lg:row-start-1">
        @php $heading = \App\Support\ToolSeo::heading($tool); @endphp
        {{-- a page people search for has its H1 on their query (tools_seo 'heading', docs/AP.md §2); the tool's name then stays on this line --}}
        <a href="{{ route('tools') }}" class="-my-2 inline-flex min-h-11 items-center gap-1 text-sm text-muted hover:text-ink"><x-icon name="arrow-left" class="h-4 w-4" />{{ __('tools.title') }}</a>@if($heading)<span class="-my-2 inline-flex min-h-11 items-center text-sm text-muted" id="tool-name"><span class="mx-1.5" aria-hidden="true">·</span>{{ __('tools.'.$tool.'.title') }}</span>@endif
        {{-- the name and undo/redo side by side; with the text at 200 % the buttons go under the name, never off the screen --}}
        <div class="mt-1 flex flex-wrap items-start justify-between gap-2">
            <h1 class="min-w-0 flex-1 basis-48 text-2xl font-semibold leading-tight text-ink">{{ $heading ?? __('tools.'.$tool.'.title') }}</h1>
            <div class="flex shrink-0 gap-1" role="group" aria-label="{{ __('toolpage.history') }}">
                <button type="button" id="tool-undo" class="tool-icon-btn" title="{{ __('toolpage.undo') }} (Ctrl+Z)" aria-label="{{ __('toolpage.undo') }}" disabled><x-icon name="undo-2" class="h-4 w-4" /></button>
                <button type="button" id="tool-redo" class="tool-icon-btn" title="{{ __('toolpage.redo') }} (Ctrl+Shift+Z)" aria-label="{{ __('toolpage.redo') }}" disabled><x-icon name="redo-2" class="h-4 w-4" /></button>
            </div>
        </div>
        {{-- a closed farm: the sentence without the print with us, the download instead (ClosedText, docs/AL.md §23.9) --}}
        <p id="tool-lead" class="mt-1 text-sm text-muted">{{ \App\Support\ClosedText::text((string) $lead) }}</p>
        @if($printSamples)
            <button type="button" class="mt-1 flex min-h-11 items-center gap-2 text-left text-sm font-semibold text-ink hover:underline" data-open-prints aria-haspopup="dialog" aria-controls="print-samples">
                <span class="flex gap-1" aria-hidden="true">
                    @foreach($printSamples as $item)
                        <span class="print-frame print-{{ $item }} rounded-md"><img src="{{ asset('media/tool-prints/'.$item.'.webp') }}" alt="" decoding="async"></span>
                    @endforeach
                </span>
                {{ __('prints.'.$tool.'.open') }}
                <x-icon name="arrow-right" class="h-4 w-4 shrink-0" />
            </button>
        @endif
        @if($available && $tool === 'charm' && $module === 'param')
            @include('tools._charm_start')
        @endif
        @if($verified = config('tools.'.$tool.'.verified'))
            <p class="mt-2 inline-flex items-center gap-1 rounded-full bg-ok-soft px-2.5 py-1 text-xs font-medium text-ok"><x-icon name="badge-check" class="h-3.5 w-3.5" />{{ __('toolpage.verified', ['date' => \Illuminate\Support\Carbon::parse($verified)->isoFormat('LL')]) }}</p>
        @endif
    </header>

    {{-- ── the panel ── --}}
    {{-- from lg the panel scrolls inside a faint frame, so it shows that it scrolls (Roman, 29 Oct 2026, docs/AN.md §20) --}}
    <div id="tool-panel" class="stick-scroll order-3 min-w-0 lg:col-start-2 lg:row-start-2 lg:self-stretch lg:rounded-2xl lg:border lg:border-slate-200 lg:pb-3 lg:pl-3">
        @unless($available)
            <div class="note-warn text-sm lg:mt-4">{{ $unavailable ?? __('sign.unavailable') }}</div>
        @else
            {{-- the steps, as anchors: every section stays on the page, the one in view is marked --}}
            {{-- four steps do not fit 340 px in one row ("Materiál a počet kusů"): they wrap, nothing is cut off --}}
            <nav id="tool-nav" class="sticky top-0 z-10 -mx-1 flex lg:mt-3 flex-wrap gap-1 bg-page px-1 py-2" aria-label="{{ __('param.steps') }}">
                @foreach(($navSections ?? $sections) as $id => $label)
                    <a href="#sec-{{ $id }}" data-nav="{{ $id }}" class="tool-nav-item"><span class="tool-nav-no">{{ $loop->iteration }}</span>{{ $label }}</a>
                @endforeach
            </nav>
            <button type="button" id="tool-restore" class="chip mb-2 hidden items-center gap-1.5 !py-1 text-xs"><x-icon name="rotate-ccw" class="h-3.5 w-3.5" />{{ __('toolpage.restore') }}</button>
            @yield('panel')
            @if($materials)
                {{-- the material and how many: the calculator opens with them (Stage.material, Stage.quantity) --}}
                {{-- a tool that keeps it folded (`more`) puts it under "More settings", with what the tool says there (@section('more')) --}}
                @if($folded)
                    <details id="sec-print" class="card mt-3 p-4"><summary class="cursor-pointer text-base font-semibold text-ink">{{ __('toolpage.more') }}</summary>
                        <div class="mt-3 space-y-4">@include('tools._print_fields')@yield('more')</div>
                    </details>
                @else
                    <x-tool-section id="print" :title="$sections['print']" :nav="empty($foldMore)" class="!mt-3">@include('tools._print_fields')</x-tool-section>
                @endif
            @endif
            @if(! empty($foldMore))</div></details>@endif
        @endunless
    </div>

    {{-- ── the stage: viewer, status, the ways on ── --}}
    {{-- a phone: the stage is no box of its own (contents), its blocks are blocks of the page's grid, so the model's card can stay
         at the top of the window while the options under it are scrolled (Roman, 28 Nov 2026; app.css #tool-viewer-card) --}}
    <div id="tool-stage" class="order-2 flex min-w-0 scroll-mt-3 flex-col gap-3 max-lg:contents lg:col-start-1 lg:row-span-2 lg:row-start-1 lg:h-full lg:min-h-0">
        <div id="tool-viewer-card" class="card relative flex min-h-0 flex-1 flex-col overflow-hidden max-lg:order-2">
            <div class="relative min-h-0 flex-1">
                <canvas id="tool-viewer" class="block h-[46vh] w-full touch-none lg:absolute lg:inset-0 lg:h-full" role="img" aria-label="{{ __('param.viewer') }}"></canvas>
                @if(! empty($sample))
                    {{-- a tool that starts from a photo has no model yet: a printed piece of it instead of an empty box,
                         and when the model comes. The first model hides it (Stage.show), the logo of dots too. --}}
                    {{-- with a window (data-input-window): on a phone the box is as tall as the window needs, the page scrolls and the
                         canvas gives way until the dots or the model come (one rule for every such tool, app.css; docs/AN.md §29) --}}
                    <div id="tool-empty" @if($sampleDrop) data-input-window @endif class="@unless($sampleDrop) pointer-events-none @endunless absolute inset-0 bg-studio">
                        <div id="tool-sample" class="tool-sample h-full">@if($tool !== 'trophy')@include('tools.picture', ['key' => $tool, 'eager' => true, 'sizes' => '(min-width: 1024px) 60vw, 100vw'])@endif</div>
                        @if($sampleDrop)
                            {{-- the photos go in right here (a tool's own @section('viewer-drop'): the bust, the pet) --}}
                            <div data-input-slot class="absolute inset-0 flex items-center justify-center p-4 pt-16">@yield('viewer-drop')</div>
                        @else
                            <p class="absolute inset-x-3 bottom-3 mx-auto max-w-md rounded-lg bg-card/95 px-3 py-2 text-center text-sm text-ink shadow-sm"><span class="block text-xs text-muted">{{ __('toolpage.sample') }}</span>{{ $tool === 'charm' ? '' : $sample }}</p>
                        @endif
                    </div>
                @else
                    @if(! empty($fileInput))
                        {{-- a tool that takes a model: the empty viewer is where it goes, a tap opens the panel's own file
                             field and a drop hands it over (tool_page.ts); it said "drop or tap" before and did neither --}}
                        <label id="tool-empty" for="{{ $fileInput }}" data-file-for="{{ $fileInput }}" class="absolute inset-3 flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-line p-6 pt-16 text-center text-sm text-muted transition hover:border-ink"><x-icon name="upload" class="h-7 w-7 text-ink" /><span>@yield('viewer-empty')</span></label>
                    @else
                        <div id="tool-empty" class="pointer-events-none absolute inset-0 flex items-center justify-center p-6 text-center text-sm text-muted">@yield('viewer-empty')</div>
                    @endif
                @endif
                <div class="pointer-events-none absolute inset-x-3 top-3">
                    {{-- under lg the bar of views folds into one button: on a phone eight buttons over the model read as a tool for experts --}}
                    <div class="tool-bar pointer-events-auto w-fit lg:hidden">
                        <button type="button" id="tool-view-toggle" class="tool-bar-btn min-h-11 px-3 text-sm" aria-expanded="false" aria-controls="tool-viewbar"><x-icon name="view-iso" data-view-now class="h-5 w-5" />{{ __('toolpage.views') }}<x-icon name="chevron-down" class="h-4 w-4" /></button>
                    </div>
                    <div id="tool-viewbar" class="flex flex-wrap items-start justify-between gap-2 max-lg:mt-2">
                        <div class="pointer-events-auto flex flex-col items-start gap-2">
                            <div id="tool-views" class="tool-bar" role="group" aria-label="{{ __('toolpage.views') }}">
                                @foreach(['iso', 'top', 'front', 'side', 'bottom'] as $v)
                                    <button type="button" data-view="{{ $v }}" class="tool-bar-btn tool-view-btn" title="{{ __('toolpage.view.'.$v) }}" aria-label="{{ __('toolpage.view.'.$v) }}" @if($v === 'iso') aria-pressed="true" @else aria-pressed="false" @endif><x-icon :name="'view-'.$v" class="h-5 w-5" /></button>
                                @endforeach
                            </div>
                            {{-- what the preview shows: the whole set, one part, the imprint of a stamp… (filled by the tool) --}}
                            <div id="param-views" class="flex flex-wrap gap-1" role="group" aria-label="{{ __('param.view') }}"></div>
                        </div>
                        <div class="pointer-events-auto flex flex-wrap items-center justify-end gap-2">
                            <label id="tool-spread-wrap" class="tool-bar hidden items-center gap-2 px-2.5 text-xs font-medium text-ink"><x-icon name="layers" class="h-4 w-4" />{{ __('toolpage.spread') }}
                                <input id="tool-spread" type="range" min="0" max="100" value="0" class="w-24 accent-ink" aria-label="{{ __('toolpage.spread') }}">
                            </label>
                            <div class="tool-bar" role="group" aria-label="{{ __('toolpage.display') }}">
                                <button type="button" id="tool-fit" class="tool-bar-btn" title="{{ __('toolpage.fit') }}"><x-icon name="maximize" class="h-4 w-4" /><span class="hidden max-lg:inline xl:inline">{{ __('toolpage.fit') }}</span></button>
                                <button type="button" id="tool-xray" class="tool-bar-btn" aria-pressed="false" title="{{ __('toolpage.xray') }}"><x-icon name="scan" class="h-4 w-4" /><span class="hidden max-lg:inline xl:inline">{{ __('toolpage.xray') }}</span></button>
                                <button type="button" id="tool-bed" class="tool-bar-btn" aria-pressed="true" title="{{ __('toolpage.bed', ['x' => (int) $bed['x'], 'y' => (int) $bed['y']]) }}"><x-icon name="grid-3x3" class="h-4 w-4" /><span class="hidden max-lg:inline xl:inline">{{ __('toolpage.bed.short') }}</span></button>
                            </div>
                        </div>
                    </div>
                </div>
                <div id="tool-busy" class="absolute bottom-3 right-3 hidden items-center gap-1.5 rounded-full bg-card/95 px-3 py-1 text-xs text-muted shadow-sm"><x-icon name="refresh-cw" class="h-3.5 w-3.5 animate-spin" /><span data-busy-text data-default="{{ __('param.working') }}">{{ __('param.working') }}</span></div>
            </div>
            <div id="tool-status" class="num flex min-h-10 flex-wrap items-center gap-x-2 gap-y-0.5 border-t border-line px-4 py-2 text-sm text-ink" role="status" aria-live="polite"><span class="text-muted">{{ __('toolpage.status.empty') }}</span></div>
            @yield('viewer-look')
            <div id="param-dims" class="hidden grid-cols-1 gap-x-6 gap-y-1 border-t border-line px-4 py-2 text-sm sm:grid-cols-2" aria-live="polite"></div>
        </div>

        <div id="tool-error" class="note-error hidden text-sm max-lg:order-2" role="alert"></div>

        {{-- the two ways on; the price shows first in the calculation (no estimate here: Roman, 16 Oct 2026) --}}
        <div id="tool-go-card" class="card flex flex-wrap items-center justify-end gap-x-6 gap-y-3 p-4 max-lg:order-2">
            {{-- on a phone one under the other over the whole card, the main one first: "Get the price and print options" does
                 not fit beside "Download the model" at 390 px; side by side on wider screens as before --}}
            <div class="flex w-full flex-col-reverse gap-2 sm:w-auto sm:flex-row sm:flex-wrap sm:items-center">
                <div class="relative">
                    <button type="button" id="tool-download" class="{{ $closedFarm ? 'btn-primary' : 'btn-secondary' }} w-full gap-1.5" aria-haspopup="menu" aria-expanded="false" aria-controls="tool-download-menu" disabled><x-icon name="download" class="h-4 w-4" />{{ __('toolpage.download') }}<x-icon name="chevron-down" class="h-4 w-4" /></button>
                    <div id="tool-download-menu" role="menu" class="absolute bottom-full right-0 z-20 mb-2 hidden w-72 rounded-xl border border-line bg-card p-1 text-sm shadow-sm"></div>
                </div>
                {{-- share the result: the phone's share sheet, else the link copied (Stage.shareable; docs/AN.md §12) --}}
                {{-- the model coloured in the paint tool (file.paint_url): a figure, its pedestal and the name each in its own colour (Roman, 24 Nov 2026) --}}
                <a id="tool-paint" href="{{ route('tools') }}" class="btn-secondary w-full gap-1.5 sm:w-auto" hidden><x-icon name="palette" class="h-4 w-4" />{{ __('paint.calc.link') }}</a>
                <button type="button" id="tool-share" class="btn-secondary w-full gap-1.5 sm:w-auto" hidden data-copied="{{ __('toolpage.share.copied') }}"><x-icon name="share" class="h-4 w-4" />{{ __('toolpage.share') }}</button>
                {{-- a second action beside the main one, for a page that needs to say "this is stale, do that" (Stage.secondary: the
                     figure pages after a change that needs a new model, 15 Nov 2026); the phone has its copy in the bar below --}}
                <button type="button" data-again class="btn-secondary w-full gap-1.5 sm:w-auto max-lg:hidden" hidden></button>
                {{-- on a phone the way on is the bar fixed to the bottom (x-action-bar below), which mirrors this button; the button itself stays for lg --}}
                @unless($closedFarm)<span class="max-lg:hidden lg:contents"><button type="button" id="tool-go" class="btn-primary gap-1.5" disabled><span id="tool-go-label">@hasSection('go-label')@yield('go-label')@else{{ \App\Support\NextStep::text('param.go', [], $tool) }}@endif</span><x-icon name="arrow-right" class="h-4 w-4" /></button></span>@endunless
            </div>
            {{-- where we deliver and from how much ("+ doprava od 99 Kč · posíláme jen do zemí EU"): the order page added 99 Kč nobody
                 expected (Roman, 8 Dec 2026), and more than half of the visitors ChatGPT sent to an order were from countries we do not
                 deliver to and learned it nowhere (27 Dec 2026, docs/AN.md §29.3). Written for Czechia; tool_page.ts puts the visitor's
                 own country in (site/visitor_country.ts), or says that we do not deliver there. The phone's bar repeats the line --}}
            @php
                $ships = $next === \App\Support\NextStep::FARM ? app(\App\Domain\Farm\Shipping::class) : null;
                $shipFrom = $ships?->cheapestHome(\App\Support\Currency::current());
            @endphp
            @if($shipFrom)
                <p id="tool-go-shipping" class="w-full text-xs text-ink sm:text-right" data-from="{{ __('toolpage.shipping_from', ['price' => $shipFrom->format()]) }}"
                    data-to="{{ __('toolpage.shipping_to') }}" data-elsewhere="{{ __('toolpage.shipping_elsewhere') }}" data-countries="{{ json_encode($ships->cheapestByCountry(\App\Support\Currency::current()), JSON_UNESCAPED_UNICODE) }}">{{ __('toolpage.shipping_from', ['price' => $shipFrom->format()]) }} · {{ __('toolpage.shipping_eu') }}</p>
            @endif
            <p data-again-why class="w-full text-xs text-ink max-lg:hidden" hidden></p>
            <p class="w-full text-xs text-muted">@hasSection('price-note')@yield('price-note')@else{{ \App\Support\NextStep::text('param.go.hint', [], $tool) }}@endif</p>
            {{-- "send me my bust": a visitor without an account keeps his model from a photo by e-mail, the link only, never the
                 file (App\Models\ModelLead; shown by Stage.fileResult when the file says keep_url) --}}
            <form id="tool-keep" class="w-full rounded-lg bg-slate-50 p-3 text-sm" hidden novalidate data-sent="{{ __('keep.sent') }}" data-failed="{{ __('keep.failed') }}">
                <label for="tool-keep-email" class="block text-ink">{{ __('keep.lead') }}</label>
                <div class="mt-1 flex gap-2"><input id="tool-keep-email" name="email" type="email" required maxlength="190" autocomplete="email" placeholder="{{ __('keep.email') }}" class="field !mt-0 min-w-0 flex-1 text-sm"><button type="submit" class="btn-secondary !min-h-11 px-3 text-sm">{{ __('keep.send') }}</button></div>
                <label class="mt-2 flex items-start gap-2 text-xs text-ink"><input type="checkbox" name="remind" value="1" class="mt-0.5 h-4 w-4 shrink-0 accent-action">{{ __('keep.remind') }}</label>
                <p class="mt-1 text-xs text-muted">{{ __('keep.consent') }}</p>
                <p class="mt-1 text-xs" data-keep-msg aria-live="polite"></p>
            </form>
            {{-- the farm is paused: said where the page promises a print with us (only to visitors the farm is offered to) --}}
            @if($next === \App\Support\NextStep::FARM)@include('farm._pause', ['class' => 'w-full'])@endif
        </div>
        @hasSection('stage')<div class="flex min-w-0 flex-col gap-3 max-lg:order-2 lg:contents">@yield('stage')</div>@endif
    </div>
</div>
@if($printSamples)
    @include('tools._print_samples')
@endif
{{-- a phone: the way on in a bar fixed to the bottom, the status of the model as its second line (components/action-bar, docs/AN.md §18) --}}
{{-- one button only, over the whole width: after a change of the design it is that change (ToolPage.secondary); no line of
     the model's size beside it, the viewer card says it (Roman, iPhone 17, 28 Nov 2026) --}}
{{-- a tool that names a price (`barPrice` = the id of the element it stands in: the part's range from the estimate) shows it in the bar beside
     the button; once the button itself says it ("Objednat za X") the number is not repeated and the button takes the whole bar (data-bar-auto,
     site/sticky.ts). One wording on every tool: "Objednat za X" with a known price, "Objednat tisk" without (docs/AN.md §29) --}}
@if($closedFarm)
{{-- a closed farm: no bar, the download in the card is the way on (the phone shows it there) --}}
@elseif(! empty($barPrice))<x-action-bar for="tool-go" :price="$barPrice" sub="tool-go-shipping" class="lg:hidden" data-bar-auto />@else<x-action-bar for="tool-go" sub="tool-go-shipping" class="action-bar-solo lg:hidden" />@endif
@include('partials.exit_survey', ['page' => $tool])
{{-- Maty, the guide of the pet figurine (docs/AN.md §30): only on its page, only with the switch on (the partial decides) --}}
@if($tool === 'pet')@include('partials.maty', ['page' => 'pet'])@endif
@endsection
