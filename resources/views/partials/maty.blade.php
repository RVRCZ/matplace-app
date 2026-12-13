{{-- Maty, the guide of the pet figurine (docs/AN.md §30, docs/prompts/maty-kolo1.md): a bubble with her face at the bottom right,
     above the phone's bar with the price, and the panel it opens. $page = pet | order; $order = the order's token on its page.
     Nothing is printed with the switch off (App\Domain\Maty\Maty::on; ?maty=1 shows it to a signed-in admin). The script
     (resources/js/site/maty.ts) builds the talk; every sentence here and there is a fixed one of lang/src/maty.json, what the
     model writes comes from POST /api/maty/message. --}}
@if(\App\Domain\Maty\Maty::on(request()))
    @php
        $matyPage = ($page ?? 'pet') === 'order' ? 'order' : 'pet';
        // closed or paused for this visitor (the order's page hands over the state of its order), with the page's own sentence
        $matyFarm ??= \App\Domain\Maty\Maty::farm();
        $matyKeys = ['teaser', 'ai_note', 'typing', 'failed', 'too_long', 'done.set', 'act.pick_photo', 'act.pick_other', 'act.order', 'act.recheck', 'act.pay', 'act.question', 'act.name', 'act.size',
            'guide.photo', 'guide.consent', 'guide.create', 'guide.wait', 'guide.ready', 'guide.price', 'guide.price.plain', 'guide.failed', 'guide.limit', 'guide.closed', 'consent.link', 'consent.given',
            'recheck.working', 'recheck.refused', 'question.lead', 'question.email', 'question.text', 'question.send', 'question.note', 'question.need_email', 'question.need_text', 'question.failed',
            ...($matyTexts ?? [])];
        $matyI18n = ['hello' => __($matyPage === 'order' ? 'maty.hello.order' : 'maty.hello'), 'too_long' => __('maty.too_long', ['n' => \App\Domain\Maty\MatyTalks::MAX_CHARS]), 'create' => __('pet.submit')];
        foreach ($matyKeys as $k) { $matyI18n[$k] ??= __('maty.'.$k); }
    @endphp
    <div id="maty" class="maty" data-page="{{ $matyPage }}">
        <button type="button" id="maty-teaser" class="maty-teaser" hidden>{{ __('maty.teaser') }}</button>
        <button type="button" id="maty-bubble" class="maty-bubble" aria-label="{{ __('maty.open') }}" aria-expanded="false" aria-controls="maty-panel">
            <img src="{{ asset('img/maty.webp') }}" width="56" height="56" alt="" decoding="async">
            <span class="maty-dot" data-maty-dot hidden></span>
        </button>
        <section id="maty-panel" class="maty-panel" role="dialog" aria-label="{{ __('maty.title') }}" hidden>
            <header class="maty-head">
                <img src="{{ asset('img/maty.webp') }}" width="36" height="36" alt="" class="h-9 w-9 rounded-full">
                <p class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">{{ __('maty.title') }}</p>
                <button type="button" id="maty-close" class="tool-icon-btn shrink-0" aria-label="{{ __('maty.close') }}"><x-icon name="x" class="h-4 w-4" /></button>
            </header>
            <div id="maty-log" class="maty-log" aria-live="polite"></div>
            <div id="maty-quick" class="maty-quick">
                {{-- the ready questions of the page it stands on: nobody asks about a photo on the order's page (Roman, 12 Dec 2026) --}}
                @foreach($matyPage === 'order' ? ['color', 'price', 'when'] : ['photo', 'price', 'when'] as $q)
                    <button type="button" class="chip" data-maty-quick>{{ __('maty.q.'.$q) }}</button>
                @endforeach
            </div>
            <form id="maty-form" class="maty-form" autocomplete="off">
                <label for="maty-input" class="sr-only">{{ __('maty.input') }}</label>
                <input id="maty-input" type="text" class="field !mt-0 min-w-0 flex-1 text-base sm:text-sm" maxlength="{{ \App\Domain\Maty\MatyTalks::MAX_CHARS }}" placeholder="{{ __('maty.input') }}" enterkeyhint="send">
                <button type="submit" class="tool-icon-btn !h-11 !w-11 shrink-0" aria-label="{{ __('maty.send') }}"><x-icon name="arrow-up" class="h-4 w-4" /></button>
            </form>
            <p class="maty-note">{{ __('maty.ai_note') }}</p>
        </section>
    </div>
    <script>
        window.MP_MATY = {{ \Illuminate\Support\Js::from([
            'page' => $matyPage,
            'order' => $order ?? null,
            'urls' => ['message' => route('api.maty.message'), 'event' => route('api.maty.event'), 'question' => route('api.maty.question')],
            'privacy' => route('privacy'),
            'locale' => app()->getLocale(),
            'email' => auth()->user()?->email,
            'max' => \App\Domain\Maty\MatyTalks::MAX_CHARS,
            'teaserMs' => 8000,
            'stallMs' => 25000,
            'farm' => $matyFarm['state'],
            'farmLine' => $matyFarm['line'],
            'i18n' => $matyI18n,
        ] + ($matyMore ?? [])) }};
    </script>
@endif
