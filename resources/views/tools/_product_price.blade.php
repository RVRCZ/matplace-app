<div id="product-price" class="mt-2 rounded-xl border border-line bg-page p-3 text-sm text-ink" data-words="{{ json_encode(trans('product')) }}" data-buy="{{ __('param.go.buy', ['price' => ':price']) }}">
    <div role="status" aria-live="polite">
        <p data-pending class="text-sm text-muted">{{ __('product.pending') }}</p>
        <div data-current hidden>
            <div class="flex flex-wrap items-baseline justify-between gap-x-2">
                <span class="font-medium">{{ __('product.label') }}</span>
                <strong class="num text-lg" data-total></strong>
            </div>
            <p data-average></p>
            <p data-saved class="font-medium text-ok"></p>
        </div>
    </div>
    <button data-offer type="button" class="mt-2 w-full rounded-lg border border-line bg-card p-2 text-left hover:border-ink" hidden>
        <span class="block font-semibold underline" data-choose></span>
        <span class="mt-0.5 block text-xs text-ok" data-benefit></span>
    </button>
    <p data-shipping hidden class="mt-1 text-xs text-muted">{{ __('product.shipping') }}</p>
</div>
