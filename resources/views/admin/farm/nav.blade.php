@include('admin.nav')
<nav class="mb-2 flex flex-wrap gap-2 text-sm" aria-label="Farm admin">
    @foreach(['dashboard' => 'admin.farm.dashboard', 'orders' => 'admin.farm.orders', 'printers' => 'admin.farm.printers', 'farms' => 'admin.farm.farms', 'materials' => 'admin.farm.materials', 'tuning' => 'admin.farm.tuning', 'photobox' => 'admin.farm.photobox', 'videos' => 'admin.youtube.index','settings' => 'admin.farm.settings', 'agents' => 'admin.farm.agents', 'credit' => 'admin.farm.credit'] as $key => $route)
        <a href="{{ route($route) }}" class="chip {{ ($key === 'dashboard' ? request()->routeIs($route, 'admin.farm.printers.show') : (request()->routeIs($route, $route.'.*') && ! request()->routeIs('admin.farm.printers.show'))) ? 'chip-on' : '' }}">{{ __('farm.admin.nav.'.$key) }}</a>
        @if($key === 'dashboard')
            {{-- what happened on the web, newest first (App\Domain\Stats\ActivityStream) --}}
            <a href="{{ route('admin.farm.activity') }}" class="chip {{ request()->routeIs('admin.farm.activity') ? 'chip-on' : '' }}">Aktivita na webu</a>
            {{-- the answers of visitors asked why they leave (App\Http\Controllers\Admin\ExitAnswersController) --}}
            <a href="{{ route('admin.farm.exits') }}" class="chip {{ request()->routeIs('admin.farm.exits') ? 'chip-on' : '' }}">Proč odcházejí</a>
            <a href="{{ route('admin.farm.maty') }}" class="chip {{ request()->routeIs('admin.farm.maty*') ? 'chip-on' : '' }}">Maty</a>
            {{-- the texts of every attempt at a model, the refused ones too (App\Http\Controllers\Admin\GenerationPassesController) --}}
            <a href="{{ route('admin.farm.passes') }}" class="chip {{ request()->routeIs('admin.farm.passes') ? 'chip-on' : '' }}">Průchody nástroji</a>
            {{-- inquiries for a giant statue (App\Domain\Tools\GiantInquiries): the count of new ones in the chip --}}
            <a href="{{ route('admin.farm.giant.inquiries') }}" class="chip {{ request()->routeIs('admin.farm.giant.inquiries') ? 'chip-on' : '' }}">Poptávky soch{{ ($giantNew = \App\Models\GiantInquiry::where('status', 'new')->count()) ? ' ('.$giantNew.')' : '' }}</a>
            {{-- the generated monuments of the maps (App\Http\Controllers\Admin\MonumentsController) --}}
            <a href="{{ route('admin.farm.monuments') }}" class="chip {{ request()->routeIs('admin.farm.monuments') ? 'chip-on' : '' }}">Památky na mapách</a>
        @endif
    @endforeach
    {{-- partners and discount codes (docs/AT.md) --}}
    <a href="{{ route('admin.affiliates') }}" class="chip {{ request()->routeIs('admin.affiliates*') ? 'chip-on' : '' }}">Partneři</a>
    <a href="{{ route('admin.promo-codes') }}" class="chip {{ request()->routeIs('admin.promo-codes*') ? 'chip-on' : '' }}">Slevové kódy</a>
    <a href="{{ route('admin.health') }}" class="chip {{ request()->routeIs('admin.health*') ? 'chip-on' : '' }}">Hlídač</a>
</nav>
{{-- the state of the whole service (App\Domain\Farm\FarmState, docs/AL.md §23) on every page of the farm's admin, loud while
     the farm does not serve customers, so that opening it again is not forgotten --}}
@php
    $farmState = \App\Domain\Farm\FarmState::current();
    $farmHeld = $farmState !== 'open'
        ? \App\Models\FarmOrder::with('user')->where('status', \App\Models\FarmOrder::STATUS_QUEUED)->where('kind', '!=', \App\Models\FarmOrder::KIND_PIECE)->get()->filter(fn ($o) => \App\Domain\Farm\FarmState::holds($o))->count()
        : 0;
    $farmUntil = \App\Domain\Farm\FarmState::pauseUntil();
@endphp
@if($farmState === 'open')
    <p data-farm-state="open" class="mb-2 text-xs text-slate-600">Stav farmy: <strong class="text-ok">otevřeno</strong> · <a href="{{ route('admin.farm.settings') }}#farm-state" class="underline">změnit</a></p>
@else
    <div data-farm-state="{{ $farmState }}" class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-2xl border-2 border-amber-500 bg-amber-100 px-4 py-3 text-amber-950" role="status">
        <p class="text-sm">
            @if($farmState === 'paused')
                <strong class="text-base">Farma má ODSTÁVKU.</strong>
                Zakázky zákazníků se nespouštějí{{ $farmHeld > 0 ? ', ve frontě čeká '.$farmHeld : '' }}.
                @if($farmUntil) Zákazníci vidí: tisk začne nejdřív {{ \App\Domain\Farm\FarmState::dateText($farmUntil, 'cs') }}.@elseif(config('farm.pause_until')) Datum konce odstávky už uplynulo, zákazníci vidí „jakmile farmu znovu spustíme“.@else Zákazníci vidí: tisk začne, jakmile farmu znovu spustíme.@endif
            @else
                <strong class="text-base">Farma je ZAVŘENÁ.</strong> Nové zakázky nejdou založit, ceny tisku a texty o tisku u nás web neukazuje.
                Zakázky zákazníků se nespouštějí{{ $farmHeld > 0 ? ', ve frontě čeká '.$farmHeld : '' }}.
            @endif
            Při odstávce nebo zavření zvažte pozastavení reklamy.
        </p>
        <a href="{{ route('admin.farm.settings') }}#farm-state" class="btn-secondary">Změnit stav</a>
    </div>
@endif
@include('partials.flash')
