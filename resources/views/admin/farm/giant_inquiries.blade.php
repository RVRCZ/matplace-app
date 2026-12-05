{{-- Poptávky velkých soch (Roman, 5 Dec 2026): above the inquiry line the page shows no price, the visitor leaves an e-mail and the farm sends
     an offer made of the calculated price (App\Domain\Tools\GiantInquiries, App\Http\Controllers\Admin\GiantInquiryController). --}}
@extends('layouts.app', ['title' => 'Poptávky velkých soch · admin', 'noindex' => true])

@php
    $statusName = ['new' => 'nová', 'offered' => 'nabídka odeslána', 'closed' => 'uzavřená'];
@endphp

@section('content')
@include('admin.farm.nav')

<h1 class="mt-3 text-xl font-bold">Poptávky velkých soch</h1>
<p class="mt-1 text-sm text-slate-600">
    Sochy s kalkulační cenou nad {{ $line > 0 ? \App\Support\Money::czk($line)->format() : '— (vypnuto)' }} se neobjednávají přímo: zákazník pošle poptávku a vy nabídku.
    Nabídka založí zakázku podle kalkulační ceny a pošle zákazníkovi e-mail: {{ round(100 * (float) config('farm.giant.deposit_share', 0.6)) }} % předem, zbytek před odesláním nebo při osobním převzetí,
    záloha propadá, když si sochu nepřevezme. Hranici změníte v <a class="underline" href="{{ route('admin.farm.settings') }}#farm-giant-settings">nastavení</a>.
</p>

<div class="mt-3 overflow-x-auto">
<table class="w-full text-left text-sm" data-giant-inquiries>
    <thead class="text-xs text-slate-500"><tr><th class="py-1">Kdy</th><th>Kdo</th><th>Socha</th><th>Kalkulační cena</th><th>Poznámka</th><th>Stav</th><th></th></tr></thead>
    <tbody>
    @forelse($rows as $i)
        <tr class="border-t border-slate-100 align-top" data-inquiry="{{ $i->id }}">
            <td class="py-2 whitespace-nowrap">{{ $i->created_at->timezone(config('app.timezone'))->format('j. n. H:i') }}</td>
            <td><a class="underline" href="mailto:{{ $i->email }}">{{ $i->email }}</a>@if($i->name)<br>{{ $i->name }}@endif @if($i->phone)<br>{{ $i->phone }}@endif
                @if($i->user)<br><span class="text-xs text-slate-500">účet #{{ $i->user->id }}</span>@endif</td>
            <td>{{ $i->modelFile?->tool_params['height_cm'] ?? '?' }} cm · {{ $i->modelFile ? count(\App\Domain\Tools\ModelEditor::partsOf($i->modelFile)) : 0 }} dílů
                @if($i->modelFile)<br><a class="text-xs underline" href="{{ route('api.files.stl', $i->modelFile->uuid) }}">STL</a>@endif</td>
            <td class="whitespace-nowrap">
                @if($i->status === 'new')
                    {{ isset($prices[$i->id]) && $prices[$i->id] !== null ? \App\Support\Money::czk($prices[$i->id])->format() : 'nejde spočítat' }}
                @elseif($i->order)
                    @money(\App\Support\Money::of((float) $i->order->price_total, $i->order->currency))
                @else — @endif
            </td>
            <td class="max-w-xs text-xs">{{ $i->note }}</td>
            <td>{{ $statusName[$i->status] ?? $i->status }}@if($i->order)<br><a class="underline" href="{{ route('admin.farm.orders.show', $i->order) }}">{{ $i->order->number }}</a> · {{ __('farm.status.'.$i->order->status) }}@endif</td>
            <td class="whitespace-nowrap">
                @if($i->status === 'new')
                    <form method="post" action="{{ route('admin.farm.giant.inquiries.offer', $i) }}" class="inline">@csrf<button class="btn-primary text-sm" @disabled(($prices[$i->id] ?? null) === null)>Odeslat nabídku</button></form>
                    <form method="post" action="{{ route('admin.farm.giant.inquiries.close', $i) }}" class="inline">@csrf<button class="ml-2 text-xs underline">uzavřít</button></form>
                @elseif($i->status === 'offered')
                    <form method="post" action="{{ route('admin.farm.giant.inquiries.offer', $i) }}" class="inline">@csrf<button class="text-xs underline">poslat e-mail znovu</button></form>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="7" class="py-4 text-slate-500">Zatím žádná poptávka.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endsection
