{{-- Native radio groups also work before the calculator bundle has loaded. Only the chosen size is sent. --}}
<div class="mx-auto max-w-5xl" id="storefront">
    <p class="mt-2 text-center text-sm text-muted sm:text-lg">{{ __(in_array(\App\Domain\Farm\Shipping::HOME, app(\App\Domain\Farm\Shipping::class)->modes(), true) ? 'storefront.lead' : 'storefront.lead.local') }}</p>
    <div class="storefront-choices mt-4 sm:mt-6 {{ count($showcase) === 3 ? 'grid-cols-3' : (count($showcase) === 2 ? 'grid-cols-2' : 'grid-cols-1') }}" role="group" aria-label="{{ __('router.title') }}">
        @foreach($showcase as $key => $url)
            @php
                $statue = in_array($key, ['pet', 'figure'], true);
                $sizes = $statue ? \App\Domain\Intake\IntakePage::statueExamples() : [];
            @endphp
            <label class="storefront-tab">
                <input type="radio" class="sr-only" name="example" value="{{ $key }}" aria-controls="example-{{ $key }}" @checked($loop->first)>
                {{ __('storefront.'.$key.'.tab') }}
            </label>
            <article id="example-{{ $key }}" aria-labelledby="example-{{ $key }}-title" class="storefront-example" data-example="{{ $key }}">
                <div class="storefront-image relative">
                    @include('tools.picture', ['key' => $key, 'homeArt' => true, 'homeAlt' => __('storefront.image.'.$key), 'eager' => $loop->first, 'priority' => $loop->first, 'sizes' => '(min-width: 1024px) 530px, (min-width: 768px) 49vw, calc(100vw - 32px)'])
                    <span class="absolute left-2 top-2 rounded-md bg-white/95 px-2 py-1 text-xs font-medium text-ink">{{ __('storefront.image.label') }}</span>
                </div>
                <div class="flex min-w-0 flex-col justify-center">
                    <h2 id="example-{{ $key }}-title" class="text-2xl font-extrabold leading-tight tracking-tight text-ink lg:text-3xl">{{ __('storefront.'.$key.'.title') }}</h2>
                    <p class="mt-1.5 text-sm leading-relaxed text-muted lg:text-base">{{ __('storefront.'.$key.'.lead') }}</p>
                    @if($sizes)
                        <form method="get" action="{{ $url }}" class="mt-4">
                            <fieldset class="storefront-sizes {{ count($sizes) === 2 ? 'grid-cols-2' : 'grid-cols-1' }}">
                                <legend class="sr-only">{{ __('storefront.size') }}</legend>
                                @foreach($sizes as $mm => $size)
                                    <label class="storefront-size">
                                        <input type="radio" name="height" class="sr-only" value="{{ $mm }}" @checked($loop->first)>
                                        <span>{{ $mm / 10 }} cm</span>
                                        @if($size['price'])<span class="font-semibold">{{ $size['price'] }}</span>@endif
                                    </label>
                                    <div class="storefront-total" aria-live="polite">
                                        @if(! $size['price'])
                                            <span>{{ __('product.pending') }}</span>
                                            @if($size['delivery'])<span class="text-right">{{ __('storefront.delivery', ['fee' => $size['delivery']]) }}</span>@endif
                                        @elseif($size['total'])
                                            <span>{{ __('storefront.delivery', ['fee' => $size['delivery']]) }}</span>
                                            <strong class="text-right tracking-tight text-ink min-[351px]:text-lg sm:text-2xl">{{ __('storefront.total', ['price' => $size['total']]) }}</strong>
                                        @else
                                            <span>{{ __('storefront.piece') }}</span>
                                        @endif
                                    </div>
                                @endforeach
                            </fieldset>
                            <button type="submit" class="btn-primary mt-3 min-h-13 w-full gap-3">{{ __('storefront.'.$key.'.cta') }} <span aria-hidden="true">→</span></button>
                        </form>
                    @else
                        <a href="{{ $url }}" class="btn-primary mt-5 min-h-13 w-full gap-3">{{ __('storefront.'.$key.'.cta') }} <span aria-hidden="true">→</span></a>
                    @endif
                    <p class="mt-2 text-center text-sm text-muted">{{ __('storefront.preview') }}</p>
                </div>
            </article>
        @endforeach
    </div>
    <nav class="mt-3 grid grid-cols-2 gap-2 sm:mx-auto sm:mt-5 sm:max-w-xl sm:gap-4" aria-label="{{ __('storefront.more') }}">
        <a class="btn-secondary gap-2 px-2 text-center text-sm" href="#intake-text"><x-icon name="camera" class="h-5 w-5 shrink-0" />{{ __('storefront.idea') }}</a>
        <a class="btn-secondary gap-2 px-2 text-center text-sm" href="#router-file"><x-icon name="upload" class="h-5 w-5 shrink-0" />{{ __('router.file_link') }}</a>
    </nav>
</div>
