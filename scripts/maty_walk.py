#!/usr/bin/env python
"""
Maty on the pet figurine's page, walked the way a visitor walks it (docs/AN.md §30, docs/prompts/maty-kolo1.md §8), in a real
headless Chromium against a local server:

    cd public && FEATURE_MATY=true FEATURE_PHOTO_RECHECK=true ENGINE_ASSISTANT=fake QUEUE_CONNECTION=sync \
        php -d variables_order=EGPCS -S 127.0.0.1:8137 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
    python scripts/maty_walk.py --base=http://127.0.0.1:8137 --out=storage/app/scratch/walk --device=pc|iphone [--lang=cs|en|es]
        [--photo=public/img/tools/pet-800.jpg] [--admin=email:password] [--part=a|b|load|states|slice|admin] [--php=php]

What it checks (each line printed as OK or NO; any NO ends with exit 1; a picture of every step goes to --out):
  part a  the bubble is there and lies over neither the photo button, "Vytvořit" nor the price; the sentence beside it comes
          after 8 s without an action; the panel opens and closes; the guide's first step and its button open the file
          chooser; the consent asked in the talk ticks the page's own box; a refused photo opens the panel with both
          buttons; the second look sends the ticket; a `set` button really moves the slider and the price; a question left
          for Matplace arrives (and shows in /admin/intake with --admin)
  part b  from the finished figurine to its order with the panel open, the guide colour → delivery → e-mail → terms, the
          consent's button ticks the real box, "Zaplatit" is only framed, the bar "Proč zatím neobjednáváte?" stays away
  load    the page loads with the bubble (the other languages)
  states, slice, admin   scripts/maty_walk_more.py: a closed or paused farm and an order without colours, a slow or a
          failed slice, the staff's pages with seeded talks (they change a local sqlite database through artisan tinker)

What the walk cannot do against a local server and therefore plays itself, in the shape the server answers (the server's
side of these is in tests/Feature/MatyTest.php and MatyPhotoRecheckTest.php): the refusal of a photo (no key for the photo
check here: it lets everything pass) and the model's answer with a button (the fake assistant answers with an empty one).
Nothing is paid and no model is called.
"""
import argparse
import json
import os
import re
import subprocess
import sys
import time

from playwright.sync_api import sync_playwright

p = argparse.ArgumentParser()
p.add_argument('--base', default='http://127.0.0.1:8137')
p.add_argument('--out', default='storage/app/scratch/walk')
p.add_argument('--device', default='pc', choices=['pc', 'iphone'])
p.add_argument('--lang', default='cs', choices=['cs', 'en', 'es'])
p.add_argument('--photo', default='public/img/tools/pet-800.jpg')
p.add_argument('--admin', default=None)
p.add_argument('--part', default='a', choices=['a', 'b', 'load', 'states', 'slice', 'admin'])
p.add_argument('--php', default='php')
p.add_argument('--expect', default='', choices=['', 'failed'])
p.add_argument('--model-wait', type=int, default=240)
args = p.parse_args()

sys.stdout.reconfigure(encoding='utf-8')
BASE = args.base.rstrip('/')
PREFIX = '' if args.lang == 'cs' else '/' + args.lang
NAME = f'{args.device}-{args.lang}-{args.part}'
os.makedirs(args.out, exist_ok=True)
bad = []
shots = 0


def say(ok, what, more=''):
    print(('OK  ' if ok else 'NO  ') + what + (f'  [{more}]' if more else ''), flush=True)
    if not ok:
        bad.append(what)
    return ok


def shot(page, name):
    global shots
    shots += 1
    page.screenshot(path=os.path.join(args.out, f'{NAME}-{shots:02d}-{name}.png'))


def box(page, sel):
    """The box of the first visible element of a selector, or None."""
    return page.evaluate("""(sel) => { for (const el of document.querySelectorAll(sel)) { const r = el.getBoundingClientRect();
        if (getComputedStyle(el).visibility !== 'hidden' && r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight) return { x: r.left, y: r.top, w: r.width, h: r.height }; } return null; }""", sel)


def over(a, b):
    return bool(a and b and a['x'] < b['x'] + b['w'] and b['x'] < a['x'] + a['w'] and a['y'] < b['y'] + b['h'] and b['y'] < a['y'] + a['h'])


def clear_of(page, what, sels):
    """The bubble lies over none of the controls, wherever the page is scrolled to (top, each control in view, bottom)."""
    hits = []
    spots = [0] + [s for s in sels] + ['end']
    for spot in spots:
        if spot == 0:
            page.evaluate('window.scrollTo(0, 0)')
        elif spot == 'end':
            page.evaluate('window.scrollTo(0, document.documentElement.scrollHeight)')
        else:
            page.evaluate("(sel) => { const el = [...document.querySelectorAll(sel)].find((e) => e.getClientRects().length > 0); if (el) el.scrollIntoView({ block: 'end' }); }", spot)
        page.wait_for_timeout(350)
        b = box(page, '#maty-bubble')
        for s in sels:
            if over(b, box(page, s)):
                hits.append(f'{s} at {spot}')
    page.evaluate('window.scrollTo(0, 0)')
    page.wait_for_timeout(200)
    return say(not hits, what, ', '.join(hits))


def db(code):
    """One line of PHP on the local farm (php artisan tinker), for a state no click of a visitor makes. Only a local sqlite database."""
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    env = open(os.path.join(root, '.env'), encoding='utf-8').read()
    if not (re.search(r'^DB_CONNECTION=sqlite\s*$', env, re.M) and re.search(r'^APP_ENV=local\s*$', env, re.M) and re.match(r'https?://(127\.0\.0\.1|localhost)[:/]', BASE + '/')):
        sys.exit('this part changes the farm\'s settings: it runs only against a local sqlite database on 127.0.0.1')
    run = subprocess.run([args.php, 'artisan', 'tinker', '--execute', code], cwd=root, capture_output=True, text=True, encoding='utf-8', timeout=180,
                         env={**os.environ, 'GEMINI_API_KEY': '', 'TRIPO_API_KEY': '', 'ANTHROPIC_API_KEY': ''})
    return (run.stdout or '').strip()


def last_line(page):
    return page.evaluate("() => { const l = [...document.querySelectorAll('#maty-log .maty-line-m')].pop(); return l ? { text: l.querySelector('p').textContent, buttons: [...l.querySelectorAll('button')].map((b) => b.textContent.trim()), step: l.dataset.matyStep || null } : null; }")


def wait_line(page, test, ms=8000):
    end = time.time() + ms / 1000
    while time.time() < end:
        line = last_line(page)
        if line and test(line):
            return line
        page.wait_for_timeout(150)
    return last_line(page)


def i18n(page):
    return page.evaluate('() => window.MP_MATY.i18n')


def new_context(pw):
    browser = pw.chromium.launch()
    if args.device == 'iphone':
        ctx = browser.new_context(**pw.devices['iPhone 13'], locale={'cs': 'cs-CZ', 'en': 'en-GB', 'es': 'es-ES'}[args.lang])
    else:
        ctx = browser.new_context(viewport={'width': 1366, 'height': 800}, locale={'cs': 'cs-CZ', 'en': 'en-GB', 'es': 'es-ES'}[args.lang])
    return browser, ctx


def open_pet(page):
    page.goto(f'{BASE}{PREFIX}/tools/pet-figurine', wait_until='domcontentloaded')
    page.wait_for_function("() => document.getElementById('maty')?.dataset.ready === '1'", timeout=20000)
    page.evaluate('() => window.mpCalcReady')


def part_load(page):
    open_pet(page)
    say(bool(box(page, '#maty-bubble')), 'the bubble is on the page')
    say(page.locator('#maty-panel').is_hidden(), 'the panel is closed until it is opened')
    shot(page, 'loaded')


def part_a(page, ctx):
    posts = []          # what the page sent to /api/generate (field names), to see the ticket and the consent's origin
    play = {'refuse': None, 'answer': None}

    def on_generate(route):
        req = route.request
        body = req.post_data_buffer or b''
        posts.append({k: (k.encode() in body) for k in ['recheck', 'consent_via', 'consent_version']} | {'ticket': b'T1cketT1cketT1cketT1cketT1cket12' in body})
        if play['refuse']:
            answer, play['refuse'] = play['refuse'], None
            route.fulfill(status=422, content_type='application/json', body=json.dumps(answer))
        else:
            route.continue_()

    def on_message(route):
        if play['answer']:
            answer, play['answer'] = play['answer'], None
            route.fulfill(status=200, content_type='application/json', body=json.dumps(answer))
        else:
            route.continue_()

    page.route('**/api/generate', on_generate)
    page.route('**/api/maty/message', on_message)

    open_pet(page)
    t = i18n(page)
    say(bool(box(page, '#maty-bubble')), 'the bubble is on the page')
    say(page.locator('#maty-panel').is_hidden() and page.locator('#maty-teaser').is_hidden(), 'nothing of hers is open by itself')
    shot(page, 'start')
    clear_of(page, 'the bubble lies over neither the photo button nor the price (no photo yet)', ['#figure-drop-pick', '#figure-photo', '#figure-price', '#tool-go', '[data-action-bar] [data-bar-button]', '#figure-submit'])

    # the sentence beside the bubble: after 8 s without an action, once
    page.wait_for_timeout(8600)
    say(page.locator('#maty-teaser').is_visible() and page.locator('#maty-teaser').inner_text().strip() == t['teaser'], 'the sentence beside the bubble comes after 8 s without an action', page.locator('#maty-teaser').inner_text().strip())
    shot(page, 'teaser')
    say(not over(box(page, '#maty-teaser'), box(page, '#figure-drop-pick')), 'the sentence lies over no photo button')

    # the panel opens and closes
    page.click('#maty-bubble')
    say(page.locator('#maty-panel').is_visible() and page.locator('#maty-bubble').is_hidden(), 'the panel opens by a tap on the bubble')
    first = page.evaluate("() => [...document.querySelectorAll('#maty-log .maty-line-m p')].map((p) => p.textContent)")
    say(first[:1] == [t['hello']], 'the panel greets in one sentence', ' | '.join(first))
    say(page.locator('[data-maty-quick]').count() == 3 and page.locator('.maty-note').inner_text().strip() == t['ai_note'], 'three ready questions and the note that she is an AI')
    line = last_line(page)
    say(line and line['text'] == t['guide.photo'] and line['buttons'] == [t['act.pick_photo']], 'the guide starts with the photo and one button', json.dumps(line, ensure_ascii=False))
    shot(page, 'panel')
    page.click('#maty-close')
    say(page.locator('#maty-panel').is_hidden() and page.locator('#maty-bubble').is_visible(), 'the panel closes')
    page.click('#maty-bubble')

    # "Vybrat fotku" does what the page's own button does: the file chooser
    with page.expect_file_chooser(timeout=5000) as chooser:
        page.click('#maty-log [data-maty-act="pick_photo"]')
    chooser.value.set_files(args.photo)
    line = wait_line(page, lambda l: l['text'] == t['guide.create'])
    say(line and line['text'] == t['guide.create'] and line['buttons'] == [t['create']], 'with a photo the guide offers to make the figurine', json.dumps(line, ensure_ascii=False))
    say(page.evaluate("() => document.getElementById('figure-photo').files.length") == 1, 'the photo is in the page\'s own field')
    shot(page, 'photo')
    page.click('#maty-close')
    clear_of(page, 'the bubble lies over neither "Vytvořit" nor the price (photo chosen)', ['#figure-create', '#figure-submit', '#figure-price', '#tool-go', '[data-action-bar] [data-bar-button]', '#figure-drop-consent'])
    page.click('#maty-bubble')

    # "Vytvořit" without the consent: asked in the talk, with the wording of the page's own box; the tap ticks the real box
    play['refuse'] = {'error': 'photo_rejected', 'reason': 'no_animal', 'view': 'front', 'recheck': 'T1cketT1cketT1cketT1cketT1cket12', 'code': 'no_animal',
                      'title': page.evaluate("() => window.MP_REFUSALS.titles.photo"), 'message': page.evaluate("() => window.MP_REFUSALS.messages.no_animal")}
    page.click('#maty-log [data-maty-act="create"]')
    page.wait_for_selector('#maty-log [data-maty-consent="photo"]', timeout=5000)
    wording = page.evaluate("() => [...document.querySelectorAll('[data-consent=\"0\"]')].map((s) => s.textContent.trim()).find(Boolean)")
    said = page.locator('#maty-log [data-maty-consent="photo"]').inner_text().strip()
    say(said == wording, 'the consent\'s button carries the wording of the page\'s box', said)
    say(not page.evaluate("() => document.getElementById('figure-consent').checked"), 'the box is not ticked before the tap')
    say(page.locator('#maty-log [data-maty-block="consent"] a').get_attribute('href').endswith('/privacy'), 'the consent links to the whole text')
    shot(page, 'consent')
    page.click('#maty-log [data-maty-consent="photo"]')
    say(page.evaluate("() => document.getElementById('figure-consent').checked"), 'the tap ticks the page\'s own box')

    # the refused photo (played in the server's shape): the panel shows the sentence with both buttons
    line = wait_line(page, lambda l: l['step'] == 'refused', 15000)
    say(line and line['step'] == 'refused' and line['buttons'] == [t['act.pick_other'], t['act.recheck']], 'a refused photo: the sentence of the refusal with both buttons', json.dumps(line, ensure_ascii=False))
    say(page.locator('#maty-panel').is_visible(), 'the panel is open with the refusal')
    say(bool(posts) and posts[-1]['consent_via'] and posts[-1]['consent_version'], 'the request says the consent came from the talk, with the version of its wording', json.dumps(posts[-1] if posts else None))
    shot(page, 'refused')

    # …and it opens by itself when it was closed: the same refusal once more with the panel shut
    page.click('#maty-close')
    play['refuse'] = {'error': 'photo_rejected', 'reason': 'cropped', 'view': 'front', 'recheck': 'T1cketT1cketT1cketT1cketT1cket12', 'code': 'cropped',
                      'title': page.evaluate("() => window.MP_REFUSALS.titles.photo"), 'message': page.evaluate("() => window.MP_REFUSALS.messages.cropped")}
    page.evaluate("() => document.getElementById('figure-form').requestSubmit()")
    page.wait_for_selector('#maty-panel:not([hidden])', timeout=15000)
    line = wait_line(page, lambda l: l['step'] == 'refused' and len(l['buttons']) == 2)
    say(page.locator('#maty-panel').is_visible() and line and len(line['buttons']) == 2, 'a refused photo opens the closed panel by itself', json.dumps(line, ensure_ascii=False))
    shot(page, 'refused-opened')

    # the second look: the same photo goes again with the ticket (then the real local server takes it: its check lets it pass)
    before = len(posts)
    page.click('#maty-log [data-maty-act="recheck_photo"]')
    end = time.time() + 10
    while len(posts) == before and time.time() < end:
        page.wait_for_timeout(200)
    say(len(posts) > before and posts[-1]['recheck'] and posts[-1]['ticket'], 'the second look sends the photo again with the ticket', json.dumps(posts[-1] if posts else None))
    line = wait_line(page, lambda l: l['step'] == 'wait', 20000)
    say(line and line['step'] == 'wait' and line['buttons'] == [], 'while the figurine is made: one sentence, no button', json.dumps(line, ensure_ascii=False))
    shot(page, 'waiting')

    # the figurine (the local fake generator): "here it is" with the two buttons, then the price and the order
    line = wait_line(page, lambda l: l['step'] in ('ready', 'price', 'failed'), args.model_wait * 1000)
    made = bool(line and line['step'] in ('ready', 'price'))
    say(made, 'the figurine came and the guide says so', json.dumps(line, ensure_ascii=False))
    shot(page, 'ready')
    if made:
        say(line['step'] != 'ready' or line['buttons'] == [t['act.name'], t['act.size']], '"here it is" offers the name and the size')
        # a button of the model's answer (played in the server's shape): `set` really moves the slider and the price
        size_before = page.evaluate("() => document.getElementById('figure-size').value")
        price_before = page.evaluate("() => document.querySelector('#figure-price [data-price-text]')?.textContent.trim() ?? ''")
        target = 200 if size_before != '200' else 150
        play['answer'] = {'talk': None, 'say': 'Zkuste větší.', 'fixed': False, 'closed': False, 'left': 19,
                          'actions': [{'type': 'set', 'label': f'Velikost {target // 10} cm', 'params': {'size_mm': target}}]}
        page.fill('#maty-input', 'Chci ji větší')
        page.press('#maty-input', 'Enter')
        page.wait_for_selector('#maty-log [data-maty-act="set"]', timeout=8000)
        shot(page, 'answer')
        page.click('#maty-log [data-maty-act="set"]')
        page.wait_for_timeout(800)
        size_after = page.evaluate("() => document.getElementById('figure-size').value")
        price_after = page.evaluate("() => document.querySelector('#figure-price [data-price-text]')?.textContent.trim() ?? ''")
        say(size_after == str(target), 'the `set` button moves the page\'s slider', f'{size_before} → {size_after}')
        say(price_before == '' or price_after != price_before, 'the price follows the new size', f'{price_before} → {price_after}')
        line = wait_line(page, lambda l: l['step'] == 'price', 20000)
        say(line and line['step'] == 'price' and line['buttons'] == [t['act.order']], 'then the sentence with the price and "Objednat"', json.dumps(line, ensure_ascii=False))
        shot(page, 'price')
        page.click('#maty-close')
        clear_of(page, 'the bubble lies over neither the price nor the order button (figurine ready)', ['#figure-price', '#tool-go', '[data-action-bar] [data-bar-button]', '#figure-submit', '#tool-download'])
        page.click('#maty-bubble')

    # a real message to the local server (the fake assistant): "Maty píše…" and then an answer or the fixed sentence, never an empty panel
    page.fill('#maty-input', 'Kdy to přijde?')
    page.press('#maty-input', 'Enter')
    typing = page.locator('.maty-typing').count()
    line = wait_line(page, lambda l: l['step'] is None and l['text'] not in ('', 'Zkuste větší.', t['done.set']), 15000)
    say(typing == 1 and bool(line and line['text']), 'a message shows "Maty píše…" and ends with a sentence', json.dumps(line, ensure_ascii=False))

    # a question left for Matplace
    page.fill('#maty-input', 'Děláte i sošku koně?')
    play['answer'] = {'talk': None, 'say': 'To bohužel nevím.', 'fixed': False, 'closed': False, 'left': 18, 'actions': [{'type': 'leave_question', 'label': t['act.question'], 'params': {}}]}
    page.press('#maty-input', 'Enter')
    page.click('#maty-log [data-maty-act="leave_question"]')
    page.wait_for_selector('#maty-q-email', timeout=5000)
    mail = f'walk-{int(time.time())}@example.com'
    page.fill('#maty-q-email', mail)
    shot(page, 'question')
    page.click('#maty-log form[data-maty-block="question"] button[type="submit"]')
    line = wait_line(page, lambda l: mail in l['text'], 15000)
    say(bool(line and mail in line['text']), 'the question is taken and the answer is promised to the e-mail', json.dumps(line, ensure_ascii=False))
    shot(page, 'question-sent')

    if args.admin:
        email, password = args.admin.split(':', 1)
        admin = ctx.new_page()
        admin.goto(f'{BASE}/login', wait_until='domcontentloaded')
        admin.fill('input[name="email"]', email)
        admin.fill('input[name="password"]', password)
        admin.press('input[name="password"]', 'Enter')
        admin.wait_for_load_state('domcontentloaded')
        admin.goto(f'{BASE}/admin/intake', wait_until='domcontentloaded')
        html = admin.content()
        say('Děláte i sošku koně?' in html or mail in html, 'the question shows in /admin/intake', admin.url)
        admin.screenshot(path=os.path.join(args.out, f'{NAME}-admin-intake.png'))
        admin.close()
    return made


with sync_playwright() as pw:
    browser, ctx = new_context(pw)
    page = ctx.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    try:
        if args.part == 'load':
            part_load(page)
        elif args.part == 'a':
            part_a(page, ctx)
        elif args.part in ('states', 'slice', 'admin'):
            sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
            import maty_walk_more as more
            if args.part == 'states':
                more.part_states(page, browser, pw, args, say, shot, wait_line, open_pet, BASE, db)
            elif args.part == 'slice':
                more.part_slice(page, args, say, shot, wait_line, open_pet)
            else:
                more.part_admin(browser, pw, args, say, BASE, db)
        else:
            sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))   # python -I leaves the script's folder out
            from maty_walk_order import part_b   # scripts/maty_walk_order.py (part B of the brief)
            part_b(page, ctx, args, say, shot, box, over, last_line, wait_line, open_pet, BASE, PREFIX)
    except Exception as e:  # a step that never came: said, with a picture of where the page stood
        say(False, f'the walk stopped: {type(e).__name__}: {str(e).splitlines()[0][:200]}')
        try:
            shot(page, 'stopped')
        except Exception:
            pass
    say(not errors, 'no script error on the page', ' | '.join(errors[:3]))
    browser.close()

print(f'{NAME}: {"all as described" if not bad else str(len(bad)) + " NO"}')
sys.exit(1 if bad else 0)
