{{-- a giant statue: its parts, the machines they are on, the filament that is missing (App\Domain\Farm\GiantPrints) --}}
@php
    $giants = app(\App\Domain\Farm\GiantPrints::class);
    $pieces = $order->pieces()->with(['printer', 'color', 'printJobs'])->get();
    $filament = $giants->filament($order);
    $boxes = \App\Domain\Farm\GiantPlan::boxesOf($order);
    $doneCount = $pieces->filter(fn ($p) => in_array($p->status, \App\Domain\Farm\GiantPrints::PRINTED, true))->count();
    $kg = fn (float $g) => number_format($g / 1000, 1, ',', ' ');
@endphp
<section id="obri-socha" class="mt-4 rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-giant-admin>
    <h2 class="font-bold">Velká socha · {{ $doneCount }} z {{ $pieces->count() ?: count((array) $order->part_plates) }} dílů vytištěno</h2>
    <p class="mt-1 text-slate-600">{{ $kg((float) $order->est_grams) }} kg · {{ intdiv((int) $order->est_minutes, 60) }} strojohodin · {{ count($boxes) }} × krabice do {{ (int) config('farm.giant.box_kg', 10) }} kg
        @if(\App\Domain\Farm\Shipping::parcelTooHeavy($order)) · <strong>jen osobní odběr nebo individuální doručení</strong>@endif
        @if(\App\Domain\Farm\GiantMap::has($order)) · <a class="underline" href="{{ route('farm.orders.assembly', $order) }}" target="_blank" rel="noopener">montážní plán (PDF)</a>@endif</p>
    @if($order->status === 'paid')<p class="mt-2 rounded-lg bg-amber-50 p-2 text-amber-900">Díly se řežou na pozadí, netisknou se. Tisk začne až po schválení zakázky – nejdřív ověřte materiál.</p>@endif
    @if(method_exists($order, 'restDue') && $order->restDue() > 0)<p class="mt-2 rounded-lg bg-amber-50 p-2 text-amber-900">Zbývá doplatit @money(\App\Support\Money::of($order->restDue(), $order->currency)). Do té doby zakázka nejde předat ani odeslat.</p>@endif

    <h3 class="mt-3 font-semibold">Materiál pro díly, které ještě nezačaly (s rezervou 5 %)</h3>
    <table class="mt-1 w-full text-left text-xs">
        <thead class="text-slate-500"><tr><th class="py-1">Barva</th><th>Potřeba</th><th>V tiskárnách</th><th>Skladem (cívky po 1 kg)</th><th>Chybí</th></tr></thead>
        <tbody>
        @foreach($filament as $f)
            <tr class="border-t border-slate-100" data-filament="{{ $f['color']->id }}">
                <td class="py-1">{{ $f['color']->fullLabel() }}</td><td>{{ $kg($f['need_g']) }} kg</td><td>{{ $kg($f['loaded_g']) }} kg</td>
                <td><form method="post" action="{{ route('admin.farm.colors.stock', $f['color']) }}" class="flex items-center gap-1">@csrf<input type="number" name="stock_spools" min="0" max="9999" value="{{ (int) $f['color']->stock_spools }}" aria-label="Cívek skladem" class="w-16 rounded border border-slate-300 px-1 py-0.5"><button class="underline">uložit</button></form></td>
                <td class="{{ $f['missing_g'] > 0 ? 'font-bold text-red-700' : 'text-slate-500' }}">{{ $f['missing_g'] > 0 ? $kg($f['missing_g']).' kg' : 'nechybí nic' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    @if($pieces->isNotEmpty())
        @php($machines = $pieces->pluck('farm_color_id')->unique()->filter()->mapWithKeys(fn ($id) => [$id => $giants->slots((int) $id)->map(fn ($s) => $s->printer)->unique('id')->values()]))
        <h3 class="mt-3 font-semibold">Díly</h3>
        <p class="text-xs text-slate-600">Tisknou jen stroje, které mají barvu nabitou: {{ collect($machines)->flatten(1)->unique('id')->map(fn ($m) => $m->shortCode())->implode(', ') ?: 'zatím žádný' }}. Když barvu nabijete do dalších, rozdělte díly znovu; přeřežou se jen ty, které změní typ stroje.</p>
        <form method="post" action="{{ route('admin.farm.orders.replan', $order) }}" class="mt-1">@csrf<button class="btn-secondary text-sm">Rozdělit díly znovu podle nabitých tiskáren</button></form>
        <div class="mt-1 max-h-[32rem] overflow-auto">
        <table class="w-full text-left text-xs">
            <thead class="text-slate-500"><tr><th class="py-1">Zakázka</th><th>Díl</th><th>Stav</th><th>Tiskárna</th><th>Čas</th><th>Gramy</th><th></th></tr></thead>
            <tbody>
            @foreach($pieces as $p)
                @php($job = $p->printJobs->first(fn ($j) => $j->isActive()))
                <tr class="border-t border-slate-100" data-piece="{{ $p->piece }}">
                    <td class="py-1"><a class="underline" href="{{ route('admin.farm.orders.show', $p) }}">{{ $p->number }}</a></td>
                    <td>{{ \App\Domain\Farm\OrderService::partLabel($order->modelFile, $p->piecePart()) }}</td>
                    <td class="{{ in_array($p->status, ['failed', 'stopped'], true) ? 'font-bold text-red-700' : '' }}">{{ $p->status === 'uploaded' ? ($p->stage ? 'řeže se' : 'čeká na řez') : __('farm.status.'.$p->status) }}@if($job) {{ round($job->progress) }} %@endif @if($p->error) · {{ $p->error }}@endif</td>
                    <td>{{ $p->printer?->shortCode() ?? '—' }}</td><td>{{ $p->est_minutes ? intdiv($p->est_minutes, 60).' h '.($p->est_minutes % 60) : '—' }}</td><td>{{ $p->est_grams ? round($p->est_grams) : '—' }}</td>
                    <td>@if(in_array($p->status, ['uploaded', 'queued', 'failed', 'stopped'], true) && ! $job)
                        <form method="post" action="{{ route('admin.farm.orders.piece_again', $p) }}" class="flex gap-1">@csrf
                            <select name="printer" aria-label="Tiskárna" class="rounded border border-slate-300 px-1 py-0.5">@foreach($machines[$p->farm_color_id] ?? [] as $m)<option value="{{ $m->id }}" @selected($m->id === $p->farm_printer_id)>{{ $m->shortCode() }} {{ (int) $m->bed_x }}×{{ (int) $m->bed_y }}×{{ (int) $m->bed_z }}</option>@endforeach</select>
                            <button class="underline">nařezat znovu</button></form>
                    @endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    @endif
</section>
