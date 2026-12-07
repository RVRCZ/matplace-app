{{-- a series of trophies as one order (docs/AX.md §19, App\Domain\Farm\TrophySeriesPrints): its pieces, each a child order with its
     colours and machine; a stopped piece is printed again alone, a failed one sliced again --}}
@php
    $pieces = $order->pieces()->with(['printer', 'color', 'printJobs'])->get();
    $rows = (array) ($order->series['pieces'] ?? []);
    $count = \App\Domain\Farm\TrophySeriesPrice::count($order);
    $doneCount = $pieces->filter(fn ($p) => in_array($p->status, \App\Domain\Farm\GiantPrints::PRINTED, true))->count();
    // pieces that wait for the operator to refill a spool: never printed in another colour (TrophyFilament, docs/AX.md §21)
    $waitingFilament = $pieces->filter(fn ($p) => ! empty($p->series['wait']) && in_array($p->status, ['uploaded', 'queued'], true));
@endphp
<section id="serie-trofeji" class="mt-4 rounded-2xl border border-slate-200 bg-white p-4 text-sm" data-series-admin>
    <h2 class="font-bold">Série trofejí · {{ $count }} ks · {{ $doneCount }} z {{ $pieces->count() ?: count($rows) }} zakázek vytištěno</h2>
    @if(isset($order->price['series']['unit']))
        <p class="mt-1 text-slate-600">Cena kusu {{ number_format((float) $order->price['series']['unit'], 0, ',', ' ') }} Kč (pásmo do {{ (int) $order->price['series']['band_mm'] }} mm, figura {{ round((float) $order->price['series']['size_mm']) }} mm) × {{ $count }} ks · jedna platba, jedna zásilka.</p>
    @endif
    @if($order->status === 'paid')<p class="mt-2 rounded-lg bg-amber-50 p-2 text-amber-900">Kusy se řežou na pozadí, netisknou se. Tisk začne po schválení zakázky.</p>@endif
    @if($waitingFilament->isNotEmpty())
        <div class="mt-2 rounded-lg border border-red-300 bg-red-50 p-3 text-red-900" data-filament-wait>
            <p class="font-bold">{{ \App\Domain\Farm\TrophyFilament::text(\App\Domain\Farm\TrophyFilament::merged($waitingFilament)) }}</p>
            <p class="mt-1 text-xs">Čeká {{ $waitingFilament->count() }} {{ $waitingFilament->count() === 1 ? 'kus' : 'kusů' }} ({{ $waitingFilament->pluck('number')->implode(', ') }}). Kusy se netisknou jinou barvou: počkají, až cívku doplníte. Po doplnění uložte náplně cívek (Náplně) nebo stiskněte tlačítko; kusy pak pokračují samy.</p>
            <form method="post" action="{{ route('admin.farm.orders.filament', $order) }}" class="mt-2">@csrf<button class="btn-primary text-sm">Filament doplněn</button></form>
        </div>
    @endif

    @if($pieces->isEmpty())
        <h3 class="mt-3 font-semibold">Kusy (zakázky vzniknou po zaplacení)</h3>
        <ul class="mt-1 space-y-1 text-xs">
            @foreach($rows as $i => $row)
                <li data-row="{{ $i + 1 }}">{{ $i + 1 }}. @if(($row['copies'] ?? 1) > 1){{ $row['copies'] }} × @endif{{ \App\Domain\Farm\TrophySeriesPrints::line((array) $row) }} · {{ ($row['color'] ?? null) ? \App\Domain\Tools\TrophyColors::label($row['color']) : 'výchozí barvy trofeje' }}</li>
            @endforeach
        </ul>
    @else
        <h3 class="mt-3 font-semibold">Kusy</h3>
        <div class="mt-1 max-h-[32rem] overflow-auto">
        <table class="w-full text-left text-xs">
            <thead class="text-slate-500"><tr><th class="py-1">Zakázka</th><th>Kus</th><th>Barva</th><th>Stav</th><th>Tiskárna</th><th>Čas</th><th>Gramy</th><th></th></tr></thead>
            <tbody>
            @foreach($pieces as $p)
                @php($job = $p->printJobs->first(fn ($j) => $j->isActive()))
                <tr class="border-t border-slate-100" data-piece="{{ $p->piece }}">
                    <td class="py-1"><a class="underline" href="{{ route('admin.farm.orders.show', $p) }}">{{ $p->number }}</a></td>
                    <td>@if($p->copies > 1){{ $p->copies }} × @endif{{ \App\Domain\Farm\TrophySeriesPrints::line((array) $p->series) }}</td>
                    <td>{{ ($p->series['color'] ?? null) ? \App\Domain\Tools\TrophyColors::label($p->series['color']) : 'výchozí' }} · {{ $p->spoolText() ?: $p->color?->displayName() ?: '—' }}</td>
                    <td class="{{ in_array($p->status, ['failed', 'stopped'], true) || ! empty($p->series['wait']) ? 'font-bold text-red-700' : '' }}">@if(! empty($p->series['wait']) && in_array($p->status, ['uploaded', 'queued'], true))čeká na filament: {{ \App\Domain\Farm\TrophyFilament::text((array) $p->series['wait']['missing']) }}@else{{ $p->status === 'uploaded' ? ($p->stage ? 'řeže se' : 'čeká na řez') : __('farm.status.'.$p->status) }}@endif @if($job) {{ round($job->progress) }} %@endif @if($p->error) · {{ $p->error }}@endif</td>
                    <td>{{ $p->printer?->shortCode() ?? '—' }}</td><td>{{ $p->est_minutes ? intdiv($p->est_minutes, 60).' h '.($p->est_minutes % 60) : '—' }}</td><td>{{ $p->est_grams ? round($p->est_grams) : '—' }}</td>
                    <td>
                        @if($p->isStopped() && $p->canMoveTo(\App\Models\FarmOrder::STATUS_QUEUED))
                            <form method="post" action="{{ route('admin.farm.orders.reprint', $p) }}">@csrf<button class="underline">vytisknout znovu</button></form>
                        @elseif(in_array($p->status, ['uploaded', 'failed'], true) && ! $job)
                            <form method="post" action="{{ route('admin.farm.orders.piece_again', $p) }}">@csrf<button class="underline">nařezat znovu</button></form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    @endif
</section>
