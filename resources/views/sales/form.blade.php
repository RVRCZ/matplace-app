{{-- A field salesperson's offer of a municipality's model, mobile first (docs/W.md section 17): the place from the ČÚZK search, the
     cut-out, the aerial preview at once and the 3D model of the map tool when built, the price at once, the recipient, "Odeslat nabídku".
     resources/js/calc/sales.ts drives it; the form posts as an ordinary form (the map's settings as JSON in `params`). --}}
@extends('layouts.app', ['title' => ($offer ? __('sales.form.title.edit', ['place' => $offer->municipality]) : __('sales.form.title.new')).' · matplace', 'noindex' => true])

@php
    $sent = (bool) $offer?->sent_at;
    $params = (array) ($offer?->params ?? []);
    $area = $params['area'] ?? 'window';
    $ownOn = ! in_array((int) ($params['side'] ?? 500), $sides, true);       // a side of its own, no preset's
    $money = fn ($v) => \App\Support\Money::czk((float) $v)->format();
@endphp

@push('head')
<script>
    window.MP_SALES = {
        suggest: @json(route('api.tools.map.suggest')),
        pick: @json(route('api.tools.map.pick')),
        locate: @json(route('api.tools.map.locate')),
        move: @json(route('api.tools.map.move')),
        preview: @json(route('api.tools.map.preview')),
        create: @json(route('api.tools.map')),
        price: @json(route('api.sales.price')),
        files: @json(url('/api/files')),
        design: {{ \Illuminate\Support\Js::from($design) }},
        ownSide: {{ \Illuminate\Support\Js::from($ownSide) }},
        state: {{ \Illuminate\Support\Js::from($state) }},
        i18n: {{ \Illuminate\Support\Js::from(collect(['searching', 'none', 'pick', 'chosen', 'preview.loading', 'preview.failed', 'build.go', 'build.again', 'build.queued', 'build.ready', 'build.failed', 'build.stale', 'build.stage',
            'price.loading', 'price.failed', 'price.tiles.one', 'price.tiles.few', 'price.tiles.many', 'price.discount', 'price.frame', 'price.label', 'price.net', 'price.vat', 'price.gross', 'facts.tiles', 'facts.one', 'no_place', 'copied'])
            ->mapWithKeys(fn ($k) => [$k => __('sales.js.'.$k)])->merge(collect(['stage.queued', 'stage.heights', 'stage.photo', 'stage.outlines', 'stage.monument', 'stage.roofs', 'stage.monuments', 'stage.trees', 'stage.grid', 'stage.solid', 'stage.writing', 'stage.done',
            'stage.tile_data', 'stage.tile', 'stage.composing', 'stage.tile_files', 'move.centre', 'move.outside', 'move.moving', 'kind.place', 'kind.municipality', 'kind.part', 'kind.road', 'kind.address', 'kind.point'])->mapWithKeys(fn ($k) => ['map.'.$k => __('map.'.$k)]))->all()) }},
    };
</script>
@endpush

@section('content')
<div class="mx-auto max-w-3xl" id="sales-offer">
    <p class="text-sm"><a href="{{ route('sales.offers.index') }}" class="text-action-dark underline">← {{ __('sales.list.title') }}</a></p>
    <h1 class="mt-1 text-2xl font-extrabold">{{ $offer ? __('sales.form.title.edit', ['place' => $offer->municipality]) : __('sales.form.title.new') }}</h1>
    @include('partials.flash')
    @if($errors->any())
        <div class="note-warn mt-3 text-sm" role="alert">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
    @endif
    @unless($list['confirmed'])
        <p class="note-warn mt-3 text-sm" data-sales-placeholder role="note">{{ __('sales.form.placeholder') }}</p>
    @endunless
    @if($sent)
        <p class="note-ok mt-3 text-sm">{{ __('sales.form.sent', ['date' => $offer->sent_at->timezone(config('app.timezone'))->format('j. n. Y H:i'), 'email' => $offer->email]) }}
            <a class="underline" href="{{ $offer->publicUrl() }}" target="_blank" rel="noopener">{{ __('sales.list.open') }}</a></p>
    @endif

    <form id="sales-form" method="post" action="{{ $offer ? route('sales.offers.update', $offer) : route('sales.offers.store') }}" class="mt-4 space-y-5" novalidate>
        @csrf
        <input type="hidden" name="params" id="so-params" value="{{ $offer ? json_encode($params) : '' }}">
        <input type="hidden" name="place_name" id="so-place-name" value="{{ old('place_name', $offer?->place_name) }}">
        <input type="hidden" name="model" id="so-model" value="{{ $offer?->modelFile?->uuid }}">

        {{-- 1 · the municipality and the cut-out (locked once the offer has gone out: it keeps the price it was sent with) --}}
        <section class="card space-y-3 p-4" @if($sent) data-locked @endif>
            <h2 class="text-lg font-bold">1 · {{ __('sales.form.place') }}</h2>
            <fieldset @disabled($sent) class="space-y-3">
                <label class="lbl" for="so-place">{{ __('sales.form.place.label') }}</label>
                <div class="flex gap-2">
                    <input id="so-place" type="text" class="field !mt-0 min-w-0 flex-1" placeholder="{{ __('sales.form.place.placeholder') }}" autocomplete="off" maxlength="120" value="{{ $offer?->place_name }}">
                    <button type="button" id="so-search" class="btn-quiet shrink-0 !px-3">{{ __('map.place.search') }}</button>
                </div>
                <p class="hint !text-xs">{{ __('map.place.hint.cuzk') }}</p>
                <p id="so-place-state" class="hidden text-sm text-muted" aria-live="polite"></p>
                <div id="so-places" class="hidden space-y-1" role="listbox"></div>
                <p id="so-chosen" class="{{ $offer ? '' : 'hidden' }} rounded-lg bg-page px-3 py-2 text-sm font-medium text-ink" aria-live="polite">{{ $offer ? __('sales.js.chosen', ['name' => $offer->place_name]) : '' }}</p>

                <div>
                    <div class="lbl">{{ __('sales.form.area') }}</div>
                    <div class="mt-2 grid gap-2 sm:grid-cols-3" role="radiogroup">
                        @foreach(['window', 'village', 'rect'] as $o)
                            <label class="tool-choice !text-left"><input type="radio" name="so-area" data-so="area" value="{{ $o }}" class="sr-only" @checked($area === $o)>
                                <span class="block font-medium">{{ __('sales.form.area.'.$o) }}</span><span class="block text-xs font-normal opacity-80">{{ __('sales.form.area.'.$o.'.hint') }}</span></label>
                        @endforeach
                    </div>
                    <div class="mt-3 grid grid-cols-2 gap-3" data-so-when="rect">
                        @foreach(['cols', 'rows'] as $key)
                            <div>
                                <div class="text-sm font-medium">{{ __('map.c.'.$key) }}</div>
                                <div class="mt-1 flex flex-wrap gap-1.5" role="radiogroup">
                                    @foreach(['1', '2', '3', '4'] as $o)
                                        <label class="tool-choice"><input type="radio" name="so-{{ $key }}" data-so="{{ $key }}" value="{{ $o }}" class="sr-only" @checked(($params[$key] ?? '2') === $o)>{{ $o }}</label>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div>
                    <div class="lbl">{{ __('sales.form.side') }}</div>
                    <div class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                        @foreach($sides as $o)
                            <label class="tool-choice" data-so-side="{{ $o }}" data-tile-side="{{ in_array($o, $tileSides, true) ? 1 : 0 }}"><input type="radio" name="so-side" data-so="side" value="{{ $o }}" class="sr-only" @checked((int) ($params['side'] ?? 500) === $o)>{{ __('map.o.side.'.$o) }}</label>
                        @endforeach
                        {{-- one window: a side of its own in whole metres (MapBuilder::OWN_SIDE, clamped by the server too) --}}
                        <label class="tool-choice" data-so-side="own" data-tile-side="0"><input type="radio" name="so-side" data-so="side" value="{{ $ownOn ? (int) $params['side'] : 1000 }}" class="sr-only" id="so-side-own-pick" @checked($ownOn)>{{ __('map.o.side.own') }}</label>
                        <span class="{{ $ownOn ? 'inline-flex' : 'hidden' }} items-center gap-1.5 text-sm" id="so-side-own-box">
                            <input id="so-side-own" type="number" inputmode="numeric" class="field !mt-0 w-24 !py-1.5" min="{{ $ownSide['min'] }}" max="{{ $ownSide['max'] }}" step="{{ $ownSide['step'] }}" value="{{ $ownOn ? (int) $params['side'] : 1000 }}" aria-label="{{ __('map.c.side.own') }}">
                            <span class="text-muted">m</span>
                        </span>
                    </div>
                    <p class="hint mt-1 !text-xs">{{ __('sales.form.side.hint') }} {{ \App\Domain\Tools\MapBuilder::ownSideHint() }}</p>
                </div>
                <div>
                    <div class="lbl">{{ __('sales.form.plate') }}</div>
                    <div class="mt-2 flex flex-wrap gap-1.5" role="radiogroup">
                        @foreach($plates as $o)
                            <label class="tool-choice"><input type="radio" name="so-plate" data-so="plate" value="{{ $o }}" class="sr-only" @checked(($params['plate'] ?? '250') === $o)>{{ $o }} mm · {{ $money($list['tile'][$o]) }}</label>
                        @endforeach
                    </div>
                    <p class="hint mt-1 !text-xs">{{ __('sales.form.plate.hint') }}</p>
                </div>
                <div class="space-y-2">
                    @foreach(['trees', 'monuments'] as $flag)
                        <label class="flex items-start gap-3 text-sm"><input type="checkbox" data-so-flag="{{ $flag }}" class="mt-0.5 h-5 w-5 accent-ink" @checked($params[$flag] ?? true)>
                            <span><span class="font-medium">{{ __('map.flag.'.$flag) }}</span><br><span class="text-muted">{{ __('map.flag.'.$flag.'.hint') }}</span></span></label>
                    @endforeach
                </div>
            </fieldset>
        </section>

        {{-- 2 · the preview: the aerial photograph at once, the 3D model when it is built (about a minute; a village longer) --}}
        <section class="card space-y-3 p-4">
            <h2 class="text-lg font-bold">2 · {{ __('sales.form.preview') }}</h2>
            <div id="so-preview-box" class="{{ $offer ? '' : 'hidden' }}">
                <div class="relative overflow-hidden rounded-xl border border-line bg-white">
                    <img id="so-aerial" alt="{{ __('sales.form.preview.alt') }}" class="block aspect-square w-full touch-none select-none object-contain" draggable="false">
                    <div id="so-aerial-busy" class="absolute inset-0 hidden items-center justify-center bg-white/70 text-sm text-muted">{{ __('sales.js.preview.loading') }}</div>
                </div>
                <p id="so-facts" class="mt-1 text-sm text-muted" aria-live="polite"></p>
                {{-- one window moved before it is built: dragged in the photograph, or a quarter of the side by an arrow (as on /tools/map) --}}
                <div class="mt-2 {{ $area === 'window' ? '' : 'hidden' }}" data-so-when="window" @if($sent) data-locked @endif>
                    <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('map.move.label') }}">
                        <span class="text-sm font-medium">{{ __('map.move.label') }}</span>
                        @foreach(['n' => '↑', 's' => '↓', 'w' => '←', 'e' => '→'] as $way => $arrow)
                            <button type="button" class="btn-quiet !min-h-11 gap-1 !px-3 !py-1 text-sm" data-so-move="{{ $way }}" @disabled($sent)><span aria-hidden="true">{{ $arrow }}</span>{{ __('map.move.'.$way) }}</button>
                        @endforeach
                    </div>
                    <p id="so-move-centre" class="mt-1 text-xs text-muted" aria-live="polite"></p>
                    <p class="hint !text-xs">{{ __('map.move.hint') }}</p>
                </div>
            </div>
            <p id="so-preview-empty" class="hint {{ $offer ? 'hidden' : '' }}">{{ __('sales.form.preview.empty') }}</p>
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" id="so-build" class="btn-secondary" @disabled(! $offer || $sent)>{{ __('sales.js.build.go') }}</button>
                <p id="so-build-state" class="text-sm text-muted" role="status" aria-live="polite"></p>
            </div>
            <div id="so-viewer-box" class="hidden">
                <canvas id="so-viewer" class="block aspect-square w-full rounded-xl border border-line bg-white sm:aspect-[4/3]"></canvas>
                <p class="hint mt-1 !text-xs">{{ __('sales.form.viewer.hint') }}</p>
            </div>
            <p class="hint !text-xs">{{ __('sales.form.build.hint') }}</p>
        </section>

        {{-- 3 · the price at once, by the price list --}}
        <section class="card space-y-3 p-4">
            <h2 class="text-lg font-bold">3 · {{ __('sales.form.price') }}</h2>
            <div class="space-y-2">
                <label class="flex items-start gap-3 text-sm"><input type="checkbox" name="frame" value="1" id="so-frame" class="mt-0.5 h-5 w-5 accent-ink" @checked(old('frame', $offer?->frame)) @disabled($sent)>
                    <span><span class="font-medium">{{ __('sales.price.frame') }}</span> · {{ $money($list['frame']) }}</span></label>
                <label class="flex items-start gap-3 text-sm"><input type="checkbox" name="label" value="1" id="so-label" class="mt-0.5 h-5 w-5 accent-ink" @checked(old('label', $offer?->label)) @disabled($sent)>
                    <span><span class="font-medium">{{ __('sales.price.label') }}</span> · {{ $money($list['label']) }}</span></label>
                @if($sent)<input type="hidden" name="frame" value="{{ $offer->frame ? 1 : 0 }}"><input type="hidden" name="label" value="{{ $offer->label ? 1 : 0 }}">@endif
            </div>
            <div id="so-price" class="rounded-xl bg-page p-3 text-sm" aria-live="polite">
                @if($offer)
                    @php $p = (array) $offer->price; @endphp
                    <p class="font-semibold">{{ __('sales.price.net') }}: {{ $money($offer->price_net) }} · {{ __('sales.price.gross') }}: {{ $money($offer->price_gross) }}</p>
                @else
                    <p class="text-muted">{{ __('sales.js.no_place') }}</p>
                @endif
            </div>
            <p class="hint !text-xs">{{ __('sales.form.price.terms', ['days' => $list['valid_days'], 'delivery' => $list['delivery']]) }} {{ $list['vat_note'] }}</p>
        </section>

        {{-- 4 · the recipient --}}
        <section class="card space-y-3 p-4">
            <h2 class="text-lg font-bold">4 · {{ __('sales.form.recipient') }}</h2>
            <label class="lbl">{{ __('sales.field.municipality') }} *<input name="municipality" id="so-municipality" class="field" maxlength="160" required value="{{ old('municipality', $offer?->municipality) }}" autocomplete="organization"></label>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="lbl">{{ __('sales.field.contact_name') }}<input name="contact_name" class="field" maxlength="160" value="{{ old('contact_name', $offer?->contact_name) }}" autocomplete="name"></label>
                <label class="lbl">{{ __('sales.field.contact_role') }}<input name="contact_role" class="field" maxlength="160" value="{{ old('contact_role', $offer?->contact_role) }}" placeholder="{{ __('sales.field.contact_role.placeholder') }}"></label>
                <label class="lbl">{{ __('sales.field.email') }} *<input name="email" type="email" inputmode="email" class="field" maxlength="190" value="{{ old('email', $offer?->email) }}" autocomplete="email"></label>
                <label class="lbl">{{ __('sales.field.phone') }}<input name="phone" type="tel" inputmode="tel" class="field" maxlength="60" value="{{ old('phone', $offer?->phone) }}" autocomplete="tel"></label>
            </div>
            <label class="lbl">{{ __('sales.field.message') }}<textarea name="message" rows="2" class="field" maxlength="2000" placeholder="{{ __('sales.field.message.placeholder') }}">{{ old('message', $offer?->message) }}</textarea>
                <span class="block text-xs font-normal text-muted">{{ __('sales.field.message.hint') }}</span></label>
            <label class="lbl">{{ __('sales.field.note') }}<textarea name="note" rows="2" class="field" maxlength="4000">{{ old('note', $offer?->note) }}</textarea>
                <span class="block text-xs font-normal text-muted">{{ __('sales.field.note.hint') }}</span></label>
            <label class="lbl">{{ __('sales.field.next_step_on') }}<input type="date" name="next_step_on" class="field" value="{{ old('next_step_on', $offer?->next_step_on?->toDateString()) }}"></label>
        </section>

        <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap gap-2 border-t border-line bg-white/95 px-4 py-3 backdrop-blur sm:static sm:mx-0 sm:border-0 sm:bg-transparent sm:p-0">
            @if($sent)
                <button type="submit" name="action" value="save" class="btn-secondary flex-1 sm:flex-none">{{ __('sales.form.save.recipient') }}</button>
            @else
                <button type="submit" name="action" value="save" class="btn-secondary flex-1 sm:flex-none" data-so-submit>{{ __('sales.form.save') }}</button>
                <button type="submit" name="action" value="send" class="btn-primary flex-1 sm:flex-none" data-so-submit @disabled(! $list['confirmed'])>{{ __('sales.form.send') }}</button>
            @endif
        </div>
    </form>
    @if($sent)
        <form method="post" action="{{ route('sales.offers.resend', $offer) }}" class="mt-3">@csrf<button class="btn-quiet">{{ __('sales.list.resend') }}</button></form>
    @endif
    <p class="mt-6 text-xs text-muted">{{ $credit }} · <a class="underline" href="{{ \App\Support\CuzkCredit::TERMS }}" target="_blank" rel="noopener">{{ __('map.attribution.cuzk.terms') }}</a></p>
</div>
@endsection
