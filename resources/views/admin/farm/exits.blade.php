{{-- "Proč odcházejí" (Roman, 29 Nov 2026): the answers of visitors asked why they leave a tool's page or an unpaid order
     (App\Http\Controllers\Admin\ExitAnswersController, resources/js/calc/exit_survey.ts). --}}
@extends('layouts.app', ['title' => 'Proč odcházejí · admin', 'noindex' => true])

@php
    $reasons = \App\Models\ExitAnswer::REASONS;
    $windowNames = ['24h' => '24 hodin', '7d' => '7 dní', '30d' => '30 dní', '90d' => '90 dní'];
    $total = count($answers);
    $share = fn (int $n, int $of) => $of > 0 ? round(100 * $n / $of).' %' : '–';
@endphp

@section('content')
@include('admin.farm.nav')

<div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
    @foreach($windowNames as $key => $name)
        <a href="{{ route('admin.farm.exits', $key === '30d' ? [] : ['window' => $key]) }}" class="chip {{ $window === $key ? 'chip-on' : '' }}">{{ $name }}</a>
    @endforeach
</div>

<p class="mt-3 text-sm text-slate-700">
    Otázku „Než odejdete: co vám tu nesedí?“ dostal návštěvník, který se chystal odejít ze stránky nástroje nebo z nezaplacené objednávky
    (jednou za 30 dní, bez robotů a bez adminů).
    Zobrazeno <strong>{{ $asked }}×</strong>, odpovědělo <strong>{{ $total - $oq['answered'] }}</strong> ({{ $share($total - $oq['answered'], $asked) }}), zavřelo bez odpovědi {{ $skipped }}.
</p>
<p class="mt-1 text-sm text-slate-700">
    Otázku „Proč zatím neobjednáváte?“ pod cenou nezaplacené objednávky (25 s po ceně, jednou na objednávku, vypínač FEATURE_ORDER_QUESTION)
    {{ config('features.order_question') ? 'je zapnutá' : 'je vypnutá' }}:
    zobrazena <strong>{{ $oq['shown'] }}×</strong>, odpovědělo <strong>{{ $oq['answered'] }}</strong> ({{ $share($oq['answered'], $oq['shown']) }}), zavřelo bez odpovědi {{ $oq['closed'] }}.
</p>

<div class="mt-4 grid gap-4 md:grid-cols-2">
    @foreach(['tool' => 'Na stránkách nástrojů', 'order' => 'Na stránce objednávky'] as $where => $title)
        @php $sum = array_sum($tally[$where]); @endphp
        <section class="rounded-2xl border border-slate-200 bg-white p-4">
            <h2 class="text-sm font-semibold">{{ $title }} <span class="font-normal text-slate-500">· {{ $sum }} odpovědí</span></h2>
            @if($sum === 0)
                <p class="mt-2 text-sm text-slate-500">Zatím žádná odpověď.</p>
            @else
                <ul class="mt-2 space-y-1.5 text-sm">
                    @foreach($tally[$where] as $reason => $n)
                        <li>
                            <div class="flex justify-between gap-3"><span>{{ $reasons[$reason] ?? $reason }}</span><span class="tabular-nums text-slate-600">{{ $n }} · {{ $share($n, $sum) }}</span></div>
                            <div class="mt-0.5 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-sky-600" style="width: {{ max(2, round(100 * $n / $sum)) }}%"></div></div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endforeach
</div>

<h2 class="mt-6 text-sm font-semibold">Odpovědi</h2>
@if($total === 0)
    <p class="mt-2 rounded-2xl border border-slate-200 bg-white px-4 py-6 text-center text-sm text-slate-500">Za zvolenou dobu nikdo neodpověděl.</p>
@else
    <ol class="mt-2 overflow-hidden rounded-2xl border border-slate-200 bg-white text-sm">
        @foreach($answers as $a)
            <li class="flex flex-wrap items-baseline gap-x-3 gap-y-1 border-b border-slate-100 px-4 py-2 last:border-b-0">
                <time class="w-24 shrink-0 tabular-nums text-slate-500" datetime="{{ $a->created_at->toIso8601String() }}">{{ $a->created_at->format('j. n. H:i') }}</time>
                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">{{ $reasons[$a->reason] ?? $a->reason }}</span>
                @if($a->text)<span class="min-w-0 break-words text-slate-800">„{{ $a->text }}“</span>@endif
                <span class="ml-auto flex flex-wrap items-baseline gap-x-2 text-xs text-slate-500">
                    <span>{{ $a->page === 'order' ? ($a->trigger === \App\Models\ExitAnswer::TRIGGER_QUESTION ? 'objednávka, otázka pod cenou' : 'objednávka') : 'nástroj '.$a->page }}@if($a->step) · krok {{ $a->step }}@endif @if($a->ms) · po {{ max(1, (int) round($a->ms / 1000)) }} s @endif</span>
                    @if($a->order)<a class="underline" href="{{ route('admin.farm.orders.show', $a->order) }}">{{ $a->order->number ?? 'zakázka #'.$a->order->id }}</a>@endif
                    @if($a->user)
                        <a class="underline" href="{{ route('admin.users.show', $a->user) }}">{{ $a->user->email }}</a>
                    @elseif($a->anonymous_session_id)
                        <span>host #{{ $a->anonymous_session_id }}</span>
                    @endif
                    @if($a->anonymous_session_id)
                        <a class="underline" href="{{ route('admin.farm.activity', ['session' => $a->anonymous_session_id]) }}" title="Všechny kroky tohoto návštěvníka">cesta →</a>
                    @endif
                </span>
            </li>
        @endforeach
    </ol>
@endif
@endsection
