{{-- The sections of the admin. Every admin page starts with this line; the farm has its own second line under it. --}}
@php
    $sections = [
        'Statistiky' => ['admin.stats.funnel', ['admin.stats.*', 'admin.search_console.*']],
        'Farma' => ['admin.farm.dashboard', ['admin.farm.*', 'admin.youtube.*']],
        'Rozcestník' => ['admin.intake.index', ['admin.intake.*']],
        // demands seen in groups and the offers made of them, a dry run (docs/AY.md)
        'Poptávky' => ['admin.demands.index', ['admin.demands.*']],
        'Katalog' => ['admin.catalog.index', ['admin.catalog.*']],
        'Nástroje' => ['admin.tools.index', ['admin.tools.*']],
        'Kolekce' => ['admin.collections.index', ['admin.collections.*']],
        'Obsah' => ['admin.content.posts', ['admin.content.*']],
        'Meta' => ['admin.meta.index', ['admin.meta.*']],
        'AI' => ['admin.ai.index', ['admin.ai.*']],
        'E-maily' => ['admin.emails.index', ['admin.emails.*']],
        'Uživatelé' => ['admin.users.index', ['admin.users.*']],
        // the salespeople's offers of municipality models (docs/W.md section 17)
        'Nabídky' => ['admin.sales.index', ['admin.sales.*']],
    ];
    // answers "Máme zájem" the office has not dealt with yet
    $salesWaiting = \App\Models\SalesOffer::where('status', 'interested')->whereNull('handled_at')->count();
    $drafts = \App\Models\OutgoingEmail::where('status', 'draft')->count();
    // offers nobody has rated yet
    $demandsTodo = \App\Models\Demand::whereNull('verdict')->whereIn('status', ['offered', 'failed'])->count();
    // people's unread mails in the shared box, as the watch last counted them (docs/AU.md)
    $unreadHuman = (int) (\Illuminate\Support\Facades\Cache::get(\App\Domain\Mail\MailboxWatch::CACHE)['unread_human'] ?? 0);
@endphp
<nav class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-line pb-2 text-sm font-semibold" aria-label="Admin">
    @foreach($sections as $label => [$route, $patterns])
        <a href="{{ route($route) }}" @if(request()->routeIs(...$patterns)) aria-current="page" @endif class="{{ request()->routeIs(...$patterns) ? 'text-action-dark underline' : 'text-slate-600 hover:text-ink' }}">{{ $label }}@if($label === 'E-maily' && $unreadHuman > 0) <span class="rounded-full bg-red-600 px-1.5 text-xs text-white" title="nepřečtené od lidí">{{ $unreadHuman }}</span>@endif @if($label === 'Nabídky' && $salesWaiting > 0) <span class="rounded-full bg-action px-1.5 text-xs text-white" title="zájem k vyřízení">{{ $salesWaiting }}</span>@endif @if($label === 'Poptávky' && $demandsTodo > 0) <span class="rounded-full bg-action px-1.5 text-xs text-white" title="nabídky k ohodnocení">{{ $demandsTodo }}</span>@endif @if($label === 'E-maily' && $drafts > 0) <span class="rounded-full bg-action px-1.5 text-xs text-white" title="koncepty ke schválení">{{ $drafts }}</span>@endif</a>
    @endforeach
</nav>
{{-- the farm looks open to the admin while customers cannot order: the state says "otevřeno", but the switch "Farma je veřejná" is
     off (it stayed so 20 to 27 Dec 2026 and about 400 visitors met no order button). On every page of the admin, loud --}}
@if(config('farm.enabled') && config('farm.open', true) && ! config('farm.public'))
    <div data-farm-hidden class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-2xl border-2 border-red-600 bg-red-50 px-4 py-3 text-red-900" role="alert">
        <p class="text-sm"><strong class="text-base">Zákazníci teď NEMOHOU objednávat.</strong> Farma je otevřená, ale přepínač „Farma je veřejná“ je vypnutý: tlačítko objednávky vidíte jen vy jako správce.</p>
        <a href="{{ route('admin.farm.settings') }}#farm-public" class="btn-secondary">Zapnout v nastavení</a>
    </div>
@endif
