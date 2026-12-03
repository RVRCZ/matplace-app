{{-- The window of the trophy page in the empty viewer (docs/AX.md): three equal ways in side by side (Roman, 2 Dec 2026): a photo (a person or an animal),
     a ready-made figure (about twenty: cup, star, medal, ball and the sports; TrophyGallery), a model file of the visitor's own, and under that the fourth
     (3 Dec 2026): the figure described in words, made by the generator. resources/js/calc/trophy.ts drives it; after the first model the window goes and the model stands on the stage on its base. --}}
<div id="trophy-drop" class="flex max-h-full w-full max-w-3xl flex-col gap-2 overflow-y-auto rounded-xl border-2 border-dashed border-slate-400 bg-card/95 px-4 py-3 text-left shadow-sm">
    <div class="text-center">
        <span class="text-lg font-semibold text-ink">{{ __('trophy.window.title') }}</span>
        <p class="text-xs text-muted">{{ __('trophy.window.hint') }}</p>
    </div>

    <div class="grid gap-3 md:grid-cols-3">
        {{-- 1: a photo of a person or an animal (the figure generator) --}}
        <section data-way="photo" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
            <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="camera" class="h-4 w-4" />{{ __('trophy.way.photo') }}</h2>
            <p class="text-xs text-muted">{{ __('trophy.way.photo.hint') }}</p>
            @if($generator)
                <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="{{ __('trophy.way.photo') }}">
                    @foreach(['figure', 'pet'] as $k)
                        <label class="cursor-pointer rounded-lg border border-slate-300 bg-white p-1.5 text-center text-xs text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><input type="radio" name="trophy_subject" value="{{ $k }}" @checked($k === 'figure') class="sr-only">{{ __('trophy.subject.'.$k) }}</label>
                    @endforeach
                </div>
                <span class="relative flex h-20 items-center justify-center overflow-hidden rounded-lg border border-dashed border-slate-400 bg-slate-50 text-muted" data-photo-box>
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
        </section>

        {{-- 2: a ready-made figure of ours (no generator, no waiting) --}}
        <section data-way="figure" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
            <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="star" class="h-4 w-4" />{{ __('trophy.way.figure') }}</h2>
            <p class="text-xs text-muted">{{ __('trophy.way.figure.hint') }}</p>
            {{-- about twenty figures: a search field over a grid of small pictures that scrolls on its own (3 Dec 2026) --}}
            <input type="search" id="trophy-figure-find" class="field !mt-0 !min-h-8 !py-1 text-xs" placeholder="{{ __('trophy.figure.find') }}" aria-label="{{ __('trophy.figure.find') }}" autocomplete="off">
            <div id="trophy-figures" class="grid max-h-64 auto-rows-max grid-cols-3 gap-1.5 overflow-y-auto overscroll-contain pr-0.5">
                @foreach($tiles as $tile)
                    <button type="button" data-figure="{{ $tile['key'] }}" data-name="{{ mb_strtolower($tile['label']) }}" class="overflow-hidden rounded-lg border border-line bg-slate-50 p-1 text-[11px] leading-tight text-ink hover:border-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-action" aria-label="{{ $tile['label'] }}">
                        <img src="{{ $tile['image'] }}" alt="" width="96" height="96" class="mx-auto block aspect-square w-full object-contain">{{ $tile['label'] }}
                    </button>
                @endforeach
            </div>
            <p id="trophy-figure-none" class="hidden text-xs text-muted">{{ __('trophy.figure.none') }}</p>
        </section>

        {{-- the third column: a model file of the visitor's own and, under it, the figure described in words --}}
        <div class="flex flex-col gap-3">
        {{-- 3: a model file of the visitor's own (STL, 3MF, OBJ; from Printables too) --}}
        <section data-way="file" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
            <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="box" class="h-4 w-4" />{{ __('trophy.way.file') }}</h2>
            <p class="text-xs text-muted">{{ __('trophy.way.file.hint') }}</p>
            <span class="flex h-12 items-center justify-center rounded-lg border border-dashed border-slate-400 bg-slate-50 text-muted"><x-icon name="upload" class="h-6 w-6" /></span>
            <button type="button" id="trophy-file-pick" class="btn-secondary w-full gap-1 text-sm"><x-icon name="upload" class="h-4 w-4" />{{ __('trophy.file.pick') }}</button>
            <input type="file" accept=".stl,.3mf,.obj,model/stl,model/obj" id="trophy-file" class="sr-only" tabindex="-1">
            <p data-desktop-only class="text-xs text-muted">{{ __('trophy.file.drag') }}</p>
        </section>

        {{-- 4: the figure described in words (the generator's text way, led by "a trophy statuette": TrophyMaker::textPrompt) --}}
        @if($generator)
            <section data-way="describe" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
                <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="sparkles" class="h-4 w-4" /><label for="trophy-describe">{{ __('trophy.way.describe') }}</label></h2>
                <p id="trophy-describe-hint" class="text-xs text-muted">{{ __('trophy.way.describe.hint') }}</p>
                <textarea id="trophy-describe" rows="2" minlength="{{ \App\Domain\Tools\TrophyMaker::TEXT_MIN }}" maxlength="{{ \App\Domain\Tools\TrophyMaker::TEXT_MAX }}" class="field !mt-0 resize-none text-sm" placeholder="{{ __('trophy.describe.ph') }}" autocomplete="off" enterkeyhint="go" aria-describedby="trophy-describe-hint"></textarea>
                <button type="button" id="trophy-describe-go" class="btn-primary w-full gap-1.5 text-sm" disabled><x-icon name="sparkles" class="h-4 w-4" />{{ __('trophy.describe.go') }}</button>
            </section>
        @endif
        </div>
    </div>

    <p id="trophy-msg" class="hidden text-center text-xs font-medium text-danger" role="alert"></p>
    <p id="trophy-blocker" class="hidden text-center text-xs text-muted" aria-live="polite"></p>
</div>
