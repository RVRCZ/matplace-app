@extends('layouts.app', ['title' => 'Poptávka · admin', 'noindex' => true])

@php
    $in = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal';
    $statuses = ['new' => 'čeká na nabídku', 'offered' => 'nabídka připravena', 'skipped' => 'vyřazeno: není poptávka', 'failed' => 'nabídka se nepovedla'];
    $price = (array) $demand->price;
    $decision = (array) $demand->decision;
@endphp

@section('content')
@include('admin.nav')
@include('partials.flash')

<a href="{{ route('admin.demands.index') }}" class="inline-flex min-h-11 items-center gap-1 text-sm text-slate-500 hover:text-ink"><x-icon name="arrow-left" class="h-4 w-4" />Poptávky nanečisto</a>
<h1 class="text-2xl font-extrabold text-ink">Poptávka z {{ ($demand->received_at ?? $demand->created_at)->format('j. n. Y H:i') }}
    <span class="text-base font-normal text-slate-500">· {{ $demand->source === 'mail' ? 'z e-mailu' : 'vložená ručně' }} · {{ $statuses[$demand->status] ?? $demand->status }}</span></h1>

<div class="mt-4 grid gap-4 lg:grid-cols-[1fr_1.2fr]">
    <section class="rounded-2xl border border-slate-200 bg-white p-4" id="demand-post">
        <h2 class="font-bold">Co člověk chce</h2>
        <p class="mt-1 text-xs text-slate-500">{{ $demand->author ?: 'autor neznámý' }}@if($demand->group_name) · {{ $demand->group_name }}@endif
            @if($demand->source_url) · <a href="{{ $demand->source_url }}" target="_blank" rel="noopener noreferrer" class="underline">otevřít příspěvek</a>@endif</p>
        @if($demand->photo_path)
            <a href="{{ route('admin.demands.photo', $demand) }}" target="_blank" rel="noopener"><img src="{{ route('admin.demands.photo', $demand) }}" alt="" class="mt-2 max-h-72 rounded-xl border border-line object-contain"></a>
        @endif
        <p class="mt-3 whitespace-pre-wrap text-sm text-ink">{{ $demand->words() }}</p>
        @if(! empty($demand->read['reason']))<p class="mt-2 text-xs text-slate-500">Asistent: {{ $demand->read['reason'] }}</p>@endif
        @if($demand->wish && trim($demand->wish) !== trim($demand->raw))
            <details class="mt-2 text-xs text-slate-500"><summary class="cursor-pointer">Jak to přišlo (celý text)</summary><p class="mt-1 whitespace-pre-wrap">{{ $demand->raw }}</p></details>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4" id="demand-offer">
        <h2 class="font-bold">Co bychom nabídli</h2>
        @if($demand->status === 'failed')
            <p class="mt-2 rounded-xl bg-red-50 p-3 text-sm text-danger">Nabídku se nepodařilo připravit: {{ $demand->error }}</p>
        @elseif($demand->status === 'skipped')
            <p class="mt-2 rounded-xl bg-studio p-3 text-sm">Asistent to nevyhodnotil jako poptávku, nabídku nepřipravil. Pokud to poptávka je, dejte „Zkusit znovu“ nebo to ohodnoťte níže, ať je vidět, že se spletl.</p>
        @elseif($demand->status === 'new')
            <p class="mt-2 text-sm text-slate-500">Nabídka se připravuje (fronta). Obnovte stránku za chvíli.</p>
        @else
            <p class="mt-2 text-sm"><span class="font-semibold">{{ $demand->tool_key ? __('tools.'.$demand->tool_key.'.title') : (($decision['wants_shape'] ?? false) ? 'Bez hotového nástroje: volný tvar' : 'Bez hotového nástroje: potřebuje člověka') }}</span>
                @if($demand->tool_key)<code class="text-xs text-slate-500">{{ $demand->tool_key }}</code>@endif
                <span class="text-xs text-slate-500">· jistota {{ number_format((float) $demand->confidence, 2) }}</span></p>
            @if(! empty($decision['summary']))<p class="mt-2 rounded-xl bg-studio p-3 text-sm">{{ $decision['summary'] }}</p>@endif
            @if($demand->params)<p class="mt-2 text-xs text-slate-500">Nastavení: <code>{{ json_encode($demand->params, JSON_UNESCAPED_UNICODE) }}</code></p>@endif
            @if(! empty($decision['questions']))<p class="mt-1 text-xs text-slate-500">Chybí mu: {{ implode(' · ', (array) $decision['questions']) }}</p>@endif
            @if(! empty($decision['alternatives']))<p class="mt-1 text-xs text-slate-500">Šlo by i: {{ implode(' · ', array_map(fn ($k) => __('tools.'.$k.'.title'), (array) $decision['alternatives'])) }}</p>@endif
            @if(! empty($decision['reason']))<p class="mt-1 text-xs text-slate-500">Proč: {{ $decision['reason'] }}</p>@endif

            <h3 class="mt-4 text-sm font-bold">Cena</h3>
            <p class="mt-1 text-sm"><span class="text-lg font-extrabold">{{ $demand->priceLine() ?: 'bez ceny' }}</span>@if($demand->priceLine() !== '' && ! empty($price['shipping'])) <span class="text-slate-500">+ doprava od {{ $price['shipping'] }}</span>@endif</p>
            <p class="mt-1 text-xs text-slate-500">{{ $price['basis'] ?? '' }}@if(! empty($price['tiers'])) Pásma: {{ implode(' · ', array_map(fn ($t) => 'do '.(int) $t[0].' mm '.(int) $t[1].' Kč', (array) $price['tiers'])) }}.@endif</p>

            <h3 class="mt-4 text-sm font-bold">Odkaz pro zákazníka</h3>
            <p class="mt-1 break-all text-sm"><a href="{{ $demand->offer_url }}" target="_blank" rel="noopener" class="underline">{{ $demand->offer_url }}</a></p>
            <p class="mt-1 text-xs text-slate-500">{{ $demand->tool_key ? 'Otevřete ho a podívejte se, co zákazník uvidí: nástroj s předvyplněným zadáním.' : 'Bez nástroje vede odkaz na hlavní stranu, kde člověk zadání napíše sám.' }}@if($demand->intake?->opened_at) Poprvé otevřen {{ $demand->intake->opened_at->format('j. n. H:i') }}.@endif</p>

            <h3 class="mt-4 text-sm font-bold">Text odpovědi <span class="font-normal text-slate-500">(nic se neodeslalo)</span></h3>
            <textarea id="demand-reply" readonly rows="7" class="{{ $in }}">{{ $demand->reply }}</textarea>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <button type="button" class="btn-secondary text-sm" id="demand-copy">Zkopírovat text</button>
                @if($demand->note)<span class="text-xs text-slate-600">Ke kontrole: {{ $demand->note }}</span>@endif
            </div>
        @endif
        <p class="mt-4 text-xs text-slate-500">Pokusů {{ $demand->runs }} · {{ $demand->duration_ms ?? '—' }} ms · {{ $demand->cost_czk !== null ? number_format((float) $demand->cost_czk, 3, ',', ' ').' Kč' : '—' }}</p>
    </section>
</div>

<section class="mt-4 rounded-2xl border border-slate-200 bg-white p-4" id="demand-verdict">
    <h2 class="font-bold">Hodnocení @if($demand->verdict)<span class="text-sm font-normal text-slate-500">· {{ \App\Models\Demand::VERDICTS[$demand->verdict] ?? $demand->verdict }}@if($demand->rated_at) · {{ $demand->rated_at->format('j. n. H:i') }}@endif @if($demand->ratedBy) · {{ $demand->ratedBy->name }}@endif</span>@endif</h2>
    <form method="post" action="{{ route('admin.demands.rate', $demand) }}" class="mt-2 grid gap-3">
        @csrf
        <label class="block text-xs font-semibold text-slate-600">Co bylo špatně / co by měl nástroj umět (nepovinné)
            <textarea name="verdict_note" rows="2" maxlength="500" class="{{ $in }}" placeholder="např. chtěl pohár, nabídlo medaili; cena má být za 10 kusů">{{ old('verdict_note', $demand->verdict_note) }}</textarea></label>
        <div class="flex flex-wrap gap-2">
            @foreach(\App\Models\Demand::VERDICTS as $key => $label)
                <button name="verdict" value="{{ $key }}" class="{{ $demand->verdict === $key ? 'btn-primary' : 'btn-secondary' }} text-sm">{{ $label }}</button>
            @endforeach
            @if($demand->verdict)<button name="verdict" value="" class="btn-quiet text-sm">Vzít hodnocení zpět</button>@endif
        </div>
    </form>
    <form method="post" action="{{ route('admin.demands.again', $demand) }}" class="mt-3 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3">
        @csrf
        <button class="btn-quiet text-sm">Zkusit znovu</button>
        <span class="text-xs text-slate-500">Po úpravě nástroje nebo pravidel: nabídka se udělá nanovo, tahle se s hodnocením uloží do historie níže.</span>
    </form>
</section>

@if(! empty($demand->history))
<section class="mt-4 rounded-2xl border border-slate-200 bg-white p-4" id="demand-history">
    <h2 class="font-bold">Dřívější pokusy</h2>
    <ol class="mt-2 space-y-2 text-sm">
        @foreach(array_reverse((array) $demand->history) as $h)
            <li class="rounded-lg bg-slate-50 p-3">
                <p class="text-xs text-slate-500">{{ ! empty($h['at']) ? \Carbon\Carbon::parse($h['at'])->timezone(config('app.timezone'))->format('j. n. H:i') : '' }}
                    · {{ ! empty($h['tool_key']) ? __('tools.'.$h['tool_key'].'.title') : ($statuses[$h['status'] ?? ''] ?? 'bez nástroje') }}@if(! empty($h['price'])) · {{ $h['price'] }}@endif
                    · hodnocení: {{ ! empty($h['verdict']) ? (\App\Models\Demand::VERDICTS[$h['verdict']] ?? $h['verdict']) : 'žádné' }}@if(! empty($h['verdict_note'])) – {{ $h['verdict_note'] }}@endif</p>
                @if(! empty($h['reply']))<p class="mt-1 whitespace-pre-wrap">{{ $h['reply'] }}</p>@endif
            </li>
        @endforeach
    </ol>
</section>
@endif

<script>
document.getElementById('demand-copy')?.addEventListener('click', async (e) => {
    const field = document.getElementById('demand-reply');
    try { await navigator.clipboard.writeText(field.value); } catch (_) { field.select(); document.execCommand('copy'); }
    e.target.textContent = 'Zkopírováno';
    setTimeout(() => { e.target.textContent = 'Zkopírovat text'; }, 2000);
});
</script>
@endsection
