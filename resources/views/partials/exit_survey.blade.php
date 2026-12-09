{{-- "Why are you leaving?" (Roman, 29 Nov 2026): asked once of a visitor about to leave this page; the script decides
     when (resources/js/calc/exit_survey.ts), the answer goes to POST /api/exit (ExitController). $page = the tool's key
     or `order`; $order = the order's token on its page. Never for the staff, never with the switch off. --}}
@if(config('features.exit_survey') && ! \App\Support\Track::staff(request()))
    @php $onOrder = ($page ?? '') === 'order'; @endphp
    <dialog id="exit-survey" class="tool-dialog !w-[min(30rem,calc(100vw-1.5rem))]" aria-labelledby="exit-survey-title"
        data-url="{{ route('api.exit') }}" data-page="{{ $page }}" @isset($order) data-order="{{ $order }}" @endisset>
        <div class="px-5 py-4">
            <div class="flex items-start justify-between gap-3">
                <h2 id="exit-survey-title" class="text-lg font-semibold">{{ __('exit.title') }}</h2>
                <button type="button" data-exit-close class="tool-icon-btn shrink-0" aria-label="{{ __('exit.close') }}"><x-icon name="x" class="h-4 w-4" /></button>
            </div>
            <div data-exit-ask>
                <p class="mt-1 text-sm text-muted">{{ __('exit.lead') }}</p>
                <div class="mt-3 grid gap-2 sm:grid-cols-2">
                    {{-- a closed farm names no price to a visitor who is not an admin: no "the price is too high" either (PricesShown, docs/AL.md §23.9) --}}
                    @foreach(array_diff($onOrder ? \App\Models\ExitAnswer::ON_ORDER : \App\Models\ExitAnswer::ON_TOOL, \App\Support\PricesShown::hidden() && ! $onOrder ? ['price'] : []) as $reason)
                        <button type="button" data-exit-reason="{{ $reason }}" class="btn-secondary !min-h-11 w-full !justify-start px-3 text-left text-sm">{{ __('exit.reasons.'.$reason) }}</button>
                    @endforeach
                </div>
                <button type="button" data-exit-close class="mt-3 text-sm text-muted underline">{{ __('exit.skip') }}</button>
            </div>
            <form data-exit-more class="mt-2" hidden>
                <p class="text-sm font-semibold">{{ __('exit.thanks') }}</p>
                <label for="exit-survey-text" class="mt-2 block text-sm text-ink">{{ __('exit.more') }}</label>
                <textarea id="exit-survey-text" maxlength="1000" rows="3" class="field mt-1 w-full text-sm" placeholder="{{ __('exit.more_ph') }}"></textarea>
                <div class="mt-3 flex items-center gap-3">
                    <button type="submit" class="btn-secondary">{{ __('exit.send') }}</button>
                    <button type="button" data-exit-close class="text-sm text-muted underline">{{ __('exit.close') }}</button>
                </div>
            </form>
            <p data-exit-sent class="mt-3 text-sm" role="status" hidden>{{ __('exit.sent') }}</p>
        </div>
    </dialog>
@endif
