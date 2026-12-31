@extends('layouts.app', ['title' => __('farm.order.title', ['name' => $order->modelFile?->original_name]).' · matplace', 'noindex' => true])

@php
    $keys = ['farm.stage.checking', 'farm.stage.loading', 'farm.stage.repairing', 'farm.stage.orienting', 'farm.stage.placing', 'farm.stage.slicing', 'farm.stage_step', 'farm.order.supports_yes', 'farm.order.supports_no',
        'farm.order.low_filament', 'farm.order.starts_now', 'farm.order.goes_to_queue', 'farm.order.no_colors', 'farm.order.paying', 'farm.order.pay', 'farm.order.pay_short',
        'farm.order.pay_card', 'farm.order.pay_card_rest', 'farm.order.pay_free', 'farm.order.pay_delivery', 'farm.order.pay_card_delivery', 'farm.order.card_pending', 'farm.order.card_kept',
        'farm.order.queue_ahead', 'farm.order.queue_start', 'farm.order.queue_starting', 'farm.order.queue_finish', 'farm.order.blocked_plate', 'farm.order.blocked_offline',
        'farm.order.blocked_approval', 'farm.order.cancel_confirm', 
        'farm.units.guess', 'farm.units.ask', 'farm.top_up', 'farm.copies.max', 'farm.copies.note', 'farm.copies.plates', 'farm.copies.grid', 'farm.copies.plate_of', 'farm.copies.more_plates', 'farm.order.printer', 'farm.order.supports_off', 'farm.order.second_same', 'farm.order.second_same_hint', 'farm.order.second_line', 'farm.order.second_color', 'farm.order.changes_title', 'farm.order.change_title', 'farm.order.change_same', 'farm.order.change_same_hint', 'farm.order.change_first', 'farm.order.change_line', 'farm.order.parts_title', 'farm.order.parts_hint', 'farm.order.part_main', 'farm.order.part_line', 'farm.order.parts_one_plate', 'farm.order.parts_one_machine', 'farm.order.colors_no_machine', 'farm.order.one_plate_required', 'farm.order.painted_plate', 'farm.order.painted_copies', 'farm.order.kind_all', 'farm.order.by_parts', 'farm.order.by_parts_painted', 'farm.order.by_parts_painted_hint', 'farm.order.by_parts_auto', 'farm.order.by_parts_auto_hint', 'farm.order.by_parts_painted_hint_quote', 'farm.order.by_parts_auto_hint_quote', 'farm.order.tile_now', 'farm.order.tile_queue', 'farm.order.kind_switch', 'farm.order.where_hint', 'farm.order.changes_one_machine',
        'farm.units.mm', 'farm.units.cm', 'farm.units.in', 'farm.units.m', 'farm.order.cancel_running_confirm', 'farm.order.supports_hide', 'farm.order.supports_show', 'farm.order.model_wait', 'farm.order.model_mb',
        'farm.delivery.free', 'farm.delivery.individual_price', 'farm.delivery.fill_contact', 'farm.order.individual_start', 'farm.order.blocked_individual', 'farm.order.ship.individual', 'farm.order.tl.individual', 'farm.order.tl.letter', 'farm.order.ship.letter', 'farm.delivery.fill_letter', 'farm.order.slicing_colors', 'farm.order.sliced_colors', 'farm.delivery.not_here', 'farm.delivery.too_big', 'farm.delivery.too_big_pickup', 'farm.delivery.none', 'farm.delivery.pick_point', 'farm.delivery.fill_address', 'farm.delivery.to', 'farm.delivery.track',
        'farm.order.tl.print', 'farm.order.tl.printing', 'farm.order.tl.printing_now', 'farm.order.tl.printing_end', 'farm.order.tl.done', 'farm.order.tl.dispatched', 'farm.order.tl.parcel', 'farm.order.tl.pickup', 'farm.order.tl.none', 'farm.order.why.lead', 'farm.order.why.printer', 'farm.order.why.kind', 'farm.order.why.settings', 'farm.order.why.time', 'farm.order.reslicing', 'farm.order.ship.total', 'farm.order.ship.total_estimate', 'farm.order.pay_note_round', 'farm.order.pay_note_min', 'farm.order.while_slicing', 'farm.order.while_slicing_big', 'farm.order.estimate_range', 'farm.order.estimate_time', 'farm.order.estimate_wait', 'farm.order.estimate_running', 'farm.order.slice_start', 'farm.order.slice_start_hint', 'farm.order.restart_slice', 'farm.recalculate', 'farm.order.ship.choose', 'farm.order.ship.pickup', 'farm.order.ship.parcel', 'farm.order.ship.counting', 'farm.order.ship.free', 'farm.order.pay_total', 'farm.order.refunded',
        'farm.order.bar.pay', 'farm.order.bar.pay_card', 'farm.order.bar.pay_card_rest', 'farm.order.bar.pay_free', 'farm.order.bar.pay_delivery', 'farm.order.bar.pick_color', 'farm.order.bar.total', 'farm.order.bar.total_estimate', 'farm.order.bar.email', 'farm.order.bar.terms', 'farm.order.recolor_first',
        // the slice on the customer's word (docs/AN.md §26): the button of a small waiting order, the price out of date after a changed choice
        'farm.order.price_start', 'farm.order.price_start_hint', 'farm.order.price_stale_pay', 'farm.order.recalculate_price', 'farm.order.signin_needed', 'farm.refuse.free_needs_account',
        // the price before the slice (docs/AN.md §27): paid, the model is being prepared and the print starts by itself
        'farm.order.preparing_paid', 'farm.order.supports_auto',
        // the chooser by machine (docs/AL.md §19): the card of the printer with its positions, the reasons a position cannot print a part
        'farm.order.machine_title', 'farm.order.machine_hint', 'farm.order.colors_count', 'farm.order.positions_n', 'farm.order.machine_best', 'farm.order.machine_chosen', 'farm.order.preselected', 'farm.order.machine_repicked', 'farm.order.free.hint', 'farm.order.sets.rows', 'farm.order.sets.rows_hint', 'farm.order.free.clash', 'farm.order.free.repicked', 'farm.order.free.fell_back', 'farm.order.design_color', 'farm.order.machine_fell_back',
        // the discount code field (docs/AT.md; only on the page while the codes are switched on)
        'farm.promo.applied', 'farm.promo.line', 'farm.promo.empty',
        // a giant statue: the deposit and the rest, the approval (docs/AW.md)
        'farm.giant.deposit', 'farm.giant.deposit_paid', 'farm.giant.pay_rest', 'farm.giant.rest_paid', 'farm.giant.approval', 'farm.giant.days', 'farm.giant.days_map', 'farm.giant.days.one', 'farm.giant.days.few', 'farm.giant.days_map.one', 'farm.giant.days_map.few',
        // a series of trophies as one order (docs/AX.md §19): how many pieces are printed, the state of each
        'trophy.series_order.progress', 'trophy.series_order.state.waiting', 'trophy.series_order.state.printing', 'trophy.series_order.state.done',
        'farm.order.pos_reason.empty', 'farm.order.pos_reason.main', 'farm.order.pos_reason.off', 'farm.order.pos_reason.kind', 'farm.order.pos_reason.low', 'farm.order.pos_reason.manual_only', 'farm.order.pos_reason.limit'];
    // a map of a place from measurements (docs/W.md section 13): its strength and supports are fixed, and a map composed of
    // tiles is confirmed by the operator before its tiles print: the same keys, the map's own words
    $mapFixed = \App\Domain\Tools\MapBuilder::isMeasured($order->modelFile);
    $mapWords = ($mapFixed ? ['farm.order.supports_off' => 'farm.map_order.supports_off'] : [])
        + (\App\Domain\Tools\MapVillage::isCompositionFile($order->modelFile) ? ['farm.order.price_final' => 'farm.map_order.price_final', 'farm.giant.approval' => 'farm.map_order.dispatch',
            'farm.order.tl.print' => 'farm.map_order.tl_print', 'farm.order.tl.dispatch' => 'farm.map_order.tl_dispatch', 'farm.order.step_order_hint' => 'farm.map_order.step_order_hint',
            'farm.order.pay' => 'farm.map_order.pay', 'farm.order.pay_card' => 'farm.map_order.pay_card', 'farm.order.preparing_paid' => 'farm.map_order.preparing_paid'] : []);
    $mapText = fn (string $k) => __($mapWords[$k] ?? $k);
    $farmCfg = [
        'state' => $state,
        'prefill' => $prefill,
        'routes' => [
            'status' => route('farm.orders.status', $order), 'reslice' => route('farm.orders.reslice', $order), 'pay' => route('farm.orders.pay', $order),
            'checkout' => route('farm.orders.checkout', $order), 'quote' => route('farm.orders.quote', $order),
            'promo' => route('farm.orders.promo', $order),
            'cancel' => route('farm.orders.cancel', $order), 'credit' => route('account.credit'),
            // the top-up page comes back here; "need" (what is missing) is appended by the page
            'topup' => route('account.credit', ['back' => $order->token]),
        ],
        'csrf' => csrf_token(),
        // a guest pays by card with an e-mail and never sees credit (docs/AO.md)
        'guest' => $guest ?? false,
        'paid' => (int) request()->query('paid'),   // back from the card payment of this order: the page waits for the webhook
        // a map from measurements says some things its own way (the `$mapText` words above): the page's script gets them under the usual keys
        'i18n' => collect($keys)->mapWithKeys(fn ($k) => [$k => $mapText($k)])->all(),
    ];
@endphp

@push('head')
<script>window.MP_FARM = {{ \Illuminate\Support\Js::from($farmCfg) }};</script>
@endpush

@section('content')
<div id="farm-order" class="group/order">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-xl font-extrabold sm:text-2xl">{{ __('farm.order.title', ['name' => $order->modelFile?->original_name]) }}</h1>
        <div class="flex items-center gap-3 text-sm">
            @if(($customerView ?? null) !== null)
                {{-- an admin: the colours as the customer gets them (sets, no machine named) or with the machines and positions --}}
                <a id="farm-view-switch" href="{{ route('farm.orders.show', $order) }}?view={{ $customerView ? 'admin' : 'customer' }}" class="rounded-full border border-line bg-white px-3 py-1 font-semibold">{{ __($customerView ? 'farm.view_admin' : 'farm.view_customer') }}</a>
            @endif
            @if($guest ?? false)
                {{-- a guest: nothing of an account here; one who has an account signs in and comes back to this order --}}
                <a href="{{ route('login') }}" class="text-action-dark underline">{{ __('farm.guest.sign_in') }}</a>
            @else
                <a href="{{ route('account.orders') }}" class="text-action-dark underline">{{ __('farm.my_orders') }}</a>
                <a href="{{ route('account.credit') }}" class="rounded-full border border-line bg-white px-3 py-1 font-semibold">{{ __('farm.credit_balance') }}: <span id="farm-balance">@money($state['balance'], $state['currency'])</span></a>
            @endif
        </div>
    </div>
    @if(session('farm.repeated'))
        {{-- made by "print again": what came over, and whether a colour of the old order is not loaded any more --}}
        <p class="mt-2 rounded-lg bg-action-soft px-3 py-2 text-sm text-action-dark" role="status">{{ session('farm.repeated') }}</p>
    @endif

    @if(! empty($mapTiles))
        {{-- a tile of a map in its colours: every tile is an order of its own, all from the same spools (MapTileOrders) --}}
        <nav id="farm-map-tiles" class="mt-3 rounded-lg bg-action-soft px-3 py-2 text-sm text-ink" aria-label="{{ __('farm.map_order.tiles') }}">
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="font-semibold">{{ __('farm.map_order.tiles') }}</span>
                @foreach($mapTiles as $t)
                    @php($tileNow = $t['order']?->id === $order->id)
                    @if($t['order'])<a href="{{ route('farm.orders.show', $t['order']) }}" @if($tileNow) aria-current="page" @endif class="rounded-md border px-2 py-0.5 {{ $tileNow ? 'border-ink bg-ink text-white' : 'border-line bg-white hover:border-ink' }}">{{ $t['label'] }}@if($t['order']->paid_at) · {{ __('farm.map_order.tile_paid') }}@endif</a>
                    @else<span class="rounded-md border border-line px-2 py-0.5 text-muted">{{ $t['label'] }}</span>@endif
                @endforeach
            </div>
            <p class="mt-1 text-xs">{{ __('farm.map_order.tiles_hint') }}</p>
        </nav>
    @endif

    {{-- a visitor from where we do not deliver (site/visitor_country.ts, shown by farm.ts): said before the colours, not at the address --}}
    <p id="farm-elsewhere" class="mt-3 hidden rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">{{ __('farm.delivery.elsewhere') }}</p>

    <div class="mt-4 grid gap-4 lg:grid-cols-[1.2fr_1fr] lg:items-start">
        {{-- the left column: the model and the price. While the customer chooses (data-choosing and .stick-stage, set by
             farm.ts) it stays in the window on a desktop and the model gives way to the price card, never the other way
             round; once paid (camera, time-lapse) it runs with the page (docs/AO.md §5) --}}
        <div id="farm-side" class="flex min-w-0 flex-col gap-4 max-lg:contents lg:group-data-[choosing]/order:overflow-y-auto">
            {{-- model as it will be printed --}}
            <div id="farm-viewer-card" class="overflow-hidden rounded-2xl border border-slate-200 bg-white max-lg:contents lg:group-data-[choosing]/order:flex lg:group-data-[choosing]/order:min-h-[240px] lg:group-data-[choosing]/order:flex-1 lg:group-data-[choosing]/order:flex-col">
                {{-- a phone: the model alone is a card that stays at the top while colours are chosen (data-pin, farm.ts); what belongs under it is a card of its own --}}
                <div class="relative max-lg:overflow-hidden max-lg:rounded-2xl max-lg:border max-lg:border-slate-200 max-lg:bg-white max-lg:group-data-[pin]/order:sticky max-lg:group-data-[pin]/order:top-[var(--pin-top)] max-lg:group-data-[pin]/order:z-20 max-lg:group-data-[pin]/order:shadow-lg lg:group-data-[choosing]/order:min-h-0 lg:group-data-[choosing]/order:flex-1">
                    <canvas id="farm-viewer" class="block h-[45vh] w-full touch-none max-lg:group-data-[choosing]/order:h-[36vh] max-lg:group-data-[pin]/order:h-[36vh] lg:h-[70vh] lg:group-data-[choosing]/order:h-full {{ ($modelHidden ?? false) ? 'hidden' : '' }}"></canvas>
                    @if($modelHidden ?? false)
                        {{-- a designer's model that is not offered for download: its picture instead of the 3D preview --}}
                        @if($card?->coverUrl(false))<img src="{{ $card->coverUrl(false) }}" alt="{{ $card->title }}" class="h-[45vh] w-full bg-slate-50 object-contain lg:h-[70vh] lg:group-data-[choosing]/order:h-full">@else<div class="h-[45vh] bg-slate-50 lg:h-[70vh] lg:group-data-[choosing]/order:h-full"></div>@endif
                    @endif
                    {{-- colours that had to give way to one another: said on the model too, where the eyes are (farm.ts clashNote) --}}
                    <p id="farm-clash-toast" class="absolute inset-x-2 bottom-11 hidden rounded-lg bg-amber-50/95 px-3 py-2 text-xs text-amber-900 shadow" role="status" aria-live="polite"></p>
                    {{-- the model on its way to the viewer: how much of it is here (farm.ts meshNote) --}}
                    <p id="farm-model-loading" class="pointer-events-none absolute inset-x-0 top-1/2 hidden -translate-y-1/2 text-center text-sm text-slate-600" role="status"></p>
                    <div id="farm-dims" class="absolute bottom-3 left-3 rounded-full bg-white/90 px-3 py-1 text-xs text-slate-600 shadow"></div>
                    <button type="button" id="farm-supports-toggle" class="absolute right-3 top-3 hidden rounded-full bg-white/90 px-3 py-1 text-xs font-semibold text-slate-700 shadow" aria-pressed="true">{{ __('farm.order.supports_hide') }}</button>
                </div>
                <div class="hidden overflow-hidden rounded-2xl border border-slate-200 bg-white max-lg:has-[>:not(.hidden)]:block lg:contents">
                <p id="farm-oriented" class="hidden border-t border-slate-100 bg-action-soft px-4 py-2 text-sm text-action-dark">{{ __('farm.order.oriented') }}</p>
                @if(($state['face_down'] ?? false) && ! ($modelHidden ?? false))
                    {{-- a design built face down: the preview shows it turned over, motif up (farm.ts); how it prints stays a line of text --}}
                    <p id="farm-face-down" class="border-t border-slate-100 px-4 py-2 text-xs text-slate-600">{{ __('farm.face_down_note') }}</p>
                @endif
                @if($state['tool_url'] ?? null)
                    {{-- a tool's design, not paid yet: back to the tool with this design open; sent again from there it comes back
                         to this very order while no price was asked for (OrderController::replaceable, docs/AN.md §26) --}}
                    <div id="farm-edit-design" class="flex flex-wrap items-center gap-3 border-t border-slate-100 px-4 py-3">
                        <a id="farm-tool-link" href="{{ $state['tool_url'] }}" class="btn-secondary text-sm">{{ __('calc.edit_design') }}</a>
                        <span class="text-xs text-slate-600">{{ __('farm.order.edit_design_hint') }}</span>
                    </div>
                @endif
                @include('farm._model_check')
                {{-- the finished print photographed in the photo box, on its backdrop (PrintPhotos) --}}
                <figure id="farm-photo-box" class="hidden border-t border-slate-100 p-3">
                    <img id="farm-photo" alt="{{ __('farm.order.photo_of_print') }}" class="w-full rounded-xl" loading="lazy">
                    <figcaption class="mt-1 text-xs text-slate-600">{{ __('farm.order.photo_of_print') }}</figcaption>
                </figure>
                </div>
            </div>

            {{-- status + numbers --}}
            <div id="farm-card" class="shrink-0 rounded-2xl border border-slate-200 bg-white p-4">
                <div class="flex items-center justify-between text-sm">
                    <span id="farm-status" class="font-semibold text-slate-700" role="status"></span>
                    <span id="farm-spinner" class="hidden h-4 w-4 animate-spin rounded-full border-2 border-action border-t-transparent"></span>
                </div>
                <div id="farm-progress" class="mt-2 hidden">
                    <div class="h-1.5 overflow-hidden rounded-full bg-slate-100"><div id="farm-progress-bar" class="h-full rounded-full bg-action transition-all duration-500" style="width:0%"></div></div>
                    <p id="farm-progress-step" class="mt-1 text-xs text-slate-600"></p>
                </div>
                {{-- the colours the price is being computed (or was computed) for, so the customer sees what the number means (farm.ts) --}}
                <div id="farm-slice-colors" class="mt-2 hidden">
                    <div class="text-xs font-semibold text-slate-600" data-title></div>
                    <ul class="mt-1 flex flex-wrap gap-2 text-sm" data-tags aria-live="polite"></ul>
                </div>
                <p id="farm-number" class="mt-1 hidden text-xs text-slate-600"></p>
                <p id="farm-printer" class="mt-1 hidden text-xs text-slate-600"></p>
                <p id="farm-error" class="mt-2 hidden rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800"></p>
                {{-- a painted 3MF that cannot print in colour: the same model in one colour, recalculated (docs/AL.md §14.8) --}}
                <button id="farm-one-color" type="button" class="btn-secondary mt-2 hidden w-full text-sm">{{ __('farm.order.one_color') }}</button>
                {{-- money the bank has given back to the card for this order (CardRefunds) --}}
                <p id="farm-refunded" class="mt-2 hidden rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-900" aria-live="polite"></p>
                <ul id="farm-warnings" class="mt-2 space-y-1 text-sm text-amber-700"></ul>
                {{-- an order waiting for the customer's word (docs/AN.md §26): no price yet, and why; nothing is ordered or paid by asking --}}
                <p id="farm-await-note" class="mt-2 hidden rounded-lg bg-action-soft px-3 py-2 text-sm text-ink">{{ __('farm.order.await_note') }}</p>
                {{-- a choice changed after the price was computed: the numbers below are greyed until they are recalculated --}}
                <p id="farm-stale-note" class="mt-2 hidden rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="status">{{ __('farm.order.price_stale') }}</p>

                {{-- a big model before its slice (docs/AL.md §11): the rough price from the model's volume and the choices below,
                     as a range like the calculator's first page; the exact one comes with the button in the form --}}
                <div id="farm-estimate" class="hidden">
                    <div class="mt-2 text-xs font-semibold uppercase tracking-wide text-slate-600">{{ __('farm.order.estimate_title') }}</div>
                    <div class="mt-1 flex items-end gap-2">
                        <span id="farm-estimate-price" class="text-3xl font-extrabold tracking-tight">—</span>
                        <span class="pb-1 text-xs text-slate-600">{{ __('farm.order.with_vat') }}</span>
                    </div>
                    <p id="farm-estimate-time" class="mt-1 text-sm text-slate-600"></p>
                    <p class="mt-1 text-xs text-slate-600">{{ __('farm.order.estimate_note') }}</p>
                    <p id="farm-estimate-wait" class="mt-2 rounded-lg bg-action-soft px-3 py-2 text-sm text-ink" role="status"></p>
                </div>

                <div id="farm-result" class="hidden">
                    <div class="mt-2 flex items-end gap-2">
                        <span id="farm-price" class="text-4xl font-extrabold tracking-tight">—</span>
                        <span class="pb-1 text-xs text-slate-600">{{ __('farm.order.with_vat') }}</span>
                    </div>
                    {{-- the big number is the print (with VAT); delivery is its own small line under it, by the way chosen below,
                         and the sum of both is said only where it is paid (Roman, 22 Oct 2026) --}}
                    <p id="farm-shipping-line" class="mt-1 text-sm text-slate-600" aria-live="polite"></p>
                    {{-- priced before the slice (docs/AN.md §27): the number is the one paid, whatever the slice says later --}}
                    <p id="farm-price-final" class="mt-1 hidden text-xs text-slate-600">{{ $mapText('farm.order.price_final') }}</p>
                    {{-- the sum with the delivery right here (the sales path, 25 Oct 2026): exact once the carrier's quote is in, an estimate before --}}
                    <p id="farm-total-line" class="mt-1 hidden text-sm font-semibold text-slate-800" aria-live="polite"></p>
                    <p id="farm-copies-line" class="mt-1 hidden text-sm font-semibold text-slate-700"></p>
                    {{-- after a new calculation: why the price is not what it was (another machine, another material, other settings) --}}
                    <p id="farm-price-why" class="mt-2 hidden rounded-lg bg-action-soft px-3 py-2 text-sm text-ink" role="status"></p>
                    {{-- an order not paid yet, seen by its customer: "Proč zatím neobjednáváte?" under the price, once per order (partials/order_question;
                         it replaced the window of partials/exit_survey on this page, 8 Dec 2026) --}}
                    @if(empty($state['admin']) && in_array($order->status, [\App\Models\FarmOrder::STATUS_AWAITING_CHOICES, \App\Models\FarmOrder::STATUS_UPLOADED, \App\Models\FarmOrder::STATUS_SLICED], true) && ! \App\Models\ExitAnswer::questionDone($order))
                        @include('partials.order_question', ['order' => $order])
                    @endif
                    <dl class="mt-3 grid grid-cols-3 gap-2 text-sm">
                        <div><dt class="text-slate-600">{{ __('farm.order.time') }}</dt><dd id="farm-time" class="font-semibold">—</dd></div>
                        <div><dt class="text-slate-600">{{ __('farm.order.weight') }}</dt><dd id="farm-grams" class="font-semibold">—</dd></div>
                        <div><dt class="text-slate-600">{{ __('farm.order.supports') }}</dt><dd id="farm-supports" class="font-semibold">—</dd></div>
                    </dl>
                    {{-- print, dispatch and delivery apart, each an estimate (audit 10/2026, bod 6; Roman 17 Oct: a parcel leaves
                         on the day its print ends, on working days) --}}
                    <div id="farm-timeline" class="mt-3 rounded-xl bg-slate-50 p-3 text-sm">
                        <dl class="space-y-1">
                            <div><dt class="inline font-semibold text-slate-700">{{ __('farm.order.tl.print_label') }}:</dt> <dd id="farm-tl-print" class="inline"></dd></div>
                            <div id="farm-tl-dispatch"><dt class="inline font-semibold text-slate-700">{{ __('farm.order.tl.dispatch_label') }}:</dt> <dd id="farm-tl-dispatch-text" class="inline" data-rule="{{ $mapText('farm.order.tl.dispatch') }}">{{ $mapText('farm.order.tl.dispatch') }}</dd></div>
                            <div><dt class="inline font-semibold text-slate-700">{{ __('farm.order.tl.delivery_label') }}:</dt> <dd id="farm-tl-delivery" class="inline"></dd></div>
                        </dl>
                        <p class="pt-1 text-xs text-slate-600">{{ __('farm.order.tl.estimate') }}</p>
                    </div>
                </div>

                @if($order->isGiant())
                    @include('farm._giant')
                @endif
                @if($order->isSeries())
                    @include('farm._trophy_series')
                @endif

                {{-- print progress --}}
                <div id="farm-print" class="mt-3 hidden">
                    <div class="text-sm font-semibold text-slate-700">{{ __('farm.order.progress') }} <span id="farm-progress-val" class="font-normal text-action-dark"></span></div>
                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-200"><div id="farm-progress-bar" class="h-full bg-action" style="width:0%"></div></div>
                    <figure id="farm-camera" class="mt-3 hidden">
                        <img id="farm-camera-img" alt="{{ __('farm.order.camera') }}" class="w-full rounded-xl border border-slate-200">
                        <figcaption class="mt-1 text-xs text-slate-600">{{ __('farm.order.camera') }} <span id="farm-camera-at"></span></figcaption>
                    </figure>
                    <figure class="mt-3 hidden">
                        <video id="farm-timelapse" controls playsinline loop class="w-full rounded-xl border border-slate-200"></video>
                        <figcaption class="mt-1 text-xs text-slate-600">{{ __('farm.order.timelapse') }}
                            <a id="farm-short" href="{{ route('farm.orders.short', $order) }}" download class="ml-2 hidden font-semibold text-action-dark underline">{{ __('youtube.order.short_download') }}</a></figcaption>
                    </figure>
                </div>
                <p id="farm-queue" class="mt-3 hidden text-sm text-slate-600"></p>
                {{-- a paid order that leaves as a parcel: where it goes and, once sent, where to follow it --}}
                <p id="farm-destination" class="mt-3 hidden text-sm text-slate-600"></p>
            </div>
        </div>

        <div class="flex flex-col gap-4">
            {{-- step 2 of 3, until paid: material and colours (one list, chosen once), quality and the print settings --}}
            <form id="farm-presets" class="hidden rounded-2xl border border-slate-200 bg-white p-4">
                <h2 class="text-base font-bold text-slate-800">{{ __('farm.order.step_material') }}</h2>
                <p class="mt-1 text-xs text-slate-600">{{ __(! empty($state['quote']) ? 'farm.order.step_material_hint_quote' : 'farm.order.step_material_hint') }}</p>
                <p id="farm-presets-wait" class="mt-1 hidden text-xs text-slate-600">{{ __('farm.order.while_slicing') }}</p>
                <div id="farm-material" class="mt-3 hidden scroll-mt-4">
                    {{-- the kinds loaded right now (PLA, PLA+, PETG…): a filter over the colours below, the colour sets the kind --}}
                    {{-- a design of more colours, the customer's view (farm.ts): the sets of colours that go together, one square
                         each; the rows of dots under them are drawn into #farm-second-colors --}}
                    <div id="farm-sets-box" class="hidden">
                        <div class="text-sm font-semibold text-slate-700">{{ __('farm.order.sets.title') }}</div>
                        <p class="text-xs text-slate-600">{{ __('farm.order.sets.hint') }}</p>
                        <div id="farm-sets" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2" role="radiogroup" aria-label="{{ __('farm.order.sets.title') }}"></div>
                    </div>
                    <div id="farm-main-pick">
                    <div class="text-sm font-semibold text-slate-700">{{ __('farm.order.material') }}</div>
                    <div id="farm-kinds" class="mt-2 flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('farm.order.material') }}"></div>
                    <div id="farm-color-title" class="mt-4 text-sm font-semibold text-slate-700" data-plain="{{ __('farm.order.color') }}">{{ __('farm.order.color') }}</div>
                    <p class="text-xs text-slate-600">{{ __('farm.order.colors_now') }}</p>
                    <div id="farm-colors" class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3" role="radiogroup" aria-label="{{ __('farm.order.color') }}"></div>
                    </div>
                    {{-- a design of several separately printed parts (a box and its lid): together in one colour, or each part
                         its own print from its own spool of the machine, one plate after another (sliced again when changed) --}}
                    <label id="farm-by-parts-box" class="mt-3 hidden cursor-pointer items-start gap-2 rounded-xl border border-slate-200 p-3 text-sm">
                        <input type="checkbox" id="farm-by-parts" class="mt-1 h-4 w-4 accent-action">
                        <span><span id="farm-by-parts-title" class="font-semibold text-slate-700"></span><br><span id="farm-by-parts-hint" class="text-xs text-slate-600" data-plain="{{ __(! empty($state['quote']) ? 'farm.order.by_parts_hint_quote' : 'farm.order.by_parts_hint', ['max' => $state['max_colors'] ?? \App\Models\FarmOrder::MAX_COLORS]) }}">{{ __(! empty($state['quote']) ? 'farm.order.by_parts_hint_quote' : 'farm.order.by_parts_hint', ['max' => $state['max_colors'] ?? \App\Models\FarmOrder::MAX_COLORS]) }}</span></span>
                    </label>
                    {{-- a design of more colours than one print takes: said at once, with the way back to the tool (docs/AL.md §14.10) --}}
                    <p id="farm-colors-over" class="mt-2 hidden rounded-lg bg-amber-50 p-3 text-sm text-amber-900"></p>
                    <div id="farm-second" class="mt-3 hidden">
                        <div class="text-sm font-semibold text-slate-700">{{ __('farm.order.second_color') }}</div>
                        <p class="text-xs text-slate-600">{{ __('farm.order.second_color_hint') }}</p>
                        {{-- printed by parts (docs/AL.md §19): a card per machine holding the first colour, its spool positions as the
                             operator sees them and a count of the colours chosen; the parts below are offered that machine's spools only --}}
                        <div id="farm-machines" class="mt-2 hidden grid-cols-1 gap-2 sm:grid-cols-2" role="radiogroup" aria-label="{{ __('farm.order.machine_title') }}"></div>
                        <p id="farm-machine-note" class="mt-2 hidden rounded-lg bg-amber-50 p-2 text-xs text-amber-900"></p>
                        <div id="farm-second-colors" class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3" role="radiogroup" aria-label="{{ __('farm.order.second_color') }}"></div>
                    </div>
                    <p id="farm-start-note" class="mt-2 text-xs text-slate-600"></p>
                    <p id="farm-recolor-note" class="mt-3 hidden rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{{ __('farm.order.recolor_note') }}</p>
                    <button id="farm-recolor" type="button" class="mt-3 hidden w-full rounded-xl bg-action px-4 py-3 font-semibold text-white">{{ __('farm.order.recolor') }}</button>
                </div>
                <div class="mt-4 text-sm font-semibold text-slate-700">{{ __('farm.quality.label') }}</div>
                <div class="mt-2 grid grid-cols-3 gap-2" data-group="quality">
                    @foreach($settings['qualities'] as $key => $q)
                        <button type="button" data-value="{{ $key }}" class="seg">{{ __('farm.quality.'.$key) }}<span class="block text-xs font-normal text-slate-600">{{ $q['layer_mm'] }} mm</span></button>
                    @endforeach
                </div>
                @if($mapFixed)
                    {{-- a map from measurements prints one way only (MapBuilder::PRINT): said as facts, with the reason, not offered as choices --}}
                    <div id="farm-map-print" class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">
                        <div class="font-semibold">{{ __('farm.map_order.fixed_title') }}</div>
                        <dl class="mt-1 grid grid-cols-2 gap-2">
                            <div><dt class="text-xs text-slate-600">{{ __('farm.strength.label') }}</dt><dd class="font-semibold">{{ __('farm.strength.'.\App\Domain\Tools\MapBuilder::PRINT['strength']) }} · {{ __('farm.strength.infill', ['n' => $settings['strengths'][\App\Domain\Tools\MapBuilder::PRINT['strength']]['infill'] ?? 10]) }}</dd></div>
                            <div><dt class="text-xs text-slate-600">{{ __('farm.supports.label') }}</dt><dd class="font-semibold">{{ __('farm.supports.off') }}</dd></div>
                        </dl>
                        <p class="mt-1 text-xs text-slate-600">{{ __('farm.map_order.fixed_reason') }}</p>
                    </div>
                @else
                <div class="mt-4 text-sm font-semibold text-slate-700">{{ __('farm.strength.label') }}</div>
                <div class="mt-2 grid grid-cols-3 gap-2" data-group="strength">
                    @foreach($settings['strengths'] as $key => $s)
                        <button type="button" data-value="{{ $key }}" class="seg">{{ __('farm.strength.'.$key) }}<span class="block text-xs font-normal text-slate-600">{{ __('farm.strength.infill', ['n' => $s['infill']]) }}</span></button>
                    @endforeach
                </div>
                <div class="mt-4 text-sm font-semibold text-slate-700">{{ __('farm.supports.label') }}</div>
                <div class="mt-2 grid grid-cols-2 gap-2" data-group="supports">
                    @foreach(['auto', 'off'] as $key)
                        <button type="button" data-value="{{ $key }}" class="seg">{{ __('farm.supports.'.$key) }}<span class="block text-xs font-normal text-slate-600">{{ __('farm.supports.'.$key.'_hint') }}</span></button>
                    @endforeach
                </div>
                @endif
                {{-- the numbers a drawing asks for; empty = the presets above --}}
                <details id="farm-advanced" class="mt-4 rounded-xl border border-slate-200 p-3">
                    <summary class="cursor-pointer text-sm font-semibold text-slate-700">{{ __('farm.advanced.label') }} <span class="font-normal text-slate-600">{{ __('farm.advanced.hint') }}</span></summary>
                    <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        @foreach(\App\Domain\Farm\PrintSettings::FIELDS as $field => [$min, $max])
                            @continue($mapFixed && $field === 'infill')
                            <label class="text-xs font-semibold text-slate-600">{{ __('farm.advanced.'.$field) }}
                                <input id="farm-adv-{{ $field }}" data-setting="{{ $field }}" type="number" inputmode="numeric" min="{{ $min }}" max="{{ $max }}" step="1" placeholder="{{ __('farm.advanced.preset') }}" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-normal">
                            </label>
                        @endforeach
                        {{-- ironing: the slicer smooths the top surface with a hot, almost empty pass; minutes to tens of minutes more --}}
                        @foreach(\App\Domain\Farm\PrintSettings::CHOICES as $field => $words)
                            <label class="text-xs font-semibold text-slate-600 col-span-2">{{ __('farm.advanced.'.$field) }}
                                <select id="farm-adv-{{ $field }}" data-setting="{{ $field }}" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-normal">
                                    <option value="">{{ __('farm.advanced.'.$field.'_none') }}</option>
                                    @foreach($words as $word)<option value="{{ $word }}">{{ __('farm.advanced.'.$field.'_'.$word) }}</option>@endforeach
                                </select>
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-xs text-slate-600">{{ __('farm.advanced.note') }} {{ __('farm.advanced.ironing_hint') }}</p>
                </details>
                @if(($ironing = $order->modelFile?->processHints()['ironing_type'] ?? 'no ironing') !== 'no ironing')
                    {{-- the design itself asks for an ironed top (a medal's plaque, ModelFile::processHints): said here, the choice above may still change it --}}
                    <p id="farm-design-ironing" class="mt-2 text-xs text-slate-600"><span class="font-semibold text-slate-700">{{ __('farm.advanced.ironing') }}:</span> {{ __('farm.advanced.design_ironing', ['mode' => __('farm.advanced.ironing_'.($ironing === 'top' ? 'top' : 'topmost'))]) }}</p>
                @endif
                <div class="mt-4 text-sm font-semibold text-slate-700">{{ __('farm.size.label') }} <span id="farm-size-pct" class="font-normal text-action-dark"></span> <button id="farm-size-reset" type="button" class="hidden text-xs font-semibold text-action-dark underline">{{ __('farm.size.reset') }}</button></div>
                <div class="mt-2 grid grid-cols-3 gap-2">
                    @foreach(['x', 'y', 'z'] as $axis)
                        <label class="text-xs font-semibold text-slate-600">{{ __('farm.size.'.$axis) }} <span class="font-normal text-slate-600">mm</span>
                            <input id="farm-size-{{ $axis }}" type="number" inputmode="decimal" min="1" step="any" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-normal">
                        </label>
                    @endforeach
                </div>
                {{-- a figure with a thin leg or neck is not printed smaller than it holds (FigureMinSize): farm.ts fills the size in --}}
                <p id="farm-size-min" class="mt-1 hidden text-xs text-slate-600" data-text="{{ __('farm.size.min', ['mm' => ':mm']) }}"></p>
                <label class="mt-4 block text-sm font-semibold text-slate-700">{{ __('farm.copies.label') }}
                    <input id="farm-copies" type="number" inputmode="numeric" min="1" max="{{ \App\Domain\Farm\PlateLayout::MAX_COPIES }}" class="mt-1 w-32 rounded-lg border border-slate-300 bg-white px-3 py-2 font-normal">
                </label>
                <p id="farm-copies-note" class="mt-1 hidden text-xs text-slate-600"></p>
                <label class="mt-4 block text-sm font-semibold text-slate-700">{{ __('farm.units.label') }}
                    <select id="farm-unit" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-normal">
                        @foreach(array_keys(\App\Domain\Farm\ModelValidator::UNITS) as $u)<option value="{{ $u }}">{{ __('farm.units.'.$u) }}</option>@endforeach
                    </select>
                </label>
                <p id="farm-unit-note" class="mt-1 hidden text-xs text-amber-800"></p>
                <button id="farm-reslice" type="submit" class="btn-secondary mt-3 hidden w-full text-sm">{{ __('farm.recalculate') }}</button>
                {{-- a big model waiting for the choices: one button starts the exact computation for the colour and the settings above --}}
                <div id="farm-slice-box" class="hidden">
                    <p id="farm-slice-hint" class="mt-3 text-xs text-slate-600"></p>
                    <button id="farm-slice-start" type="button" class="mt-2 w-full rounded-xl bg-action px-4 py-3 font-semibold text-white disabled:opacity-50">{{ __('farm.order.slice_start') }}</button>
                </div>
            </form>

            {{-- step 3 of 3: the order – what was chosen above (only shown here), delivery, terms, pay --}}
            <form id="farm-pay" class="hidden rounded-2xl border border-line bg-action-soft p-4">
                <h2 class="text-base font-bold text-slate-800">{{ __('farm.order.step_order') }}</h2>
                <p class="mt-1 text-xs text-slate-600">{{ $mapText('farm.order.step_order_hint') }}</p>
                {{-- the farm is paused and this order would wait (FarmState): said before the payment, the same sentence as after it --}}
                @include('farm._pause', ['order' => $order, 'class' => 'mt-3'])
                <div class="mt-2 flex items-center justify-between gap-2 text-sm font-semibold text-slate-700">{{ __('farm.order.summary_colors') }}
                    <a href="#farm-material" id="farm-change-colors" class="text-xs font-semibold text-action-dark underline">{{ __('farm.order.change') }}</a></div>
                <ul id="farm-summary" class="mt-2 flex flex-wrap gap-2 text-sm" aria-live="polite"></ul>

                {{-- delivery is chosen before the payment: it changes the price (resources/js/calc/farm.ts asks the server for it) --}}
                <div class="mt-4 text-sm font-semibold text-slate-700">{{ __('farm.order.delivery') }}</div>
                <div class="mt-2 grid gap-2 sm:grid-cols-3" id="farm-delivery">
                    @foreach(['packeta_point', 'packeta_home', 'letter', 'pickup', 'individual'] as $mode)
                        <button type="button" data-value="{{ $mode }}" class="seg hidden">{{ __('farm.delivery.'.$mode) }}<span class="block text-xs font-normal text-slate-600" data-price></span></button>
                    @endforeach
                </div>
                <p id="farm-delivery-note" class="mt-2 hidden text-xs text-amber-800"></p>
                <div id="farm-parcel" class="mt-2 hidden">
                    <label class="block text-xs font-semibold text-slate-600">{{ __('farm.delivery.country') }}
                        <select id="farm-country" autocomplete="country" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal"></select>
                    </label>
                    {{-- the Packeta picker fills the hidden fields (resources/js/site/pickup.ts); the favourite point of the profile comes prefilled --}}
                    <div id="farm-point" class="mt-2 hidden rounded-lg border border-slate-300 bg-white p-3 text-sm" data-pickup-box data-key="{{ $packetaKey }}" data-language="{{ app()->getLocale() }}" data-country-field="farm-country" data-none="{{ __('farm.delivery.point_none') }}">
                        @foreach(['id', 'name', 'carrier_id', 'country'] as $f)
                            <input type="hidden" data-pickup="{{ $f }}" value="{{ $prefill['point'][$f] ?? '' }}">
                        @endforeach
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span data-pickup="label" class="font-semibold">{{ ($prefill['point']['name'] ?? '') ?: __('farm.delivery.point_none') }}</span>
                            @if($packetaKey !== '')
                                <button type="button" data-pickup="choose" class="btn-quiet min-h-0 px-3 py-1.5 text-sm">{{ __('farm.delivery.point_choose') }}</button>
                            @else
                                <span class="text-xs text-amber-800">{{ __('farm.delivery.point_unavailable') }}</span>
                            @endif
                        </div>
                    </div>
                    <div id="farm-address" class="mt-2 grid gap-2 sm:grid-cols-2">
                        @foreach(['name' => 'name', 'phone' => 'tel', 'street' => 'street-address', 'city' => 'address-level2', 'zip' => 'postal-code'] as $f => $autocomplete)
                            <input name="address[{{ $f }}]" placeholder="{{ __('farm.order.address.'.$f) }}" aria-label="{{ __('farm.order.address.'.$f) }}" value="{{ $prefill[$f] ?? '' }}" autocomplete="{{ $autocomplete }}" @if($f === 'phone') type="tel" @endif
                                   @if(in_array($f, ['street', 'city', 'zip'])) data-home @endif class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm {{ $f === 'street' ? 'sm:col-span-2' : '' }}">
                        @endforeach
                    </div>
                    <p id="farm-phone-hint" class="mt-1 text-xs text-slate-600">{{ __('farm.delivery.phone_hint') }}</p>
                    <p id="farm-letter-hint" class="mt-1 hidden text-xs text-slate-600">{{ __('farm.delivery.letter_hint') }}</p>
                </div>
                {{-- "Domluvit individuálně" (Shipping::INDIVIDUAL): a phone and an e-mail; the operator gets in touch, the print starts after that.
                     A guest's e-mail is the one of the card payment below, so the box asks for it only from an account --}}
                <div id="farm-individual" class="mt-2 hidden">
                    <p class="text-xs text-slate-600">{{ __('farm.delivery.individual_hint') }}</p>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <input name="contact[name]" placeholder="{{ __('farm.order.address.name') }}" aria-label="{{ __('farm.order.address.name') }}" value="{{ $prefill['name'] ?? '' }}" autocomplete="name" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <input name="contact[phone]" type="tel" placeholder="{{ __('farm.order.address.phone') }}" aria-label="{{ __('farm.order.address.phone') }}" value="{{ $prefill['phone'] ?? '' }}" autocomplete="tel" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        @unless($guest ?? false)
                            <input name="contact[email]" type="email" maxlength="190" placeholder="{{ __('farm.order.address.email') }}" aria-label="{{ __('farm.order.address.email') }}" value="{{ $prefill['contact_email'] ?? '' }}" autocomplete="email" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm sm:col-span-2">
                        @endunless
                    </div>
                </div>
                @if($guest ?? false)
                    {{-- a guest: the e-mail goes with the card payment; the account is made when the bank confirms it --}}
                    <label class="mt-3 block text-sm font-semibold text-slate-700" for="farm-email">{{ __('farm.guest.email') }}</label>
                    <input id="farm-email" name="email" type="email" required autocomplete="email" maxlength="190" value="{{ $prefill['email'] ?? '' }}" placeholder="{{ __('farm.guest.email_placeholder') }}"
                           class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                    <p class="mt-1 text-xs text-slate-600">{{ __('farm.guest.email_hint') }}</p>
                @endif
                <textarea name="note" rows="2" maxlength="500" placeholder="{{ __('farm.order.note') }}" aria-label="{{ __('farm.order.note') }}" class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">{{ isset($intakeNote) ? mb_substr((string) $intakeNote, 0, 500) : '' }}</textarea>

                {{-- the discount code (docs/AT.md): the field is on the page only while the codes are switched on; the price it changes is
                     asked from the server (POST promo answers with the order's state, whose prices are priceFor's) --}}
                @if(app(\App\Domain\Affiliate\Coupons::class)->enabled())
                    <div id="farm-promo" class="mt-3" data-promo>
                        <label for="farm-promo-code" class="block text-sm font-semibold text-slate-700">{{ __('farm.promo.label') }}</label>
                        <div class="mt-1 flex gap-2">
                            <input id="farm-promo-code" type="text" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="{{ __('farm.promo.placeholder') }}" class="min-w-0 grow rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm uppercase">
                            <button type="button" id="farm-promo-apply" class="btn-quiet min-h-0 px-3 py-2 text-sm">{{ __('farm.promo.apply') }}</button>
                            <button type="button" id="farm-promo-remove" class="btn-quiet hidden min-h-0 px-3 py-2 text-sm">{{ __('farm.promo.remove') }}</button>
                        </div>
                        <p id="farm-promo-msg" class="mt-1 hidden text-sm" role="status" aria-live="polite"></p>
                        <p class="mt-1 text-xs text-slate-600">{{ __('farm.promo.not_delivery') }}</p>
                    </div>
                @endif

                <label class="mt-3 flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" id="farm-terms" required class="mt-1 h-4 w-4 accent-action">
                    <span>{!! __('farm.order.terms', ['url' => route('farm.terms')]) !!}</span>
                </label>
                <label class="mt-2 flex items-start gap-2 text-sm text-slate-700">
                    {{-- never ticked in advance: a pre-ticked box is no consent (GDPR, Roman 8 Dec 2026); the customer ticks it --}}
                    <input type="checkbox" id="farm-video-consent" class="mt-1 h-4 w-4 accent-action">
                    <span>{{ __('youtube.consent.label') }}</span>
                </label>

                <p id="farm-pay-error" class="mt-2 hidden text-sm text-red-700" role="alert"></p>
                <p id="farm-card-note" class="mt-2 hidden rounded-lg bg-amber-50 p-3 text-sm text-amber-900" aria-live="polite"></p>
                <a id="farm-topup" href="{{ route('account.credit', ['back' => $order->token]) }}" class="btn-secondary mt-2 hidden w-full text-sm">{{ __('farm.top_up') }}</a>
                {{-- a guest's free order, or a press that got a 401: the login page sends the visitor back here (AuthController::rememberOrigin) and signing in takes this order into the account (User::claimSession) --}}
                <a id="farm-signin" href="{{ route('login') }}" class="btn-secondary mt-2 hidden w-full text-sm">{{ __('farm.order.sign_in_register') }}</a>
                <p id="farm-pay-recolor" class="mt-3 hidden text-sm text-amber-900">{{ __('farm.order.recolor_first') }}</p>
                {{-- what is paid: the print and the delivery together, once the delivery is known --}}
                <p id="farm-pay-total" class="mt-3 hidden text-sm text-ink" aria-live="polite"></p>
                {{-- aria-disabled, not disabled: pressed before the order is complete it says what is missing (farm.ts payBlocker) --}}
                <button id="farm-pay-btn" type="submit" class="mt-3 w-full rounded-xl bg-action px-4 py-3 font-semibold text-white aria-disabled:opacity-50" aria-disabled="true">{{ $mapText('farm.order.pay') }}</button>
                {{-- the card takes whole crowns or euros and never less than the gateway's floor: what is over the price stays as credit --}}
                <p id="farm-pay-note" class="mt-2 hidden text-xs text-slate-600" aria-live="polite"></p>
            </form>

            {{-- the customer's YouTube switch, once the order is paid --}}
            @if($order->isCommitted() && ! $order->isTest() && $order->user_id === auth()->id())
                @php($video = $order->video)
                <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">
                    <h2 class="font-semibold text-slate-700">{{ __('youtube.order.title') }}</h2>
                    @include('partials.flash')
                    @include('partials.verify_banner')
                    <p class="mt-1 text-slate-600">{{ __($order->video_consent ? 'youtube.order.on' : 'youtube.order.off') }}</p>
                    @php($wide = $order->videos->firstWhere('kind', 'wide'))
                    @if($order->video_consent && $video?->status === 'published' && $video->watchUrl())
                        <p class="mt-1">{{ __('youtube.order.published') }} <a href="{{ $video->watchUrl() }}" target="_blank" rel="noopener" class="text-action-dark underline">{{ __('youtube.order.watch') }}</a>
                            @if($wide?->status === 'published' && $wide->watchUrl()) · <a href="{{ $wide->watchUrl() }}" target="_blank" rel="noopener" class="text-action-dark underline">{{ __('youtube.order.watch_wide') }}</a>@endif</p>
                    @elseif($order->video_consent && $wide?->status === 'published' && $wide->watchUrl())
                        <p class="mt-1">{{ __('youtube.order.published') }} <a href="{{ $wide->watchUrl() }}" target="_blank" rel="noopener" class="text-action-dark underline">{{ __('youtube.order.watch_wide') }}</a></p>
                    @endif
                    <form method="post" action="{{ route('farm.orders.video_consent', $order) }}" class="mt-2"
                          @if($order->video_consent) onsubmit="return confirm(@js(__('youtube.order.withdraw_confirm')))" @endif>
                        @csrf
                        <input type="hidden" name="consent" value="{{ $order->video_consent ? 0 : 1 }}">
                        <button class="btn-quiet text-sm">{{ __($order->video_consent ? 'youtube.order.withdraw' : 'youtube.order.agree') }}</button>
                    </form>
                </section>
            @endif

            <div class="flex flex-wrap gap-2">
                <button id="farm-cancel" type="button" class="btn-quiet hidden text-sm">{{ __('farm.order.cancel') }}</button>
                {{-- "print again" makes the new order at once (OrderController::again); a second press is held back here and on the server --}}
                <form id="farm-repeat" method="post" action="{{ route('farm.orders.again', $order) }}" class="{{ $order->repeatable() ? '' : 'hidden' }}"
                      onsubmit="if (this.dataset.sent) return false; this.dataset.sent = '1'; this.querySelector('button').setAttribute('aria-busy', 'true');">
                    @csrf
                    <button class="btn-secondary text-sm" title="{{ __('farm.order.repeat_hint') }}">{{ __('farm.order.repeat') }}</button>
                </form>
                <a href="{{ route('farm.start') }}" class="btn-quiet text-sm">{{ __('farm.order.new') }}</a>
            </div>
        </div>
    </div>
    {{-- Maty goes on with the talk of the figurine's page on the unpaid order of a pet figurine (docs/AN.md §30.3); never in the admin's view --}}
    @if(empty($state['admin']) && \App\Domain\Maty\MatyOrder::fits($order))
        @include('partials.maty', ['page' => 'order', 'order' => $order->token,
            'matyTexts' => ['guide.o_wait', 'guide.o_color', 'guide.o_color.both', 'guide.o_color.pick', 'guide.o_recalc', 'guide.o_delivery', 'guide.o_point', 'guide.o_address', 'guide.o_email', 'guide.o_terms', 'guide.o_video', 'guide.o_pay', 'guide.o_pay.hold', 'guide.o_failed', 'guide.o_stall',
                'guide.o_closed', 'guide.o_nocolor', 'consent.given.terms',
                'act.keep_color', 'act.show_colors', 'act.ask_color', 'q.color', 'act.delivery', 'act.point', 'act.address', 'act.email', 'act.recalc', 'act.skip', 'consent.link.terms', 'consent.skipped'],
            'matyFarm' => \App\Domain\Maty\Maty::farm($order),
            'matyMore' => ['coat' => \App\Domain\Maty\MatyOrder::coat($order), 'termsUrl' => route('farm.terms'), 'statueUrl' => \App\Domain\Maty\MatyOrder::statueUrl($order),
                // the labels the page gives the colour rows of a painted statue (OrderService::partLabel): Maty reads the roles by them
                'partWords' => array_combine(['statue', 'base', 'name'], array_slice((array) trans('farm.order.auto_part'), 0, 3) + ['', '', ''])]])
    @endif
    {{-- the bar at the bottom of the window while the order waits for its payment, on a desktop and a phone alike
         (components/action-bar.blade.php mirrors the pay button above and forwards its press): what is paid, what is
         still missing; farm.ts fills it and shows it only while the payment box is on the page --}}
    <x-action-bar for="farm-pay-btn" id="farm-bar" hidden>
        <div id="farm-bar-total" class="action-bar-price rounded-md" aria-live="polite"></div>
        <div id="farm-bar-sub" class="action-bar-sub" hidden></div>
        <p id="farm-bar-error" class="text-xs text-red-700" role="alert" hidden></p>
    </x-action-bar>
    {{-- while the order waits for the customer's word: "Spočítat cenu" within reach under the long list of choices, on a
         desktop and a phone alike, anchored as the pay button's bar above is (docs/AN.md §29; mirrors #farm-slice-start;
         farm.ts shows it only while the order waits) --}}
    <x-action-bar for="farm-slice-start" id="farm-price-bar" hidden>
        <div class="action-bar-sub">{{ __('farm.order.price_bar_note') }}</div>
    </x-action-bar>
</div>
@endsection
