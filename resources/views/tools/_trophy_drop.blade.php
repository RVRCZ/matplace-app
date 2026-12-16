{{-- The window of the trophy page in the empty viewer (docs/AX.md §11). The ready-made trophies come first and take most of it (the owner, 3 Dec 2026:
     "ty připravené trofeje budeme nějak muset upřednostnit"): one big tile a sport with a search over them; a sport has several figures (TrophyGallery::variants).
     The other three ways (a photo, a model file, a description in words) are compact cards under the gallery, each opening on a click.
     Whatever the way, the window then asks one thing before the trophy is made: what is to be written on it (#trophy-ask; for a ready-made figure the same step
     shows the sport's figures to choose from, the first one chosen). resources/js/calc/trophy.ts drives it; after the first model the window goes. --}}
<div id="trophy-drop" class="flex w-full max-w-5xl scroll-mt-16 flex-col gap-3 lg:max-h-full lg:overflow-y-auto lg:overscroll-contain rounded-xl bg-card px-3 py-3 text-left shadow-sm sm:px-4">
    {{-- step 1: what the trophy is made of --}}
    <div id="trophy-pick" class="flex flex-col gap-3">
        {{-- the ready-made figures of ours (no generator, no waiting): the main thing --}}
        <section data-way="figure" class="flex flex-col gap-2">
            <div class="flex flex-wrap items-end gap-x-3 gap-y-2">
                <div class="min-w-0 flex-1">
                    <h2 class="text-lg font-semibold leading-tight text-ink">{{ __('trophy.window.pick') }}</h2>
                    <p class="text-xs text-muted">{{ __('trophy.window.pick.hint') }}</p>
                </div>
                <input type="search" id="trophy-figure-find" class="field !mt-0 !min-h-9 w-full !py-1 text-sm sm:w-56" placeholder="{{ __('trophy.figure.find') }}" aria-label="{{ __('trophy.figure.find') }}" autocomplete="off">
            </div>
            @if($bands && ($defaultBand = app(\App\Domain\Farm\TrophySeriesPrice::class)->bandFor(\App\Domain\Tools\TrophyMaker::DEFAULT_MM)))
                <p class="text-sm font-semibold text-ink" id="trophy-start-price">{{ __('trophy.start.price', ['mm' => \App\Domain\Tools\TrophyMaker::DEFAULT_MM, 'price' => \App\Support\Money::price($defaultBand[1])->format()]) }}</p>
            @endif
            <div class="flex flex-wrap gap-2 text-sm">
                @if($generator)
                    <button type="button" class="chip" data-open-way="pet"><x-icon name="camera" class="h-4 w-4" />{{ __('trophy.quick.agility') }}</button>
                @endif
                <button type="button" class="chip" data-open-way="other">{{ __('trophy.quick.other') }} ↓</button>
            </div>
            <span class="sr-only">{{ __('trophy.way.figure') }}</span>
            <div id="trophy-figures" class="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-6">
                @foreach($tiles as $tile)
                    <button type="button" data-sport="{{ $tile['key'] }}" data-label="{{ $tile['label'] }}" data-name="{{ mb_strtolower($tile['label']) }}" data-variants="{{ json_encode($tile['variants']) }}"
                        class="relative overflow-hidden rounded-lg border border-line bg-white p-1.5 text-xs font-medium leading-tight text-ink hover:border-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-action sm:text-sm">
                        <img src="{{ $tile['image'] }}" alt="" width="150" height="150" loading="lazy" decoding="async" class="mx-auto block h-20 w-full object-contain sm:h-24 lg:h-16 2xl:h-24">{{ $tile['label'] }}
                        @if(count($tile['variants']) > 1)<span class="num absolute right-1 top-1 rounded-full bg-slate-100 px-1.5 text-[11px] font-normal text-muted">{{ count($tile['variants']) }}<span class="sr-only"> {{ __('trophy.quick.variants') }}</span></span>@endif
                    </button>
                @endforeach
            </div>
            <p id="trophy-figure-none" class="hidden text-sm text-muted">{{ __('trophy.figure.none') }}</p>
        </section>

        {{-- the other three ways: smaller, under the gallery --}}
        <div data-other-ways tabindex="-1" class="flex flex-col gap-2 border-t border-line pt-3">
            <p class="text-center text-sm font-medium text-ink">{{ __('trophy.ways.other') }}</p>
            <div class="grid items-start gap-2 md:grid-cols-3">
                {{-- a photo of a person or an animal (the figure generator) --}}
                <details data-way="photo" class="rounded-lg border border-line bg-white">
                    <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 px-3 py-2 text-sm font-semibold text-ink [&::-webkit-details-marker]:hidden"><x-icon name="camera" class="h-4 w-4" />{{ __('trophy.way.photo') }}<x-icon name="chevron-down" class="ml-auto h-4 w-4 text-muted" /></summary>
                    <div class="flex flex-col gap-2 px-3 pb-3">
                        <p class="text-xs text-muted">{{ __('trophy.way.photo.hint') }}</p>
                        @if($generator)
                            <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="{{ __('trophy.way.photo') }}">
                                @foreach(['figure', 'pet'] as $k)
                                    <label class="cursor-pointer rounded-lg border border-slate-300 bg-white p-1.5 text-center text-xs text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><input type="radio" name="trophy_subject" value="{{ $k }}" @checked($k === 'figure') class="sr-only">{{ __('trophy.subject.'.$k) }}</label>
                                @endforeach
                            </div>
                            <span class="relative flex h-16 items-center justify-center overflow-hidden rounded-lg border border-dashed border-slate-400 bg-slate-50 text-muted" data-photo-box>
                                <x-icon name="camera" class="h-6 w-6" />
                                <img data-photo-preview src="" alt="" class="absolute inset-0 hidden h-full w-full object-cover">
                            </span>
                            <div class="flex gap-2">
                                <button type="button" id="trophy-photo-pick" class="btn-secondary !min-h-9 flex-1 gap-1 px-2 !py-1 text-xs"><x-icon name="upload" class="h-4 w-4" />{{ __('photo.upload') }}</button>
                                <label data-touch-only class="btn-secondary hidden !min-h-9 flex-1 cursor-pointer gap-1 px-2 !py-1 text-xs has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><x-icon name="camera" class="h-4 w-4" />{{ __('photo.shoot') }}
                                    <input type="file" accept="image/*" capture="environment" id="trophy-photo-shot" class="sr-only"></label>
                            </div>
                            <input type="file" accept="image/*" id="trophy-photo" class="sr-only" tabindex="-1">
                            <p data-desktop-only class="text-xs text-muted">{{ __('photo.drag') }}</p>
                            @include('tools._consent_row', ['class' => 'text-xs'])
                            <label data-consent-label class="flex items-start gap-2 text-xs text-ink {{ auth()->user()?->photo_consent_at ? 'hidden' : '' }}"><input id="trophy-consent" type="checkbox" required @checked((bool) auth()->user()?->photo_consent_at) class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('figure.consent') }}</span></label>
                            <button type="button" id="trophy-photo-go" class="btn-primary w-full gap-1.5 text-sm" disabled><x-icon name="sparkles" class="h-4 w-4" /><span data-create-text>{{ __('trophy.photo.go') }}</span></button>
                        @else
                            <p class="text-xs text-muted">{{ __('figure.unavailable') }}</p>
                        @endif
                    </div>
                </details>

                {{-- a model file of the visitor's own (STL, 3MF, OBJ; from Printables too) --}}
                <details data-way="file" class="rounded-lg border border-line bg-white">
                    <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 px-3 py-2 text-sm font-semibold text-ink [&::-webkit-details-marker]:hidden"><x-icon name="box" class="h-4 w-4" />{{ __('trophy.way.file') }}<x-icon name="chevron-down" class="ml-auto h-4 w-4 text-muted" /></summary>
                    <div class="flex flex-col gap-2 px-3 pb-3">
                        <p class="text-xs text-muted">{{ __('trophy.way.file.hint') }}</p>
                        <button type="button" id="trophy-file-pick" class="btn-secondary w-full gap-1 text-sm"><x-icon name="upload" class="h-4 w-4" />{{ __('trophy.file.pick') }}</button>
                        <input type="file" accept=".stl,.3mf,.obj,model/stl,model/obj" id="trophy-file" class="sr-only" tabindex="-1">
                        <p data-desktop-only class="text-xs text-muted">{{ __('trophy.file.drag') }}</p>
                    </div>
                </details>

                {{-- the figure described in words (the generator's text way, led by "a trophy statuette": TrophyMaker::textPrompt) --}}
                @if($generator)
                    <details data-way="describe" class="rounded-lg border border-line bg-white">
                        <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 px-3 py-2 text-sm font-semibold text-ink [&::-webkit-details-marker]:hidden"><x-icon name="sparkles" class="h-4 w-4" />{{ __('trophy.way.describe') }}<x-icon name="chevron-down" class="ml-auto h-4 w-4 text-muted" /></summary>
                        <div class="flex flex-col gap-2 px-3 pb-3">
                            <label for="trophy-describe" id="trophy-describe-hint" class="text-xs text-muted">{{ __('trophy.way.describe.hint') }}</label>
                            <textarea id="trophy-describe" rows="2" minlength="{{ \App\Domain\Tools\TrophyMaker::TEXT_MIN }}" maxlength="{{ \App\Domain\Tools\TrophyMaker::TEXT_MAX }}" class="field !mt-0 resize-none text-sm" placeholder="{{ __('trophy.describe.ph') }}" autocomplete="off" enterkeyhint="go" aria-describedby="trophy-describe-hint"></textarea>
                            <button type="button" id="trophy-describe-go" class="btn-primary w-full gap-1.5 text-sm" disabled><x-icon name="sparkles" class="h-4 w-4" />{{ __('trophy.describe.go') }}</button>
                        </div>
                    </details>
                @endif
            </div>
        </div>
    </div>

    {{-- step 2: the figure of the sport (a ready-made one only) and the question every way ends with: what is to be written on the trophy --}}
    <div id="trophy-ask" class="hidden flex-col gap-3">
        <button type="button" id="trophy-ask-back" class="-my-1 inline-flex min-h-9 items-center gap-1 self-start text-sm text-muted hover:text-ink"><x-icon name="arrow-left" class="h-4 w-4" />{{ __('trophy.ask.back') }}</button>
        <div class="grid gap-4 md:grid-cols-2">
            <div id="trophy-ask-figure" class="hidden">
                <h2 class="text-base font-semibold text-ink"><span id="trophy-ask-sport"></span></h2>
                <p class="text-xs text-muted">{{ __('trophy.variants.pick') }}</p>
                <div id="trophy-variants" class="mt-2 grid grid-cols-4 gap-2 md:grid-cols-3 xl:grid-cols-4" role="radiogroup" aria-label="{{ __('trophy.variants.pick') }}" data-item="{{ __('trophy.variants.item', ['n' => ':n']) }}"></div>
            </div>
            <div class="flex flex-col gap-2">
                <h2 id="trophy-ask-title" class="text-lg font-semibold leading-tight text-ink">{{ __('trophy.ask.title') }}</h2>
                <p class="text-xs text-muted">{{ __('trophy.text.included') }}</p>
                {{-- the tournament set (docs/AX.md §20): these two lines are the gold (winner's) trophy; the participants' count may be said here
                     at once, silver, bronze and the participants' lines and colour follow in step 1 of the panel --}}
                <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-line p-2 text-sm font-medium text-ink has-[:checked]:border-ink has-[:checked]:bg-slate-50">
                    <input type="checkbox" class="h-5 w-5 shrink-0 accent-ink" id="trophy-podium" aria-describedby="trophy-podium-note">
                    {{ __('trophy.quick.podium') }}
                </label>
                <p class="hidden text-xs text-muted" id="trophy-podium-note">{{ __('trophy.quick.note') }}</p>
                <p id="trophy-ask-colors" class="hidden text-xs font-medium text-danger" role="status"></p>
                <p class="flex items-center gap-1.5 text-xs font-semibold text-ink"><span class="h-3 w-3 shrink-0 rounded-full border border-slate-300" style="background: {{ \App\Domain\Tools\TrophyColors::HEX['gold'] }}" aria-hidden="true"></span>{{ __('trophy.set.ask.gold') }}</p>
                <label class="block text-sm font-medium text-ink">{{ __('trophy.text.name') }}
                    <input id="trophy-ask-name" type="text" maxlength="24" class="field !mt-1" placeholder="{{ __('trophy.text.name.ph') }}" autocomplete="off" enterkeyhint="next">
                </label>
                <label class="block text-sm font-medium text-ink">{{ __('trophy.text.dedication') }}
                    <input id="trophy-ask-ded" type="text" maxlength="40" class="field !mt-1" placeholder="{{ __('trophy.text.dedication.ph') }}" autocomplete="off" enterkeyhint="go">
                </label>
                <label class="flex items-center justify-between gap-2 text-sm font-medium text-ink">{{ __('trophy.set.count') }}
                    <input id="trophy-ask-count" type="number" step="1" min="0" max="{{ \App\Domain\Tools\TrophySeries::MAX_PIECES - 1 }}" value="0" inputmode="numeric" class="field !mt-1 !w-24">
                </label>
                <p class="text-xs text-muted">{{ __('trophy.set.ask.more') }}</p>
                <p id="trophy-ask-total" class="text-sm font-semibold text-ink" role="status"></p>
                <p id="trophy-ask-msg" class="hidden text-xs font-medium text-danger" role="alert"></p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" id="trophy-ask-go" class="btn-primary flex-1 text-sm">{{ __('trophy.ask.go') }}</button>
                    <button type="button" id="trophy-ask-skip" class="btn-secondary text-sm">{{ __('trophy.ask.skip') }}</button>
                </div>
                <p class="text-xs text-muted">{{ __('trophy.ask.later') }}</p>
            </div>
        </div>
    </div>

    <p id="trophy-msg" class="hidden text-center text-xs font-medium text-danger" role="alert"></p>
    <p id="trophy-blocker" class="hidden text-center text-xs text-muted" aria-live="polite"></p>
</div>
