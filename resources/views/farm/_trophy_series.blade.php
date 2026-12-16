{{-- a series of trophies as one order (docs/AX.md §19, App\Domain\Farm\TrophySeriesPrints): every piece with its line, its colour and
     its copies; one price, one payment, one parcel. resources/js/calc/farm.ts keeps the states of the pieces and the count up to date
     from the state's `series` --}}
@php $series = $state['series'] ?? null; @endphp
@if($series)
<section id="farm-series" class="mt-3 rounded-xl bg-slate-50 p-3" data-series>
    <div class="text-sm font-semibold text-slate-700">{{ __('trophy.series_order.title', ['n' => $series['count']]) }}</div>
    @if($series['unit_text'])
        <p class="mt-1 text-sm text-slate-700" id="farm-series-price">{{ __(! empty($series['average']) ? 'product.average' : 'trophy.series_order.price', ['n' => $series['count'], 'unit' => $series['unit_text']]) }}</p>
    @endif
    <p class="mt-1 text-xs text-slate-600">{{ __('trophy.series_order.note') }}</p>
    <p id="farm-series-progress" class="mt-1 hidden text-sm font-medium text-slate-700" aria-live="polite"></p>
    <ul id="farm-series-pieces" class="mt-2 space-y-1 text-sm">
        @foreach($series['pieces'] as $p)
            <li class="flex items-center gap-2" data-piece="{{ $p['n'] }}">
                <span class="h-3 w-3 shrink-0 rounded-full border border-slate-300" style="background: {{ $p['hex'] ?? '#d4a531' }}" aria-hidden="true"></span>
                <span class="min-w-0 flex-1 truncate">@if($p['copies'] > 1){{ $p['copies'] }} × @endif{{ $p['line'] }}</span>
                <span class="shrink-0 text-xs text-slate-500">{{ $p['color_text'] }}</span>
                <span class="shrink-0 text-xs font-semibold text-slate-600" data-piece-state>@if($series['paid']){{ __('trophy.series_order.state.'.$p['state']) }}@endif</span>
            </li>
        @endforeach
    </ul>
</section>
@endif
