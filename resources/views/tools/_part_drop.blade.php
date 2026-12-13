{{-- The window of the part's page in the empty viewer (docs/AV.md, round 2): the way the bust takes its photos (tools/_figure_drop.blade.php: the
     same box, the same buttons, the same consent row), with three places for a photo, each with a line about what it is for, one sentence, and
     the dimensions the designer asks for once the first photo or the sentence is there. resources/js/calc/part.ts drives it; the dots of the logo
     take its place while the part is designed, the model after. Photos and sentence are not part of a form: the script posts them itself. --}}
<div id="part-drop" class="flex w-full max-w-md flex-col gap-2 lg:max-h-full lg:overflow-y-auto rounded-xl border-2 border-dashed border-slate-400 bg-card/95 px-4 py-3 text-left shadow-sm">
    <div class="text-center">
        <span class="text-lg font-semibold text-ink">{{ __('part.drop.title') }}</span>
        <p class="text-xs text-muted">{{ __('part.drop.hint') }}</p>
    </div>

    <div class="space-y-2">
        @foreach(\App\Domain\Design\PartDesign::FIELDS as $role => $field)
            <div data-slot="{{ $role }}" class="flex flex-wrap items-center gap-3 rounded-lg border border-line bg-white p-2">
                <span class="relative flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-dashed border-slate-400 bg-slate-50 text-muted" data-slot-box>
                    <x-icon :name="['part' => 'box', 'place' => 'frame', 'ruler' => 'ruler'][$role]" class="h-5 w-5" />
                    <img data-slot-preview src="" alt="" class="absolute inset-0 hidden h-full w-full object-cover">
                </span>
                <span class="min-w-0 flex-1 basis-24 break-words leading-tight">
                    <span class="block text-sm font-medium text-ink">{{ __('part.slot.'.$role) }}</span>
                    <span class="block text-xs text-muted">{{ __('part.slot.'.$role.'.hint') }}</span>
                </span>
                <span class="flex flex-wrap gap-1 max-[420px]:w-full min-[420px]:flex-col">
                    {{-- the first place takes the photo the router handed over (intake_preload.ts); the input of a place is the one the page sends --}}
                    <button type="button" data-slot-pick="{{ $role }}" class="btn-secondary !min-h-9 gap-1 px-2 !py-1 text-xs"><x-icon name="upload" class="h-4 w-4" />{{ __('photo.upload') }}</button>
                    <label data-touch-only class="btn-secondary hidden !min-h-9 cursor-pointer gap-1 px-2 !py-1 text-xs has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><x-icon name="camera" class="h-4 w-4" />{{ __('photo.shoot') }}
                        <input type="file" accept="image/*" capture="environment" data-slot-shot="{{ $role }}" class="sr-only"></label>
                    <button type="button" data-slot-remove="{{ $role }}" class="hidden text-xs font-medium text-action-dark underline" aria-label="{{ __('part.slot.remove') }}: {{ __('part.slot.'.$role) }}">{{ __('part.slot.remove') }}</button>
                </span>
                <input type="file" accept="image/*" data-slot-input="{{ $role }}" aria-label="{{ __('part.slot.'.$role) }}" @if($role === 'part') data-intake-photo @endif class="sr-only" tabindex="-1">
            </div>
        @endforeach
        <p data-desktop-only class="text-center text-xs text-muted">{{ __('photo.drag') }}</p>
    </div>

    <label class="block text-xs font-medium text-ink">{{ __('part.text.label') }} <span class="font-normal text-muted">{{ __('part.text.optional') }}</span>
        <textarea id="part-text" rows="2" maxlength="600" class="field !mt-1 text-sm" placeholder="{{ __('part.text.ph') }}"></textarea>
    </label>

    {{-- the dimensions the designer asks for, each with its estimate (filled by the script after the question) --}}
    <fieldset id="part-asked" class="hidden rounded-lg border border-line bg-white p-2" aria-live="polite">
        <legend class="px-1 text-xs font-semibold text-ink">{{ __('part.ask.title') }}</legend>
        <p class="text-xs text-muted">{{ __('part.ask.hint') }}</p>
        <div id="part-asked-list" class="mt-2 space-y-2"></div>
        <p id="part-asked-note" class="mt-2 hidden text-xs text-ink"></p>
    </fieldset>

    @include('tools._consent_row', ['class' => 'text-xs'])
    <label data-consent-label class="flex items-start gap-2 text-xs text-ink {{ auth()->user()?->photo_consent_at ? 'hidden' : '' }}"><input id="part-consent" aria-describedby="part-retention" type="checkbox" required @checked((bool) auth()->user()?->photo_consent_at) class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('part.consent') }}</span></label>
    <p id="part-retention" class="text-xs text-ink">{{ __('part.retention') }}</p>
    <p class="text-xs text-muted">{{ __('part.limits', ['n' => $freeGuest]) }}</p>

    <button type="button" id="part-create" class="btn-primary w-full gap-1.5" disabled><x-icon name="sparkles" class="h-4 w-4" /><span data-create-text>{{ __('part.create') }}</span></button>
    {{-- what is missing, said in grey under the button before anyone presses it (as the order page's payBlocker) --}}
    <p id="part-blocker" class="text-center text-xs text-muted" aria-live="polite"></p>
    <p id="part-msg" class="hidden text-xs font-medium text-danger" role="alert"></p>

    {{-- the machine could not: two ways that cost nobody any time, and no promise of a person --}}
    <div id="part-fail" class="hidden rounded-lg border border-line bg-white p-3 text-sm" role="alert">
        <p class="font-medium text-ink" data-fail-text></p>
        <p class="mt-1 text-xs text-muted">{{ __('part.fail.lead') }}</p>
        <div class="mt-2 flex flex-wrap gap-2">
            <a href="{{ route('home') }}#hero" class="btn-secondary gap-1.5 text-sm"><x-icon name="upload" class="h-4 w-4" />{{ __('part.fail.upload') }}</a>
            <button type="button" id="part-later-open" class="btn-secondary gap-1.5 text-sm">{{ __('part.fail.later') }}</button>
        </div>
        <div id="part-later" class="mt-3 hidden space-y-2">
            <label class="block text-xs font-medium text-ink">{{ __('part.later.email') }}<input id="part-later-email" type="email" maxlength="190" autocomplete="email" class="field !mt-1 text-sm"></label>
            <label class="flex items-start gap-2 text-xs text-ink"><input id="part-later-consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('part.later.consent') }}</span></label>
            <button type="button" id="part-later-send" class="btn-primary text-sm">{{ __('part.later.send') }}</button>
            <p id="part-later-msg" class="text-xs" aria-live="polite"></p>
        </div>
    </div>
</div>
