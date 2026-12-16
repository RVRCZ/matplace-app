<div id="charm-start" class="my-3 space-y-3">
    <div role="group" aria-label="{{ __('charm.start') }}" class="grid grid-cols-3 gap-1.5">
        @foreach(['image', 'name', 'both'] as $action)
            <button type="button" data-charm-start="{{ $action }}" class="charm-start-tile">
                <svg viewBox="0 0 84 54" class="w-full max-w-24" aria-hidden="true">
                    @if($action === 'image')
                        <circle cx="42" cy="8" r="5" fill="none" stroke="#146a60" stroke-width="4"/>
                        <path d="M24 13h36q6 0 6 6v22q0 6-6 6H24q-6 0-6-6V19q0-6 6-6" fill="#11524e"/>
                        <rect x="18" y="10" width="48" height="34" rx="6" fill="#188574"/>
                        <circle cx="53" cy="19" r="4" fill="#ffd888"/>
                        <path d="M23 39l13-18 10 12 6-6 10 12Z" fill="#fff"/>
                    @elseif($action === 'name')
                        <g transform="rotate(-8 42 27)">
                            <rect x="6" y="14" width="72" height="30" rx="10" fill="#183664"/>
                            <rect x="6" y="11" width="72" height="30" rx="10" fill="#375b9e"/>
                            <circle cx="14" cy="26" r="3" fill="white"/>
                            <text x="46" y="33" text-anchor="middle" fill="white" font-size="19" font-weight="800">Alex</text>
                        </g>
                    @else
                        <g transform="rotate(-9 26 24)">
                            <rect x="5" y="7" width="54" height="29" rx="7" fill="#0c534b"/>
                            <rect x="5" y="5" width="54" height="28" rx="7" fill="#188574"/>
                            <circle cx="12" cy="19" r="2.5" fill="white"/>
                            <path d="M32 9l3 6 7 1-5 5 1 7-6-4-6 4 1-7-5-5 7-1Z" fill="#fff"/>
                        </g>
                        <g transform="rotate(7 53 36)">
                            <rect x="23" y="24" width="56" height="25" rx="7" fill="#ce591e"/>
                            <rect x="23" y="22" width="56" height="25" rx="7" fill="#ffb571"/>
                            <circle cx="30" cy="34" r="2.5" fill="white"/>
                            <text x="55" y="39" text-anchor="middle" font-size="14" font-weight="800" fill="#402312">Alex</text>
                        </g>
                    @endif
                </svg>
                <span @if($action === 'image') id="charm-image-label" @endif>{{ __('charm.'.$action) }}</span>
            </button>
        @endforeach
    </div>
    @php($maxCopies = \App\Domain\Farm\PlateLayout::MAX_COPIES)
    <div class="flex flex-wrap items-center justify-between gap-1.5">
        <label for="param-qty" class="text-sm font-medium text-ink">{{ __('charm.qty') }}</label>
        <div class="flex rounded-xl border border-slate-300 bg-white">
            <button type="button" class="h-11 w-11 rounded-l-xl text-xl" data-charm-delta="-1" aria-label="−1">−</button>
            <input id="param-qty" class="w-14 border-x border-line bg-white text-center font-semibold" type="number" inputmode="numeric" min="1" max="{{ $maxCopies }}" required value="1" aria-describedby="charm-qty-error">
            <button type="button" class="h-11 w-11 rounded-r-xl text-xl" data-charm-delta="1" aria-label="+1">+</button>
        </div>
    </div>
    <p hidden id="charm-qty-error" class="text-sm text-danger" role="alert">{{ __('charm.limit', ['max' => $maxCopies]) }}</p>
    <p id="charm-start-info" role="status" hidden class="rounded-xl bg-page p-2 text-sm text-ink"></p>
    @if(\App\Domain\Farm\ProductPrice::shown())
        @include('tools._product_price')
    @endif
</div>
