@extends('layouts.app', ['title' => 'Poptávky nanečisto · admin', 'noindex' => true])

@php
    $in = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal';
    $statuses = ['new' => 'čeká na nabídku', 'offered' => 'nabídka', 'skipped' => 'není poptávka', 'failed' => 'nepovedlo se'];
    $short = ['good' => 'dobré', 'tool' => 'nástroj', 'price' => 'cena', 'cannot' => 'neumíme', 'not_demand' => 'není poptávka'];
@endphp

@section('content')
@include('admin.nav')
@include('partials.flash')

<div class="flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="text-2xl font-extrabold text-ink">Poptávky nanečisto</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-500">Co lidé poptávají ve skupinách a co bychom jim nabídli: nástroj, cena, odkaz a text odpovědi. Nic se nikam neodesílá, nabídky jen čtete a hodnotíte; podle hodnocení se ladí nástroje.</p>
    </div>
    <nav class="flex flex-wrap gap-2 text-sm" aria-label="Filtr">
        <a href="{{ route('admin.demands.index') }}" class="chip {{ $show === 'todo' ? 'chip-on' : '' }}">K ohodnocení ({{ $todo }})</a>
        <a href="{{ route('admin.demands.index', ['show' => 'rated']) }}" class="chip {{ $show === 'rated' && ! $verdict ? 'chip-on' : '' }}">Ohodnocené ({{ $rated }})</a>
        <a href="{{ route('admin.demands.index', ['show' => 'skipped']) }}" class="chip {{ $show === 'skipped' ? 'chip-on' : '' }}">Vyřazené jako ne-poptávka ({{ $skipped }})</a>
        <a href="{{ route('admin.demands.index', ['show' => 'all']) }}" class="chip {{ $show === 'all' ? 'chip-on' : '' }}">Vše</a>
    </nav>
</div>

{{-- how the rated offers fared, and which tools they went to: where the tools need work --}}
@if($rated > 0)
<section class="mt-4 rounded-2xl border border-slate-200 bg-white p-4" id="demand-score">
    <h2 class="font-bold">Jak nabídky dopadly <span class="text-sm font-normal text-slate-500">· {{ $rated }} ohodnocených, {{ (int) round(100 * (int) ($counts['good'] ?? 0) / $rated) }} % by šlo poslat</span></h2>
    <div class="mt-2 flex flex-wrap gap-2 text-sm">
        @foreach(\App\Models\Demand::VERDICTS as $key => $label)
            <a href="{{ route('admin.demands.index', ['show' => 'rated', 'verdict' => $key]) }}" class="chip {{ $verdict === $key ? 'chip-on' : '' }}">{{ $label }}: {{ (int) ($counts[$key] ?? 0) }}</a>
        @endforeach
    </div>
    <table class="mt-3 text-left text-sm">
        <thead class="text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-3 py-2">Nástroj</th>@foreach($short as $label)<th class="px-3 py-2 text-right">{{ $label }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach($byTool as $tool => $row)
                <tr class="border-t border-slate-100"><td class="px-3 py-2">{{ $tool !== '' ? __('tools.'.$tool.'.title') : 'bez nástroje' }}</td>@foreach($short as $key => $label)<td class="px-3 py-2 text-right">{{ (int) ($row[$key] ?? 0) ?: '·' }}</td>@endforeach</tr>
            @endforeach
        </tbody>
    </table>
</section>
@endif

<details class="mt-4 rounded-2xl border border-slate-200 bg-white p-4" id="demand-new" @if($demands->isEmpty() || $errors->any()) open @endif>
    <summary class="cursor-pointer font-bold">Vložit poptávku ručně</summary>
    <form method="post" action="{{ route('admin.demands.store') }}" enctype="multipart/form-data" class="mt-3 grid gap-3 lg:grid-cols-2">
        @csrf
        <label class="block text-xs font-semibold text-slate-600 lg:col-span-2">Text příspěvku (jak ho člověk napsal)
            <textarea name="raw" required rows="5" maxlength="{{ \App\Domain\Demands\DemandOffers::RAW_MAX }}" class="{{ $in }}" placeholder="Dobrý den, hledám někoho, kdo by vytiskl…">{{ old('raw') }}</textarea></label>
        <label class="block text-xs font-semibold text-slate-600">Skupina<input name="group_name" maxlength="190" value="{{ old('group_name') }}" class="{{ $in }}"></label>
        <label class="block text-xs font-semibold text-slate-600">Kdo to napsal<input name="author" maxlength="160" value="{{ old('author') }}" class="{{ $in }}"></label>
        <label class="block text-xs font-semibold text-slate-600">Odkaz na příspěvek<input name="source_url" type="url" maxlength="2000" value="{{ old('source_url') }}" class="{{ $in }}" placeholder="https://www.facebook.com/groups/…"></label>
        <label class="block text-xs font-semibold text-slate-600">Fotka z příspěvku (nepovinná; slouží jen k rozpoznání, zákazníkovi se nepředává)<input name="photo" type="file" accept="image/jpeg,image/png,image/webp" class="{{ $in }}"></label>
        @if($errors->any())<p class="text-sm text-danger lg:col-span-2">{{ $errors->first() }}</p>@endif
        <div class="flex flex-wrap items-center gap-3 lg:col-span-2">
            <button class="btn-primary text-sm">Připravit nabídku</button>
            <span class="text-xs text-slate-500">Trvá asi 20 až 40 s (tři dotazy na asistenta, řádově desítky haléřů).</span>
        </div>
    </form>
</details>

@if($demands->isEmpty())
    <p class="mt-4 rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-500">Tady zatím nic není.</p>
@else
<div class="mt-4 overflow-x-auto rounded-2xl border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
            <tr><th class="px-3 py-2">Kdy</th><th class="px-3 py-2">Odkud</th><th class="px-3 py-2">Poptávka</th><th class="px-3 py-2">Nabídka</th><th class="px-3 py-2">Cena</th><th class="px-3 py-2">Hodnocení</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @foreach($demands as $d)
                <tr class="align-top hover:bg-slate-50">
                    <td class="whitespace-nowrap px-3 py-2 text-slate-500"><a href="{{ route('admin.demands.show', $d) }}" class="font-medium text-ink underline">{{ ($d->received_at ?? $d->created_at)->format('j. n. H:i') }}</a></td>
                    <td class="px-3 py-2 text-slate-500">{{ $d->source === 'mail' ? 'e-mail' : 'ručně' }}@if($d->group_name)<br><span class="text-xs">{{ \Illuminate\Support\Str::limit($d->group_name, 30) }}</span>@endif</td>
                    <td class="max-w-md px-3 py-2">{{ \Illuminate\Support\Str::limit($d->words(), 160) }}@if($d->author)<br><span class="text-xs text-slate-500">{{ $d->author }}</span>@endif</td>
                    <td class="px-3 py-2">
                        @if($d->status === 'offered')
                            {{ $d->tool_key ? __('tools.'.$d->tool_key.'.title') : 'bez nástroje' }}
                        @else
                            <span class="{{ $d->status === 'failed' ? 'text-danger' : 'text-slate-500' }}">{{ $statuses[$d->status] ?? $d->status }}</span>
                        @endif
                    </td>
                    <td class="whitespace-nowrap px-3 py-2">{{ $d->priceLine() ?: '—' }}</td>
                    <td class="px-3 py-2">{{ $d->verdict ? ($short[$d->verdict] ?? $d->verdict) : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $demands->links() }}</div>
@endif
@endsection
