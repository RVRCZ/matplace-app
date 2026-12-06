{{-- Nabídky obchodníků (docs/W.md section 17): every salesperson's offers, filters, totals per salesperson, the interests "k vyřízení", CSV. --}}
@extends('layouts.app', ['title' => 'Nabídky obchodníků · admin', 'noindex' => true, 'wide' => true])

@php
    $money = fn ($v) => \App\Support\Money::czk((float) $v)->format();
    $name = ['draft' => 'rozpracováno', 'sent' => 'odesláno', 'interested' => 'zájem', 'considering' => 'rozmyslí si', 'declined' => 'odmítnuto', 'ordered' => 'objednáno'];
    $in = 'mt-1 block rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-normal';
@endphp

@section('content')
@include('admin.nav')
@include('partials.flash')
<div class="flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-bold">Nabídky obchodníků</h1>
    <div class="flex flex-wrap gap-2 text-sm">
        <a class="chip" href="{{ route('admin.sales.prices') }}">Ceník{{ $confirmed ? '' : ' (PLACEHOLDER)' }}</a>
        <a class="chip" href="{{ route('admin.users.index', ['role' => 'salesperson']) }}">Obchodníci (role salesperson)</a>
        <a class="chip" href="{{ route('sales.offers.create') }}">Nová nabídka</a>
    </div>
</div>
<p class="mt-1 text-sm text-slate-600">Obchodník udělá na místě náhled modelu obce (mapa z měření ČÚZK), cenu z ceníku a nabídku pošle e-mailem; obec odpoví na veřejné stránce nabídky.
    „Máme zájem“ je <strong>k vyřízení</strong>: fakturu a zakázku řešíte ručně, sama se nic nezaloží.
    @unless($confirmed)<strong class="text-warn">Ceník není potvrzený: nabídky zatím nejdou odeslat.</strong>@endunless</p>
@if($waiting > 0)
    <p class="note-warn mt-2 text-sm">K vyřízení: <strong>{{ $waiting }}</strong> · <a class="underline" href="{{ route('admin.sales.index', ['waiting' => 1]) }}">ukázat jen ty</a></p>
@endif

<form method="get" class="mt-3 flex flex-wrap items-end gap-3 text-xs font-semibold text-slate-600">
    <label>Obchodník<select name="user" class="{{ $in }}"><option value="">všichni</option>@foreach($sellers as $s)<option value="{{ $s->id }}" @selected(($filters['user'] ?? '') == $s->id)>{{ $s->name }}</option>@endforeach</select></label>
    <label>Stav<select name="status" class="{{ $in }}"><option value="">všechny</option>@foreach($name as $k => $v)<option value="{{ $k }}" @selected(($filters['status'] ?? '') === $k)>{{ $v }}</option>@endforeach</select></label>
    <label>Od<input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="{{ $in }}"></label>
    <label>Do<input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="{{ $in }}"></label>
    <label class="flex items-center gap-1.5 pb-2"><input type="checkbox" name="waiting" value="1" @checked(($filters['waiting'] ?? '') === '1')> jen k vyřízení</label>
    <button class="btn-quiet min-h-0 px-3 py-2 text-sm">Filtrovat</button>
    <a class="pb-2 text-sm font-normal underline" href="{{ route('admin.sales.export', $filters) }}" data-sales-export>CSV</a>
</form>

<h2 class="mt-5 font-bold">Součty podle obchodníka</h2>
<div class="overflow-x-auto">
<table class="mt-1 w-full text-left text-sm" data-sales-totals>
    <thead class="text-xs text-slate-500"><tr><th class="py-1">Obchodník</th><th>Nabídek</th><th>Odesláno</th><th>Zájem</th><th>Objednáno</th><th>Součet odeslaných (bez DPH)</th></tr></thead>
    <tbody>
    @forelse($totals as $userId => $t)
        <tr class="border-t border-slate-100" data-seller="{{ $userId }}"><td class="py-1.5">{{ $sellers->firstWhere('id', $userId)?->name ?? '#'.$userId }}</td><td>{{ $t->offers }}</td><td>{{ $t->sent }}</td><td>{{ $t->interested }}</td><td>{{ $t->ordered }}</td><td>{{ $money($t->net) }}</td></tr>
    @empty
        <tr><td colspan="6" class="py-3 text-slate-500">Žádná nabídka.</td></tr>
    @endforelse
    </tbody>
</table>
</div>

<h2 class="mt-5 font-bold">Nabídky</h2>
<div class="overflow-x-auto">
<table class="mt-1 w-full text-left text-sm" data-sales-offers>
    <thead class="text-xs text-slate-500"><tr><th class="py-1">Kdy</th><th>Obchodník</th><th>Obec · kontakt</th><th>Model</th><th>Cena bez DPH / s DPH</th><th>Stav</th><th>Odpověď</th><th>Další krok · poznámka</th><th></th></tr></thead>
    <tbody>
    @forelse($rows as $o)
        <tr class="border-t border-slate-100 align-top {{ $o->waiting() ? 'bg-amber-50' : '' }}" data-offer="{{ $o->id }}">
            <td class="py-2 whitespace-nowrap">{{ $o->created_at->timezone(config('app.timezone'))->format('j. n. H:i') }}@if($o->sent_at)<br><span class="text-xs text-slate-500">odesl. {{ $o->sent_at->timezone(config('app.timezone'))->format('j. n.') }} ({{ $o->sent_count }}×)</span>@endif</td>
            <td>{{ $o->user?->name }}</td>
            <td><a class="font-semibold underline" href="{{ route('sales.offers.show', $o) }}">{{ $o->municipality }}</a><br><span class="text-xs">{{ collect([$o->contact_name, $o->contact_role, $o->email, $o->phone])->filter()->implode(', ') }}</span></td>
            <td class="whitespace-nowrap">{{ $o->tiles }} × {{ $o->plate_mm }} mm<br><span class="text-xs text-slate-500">{{ $o->area }}, {{ $o->side_m }} m{{ $o->frame ? ', rámeček' : '' }}{{ $o->label ? ', štítek' : '' }}</span></td>
            <td class="whitespace-nowrap">{{ $money($o->price_net) }}<br><span class="text-xs text-slate-500">{{ $money($o->price_gross) }}</span></td>
            <td>{{ $name[$o->status] ?? $o->status }}@if($o->waiting())<br><strong class="text-xs text-warn">k vyřízení</strong>@endif</td>
            <td class="max-w-xs text-xs">@if($o->responded_at){{ $o->response === 'interested' ? 'zájem' : 'zatím ne' }} {{ $o->responded_at->timezone(config('app.timezone'))->format('j. n.') }}@if($o->response_message)<br>„{{ \Illuminate\Support\Str::limit($o->response_message, 140) }}“@endif
                @if($o->invoice)<br>{{ collect($o->invoice)->implode(', ') }}@endif @endif</td>
            <td class="max-w-xs text-xs">{{ $o->next_step_on?->format('j. n. Y') }}@if($o->note)<br>{{ \Illuminate\Support\Str::limit($o->note, 140) }}@endif</td>
            <td class="whitespace-nowrap text-xs">
                @if($o->sent_at)<a class="underline" href="{{ $o->publicUrl() }}" target="_blank" rel="noopener">veřejná stránka</a>@endif
                @if($o->waiting())<form method="post" action="{{ route('admin.sales.handled', $o) }}" class="mt-1">@csrf<button class="btn-primary min-h-0 px-2 py-1 text-xs">Vyřízeno</button></form>@endif
            </td>
        </tr>
    @empty
        <tr><td colspan="9" class="py-4 text-slate-500">Zatím žádná nabídka.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
<div class="mt-3">{{ $rows->links() }}</div>
@endsection
