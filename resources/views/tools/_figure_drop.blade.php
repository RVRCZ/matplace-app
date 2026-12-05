{{-- The photos of a bust or a pet straight in the empty viewer (Roman, 17 Oct 2026: "user comfort"), and since 18 Oct the
     whole start there: a tap opens the same inputs as the panel (front first, then the free sides), a drop hands them
     over, the chosen ones show here as small pictures with a cross that takes them away again, and the model is made from
     here (the same form, requestSubmit) with the consent mirrored from the panel and the limit and the time beside it.
     resources/js/calc/figure.ts drives it; the logo of dots takes its place while the model is made, the model after.
     $consent, $limits (with the time a model takes), $submit: the texts of the tool (bust or pet). --}}
<div id="figure-drop" class="flex w-full max-w-sm flex-col items-center gap-2 lg:max-h-full lg:overflow-y-auto rounded-xl border-2 border-dashed border-slate-400 bg-card/95 px-4 py-3 text-center shadow-sm">
    {{-- the start: two plain ways to give a photo (Roman, 29 Nov 2026): upload one (gallery, files) or, on a phone or tablet, take one
         with the camera at once; a computer has the first button and the drop only. figure.ts shows the camera and hides the
         drop sentence by the device; both feed the same inputs as the panel (the shot goes through put()). --}}
    <div id="figure-drop-start" class="flex w-full flex-col items-center gap-2">
        <span data-drop-title class="text-lg font-semibold text-ink">{{ __('photo.add') }}</span>
        <div class="grid w-full grid-cols-1 gap-2 [&:has([data-touch-only]:not(.hidden))]:grid-cols-2">
            <button type="button" id="figure-drop-pick" class="btn-secondary flex-col gap-1 !py-4 text-base"><x-icon name="upload" class="h-6 w-6" />{{ __('photo.upload') }}</button>
            <label data-touch-only class="btn-secondary hidden cursor-pointer flex-col gap-1 !py-4 text-base has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><x-icon name="camera" class="h-6 w-6" />{{ __('photo.shoot') }}
                <input id="figure-drop-shot" type="file" accept="image/*" capture="environment" class="sr-only"></label>
        </div>
        <span data-drop-hint class="text-xs text-muted">{{ __('photo.add.hint') }}</span>
        <span data-desktop-only class="text-xs text-muted">{{ __('photo.drag') }}</span>
    </div>
    {{-- once the front photo is there, the other sides are offered at once, each as a place of its own (Roman, 14 Nov 2026) --}}
    <div id="figure-drop-more" class="hidden">
        <p class="text-base font-semibold text-ink">{{ __('figure.drop.more') }}</p>
        <p class="text-xs text-muted">{{ __('figure.drop.more.hint') }}</p>
    </div>
    <div id="figure-drop-thumbs" class="hidden flex-wrap justify-center gap-3 pt-1"></div>
    {{-- the consent (mirrored from the panel, figure.ts; its red frame stays until it is ticked), the limit and the button
         show up once the front photo is there: an empty dialog only asks for the photo (Roman, 18 Oct 2026) --}}
    <div id="figure-drop-go" class="hidden w-full flex-col gap-2">
        {{-- the pet's name with the photo (Roman, 14 Nov 2026): only where the tool hands a label ($name); the page's own
             script keeps it in step with the field of the panel --}}
        @isset($name)
            <label class="block text-left text-xs font-medium text-ink">{{ $name }}<input id="figure-drop-name" type="text" maxlength="24" autocomplete="off" placeholder="{{ $namePlaceholder ?? '' }}" class="field !mt-1 text-sm">
                @isset($nameHint)<span class="mt-0.5 block font-normal text-muted">{{ $nameHint }}</span>@endisset
            </label>
        @endisset
        {{-- the animal alone or with its owner (the pet page only): not part of the form, the page's script mirrors it into the panel --}}
        @isset($owner)
            <fieldset @class(['text-left', 'hidden' => ! config('features.pet_owner')])>
                <legend class="text-xs font-medium text-ink">{{ $owner['label'] }}</legend>
                <div class="mt-1 grid grid-cols-2 gap-1.5 text-xs" role="radiogroup">
                    @foreach(['0' => 'alone', '1' => 'with'] as $value => $key)
                        <label class="cursor-pointer rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-center text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><input type="radio" id="figure-drop-owner-{{ $value }}" name="drop_with_person" value="{{ $value }}" class="sr-only" @checked((string) $value === '0')>{{ $owner[$key] }}</label>
                    @endforeach
                </div>
            </fieldset>
        @endisset
        {{-- what to change on the photo, with the photos (Roman, 28 Nov 2026): the panel's field (tools._figure_wish) is the
             one the form sends; figure.ts keeps the two in step and takes this one away on a page without that field --}}
        <label class="block text-left text-xs font-medium text-ink">{{ __('figure.wish') }} <span class="font-normal text-muted">{{ __('figure.wish.optional') }}</span>
            <textarea id="figure-drop-wish" rows="2" class="field !mt-1 text-sm"></textarea>
        </label>
        @include('tools._consent_row', ['class' => 'text-left text-xs'] + (isset($owner) ? ['owner' => true] : []))
        <label data-consent-label class="flex items-start gap-2 text-left text-xs text-ink {{ auth()->user()?->photo_consent_at ? 'hidden' : '' }}"><input id="figure-drop-consent" type="checkbox" required @checked((bool) auth()->user()?->photo_consent_at) class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span data-drop-consent="0">{{ $consent }}</span>@isset($owner)<span data-drop-consent="1" class="hidden">{{ $owner['consentOwner'] }}</span>@endisset</label>
        <p class="text-xs text-muted">{{ $limits }}</p>
        <button type="button" id="figure-create" class="btn-primary w-full gap-1.5" disabled><x-icon name="sparkles" class="h-4 w-4" />{{ $submit }}</button>
    </div>
    <p id="figure-drop-msg" class="hidden text-xs font-medium text-danger" role="alert"></p>
</div>
