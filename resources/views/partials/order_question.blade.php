{{-- "Zajímá nás váš názor" / "Proč zatím neobjednáváte?" (Roman, 8 Dec 2026): guests looked at the price for 10-20 s and left without a word, and the window that asked
     them as they left (partials/exit_survey) was answered by nobody. This is a small bar in the page under the price instead: shown by
     resources/js/calc/order_question.ts 25 s after the price while the order is unpaid, one tap sends the answer to POST /api/exit
     (ExitController, ExitAnswer::ON_ORDER_QUESTION, trigger `question`; /admin/farm/exits), "Něco jiného" lets words follow. Closed or
     answered, it is never asked again on that order (localStorage here, ExitAnswer::questionDone on the server). The caller decides
     whether it is offered at all (unpaid, the customer's own view, not answered yet); never for the staff, never with the switch off. --}}
@if(config('features.order_question') && ! \App\Support\Track::staff(request()))
    <div id="order-question" class="mt-3 rounded-xl border border-line bg-slate-50 px-3 py-2.5 text-sm" role="region" aria-labelledby="order-question-title" hidden
        data-url="{{ route('api.exit') }}" data-order="{{ $order->token }}">
        <div class="flex items-center justify-between gap-2">
            <div>
                <p id="order-question-title" class="font-semibold text-ink">{{ __('order_question.title') }}</p>
                <p class="text-xs text-muted">{{ __('order_question.question') }}</p>
            </div>
            <button type="button" data-oq-close class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-slate-100 hover:text-ink" aria-label="{{ __('order_question.close') }}"><x-icon name="x" class="h-4 w-4" /></button>
        </div>
        <div data-oq-ask class="mt-1.5 flex flex-wrap gap-2">
            @foreach(\App\Models\ExitAnswer::ON_ORDER_QUESTION as $reason)
                <button type="button" data-oq-reason="{{ $reason }}" class="chip">{{ __('order_question.reasons.'.$reason) }}</button>
            @endforeach
        </div>
        <form data-oq-more class="mt-2 flex gap-2" hidden novalidate>
            <input type="text" maxlength="500" class="field !mt-0 min-w-0 flex-1 text-sm" aria-label="{{ __('order_question.more') }}" placeholder="{{ __('order_question.more') }}">
            <button type="submit" class="btn-secondary !min-h-11 shrink-0 px-3 text-sm">{{ __('order_question.send') }}</button>
        </form>
        <p data-oq-sent class="mt-1 text-muted" role="status" hidden>{{ __('order_question.thanks') }}</p>
    </div>
@endif
