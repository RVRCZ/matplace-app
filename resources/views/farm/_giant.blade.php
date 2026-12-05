{{-- a giant statue (App\Domain\Farm\GiantPrints): parts printed / all, the statue from the front with the printed parts filled
     in, the assembly plan; filled by resources/js/calc/giant_progress.ts from the state's `giant` --}}
@php $giantNs = \App\Domain\Tools\MapVillage::isCompositionFile($order->modelFile) ? 'giant_farm.map.' : 'giant_farm.'; @endphp
<section id="farm-giant" class="mt-3 hidden rounded-xl bg-slate-50 p-3" data-giant>
    <div class="text-sm font-semibold text-slate-700">{{ __($giantNs.'title') }}</div>
    <div class="mt-1 text-sm text-slate-700" id="farm-giant-text" aria-live="polite"></div>
    <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-200"><div id="farm-giant-bar" class="h-full rounded-full bg-action transition-all duration-500" style="width:0%"></div></div>
    <p id="farm-giant-finish" class="mt-2 hidden text-sm text-slate-600"></p>
    @if($giantNs === 'giant_farm.map.')
        {{-- a map composed of tiles: the grid of its tiles is folded while the customer chooses (the price card it sits in shares
             the window's height with the model, every line here is taken from the model's picture); open once it is paid (giant_progress.ts) --}}
        <details id="farm-giant-fold" class="mt-2">
            <summary class="cursor-pointer text-xs font-semibold text-slate-600">{{ __($giantNs.'map_label') }}</summary>
            <figure id="farm-giant-map" class="mt-2 hidden">
                <svg class="mx-auto block max-h-56 w-full" role="img" aria-label="{{ __($giantNs.'map_label') }}"></svg>
                <figcaption class="mt-1 text-center text-xs text-slate-500">{{ __($giantNs.'map_legend') }}</figcaption>
            </figure>
        </details>
    @else
    <figure id="farm-giant-map" class="mt-3 hidden">
        <svg class="mx-auto block max-h-96 w-full" role="img" aria-label="{{ __($giantNs.'map_label') }}"></svg>
        <figcaption class="mt-1 text-center text-xs text-slate-500">{{ __($giantNs.'map_legend') }}</figcaption>
    </figure>
    @endif
    <p id="farm-giant-delivery" class="mt-2 hidden text-sm text-slate-600"></p>
    <a id="farm-giant-plan" href="#" target="_blank" rel="noopener" class="btn-secondary mt-3 hidden w-full text-sm">{{ __('giant_farm.plan_link') }}</a>
</section>
