"""More of Maty's walks, called by scripts/maty_walk.py (docs/AN.md §30.8):

  --part=states  the states a visitor meets when the farm cannot serve him: a closed farm on the figurine's page, an order
                 whose page offers no colour (no stall question on top of it), the "what stopped you?" question walked to
                 its end (the typed answer kept as a signal and shown in the admin's detail of the talk), a closed and a
                 paused farm on the order
  --part=slice   an order that is not priced before its slice: "count the price" (o_recalc), the sentence while it is counted
                 (o_wait), then the colour, or with --expect=failed the fixed text of a failed preparation and a question left.
                 Server and worker run with FARM_QUOTE_BEFORE_SLICE=false, the worker with FAKE_SLICER_DELAY_MS=8000 or
                 FAKE_SLICER_FAIL=true (only the fake slicer reads them)
  --part=admin   the staff's pages with the talks of scripts/maty_walk_seed.php: the overview, a talk's detail, the tips,
                 the block on the campaigns' page; a picture of each and a check that nothing runs out of the window's width

The first two change the local farm through `php artisan tinker` (--php) and put it back; maty_walk.py refuses that unless
.env names a local sqlite database and the walk goes to 127.0.0.1.
"""
import json
import os
import time


def login(browser, pw, args, BASE, phone=False):
    """A signed-in admin in a context of his own (the visitor's pages never see his session)."""
    email, password = args.admin.split(':', 1)
    ctx = browser.new_context(**pw.devices['iPhone 13']) if phone else browser.new_context(viewport={'width': 1366, 'height': 800})
    page = ctx.new_page()
    page.goto(f'{BASE}/login', wait_until='domcontentloaded')
    page.fill('input[name="email"]', email)
    page.fill('input[name="password"]', password)
    page.press('input[name="password"]', 'Enter')
    page.wait_for_load_state('domcontentloaded')
    # the cookie bar would lie over every picture: the choice that measures nothing
    try:
        page.get_by_role('button', name='Jen nezbytné').click(timeout=3000)
    except Exception:
        pass
    return ctx, page


def figurine(page, args, wait_line, t):
    """From the open panel to a finished figurine: the photo, "Vytvořit", the consent when it is asked for."""
    if page.locator('#maty-panel').is_hidden():
        page.click('#maty-bubble')
    page.wait_for_selector('#maty-log [data-maty-act="pick_photo"]', timeout=8000)
    with page.expect_file_chooser(timeout=5000) as chooser:
        page.click('#maty-log [data-maty-act="pick_photo"]')
    chooser.value.set_files(args.photo)
    wait_line(page, lambda l: l['text'] == t['guide.create'])
    page.click('#maty-log [data-maty-act="create"]')
    try:
        page.wait_for_selector('#maty-log [data-maty-consent="photo"]', timeout=4000)
        page.click('#maty-log [data-maty-consent="photo"]')
    except Exception:
        pass   # the consent of this visit is already given
    return wait_line(page, lambda l: l['step'] in ('ready', 'price', 'closed', 'failed'), args.model_wait * 1000)


def lines(page):
    return page.evaluate("() => [...document.querySelectorAll('#maty-log .maty-line-m p:first-child')].map((p) => p.textContent)")


def to_order(page):
    page.wait_for_selector('#tool-go:not([disabled])', state='attached', timeout=20000)
    page.evaluate("() => document.getElementById('tool-go').click()")
    page.wait_for_url('**/farm/orders/**', timeout=60000)
    page.wait_for_function("() => document.getElementById('maty')?.dataset.ready === '1'", timeout=30000)
    return page.evaluate('() => window.MP_MATY.i18n')


def again(page):
    page.reload(wait_until='domcontentloaded')
    page.wait_for_function("() => document.getElementById('maty')?.dataset.ready === '1'", timeout=30000)


def part_states(page, browser, pw, args, say, shot, wait_line, open_pet, BASE, db):
    setting = lambda key, value: db(f"app(App\\Domain\\Farm\\FarmSettings::class)->set('{key}', {value}); echo 'ok';")
    slots = json.loads(db("echo json_encode(App\\Models\\FarmPrinterSlot::where('enabled', true)->pluck('id')->all());") or '[]')
    asked = []
    page.on('request', lambda r: asked.append(r.post_data_json) if r.url.endswith('/api/maty/message') and r.method == 'POST' else None)
    try:
        # ---- a closed farm on the figurine's page: no price, no order, the way to a person ------------------------------
        setting('farm_open', 'false')
        open_pet(page)
        t = page.evaluate('() => window.MP_MATY.i18n')
        say(page.evaluate('() => window.MP_MATY.farm') == 'closed', 'closed farm: the figurine\'s page tells the script')
        line = figurine(page, args, wait_line, t)
        say(bool(line and line['step'] in ('ready', 'closed')), 'closed farm: a figurine is still made', json.dumps(line, ensure_ascii=False))
        line = wait_line(page, lambda l: l['step'] == 'closed', 25000)
        say(bool(line and line['step'] == 'closed' and line['text'] == t['guide.closed'] and line['buttons'] == [t['act.question']]),
            'closed farm: instead of the price and "Objednat" she says the farm takes no orders, with "Nechat dotaz"', json.dumps(line, ensure_ascii=False))
        say(page.locator('#tool-go').count() == 0 and not any('Kč' in l for l in lines(page)), 'closed farm: no order button on the page and no amount in her lines')
        shot(page, 'pet-closed')
        page.click('#maty-log [data-maty-act="leave_question"]')
        say(page.locator('#maty-log [data-maty-block="question"]').count() == 1, 'closed farm: "Nechat dotaz" opens the form for a person')
        shot(page, 'pet-closed-question')

        # ---- an open farm again: a figurine and its order ------------------------------------------------------------------
        setting('farm_open', 'true')
        open_pet(page)
        t = page.evaluate('() => window.MP_MATY.i18n')
        line = figurine(page, args, wait_line, t)
        if not say(bool(line and line['step'] in ('ready', 'price')), 'open farm: the figurine is ready', json.dumps(line, ensure_ascii=False)):
            return
        t = to_order(page)
        token = page.url.rstrip('/').split('/')[-1].split('?')[0]
        line = wait_line(page, lambda l: l['step'] == 'o_color', 60000)
        say(bool(line and line['step'] == 'o_color'), 'the order begins with the colour while the farm offers colours', json.dumps(line, ensure_ascii=False))

        # ---- the page offers no colour: one honest sentence, the way to a person, no stall question ------------------------
        db("App\\Models\\FarmPrinterSlot::query()->update(['enabled' => false]); echo 'ok';")
        again(page)
        line = wait_line(page, lambda l: l['step'] == 'o_nocolor', 20000)
        say(bool(line and line['step'] == 'o_nocolor' and line['text'] == t['guide.o_nocolor'] and line['buttons'] == [t['act.question']]),
            'no colour on the page: she says it cannot be chosen now and offers "Nechat dotaz"', json.dumps(line, ensure_ascii=False))
        say(page.evaluate("() => document.querySelectorAll('#farm-material button[data-row][data-colour], #farm-colors button[data-slot][role=\"radio\"]').length") == 0,
            'no colour on the page: the page itself offers none', page.evaluate("() => (document.getElementById('farm-colors')?.textContent ?? '').replace(/\\s+/g, ' ').trim().slice(0, 80)"))
        shot(page, 'order-nocolour')
        page.wait_for_timeout(31000)
        said = lines(page)
        say(t['guide.o_stall'] not in said and said[-1] == t['guide.o_nocolor'], 'no colour on the page: after 31 s without an action no "what stopped you?" on top of it', said[-1])
        page.fill('#maty-input', 'Mohu si vybrat barvu?')
        page.press('#maty-input', 'Enter')
        page.wait_for_function("() => !document.querySelector('#maty-log .maty-typing')", timeout=20000)
        state = (asked[-1] or {}).get('state', {}) if asked else {}
        say(state.get('colour_unavailable') is True and state.get('can_pay') is False, 'no colour on the page: the message carries it to the server', json.dumps({k: state.get(k) for k in ('colour_unavailable', 'can_pay', 'guide')}))
        say(page.locator('#maty-log [data-maty-act="pay"]').count() == 0, 'no colour on the page: no way to "Zaplatit" in the talk')
        db(f"App\\Models\\FarmPrinterSlot::whereIn('id', {json.dumps(slots)})->update(['enabled' => true]); echo 'ok';")

        # ---- the colours are back: after 25 s without an action she asks what stopped the visitor; the answer is kept --------
        again(page)
        line = wait_line(page, lambda l: l['step'] == 'o_color', 20000)
        say(bool(line and line['step'] == 'o_color'), 'the colours are back: the guide asks for the colour again', json.dumps(line, ensure_ascii=False))
        line = wait_line(page, lambda l: l['text'] == t['guide.o_stall'], 40000)
        say(bool(line and line['text'] == t['guide.o_stall'] and line['buttons'] == []), 'after 25 s without an action she asks once what stopped the visitor', json.dumps(line, ensure_ascii=False))
        shot(page, 'order-stall')
        answer = f'Nevím, jestli soška dorazí do Vánoc {int(time.time())}'
        page.fill('#maty-input', answer)
        page.press('#maty-input', 'Enter')
        page.wait_for_function("() => !document.querySelector('#maty-log .maty-typing')", timeout=20000)
        say(bool(asked and (asked[-1] or {}).get('stall') is True), 'the answer goes to the server marked as the answer to her question')
        shot(page, 'order-stall-answered')
        talk = page.evaluate("() => JSON.parse(sessionStorage.getItem('mp_maty') ?? '{}').talk")
        page.wait_for_timeout(32000)
        say(lines(page).count(t['guide.o_stall']) == 1, 'she asks only once in a visit')
        if args.admin and talk:
            actx, admin = login(browser, pw, args, BASE)
            admin.goto(f'{BASE}/admin/farm/maty/{talk}', wait_until='domcontentloaded')
            body = admin.inner_text('body')
            say(answer in body and admin.locator('[data-maty-signal="stuck"]').count() >= 1 and answer in admin.locator('[data-maty-signal="stuck"]').last.inner_text(),
                'the admin\'s detail of the talk shows the typed answer as a signal', admin.url)
            admin.screenshot(path=os.path.join(args.out, f'{args.device}-states-admin-stall.png'), full_page=True)
            actx.close()

        # ---- the farm closes while the order waits: nothing leads to the payment ---------------------------------------------
        setting('farm_open', 'false')
        again(page)
        line = wait_line(page, lambda l: l['step'] == 'o_closed', 20000)
        say(bool(line and line['step'] == 'o_closed' and line['text'] == t['guide.o_closed'] and line['buttons'] == [t['act.question']]),
            'closed farm on the order: she says it and offers "Nechat dotaz", no step towards the payment', json.dumps(line, ensure_ascii=False))
        shot(page, 'order-closed')
        page.wait_for_timeout(4000)
        say(lines(page)[-1] == t['guide.o_closed'], 'closed farm on the order: the guide says nothing more')

        # ---- a pause: the order goes on, the page's sentence about the pause is handed to the last step ----------------------
        setting('farm_open', 'true')
        setting('farm_state', "'paused'")
        again(page)
        hold = page.evaluate('() => [window.MP_MATY.farm, window.MP_MATY.farmLine]')
        say(hold[0] == 'paused' and bool(hold[1]), 'paused farm on the order: the script has the page\'s sentence of the pause', json.dumps(hold, ensure_ascii=False))
        line = wait_line(page, lambda l: (l['step'] or '').startswith('o_') and l['step'] != 'o_closed', 20000)
        say(bool(line and line['step'] not in (None, 'o_closed', 'o_nocolor')), 'paused farm on the order: the guide leads on', json.dumps(line, ensure_ascii=False))
        shot(page, 'order-paused')
    finally:
        setting('farm_open', 'true')
        setting('farm_state', "'open'")
        db(f"App\\Models\\FarmPrinterSlot::whereIn('id', {json.dumps(slots)})->update(['enabled' => true]); echo 'ok';")


def part_slice(page, args, say, shot, wait_line, open_pet):
    open_pet(page)
    t = page.evaluate('() => window.MP_MATY.i18n')
    line = figurine(page, args, wait_line, t)
    if not say(bool(line and line['step'] in ('ready', 'price')), 'the figurine is ready', json.dumps(line, ensure_ascii=False)):
        return
    t = to_order(page)
    # not priced yet: the colour first (the page counts the price for a colour), then "count the price"
    line = wait_line(page, lambda l: l['step'] in ('o_color', 'o_recalc'), 60000)
    if line and line['step'] == 'o_color' and page.locator('#maty-log [data-maty-act="keep_color"]').count():
        page.click('#maty-log [data-maty-act="keep_color"]')
    line = wait_line(page, lambda l: l['step'] == 'o_recalc', 30000)
    say(bool(line and line['step'] == 'o_recalc' and line['text'] == t['guide.o_recalc'] and line['buttons'] == [t['act.recalc']]), 'an order without a price: she says the price has to be counted', json.dumps(line, ensure_ascii=False))
    page.click('#maty-log [data-maty-act="show"]')
    page.wait_for_timeout(900)
    say(page.evaluate("() => !!document.querySelector('#farm-slice-start.maty-point, #farm-reslice.maty-point, #farm-recolor.maty-point')"), 'her button frames the page\'s own button that counts the price')
    shot(page, 'order-recalc')
    page.evaluate("() => { const b = ['farm-slice-start', 'farm-reslice', 'farm-recolor'].map((i) => document.getElementById(i)).find((e) => e && !e.classList.contains('hidden') && e.getClientRects().length); b.click(); }")
    line = wait_line(page, lambda l: l['step'] == 'o_wait', 20000)
    say(bool(line and line['step'] == 'o_wait' and line['text'] == t['guide.o_wait'] and line['buttons'] == []), 'while the price is counted: one sentence, no button', json.dumps(line, ensure_ascii=False))
    shot(page, 'order-wait')
    if args.expect == 'failed':
        line = wait_line(page, lambda l: l['step'] == 'o_failed', 90000)
        say(bool(line and line['step'] == 'o_failed' and line['text'] == t['guide.o_failed'] and line['buttons'] == [t['act.question']]), 'a failed preparation: the fixed text and "Nechat dotaz"', json.dumps(line, ensure_ascii=False))
        shot(page, 'order-failed')
        page.click('#maty-log [data-maty-act="leave_question"]')
        mail = f'walk-{int(time.time())}@example.com'
        page.fill('#maty-q-email', mail)
        page.fill('#maty-q-text', 'Příprava tisku selhala, co teď?')
        page.click('#maty-log [data-maty-block="question"] button[type="submit"]')
        page.wait_for_function("() => !document.querySelector('#maty-log [data-maty-block=\"question\"]')", timeout=20000)
        say(mail in (lines(page)[-1] or ''), 'the question left from a failed order is confirmed with the e-mail', lines(page)[-1])
        shot(page, 'order-failed-question')
        return
    line = wait_line(page, lambda l: l['step'] in ('o_color', 'o_delivery', 'o_email', 'o_terms', 'o_recalc'), 90000)
    say(bool(line and line['step'] in ('o_color', 'o_delivery', 'o_email', 'o_terms')), 'once the price is counted the guide goes on by itself', json.dumps(line, ensure_ascii=False))
    shot(page, 'order-priced')


def part_admin(browser, pw, args, say, BASE, db):
    print('--  ' + db("require 'scripts/maty_walk_seed.php';").splitlines()[-1], flush=True)
    phone = args.device == 'iphone'
    ctx, page = login(browser, pw, args, BASE, phone)
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    token = lambda name: ('walkseed' + name).ljust(32, '0')
    n = 0

    def look(name, url, must, focus=None):
        nonlocal n
        n += 1
        res = page.goto(BASE + url, wait_until='domcontentloaded')
        body = page.inner_text('body')
        say(res.status == 200 and all(m in body for m in must), f'{name}: the page opens with what it should show', f'{res.status} {url}; missing: {[m for m in must if m not in body]}')
        wide = page.evaluate("() => [document.documentElement.scrollWidth, innerWidth]")
        say(wide[0] <= wide[1] + 1, f'{name}: nothing runs out of the window\'s width', f'{wide[0]} > {wide[1]}' if wide[0] > wide[1] + 1 else '')
        page.screenshot(path=os.path.join(args.out, f'{args.device}-admin-{n:02d}-{name}.png'), full_page=focus is None)
        if focus and page.locator(focus).count():
            page.locator(focus).first.scroll_into_view_if_needed()
            page.locator(focus).first.screenshot(path=os.path.join(args.out, f'{args.device}-admin-{n:02d}-{name}-block.png'))

    look('overview', '/admin/farm/maty', ['Maty', 'Lidé se ptají na doručení do Vánoc'])
    look('overview-staff', '/admin/farm/maty?staff=1&window=30d', ['Maty'])
    look('talk-pet', '/admin/farm/maty/' + token('pet'), ['Jaká fotka se hodí?', 'Dáte mi slevu?', 'Visitor asks for a discount'])
    look('talk-order-signal', '/admin/farm/maty/' + token('order'), ['Jaká barva se hodí?', 'Signál: neví jak dál', 'Nevím, jestli to stihnete do Vánoc'])
    look('talk-refused', '/admin/farm/maty/' + token('refused'), ['Why was my photo refused?', 'no_animal'])
    look('talk-staff', '/admin/farm/maty/' + token('staff'), ['Zkouška obsluhy'])
    look('campaigns', '/admin/stats/campaigns', ['Maty, poradkyně'], '[data-campaign-maty]')
    say(not errors, 'no script error on the staff\'s pages', ' | '.join(errors[:3]))
    ctx.close()
