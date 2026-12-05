{{--
    "Who is to be on the statuette?" (docs/X.md §10): shown by figure.ts when the server answers that the photo holds more
    than one person or animal (409 ask_subjects). One question, the first choice preselected; the answer travels with the
    photo as `subjects` (the hidden field of the form) and decides what the clean picture keeps. $p = pet | figure (the
    texts); $consentOwner = the consent of a photographed person, asked for when a person is to stand beside the pet.
    Outside the form on purpose: its fields are not the form's.
--}}
@if(\App\Domain\Generation\PhotoPrep::enabled())
    <dialog id="figure-subjects" class="tool-dialog !w-[min(28rem,calc(100vw-1.5rem))]" aria-labelledby="figure-subjects-title">
        <div class="px-5 py-4">
            <h2 id="figure-subjects-title" class="text-lg font-semibold">{{ __($p.'.subjects.title') }}</h2>
            <p class="mt-1 text-sm text-muted">{{ __($p.'.subjects.lead') }}</p>
            <div class="mt-3 grid gap-2" role="radiogroup" aria-labelledby="figure-subjects-title">
                <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-300 bg-white p-3 text-left text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink">
                    <input type="radio" name="figure_subjects" value="one" checked class="mt-1 h-4 w-4 accent-ink">
                    <span>
                        <span class="block font-medium" data-subjects-one>{{ __($p.'.subjects.one') }}</span>
                        @if($p === 'pet')<span class="hidden font-medium" data-subjects-one-of>{{ __('pet.subjects.one_of') }}</span>@endif
                        <span class="block text-sm text-muted">{{ __($p.'.subjects.one.hint') }}</span>
                    </span>
                </label>
                <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-300 bg-white p-3 text-left text-ink has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink">
                    <input type="radio" name="figure_subjects" value="all" class="mt-1 h-4 w-4 accent-ink">
                    <span><span class="block font-medium">{{ __($p.'.subjects.all') }}</span><span class="block text-sm text-muted">{{ __($p.'.subjects.all.hint') }}</span></span>
                </label>
            </div>
            @isset($consentOwner)
                <label data-subjects-consent class="mt-3 hidden items-start gap-3 text-sm text-ink"><input type="checkbox" class="mt-0.5 h-5 w-5 accent-ink"> <span>{{ $consentOwner }}</span></label>
            @endisset
            <p data-subjects-msg class="tool-warn mt-2 hidden text-sm" aria-live="polite">{{ __('figure.subjects.need_consent') }}</p>
            <div class="mt-4 flex items-center gap-4">
                <button type="button" data-subjects-go class="btn-ink">{{ __('figure.subjects.go') }}</button>
                <button type="button" data-subjects-cancel class="text-sm text-muted underline">{{ __('figure.subjects.cancel') }}</button>
            </div>
        </div>
    </dialog>
@endif
