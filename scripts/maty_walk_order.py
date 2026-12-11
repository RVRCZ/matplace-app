"""Maty on the order's page (part B of docs/prompts/maty-kolo1.md), called by scripts/maty_walk.py --part=b.

From a finished figurine to its order with the panel open: the talk goes on, the guide leads colour -> delivery -> e-mail ->
terms -> "Zaplatit"; the consent's button ticks the page's own box; "Zaplatit" only frames the page's button (no request to
pay or to the gateway leaves the page); the bar "Proč zatím neobjednáváte?" stays away while the panel is open; a button
of a model's answer (played in the server's shape) really changes the colour on the page.

Nothing is paid and no model is called: the local server runs with the fake assistant, the fake generator and the fake
slicer. The walk needs the queue worker (the figurine and the price of its print are made by jobs).
"""
import json
import time


def part_b(page, ctx, args, say, shot, box, over, last_line, wait_line, open_pet, BASE, PREFIX):
    play = {'answer': None}
    paid = []            # requests that would pay: none may leave the page

    def on_message(route):
        if play['answer']:
            answer, play['answer'] = play['answer'], None
            route.fulfill(status=200, content_type='application/json', body=json.dumps(answer))
        else:
            route.continue_()

    def on_pay(route):
        paid.append(route.request.url)
        route.abort()

    page.route('**/api/maty/message', on_message)
    page.route('**/pay', on_pay)
    page.route('**/checkout', on_pay)

    # ---- the figurine, with the panel open --------------------------------------------------------------------------
    open_pet(page)
    t = page.evaluate('() => window.MP_MATY.i18n')
    page.click('#maty-bubble')
    with page.expect_file_chooser(timeout=5000) as chooser:
        page.click('#maty-log [data-maty-act="pick_photo"]')
    chooser.value.set_files(args.photo)
    wait_line(page, lambda l: l['text'] == t['guide.create'])
    page.click('#maty-log [data-maty-act="create"]')
    page.wait_for_selector('#maty-log [data-maty-consent="photo"]', timeout=8000)
    page.click('#maty-log [data-maty-consent="photo"]')
    line = wait_line(page, lambda l: l['step'] in ('ready', 'price', 'failed'), args.model_wait * 1000)
    if not say(bool(line and line['step'] in ('ready', 'price')), 'the figurine is ready (the way to the order starts here)', json.dumps(line, ensure_ascii=False)):
        return
    lines_before = page.evaluate("() => document.querySelectorAll('#maty-log .maty-line').length")

    # ---- to the order: the panel stays open, the talk goes on --------------------------------------------------------
    # on a phone the button itself is folded away (the bar at the bottom presses it), so it is waited for as enabled, not as seen
    page.wait_for_selector('#tool-go:not([disabled])', state='attached', timeout=20000)
    page.evaluate("() => document.getElementById('tool-go').click()")
    page.wait_for_url('**/farm/orders/**', timeout=60000)
    page.wait_for_function("() => document.getElementById('maty')?.dataset.ready === '1'", timeout=30000)
    t = page.evaluate('() => window.MP_MATY.i18n')
    say(page.evaluate('() => window.MP_MATY.page') == 'order', 'the order of the figurine has Maty', page.url)
    say(page.locator('#maty-panel').is_visible(), 'the panel is still open on the order')
    kept = page.evaluate("() => document.querySelectorAll('#maty-log .maty-line').length")
    say(kept >= min(lines_before, 5), 'the talk of the figurine goes on (its lines are there)', f'{lines_before} -> {kept}')
    shot(page, 'order-open')

    steps = []

    def step(names, ms=90000):
        line = wait_line(page, lambda l: l['step'] in names, ms)
        if line and line['step']:
            steps.append(line['step'])
        return line

    # while the price of the print is counted: one sentence, no button (it may be over before the page is read)
    line = step(('o_wait', 'o_color', 'o_recalc', 'o_delivery'), 20000)
    if line and line['step'] == 'o_wait':
        say(line['text'] == t['guide.o_wait'] and line['buttons'] == [], 'while the price is counted: one sentence, no button', json.dumps(line, ensure_ascii=False))
    else:
        print('--  the counting of the price was over before the guide spoke; its sentence was not seen', flush=True)

    # the bar "Proč zatím neobjednáváte?" stays away while the panel is open (a driven browser never gets it by itself: it is shown by hand)
    has_bar = page.evaluate("() => { const el = document.getElementById('order-question'); if (!el) return false; el.hidden = false; document.dispatchEvent(new CustomEvent('mp:maty', { detail: { open: true } })); return true; }")
    if has_bar:
        say(page.locator('#order-question').is_hidden(), 'the order question hides while the panel is open')
        page.click('#maty-close')
        say(page.locator('#order-question').is_visible(), 'the order question comes back when the panel is closed')
        page.click('#maty-bubble')
        say(page.locator('#order-question').is_hidden(), 'and hides again with the panel')
    else:
        print('--  the order question is not on this page (its switch or its conditions); not seen', flush=True)

    # ---- the colour -----------------------------------------------------------------------------------------------
    line = step(('o_color', 'o_recalc'), 120000)
    say(bool(line and line['step'] == 'o_color'), 'the guide begins with the colour', json.dumps(line, ensure_ascii=False))
    shot(page, 'order-colour')
    state = page.evaluate("""() => { const main = [...document.querySelectorAll('#farm-material button[data-row="main"][data-colour]')];
        const list = main.length ? main.map((b) => ({ code: 'c' + b.dataset.colour, on: b.getAttribute('aria-checked') === 'true', off: b.disabled, name: b.getAttribute('aria-label') }))
            : [...document.querySelectorAll('#farm-colors button[data-slot][role="radio"]')].map((b) => ({ code: 's' + b.dataset.slot, on: b.getAttribute('aria-checked') === 'true', off: b.disabled, name: b.getAttribute('aria-label') }));
        return list.filter((c) => !c.off); }""")
    other = next((c for c in state if not c['on']), None)
    if other:
        # a button of the model's answer (played in the server's shape): `set` presses the page's own colour
        price_before = page.evaluate("() => document.getElementById('farm-price')?.textContent.trim() ?? ''")
        play['answer'] = {'talk': None, 'say': 'Zkuste tuhle. Náhled barvu jen přibližuje.', 'fixed': False, 'closed': False, 'left': 19,
                          'actions': [{'type': 'set', 'label': 'Použít barvu: ' + (other['name'] or ''), 'params': {'color': other['code']}}]}
        page.fill('#maty-input', 'Jaká barva se hodí?')
        page.press('#maty-input', 'Enter')
        page.wait_for_selector('#maty-log [data-maty-act="set"]', timeout=8000)
        page.click('#maty-log [data-maty-act="set"]')
        page.wait_for_timeout(1200)
        now = page.evaluate("""(code) => { const b = code[0] === 'c' ? document.querySelector('#farm-material button[data-row="main"][data-colour="' + code.slice(1) + '"]') : document.querySelector('#farm-colors button[data-slot="' + code.slice(1) + '"][role="radio"]');
            return b ? b.getAttribute('aria-checked') : null; }""", other['code'])
        say(now == 'true', 'the `set` button of an answer changes the colour on the page', f"{other['name']}: aria-checked={now}")
        price_after = page.evaluate("() => document.getElementById('farm-price')?.textContent.trim() ?? ''")
        print(f'--  the price beside the colour: {price_before} -> {price_after} (a statue has one price for every colour)', flush=True)
        shot(page, 'order-colour-set')
    else:
        print('--  the page offers one colour only; the `set` of a colour was not seen', flush=True)
        if page.locator('#maty-log [data-maty-act="keep_color"]').count():
            page.click('#maty-log [data-maty-act="keep_color"]')

    # the colour may need the price counted again before the page lets the order go on
    line = step(('o_delivery', 'o_recalc', 'o_wait', 'o_email', 'o_terms'), 30000)
    if line and line['step'] == 'o_recalc':
        page.click('#maty-log [data-maty-act="show"]')
        page.wait_for_timeout(700)
        page.evaluate("() => { const b = ['farm-reslice', 'farm-recolor', 'farm-slice-start'].map((i) => document.getElementById(i)).find((e) => e && !e.classList.contains('hidden') && e.getClientRects().length); if (b) b.click(); }")
        line = step(('o_delivery', 'o_email', 'o_terms'), 180000)

    # ---- the delivery ---------------------------------------------------------------------------------------------
    say(bool(line and line['step'] == 'o_delivery'), 'then the delivery', json.dumps(line, ensure_ascii=False))
    if line and line['step'] == 'o_delivery':
        page.click('#maty-log [data-maty-act="show"]')
        page.wait_for_timeout(900)
        say(page.evaluate("() => !!document.querySelector('#farm-delivery.maty-point, #farm-pay .maty-point')"), 'its button frames the page\'s own choice of delivery')
        shot(page, 'order-delivery')
        ways = page.evaluate("() => [...document.querySelectorAll('#farm-delivery .seg')].filter((b) => !b.classList.contains('hidden')).map((b) => b.dataset.value)")
        way = 'pickup' if 'pickup' in ways else ('packeta_home' if 'packeta_home' in ways else (ways[0] if ways else None))
        if way:
            page.evaluate("(w) => document.querySelector(`#farm-delivery .seg[data-value=\"${w}\"]`).click()", way)
            page.wait_for_timeout(500)
            for name, value in [('name', 'Walk Test'), ('phone', '+420601000000'), ('street', 'Zkušební 1'), ('city', 'Plzeň'), ('zip', '30100')]:
                f = page.locator(f'#farm-pay [name="address[{name}]"]')
                if f.count() and f.first.is_visible():
                    f.first.fill(value)
        print(f'--  the ways of delivery on the page: {ways}; chosen by the walk: {way}', flush=True)

    # ---- the e-mail (a guest's order only) ---------------------------------------------------------------------------
    line = step(('o_email', 'o_terms'), 30000)
    if not line or line['step'] not in ('o_email', 'o_terms'):
        say(False, 'the delivery could not be completed by the walk; the next steps were not reached', json.dumps(page.evaluate("() => window.MP_ORDER_GUIDE.blocker()?.text ?? null"), ensure_ascii=False))
        shot(page, 'order-stuck')
        return
    if page.locator('#farm-email').count():
        say(bool(line and line['step'] == 'o_email'), 'then the e-mail', json.dumps(line, ensure_ascii=False))
        page.click('#maty-log [data-maty-act="show"]')
        page.wait_for_timeout(700)
        say(page.evaluate("() => document.activeElement?.id") == 'farm-email', 'its button brings the page\'s own field into view with the cursor in it')
        page.fill('#farm-email', f'walk-{int(time.time())}@example.com')
        line = step(('o_terms',), 20000)

    # ---- the terms: the consent only by the customer's tap on the wording of the box -----------------------------------
    say(bool(line and line['step'] == 'o_terms'), 'then the terms', json.dumps(line, ensure_ascii=False))
    wording = page.evaluate("() => document.getElementById('farm-terms').closest('label').querySelector('span').textContent.replace(/\\s+/g, ' ').trim()")
    button = page.locator('#maty-log [data-maty-consent="terms"]')
    say(button.count() == 1 and button.inner_text().replace('\n', ' ').strip() == wording, 'the consent\'s button carries the wording of the page\'s box', wording)
    say(not page.evaluate("() => document.getElementById('farm-terms').checked"), 'the box is not ticked before the tap')
    say(page.locator('#maty-log [data-maty-block="consent"] a').get_attribute('href').endswith('/terms') or 'podminky' in page.locator('#maty-log [data-maty-block="consent"] a').get_attribute('href'), 'the consent links to the whole terms', page.locator('#maty-log [data-maty-block="consent"] a').get_attribute('href'))
    # the page's own box is in view beside the talk (above the panel on a phone), unticked before the tap and ticked after it
    seen = """() => { const b = document.getElementById('farm-terms'); const r = b.getBoundingClientRect(); const at = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
        return { inView: r.top >= 0 && r.bottom <= innerHeight, uncovered: !!at && (at === b || !!at.closest('label')?.contains(b)), checked: b.checked, top: Math.round(r.top), panelTop: Math.round(document.getElementById('maty-panel').getBoundingClientRect().top) }; }"""
    page.wait_for_timeout(2800)    # the cursor is still in the e-mail's field: the page moves once the typing has stopped for 1.5 s
    before = page.evaluate(seen)
    say(before['inView'] and before['uncovered'] and not before['checked'], 'the page\'s box is seen beside the talk while the consent is asked', json.dumps(before))
    shot(page, 'order-terms')
    button.click()
    page.wait_for_timeout(1200)
    after = page.evaluate(seen)
    say(after['inView'] and after['uncovered'] and after['checked'], 'the tick is seen to land on the page\'s box', json.dumps(after))
    say(last_line(page)['text'] == t['consent.given.terms'], 'the talk confirms the consent in words', last_line(page)['text'])
    shot(page, 'order-terms-ticked')
    say(page.evaluate("() => document.getElementById('farm-terms').checked && document.getElementById('farm-terms').dataset.via === 'maty' && /^[a-f0-9]{8}$/.test(document.getElementById('farm-terms').dataset.version)"),
        'the tap ticks the page\'s own box and marks where the consent came from')

    # ---- the video: voluntary, asked once -----------------------------------------------------------------------------
    line = step(('o_video', 'o_pay'), 20000)
    if line and line['step'] == 'o_video':
        v = page.evaluate("() => document.getElementById('farm-video-consent').closest('label').querySelector('span').textContent.replace(/\\s+/g, ' ').trim()")
        say(page.locator('#maty-log [data-maty-consent="video"]').inner_text().replace('\n', ' ').strip() == v and page.locator('#maty-log [data-maty-skip="video"]').count() == 1,
            'the video is asked once, with the wording of its box and a way to leave it out')
        shot(page, 'order-video')
        page.click('#maty-log [data-maty-skip="video"]')
        say(not page.evaluate("() => document.getElementById('farm-video-consent').checked"), '"Teď ne" leaves the video\'s box unticked')
        line = step(('o_pay',), 20000)

    # ---- "Zaplatit": only shown, never pressed --------------------------------------------------------------------------
    say(bool(line and line['step'] == 'o_pay' and line['buttons'] == [t['act.pay']]), 'at the end the guide shows the way to "Zaplatit"', json.dumps(line, ensure_ascii=False))
    if line and line['step'] == 'o_pay':
        page.click('#maty-log [data-maty-act="pay"]')
        page.wait_for_timeout(900)
        say(page.evaluate("() => document.getElementById('farm-pay-btn').classList.contains('maty-point')"), '"Zaplatit" in the talk frames the page\'s own button')
        page.wait_for_timeout(1200)
        say(not paid and '/farm/orders/' in page.url, 'nothing was paid: no request to pay left the page', ', '.join(paid))
        shot(page, 'order-pay')
    print('--  the steps the guide said on the order: ' + ' -> '.join(steps), flush=True)

    # the bubble never lies over the price or the pay button
    page.click('#maty-close')
    hits = []
    for spot in ['#farm-price', '#farm-pay-btn', '#farm-terms']:
        page.evaluate("(sel) => document.querySelector(sel)?.scrollIntoView({ block: 'end' })", spot)
        page.wait_for_timeout(400)
        b = box(page, '#maty-bubble')
        for s in ['#farm-price', '#farm-pay-btn', '#farm-bar [data-bar-button]']:
            if over(b, box(page, s)):
                hits.append(f'{s} at {spot}')
    say(not hits, 'the bubble lies over neither the price nor the pay button', ', '.join(hits))
    shot(page, 'order-bubble')
