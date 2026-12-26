@php
    $family = $family ?? null;
    $place = $place ?? [];
    $integer = fn (array $f) => $f[3] === 1;
    $unit = fn (string $k) => in_array($k, ['rows', 'cols', 'count', 'ribs', 'colors_n', 'bg_strength', 'spikes', 'links', 'soften'], true) ? '' : (in_array($k, ['angle', 'twist'], true) ? '°' : (in_array($k, ['flute', 'contrast', 'brightness', 'saturation', 'eye_pos', 'text_size', 'text_y', 'darkness'], true) ? '%' : 'mm'));
    $unitOf = $unit;
    $unit = fn (string $k) => ['density' => '', 'portrait_scale' => '×', 'portrait_turn' => '°', 'detail' => '%', 'trim' => '%', 'cutout_size' => '%', 'motif_size' => '%', 'waists' => '', 'waist_at' => '%', 'waist' => '%', 'head' => 'cm', 'deco' => '%', 'tilt' => '°'][$k] ?? $unitOf($k);
    $i18n = collect(['param.working', 'param.failed', 'param.preview_failed', 'param.too_fast', 'param.text_required', 'param.estimate', 'param.outer', 'param.inner', 'param.cell', 'param.slot', 'param.hole', 'param.hole.remove', 'param.creating', 'param.too_many_holes',
        'param.wall.front', 'param.wall.back', 'param.wall.left', 'param.wall.right', 'param.shape.circle', 'param.shape.rect', 'param.hole.w', 'param.hole.d', 'param.hole.h', 'param.hole.x', 'param.hole.z',
        'param.part.body', 'param.part.body.box', 'param.part.lid', 'param.part.all', 'param.part.saucer', 'param.part.handle', 'param.part.stand', 'param.part.imprint', 'param.part.cut', 'param.part.body.logo', 'param.part.stand.logo', 'param.part.body.notes', 'param.part.stand.notes', 'param.part.stripe', 'param.part.body.phone_stand', 'param.part.stand.phone_stand', 'param.part.stripe.phone_stand', 'param.part.body.hair_tie', 'param.part.stand.hair_tie', 'param.part.post.hair_tie', 'param.part.body.candle_stand', 'param.part.stand.candle_stand', 'param.part.body.vase', 'param.part.body.stamp', 'param.part.body.qr', 'param.part.body.lightbox', 'param.need.glue_optional', 'param.part.tray', 'param.part.bin', 'param.bom', 'param.bom.line', 'param.unit', 'param.bins.free', 'param.bins.pick_end', 'param.bins.taken', 'param.bins.bin', 'param.bins.empty',
        'color.white', 'color.black', 'color.grey', 'color.brown', 'color.red', 'color.blue', 'color.green', 'color.yellow', 'color.orange', 'param.part.face', 'param.part.diffuser', 'param.part.back', 'param.part.plate', 'param.part.text', 'param.part.stamp', 'param.bridges', 'param.lightbox.led', 'param.need.led_strip8', 'param.need.led_strip10', 'param.need.led_module', 'param.need.usb_power', 'param.need.tape', 'param.view', 'param.artwork.uploading', 'param.artwork.failed', 'param.artwork.remove',
        'param.papel.ties', 'param.insert.things', 'param.cup.pocket', 'param.beads.count', 'param.part.body.beads', 'param.part.text.beads', 'param.need.liner', 'param.fits', 'param.need.glue', 'param.needs', 'param.qr.facts', 'param.saucer'])->mapWithKeys(fn ($k) => [$k => __($k)])->all();
    $i18n += \App\Support\CalculatorTexts::partNamesOf($kind);
    // the warnings are not listed by hand: every one that has a text is handed over (the vase once said "param.warn.thin_flutes")
    // a tool that is a picture tool only while a choice says so (the sign whose style is picture) gets the texts of the family too
    $asShape = $family === 'shape' || (\App\Domain\Tools\ParametricGenerator::FAMILY_WHEN[$kind][1] ?? null) === 'shape';
    $i18n += \App\Support\WarningTexts::forPage($kind, $asShape ? 'shape' : $family);
    if ($asShape) {
        // the picture in colours: its list of colours, the notes on how it prints, the eyelet
        $i18n += collect(['part.body', 'part.rim', 'part.color', 'colors.share', 'colors.up', 'colors.down', 'colors.merge', 'colors.merge.into', 'colors.split', 'colors.found', 'colors.picture', 'print.one', 'print.swap1', 'print.swap', 'print.many', 'print.multi', 'print.plate', 'print.plate.many',
            'eyelet.drag', 'eyelet.top', 'each', 'pair', 'part.icing', 'thickened', 'magnet.fact', 'chain.fact', 'ribbon.fact', 'pockets.grid', 'pockets.holes', 'pin.fact', 'stand.fact',
            // a part may be called by what it is in this tool (the plate of a gingerbread is "the gingerbread")
            ...array_filter(['part.body.'.$kind, 'part.color_1.'.$kind], fn ($k) => \Illuminate\Support\Facades\Lang::has('param.shape.'.$k))])->mapWithKeys(fn ($k) => ['shape.'.$k => \App\Support\NextStep::text(\Illuminate\Support\Facades\Lang::has('param.shape.'.$k.'.'.$kind) ? 'param.shape.'.$k.'.'.$kind : 'param.shape.'.$k)])->all();
    }
    if ($kind === 'papel') {
        // the portrait: its two parts, what the frame in the preview says while it is dragged
        $i18n += collect(['part.body.papel', 'part.details.papel', 'papel.swap', 'papel.one', 'papel.place.at', 'papel.place.size'])
            ->mapWithKeys(fn ($k) => ['param.'.$k => \App\Support\NextStep::text('param.'.$k)])->all();
    }
    if ($kind === 'compose') {
        $i18n += collect(['layer.text', 'layer.art', 'layer.shape', 'layer.up', 'layer.down', 'layer.hide', 'layer.show', 'layer.copy', 'layer.remove', 'limit', 'empty', 'unit'])->mapWithKeys(fn ($k) => ['compose.'.$k => __('param.compose.'.$k)])->all();
    }
    if ($kind === 'cookie') {
        $i18n += collect(['draw', 'draw.on', 'count', 'hint', 'limit', 'stroke', 'stroke.move', 'stroke.remove', 'nib.round', 'nib.flat', 'nib.dots', 'nib.candy', 'nib.sprinkles'])->mapWithKeys(fn ($k) => ['cookie.'.$k => __('param.cookie.'.$k)])->all();
    }
    // decorations: a text, a relief from a photo or a logo on a face of the product, the same panel in every tool that takes them
    $decorated = in_array($kind, \App\Domain\Tools\ParametricGenerator::DECOR, true) && ($kind !== 'compose' || ($tool ?? $kind) === 'keychain');
    if ($decorated) {
        $i18n += collect(['kind.text', 'kind.photo', 'kind.logo', 'empty', 'limit', 'remove', 'line', 'line.add', 'font', 'photo.choose', 'photo.change', 'photo.hint', 'logo.choose', 'logo.change',
            'face', 'face.front', 'face.back', 'mode', 'mode.raised', 'mode.engraved', 'mode.flush', 'frame', 'frame.circle', 'frame.rect', 'size', 'x', 'y', 'turn', 'depth', 'contrast', 'smooth', 'invert',
            'color', 'color.same', 'color.clear', 'note.sunk', 'note.inlaid', 'note.turned', 'note.cap', 'note.flush', 'note.back_only',
            // round 2: the background of a photo, the texts in the first step, the side on show and the drag in the preview
            'background.keep', 'background.working', 'background.failed', 'background.hint', 'color.relief', 'text.more', 'text.lead', 'empty.pictures', 'drag.hint', 'side', 'side.front', 'side.back', 'print.many', 'print.plate', 'print.swap'])->mapWithKeys(fn ($k) => ['decor.'.$k => __('param.decor.'.$k)])->all();
        $i18n['param.part.decor'] = __('param.part.decor');
        if ($kind === 'charm') {
            $i18n += collect(trans('charm'))->mapWithKeys(fn ($text, $key) => ['charm.'.$key => $text])->all();
            $i18n['decor.text.more'] = __('charm.backText');
            $i18n['decor.text.lead'] = __('param.decor.text.lead.charm');      // its front is the picture or the name
        }
    }
    if ($kind === 'qr_keychain') {
        $i18n['param.part.qr'] = __('param.part.qr');
        $i18n += collect(['fact', 'side', 'side.front', 'side.back', 'url.result'])->mapWithKeys(fn ($k) => ['qrk.'.$k => __($k === 'url.result' ? 'param.qr.url.result' : 'param.qr_keychain.'.$k)])->all();
    }
    if ($kind === 'qr') {
        // the address the code will open as the form reads it, the password's show/hide button
        $i18n += collect(['url.result', 'password.show', 'password.hide'])->mapWithKeys(fn ($k) => ['param.qr.'.$k => __('param.qr.'.$k)])->all();
    }
    // a text may be written for one tool, for its family (pendant, earrings… are all "shape") or for every tool
    $tr = function (string $prefix, string $k) use ($kind, $family): string {
        foreach (array_filter([$kind, $family]) as $owner) {
            if (\Illuminate\Support\Facades\Lang::has('param.'.$prefix.'.'.$owner.'.'.$k)) {
                return __('param.'.$prefix.'.'.$owner.'.'.$k);
            }
        }

        return __('param.'.$prefix.'.'.$k);
    };
    $own = fn (string $k) => \Illuminate\Support\Facades\Lang::has('param.'.$kind.'.'.$k) || ! $family ? 'param.'.$kind.'.'.$k : 'param.'.$family.'.'.$k;
    $label = fn (string $k) => $tr('f', $k);
    $at = fn (string $k, string $default) => $place[$k] ?? $default;      // the section a field, flag or choice is shown in
    $palette = $config['colors'];
    // a colour field starts at a colour, never at a spool: the built-in name of its first option as the colour it stands for
    $spool = fn (string $name) => $palette['named'][$name] ?? $name;
    $colorChoices = collect($choices)->filter(fn ($o, $k) => \App\Domain\Tools\ParametricGenerator::isColor($k));
    // where the eyelet hangs (a charm's: on top, or by `eye_pos`) is the eyelet's own control under the sizes, not a choice of the first step
    $plainChoices = collect($choices)->reject(fn ($o, $k) => \App\Domain\Tools\ParametricGenerator::isColor($k) || $k === 'eye_at');
    $hasInput = $presets || $texts || $artwork || $plainChoices->isNotEmpty();
    $sections = array_filter([
        'input' => $hasInput ? __('toolpage.section.input') : null,
        'size' => __('toolpage.section.size'),
        'colors' => __('toolpage.section.colors'),
    ]);     // the last step, the material and the number of pieces, is the page's own (tools/page.blade.php)
    if ($decorated) {
        // the step "Decoration" comes right after what the product is made from
        $sections = array_merge(array_slice($sections, 0, $hasInput ? 1 : 0, true), ['decor' => __('param.decor.title')], array_slice($sections, $hasInput ? 1 : 0, null, true));
    }
    // Both sides stay visible. Only fine adjustments and material belong in the fold.
    $foldMore = $kind === 'charm' && $decorated;
    // steps only this tool has (ParametricGenerator::SECTIONS: id → the step it follows), and its own names for the common ones
    $extra = \App\Domain\Tools\ParametricGenerator::SECTIONS[$kind] ?? [];
    if ($extra) {
        $ordered = [];
        foreach ($sections as $id => $title) {
            $ordered[$id] = \Illuminate\Support\Facades\Lang::has('param.'.$kind.'.step.'.$id) ? __('param.'.$kind.'.step.'.$id) : $title;
            foreach (array_keys($extra, $id, true) as $step) {
                $ordered[$step] = __('param.'.$kind.'.step.'.$step);
            }
        }
        $sections = $ordered;
    }
    if ($foldMore) {
        $sections = ['input' => __('charm.front'), 'decor' => __('charm.back')] + $sections;
        $navSections = ['input' => __('param.decor.face.front'), 'decor' => __('param.decor.face.back')] + $sections;
    }
    $firsts = (array) (\App\Domain\Tools\ParametricGenerator::FIRST[$kind] ?? []);      // the choices the first step opens with
    // fields, flags and choices that belong to one choice only: the script hides them for the others
    $whenOf = fn (string $key) => isset($when[$key]) ? 'data-when="'.e($when[$key][0].'='.implode(',', $when[$key][1])).'"' : '';
    // which wall of the model a size moves when it is dragged in the viewer (x width, y depth, z height)
    $handles = \App\Domain\Tools\ParametricGenerator::HANDLES[$kind] ?? [];
    // which section a warning of the tool belongs to; everything else is about the size
    $warnAt = ['stand_cutout_small' => 'input', 'stand_cutout_fine' => 'input', 'stand_silhouette_thin' => 'input', 'stand_silhouette_low' => 'size', 'portrait_fine' => 'input', 'portrait_whole' => 'input', 'cup_narrow' => 'input', 'thin_lines' => 'input', 'outlines_ignored' => 'input', 'missing_chars' => 'input', 'separate_pieces' => 'input', 'floating_pieces' => 'input', 'pieces_tied' => 'input', 'letters_tied' => 'input', 'qr_one_color' => 'colors', 'qr_low_contrast' => 'colors', 'qr_inverted' => 'colors',
        'decor_bed_face' => 'decor', 'decor_text_small' => 'decor', 'decor_clipped' => 'decor', 'decor_thin' => 'decor', 'decor_no_cutout' => 'decor'];
    $folded = \App\Domain\Tools\ParametricGenerator::FOLDED;
    $fieldsAt = fn (string $section) => collect($fields)->filter(fn ($f, $k) => $at($k, 'size') === $section);
    // the numbers a choice of the first step writes (a straw's diameter by its kind) stand right under that choice
    $filledBy = fn (string $choice) => collect($fieldsAt('input'))->filter(fn ($f, $k) => collect($fills[$choice] ?? [])->contains(fn ($v) => array_key_exists($k, $v)));
    $filled = collect($fills)->keys()->filter(fn ($c) => $at($c, 'input') === 'input')->flatMap(fn ($c) => $filledBy($c)->keys())->all();
    $flagsAt = fn (string $section) => collect($flags)->filter(fn ($flag) => $at($flag, 'size') === $section);
    // "describe what it should look like": the tools that have a designer (config/tools.php `design`), for who may use it
    $design = \App\Domain\Tools\DesignAgent::opensFor(auth()->user(), $tool ?? $kind);
    $designText = fn (string $k) => \Illuminate\Support\Facades\Lang::has('param.design.'.($tool ?? $kind).'.'.$k) ? __('param.design.'.($tool ?? $kind).'.'.$k) : (\Illuminate\Support\Facades\Lang::has('param.design.'.$k) ? __('param.design.'.$k) : null);
    if ($design) {
        $i18n += collect(['working', 'unmet', 'limit', 'failed', 'chars'])->mapWithKeys(fn ($k) => ['param.design.'.$k => __('param.design.'.$k)])->all();
    }
@endphp

@extends('tools.page', ['tool' => $tool ?? $kind, 'module' => 'param', 'lead' => $foldMore ? __('charm.lead') : __('param.'.($tool ?? $kind).(($quickForm ?? null) === true ? '.lead_form' : '.lead')), 'sections' => $sections, 'available' => $available])

@if($kind === 'charm' && (\App\Domain\Farm\ProductPrice::shown() || app(\App\Domain\Farm\CharmPrice::class)->forPage()))
    {{-- with a band price the sentence under the button must be true for it: the price is the print's, shipping is added in the order
         (param.ts shows the second one while a band prices the piece, the first one over the last band) --}}
    @section('price-note')<span data-hint-plain>{{ \App\Support\NextStep::text('param.go.hint', [], $tool ?? $kind) }}</span><span data-hint-priced hidden>{{ __('param.go.hint.priced') }}</span>@endsection
@endif
@if($kind === 'charm' && \App\Support\NextStep::direct($tool ?? $kind))
    {{-- the main button: "Order for X" once a band prices the piece (param.ts), else the word of every tool, "Continue"
         (NextStep::text('param.go') in tools/page.blade.php; docs/AN.md §29) --}}
    @php $i18n += ['param.go.buy' => __('param.go.buy')]; @endphp
@endif

@push('head')
<script>
    window.MP_PARAM = {
        kind: @json($kind),
        family: @json($family),
        familyWhen: @json(isset(\App\Domain\Tools\ParametricGenerator::FAMILY_WHEN[$kind]) ? ['rule' => \App\Domain\Tools\ParametricGenerator::FAMILY_WHEN[$kind][0], 'family' => \App\Domain\Tools\ParametricGenerator::FAMILY_WHEN[$kind][1]] : null),
        sample: @json($sample ?? null),
        preset: @json($preset ?? null),
        captioned: @json($captioned ?? false),
        preview: @json(route('api.tools.param.preview')),
        create: @json(route('api.tools.param')),
        design: @json($design ? ['url' => route('api.tools.design'), 'tool' => $tool ?? $kind] : null),
        decor: {{ \Illuminate\Support\Js::from($decorated ? ['max' => \App\Domain\Tools\ParametricGenerator::MAX_DECOR, 'line' => \App\Domain\Tools\ParametricGenerator::DECOR_LINE, 'fonts' => array_map(fn ($f) => $f[1], $fonts ?? []), 'depth' => \App\Domain\Tools\ParametricGenerator::DECOR_DEPTH, 'fields' => \App\Domain\Tools\ParametricGenerator::DECOR_FIELDS] : null) }},
        home: @json(route('home')),
        presets: {{ \Illuminate\Support\Js::from($presets) }},
        fills: {{ \Illuminate\Support\Js::from($fills) }},
        @if($kind === 'charm' && ($charmPrices = app(\App\Domain\Farm\CharmPrice::class)->forPage()))charmPrices: {{ \Illuminate\Support\Js::from($charmPrices) }},@endif
        artworkUrl: @json(route('api.tools.artwork')),
        files: @json(url('/api/files')),
        from: @json(request('from')),
        config: {{ \Illuminate\Support\Js::from(\Illuminate\Support\Arr::except($config, ['colors'])) }},
        locale: @json(app()->getLocale()),
        handles: {{ \Illuminate\Support\Js::from($handles) }},
        warnAt: {{ \Illuminate\Support\Js::from($warnAt) }},
        i18n: {{ \Illuminate\Support\Js::from($i18n) }},
    };
</script>
@endpush

@section('stage')
@if($foldMore)
    {{-- the machine refused the design (param.ts showError): said at once, with the way that costs nobody's time: our own model --}}
    <div id="charm-refused" class="note-warn hidden text-sm" role="alert">
        <p data-reason class="font-medium"></p>
        <p>{{ __('param.charm.refused') }}</p>
        <p class="mt-1"><a href="{{ route('home') }}" class="font-medium text-ink underline underline-offset-4">{{ __('param.charm.refused.upload') }}</a></p>
    </div>
@endif
    <div id="param-bom" class="card hidden p-4 text-sm"></div>
    @if($foldMore)
        <p class="text-xs text-muted"><span id="charm-print"></span> {{ __('charm.ring') }}</p>
    @else
        <p class="text-xs text-muted">{{ \App\Support\NextStep::text($own('tip')) }}</p>
    @endif
@endsection

@section('panel')
<form id="param-form" novalidate>
    {{-- 1 · what it is made from: a preset to start with, the text, the picture, the kind of thing --}}
    @if($hasInput)
    <x-tool-section id="input" :title="$sections['input']">
        @foreach(array_intersect($firsts, $plainChoices->keys()->all()) as $first)
            {{-- what is made of the picture comes before the picture: the rest of the step depends on it --}}
            <fieldset>
                <legend class="lbl">{{ $tr('c', $first) }}</legend>
                <div class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                    @foreach($plainChoices[$first] as $i => $o)
                        @include('tools._choice', ['key' => $first])
                    @endforeach
                </div>
                @if(\Illuminate\Support\Facades\Lang::has('param.c.'.$kind.'.'.$first.'.hint'))<p class="hint mt-1 !text-xs">{{ __('param.c.'.$kind.'.'.$first.'.hint') }}</p>@endif
            </fieldset>
        @endforeach
        @if($presets && !$foldMore)
            <fieldset>
                <legend class="lbl">{{ \Illuminate\Support\Facades\Lang::has('param.presets.'.$kind) ? __('param.presets.'.$kind) : __('param.presets') }}</legend>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    @foreach($presets as $key => $values)
                        {{-- a tool may word its starts itself (the charm: "From a picture", "With a name"): param.preset.<tool>.<start> --}}
                        <button type="button" class="chip !py-1" data-preset="{{ $key }}">{{ \Illuminate\Support\Facades\Lang::has('param.preset.'.$kind.'.'.$key) ? __('param.preset.'.$kind.'.'.$key) : __('param.preset.'.$key) }}</button>
                    @endforeach
                </div>
            </fieldset>
        @endif

        @if($foldMore)
            <fieldset>
                <legend class="lbl">{{ __('charm.style') }}</legend>
                <div class="mt-1 grid grid-cols-2 gap-1.5">
                    @foreach(['raised', 'flush'] as $finish)
                        <label class="tool-choice justify-center"><input type="radio" name="charm-front" value="{{ $finish }}" class="sr-only" @checked($finish === 'raised')>{{ __('charm.'.$finish) }}</label>
                    @endforeach
                </div>
                <input type="checkbox" hidden data-flag="flush">
                <p id="charm-front-info" class="hint mt-2" role="status" hidden></p>
            </fieldset>
        @endif
        @if($family === 'shape' && $artwork)
            {{-- the picture comes first here: the three ways to one (upload, the library, my pictures), then what is done with it --}}
            <fieldset>
                <legend class="lbl">{{ __('param.shape.picture') }}</legend>
                <div class="mt-2 flex items-start gap-3">
                    <span id="param-artwork-thumb" class="hidden h-24 w-24 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-line bg-white p-1.5"></span>
                    <div class="min-w-0">
                        <button type="button" id="param-artwork-open" class="btn-quiet !min-h-10 gap-1.5 !px-3 !py-2 text-sm"><x-icon name="image" class="h-4 w-4" />{{ __('toolpage.artwork.choose') }}</button>
                        <p id="param-artwork-state" class="mt-1 text-sm text-muted" aria-live="polite"></p>
                    </div>
                </div>
                <p class="hint mt-1 !text-xs">{{ __('param.shape.picture.hint') }}</p>
                {{-- data-intake-photo: the field the home page's router hands its photo to (resources/js/calc/intake_preload.ts) --}}
                <input id="param-artwork" data-intake-photo type="file" accept=".svg,image/svg+xml,image/png,image/jpeg,image/webp" class="sr-only" tabindex="-1" aria-hidden="true">
            </fieldset>
            @foreach($flagsAt('input') as $flag)
                <label class="flex items-start gap-3 text-sm text-ink" {!! $whenOf($flag) !!}>
                    <input data-flag="{{ $flag }}" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array($flag, $flagsOn, true))>
                    <span><span class="font-medium">{{ $tr('flag', $flag) }}</span><br><span class="text-muted">{{ $tr('flag', $flag.'.hint') }}</span></span>
                </label>
            @endforeach
            <div class="grid gap-3">
                @foreach($fieldsAt('input') as $key => $f)
                    @continue(in_array($key, $folded, true) || in_array($key, $filled, true))
                    @include('tools._num', ['key' => $key, 'f' => $f, 'label' => $label($key), 'unit' => $unit($key), 'when' => $whenOf($key)])
                @endforeach
            </div>
            @unless($foldMore)
            <details class="text-sm" id="shape-adjust">
                <summary class="cursor-pointer font-medium text-ink underline decoration-line underline-offset-4">{{ __('param.shape.adjust') }}</summary>
                <div class="mt-3 grid gap-3">
                    @foreach($fieldsAt('input') as $key => $f)
                        @continue(! in_array($key, $folded, true))
                        @include('tools._num', ['key' => $key, 'f' => $f, 'label' => $label($key), 'unit' => $unit($key), 'when' => $whenOf($key)])
                    @endforeach
                </div>
            </details>
            @endunless
        @endif

        @php ob_start(); @endphp
        @if($texts || ($artwork && $family !== 'shape'))
            {{-- (the phone stand takes a picture only for a shape cut out of its rest or for the silhouette type) --}}
            <fieldset @if($kind === 'phone_stand') data-when="cutout=shape|style=silhouette" @endif>
                <legend class="lbl">{{ __($own('content')) }}</legend>
                <div class="mt-2 grid gap-3">
                    @foreach($texts as $key => $t)
                        {{-- a field of one kind of content only (the QR sign's address, network or text) folds away for the others --}}
                        <label class="text-sm font-medium text-ink" {!! $whenOf($key) !!}>{{ $tr('t', $key) }}
                            @if($key === 'password')
                                {{-- a network's password: hidden as typed, shown on request, never offered by the browser --}}
                                <span class="mt-1 flex items-center gap-2"><input data-text="{{ $key }}" type="password" maxlength="{{ $t[0] }}" value="{{ $t[2] }}" class="field !mt-0 min-w-0 flex-1" autocomplete="off" autocapitalize="off" spellcheck="false"><button type="button" class="btn-quiet !min-h-10 shrink-0 !px-3 !py-2 text-sm" data-reveal="{{ $key }}" aria-pressed="false">{{ __('param.'.$kind.'.password.show') }}</button></span>
                            @else
                                <input data-text="{{ $key }}" maxlength="{{ $t[0] }}" value="{{ $t[2] }}" @if($t[1]) required data-req @if(isset(\App\Domain\Tools\ParametricGenerator::TEXT_OPTIONAL_WHEN[$kind])) data-optional-when="{{ \App\Domain\Tools\ParametricGenerator::TEXT_OPTIONAL_WHEN[$kind] }}" @endif @endif class="field" @if(in_array($key, ['url', 'ssid'], true)) autocapitalize="off" spellcheck="false" @endif @if($key === 'url') inputmode="url" @endif @if($key === 'ssid') autocomplete="off" @endif>
                            @endif
                            @if(\Illuminate\Support\Facades\Lang::has('param.'.$kind.'.'.$key.'.hint'))<span class="hint mt-1 block !text-xs font-normal">{{ __('param.'.$kind.'.'.$key.'.hint') }}</span>@endif
                            @if($key === 'url' && in_array($kind, ['qr', 'qr_keychain'], true))<span class="hint mt-1 block !text-xs font-normal" id="qr-url-result" hidden></span>@endif
                        </label>
                    @endforeach
                </div>
                @if($kind !== 'qr' && $texts)
                    {{-- symbols the typefaces can draw: a click writes one where the cursor is. Drawn in the tool's own symbol
                         face (engines/fonts/NotoEmoji, the one the model is made from), not as the system's colour emoji. --}}
                    <div id="param-symbols" class="mt-2 flex flex-wrap items-center gap-1" role="group" aria-label="{{ __('param.symbols') }}">
                        <span class="mr-1 text-xs text-muted">{{ __('param.symbols') }}</span>
                        @foreach(['♥', '★', '☺', '♪', '✿', '☀', '☾', '✓', '🐾', '🎂', '🎄', '🎁', '👑', '⚽', '🚀', '🦋', '🐱', '🐶', '🌸'] as $symbol)
                            <button type="button" data-symbol="{{ $symbol }}" class="tool-symbol">{{ $symbol }}</button>
                        @endforeach
                    </div>
                @endif
                @if($artwork && $family !== 'shape')
                    {{-- a picture instead of the text: upload, our library of silhouettes, or one uploaded before --}}
                    {{-- a tool about a photo takes it right here (its own block); the window with the library stays one button away --}}
                    @includeIf('tools._'.$kind.'_upload')
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <button type="button" id="param-artwork-open" class="btn-quiet !min-h-10 gap-1.5 !px-3 !py-2 text-sm" @if(\Illuminate\Support\Facades\Lang::has('param.'.$kind.'.library')) data-label="{{ __('param.'.$kind.'.library') }}" @endif><x-icon name="image" class="h-4 w-4" />{{ \Illuminate\Support\Facades\Lang::has('param.'.$kind.'.library') ? __('param.'.$kind.'.library') : __('toolpage.artwork.choose') }}</button>
                        <span id="param-artwork-thumb" class="hidden h-10 w-10 items-center justify-center overflow-hidden rounded-lg border border-line bg-white p-1"></span>
                        <p id="param-artwork-state" class="text-sm text-muted" aria-live="polite"></p>
                    </div>
                    <p class="hint mt-1 !text-xs">{{ __(\Illuminate\Support\Facades\Lang::has('param.'.$kind.'.artwork.hint') ? 'param.'.$kind.'.artwork.hint' : 'param.artwork.hint') }}</p>
                    {{-- data-intake-photo: the home page's router hands its picture here too (the cookie cutter; a sign gets none, IntakeRouter::TOOLS input = text) --}}
                    <input id="param-artwork" data-intake-photo type="file" accept=".svg,image/svg+xml,image/png,image/jpeg,image/webp" class="sr-only" tabindex="-1" aria-hidden="true">
                @endif
            </fieldset>
        @endif
        @php $textsHtml = ob_get_clean(); @endphp
        @unless($foldMore){!! $textsHtml !!}@endunless
        @if($kind === 'qr')
            {{-- a tick of the input step after the fields it goes with (the hidden network; the picture tools draw theirs above) --}}
            @foreach($flagsAt('input') as $flag)
                <label class="flex items-start gap-3 text-sm text-ink" {!! $whenOf($flag) !!}>
                    <input data-flag="{{ $flag }}" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array($flag, $flagsOn, true))>
                    <span><span class="font-medium">{{ $tr('flag', $flag) }}</span><br><span class="text-muted">{{ $tr('flag', $flag.'.hint') }}</span></span>
                </label>
            @endforeach
        @endif

        @if($extra)
            {{-- a tool with steps of its own: its block for this step (the two small pictures of a portrait), then what it placed here --}}
            @includeIf('tools._'.$kind.'_input')
            @include('tools._placed', ['step' => 'input'])
        @endif

        @if($kind === 'compose')
            {{-- the layers of a composition, from the bottom up (the list shows the top one first, as they lie), and the fields of the chosen one --}}
            <fieldset class="min-w-0">
                <legend class="lbl">{{ __('param.compose.layers') }}</legend>
                <p class="hint !text-xs">{{ __('param.compose.hint') }}</p>
                <div id="compose-layers" class="mt-2 space-y-1"></div>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    @foreach(['text', 'art', 'shape'] as $add)
                        <button type="button" class="chip !py-1 text-sm" data-add-layer="{{ $add }}">+ {{ __('param.compose.add.'.$add) }}</button>
                    @endforeach
                </div>
                <div id="compose-edit" class="mt-3 hidden space-y-3 rounded-lg border border-line bg-slate-50 p-3">
                    <label class="block text-sm font-medium text-ink" data-layer-for="text">{{ __('param.compose.text') }}
                        <input id="compose-text" maxlength="40" class="field">
                    </label>
                    <label class="block text-sm font-medium text-ink" data-layer-for="text">{{ __('param.c.typeface') }}
                        <select id="compose-font" class="field">
                            @foreach($fonts ?? [] as $face => $font)<option value="{{ $face }}">{{ $font[1] }}</option>@endforeach
                        </select>
                    </label>
                    <div class="flex items-center gap-2" data-layer-for="art">
                        <button type="button" id="compose-art" class="btn-quiet !min-h-10 gap-1.5 !px-3 !py-2 text-sm"><x-icon name="image" class="h-4 w-4" />{{ __('toolpage.artwork.change') }}</button>
                        <span id="compose-art-name" class="min-w-0 truncate text-sm text-muted"></span>
                    </div>
                    <label class="block text-sm font-medium text-ink" data-layer-for="shape">{{ __('param.compose.shape') }}
                        <select id="compose-shape" class="field">
                            @foreach($layerShapes ?? [] as $shape)<option value="{{ $shape }}">{{ __(\Illuminate\Support\Facades\Lang::has('param.o.sign.'.$shape) ? 'param.o.sign.'.$shape : 'param.compose.shape.'.$shape) }}</option>@endforeach
                        </select>
                    </label>
                    <div class="tool-swatch-row">
                        <button type="button" class="tool-swatch" id="compose-color" aria-label="{{ __('toolpage.color.pick') }}"></button>
                        <span class="min-w-0 text-sm"><span class="block font-medium text-ink">{{ __('param.compose.color') }}</span><span class="block truncate text-muted" id="compose-color-name"></span></span>
                    </div>
                    @foreach(['w' => [5, 250, 1], 'x' => [-150, 150, 0.5], 'y' => [-150, 150, 0.5], 'turn' => [-180, 180, 1]] as $slide => [$lo, $hi, $by])
                        <label class="block text-sm font-medium text-ink">{{ __('param.compose.'.$slide) }}
                            <span class="mt-1 flex items-center gap-3"><input type="range" data-layer-slide="{{ $slide }}" min="{{ $lo }}" max="{{ $hi }}" step="{{ $by }}" class="min-w-0 flex-1 accent-ink"><span class="num w-16 text-right text-muted" data-layer-value="{{ $slide }}"></span></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif

        @foreach($plainChoices as $key => $options)
            @continue($at($key, 'input') !== 'input' || in_array($key, $firsts, true))
            @if($key === 'typeface' && count($options) > 4)
                @include('tools._fonts')
                @continue
            @endif
            @if($key === 'shape' && $kind === 'sign')
                @include('tools._shapes')
                @continue
            @endif
            <fieldset {!! $whenOf($key) !!}>
                <legend class="lbl">{{ $tr('c', $key) }}</legend>
                <div @class(['mt-2', 'flex flex-wrap gap-1.5' => ! $foldMore, 'grid grid-cols-3 gap-1.5' => $foldMore]) role="radiogroup">
                    @foreach($options as $i => $o)
                        @include('tools._choice', ['tile' => $foldMore])
                    @endforeach
                </div>
                @foreach($filledBy($key) as $field => $f)
                    <div class="mt-3">@include('tools._num', ['key' => $field, 'f' => $f, 'label' => $label($field), 'unit' => $unit($field), 'when' => $whenOf($field)])</div>
                @endforeach
            </fieldset>
        @endforeach
        @if($foldMore)
            {{-- the name lines, the second line and the symbols: with a picture they are an extra (closed), with "With a name" the line is
                 there at once (param.ts opens it when the picture goes away) --}}
            <details id="charm-name" class="text-sm">
                <summary class="cursor-pointer font-medium text-ink underline decoration-line underline-offset-4">{{ __('charm.frontName') }}</summary>
                <div class="mt-3">{!! $textsHtml !!}</div>
            </details>
        @endif
        @if($design)
            {{-- the thing in the customer's own words: the designer sets the type and the sizes, the preview shows what came of it.
                 Hidden until the script is there: without it the page works as it always did. --}}
            <fieldset id="param-design" hidden>
                <legend class="lbl" id="param-design-lead">{{ $designText('lead') }}</legend>
                <textarea id="param-design-text" rows="3" maxlength="{{ \App\Domain\Tools\DesignAgent::MAX_TEXT }}" class="field" placeholder="{{ $designText('placeholder') }}" aria-labelledby="param-design-lead" aria-describedby="param-design-hint param-design-count"></textarea>
                <div class="mt-1 flex items-start justify-between gap-3 text-xs text-muted">
                    <p id="param-design-hint">{{ __('param.design.hint') }}</p>
                    <span id="param-design-count" class="num shrink-0"></span>
                </div>
                @if($designText('example1'))
                    <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-muted">
                        <span>{{ __('param.design.examples') }}</span>
                        @foreach(array_filter([$designText('example1'), $designText('example2')]) as $example)
                            <button type="button" class="chip !py-1 text-left text-xs" data-design-example>{{ $example }}</button>
                        @endforeach
                    </div>
                @endif
                <button type="button" id="param-design-go" class="btn-quiet mt-3 w-full gap-2" data-label="{{ __('param.design.button') }}" disabled><x-icon name="sparkles" class="h-4 w-4" /><span>{{ __('param.design.button') }}</span></button>
                <div id="param-design-result" class="mt-2 hidden rounded-lg bg-page p-3 text-sm text-ink" aria-live="polite"></div>
            </fieldset>
        @endif
        @if(($quickForm ?? null) === false)
            {{-- the address is the composer now; the quick form it used to be does what layers cannot (a picture in several colours, a plate that sizes itself) --}}
            <p class="hint !text-xs">{{ __('param.compose.form.'.$tool) }} <a href="{{ url()->current() }}?form=1" class="font-semibold text-action-dark underline" rel="nofollow">{{ __('param.compose.form.open') }}</a></p>
        @elseif(($composeAs ?? null) && (($quickForm ?? null) === true || \App\Domain\Tools\ToolVisibility::canOpen(auth()->user(), 'compose')))
            {{-- the form lays the thing out by itself; who wants more pieces or his own layout takes it to the composer --}}
            {{-- (the composer of this very address, or the composer's own page where that one is open to the visitor) --}}
            <p class="hint !text-xs">{{ \Illuminate\Support\Facades\Lang::has('param.compose.more.'.$tool) ? __('param.compose.more.'.$tool) : __('param.compose.more') }} <a href="{{ ($quickForm ?? null) === true ? url()->current() : route('tools.compose', ['preset' => $composeAs]) }}" class="font-semibold text-action-dark underline">{{ \Illuminate\Support\Facades\Lang::has('param.compose.open.'.$tool) ? __('param.compose.open.'.$tool) : __('param.compose.open') }}</a></p>
        @endif
        @if($decorated && !$foldMore)
            {{-- every other text of the product is written here too, under the tool's own name: one place for text
                 (resources/js/calc/decor.ts lists the text decorations here; the photo and the logo stay in the step "Decoration") --}}
            <div id="decor-texts" class="space-y-2"></div>
        @endif
    </x-tool-section>
    @endif

    @if($foldMore)
        @include('tools._charm_back')
    @endif
    @foreach(array_keys($extra, 'input', true) as $step)
        @include('tools._section', ['step' => $step])
    @endforeach

    {{-- decorations: a text, a relief from a photo or a logo on the front or the back (resources/js/calc/decor.ts draws the panel) --}}
    @if($decorated && ! $foldMore)
    <x-tool-section id="decor" :title="$sections['decor']">
        <p class="hint !text-xs">{{ __('param.decor.lead2') }}</p>
        <div id="decor-panel" class="space-y-3"></div>
    </x-tool-section>
    @endif

    {{-- 2 · sizes: the main ones with a slider (and a handle in the viewer), the rest under "more" --}}
    <x-tool-section id="size" :title="$sections['size']">
        @foreach($plainChoices as $key => $options)
            @continue($at($key, 'input') !== 'size')
            <fieldset {!! $whenOf($key) !!}>
                <legend class="lbl">{{ $tr('c', $key) }}</legend>
                <div class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                    @foreach($options as $i => $o)
                        @include('tools._choice')
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        <fieldset>
            <legend class="sr-only">{{ __($own('size')) }}</legend>
            <div class="grid gap-3">
                @foreach($main as $key)
                    @include('tools._num', ['key' => $key, 'f' => $fields[$key], 'label' => $label($key), 'unit' => $unit($key), 'when' => $whenOf($key)])
                @endforeach
            </div>
        </fieldset>
        @if($family === 'shape' && ! $foldMore && array_intersect(['eyelet', 'hang'], $flags))
            {{-- the eyelet goes where it is dragged to in the preview; this puts it back on top --}}
            <div data-when="{{ in_array('hang', $flags, true) ? 'hang' : 'eyelet' }}=on">
                @if(isset($choices['eye_at']))
                    {{-- on top above the centre of mass, or where it was dragged to (the slider or the grip in the preview switch to the second) --}}
                    <fieldset>
                        <legend class="lbl">{{ $tr('c', 'eye_at') }}</legend>
                        <div class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                            @foreach($choices['eye_at'] as $i => $o)
                                @include('tools._choice', ['key' => 'eye_at'])
                            @endforeach
                        </div>
                    </fieldset>
                @else
                    <button type="button" id="shape-eyelet-top" class="chip !py-1 text-sm">{{ __('param.shape.eyelet.top') }}</button>
                @endif
                <p class="hint mt-1 !text-xs">{{ __('param.shape.eyelet.drag') }}</p>
            </div>
        @endif

        @foreach($flagsAt('size') as $flag)
            <label class="flex items-start gap-3 text-sm text-ink" {!! $whenOf($flag) !!}>
                <input data-flag="{{ $flag }}" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array($flag, $flagsOn, true))>
                <span><span class="font-medium">{{ $tr('flag', $flag) }}</span><br><span class="text-muted">{{ $tr('flag', $flag.'.hint') }}</span></span>
            </label>
        @endforeach

        @if($kind === 'modular')
            <fieldset>
                <legend class="lbl">{{ __('param.bins') }}</legend>
                <p class="hint" id="bins-help">{{ __('param.bins.hint') }}</p>
                <div id="bin-grid" class="mt-2 grid select-none gap-1 rounded-xl bg-page p-2" role="grid" aria-describedby="bins-help"></div>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <span class="text-sm font-medium text-ink">{{ __('param.bins.color') }}</span>
                    <div id="bin-colors" class="flex flex-wrap items-center gap-1.5"></div>
                </div>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    <button type="button" id="bins-fill" class="chip !py-1 text-sm">{{ __('param.bins.fill') }}</button>
                    <button type="button" id="bins-remove" class="chip !py-1 text-sm">{{ __('param.bins.remove') }}</button>
                    <button type="button" id="bins-clear" class="chip !py-1 text-sm">{{ __('param.bins.clear') }}</button>
                </div>
                <p id="bins-state" class="mt-1 text-sm text-muted" aria-live="polite"></p>
            </fieldset>
        @endif

        @if($kind === 'box')
            <fieldset>
                <legend class="lbl">{{ __('param.holes') }}</legend>
                <p class="hint">{{ __('param.holes.hint') }}</p>
                <div id="holes" class="mt-2 space-y-2"></div>
                <button type="button" id="add-hole" class="chip mt-2 inline-flex items-center gap-1 !py-1 text-sm"><x-icon name="plus" class="h-3.5 w-3.5" />{{ __('param.holes.add') }}</button>
            </fieldset>
        @endif

        @if($fieldsAt('size')->count() > count($main))
        {{-- when all that is in it belongs to one choice (a medal's eyelet), it folds away with them: no heading over nothing --}}
        @php($moreWhen = $fieldsAt('size')->keys()->reject(fn ($k) => in_array($k, $main, true))->map(fn ($k) => $whenOf($k))->unique())
        <details class="text-sm" {!! $moreWhen->count() === 1 ? $moreWhen->first() : '' !!}>
            <summary class="cursor-pointer font-medium text-ink underline decoration-line underline-offset-4">{{ __('param.more') }}</summary>
            <div class="mt-3 grid grid-cols-2 gap-3">
                @foreach($fieldsAt('size') as $key => $f)
                    @continue(in_array($key, $main, true))
                    <label class="text-sm font-medium text-ink" {!! $whenOf($key) !!}>{{ $label($key) }}
                        <span class="tool-unit mt-1" data-unit="{{ $unit($key) }}">
                            <input data-param="{{ $key }}" type="number" inputmode="decimal" min="{{ $f[0] }}" max="{{ $f[1] }}" step="{{ $f[3] }}" value="{{ $f[2] }}" class="field !mt-0">
                        </span>
                        <span class="text-xs font-normal text-muted">{{ $f[0] }}–{{ $f[1] }}</span>
                    </label>
                @endforeach
            </div>
            @if($kind === 'box')<p class="hint mt-2">{{ __('param.clearance.hint') }}</p>@endif
        </details>
        @endif
    </x-tool-section>

    @foreach(array_keys($extra, 'size', true) as $step)
        @include('tools._section', ['step' => $step])
    @endforeach

    {{-- 3 · colours: every separately printed part with one swatch from the farm's spools (a click opens the window) --}}
    <x-tool-section id="colors" :title="__('toolpage.section.colors')">
        @if($family === 'shape')
            {{-- how many colours the picture is reduced to; each one a filament of the farm, listed below from the top layer down --}}
            <div class="grid gap-3">
                @foreach($fieldsAt('colors') as $key => $f)
                    @continue($key !== 'colors_n')
                    @include('tools._num', ['key' => $key, 'f' => $f, 'label' => $label($key), 'unit' => $unit($key), 'when' => $whenOf($key)])
                @endforeach
            </div>
            <p id="shape-found" class="hint !text-xs" aria-live="polite"></p>
        @endif
        @foreach($colorChoices as $key => $options)
            {{-- a colour that changes the design itself (the plate and the code of a QR sign): kept with the model --}}
            <div class="tool-swatch-row">
                <input type="hidden" data-choice="{{ $key }}" data-color value="{{ $spool($options[0]) }}">
                <button type="button" class="tool-swatch" data-swatch-for="{{ $key }}" aria-label="{{ __('param.c.'.$kind.'.'.$key) }}: {{ __('toolpage.color.pick') }}"></button>
                <span class="min-w-0 text-sm"><span class="block font-medium text-ink">{{ __('param.c.'.$kind.'.'.$key) }}</span><span class="block truncate text-muted" data-swatch-name="{{ $key }}"></span></span>
            </div>
            @if(\Illuminate\Support\Facades\Lang::has('param.c.'.$kind.'.'.$key.'.hint'))<p class="hint !text-xs">{{ \App\Support\NextStep::text('param.c.'.$kind.'.'.$key.'.hint') }}</p>@endif
        @endforeach
        @if($kind === 'cookie')
            {{-- icing piped by hand: draw on the biscuit in the preview; every filament drawn with becomes a part --}}
            <fieldset id="cookie-icing">
                <legend class="lbl">{{ __('param.cookie.icing') }}</legend>
                <button type="button" id="cookie-draw" class="btn-ink mt-2 w-full gap-2" aria-pressed="false"><x-icon name="sparkles" class="h-4 w-4" /><span>{{ __('param.cookie.draw') }}</span></button>
                <div class="tool-swatch-row mt-3">
                    <button type="button" class="tool-swatch" id="cookie-pen" aria-label="{{ __('param.cookie.pen') }}: {{ __('toolpage.color.pick') }}"></button>
                    <span class="min-w-0 text-sm"><span class="block font-medium text-ink">{{ __('param.cookie.pen') }}</span><span class="block truncate text-muted" id="cookie-pen-name"></span></span>
                </div>
                <label class="mt-3 block text-sm font-medium text-ink">{{ __('param.cookie.width') }}
                    <span class="mt-1 flex items-center gap-3"><input type="range" id="cookie-width" min="1.5" max="4" step="0.5" value="2.5" class="min-w-0 flex-1 accent-ink"><span class="num w-14 text-right text-muted" id="cookie-width-v">2,5 mm</span></span>
                </label>
                <div class="mt-3 flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('param.cookie.nib') }}">
                    @foreach(['round', 'flat', 'dots', 'candy', 'sprinkles'] as $i => $nib)
                        <label class="tool-choice"><input type="radio" name="cookie-nib" value="{{ $nib }}" class="sr-only" @checked($i === 0)>{{ __('param.cookie.nib.'.$nib) }}</label>
                    @endforeach
                </div>
                <div class="mt-3 flex flex-wrap gap-1.5">
                    <button type="button" id="cookie-undo" class="chip !py-1 text-sm">{{ __('param.cookie.undo') }}</button>
                    <button type="button" id="cookie-clear" class="chip !py-1 text-sm">{{ __('param.cookie.clear') }}</button>
                </div>
                <p id="cookie-count" class="hint mt-1 !text-xs" aria-live="polite"></p>
                <div id="cookie-strokes" class="mt-2 space-y-1"></div>
            </fieldset>
        @endif
        {{-- the parts of the design, filled by the script as the preview says which there are --}}
        <div id="tool-parts" class="space-y-2" data-own-colors="{{ $colorChoices->isNotEmpty() || in_array($kind, ['modular', 'compose'], true) ? '1' : '0' }}"></div>
        @if($kind === 'modular')<p class="hint !text-xs">{{ __('toolpage.color.bins') }}</p>@endif
        @if($kind === 'papel')<p class="hint !text-xs" data-when="treatment=portrait">{{ \App\Support\NextStep::text('param.papel.colors.hint') }}</p>@endif
        <div id="tool-recent" class="hidden">
            <div class="text-xs text-muted">{{ __('toolpage.color.recent') }}</div>
            <div id="tool-recent-list" class="mt-1 flex flex-wrap gap-1.5"></div>
        </div>
        @if($family === 'shape')
            @foreach($plainChoices as $key => $options)
                @continue($at($key, 'input') !== 'colors')
                <fieldset {!! $whenOf($key) !!}>
                    <legend class="lbl">{{ $tr('c', $key) }}</legend>
                    <div class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                        @foreach($options as $i => $o)
                            @include('tools._choice')
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <div class="grid gap-3">
                @foreach($fieldsAt('colors') as $key => $f)
                    @continue($key === 'colors_n')
                    @include('tools._num', ['key' => $key, 'f' => $f, 'label' => $label($key), 'unit' => $unit($key), 'when' => $whenOf($key)])
                @endforeach
            </div>
            @foreach($flagsAt('colors') as $flag)
                <label class="flex items-start gap-3 text-sm text-ink" {!! $whenOf($flag) !!}>
                    <input data-flag="{{ $flag }}" type="checkbox" class="mt-0.5 h-5 w-5 accent-ink" @checked(in_array($flag, $flagsOn, true))>
                    <span><span class="font-medium">{{ $tr('flag', $flag) }}</span><br><span class="text-muted">{{ $tr('flag', $flag.'.hint') }}</span></span>
                </label>
            @endforeach
            {{-- how this design gets its colours in print: one filament, swaps by height, or a printer that changes filament itself --}}
            <p id="shape-print" class="rounded-lg bg-page p-3 text-sm text-ink" aria-live="polite"></p>
        @endif
        {{-- the one colour the order starts from (the first part's); two-colour designs carry theirs in the design --}}
        <input type="hidden" id="param-color" value="">
        {{-- the slicer project straight from here: the design is saved and the printer picker opens --}}
        <button id="param-3mf" type="button" class="hidden">{{ __('param.download.project') }}</button>
    </x-tool-section>
    {{-- decorations: a text, a relief from a photo or a logo on the front or the back (resources/js/calc/decor.ts draws the panel) --}}
    @if($foldMore)
    <details id="tool-more" class="card mt-3 p-4 [&>summary]:cursor-pointer">
        <summary class="text-base font-semibold text-ink">{{ __('param.more.title') }}</summary>
        <div class="mt-3 space-y-4">
            {{-- the picture's and the shape's fine settings, the eyelet's position (ParametricGenerator::CHARM_PLACE) --}}
            @include('tools._placed', ['step' => 'more'])
        </div>
        <div class="mt-3">
    @endif
    {{-- 4 · the print, material and how many: the last step of every tool, drawn by tools/page.blade.php (which also closes the fold of the charm) --}}
</form>
@endsection
