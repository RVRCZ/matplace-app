{{-- One talk with Maty for the staff (MatyAdminController::show, docs/AN.md §30.5): what the visitor wrote, what she answered
     and which buttons she offered, what was pressed, the signal she noted, and what each answer cost. --}}
@extends('layouts.app', ['title' => 'Maty · rozhovor · admin', 'noindex' => true])

@php
    $signalNames = ['stuck' => 'neví jak dál', 'missing' => 'chce, co nenabízíme', 'price' => 'cena', 'delivery' => 'doprava', 'trust' => 'důvěra', 'photo' => 'fotka', 'result' => 'soška nevyšla', 'bug' => 'chyba na stránce', 'other' => 'jiné'];
@endphp

@section('content')
@include('admin.farm.nav')

<p class="mt-3 text-sm"><a href="{{ route('admin.farm.maty') }}" class="underline">← Maty</a></p>
<h1 class="mt-2 text-lg font-bold">Rozhovor {{ $talk->created_at->timezone('Europe/Prague')->format('j. n. Y H:i') }}</h1>
<p class="mt-1 text-sm text-slate-700">
    Začal na stránce {{ $talk->page === 'order' ? 'objednávky' : 'sošky mazlíčka' }} · jazyk {{ $talk->locale }} · {{ $talk->messages }} zpráv · {{ number_format((float) $talk->cost_czk, 2, ',', ' ') }} Kč
    · odkud: {{ $talk->source ?: '–' }}@if(($talk->utm['utm_campaign'] ?? '') !== '') ({{ $talk->utm['utm_campaign'] }})@endif
    @if($talk->staff) · <strong>náš nebo testovací rozhovor</strong>@endif
    @if($talk->user) · účet {{ $talk->user->email }}@endif
    @if($talk->order) · zakázka <a href="{{ route('admin.farm.orders.show', $talk->order) }}" class="underline">{{ $talk->order->number ?: 'rozpracovaná' }}</a>@endif
</p>

<div class="mt-4 max-w-3xl space-y-2" data-maty-transcript>
    @foreach($lines as $line)
        @if($line->role === 'user')
            <div class="ml-auto max-w-[85%] rounded-2xl bg-slate-800 px-3 py-2 text-sm text-white">
                <p class="whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $line->text }}</p>
                <p class="mt-1 text-[11px] text-slate-300">{{ $line->created_at?->timezone('Europe/Prague')->format('H:i:s') }}@if(! empty($line->state['guide'])) · krok průvodce: {{ $line->state['guide'] }}@endif
                    @if(! empty($line->state['last_refusal'])) · fotka odmítnuta: {{ $line->state['last_refusal'] }}@endif
                    @if(! empty($line->state['farm'])) · farma: {{ $line->state['farm'] }}@endif
                    @if(! empty($line->state['colour_unavailable'])) · barvu nešlo vybrat @endif</p>
                @if($line->state)
                    <details class="mt-1 text-[11px] text-slate-300"><summary class="cursor-pointer">stav stránky, se kterým zpráva přišla</summary>
                        <p class="mt-1 break-all font-mono">{{ json_encode($line->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</p></details>
                @endif
            </div>
        @elseif($line->role === 'maty')
            <div class="max-w-[85%] rounded-2xl border border-slate-200 bg-white px-3 py-2 text-sm">
                <p class="whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $line->text }}</p>
                @if(! empty($line->actions['shown']))
                    <p class="mt-1 flex flex-wrap gap-1">@foreach((array) $line->actions['shown'] as $a)<span class="rounded-full border border-slate-300 px-2 py-0.5 text-xs">{{ $a['label'] ?? '' }} <span class="font-mono text-slate-500">{{ $a['type'] ?? '' }}{{ ! empty($a['params']) ? ' '.json_encode($a['params'], JSON_UNESCAPED_UNICODE) : '' }}</span></span>@endforeach</p>
                @endif
                @if(count((array) ($line->actions['proposed'] ?? [])) > count((array) ($line->actions['shown'] ?? [])))
                    <p class="mt-1 text-xs text-slate-500">Model navrhl i tlačítka, která web nepustil: <span class="break-all font-mono">{{ json_encode($line->actions['proposed'], JSON_UNESCAPED_UNICODE) }}</span></p>
                @endif
                @if($line->signal_kind && $line->signal_kind !== 'none')
                    <p class="mt-1 rounded-lg bg-amber-50 px-2 py-1 text-xs text-amber-900 [overflow-wrap:anywhere]" data-maty-signal="{{ $line->signal_kind }}">Signál: {{ $signalNames[$line->signal_kind] ?? $line->signal_kind }}@if($line->signal_note) · {{ $line->signal_note }}@endif</p>
                @endif
                <p class="mt-1 text-[11px] text-slate-500">{{ $line->created_at?->timezone('Europe/Prague')->format('H:i:s') }}
                    @if($line->fixed) · pevná věta (model neodpověděl nebo limit)@else · {{ $line->model }} · {{ $line->tokens_in }} / {{ $line->tokens_out }} tokenů, z mezipaměti {{ (int) $line->tokens_cached }} · {{ $line->ms }} ms @endif</p>
            </div>
        @else
            <p class="text-center text-xs text-slate-500 [overflow-wrap:anywhere]">stisknuto: <span class="font-mono">{{ $line->text }}</span>@if($line->actions) <span class="font-mono">{{ json_encode($line->actions, JSON_UNESCAPED_UNICODE) }}</span>@endif · {{ $line->created_at?->timezone('Europe/Prague')->format('H:i:s') }}</p>
        @endif
    @endforeach
    @if($lines->isEmpty())<p class="text-sm text-slate-500">Rozhovor nemá žádný řádek.</p>@endif
</div>
@endsection
