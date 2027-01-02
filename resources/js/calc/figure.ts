/**
 * Figure / bust from a photo, and a pet figurine, as a module of the tool page: consent, upload, progress, then the
 * model on the stage (viewer, size, rough price) and one click on to the calculator, where the base of a bust can still
 * be changed. A running or finished generation has an address (?generation=<token>): the page opened by it shows the
 * same choices and the model, so the visitor may leave while the model is being made.
 *
 * What only a pet figurine has (its page gives the elements, this script skips what is not there): the thinnest place
 * of the figure with a warning under 2.5 mm, and another base under the same figure without a new generation.
 * While a model is being made the viewer shows the logo of dots (particles.ts) with the phase and the percent.
 */
import { submitLook, submitState, type SubmitState } from './figure_submit';
import { focusCalm, isInView } from '../site/sticky';
import type { Stage } from './tool_page';
import { FileInfo } from './api';
import { productPrice } from './product_price';
import { startParticles, viewerBox, type Particles } from './particles';
import { shrinkPhoto, overLimit } from './photo';
import { bindCutControls, type CutControls } from './cut_controls';
import { exitStage, exitDone, exitBusy } from './exit_survey';
import { bindLook } from './look_controls';
import { bindPrintLook } from './print_look';
import { refusalOf, failureCode, showRefusal, clearRefusals, type Refusal } from './refusal';

interface FigureCfg { generate: string; show: string; home: string; files?: string; maxMb: number; register: string | null; i18n: Record<string, string> }
interface Generation { token: string; status: string; progress: number; error?: string | null; file: FileInfo | null; target_mm?: number | null; preview_glb_url?: string | null; preview_turns?: number; options?: Record<string, string | number> | null }

export function bootFigure(stage: Stage): void {
    const form = document.getElementById('figure-form') as HTMLFormElement | null;
    const cfg = (window as unknown as { MP_FIGURE?: FigureCfg }).MP_FIGURE;
    if (!form || !cfg) return;
    const t = (k: string, r: Record<string, string | number> = {}) => Object.entries(r).reduce((s, [a, b]) => s.replace(`:${a}`, String(b)), cfg.i18n[k] ?? k);
    // a text only some pages bring (the pet's own words); the other is what every page has
    const say = (k: string, other: string, r: Record<string, string | number> = {}) => t(cfg.i18n[k] ? k : other, r);
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const photo = $('figure-photo') as HTMLInputElement;
    const size = $('figure-size') as HTMLInputElement;
    const sizeRange = { min: Number(size.min), max: Number(size.max), step: Number(size.step) };
    const msg = $('figure-msg');
    const bar = $('figure-bar');
    const btn = $('figure-submit') as HTMLButtonElement;
    const viewsMsg = $('figure-views-msg');
    let made: FileInfo | null = null;                  // the figure on the stage, once there is one
    // How far the visitor got before the server hears of them (POST /api/step, our own statistics: nothing about the
    // photo or the person goes). Each step once a page; `waiting` holds when a model began to be made, so a visitor
    // who leaves meanwhile is seen, with the time they stayed.
    const told = new Set<string>();
    let waiting = 0;
    // …and what the page itself hears of it (the document event `mp:figure`): Maty's guide follows the steps by it (site/maty_pet.ts)
    const tell = (name: string, more: Record<string, unknown> = {}): void => { document.dispatchEvent(new CustomEvent('mp:figure', { detail: { step: name, ...more } })); };
    const step = (name: string, ms?: number, what?: string): void => {
        exitStage(name);
        tell(name);
        if (told.has(name) || (navigator as Navigator & { webdriver?: boolean }).webdriver) return;
        told.add(name);
        const body = new URLSearchParams({ tool: form.dataset.kind || 'figure', step: name });
        if (ms !== undefined) body.set('ms', String(Math.max(0, Math.round(ms))));
        if (what && /^[a-z][a-z0-9_-]{0,31}$/.test(what)) body.set('what', what);
        try { if (navigator.sendBeacon?.('/api/step', body)) return; } catch { /* fall through to fetch */ }
        void fetch('/api/step', { method: 'POST', body, keepalive: true, credentials: 'same-origin' }).catch(() => undefined);
    };
    // after the model: when it was shown, and whether the visitor went on to the order (then leaving is no loss)
    let shownAt = 0;
    let ordered = false;
    const left = (): void => {
        if (waiting) step('wait_left', Date.now() - waiting);
        else if (shownAt && !ordered) step('model_left', Date.now() - shownAt);
    };
    window.addEventListener('pagehide', left);
    // a phone seldom fires pagehide (the browser is put away, the tab dies later): the page going out of sight counts too
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') left(); });
    // "seen" steps: an element at least half in the window while its condition holds (the photo is chosen, the model is made)
    const ratios = new Map<Element, number>();
    const watches: { el: Element; name: string; when: () => boolean }[] = [];
    const lookAgain = (): void => watches.forEach((w) => { if ((ratios.get(w.el) ?? 0) >= 0.5 && w.when()) step(w.name); });
    const eyes = 'IntersectionObserver' in window ? new IntersectionObserver((entries) => { entries.forEach((e) => ratios.set(e.target, e.intersectionRatio)); lookAgain(); }, { threshold: [0, 0.5, 1] }) : null;
    const watch = (el: Element | null | undefined, name: string, when: () => boolean): void => { if (!el || !eyes) return; watches.push({ el, name, when }); eyes.observe(el); };
    const scrolled = (): void => {
        if (window.scrollY + window.innerHeight < document.documentElement.scrollHeight / 2) return;
        step('scroll');
        window.removeEventListener('scroll', scrolled);
    };
    window.addEventListener('scroll', scrolled, { passive: true });
    let madeWith: Record<string, string> | null = null; // the choices it was made with (and the photos): what "changed" is measured against
    // the choices as they were sent (a new model, a new base): what the coming model is made of. A visitor who changes a
    // name or a style while the model is being made (Roman, 28 Nov 2026) gets the model of what was sent, and the page
    // then offers the change ("Použít změny" / "Přegenerovat"); taking the panel as it is when the model came made
    // those changes look applied while they were not
    let sentWith: Record<string, string> | null = null;
    let busy = false;                                    // a model or a base on its way: nothing to offer until it is here

    // what the model on the stage was made with, to tell when the panel no longer says the same (Roman, 15 Nov 2026): every
    // field of the form but the consent, and the photos by name, size and date. After a change the card offers the way to
    // the figure that matches the panel: the free change of the base for a pet (what only the base, the name, its side
    // or the dedication differs in) and of a bust or a figure, a new generation for everything else. The size is no
    // reason for either: the model on the stage is shown and ordered in the size of the slider (resized below).
    const snapshot = (): Record<string, string> => {
        const o: Record<string, string> = {};
        new FormData(form).forEach((v, k) => {
            if (typeof v === 'string') { if (k !== 'consent') o[k] = v; } else o[`file:${k}`] = v.size ? `${v.name}|${v.size}|${v.lastModified}` : '';
        });
        return o;
    };
    const BASE_KEYS = ['pedestal', 'pedestal_name', 'pedestal_dedication', 'name_side', 'pedestal_h'];
    // the panel's own button and its line say the same as the card (Roman, 1 Dec 2026, figure_submit.ts)
    let panel: SubmitState = 'first';
    let doneText = '';                                   // what the line said when the model came
    const rebaseNow = (): void => { step('again'); document.getElementById('figure-rebase')?.click(); };
    const panelSays = (state: SubmitState): void => {
        const turned = state !== panel;
        panel = state;
        const look = submitLook(state);
        const words = btn.lastChild;
        if (turned && state === 'base') offer(false);
        btn.dataset.words ??= words?.textContent ?? '';
        btn.dataset.own ??= btn.dataset.words;
        btn.dataset.words = look.label ? t(look.label) : btn.dataset.own;
        if (words && !offered) words.textContent = btn.dataset.words;
        // no submit while only the base differs: Enter in the name must not make a new model either
        btn.type = look.generates ? 'submit' : 'button';
        btn.classList.toggle('btn-ink', !look.quiet); btn.classList.toggle('btn-quiet', look.quiet);
        const spark = btn.querySelector('svg'); if (spark) spark.style.display = look.generates ? '' : 'none';   // the icon's own class wins over .hidden
        // the line keeps an error that was said about this very change; a turn of the state is what it has to follow
        if (turned || msg.textContent === '') msg.textContent = look.note ? t(look.note) : doneText;
        // the quiet button below would be the same one again
        [$('figure-rebase'), $('figure-rebase')?.nextElementSibling].forEach((el) => el?.classList.toggle('hidden', state === 'base'));
    };
    btn.addEventListener('click', (e) => { if (panel === 'base') { e.preventDefault(); rebaseNow(); } });
    const stale = (): void => {
        if (busy || !madeWith || !cfg.i18n['figure.again']) { stage.secondary(null); return; }
        const now = snapshot();
        let base = false; let other = false;
        for (const k of new Set([...Object.keys(now), ...Object.keys(madeWith)])) {
            if (k === 'target_mm' || (now[k] ?? '') === (madeWith[k] ?? '')) continue;
            if (cfg.files && BASE_KEYS.includes(k)) base = true; else other = true;
        }
        panelSays(submitState(true, base, other));
        if (!base && !other) { stage.secondary(null); return; }
        stage.secondary(other
            ? { label: t('figure.again'), why: t('figure.again.why'), run: () => { step('again'); form.requestSubmit(); } }
            : { label: t('figure.again.rebase'), why: t('figure.again.rebase.why'), run: rebaseNow });
    };
    form.addEventListener('change', stale);
    form.addEventListener('input', stale);
    form.addEventListener('figure:filled', stale);

    // The fixed price of a statue of the size on the slider (StatuePrice tiers, in the visitor's currency; the server leaves
    // the element out when the farm is not offered or the prices are off). The tier is the first whose limit holds the size.
    const priceBox = document.getElementById('figure-price');
    const product = document.getElementById('product-price');
    const quantity = document.getElementById('param-qty') as HTMLInputElement | null;
    const goWord = stage.el('tool-go-label').textContent ?? '';      // the button's own word ("Pokračovat"), for a size no tier prices
    const priced = (): void => {
        if (product) {
            const whole = made ? !made.product_prices && form.dataset.kind !== 'pet' && !made.generation?.pet
                : form.querySelector<HTMLInputElement>('[name=kind]:checked')?.value === 'figure';
            product.hidden = !!whole;
            if (priceBox) priceBox.hidden = !whole;
            if (!whole) {
                const prices = made?.product_prices?.[Number(size.value)] ?? [];
                if (quantity && prices.length) {
                    quantity.max = String(prices.length);
                    if (Number(quantity.value) > prices.length) quantity.value = quantity.max;
                }
                const smaller = form.dataset.kind === 'pet' && Number(size.min) <= 150 && Number(size.value) > 150 && stage.quantity() === 1
                    ? made?.product_prices?.[150]?.[0] : undefined;
                const price = productPrice(prices, stage.quantity(), [2, 3, 5, 10], smaller ? {
                    mm: 150, total: smaller, select: (mm) => {
                        size.value = String(mm);
                        size.dispatchEvent(new Event('input', { bubbles: true }));
                        size.dispatchEvent(new Event('change', { bubbles: true }));
                        size.focus({ preventScroll: true });
                    },
                } : undefined);
                if (stage.cfg.order) stage.go({ label: price ? product.dataset.buy!.replace(':price', price) : goWord });
                return;
            }
        }
        if (!priceBox) return;
        const tiers = JSON.parse(priceBox.dataset.tiers ?? '[]') as [number, string][];
        if (!tiers.length) return;
        const mm = Number(size.value);
        const hit = tiers.find(([upTo]) => mm <= upTo + 1e-6);
        const text = hit ? hit[1] : (priceBox.dataset.over ?? tiers[tiers.length - 1][1]);
        const out = priceBox.querySelector('[data-price-text]');
        if (out) out.textContent = (priceBox.dataset.label ?? ':price').replace(':price', text);
        // the button into the order names the price it leads to, as on every tool with a known price ("Objednat za 690 Kč")
        const buy = priceBox.dataset.buy;
        if (buy && stage.cfg.order) stage.go({ label: hit ? buy.replace(':price', hit[1]) : goWord });
    };
    const sized = (): void => { $('figure-size-val').textContent = `${size.value} mm`; priced(); resized(); };
    priced();      // the button names the price of the size the page opens with
    quantity?.addEventListener('input', priced);
    form.querySelectorAll('[name=kind]').forEach(r => r.addEventListener('change', priced));
    // After the model is made the slider still means what it says (Roman, 15 Nov 2026: a new size asked for a paid new
    // generation, while the note beside it said the size can be changed later): the model on the stage is shown in
    // that size, the status line and the badge say it, and the order is made with it (ToolPage.orderScale). The file
    // that is downloaded stays as it was made.
    const resized = (): void => {
        const b = made?.bbox;
        if (!b) return;
        const longest = Math.max(b.x, b.y, b.z) || 1;
        const k = Math.min(4, Math.max(0.25, Number(size.value) / longest));
        stage.viewer.setScale(k);
        stage.orderScale(k);
        const shown = { x: b.x * k, y: b.y * k, z: b.z * k };
        stage.status({ bbox: shown, pieces: (made?.parts ?? []).length || 1 });
        sizeOf({ ...made!, bbox: shown });
    };
    size.oninput = sized;
    // the facets slider and the height of the base (look_controls.ts): the page brings the elements, or none of them
    const look = bindLook(form, form.dataset.kind === 'pet');
    // the photo's colours or the print's under the preview, and the colour dots (a dot's colour is told once a page, the first one)
    const printLook = bindPrintLook(stage, (name, what) => step(name, undefined, what));

    // every photo (front and the optional sides) can be picked, replaced and taken away again
    const inputs = Array.from(form.querySelectorAll<HTMLInputElement>('input[data-view]'));
    const part = <T extends HTMLElement>(attr: string, view: string) => form.querySelector(`[${attr}="${view}"]`) as T | null;
    const show = (input: HTMLInputElement) => {
        const view = input.dataset.view ?? '';
        const f = input.files?.[0];
        const img = part<HTMLImageElement>('data-view-preview', view);
        if (img) {
            if (img.src.startsWith('blob:')) URL.revokeObjectURL(img.src);
            if (f) img.src = URL.createObjectURL(f); else img.removeAttribute('src');
            img.classList.toggle('hidden', !f);
        }
        part('data-view-remove', view)?.classList.toggle('hidden', !f);
        dropped();
        stale();
    };
    // the photos picked in the empty viewer (tools/_figure_drop.blade.php): the same inputs, small pictures of them there,
    // each with a cross that takes it away again (as the cross in the panel does), and the model made from there
    const drop = document.getElementById('figure-drop');
    const create = document.getElementById('figure-create') as HTMLButtonElement | null;
    const dropMsg = document.getElementById('figure-drop-msg');
    const sayInDrop = (text: string): void => { if (!dropMsg) return; dropMsg.textContent = text; dropMsg.classList.toggle('hidden', text === ''); };
    const dropped = (): void => {
        const thumbs = document.getElementById('figure-drop-thumbs');
        if (!drop || !thumbs) return;
        const chosen = inputs.filter((i) => i.files?.length);
        const front = Boolean(photo.files?.length);
        thumbs.innerHTML = '';
        inputs.forEach((i) => {
            const view = i.dataset.view ?? '';
            const src = i.files?.length ? part<HTMLImageElement>('data-view-preview', view)?.getAttribute('src') : null;
            if (!src) {
                // a side still free: its own place to tap, once the front photo is there
                if (!front || view === 'front') return;
                const add = document.createElement('button');
                add.type = 'button'; add.dataset.dropAdd = view;
                add.className = 'flex flex-col items-center gap-0.5 text-xs font-medium text-ink';
                add.innerHTML = '<span class="flex h-14 w-14 items-center justify-center rounded-lg border-2 border-dashed border-slate-400 bg-white text-muted hover:border-ink hover:text-ink"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></span>';
                add.append(t(`figure.view.${view}`));
                add.addEventListener('click', () => i.click());
                thumbs.appendChild(add);
                return;
            }
            const box = document.createElement('span');
            box.className = 'relative flex flex-col items-center gap-0.5 text-xs text-muted';
            const img = document.createElement('img');
            img.src = src; img.alt = ''; img.className = 'h-14 w-14 rounded-lg object-cover';
            const x = document.createElement('button');
            x.type = 'button'; x.dataset.dropRemove = view;
            x.className = 'absolute -right-2 -top-2 inline-flex h-7 w-7 items-center justify-center rounded-full border border-line bg-card text-ink shadow-sm hover:border-ink';
            x.setAttribute('aria-label', `${t('figure.remove')}: ${t(`figure.view.${view}`)}`); x.title = t('figure.remove');
            x.innerHTML = '<svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#i-x"/></svg>';
            img.addEventListener('load', () => step('thumb'));
            x.addEventListener('click', (e) => { e.stopPropagation(); step('photo_off'); clear(view); mark(view, false); calm(); msg.textContent = ''; sayInDrop(''); });
            box.append(img, x, t(`figure.view.${view}`));
            thumbs.appendChild(box);
        });
        thumbs.classList.toggle('hidden', chosen.length === 0); thumbs.classList.toggle('flex', chosen.length > 0);
        // without the front photo it asks for one again, and there is nothing to make yet; with it the "add photos"
        // button gives way to the sentence about more photos and the places of the free sides
        document.getElementById('figure-drop-start')?.classList.toggle('hidden', front);
        document.getElementById('figure-drop-more')?.classList.toggle('hidden', !front || chosen.length === inputs.length);
        if (create) create.disabled = !front;
        // the consent, the limit and the button only once there is a photo to make the model from
        const go = document.getElementById('figure-drop-go');
        go?.classList.toggle('hidden', !front); go?.classList.toggle('flex', front);
    };
    // a tap asks for the front first, then for the sides still free; a drop fills them in the same order
    const free = (): HTMLInputElement => inputs.find((i) => !i.files?.length) ?? inputs[0];
    const put = (input: HTMLInputElement, f: File): void => {
        const dt = new DataTransfer(); dt.items.add(f); input.files = dt.files;
        input.dispatchEvent(new Event('change'));
    };
    // "Create" pressed without the consent (15 visitors in three days of November 2026, 4 of them left the page): the
    // box is asked for once, and both buttons turn into "I agree, create", so the next press ticks it and goes on.
    // Ticking the box by hand gives the buttons their own words back. The second press counts only after a moment:
    // a double tap is not a consent.
    const mine = $('figure-consent') as HTMLInputElement;
    const theirs = document.getElementById('figure-drop-consent') as HTMLInputElement | null;
    let offered = 0;
    const offer = (on: boolean): void => {
        offered = on ? Date.now() : 0;
        [create, btn].forEach((b) => {
            const words = b?.lastChild;
            if (!b || !words) return;
            b.dataset.words ??= words.textContent ?? '';
            words.textContent = on ? t('figure.agree_create') : b.dataset.words;
        });
    };
    // while the model is made the grey button says so (Roman, 29 Nov 2026: "Vytvořit model" in grey looked broken)
    const busyWords = (on: boolean): void => {
        [create, btn].forEach((b) => {
            const words = b?.lastChild;
            if (!b || !words) return;
            b.dataset.words ??= words.textContent ?? '';
            words.textContent = on ? t('figure.generating.button') : (offered ? t('figure.agree_create') : b.dataset.words);
            b.setAttribute('aria-busy', on ? 'true' : 'false');
        });
    };
    const agreed = (ask: (text: string) => void): boolean => {
        if (mine.checked) return true;
        if (offered && Date.now() - offered > 600) {
            mine.checked = true;
            if (theirs) theirs.checked = true;
            offer(false);
            return true;
        }
        if (!offered) { step('no_consent'); offer(true); }
        ask(t('figure.need_consent'));
        return false;
    };
    [mine, theirs].forEach((box) => box?.addEventListener('change', () => { if (offered) offer(false); }));

    // The consent stays where it was given (Roman, 24 Nov 2026: it was asked again after every model and every new base).
    //  - a signed-in customer who gave it before sees "given on … · change" instead of the box (server-rendered rows, users.photo_consent_at);
    //    "change" withdraws it on the account and shows the box, empty
    //  - anybody else: the box is never ticked for him, but once he ticks it, it stays ticked for the rest of the visit in this tab
    //    (sessionStorage; a person's photo is a consent of its own, kept apart)
    const consentRows = [...document.querySelectorAll<HTMLElement>('[data-consent-row]')];
    const consentLabels = [...document.querySelectorAll<HTMLElement>('[data-consent-label]')];
    const withPerson = (): boolean => form.querySelector<HTMLInputElement>('input[name="with_person"]:checked')?.value === '1';
    const consentKey = (): string => `mp_photo_consent_${form.dataset.kind ?? 'figure'}${withPerson() ? '_person' : ''}`;
    let revealed = false;
    const tick = (on: boolean): void => { mine.checked = on; if (theirs) theirs.checked = on; };
    const syncConsent = (): void => {
        if (consentRows.length) {
            const given = !revealed && !withPerson();
            consentRows.forEach((r) => r.classList.toggle('hidden', !given));
            consentLabels.forEach((l) => l.classList.toggle('hidden', given));
            if (given) tick(true);
            return;
        }
        try { if (sessionStorage.getItem(consentKey()) === '1') tick(true); } catch { /* private mode: the box simply starts empty */ }
    };
    [mine, theirs].forEach((box) => box?.addEventListener('change', () => {
        try { sessionStorage.setItem(consentKey(), box.checked ? '1' : '0'); } catch { /* nothing to keep it in */ }
    }));
    form.querySelectorAll('input[name="with_person"]').forEach((r) => r.addEventListener('change', () => setTimeout(syncConsent, 0)));
    form.addEventListener('figure:filled', () => setTimeout(syncConsent, 0));
    document.querySelectorAll<HTMLElement>('[data-consent-change]').forEach((b) => b.addEventListener('click', () => {
        revealed = true;
        tick(false);
        syncConsent();
        focusCalm(consentLabels.find((l) => !l.classList.contains('hidden'))?.querySelector('input') ?? null);
        const url = consentRows[0]?.dataset.url;
        if (url) void fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => undefined);
    }));
    syncConsent();
    // Two ways to a photo (Roman, 29 Nov 2026): "upload" opens the picker, "take a photo" (a phone or tablet only; the same
    // test as imgwindow.ts) opens the camera at once. A shot goes into the same inputs as a picked file, so the checks, the
    // shrinking and the steps are those of the picker; a computer shows no camera, only the button and the drop.
    const touch = (navigator.maxTouchPoints ?? 0) > 0 || window.matchMedia('(pointer: coarse)').matches;
    document.querySelectorAll<HTMLElement>('[data-touch-only]').forEach((el) => el.classList.toggle('hidden', !touch));
    document.querySelectorAll<HTMLElement>('[data-desktop-only]').forEach((el) => el.classList.toggle('hidden', touch));
    ['figure-shot', 'figure-drop-shot'].forEach((id) => {
        const shot = document.getElementById(id) as HTMLInputElement | null;
        if (!shot) return;
        shot.addEventListener('click', () => step('pick'));
        shot.addEventListener('change', () => { const f = shot.files?.[0]; shot.value = ''; if (f) put(free(), f); });
    });
    if (drop) {
        document.getElementById('figure-drop-pick')?.addEventListener('click', () => free().click());
        const area = document.getElementById('tool-empty') ?? drop;
        area.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('border-ink'); });
        area.addEventListener('dragleave', () => drop.classList.remove('border-ink'));
        area.addEventListener('drop', (e) => {
            e.preventDefault(); drop.classList.remove('border-ink');
            [...(e.dataTransfer?.files ?? [])].filter((f) => f.type.startsWith('image/')).slice(0, inputs.length).forEach((f) => put(free(), f));
        });
        // the consent there is the panel's one, mirrored both ways (only the panel's travels with the form)
        if (theirs) {
            theirs.checked = mine.checked;
            theirs.addEventListener('change', () => { mine.checked = theirs.checked; if (theirs.checked) sayInDrop(''); });
            mine.addEventListener('change', () => { theirs.checked = mine.checked; });
        }
        // what to change on the photo, there too (Roman, 28 Nov 2026): only the panel's field travels with the form
        const wish = form.querySelector<HTMLTextAreaElement>('textarea[name="wish"]');
        const dropWish = document.getElementById('figure-drop-wish') as HTMLTextAreaElement | null;
        if (wish && dropWish) {
            dropWish.placeholder = wish.placeholder;
            if (wish.maxLength > 0) dropWish.maxLength = wish.maxLength;
            const fromPanel = (): void => { dropWish.value = wish.value; };
            fromPanel();
            dropWish.addEventListener('input', () => { wish.value = dropWish.value; });
            wish.addEventListener('input', fromPanel);
            form.addEventListener('figure:filled', () => setTimeout(fromPanel, 0));
        } else {
            dropWish?.closest('label')?.remove();
        }
        // the name on the base, there too (the pet since 14 Nov 2026, the bust: Roman, 29 Nov 2026): the dialog's field is
        // the panel's field, kept in step both ways; the panel's is the one sent, and the page's own script may answer a
        // typed name with a base that carries it (it listens to the panel's input)
        const nameField = form.querySelector<HTMLInputElement>('input[name="pedestal_name"]');
        const dropName = document.getElementById('figure-drop-name') as HTMLInputElement | null;
        if (nameField && dropName) {
            const nameFromPanel = (): void => { if (dropName.value !== nameField.value) dropName.value = nameField.value; };
            nameFromPanel();
            dropName.addEventListener('input', () => {
                if (nameField.value === dropName.value) return;
                nameField.value = dropName.value;
                nameField.dispatchEvent(new Event('input', { bubbles: true })); nameField.dispatchEvent(new Event('change', { bubbles: true }));
            });
            nameField.addEventListener('input', nameFromPanel);
            form.addEventListener('figure:filled', () => setTimeout(nameFromPanel, 0));
        } else {
            dropName?.closest('label')?.remove();
        }
        // "Create" there: the same submit as the button in the panel; a missing consent is said right there
        create?.addEventListener('click', () => {
            if (!photo.files?.length) { free().click(); return; }
            if (!agreed((text) => { sayInDrop(text); focusCalm(theirs); })) return;
            sayInDrop('');
            form.requestSubmit();
        });
    }
    const mark = (view: string, bad: boolean) => {
        const box = part('data-view-box', view);
        box?.classList.toggle('border-red-600', bad);
        box?.classList.toggle('bg-red-50', bad);
    };
    const clear = (view: string) => {
        const input = inputs.find((i) => i.dataset.view === view);
        if (!input) return;
        input.value = '';
        show(input);
    };
    const calm = () => { viewsMsg.textContent = ''; viewsMsg.classList.add('hidden'); };
    inputs.forEach((input) => {
        const view = input.dataset.view ?? '';
        input.onchange = () => { mark(view, false); calm(); clearRefusals(); msg.textContent = ''; show(input); if (input.files?.length) step('photo'); lookAgain(); };
        input.addEventListener('click', () => step('pick'));
        const remove = part<HTMLButtonElement>('data-view-remove', view);
        if (remove) remove.onclick = () => { step('photo_off'); clear(view); mark(view, false); calm(); msg.textContent = ''; };
    });
    // The browser may keep the chosen files over a reload or a step back (photos taken straight by the camera
    // exist nowhere else). What the form would send must be on the screen, with its remove button.
    const sync = () => inputs.forEach(show);
    sync();
    window.addEventListener('pageshow', sync);
    window.addEventListener('load', sync);

    // the logo of dots over the viewer while the model is on its way; it scatters on an error, fades when the model comes
    let dots: Particles | null = null;
    // a phone: the bar with the way on comes with the first model, not over an empty form (Roman, 19 Nov 2026)
    const goBar = document.querySelector<HTMLElement>('[data-action-bar][data-for="tool-go"]');
    if (goBar) goBar.hidden = true;
    let moved = false;
    const idle = (text: string): void => {
        waiting = 0;
        exitBusy(false);
        busy = false; sentWith = null;
        msg.textContent = text; btn.disabled = false; busyWords(false); $('figure-progress').classList.add('hidden'); bar.style.width = '0';
        void dots?.fail(); dots = null;
        // what went wrong is said where the visitor is (Roman, iPhone, 29 Nov 2026: a refused photo looked like a crash, the
        // reason was only in the form below the viewer, off the screen): in the photo dialog when that is back on the
        // viewer, else the page comes to the form's line when it is not in view
        sayInDrop(text);
        const inDrop = !!drop && drop.offsetParent !== null && text !== '';
        if (!inDrop && text !== '' && (moved || !isInView(msg))) msg.scrollIntoView({ behavior: 'smooth', block: 'center' });
        moved = false;
        stale();
    };
    // A model that was not started (refusal.ts; the owner's phone, 5 Dec 2026: the small red line at the bottom of the photo
    // dialog was missed): one lasting box with why and what next, on top of the photo dialog when that is back on the viewer
    // and above the panel's button, brought into view. The photo, the wish and the choices stay for another try.
    const refuse = (r: Refusal): HTMLElement => {
        idle('');
        tell('refusal', { code: r.code });
        clearRefusals();
        // no model on the stage yet: the photo dialog comes back to the viewer once the dots have gone, and the box is its first line
        const inDrop = !!drop && made === null;
        const inPanel = showRefusal(msg, 'before', r, !inDrop);
        if (!inDrop) return inPanel;
        drop!.scrollTop = 0;
        return showRefusal(drop!, 'prepend', r);
    };
    const working = (text: string): void => {
        clearRefusals();
        busy = true;
        stage.secondary(null);
        busyWords(true);
        btn.disabled = true; $('figure-progress').classList.remove('hidden'); msg.textContent = text;
        const box = viewerBox();
        if (box && !dots) {
            dots = startParticles(box);
            // the work shows in the viewer, which a phone has scrolled away above the form: the page goes to it once
            const r = box.getBoundingClientRect();
            if (r.top < 0 || r.bottom > window.innerHeight) { box.scrollIntoView({ behavior: 'smooth', block: 'center' }); moved = true; }
        }
        dots?.say(text, 0);
    };
    const fetchGeneration = async (token: string): Promise<Generation | null> => {
        const res = await fetch(`${cfg.show}/${token}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return res.ok ? (await res.json()).generation as Generation : null;
    };

    /** A pet figurine says how thin its thinnest leg or tail is: a warning in the step of the style, or a calm line. */
    const measured = (file: FileInfo): void => {
        if (form.dataset.kind !== 'pet') return;
        const pet = file.generation?.pet ?? null;
        const calmLine = document.getElementById('figure-thin-ok');
        const thin = pet?.thinnest_mm ?? null;
        // a figure held to a larger size says so under the slider (figure-min-size): the advice to choose a larger one is not repeated
        const risky = pet !== null && thin !== null && thin < pet.safe_mm && !file.min_size_mm;
        // beside a person the thin place may be the leash or a hand, and the miniature is not there to be advised
        const warns: string[] = [];
        if (risky) warns.push(t(pet!.with_person && cfg.i18n['figure.thin.owner'] ? 'figure.thin.owner' : 'figure.thin', { mm: stage.nf.format(thin!) }));
        // legs that ended without a paw: the photo did not show them (snow, grass, a blanket), and another photo is the cure
        // (beside "the statue is done", where the visitor looks then; the style's warnings are a screen higher)
        const noPaws = pet !== null && (pet.stumps ?? 0) > 0 && Boolean(cfg.i18n['figure.stumps']);
        const pawLine = document.getElementById('figure-stumps');
        if (pawLine) { pawLine.textContent = noPaws ? t('figure.stumps') : ''; pawLine.classList.toggle('hidden', !noPaws); }
        const pawShort = document.getElementById('figure-stumps-short');
        if (pawShort) { pawShort.textContent = noPaws ? t(cfg.i18n['figure.stumps.short'] ? 'figure.stumps.short' : 'figure.stumps') : ''; pawShort.classList.toggle('hidden', !noPaws); }
        if (noPaws) step('stumps');
        stage.warnings(warns.length ? { style: warns } : {});
        if (calmLine) {
            calmLine.textContent = pet !== null && thin !== null && !risky ? t('figure.thin.ok', { mm: stage.nf.format(thin) }) : '';
            calmLine.classList.toggle('hidden', calmLine.textContent === '');
        }
        document.getElementById('figure-rebase-box')?.classList.toggle('hidden', pet === null);
    };

    /**
     * How big the finished model is, said large: its height on the viewer and under the size slider (Roman, 14 Nov 2026:
     * the size was nowhere clear after the model was made). A page that brings no such texts (the pet) shows nothing.
     */
    const sizeOf = (file: FileInfo): void => {
        const b = file.bbox;
        if (!b || !cfg.i18n['figure.made.height']) return;
        const mm = (v: number) => stage.nf.format(Math.round(v));
        const box = viewerBox();
        if (box) {
            let badge = document.getElementById('figure-made-size');
            if (!badge) {
                badge = document.createElement('div');
                badge.id = 'figure-made-size';
                badge.className = 'num pointer-events-none absolute bottom-3 left-3 rounded-xl bg-card/95 px-3 py-2 text-left shadow-sm';
                box.appendChild(badge);
            }
            badge.innerHTML = '<div class="text-lg font-bold leading-tight text-ink"></div><div class="text-xs text-muted"></div>';
            badge.children[0].textContent = t('figure.made.height', { mm: mm(b.z) });
            badge.children[1].textContent = t('figure.made.rest', { w: mm(b.x), d: mm(b.y) });
        }
        let note = document.getElementById('figure-made-note');
        if (!note) {
            note = document.createElement('p');
            note.id = 'figure-made-note';
            note.className = 'mt-1 text-sm font-medium text-ink';
            size.closest('label')?.after(note);
        }
        note.textContent = t('figure.made.note', { mm: mm(b.z) });
    };

    // the step buttons of the shown bust (none until a model is on the stage)
    let cuts: CutControls = { shown: false, values: () => ({}) };

    /** The finished model on the stage: turn it, see its size and a first price; the calculator is one click on. */
    const present = async (file: FileInfo, done: string): Promise<void> => {
        bar.style.width = '100%';
        msg.textContent = done;
        const ready = await stage.untilReady(file);
        if (ready.status !== 'ready') return idle(say('figure.failed', 'figure.failed'));
        // the model is downloaded and drawn under the dots (seconds for a big mesh); they fade only when it is there
        dots?.say(done, 100);
        // a faceted figure is shown with a normal per triangle, never smoothed (Shown.flat)
        const faceted = Boolean((ready.generation?.pet ?? ready.generation?.pedestal)?.lowpoly);
        try { await stage.fileResult(ready, { colored: true, flat: faceted }); } catch { return idle(t('figure.failed')); }
        await dots?.finish(); dots = null;
        made = ready;
        // The order accepts 25–400% of the original. Only offer reachable steps on an existing pet.
        if (form.dataset.kind === 'pet' && ready.bbox) {
            const longest = Math.max(ready.bbox.x, ready.bbox.y, ready.bbox.z);
            const { min, max, step } = sizeRange;
            const lower = Math.max(min, Math.ceil(longest * 0.25 / step) * step);
            const upper = Math.min(max, Math.floor(longest * 4 / step) * step);
            if (lower <= upper) {
                const wanted = Number(size.value);
                size.min = String(lower);
                size.max = String(upper);
                size.value = String(Math.max(lower, Math.min(upper, wanted)));
            }
        }
        // A figure with a thin leg or neck is offered from the size where it holds (FigureMinSize): the slider starts there and a line says why.
        if (form.dataset.kind !== 'pet') size.min = String(sizeRange.min);
        const least = Math.min(Number(size.max), ready.min_size_mm ?? 0);
        if (least > Number(size.min)) {
            size.min = String(least);
            if (Number(size.value) < least) size.value = String(least);
        }
        let leastNote = document.getElementById('figure-min-size');
        if (least > sizeRange.min && cfg.i18n['figure.min_size']) {
            if (!leastNote) {
                leastNote = document.createElement('p');
                leastNote.id = 'figure-min-size';
                leastNote.className = 'mt-1 text-sm font-medium text-ink';
                size.closest('label')?.after(leastNote);
            }
            leastNote.textContent = t('figure.min_size', { mm: least });
            leastNote.classList.remove('hidden');
        } else leastNote?.classList.add('hidden');
        madeWith = sentWith ?? snapshot();
        sentWith = null; busy = false;
        doneText = done; panel = 'same';
        stale();
        measured(ready);
        look.fromFile(ready);
        printLook.fromFile(ready);
        document.getElementById('figure-lowpoly-failed')?.classList.toggle('hidden', !(ready.generation?.pet ?? ready.generation?.pedestal)?.lowpoly_error);
        sizeOf(ready);
        // a model opened by its address or made in another size than the slider says now: shown in the slider's size
        sized();
        // a bust or a figure can change its base without a new generation too (the pet's box is switched in measured())
        if (form.dataset.kind !== 'pet' && cfg.files) {
            const rebaseBox = document.getElementById('figure-rebase-box');
            rebaseBox?.classList.remove('hidden');
            // the height of the cut and the lean, for a bust whose whole figure is kept: the same rows as the calculator's
            if (rebaseBox) cuts = bindCutControls(rebaseBox, ready.generation?.pedestal ?? null, (deg) => stage.viewer.setTilt(deg));
        }
        btn.disabled = false; busyWords(false); $('figure-progress').classList.add('hidden');
        if (goBar) goBar.hidden = false;
        moved = false;
        if (waiting) { step('shown', Date.now() - waiting); waiting = 0; }
        exitBusy(false);
        shownAt = Date.now();
        stage.revealResult();
        lookAgain();
        tell('ready');
    };

    /** Waits for a generation to end and shows its model. */
    const follow = async (first: Generation, note = ''): Promise<void> => {
        let g: Generation | null = first;
        if (g && g.status !== 'done' && g.status !== 'failed') { notifyBox(g.token); tell('working'); }
        // the generator's coloured model is there before the printable file is: shown alone, the dots go (Roman, 23 Nov 2026)
        let early = false;
        let over = false;
        let lost = 0;
        const showEarly = async (url: string, mm: number, turns: number): Promise<void> => {
            try {
                // a bust or figure ordered with a base shows one under it at once (a pet's own bases differ too much to guess)
                const ped = form ? String(new FormData(form).get('pedestal') ?? '') : '';
                const withBase = form?.dataset.kind !== 'pet' && ped !== '' && ped !== 'none' && ped !== 'cut';
                if (!(await stage.previewColored(url, mm, () => !over, turns, withBase))) return;
                msg.textContent = say('figure.preparing', 'figure.generating');
                // seen on the model itself: the colours are there, the printable model and its base still to come (Roman, 24 Nov 2026)
                if (!over) stage.busy(true, say('figure.preparing.badge', 'figure.generating'));
                await dots?.finish(); dots = null;
            } catch (e) { console.debug('early colour preview failed, the dots stay', e); }
        };
        while (g && g.status !== 'done' && g.status !== 'failed') {
            bar.style.width = `${Math.max(5, g.progress)}%`;
            dots?.say(msg.textContent ?? '', g.progress);
            if (g.preview_glb_url && !early) { early = true; void showEarly(g.preview_glb_url, Number(g.target_mm) || 0, Number(g.preview_turns) || 0); }
            await new Promise((r) => setTimeout(r, 3000));
            // a phone put away or a lost signal breaks the question, not the generation (Roman, 12 Dec 2026: back on the
            // page the badge "preparing the model and its base" turned for ever over a finished statuette): asked again
            try { g = await fetchGeneration(g.token); lost = 0; } catch (e) {
                if (++lost > 60) { over = true; stage.busy(false); throw e; }
            }
        }
        over = true;
        stage.busy(false);
        notifyBox(null);
        // a failed model leaves the address: a reload starts from the form (kept), not from the failure
        // a model that did not come out like the photo, twice: said plainly, with what to do (docs/X.md §10)
        if (g && g.status === 'failed' && g.error === 'photo_unfit') { step('unfit'); address(null); clear('front'); mark('front', true); refuse({ ...refusalOf(0, { code: 'unfit' }), text: say('figure.unfit', 'figure.failed') }); return; }
        // the photo could not be cleaned, so no model was made of it (PhotoPrep::NOT_PREPARED): why, and to try again in a few minutes; the photo stays
        if (g && g.status === 'failed' && g.error === 'photo_not_prepared') { address(null); refuse(refusalOf(0, { code: 'not_prepared' })); return; }
        // the generator's own content filter did not take the picture: another photo, the same one would be refused again
        if (g && g.status === 'failed' && failureCode(g.error) === 'refused') { address(null); refuse(refusalOf(0, { code: 'refused' })); return; }
        if (!g || g.status === 'failed' || !g.file) { address(null); refuse({ ...refusalOf(0, { code: 'failed' }), text: say('figure.failed', 'figure.failed') }); return; }
        await present(g.file, note ? `${note} ${t('figure.done')}` : t('figure.done'));
    };

    /** The choices of a generation put back into the form (the page opened by the address of a figurine). */
    const fill = (g: Generation): void => {
        const o = g.options ?? {};
        const pick = (name: string, value: unknown): void => {
            const radio = value === undefined || value === null ? null : form.querySelector<HTMLInputElement>(`input[type=radio][name="${name}"][value="${String(value)}"]`);
            if (radio) { radio.checked = true; radio.dispatchEvent(new Event('change', { bubbles: true })); }
        };
        pick('kind', o.kind); pick('style', o.style); pick('roughness', o.roughness); pick('pedestal', o.pedestal); pick('with_person', o.with_person); pick('sex', o.sex);
        const write = (name: string, value: unknown): void => { const el = form.querySelector<HTMLInputElement>(`input[name="${name}"]`); if (el && typeof value === 'string') el.value = value; };
        write('pedestal_name', o.pedestal_name); write('pedestal_dedication', o.pedestal_dedication);
        const side = form.querySelector<HTMLSelectElement>('select[name="name_side"]');
        if (side && typeof o.name_side === 'string') side.value = o.name_side;
        if (g.target_mm) { size.value = String(g.target_mm); sized(); }
        // a figurine brings the base it was made with, and it stays whatever the name field says
        form.dataset.pedestalOwn = '1';
        look.fill(o);
        form.dispatchEvent(new Event('figure:filled'));
    };

    // "send me the result": the form shows while the model is being made, with the token the message will link to. It sits
    // right under the viewer, where the visitor watches the dots (Roman, 19 Dec 2026: in the panel nobody saw it, and it
    // must cover nothing): a block of the stage on a computer, the block after the viewer's card on a phone
    const notify = document.getElementById('figure-notify');
    let notifyToken: string | null = null;
    const notifyBox = (token: string | null): void => { notifyToken = token; if (notify) notify.hidden = token === null; };
    if (notify) {
        const card = document.getElementById('tool-viewer-card');
        if (card) {
            notify.classList.remove('mt-2', 'bg-slate-50', 'rounded-lg');
            notify.classList.add('card', 'max-lg:order-2');
            card.after(notify);
        }
        const mail = notify.querySelector('input') as HTMLInputElement;
        const out = notify.querySelector('[data-notify-msg]') as HTMLElement;
        const send = notify.querySelector('button') as HTMLButtonElement;
        const sendNotify = async (): Promise<void> => {
            if (!notifyToken || !mail.reportValidity()) return;
            const contact = mail.value.trim();
            try {
                const res = await fetch(`${cfg.show}/${notifyToken}/notify`, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ contact }) });
                out.textContent = t(res.ok ? 'figure.notify.sent' : 'figure.notify.failed');
                if (res.ok) send.disabled = true;
            } catch { out.textContent = t('figure.notify.failed'); }
        };
        // its button and Enter in its field send the contact, never the photos again
        send.onclick = () => void sendNotify();
        mail.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); void sendNotify(); } });
        mail.addEventListener('input', () => { send.disabled = false; out.textContent = ''; });
    }

    const address = (token: string | null): void => {
        const url = new URL(location.href);
        if (token) url.searchParams.set('generation', token); else url.searchParams.delete('generation');
        history.replaceState(null, '', url);
    };

    // ── what a visitor saw and did between the photo and "Create", and after the model (our own statistics, 20 Nov 2026:
    // of 43 visitors with a photo 12 never pressed "Create", and of 19 with a model 2 went on to the print) ──
    const hasPhoto = (): boolean => !!photo.files?.length;
    const isMade = (): boolean => made !== null;
    watch(create, 'create_seen', hasPhoto); watch(btn, 'create_seen', hasPhoto);
    watch(mine, 'consent_seen', hasPhoto); watch(theirs, 'consent_seen', hasPhoto);
    [mine, theirs].forEach((box) => box?.addEventListener('change', () => { if (box.checked) step('consent_on'); }));
    const goOn = [document.getElementById('tool-go'), goBar?.querySelector('[data-bar-button]') ?? null];
    goOn.forEach((b) => { watch(b, 'cta_seen', isMade); b?.addEventListener('click', () => { ordered = true; exitDone(); }); });
    ['pointerdown', 'wheel'].forEach((ev) => document.getElementById('tool-viewer')?.parentElement?.addEventListener(ev, () => { if (made) step('model_touch'); }, { passive: true, capture: true }));
    ['tool-download', 'tool-download-menu'].forEach((id) => document.getElementById(id)?.addEventListener('click', () => step('dl_click')));

    // ── who is to be on the statuette (docs/X.md §10): the server counts the subjects of the photo and, with more than one,
    // answers 409 ask_subjects; one question with the first choice preselected, then the same submit with the answer ──
    const subjectsField = form.querySelector<HTMLInputElement>('input[name="subjects"]');
    const subjectsBox = document.getElementById('figure-subjects') as HTMLDialogElement | null;
    let ownerByAnswer = false;
    const pickOwner = (value: '0' | '1'): void => {
        const radio = form.querySelector<HTMLInputElement>(`input[name="with_person"][value="${value}"]`);
        if (radio && !radio.checked) { radio.checked = true; radio.dispatchEvent(new Event('change', { bubbles: true })); }
    };
    // another photo is another question
    const forgetSubjects = (): void => {
        if (subjectsField) subjectsField.value = 'ask';
        if (ownerByAnswer) { ownerByAnswer = false; pickOwner('0'); }
    };
    photo.addEventListener('change', forgetSubjects);
    const askSubjects = (q: { people?: number; animals?: number }): void => {
        if (!subjectsBox || !subjectsField) return;
        const isPet = form.dataset.kind === 'pet';
        const people = Number(q.people) || 0;
        const radios = [...subjectsBox.querySelectorAll<HTMLInputElement>('input[name="figure_subjects"]')];
        radios.forEach((r) => { r.checked = r.value === 'one'; });
        // several animals and nobody else: "only the pet" would not say which one
        const several = isPet && people === 0;
        subjectsBox.querySelector('[data-subjects-one]')?.classList.toggle('hidden', several && !!subjectsBox.querySelector('[data-subjects-one-of]'));
        subjectsBox.querySelector('[data-subjects-one-of]')?.classList.toggle('hidden', !several);
        subjectsBox.querySelector('[data-subjects-one-of]')?.classList.toggle('block', several);
        const consentRow = subjectsBox.querySelector<HTMLElement>('[data-subjects-consent]');
        const consentBox = consentRow?.querySelector<HTMLInputElement>('input') ?? null;
        const warn = subjectsBox.querySelector<HTMLElement>('[data-subjects-msg]');
        const needsConsent = (): boolean => isPet && people > 0 && radios.find((r) => r.checked)?.value === 'all' && !!consentBox;
        const show = (): void => {
            consentRow?.classList.toggle('hidden', !needsConsent());
            consentRow?.classList.toggle('flex', needsConsent());
            warn?.classList.add('hidden');
        };
        if (consentBox) { consentBox.checked = false; consentBox.onchange = () => warn?.classList.add('hidden'); }
        radios.forEach((r) => { r.onchange = show; });
        show();
        const close = (): void => { subjectsBox.close(); };
        (subjectsBox.querySelector('[data-subjects-cancel]') as HTMLButtonElement).onclick = () => { close(); idle(''); };
        subjectsBox.oncancel = () => { idle(''); };
        (subjectsBox.querySelector('[data-subjects-go]') as HTMLButtonElement).onclick = () => {
            const all = radios.find((r) => r.checked)?.value === 'all';
            if (needsConsent() && !consentBox!.checked) { warn?.classList.remove('hidden'); return; }
            step(all ? 'subjects_all' : 'subjects_one');
            if (all && isPet && people > 0) {
                // a person beside the pet: the figurine with its owner (the realistic look, the consent of the person just given)
                ownerByAnswer = true;
                pickOwner('1');
                mine.checked = true;
                if (theirs) theirs.checked = true;
            }
            subjectsField.value = all ? 'all' : (isPet ? 'pet' : 'main');
            close();
            form.requestSubmit();
        };
        subjectsBox.showModal();
    };

    form.onsubmit = async (e) => {
        e.preventDefault();
        sync();
        const file = photo.files?.[0];
        if (!file) { step('no_photo'); msg.textContent = t('figure.need_photo'); return; }
        if (!agreed((text) => { msg.textContent = text; })) return;
        step('create');
        calm();
        inputs.forEach((i) => mark(i.dataset.view ?? '', false));
        // the photos go as 2 000 px at most (a phone's 8 to 12 MB would be slow and over the limit); what is still too big is said now
        const data = new FormData(form);
        // a second opinion on a refused photo (the ticket came with the refusal), and a consent that was given in Maty's talk
        // with the version of its wording (site/maty_pet.ts): both ride on this one request
        if (form.dataset.recheck) { data.set('recheck', form.dataset.recheck); delete form.dataset.recheck; }
        if (form.dataset.consentVia) { data.set('consent_via', form.dataset.consentVia); data.set('consent_version', form.dataset.consentVersion ?? ''); }
        for (const input of inputs) {
            const f = input.files?.[0];
            if (!f) continue;
            const sent = await shrinkPhoto(f);
            if (overLimit(sent, cfg.maxMb)) { mark(input.dataset.view ?? '', true); msg.textContent = t('photo.too_big'); return; }
            data.set(input.name, sent);
        }
        stage.error(null);
        sentWith = snapshot();
        working(t('figure.generating'));
        tell('sent');
        // on a phone the panel is under the viewer: the page goes up to where the model is being made
        stage.revealStage();
        try {
            let res: Response;
            try {
                res = await fetch(cfg.generate, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: data });
            } catch { step('error'); refuse(refusalOf(0, null)); return; }
            const body = await res.json().catch(() => null);
            if (res.status === 429 && body?.error) {
                step('limit');
                // said where it is seen, under the model too (Roman, 24 Nov 2026: in the panel under the button it was missed and
                // the page looked broken); an account is offered only when it really gives more models than today's limit
                const more = body.error !== 'global_limit' && !!cfg.register && Number(body.login_limit) > Number(body.limit);
                const text = body.error === 'global_limit' ? t('figure.global_limit')
                    : `${t('figure.limit', { n: body.limit })} ${say(more ? 'figure.limit.account' : 'figure.limit.tomorrow', 'figure.limit.tomorrow', { m: body.login_limit })}`;
                const box = refuse({ ...refusalOf(429, body), text });
                stage.error(text);
                // a visitor without an account gets more models with one: the way there is in the message itself
                if (more) {
                    const a = document.createElement('a');
                    a.href = cfg.register ?? ''; a.className = 'font-medium text-ink underline'; a.textContent = t('figure.limit.register');
                    box.querySelector('[data-refusal-text]')?.append(' ', a);
                }
                return;
            }
            // more than one person or animal on the photo: the question, then the same submit with the answer
            if (res.status === 409 && body?.error === 'ask_subjects' && subjectsBox && subjectsField) { step('ask_subjects'); askSubjects(body.question ?? {}); return; }
            // refused or failed: the server's own sentence for this page (the photo, the wish, a field, the limit of tries a minute),
            // else what the page knows itself (no JSON came). The front photo stays chosen, framed red: the advice may be to use it
            // another way (a bust of a face photo, "just the pet")
            if (!res.ok || !body?.generation) {
                if (body?.error === 'photo_rejected') { step('rejected'); mark('front', true); } else if (res.status !== 422) step('error');
                const said = refusalOf(res.status, body);
                refuse(said);
                if (body?.error === 'photo_rejected') tell('refused', { code: said.code, text: said.text, ticket: body.recheck ?? null, rechecked: body.rechecked === true });
                return;
            }
            // refused sides were left out: the model is made from the rest, and the visitor is told which ones
            const skipped: string[] = Array.isArray(body.skipped_views) ? body.skipped_views.map(String) : [];
            const note = skipped.map((view) => t('figure.skipped_view', { view: t(`figure.view.${view}`) })).join(' ');
            skipped.forEach((view) => { clear(view); mark(view, true); });
            if (note) { viewsMsg.textContent = note; viewsMsg.classList.remove('hidden'); msg.textContent = `${note} ${t('figure.generating')}`; }
            // from now on the model has an address: the visitor may leave and come back by it
            address(body.generation.token);
            waiting = Date.now();
            exitBusy(true);
            await follow(body.generation as Generation, note);
        } catch {
            step('error');
            stage.busy(false);
            refuse({ ...refusalOf(0, { code: 'failed' }), text: t('figure.failed') });
        }
    };

    // another base or another name under the figure that is on the stage: a few seconds of geometry, no new generation
    const rebase = document.getElementById('figure-rebase') as HTMLButtonElement | null;
    if (rebase && cfg.files) {
        rebase.onclick = async () => {
            if (!made) return;
            const data = new FormData(form);
            sentWith = snapshot();
            rebase.disabled = true;
            working(t('figure.rebase.working'));
            bar.style.width = '60%';
            try {
                const res = await fetch(`${cfg.files}/${made.uuid}/pedestal`, {
                    method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({ type: data.get('pedestal'), name: data.get('pedestal_name'), dedication: data.get('pedestal_dedication'), name_side: data.get('name_side'), pedestal_h: data.get('pedestal_h') || null, ...cuts.values() }),
                });
                if (!res.ok) throw new Error('pedestal');
                await present((await res.json()).file as FileInfo, t('figure.done'));
            } catch {
                idle(t('figure.rebase.failed'));
            } finally {
                rebase.disabled = false;
            }
        };
    }

    // the choices (not the photos, not the consent) are kept like every tool's settings: a reload or the step back from
    // the calculator finds them (docs/AH.md §2); a page opened by the address of a figurine takes them from the figurine
    const token = new URLSearchParams(location.search).get('generation');
    const choices = (): Record<string, string> => {
        const out: Record<string, string> = {};
        new FormData(form).forEach((v, k) => { if (typeof v === 'string' && k !== 'consent') out[k] = v; });
        // the base is kept only when the visitor picked it by hand: the page's own start (the plinth, since 15 Nov 2026) is
        // not a choice, and a base kept before that day was the old start (the same question as the 80 mm below)
        if (form.dataset.kind === 'pet') { if (form.dataset.pedestalOwn === '1') out.pedestal_own = '1'; else delete out.pedestal; }
        return out;
    };
    const commit = stage.track({
        read: choices,
        write: (s) => {
            Object.entries(s).forEach(([k, v]) => {
                // a kept 80 mm is the start of the page before 14 Nov 2026, not a choice: the page's own start stands
                if (k === 'target_mm' && String(v) === '80') return;
                if (k === 'pedestal_own') { form.dataset.pedestalOwn = '1'; return; }
                if (k === 'pedestal' && s.pedestal_own !== '1' && form.dataset.kind === 'pet') return;
                const radio = form.querySelector<HTMLInputElement>(`input[type=radio][name="${k}"][value="${String(v)}"]`);
                if (radio) { radio.checked = true; radio.dispatchEvent(new Event('change', { bubbles: true })); return; }
                const el = form.querySelector<HTMLInputElement | HTMLSelectElement>(`[name="${k}"]:not([type=file]):not([type=radio]):not([type=hidden])`);
                if (el) el.value = String(v);
            });
            sized();
            form.dispatchEvent(new Event('figure:filled'));
        },
    }, !token, !token);
    form.addEventListener('change', (e) => { if (!(e.target as HTMLInputElement).matches('[type=file], [name=consent]')) commit(); });

    // opened by the address of a figurine: the same choices, and the model as soon as it is there
    if (token && /^[a-z0-9]{6,40}$/.test(token)) {
        void (async () => {
            working(say('figure.back', 'figure.generating'));
            try {
                const g = await fetchGeneration(token);
                if (!g) { address(null); return idle(say('figure.gone', 'figure.failed')); }
                fill(g);
                await follow(g);
            } catch {
                idle(t('figure.failed'));
            }
        })();
    }
}
