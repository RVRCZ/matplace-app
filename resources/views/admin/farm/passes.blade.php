{{-- "Průchody nástroji" (the owner, 5 Dec 2026: "začneme si nechávat i texty z průchodů"): every attempt at a model and what
     followed it, with its texts – what was typed, what the reader made of it, why it was refused, what the customer was told
     (App\Http\Controllers\Admin\GenerationPassesController, App\Domain\Generation\PassLog, docs/X.md §11). --}}
@extends('layouts.app', ['title' => 'Průchody nástroji · admin', 'noindex' => true])

@php
    $pageNames = ['bust' => 'busta', 'figure' => 'soška', 'pet' => 'mazlíček', 'pet_owner' => 'mazlíček s páníčkem', 'trophy' => 'trofej (osoba, popis)', 'trophy_pet' => 'trofej (zvíře)',
        'giant' => 'velká socha', 'part' => 'technický díl', 'home' => 'hlavní stránka'];
    $steps = \App\Models\GenerationPass::STEPS;
    $outcomes = \App\Models\GenerationPass::OUTCOMES;
    $whoNames = ['all' => 'všichni', 'customers' => 'jen zákazníci', 'admin' => 'jen moje (admin)'];
    $badge = ['accepted' => 'bg-emerald-100 text-emerald-900', 'finished' => 'bg-emerald-100 text-emerald-900', 'refused' => 'bg-amber-100 text-amber-900',
        'failed' => 'bg-red-100 text-red-900', 'asked' => 'bg-sky-100 text-sky-900', 'step' => 'bg-slate-100 text-slate-700'];
    $here = fn (array $change) => route('admin.farm.passes', array_filter($change + ['page_key' => $pageKey, 'outcome' => $outcome, 'who' => $who === 'all' ? null : $who, 'generation' => $token, 'session' => $session, 'photos' => $photos ? 1 : null]));
    $keptName = fn ($p) => is_string(($p->options ?? [])['kept_photo'] ?? null) ? $p->options['kept_photo'] : null;
    $json = fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $seconds = fn (?int $ms) => $ms === null ? null : ($ms < 10000 ? number_format($ms / 1000, 1, ',', ' ').' s' : round($ms / 1000).' s');
@endphp

@section('content')
@include('admin.farm.nav')

<p class="mt-3 text-sm text-slate-700">
    Každý pokus o model z fotky nebo z textu a to, co po něm následovalo: co zákazník napsal, jak tomu čtečka porozuměla, proč kontrola fotku nebo přání odmítla a co jsme mu
    na stránce řekli. Jsou tu i odmítnuté pokusy a vaše vlastní zkoušky. Neukládá se IP adresa ani e-mail; řádky mažeme po {{ \App\Models\GenerationPass::KEEP_DAYS }} dnech.
    @if($keepDays > 0)
        Přední fotku sošky z fotky (mazlíček, busta, postava) tak, jak ji zákazník poslal, tu vidíte {{ $keepDays }} dní, i odmítnutou; pak ji smažeme. Ukazuje se jen vám.
    @else
        Fotky zákazníků se neukládají (AI_PHOTO_KEEP_DAYS=0).
    @endif
    Dnes odmítnuto: <strong>{{ $refusedToday }}</strong>.
</p>

@if($waiting->isNotEmpty())
    {{-- the contacts left under the viewer ("Nechcete čekat?") of finished models: look at the model, then one offer (Roman, 19 Dec 2026) --}}
    <section class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm">
        <h2 class="font-bold text-ink">Čekají na nabídku ({{ $waiting->count() }})</h2>
        <p class="mt-1 text-slate-700">
            Tito návštěvníci nechali při vytváření modelu kontakt a odkaz na hotový model už dostali. Prohlédněte si model a pošlete jednu nabídku: ceny právě té sošky v 10, 15, 20 a 25 cm, jak je ukazuje stránka, vaši poznámku a odkaz na stránku, kde si zvolí velikost a barvy a objedná.
            Po odeslání kontakt smažeme; bez nabídky ho smažeme sami {{ $offerDays }} dní po vytvoření modelu.
        </p>
        <ul class="mt-2 divide-y divide-amber-200">
            @foreach($waiting as $g)
                @php $gKind = $g->description['kind'] ?? null; $gUrl = (new \App\Mail\GenerationReady($g))->url(); @endphp
                <li class="flex flex-wrap items-center gap-x-3 gap-y-2 py-2">
                    <time class="tabular-nums text-slate-500">{{ $g->created_at->timezone(config('app.timezone'))->format('j. n. H:i') }}</time>
                    <span class="font-medium">{{ $pageNames[$gKind] ?? 'model' }}</span>
                    <span class="break-all">{{ $g->notify_email ?: '+'.$g->notify_phone }}</span>
                    <a class="underline" href="{{ $gUrl }}" target="_blank" rel="noopener">prohlédnout model →</a>
                    <span class="text-slate-600">{{ str_replace("\n", ', ', \App\Mail\GenerationReady::prices($g)) }}</span>
                    <a class="underline text-slate-600" href="{{ $here(['generation' => $g->token]) }}">kroky modelu</a>
                    <form method="post" action="{{ route('admin.farm.passes.offer', $g) }}" class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                        @csrf
                        <input type="text" name="note" maxlength="500" placeholder="poznámka do nabídky (nepovinná)" class="field !mt-0 min-w-40 flex-1 text-sm">
                        <button class="btn-primary text-sm">Poslat nabídku</button>
                    </form>
                    <form method="post" action="{{ route('admin.farm.passes.offer.drop', $g) }}" onsubmit="return confirm('Smazat kontakt a nic neposlat?')">@csrf<button class="text-xs underline">zahodit</button></form>
                </li>
            @endforeach
        </ul>
    </section>
@endif

<div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
    <span class="text-slate-500">Stránka:</span>
    <a href="{{ $here(['page_key' => null]) }}" class="chip {{ $pageKey === null ? 'chip-on' : '' }}">všechny</a>
    @foreach($pageNames as $key => $name)
        <a href="{{ $here(['page_key' => $key]) }}" class="chip {{ $pageKey === $key ? 'chip-on' : '' }}">{{ $name }}</a>
    @endforeach
</div>
<div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
    <span class="text-slate-500">Výsledek:</span>
    <a href="{{ $here(['outcome' => null]) }}" class="chip {{ $outcome === null ? 'chip-on' : '' }}">všechny</a>
    @foreach($outcomes as $key => $name)
        <a href="{{ $here(['outcome' => $key]) }}" class="chip {{ $outcome === $key ? 'chip-on' : '' }}">{{ $name }}</a>
    @endforeach
    <span class="ml-3 text-slate-500">Kdo:</span>
    @foreach($whoNames as $key => $name)
        <a href="{{ $here(['who' => $key === 'all' ? null : $key]) }}" class="chip {{ $who === $key ? 'chip-on' : '' }}">{{ $name }}</a>
    @endforeach
    <a href="{{ $here(['photos' => $photos ? null : 1]) }}" class="chip ml-3 {{ $photos ? 'chip-on' : '' }}">jen s fotkou</a>
</div>
@if($token || $session)
    <p class="mt-2 text-sm text-slate-700">
        @if($token) Jen model <code>{{ $token }}</code>. @endif
        @if($session) Jen návštěvník #{{ $session }}. @endif
        <a class="underline" href="{{ $here(['generation' => null, 'session' => null]) }}">zrušit</a>
    </p>
@endif

@if($passes->isEmpty())
    <p class="mt-4 rounded-2xl border border-slate-200 bg-white px-4 py-6 text-center text-sm text-slate-500">Žádný průchod tomuto výběru neodpovídá.</p>
@else
    <ol class="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white text-sm">
        @foreach($passes as $p)
            <li class="border-b border-slate-100 last:border-b-0">
                <details>
                    <summary class="flex cursor-pointer flex-wrap items-baseline gap-x-3 gap-y-1 px-4 py-2 hover:bg-slate-50">
                        <time class="w-24 shrink-0 tabular-nums text-slate-500" datetime="{{ $p->created_at->toIso8601String() }}">{{ $p->created_at->format('j. n. H:i:s') }}</time>
                        <span class="font-medium">{{ $pageNames[$p->page] ?? $p->page }}</span>
                        <span class="text-slate-500">{{ $steps[$p->step] ?? $p->step }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $badge[$p->outcome] ?? 'bg-slate-100 text-slate-700' }}">{{ $outcomes[$p->outcome] ?? $p->outcome }}</span>
                        @if($p->error || $p->reason_code)<code class="text-xs text-slate-700">{{ implode(' / ', array_filter([$p->error, $p->reason_code])) }}</code>@endif
                        @if($p->is_admin)<span class="rounded-full bg-slate-800 px-2 py-0.5 text-xs font-semibold text-white">admin</span>@endif
                        @if($keptName($p))<span class="text-xs text-slate-500" title="uložená fotka">📷</span>@endif
                        <span class="min-w-0 flex-1 truncate text-slate-600">{{ \Illuminate\Support\Str::limit((string) ($p->wish ?: $p->prompt ?: $p->reason_text ?: $p->message), 110) }}</span>
                        <span class="ml-auto flex shrink-0 flex-wrap items-baseline gap-x-2 text-xs text-slate-500">
                            @if($p->duration_ms !== null)<span class="tabular-nums">{{ $seconds($p->duration_ms) }}</span>@endif
                            @if($p->user)
                                <a class="underline" href="{{ route('admin.users.show', $p->user) }}">{{ $p->user->email }}</a>
                            @elseif($p->anonymous_session_id)
                                <span>host #{{ $p->anonymous_session_id }}</span>
                            @endif
                        </span>
                    </summary>
                    <dl class="grid gap-x-4 gap-y-2 border-t border-slate-100 bg-slate-50 px-4 py-3 md:grid-cols-[11rem_1fr]">
                        @if($kept = $keptName($p))
                            <dt class="text-xs font-semibold text-slate-600">Fotka, jak ji poslal</dt>
                            <dd>
                                @if(\App\Domain\Generation\KeptPhotos::path($kept))
                                    <a href="{{ route('admin.farm.passes.photo', $kept) }}" target="_blank" rel="noopener"><img src="{{ route('admin.farm.passes.photo', $kept) }}" alt="" loading="lazy" class="max-h-64 rounded-lg border border-slate-200 bg-white"></a>
                                @else
                                    <span class="text-xs text-slate-500">už smazaná</span>
                                @endif
                            </dd>
                        @endif
                        @foreach([
                            'Přání k fotce (jak ho napsal)' => $p->wish,
                            'Popis / pokyn (jak ho napsal)' => $p->prompt,
                            'Jméno na podstavci' => $p->pedestal_name,
                            'Druhý řádek' => $p->pedestal_dedication,
                            'Důvod kontroly (jejími slovy)' => $p->reason_text,
                            'Co jsme řekli zákazníkovi' => $p->message,
                            'Chyba vnější služby' => $p->service_error,
                        ] as $label => $text)
                            @if($text !== null && $text !== '')
                                <dt class="text-xs font-semibold text-slate-600">{{ $label }}</dt>
                                <dd class="min-w-0 whitespace-pre-wrap break-words text-slate-900">{{ $text }}</dd>
                            @endif
                        @endforeach
                        @foreach(['Jak tomu porozuměla čtečka' => $p->understood, 'Příprava fotky a kontrola modelu' => $p->prep, 'Volby' => $p->options, 'Časy kroků' => $p->timings] as $label => $value)
                            @if(! empty($value))
                                <dt class="text-xs font-semibold text-slate-600">{{ $label }}</dt>
                                <dd class="min-w-0"><pre class="overflow-x-auto whitespace-pre-wrap break-words rounded-lg bg-white p-2 text-xs text-slate-800">{{ $json($value) }}</pre></dd>
                            @endif
                        @endforeach
                        <dt class="text-xs font-semibold text-slate-600">Ostatní</dt>
                        <dd class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-600">
                            <span>HTTP {{ $p->http_status ?? '–' }}</span>
                            <span>jazyk {{ $p->locale }}</span>
                            @if($p->kind)<span>druh {{ $p->kind }}</span>@endif
                            @if($p->generation_token)
                                <a class="underline" href="{{ $here(['generation' => $p->generation_token]) }}">všechny kroky modelu {{ $p->generation_token }}</a>
                            @endif
                            @if($p->anonymous_session_id)
                                <a class="underline" href="{{ $here(['session' => $p->anonymous_session_id]) }}">všechny pokusy tohoto návštěvníka</a>
                                <a class="underline" href="{{ route('admin.farm.activity', ['session' => $p->anonymous_session_id]) }}">jeho cesta webem →</a>
                            @endif
                        </dd>
                    </dl>
                </details>
            </li>
        @endforeach
    </ol>
    <div class="mt-4">{{ $passes->links() }}</div>
@endif
@endsection
