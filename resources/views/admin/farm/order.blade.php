@extends('layouts.app', ['title' => ($order->number ?? '#'.$order->id).' · admin', 'noindex' => true])

@php
    $job = $order->printJobs->last();
@endphp

@section('content')
@include('admin.farm.nav')

<div class="mt-4 flex flex-wrap items-center justify-between gap-2">
    <h1 class="text-xl font-extrabold">{{ $order->number ?? '#'.$order->id }} · {{ $order->modelFile?->original_name }}</h1>
    <span class="rounded-full bg-action-soft px-3 py-1 text-sm font-bold text-action-dark">{{ __('farm.status.'.$order->status) }}</span>
</div>
@if($cancelState = $order->cancelState())
    {{-- cancelled on the web, not on the printer: not a finished matter until the printer says so (docs/AM.md §13) --}}
    <p class="mt-2 rounded-lg {{ $cancelState === \App\Models\FarmCommand::CANCEL_REFUSED ? 'bg-red-50 text-red-800' : 'bg-amber-50 text-amber-900' }} px-3 py-2 text-sm" data-cancel-state="{{ $cancelState }}"><strong>{{ __('farm.admin.cancel.'.$cancelState) }}</strong> · {{ __('farm.admin.cancel.'.$cancelState.'_hint') }}</p>
@endif
@if($order->error)<p class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $order->error }}@if($order->error_detail) · {{ $order->error_detail }}@endif</p>@endif
@if($order->isStopped())
    {{-- the print ended on the printer unfinished and the order waits for the operator's word: it never starts again by itself,
         not even when the plate is confirmed as clear (docs/AL.md §25) --}}
    <section class="mt-3 rounded-2xl border border-amber-300 bg-amber-50 p-4" data-stopped>
        <h2 class="font-bold text-amber-900">{{ __('farm.admin.stopped.title') }}</h2>
        <p class="mt-1 text-sm text-amber-900">{{ __('farm.admin.stopped.text') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <form method="post" action="{{ route('admin.farm.orders.reprint', $order) }}">@csrf<button class="btn-primary text-sm" @disabled(! $order->canMoveTo(\App\Models\FarmOrder::STATUS_QUEUED))>{{ __('farm.admin.stopped.reprint') }}</button></form>
            <form method="post" action="{{ route('admin.farm.orders.status', $order) }}" onsubmit="return confirm(@js(__('farm.admin.stopped.cancel_confirm')))">@csrf<input type="hidden" name="to" value="cancelled"><button class="btn-quiet text-sm text-red-700">{{ __('farm.admin.stopped.cancel') }}</button></form>
        </div>
        <p class="mt-2 text-xs text-amber-900">{{ $order->canMoveTo(\App\Models\FarmOrder::STATUS_QUEUED) ? __('farm.admin.stopped.hint', ['printer' => (string) $order->printer?->name]) : __('farm.admin.stopped.no_files') }}</p>
    </section>
@endif

@if($order->isSeriesPiece() && $order->parent)
    <p class="mt-2 rounded-lg bg-action-soft px-3 py-2 text-sm" data-piece-of>Kus {{ $order->piece }} z {{ $order->parent->plates }} série trofejí <a class="underline" href="{{ route('admin.farm.orders.show', $order->parent) }}">{{ $order->parent->number }}</a>: {{ \App\Domain\Farm\TrophySeriesPrints::line((array) $order->series) }}@if($order->series['color'] ?? null) · {{ \App\Domain\Tools\TrophyColors::label($order->series['color']) }}@endif. Vytištěný kus se započítá do série sám; zastavený kus vytiskněte znovu samostatně.</p>
    @if(! empty($order->series['wait']) && in_array($order->status, ['uploaded', 'queued'], true))
        <div class="mt-2 rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-900" data-filament-wait>
            <p class="font-bold">{{ \App\Domain\Farm\TrophyFilament::text((array) $order->series['wait']['missing']) }}</p>
            <p class="mt-1 text-xs">Kus se netiskne jinou barvou: čeká, až cívku doplníte. Po doplnění uložte náplně cívek nebo stiskněte tlačítko.</p>
            <form method="post" action="{{ route('admin.farm.orders.filament', $order) }}" class="mt-2">@csrf<button class="btn-primary text-sm">Filament doplněn</button></form>
        </div>
    @endif
@elseif($order->isPiece() && $order->parent)
    <p class="mt-2 rounded-lg bg-action-soft px-3 py-2 text-sm" data-piece-of>Díl {{ $order->piece }} z {{ $order->parent->plates }} velké sochy <a class="underline" href="{{ route('admin.farm.orders.show', $order->parent) }}">{{ $order->parent->number }}</a>. Vytištěný díl se započítá do sochy sám.</p>
@endif
@if($order->isGiant())
    @include('admin.farm._giant')
@endif
@if($order->isSeries())
    @include('admin.farm._trophy_series')
@endif

<div class="mt-4 grid gap-4 lg:grid-cols-[1.2fr_1fr]">
    <div class="space-y-4">
        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
            @php
                // an order by parts: every plate with the colour of its spool (the design's colour while none is chosen)
                $partViews = collect($order->partPlates())->filter(fn ($p) => $order->absolutePartStlPath($p))->map(fn ($p) => [
                    'url' => route('farm.orders.part_model', [$order, $p['part']]),
                    'hex' => \App\Models\FarmPrinterSlot::with('color')->find($p['slot_id'] ?? 0)?->color?->hex ?? ($order->modelFile?->tool_params['part_colors'][$p['part']]['hex'] ?? null),
                ])->values();
            @endphp
            <canvas id="admin-farm-viewer" data-model="{{ route('farm.orders.model', $order) }}" @if($partViews->count() >= 2) data-parts="{{ $partViews->toJson() }}" @if($order->onePlate()) data-together="1" @endif @endif class="block h-[45vh] w-full touch-none"></canvas>
        </div>
        @if($order->timelapse_path)
            <figure class="rounded-2xl border border-slate-200 bg-white p-3">
                <video src="{{ route('admin.farm.orders.timelapse', $order) }}" controls muted playsinline loop class="w-full rounded-xl"></video>
                <figcaption class="mt-1 text-xs text-slate-500">{{ __('farm.order.timelapse') }}</figcaption>
            </figure>
        @endif
        {{-- the photo of the finished print right under its video: the phone's camera or gallery, sent at once (PrintPhotos made presentable in the worker: the end of the videos, the order page, the trust block) --}}
        <section id="foto" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-print-photo>
            <h2 class="font-bold">Fotka výtisku</h2>
            @if($order->photoUrl())
                <a href="{{ $order->photoUrl() }}" target="_blank" rel="noopener"><img src="{{ $order->photoUrl() }}" alt="fotka výtisku" class="mt-2 w-full rounded-xl border border-slate-200"></a>
                <p class="mt-1 text-xs text-slate-500">podklad {{ $order->photo_meta['bg'] ?? '—' }} · {{ match (\App\Domain\Farm\PrintPhotos::cutState((array) $order->photo_meta)) { 'cut' => 'pozadí odstraněno', 'uncut' => ! empty($order->photo_meta['as_is']) ? 'fotka tak, jak je' : 'pozadí ponecháno (výřez nic nenašel: '.($order->photo_meta['cut_error'] ?? '').')', 'empty' => 'výřez prázdný – přepočítat (farm:photo --redo-videos --apply --ids='.$order->number.')', default => 'pozadí ponecháno (rembg nebyl k dispozici)' } }}
                    @if($order->photoUrl('short')) · <a class="underline" href="{{ $order->photoUrl('short') }}" target="_blank" rel="noopener">9:16</a>@endif
                    @if($order->photoUrl('cutout')) · <a class="underline" href="{{ $order->photoUrl('cutout') }}" target="_blank" rel="noopener">výřez PNG</a>@endif</p>
                <div class="mt-2 flex flex-wrap gap-x-4">
                    @if($order->photo_meta['source'] ?? null)
                        <form method="post" action="{{ route('admin.farm.orders.print_photo.again', $order) }}">@csrf<input type="hidden" name="as_is" value="{{ empty($order->photo_meta['cut']) ? 0 : 1 }}"><button class="min-h-11 underline">{{ empty($order->photo_meta['cut']) ? 'Odstranit pozadí' : 'Nechat fotku, jak je' }}</button></form>
                    @endif
                    <form method="post" action="{{ route('admin.farm.orders.print_photo.delete', $order) }}" onsubmit="return confirm('Smazat fotku výtisku? Videa se přestaví bez ní.')">@csrf<button class="min-h-11 text-red-700 underline">Smazat fotku</button></form>
                </div>
            @else
                @if($order->photo_meta['error'] ?? null)<p class="mt-1 text-xs text-red-700">Poslední fotka se nepoužila: {{ $order->photo_meta['error'] }}</p>@endif
                <p class="mt-1 text-xs text-slate-600">Zatím žádná. Vyfoťte výtisk telefonem; pozadí se odstraní a kus se položí na podklad ve velikostech pro web, Short a konec videa.</p>
            @endif
            @php
                // ?photo_wait=1 comes back from an upload: look again every 5 s (at most 12 times) until this upload's photo is there
                $photoFresh = ! empty($order->photo_meta['at']) && \Illuminate\Support\Carbon::parse($order->photo_meta['at'])->gt(now()->subMinutes(2));
                $photoWait = request()->boolean('photo_wait') && ! $photoFresh && empty($order->photo_meta['error']);
            @endphp
            @if($photoWait)
                <p class="mt-2 rounded-lg bg-action-soft/40 px-3 py-2 text-xs font-semibold" data-photo-wait>Fotka se zpracovává; stránka se sama obnoví, až bude hotová.</p>
                <script>
                    (() => { const key = 'photo-wait-{{ $order->id }}'; let n = 0; try { n = +sessionStorage.getItem(key) || 0; } catch (e) {}
                        if (n < 12) { try { sessionStorage.setItem(key, n + 1); } catch (e) {} setTimeout(() => location.reload(), 5000); }
                        else { try { sessionStorage.removeItem(key); } catch (e) {} } })();
                </script>
            @endif
            <form method="post" action="{{ route('admin.farm.orders.print_photo', $order) }}" enctype="multipart/form-data" class="mt-3" data-photo-form>@csrf
                <div class="grid gap-2">
                    {{-- a label styled as a button: the file input inside opens the camera (capture) or the gallery, and the form goes at once --}}
                    <label class="btn-primary flex min-h-16 w-full cursor-pointer items-center justify-center text-lg">Vyfotit
                        <input type="file" name="photo" accept="image/*" capture="environment" class="sr-only" data-photo-input></label>
                    <label class="btn-quiet flex min-h-16 w-full cursor-pointer items-center justify-center text-lg">Z galerie
                        <input type="file" name="photo" accept="image/*,.heic" class="sr-only" data-photo-input></label>
                </div>
                <label class="mt-2 flex min-h-11 items-center gap-2"><input type="checkbox" name="as_is" value="1" class="h-5 w-5 accent-action"> Nechat fotku, jak je (pozadí zůstane)</label>
                <p class="mt-2 hidden text-center font-semibold" data-photo-busy>Nahrávám a zpracovávám…</p>
                <label class="mt-2 flex items-center gap-2 text-xs text-slate-600">Podklad
                    <select name="bg" class="rounded-lg border border-slate-300 px-2 py-1 text-xs">
                        <option value="">automaticky (podle druhu modelu)</option>
                        @foreach(\App\Domain\Farm\PrintPhotos::backgrounds() as $bg)<option value="{{ $bg }}">{{ $bg }}@if(! empty(\App\Domain\Farm\PrintPhotos::scenes()[$bg]['placeholder'])) (zástupná scéna)@endif</option>@endforeach
                    </select></label>
                <script>
                    (() => { const form = document.currentScript.closest('form'); const busy = form.querySelector('[data-photo-busy]');
                        form.querySelectorAll('[data-photo-input]').forEach((input) => input.addEventListener('change', () => {
                            if (! input.files.length) return;
                            // only the chosen input is sent: the other one would send an empty file under the same name
                            form.querySelectorAll('[data-photo-input]').forEach((o) => { if (o !== input) o.disabled = true; });
                            form.querySelectorAll('label').forEach((l) => l.classList.add('opacity-60', 'pointer-events-none'));
                            busy.classList.remove('hidden');
                            form.submit();
                        })); })();
                </script>
            </form>
        </section>
        @if($job && $job->snapshot_path)
            <figure class="rounded-2xl border border-slate-200 bg-white p-3">
                <img src="{{ route('admin.farm.orders.snapshot', $order) }}?t={{ $job->snapshot_at?->timestamp }}" alt="{{ __('farm.order.camera') }}" class="w-full rounded-xl" id="admin-snapshot">
                <script>if (@json($order->status === 'printing')) setInterval(() => { const i = document.getElementById('admin-snapshot'); i.src = i.src.split('?')[0] + '?t=' + Date.now(); }, 15000);</script>
                <figcaption class="mt-1 text-xs text-slate-500">{{ __('farm.order.camera') }} · {{ $job->snapshot_at?->format('j. n. H:i:s') }}</figcaption>
            </figure>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">
            <h2 class="font-bold">{{ __('farm.admin.history') }}</h2>
            <ol class="mt-2 space-y-1">
                @foreach($order->events as $e)
                    <li><span class="text-xs text-slate-500">{{ $e->created_at->format('j. n. H:i:s') }}</span> {{ $e->from ?? '∅' }} → <strong>{{ $e->to }}</strong> <span class="text-slate-500">({{ $e->actor }})</span>@if($e->note) · {{ $e->note }}@endif</li>
                @endforeach
            </ol>
            @if($order->printJobs->isNotEmpty())
                <h3 class="mt-3 font-semibold">Print jobs</h3>
                <ul class="mt-1 space-y-1 text-xs text-slate-600">
                    @foreach($order->printJobs as $j)
                        <li>#{{ $j->id }} · {{ $j->status }} · {{ round($j->progress) }} % · slot {{ $j->slot + 1 }} @if($j->print_duration_s)· {{ $j->stats_estimated ? '≈ ' : '' }}{{ round($j->print_duration_s / 60) }} min @endif @if($j->filament_used_mm)· {{ $j->stats_estimated ? '≈ ' : '' }}{{ round($j->filament_used_mm / 1000, 2) }} m @endif @if($j->stats_estimated)· {{ __('farm.admin.estimated_stats') }} @endif @if($j->message)· {{ $j->message }}@endif
                            @if($j->messages)
                                {{-- everything the printer said about this job, newest first (the last 20; agent 0.2.9) --}}
                                <ul class="ml-3 mt-0.5 space-y-0.5 border-l border-slate-200 pl-2" data-job-messages="{{ $j->id }}">
                                    @foreach($j->messageHistory() as $m)<li><span class="text-slate-400">{{ \Illuminate\Support\Carbon::parse($m['t'])->format('j. n. H:i:s') }}</span> {{ $m['m'] }}</li>@endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @php $overridesLocked = ! in_array($order->status, ['uploaded', 'sliced', 'failed', 'paid'], true); @endphp
        <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">
            <h2 class="font-bold">Přepisy nastavení sliceru pro tuhle zakázku</h2>
            <p class="mt-1 text-xs text-slate-600">JSON objekt s klíči procesního profilu OrcaSlicer, například
                <code>{"wall_loops": "3", "sparse_infill_density": "20%", "sparse_infill_pattern": "gyroid", "top_shell_layers": "5"}</code>.
                Má přednost před předvolbami i před nastavením zákazníka. Po uložení se zakázka naslicuje a (u nezaplacené) nacení znovu.
                @if($order->print_settings) Zákazník zadal: <code>{{ json_encode($order->print_settings) }}</code>.@endif</p>
            <form method="post" action="{{ route('admin.farm.orders.overrides', $order) }}" class="mt-2">@csrf
                <textarea name="overrides" rows="3" @disabled($overridesLocked) class="w-full rounded-lg border border-slate-300 px-3 py-2 font-mono text-xs" placeholder='{"wall_loops": "3"}'>{{ old('overrides', $order->admin_overrides ? json_encode($order->admin_overrides, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '') }}</textarea>
                <div class="mt-2 flex items-center gap-3">
                    <button class="btn-quiet min-h-0 px-3 py-2 text-sm" @disabled($overridesLocked)>Uložit a naslicovat znovu</button>
                    @if($overridesLocked)<span class="text-xs text-slate-500">Zakázka už je ve frontě nebo dál; přepisy jdou měnit jen před zařazením.</span>@endif
                </div>
            </form>
        </section>

        <details class="rounded-2xl border border-slate-200 bg-white p-4 text-xs">
            <summary class="cursor-pointer text-sm font-bold">Slice parameters (reproducibility)</summary>
            <pre class="mt-2 overflow-x-auto whitespace-pre-wrap">{{ json_encode(['slice_params' => $order->slice_params, 'slice_result' => $order->slice_result, 'orientation' => $order->orientation, 'check' => $order->check, 'gcode_sha256' => $order->gcode_sha256], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
        </details>
    </div>

    <div class="space-y-4">
        @if($order->isTest())
            @php $tp = (array) $order->test_params; $cand = (array) ($tp['candidate'] ?? []); @endphp
            <section class="rounded-2xl border border-action bg-action-soft/40 p-4 text-sm">
                <h2 class="font-bold">Testovací tisk · {{ __('farm.test.object.'.($tp['object'] ?? 'quick')) }}</h2>
                <p class="mt-1 text-xs text-slate-600">Ladění: @if($order->printerMaterial)<a class="underline" href="{{ route('admin.farm.tuning.edit', $order->printerMaterial) }}">{{ $order->printerMaterial->label() }} na {{ $order->printer?->name }}</a> (verze {{ $tp['row_version'] ?? '?' }})@else — @endif</p>
                <p class="mt-1 text-xs text-slate-600">Zkoušeno: tryska {{ $cand['nozzle_temp'] ?? '—' }} / {{ $cand['nozzle_temp_first'] ?? '—' }} °C · podložka {{ $cand['bed_temp'] ?? '—' }} °C</p>
                @if(! empty($tp['temps']))<p class="mt-1 text-xs text-slate-600">Patra zdola ({{ $tp['floor_mm'] ?? 10 }} mm): {{ implode(' · ', array_map(fn ($i, $v) => ($i + 1).': '.$v.' °C', array_keys($tp['temps']), $tp['temps'])) }}@if(isset($tp['floors_set'])) · do G-code zapsáno {{ $tp['floors_set'] }} přechodů @endif</p>@endif
                @if(! empty($tp['features']))
                    <details class="mt-1 text-xs"><summary class="cursor-pointer">Co na objektu sledovat</summary>
                        <ul class="mt-1 list-disc pl-4 text-slate-600">@foreach($tp['features'] as $f)<li>{{ $f['name'] }}@isset($f['index']) {{ $f['index'] }}@endisset: {{ implode(', ', $f['checks'] ?? []) }}</li>@endforeach</ul>
                    </details>
                @endif
                @if(in_array($order->status, ['done', 'handed_over']) && $order->printerMaterial)
                    <a href="{{ route('admin.farm.tuning.edit', $order->printerMaterial) }}#tests" class="btn-primary mt-2 w-full text-sm">Vyhodnotit a převzít nastavení</a>
                @endif
            </section>
        @endif
        <section class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">
            <dl class="grid grid-cols-2 gap-x-3 gap-y-1">
                <dt class="text-slate-500">E-mail</dt><dd>@if($order->user){{ $order->user->email }} <span class="text-xs text-slate-500">(@money($balance))</span>@else{{ __('farm.guest.admin_guest') }}@endif</dd>
                <dt class="text-slate-500">{{ __('farm.admin.nav.printers') }}</dt><dd>{{ $order->printer?->name ?? '—' }} · slot {{ ($order->slot?->slot ?? 0) + 1 }}</dd>
                <dt class="text-slate-500">{{ __('farm.order.color') }}</dt><dd>{{ $order->material?->code }} {{ $order->color?->name ?? '—' }}@if($order->slot) <span class="font-mono text-xs" title="farma, tiskárna, slot">{{ $order->slot->code() }}</span>@endif
                    {{-- a spool of a kind that breaks in the changer: the operator feeds it straight from the holder --}}
                    @if($order->manualOnly())<span class="ml-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800" data-manual-only>{{ __('farm.admin.manual_only_badge') }}</span>@endif
                    @if(count($order->spoolLines()) > 1)<span class="block text-xs text-slate-600">{{ $order->spoolText() }}</span>@endif</dd>
                @if($changeSlots = $order->colorSlots())
                    @php($changeColors = \App\Models\FarmColor::whereIn('id', array_column($changeSlots, 'color_id'))->get()->keyBy('id'))
                    {{-- colours one on another: the spool the machine switches to at every height --}}
                    <dt class="text-slate-500">{{ __('farm.order.changes_title') }}</dt><dd>@foreach($changeSlots as $i => $c){{ $i ? ', ' : '' }}{{ number_format($c['z'], 1, ',', ' ') }} mm → {{ $changeColors->get($c['color_id'])?->name ?? '—' }}@endforeach</dd>
                @endif
                @if($order->isByParts() && ($partPlates = $order->partPlates()))
                    @php($partColors = \App\Models\FarmColor::whereIn('id', array_filter(array_column($partPlates, 'color_id')))->get()->keyBy('id'))
                    {{-- printed by parts: one plate per part from its own spool; every plate's G-code already selects that slot --}}
                    <dt class="text-slate-500">{{ __('farm.order.parts_title') }}</dt><dd>
                        {{-- one plate of several filaments: one file, T<n> per part, the machine changes spools (the header names the slots) --}}
                        @if($order->onePlate())<span class="mr-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800" data-one-plate>jedna podložka · {{ __('farm.order.b_changes') }} {{ (int) ($order->slice_result['changes'] ?? 0) }}× · T{{ implode(' T', array_map(fn ($n, $s) => $n.'→slot '.($s + 1), array_keys($order->filamentSlots()), $order->filamentSlots())) }}</span>@endif
                        @foreach($partPlates as $i => $p){{ $i ? ' · ' : '' }}
                            @php($partName = ($order->onePlate() ? 'T'.(((int) ($p['extruder'] ?? 1)) - 1) : ($i + 1).'.').' '.\App\Domain\Farm\OrderService::partLabel($order->modelFile, (string) $p['part']))
                            @if($order->absoluteGcodePath($order->onePlate() ? 1 : $i + 1))<a class="underline" href="{{ route('admin.farm.orders.gcode', [$order, 'plate' => $order->onePlate() ? 1 : $i + 1]) }}">{{ $partName }}</a>
                            @else{{ $partName }}
                            @endif → {{ $partColors->get($p['color_id'] ?? 0)?->name ?? $order->color?->name ?? '—' }}@if(isset($p['minutes'])) ({{ $p['minutes'] }} min{{ isset($p['grams']) ? ', '.$p['grams'].' g' : '' }})@elseif(isset($p['grams'])) ({{ $p['grams'] }} g)@endif @endforeach</dd>
                @endif
                <dt class="text-slate-500">{{ __('farm.quality.label') }} / {{ __('farm.strength.label') }}</dt><dd>{{ $order->quality }} / {{ $order->strength }}</dd>
                @if($order->copies > 1)<dt class="text-slate-500">{{ __('farm.copies.label') }}</dt><dd>{{ $order->plates > 1 ? __('farm.copies.plates', ['n' => $order->copies, 'p' => $order->plates, 'layout' => implode(' + ', $order->plateLayout())]) : __('farm.copies.note', ['n' => $order->copies]) }}@if($order->plates > 1) · {{ __('farm.copies.plate_of', ['i' => $order->plates_done, 'p' => $order->plates]) }}@endif</dd>@endif
                <dt class="text-slate-500">{{ __('farm.order.dims') }}</dt><dd>@if($order->check){{ implode(' × ', array_map(fn ($v) => round($v, 1), $order->check['dims'] ?? [])) }} mm @endif</dd>
                <dt class="text-slate-500">{{ __('farm.order.time') }}</dt><dd>{{ $order->est_minutes }} min</dd>
                <dt class="text-slate-500">{{ __('farm.order.weight') }}</dt><dd>{{ $order->est_grams }} g · {{ $order->est_meters }} m</dd>
                <dt class="text-slate-500">{{ __('farm.order.supports') }}</dt><dd>{{ $order->supports_used ? '✓' : '—' }}</dd>
                <dt class="text-slate-500">{{ __('farm.order.price') }}</dt><dd class="font-semibold">@if($order->price_total)@money($order->total())@if($order->shipping_price > 0) <span class="font-normal text-slate-500">({{ __('farm.order.b_shipping') }} @money($order->shipping_price, $order->currency))</span>@endif @else — @endif</dd>
                <dt class="text-slate-500">{{ __('farm.order.delivery') }}</dt><dd>{{ __('farm.delivery.'.$order->delivery) }}@if($order->shipping_address) · {{ implode(', ', array_filter(\Illuminate\Support\Arr::only($order->shipping_address, ['name', 'phone', 'email', 'pickup_point_name', 'street', 'zip', 'city', 'country']))) }}@endif
                    @if($order->isParcel())<span class="block text-xs text-slate-500">{{ app(\App\Domain\Farm\Shipping::class)->parcelGrams($order) }} g @if($order->shipping_address['carrier_id'] ?? null)· carrier {{ $order->shipping_address['carrier_id'] }}@endif @if($order->shipping_address['pickup_point_id'] ?? null)· {{ $order->shipping_address['pickup_point_id'] }}@endif</span>@endif
                    @if($order->packeta_barcode)<span class="block text-xs"><a href="{{ $order->tracking_url }}" target="_blank" rel="noopener" class="text-action-dark underline">{{ $order->packeta_barcode }}</a> · {{ $order->shipped_at?->format('j. n. Y H:i') }} · <a href="{{ route('admin.farm.orders.label', $order) }}" target="_blank" class="text-action-dark underline">{{ __('farm.admin.label') }}</a> <span title="{{ __('farm.admin.label_a4_hint') }}">({{ __('farm.admin.label_a4') }} @for($q = 1; $q <= 4; $q++) <a href="{{ route('admin.farm.orders.label', $order) }}?pos={{ $q }}" target="_blank" class="text-action-dark underline">{{ $q }}</a>@endfor)</span>@if($order->packeta_consign_code) · {{ __('farm.admin.zbox_code') }}: <b class="font-mono">{{ trim(chunk_split($order->packeta_consign_code, 3, ' ')) }}</b>@endif</span>@endif</dd>
                @if($order->note)<dt class="text-slate-500">{{ __('farm.admin.note') }}</dt><dd>{{ $order->note }}</dd>@endif
                @if($order->terms_accepted_at)<dt class="text-slate-500">Terms</dt><dd>{{ $order->terms_version }} · {{ $order->terms_accepted_at->format('j. n. Y H:i') }} · {{ $order->terms_ip }}</dd>@endif
            </dl>
            @if($eta)<p class="mt-2 text-xs text-slate-600">{{ __('farm.admin.eta', ['start' => $eta['start_in'].' min', 'finish' => $eta['finish_in'].' min']) }}@if($eta['blocked']) · {{ __('farm.order.blocked_'.$eta['blocked']) }}@endif</p>@endif
            @if($order->absoluteGcodePath())<a href="{{ route('admin.farm.orders.gcode', $order) }}" class="btn-secondary mt-3 w-full text-sm">⬇ {{ __('farm.admin.download_gcode') }}</a>@endif
            @if($order->filesPruned())
                <p class="mt-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600" data-files-pruned>{{ __('farm.admin.files_pruned', ['days' => config('farm.files_retention_days')]) }}
                    @if($order->status === 'failed') {{ __('farm.admin.files_pruned_again') }}
                    @endif
                </p>
            @endif
        </section>

        {{-- priced before the slice (docs/AN.md §27): the price paid and the one the slice came to, side by side; a slice much
             dearer than the price paid holds the order here until it is approved (prints for the price paid) or cancelled --}}
        @if(isset($order->price['quote'], $order->price['sliced_print_total']))
            @php($paidPrint = (float) ($order->price['print_before_discount'] ?? $order->price['print_total'] ?? 0))
            @php($slicedPrint = (float) ($order->price['hold']['sliced'] ?? $order->price['sliced_print_total']))
            <section class="rounded-2xl border {{ isset($order->price['hold']) ? 'border-amber-300 bg-amber-50' : 'border-slate-200 bg-white' }} p-4 text-sm" id="farm-quote-check">
                <h2 class="font-bold">{{ __('farm.admin.quote.title') }}</h2>
                <p class="mt-1">{{ __('farm.admin.quote.line', ['quoted' => \App\Support\Money::of($paidPrint, (string) $order->currency)->format(), 'sliced' => \App\Support\Money::of($slicedPrint, (string) $order->currency)->format(),
                    'diff' => ($slicedPrint >= $paidPrint ? '+' : '').($paidPrint > 0 ? round(($slicedPrint / $paidPrint - 1) * 100) : 0).' %']) }}</p>
                @if(isset($order->price['hold']) && $order->status === 'paid' && ! $order->approved_at)
                    <p class="mt-2 text-amber-900">{{ __('farm.admin.quote.hold', ['percent' => (float) config('farm.quote.hold_percent'), 'czk' => (float) config('farm.quote.hold_czk')]) }}</p>
                    {{-- the other answer next to "Schválit k tisku" below: cancelled by the operator, the money goes back --}}
                    <form method="post" action="{{ route('admin.farm.orders.status', $order) }}" class="mt-3" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('farm.order.cancel_confirm') }}">@csrf
                        <input type="hidden" name="to" value="cancelled"><input type="hidden" name="note" value="dearer slice than the price paid">
                        <button class="btn-secondary w-full">{{ __('farm.order.cancel') }}</button>
                    </form>
                @endif
            </section>
        @endif

        @if($order->status === 'paid' && ! $order->approved_at)
            <form method="post" action="{{ route('admin.farm.orders.approve', $order) }}" class="rounded-2xl border border-amber-300 bg-amber-50 p-4" id="farm-approve">@csrf
                {{-- a delivery to agree (Shipping::INDIVIDUAL): the operator calls first; approving is what starts the print --}}
                @if($order->isIndividual())
                    <p class="mb-3 text-sm text-amber-900">{{ __('farm.admin.individual_todo', ['phone' => $order->shipping_address['phone'] ?? '—', 'email' => $order->shipping_address['email'] ?? $order->user?->email ?? '—']) }}</p>
                @endif
                <button class="btn-primary w-full">{{ __($order->isIndividual() ? 'farm.admin.approve_individual' : 'farm.admin.approve') }}</button>
            </form>
        @endif

        {{-- a finished print that leaves as a parcel: one button announces it to Packeta, hands the order over and mails the tracking link --}}
        @if($order->status === 'done' && $order->isParcel())
            <form method="post" action="{{ route('admin.farm.orders.ship', $order) }}" class="rounded-2xl border border-line bg-action-soft p-4 text-sm">@csrf
                <button class="btn-primary w-full">{{ __('farm.admin.ship') }}</button>
                <p class="mt-2 text-xs text-slate-600">{{ __('farm.admin.ship_hint') }}</p>
            </form>
        @endif

        {{-- an ordinary letter (Shipping::LETTER): no carrier, so the address to print and one button once it was posted; and the
             way out when it does not go into an envelope: a parcel to the same address, the farm bears the difference --}}
        @if($order->isLetter() && $order->paid_at && ! $order->shipped_at && ! in_array($order->status, ['handed_over', 'cancelled', 'failed'], true))
            <section class="rounded-2xl border {{ isset($order->price['hold_letter']) ? 'border-amber-300 bg-amber-50' : 'border-line bg-action-soft' }} p-4 text-sm" id="farm-letter">
                <h2 class="font-bold">{{ __('farm.admin.letter.title') }}</h2>
                @php($to = (array) $order->shipping_address)
                <p class="mt-1">{{ $to['name'] ?? '' }}<br>{{ $to['street'] ?? '' }}<br>{{ trim(($to['zip'] ?? '').' '.($to['city'] ?? '')) }}</p>
                <p class="mt-1 text-xs text-slate-600">{{ __('farm.admin.letter.weight', ['grams' => app(\App\Domain\Farm\Shipping::class)->letterGrams($order)]) }}</p>
                @if(isset($order->price['hold_letter']))
                    <p class="mt-2 text-amber-900">{{ __('farm.admin.letter.hold', ['grams' => $order->price['hold_letter']['grams'] ?? '?', 'max' => app(\App\Domain\Farm\Shipping::class)->letter()['max_g']]) }}</p>
                @endif
                <a href="{{ route('admin.farm.orders.letter_label', $order) }}" target="_blank" class="btn-secondary mt-3 w-full text-sm">{{ __('farm.admin.letter.label') }}</a>
                @if($order->status === 'done')
                    <form method="post" action="{{ route('admin.farm.orders.ship_letter', $order) }}" class="mt-2">@csrf
                        <button class="btn-primary w-full">{{ __('farm.admin.letter.sent') }}</button>
                        <p class="mt-2 text-xs text-slate-600">{{ __('farm.admin.letter.sent_hint') }}</p>
                    </form>
                @endif
                <form method="post" action="{{ route('admin.farm.orders.letter_parcel', $order) }}" class="mt-2" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('farm.admin.letter.parcel_confirm') }}">@csrf
                    <button class="btn-quiet w-full text-sm">{{ __('farm.admin.letter.parcel') }}</button>
                </form>
            </section>
        @elseif($order->isLetter() && $order->shipped_at)
            <section class="rounded-2xl border border-line bg-white p-4 text-sm" id="farm-letter">
                <h2 class="font-bold">{{ __('farm.admin.letter.title') }}</h2>
                <p class="mt-1">{{ __('farm.admin.letter.was_sent', ['date' => $order->shipped_at->format('j. n. Y H:i')]) }}</p>
            </section>
        @endif

        {{-- the parcel was lost, came back or a replacement print goes out: a second parcel with the order's numbers (OrderFlow::reship);
             the first one stays in the history below and the customer gets the tracking mail again --}}
        @if($order->status === 'handed_over' && $order->packeta_packet_id)
            <form method="post" action="{{ route('admin.farm.orders.reship', $order) }}" class="rounded-2xl border border-line bg-white p-4 text-sm" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('farm.admin.reship_confirm', ['barcode' => $order->packeta_barcode]) }}">@csrf
                <button class="btn-secondary w-full">{{ __('farm.admin.reship') }}</button>
                <p class="mt-2 text-xs text-slate-600">{{ __('farm.admin.reship_hint') }}</p>
            </form>
        @endif

        @if($targets)
            <form method="post" action="{{ route('admin.farm.orders.status', $order) }}" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">@csrf
                <h2 class="font-bold">{{ __('farm.admin.change_status') }}</h2>
                <select name="to" class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                    @foreach($targets as $t)<option value="{{ $t }}">{{ __('farm.status.'.$t) }}</option>@endforeach
                </select>
                <input name="note" maxlength="500" placeholder="{{ __('farm.admin.note') }}" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
                @if($order->isParcel())<input name="tracking" maxlength="80" value="{{ $order->tracking }}" placeholder="{{ __('farm.admin.tracking') }}" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">@endif
                <button class="btn-primary mt-2 w-full text-sm">{{ __('farm.admin.change_status') }}</button>
            </form>
        @endif

        <form method="post" action="{{ route('admin.farm.orders.actuals', $order) }}" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">@csrf
            <h2 class="font-bold">{{ __('farm.admin.actuals') }}</h2>
            <p class="text-xs text-slate-500">{{ __('farm.admin.actuals_hint') }} @if($order->actual_source)({{ $order->actual_source }}@if($order->stats_estimated), {{ __('farm.admin.estimated_stats') }}@endif)@endif</p>
            <div class="mt-2 grid grid-cols-2 gap-2">
                <label class="text-xs font-semibold text-slate-600">{{ __('farm.admin.actual_minutes') }}<input type="number" name="actual_minutes" min="1" value="{{ $order->actual_minutes }}" placeholder="{{ $order->est_minutes }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal"></label>
                <label class="text-xs font-semibold text-slate-600">{{ __('farm.admin.actual_grams') }}<input type="number" step="0.1" name="actual_grams" min="0.1" value="{{ $order->actual_grams }}" placeholder="{{ $order->est_grams }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal"></label>
                <label class="text-xs font-semibold text-slate-600">{{ __('farm.admin.quality') }}
                    <select name="quality_rating" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal"><option value="">—</option>@foreach([5, 4, 3, 2, 1] as $q)<option value="{{ $q }}" @selected($order->quality_rating === $q)>{{ $q }}</option>@endforeach</select>
                </label>
                <label class="text-xs font-semibold text-slate-600">{{ __('farm.admin.quality_note') }}<input name="quality_note" maxlength="500" value="{{ $order->quality_note }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal"></label>
            </div>
            <button class="btn-quiet mt-2 w-full text-sm">OK</button>
        </form>

        @if($order->paid_at && ($cardRefunds->isNotEmpty() || $cardLeft > 0))
            {{-- money back to the card the order was paid with (CardRefunds); a refused refund keeps the order on "Čeká na vás" --}}
            <section id="card-refund" class="rounded-2xl border {{ \App\Domain\Farm\CardRefunds::failedFor($order) ? 'border-red-300 bg-red-50' : 'border-slate-200 bg-white' }} p-4 text-sm">
                <h2 class="font-bold">{{ __('farm.refund.admin.title') }}</h2>
                <p class="mt-1 text-xs text-slate-600">{{ __('farm.refund.admin.state', ['refunded' => \App\Support\Money::of(app(\App\Domain\Farm\CardRefunds::class)->refunded($order), $order->currency)->format(), 'left' => \App\Support\Money::of($cardLeft, $order->currency)->format()]) }}</p>
                @if($cardRefunds->isNotEmpty())
                    <ul class="mt-2 space-y-1 text-xs">
                        @foreach($cardRefunds as $r)
                            <li data-refund="{{ $r->status }}">{{ $r->created_at->format('j. n. H:i') }} · @money($r->amount, $r->currency) · {{ __('farm.refund.admin.status.'.$r->status) }} · {{ __('farm.refund.admin.reason.'.$r->reason) }}@if($r->note) · {{ $r->note }}@endif @if($r->gateway_ref)· <span class="font-mono">{{ $r->gateway_ref }}</span>@endif @if($r->error)<span class="block text-red-700">{{ $r->error }}</span>@endif</li>
                        @endforeach
                    </ul>
                @endif
                @if($cardLeft > 0)
                    <form method="post" action="{{ route('admin.farm.orders.card_refund', $order) }}" class="mt-2 grid gap-2" onsubmit="return confirm(@js(__('farm.refund.admin.confirm')))">@csrf
                        <label class="text-xs font-semibold text-slate-600">{{ __('farm.refund.admin.amount') }}
                            <input name="amount" type="number" step="0.01" min="0.01" max="{{ $cardLeft }}" value="{{ $cardLeft }}" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-normal"></label>
                        <input name="note" required maxlength="300" placeholder="{{ __('farm.refund.admin.note') }}" aria-label="{{ __('farm.refund.admin.note') }}" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                        <button class="btn-secondary w-full text-sm">{{ __('farm.refund.admin.button') }}</button>
                    </form>
                @endif
            </section>
        @endif

        @if($order->paid_at)
            <form method="post" action="{{ route('admin.farm.orders.refund', $order) }}" class="rounded-2xl border border-slate-200 bg-white p-4 text-sm">@csrf
                <h2 class="font-bold">{{ __('farm.admin.refund') }}</h2>
                <input name="note" required maxlength="300" placeholder="{{ __('farm.admin.note') }}" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
                <button class="btn-quiet mt-2 w-full text-sm">{{ __('farm.admin.refund') }}</button>
            </form>
        @endif
    </div>
</div>
@endsection
