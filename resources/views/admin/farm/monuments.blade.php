{{-- "Památky na mapách" (Roman, 7 Dec 2026: "Generovat automaticky. V adminu nové památky mít jako schválené."): every model of
     the maps' library (App\Domain\Tools\MapMonuments::library, App\Http\Controllers\Admin\MonumentsController). --}}
@extends('layouts.app', ['title' => 'Památky na mapách · admin', 'noindex' => true])

@php
    $what = ['a cathedral' => 'katedrála', 'a church' => 'kostel', 'a chapel' => 'kaple', 'a synagogue' => 'synagoga', 'a castle' => 'hrad, zámek, palác', 'a town hall' => 'radnice',
        'a city gate' => 'městská brána', 'a water tower' => 'vodárna', 'a windmill' => 'mlýn', 'a lighthouse' => 'maják', 'a tower' => 'věž', 'a monumental column' => 'sloup',
        'a wayside shrine' => 'boží muka, křížek', 'a monument' => 'pomník', 'a historic building' => 'historická budova'];
    $approved = count(array_filter($rows, fn ($r) => $r['status'] === \App\Domain\Tools\MapMonuments::APPROVED));
    $date = fn (?string $iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->timezone(config('app.timezone'))->format('j. n. Y H:i') : '–';
@endphp

@section('content')
@include('admin.farm.nav')

<p class="mt-3 text-sm text-slate-700">
    Modely památek, které se kladou na přesné mapy místo naměřené střechy. Vznikají automaticky (fotka z Wikimedia Commons → obrázek → Tripo,
    nejvýš {{ (int) config('maps.monuments.per_map', 2) }} na mapu a {{ (int) config('maps.monuments.per_day', 6) }} denně) a hned jsou schválené.
    Zamítnutá památka se na mapy nepokládá a znovu se negeneruje; na mapě zůstane naměřená budova s věží.
    V knihovně je <strong>{{ count($rows) }}</strong>, schválených {{ $approved }}.
</p>

@if($rows === [])
    <p class="mt-4 rounded-2xl border border-slate-200 bg-white px-4 py-6 text-center text-sm text-slate-500">Knihovna památek je zatím prázdná.</p>
@else
    <ol class="mt-4 space-y-3">
        @foreach($rows as $r)
            @php
                $m = $r['meta'];
                $credit = is_array($m['credit'] ?? null) ? $m['credit'] : [];
                $photo = is_string($m['photo'] ?? null) && $m['photo'] !== '' ? $m['photo'] : null;
                $for = is_array($m['made_for'] ?? null) ? $m['made_for'] : [];
                $file = ($for['subject_type'] ?? '') === 'model_file' ? ($files[(int) ($for['subject_id'] ?? 0)] ?? null) : null;
                $user = isset($for['user_id']) ? ($users[(int) $for['user_id']] ?? null) : null;
                $rejected = $r['status'] === \App\Domain\Tools\MapMonuments::REJECTED;
            @endphp
            <li data-monument="{{ $r['id'] }}" data-status="{{ $r['status'] }}" class="flex flex-wrap gap-4 rounded-2xl border {{ $rejected ? 'border-red-200 bg-red-50/40' : 'border-slate-200 bg-white' }} p-4 text-sm">
                <div class="flex shrink-0 gap-2">
                    @if(in_array('photo.jpg', $r['files'], true))
                        <a href="{{ route('admin.farm.monuments.file', [$r['id'], 'photo.jpg']) }}" target="_blank" rel="noopener" title="Fotka, podle které model vznikl">
                            <img src="{{ route('admin.farm.monuments.file', [$r['id'], 'photo.jpg']) }}" alt="Fotka {{ $m['name'] ?? $r['id'] }}" class="h-28 w-28 rounded-lg object-cover" loading="lazy">
                        </a>
                    @elseif($photo)
                        <img src="{{ \App\Domain\Tools\MapMonuments::COMMONS.rawurlencode(str_replace(' ', '_', $photo)) }}?width=240" alt="Fotka {{ $m['name'] ?? $r['id'] }}" class="h-28 w-28 rounded-lg object-cover" loading="lazy" referrerpolicy="no-referrer">
                    @else
                        <div class="flex h-28 w-28 items-center justify-center rounded-lg bg-slate-100 text-center text-xs text-slate-500">bez fotky</div>
                    @endif
                    @if(in_array('concept.png', $r['files'], true))
                        <a href="{{ route('admin.farm.monuments.file', [$r['id'], 'concept.png']) }}" target="_blank" rel="noopener" title="Obrázek, ze kterého generátor dělal model">
                            <img src="{{ route('admin.farm.monuments.file', [$r['id'], 'concept.png']) }}" alt="Obrázek pro generátor" class="h-28 w-28 rounded-lg border border-slate-200 bg-white object-contain" loading="lazy">
                        </a>
                    @endif
                </div>

                <div class="min-w-0 flex-1 space-y-1">
                    <h2 class="text-base font-semibold">
                        {{ $m['name'] ?? $r['id'] }}
                        <a class="ml-1 text-xs font-normal underline" href="https://www.wikidata.org/wiki/{{ $r['id'] }}" target="_blank" rel="noopener">{{ $r['id'] }}</a>
                        @if($rejected)
                            <span class="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Zamítnuto</span>
                        @else
                            <span class="ml-2 rounded-full bg-ok-soft px-2 py-0.5 text-xs font-semibold text-ok">Schváleno</span>
                        @endif
                    </h2>
                    <p class="text-slate-600">
                        {{ $what[$m['what'] ?? ''] ?? 'památka' }}@if(($m['kind'] ?? '') === 'point') · stojí na bodě @elseif(($m['kind'] ?? '') === 'building') · na půdorysu budovy @endif
                        · vznikla {{ $date($r['made_at']) }}
                        @if(! empty($m['credits'])) · {{ (int) $m['credits'] }} kreditů Tripo @endif
                        @if(($m['source'] ?? '') === 'put in by hand') · vložená ručně @endif
                    </p>
                    <p class="text-slate-600">
                        Model: {{ $r['triangles'] !== null ? number_format($r['triangles'], 0, ',', ' ').' trojúhelníků · ' : '' }}{{ number_format($r['bytes'] / 1e6, 1, ',', ' ') }} MB
                        @if(! empty($m['top_m'])) · výška {{ $m['top_m'] }} m @endif
                    </p>
                    <p class="text-slate-600">
                        Fotka:
                        @if($photo)
                            <a class="underline" href="{{ $credit['url'] ?? 'https://commons.wikimedia.org/wiki/File:'.rawurlencode(str_replace(' ', '_', $photo)) }}" target="_blank" rel="noopener">{{ $photo }}</a>
                            · {{ $credit['licence'] ?? 'licence neuvedena' }}@if(! empty($credit['author'])) · {{ $credit['author'] }}@endif
                            @if(! empty($m['photo_from'])) · nalezena {{ $m['photo_from'] === 'wikipedia' ? 'v článku Wikipedie' : 'na Commons' }}@endif
                        @else
                            neuvedena
                        @endif
                    </p>
                    <p class="text-slate-600">
                        Pro mapu:
                        @if($file)
                            <a class="underline" href="{{ route('api.files.stl', $file->uuid) }}" title="Model mapy (STL)">soubor #{{ $file->id }}</a>
                            @foreach($orders[$file->id] ?? [] as $o)
                                · <a class="underline" href="{{ route('admin.farm.orders.show', $o) }}">{{ $o->number ?? 'zakázka #'.$o->id }}</a>
                            @endforeach
                        @elseif(! empty($for['subject_id']))
                            soubor #{{ (int) $for['subject_id'] }} (už neexistuje)
                        @else
                            neznámo (vznikla dřív, než se to zapisovalo)
                        @endif
                        @if($user) · <a class="underline" href="{{ route('admin.users.show', $user) }}">{{ $user->email }}</a>
                        @elseif(! empty($for['session_id'])) · <a class="underline" href="{{ route('admin.farm.activity', ['session' => (int) $for['session_id']]) }}">host #{{ (int) $for['session_id'] }}</a>@endif
                    </p>
                    @if(! empty($m['status_at']))
                        <p class="text-xs text-slate-500">{{ $rejected ? 'Zamítnuto' : 'Vráceno' }} {{ $date($m['status_at']) }}@if(! empty($m['status_by'])) · {{ $m['status_by'] }}@endif</p>
                    @endif
                </div>

                <div class="shrink-0 self-start">
                    @if($rejected)
                        <form method="POST" action="{{ route('admin.farm.monuments.restore', $r['id']) }}">@csrf
                            <button type="submit" class="btn-secondary">Vrátit</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('admin.farm.monuments.reject', $r['id']) }}" onsubmit="return confirm('Zamítnout {{ addslashes($m['name'] ?? $r['id']) }}? Na mapy se pak nepokládá a znovu se negeneruje.')">@csrf
                            <button type="submit" class="btn-secondary text-red-700">Zamítnout</button>
                        </form>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
@endif
@endsection
