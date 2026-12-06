{{-- Ceník nabídek obchodníků (docs/W.md section 17): the farm setting `sales_prices`; the shipped numbers are PLACEHOLDERS and no offer
     can be sent until the admin confirms the list here. --}}
@extends('layouts.app', ['title' => 'Ceník nabídek · admin', 'noindex' => true])

@php
    $in = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal';
    $lb = 'block text-xs font-semibold text-slate-600';
    $discounts = collect($list['discounts'])->map(fn ($d) => $d[0].':'.rtrim(rtrim(number_format($d[1], 1, '.', ''), '0'), '.'))->implode(', ');
@endphp

@section('content')
@include('admin.nav')
@include('partials.flash')
<p class="text-sm"><a class="underline" href="{{ route('admin.sales.index') }}">← Nabídky obchodníků</a></p>
<h1 class="mt-1 text-xl font-bold">Ceník nabídek modelů obcí</h1>
@unless($list['confirmed'])
    <div class="mt-3 rounded-2xl border-2 border-amber-500 bg-amber-100 px-4 py-3 text-sm text-amber-950" data-placeholder role="status">
        <strong>PLACEHOLDER.</strong> Čísla níže jsou zkušební výchozí hodnoty, nikdo je zatím neschválil. Dokud ceník neuložíte se zaškrtnutým
        „Ceny jsou potvrzené“, obchodníci nabídku <strong>nepošlou</strong> (náhled a cenu uvidí, s upozorněním).
        Výchozí hodnoty: díl 180 mm {{ $defaults['tile']['180'] ?? '?' }} Kč, 250 mm {{ $defaults['tile']['250'] ?? '?' }} Kč, 350 mm {{ $defaults['tile']['350'] ?? '?' }} Kč bez DPH;
        sleva {{ collect($defaults['discounts'] ?? [])->map(fn ($d) => 'od '.$d[0].' dílů '.$d[1].' %')->implode(', ') }}; rámeček {{ $defaults['frame'] ?? '?' }} Kč, štítek {{ $defaults['label'] ?? '?' }} Kč; platnost {{ $defaults['valid_days'] ?? '?' }} dní.
    </div>
@endunless
<p class="mt-2 text-sm text-slate-600">Všechny částky v Kč <strong>bez DPH</strong>. Cena nabídky = díly × cena dílu podle velikosti desky − sleva podle počtu dílů + rámeček + štítek (příplatky za celou nabídku); DPH se připočte.
    Odeslaná nabídka si nechává cenu, se kterou odešla; změna ceníku platí pro nové nabídky.</p>

<form method="post" action="{{ route('admin.sales.prices.save') }}" class="mt-4 max-w-2xl space-y-4 rounded-2xl border border-slate-200 bg-white p-4">
    @csrf
    <fieldset class="grid gap-3 sm:grid-cols-3">
        <legend class="mb-1 text-sm font-bold">Cena jednoho dílu podle velikosti desky</legend>
        @foreach(\App\Domain\Sales\SalesPrices::PLATES as $plate)
            <label class="{{ $lb }}">Deska {{ $plate }} × {{ $plate }} mm (Kč)<input type="number" step="1" min="0" name="tile[{{ $plate }}]" value="{{ old('tile.'.$plate, $list['tile'][$plate]) }}" class="{{ $in }}" required></label>
        @endforeach
    </fieldset>
    <label class="{{ $lb }}">Sleva podle počtu dílů („od kolika dílů: procent“, oddělené čárkou)<input name="discounts" value="{{ old('discounts', $discounts) }}" class="{{ $in }}" placeholder="4:5, 9:10, 16:15"></label>
    <div class="grid gap-3 sm:grid-cols-2">
        <label class="{{ $lb }}">Příplatek rámeček (Kč za nabídku)<input type="number" step="1" min="0" name="frame" value="{{ old('frame', $list['frame']) }}" class="{{ $in }}" required></label>
        <label class="{{ $lb }}">Příplatek štítek s názvem obce (Kč za nabídku)<input type="number" step="1" min="0" name="label" value="{{ old('label', $list['label']) }}" class="{{ $in }}" required></label>
        <label class="{{ $lb }}">DPH (%)<input type="number" step="0.1" min="0" max="50" name="vat_percent" value="{{ old('vat_percent', $list['vat_percent']) }}" class="{{ $in }}" required></label>
        <label class="{{ $lb }}">Platnost nabídky (dní od odeslání)<input type="number" step="1" min="1" max="365" name="valid_days" value="{{ old('valid_days', $list['valid_days']) }}" class="{{ $in }}" required></label>
    </div>
    <label class="{{ $lb }}">Dodací lhůta (text do nabídky)<input name="delivery" maxlength="200" value="{{ old('delivery', $list['delivery']) }}" class="{{ $in }}" required></label>
    <label class="{{ $lb }}">Poznámka k DPH a platbě (text do nabídky)<input name="vat_note" maxlength="300" value="{{ old('vat_note', $list['vat_note']) }}" class="{{ $in }}"></label>
    <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" name="confirmed" value="1" @checked(old('confirmed', $list['confirmed']))> Ceny jsou potvrzené (ne zkušební): obchodníci smějí nabídky odesílat</label>
    <button class="btn-primary">Uložit ceník</button>
</form>
@endsection
