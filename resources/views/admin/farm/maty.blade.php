{{-- Maty, the guide of the pet figurine, for the staff (App\Http\Controllers\Admin\MatyAdminController, docs/AN.md §30.5):
     the numbers of a period, what she cost, the weekly digests and the list of the talks. --}}
@extends('layouts.app', ['title' => 'Maty · admin', 'noindex' => true])

@php
    $windowNames = ['24h' => '24 hodin', '7d' => '7 dní', '30d' => '30 dní', '90d' => '90 dní'];
    $share = fn (int $k, int $of) => $of > 0 ? round(100 * $k / $of).' %' : '–';
    $kc = fn (float $v) => number_format($v, 2, ',', ' ').' Kč';
    $guideNames = ['photo' => 'Začneme fotkou', 'create' => 'Fotka je tu', 'consent' => 'Souhlas s fotkou', 'wait' => 'Soška se vytváří', 'ready' => 'Tady je', 'price' => 'Cena a Objednat', 'failed' => 'Nevyšlo to', 'refused' => 'Odmítnutá fotka', 'limit' => 'Denní limit',
        'o_wait' => 'Objednávka: počítá se cena', 'o_color' => 'Objednávka: barva', 'o_recalc' => 'Objednávka: přepočet ceny', 'o_delivery' => 'Objednávka: doprava', 'o_point' => 'Objednávka: výdejní místo', 'o_address' => 'Objednávka: adresa doručení', 'o_email' => 'Objednávka: e-mail', 'o_terms' => 'Objednávka: podmínky', 'o_video' => 'Objednávka: video', 'o_pay' => 'Objednávka: Zaplatit', 'o_failed' => 'Objednávka: příprava selhala', 'o_stall' => 'Objednávka: „co vám brání?“',
        'closed' => 'Soška hotová, farma zavřená', 'o_closed' => 'Objednávka: farma zavřená', 'o_nocolor' => 'Objednávka: barvu teď nelze vybrat'];
    $signalNames = ['stuck' => 'neví jak dál', 'missing' => 'chce, co nenabízíme', 'price' => 'cena', 'delivery' => 'doprava', 'trust' => 'důvěra', 'photo' => 'fotka', 'result' => 'soška nevyšla', 'bug' => 'chyba na stránce', 'other' => 'jiné'];
    $kindNames = ['maty' => 'rozhovory', 'maty_photo' => 'druhé posouzení fotky', 'maty_digest' => 'týdenní přehled'];
    $actionNames = ['pick_photo' => 'Vybrat fotku', 'create' => 'Vytvořit sošku', 'consent_photo' => 'Souhlas s fotkou (v rozhovoru)', 'set' => 'Nastavit hodnotu', 'order' => 'Objednat', 'recheck_photo' => 'Posoudit fotku znovu',
        'focus_name' => 'Přidat jméno', 'focus_size' => 'Změnit velikost', 'leave_question' => 'Nechat dotaz', 'question_sent' => 'Dotaz odeslán', 'show' => 'Ukázat na stránce', 'keep_color' => 'Nechat barvu', 'ask' => 'Poradit s barvou',
        'consent_terms' => 'Souhlas s podmínkami (v rozhovoru)', 'consent_video' => 'Souhlas s videem (v rozhovoru)', 'skip_video' => 'Video: teď ne', 'pay' => 'Ukázat Zaplatit', 'consent' => 'Ukázat souhlas'];
    $digestState = fn ($d) => match ($d->status) { 'done' => count((array) $d->findings).' zjištění · '.$kc((float) $d->cost_czk), 'few' => 'málo rozhovorů, model se nevolal', default => 'nepovedlo se' };
@endphp

@section('content')
@include('admin.farm.nav')
@include('partials.flash')

<div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
    @foreach($windowNames as $key => $name)
        <a href="{{ route('admin.farm.maty', array_filter(['window' => $key === '7d' ? null : $key, 'staff' => $staff ? 1 : null])) }}" class="chip {{ $window === $key ? 'chip-on' : '' }}">{{ $name }}</a>
    @endforeach
    <a href="{{ route('admin.farm.maty', array_filter(['window' => $window === '7d' ? null : $window, 'staff' => $staff ? null : 1])) }}" class="chip {{ $staff ? 'chip-on' : '' }}">v seznamu i naše a testovací rozhovory</a>
</div>

<p class="mt-3 text-sm text-slate-700">
    Maty je {{ $on ? 'zapnutá' : 'vypnutá' }} (FEATURE_MATY), druhé posouzení odmítnuté fotky je {{ $recheckOn ? 'zapnuté' : 'vypnuté' }} (FEATURE_PHOTO_RECHECK).
    Odpovídá model {{ $models['maty'] }}, fotku podruhé posuzuje {{ $models['photo'] }}, týdenní přehled píše {{ $models['digest'] }}.
    Čísla jsou bez nás a bez robotů.
</p>

<div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-maty-numbers>
    @foreach([
        ['Bublina ukázána', $n['seen'], 'návštěv stránky s Maty'],
        ['Panel otevřen', $n['opened'], $share($n['opened'], $n['seen']).' z ukázaných'],
        ['Rozhovory', $n['talks'], $n['talks_order'].' pokračovalo na objednávce'],
        ['Zprávy návštěvníků', $n['messages'], $n['cost_per_talk_czk'] !== null ? $kc($n['cost_per_talk_czk']).' na rozhovor' : 'zatím žádný rozhovor'],
    ] as [$label, $value, $note])
        <div class="rounded-2xl border border-slate-200 bg-white p-4">
            <div class="text-xs text-slate-500">{{ $label }}</div>
            <div class="mt-1 text-2xl font-extrabold">{{ $value }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ $note }}</div>
        </div>
    @endforeach
</div>

<div class="mt-4 grid gap-4 md:grid-cols-2">
    <section class="rounded-2xl border border-slate-200 bg-white p-4">
        <h2 class="text-sm font-semibold">Kam došli ti, kdo s Maty mluvili <span class="font-normal text-slate-500">· {{ $n['visitors'] }} návštěvníků</span></h2>
        <ul class="mt-2 space-y-1.5 text-sm" data-maty-reached>
            @foreach(['photo' => 'Poslali fotku', 'model' => 'Mají hotovou sošku', 'order' => 'Přešli k objednávce', 'paid' => 'Zaplatili'] as $key => $label)
                <li class="flex justify-between gap-3"><span>{{ $label }}</span><span><strong>{{ $n['reached'][$key] }}</strong> <span class="text-slate-500">({{ $share($n['reached'][$key], $n['visitors']) }})</span></span></li>
            @endforeach
        </ul>
        <h2 class="mt-4 text-sm font-semibold">Druhé posouzení odmítnuté fotky</h2>
        <p class="mt-1 text-sm">Prošlo <strong>{{ $n['recheck']['passed'] }}</strong>, znovu odmítnuto <strong>{{ $n['recheck']['refused'] }}</strong>.</p>
        <h2 class="mt-4 text-sm font-semibold">Co návštěvníky zdržuje (signály z rozhovorů)</h2>
        @if($n['signals'])
            <ul class="mt-1 space-y-1 text-sm">@foreach($n['signals'] as $kind => $count)<li class="flex justify-between gap-3"><span>{{ $signalNames[$kind] ?? $kind }}</span><strong>{{ $count }}</strong></li>@endforeach</ul>
        @else
            <p class="mt-1 text-sm text-slate-500">Zatím žádný.</p>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4">
        <h2 class="text-sm font-semibold">Kroky průvodce <span class="font-normal text-slate-500">· kolikrát Maty větu řekla</span></h2>
        @if($n['guide'])
            <ul class="mt-2 space-y-1 text-sm">@foreach($n['guide'] as $step => $count)<li class="flex justify-between gap-3"><span>{{ $guideNames[$step] ?? $step }}</span><strong>{{ $count }}</strong></li>@endforeach</ul>
        @else
            <p class="mt-2 text-sm text-slate-500">Zatím nic.</p>
        @endif
        <h2 class="mt-4 text-sm font-semibold">Stisknutá tlačítka</h2>
        @if($n['actions'])
            <ul class="mt-2 space-y-1 text-sm">@foreach($n['actions'] as $code => $count)<li class="flex justify-between gap-3"><span>{{ $actionNames[$code] ?? $code }} <span class="font-mono text-xs text-slate-500">{{ $code }}</span></span><strong>{{ $count }}</strong></li>@endforeach</ul>
        @else
            <p class="mt-2 text-sm text-slate-500">Zatím žádné.</p>
        @endif
    </section>
</div>

<section class="mt-4 rounded-2xl border border-slate-200 bg-white p-4">
    <h2 class="text-sm font-semibold">Útrata <span class="font-normal text-slate-500">· rozhovory za období {{ $kc($n['cost_czk']) }}</span></h2>
    <form method="post" action="{{ route('admin.farm.maty.budget') }}" class="mt-2 flex flex-wrap items-end gap-2 text-sm">
        @csrf
        <label class="text-slate-700">Denní strop (USD)
            <input type="number" name="maty_daily_usd" step="0.5" min="0" max="500" required value="{{ old('maty_daily_usd', $budget) }}" class="field !mt-1 w-28">
        </label>
        <button type="submit" class="btn-secondary text-sm">Uložit</button>
        <span class="text-slate-600">Dnes utraceno {{ number_format($spentToday, 2, ',', ' ') }} USD z {{ number_format($budget, 2, ',', ' ') }}. Po vyčerpání Maty do půlnoci odpovídá jen pevnými větami a nabízí „Nechat dotaz pro Matplace“.</span>
    </form>
    @if($n['spend'])
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-sm" data-maty-spend>
                <thead class="text-xs text-slate-500"><tr><th class="py-1 pr-3">Den</th>@foreach($kindNames as $name)<th class="px-2 py-1 text-right">{{ $name }}</th>@endforeach</tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($n['spend'] as $day => $kinds)
                        <tr><td class="py-1 pr-3">{{ $day }}</td>
                            @foreach(array_keys($kindNames) as $kind)
                                <td class="px-2 py-1 text-right">@if(isset($kinds[$kind])){{ $kc($kinds[$kind]['czk']) }} <span class="text-xs text-slate-500">({{ number_format($kinds[$kind]['usd'], 2, ',', ' ') }} USD, {{ $kinds[$kind]['calls'] }}×)</span>@else–@endif</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="mt-2 text-sm text-slate-500">V tomto období žádné volání modelu.</p>
    @endif
</section>

<section class="mt-4 rounded-2xl border border-slate-200 bg-white p-4" data-maty-digests>
    <h2 class="text-sm font-semibold">Týdenní přehledy <span class="font-normal text-slate-500">· každé pondělí v 6:00, ručně <code>php artisan matplace:maty-digest --since=2026-12-01</code></span></h2>
    @forelse($digests as $d)
        {{-- the newest one that has tips is open; a week with too few talks or a failure only says so --}}
        <details class="mt-2 rounded-xl border border-slate-200 p-3 text-sm" @if($d->id === ($digests->firstWhere('status', 'done')?->id ?? $digests->first()->id)) open @endif>
            <summary class="cursor-pointer font-semibold">{{ $d->period_from?->format('j. n.') }} – {{ $d->period_to?->format('j. n. Y') }} · {{ $d->talks }} rozhovorů · {{ $digestState($d) }}</summary>
            @if($d->status === 'failed')<p class="mt-2 text-red-700">{{ $d->error }}</p>@endif
            @foreach((array) $d->findings as $f)
                <div class="mt-3 border-t border-slate-100 pt-2">
                    <p class="font-semibold">{{ $f['title'] }} <span class="font-normal text-slate-500">· týká se {{ $f['affects'] }} rozhovorů · velikost {{ $f['size'] }}</span></p>
                    <p class="mt-1 text-slate-700">{{ $f['evidence'] }}</p>
                    <p class="mt-1"><span class="font-semibold">Návrh:</span> {{ $f['proposal'] }}</p>
                </div>
            @endforeach
            @if($d->missed)
                <p class="mt-3 border-t border-slate-100 pt-2 font-semibold">Co Maty nevěděla nebo řekla špatně</p>
                <ul class="mt-1 list-disc space-y-1 pl-5">@foreach((array) $d->missed as $m)<li>{{ $m['what'] }}@if(($m['example'] ?? '') !== '') <span class="text-slate-500">„{{ $m['example'] }}“</span>@endif</li>@endforeach</ul>
            @endif
        </details>
    @empty
        <p class="mt-2 text-sm text-slate-500">Zatím žádný přehled.</p>
    @endforelse
</section>

<section class="mt-4 rounded-2xl border border-slate-200 bg-white p-4">
    <h2 class="text-sm font-semibold">Rozhovory <span class="font-normal text-slate-500">· {{ $talks->total() }} v období, přepisy mažeme po 90 dnech</span></h2>
    <div class="mt-2 overflow-x-auto">
        <table class="w-full text-left text-sm" data-maty-talks>
            <thead class="text-xs text-slate-500"><tr><th class="py-1 pr-3">Kdy</th><th class="px-2 py-1">Kde</th><th class="px-2 py-1">Jazyk</th><th class="px-2 py-1">Odkud</th><th class="px-2 py-1 text-right">Zpráv</th><th class="px-2 py-1 text-right">Cena</th><th class="px-2 py-1">Zakázka</th><th class="px-2 py-1">První zpráva a signály</th><th class="px-2 py-1"></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($talks as $t)
                    <tr class="{{ $t->staff ? 'text-slate-400' : '' }}">
                        <td class="whitespace-nowrap py-1 pr-3">{{ $t->created_at->timezone('Europe/Prague')->format('j. n. H:i') }}</td>
                        <td class="px-2 py-1">{{ $t->page === 'order' ? 'objednávka' : 'soška' }}@if($t->staff) · náš/test @endif</td>
                        <td class="px-2 py-1">{{ $t->locale }}</td>
                        <td class="px-2 py-1">{{ $t->source ?: '–' }}@if(($t->utm['utm_campaign'] ?? '') !== '') <span class="text-xs text-slate-500">· {{ $t->utm['utm_campaign'] }}</span>@endif</td>
                        <td class="px-2 py-1 text-right">{{ $t->messages }}</td>
                        <td class="px-2 py-1 text-right">{{ $kc((float) $t->cost_czk) }}</td>
                        <td class="px-2 py-1">@if($t->order)<a href="{{ route('admin.farm.orders.show', $t->order) }}" class="underline">{{ $t->order->number ?: 'rozpracovaná' }}</a>@else–@endif</td>
                        <td class="max-w-xs px-2 py-1"><span class="line-clamp-1 [overflow-wrap:anywhere]">{{ \Illuminate\Support\Str::limit((string) ($firstOf[$t->id] ?? ''), 70) }}</span>
                            @foreach((array) ($signalsOf[$t->id] ?? []) as $kind)<span class="mr-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-900">{{ $signalNames[$kind] ?? $kind }}</span>@endforeach</td>
                        <td class="px-2 py-1 text-right"><a href="{{ route('admin.farm.maty.talk', $t) }}" class="font-semibold text-action-dark underline">přepis</a></td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="py-3 text-slate-500">V tomto období žádný rozhovor.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $talks->links() }}</div>
</section>
@endsection
