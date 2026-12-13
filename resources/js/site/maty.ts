/**
 * Maty, the guide of the pet figurine (docs/AN.md §30; resources/views/partials/maty.blade.php prints the bubble, the panel
 * and window.MP_MATY). This file is the talk itself: the bubble that never covers the page's own controls, the one sentence
 * beside it after a while, the panel with the lines, the ready questions, the buttons under an answer, the consent asked in
 * the talk, the question left for a person, and the guide: one fixed sentence with one or two buttons for the step the page
 * is at. What the page is and can do comes from a driver (maty_pet.ts, maty_order.ts).
 *
 * Rules kept here:
 *  - the panel opens only by the visitor's tap; the one exception is a refused photo (the driver asks for it)
 *  - every sentence shown without a request is a fixed text of the site; the model's words come only as the answer to a
 *    message the visitor sent (POST /api/maty/message), with buttons the server has checked
 *  - a consent is given only by a tap on the button that carries the wording of the page's own box
 *  - a browser driven by a script (navigator.webdriver) sees Maty and is not counted
 * The talk lives in this tab (sessionStorage), so it goes on when the visitor moves from the figurine to its order.
 */
import { icon } from './icon';

export interface MatyAction { type: string; label: string; params?: Record<string, unknown> }
/** `consent`: the step is a consent, asked with the button that carries the wording of the page's own box */
export interface GuideStep { name: string; text: string; actions: MatyAction[]; consent?: string }
export interface ConsentAsk {
    which: string; lead: string; label: string; link: string; linkText?: string; given: () => boolean; give: (version: string) => void;
    /** the page's own box of this consent: shown beside the talk while the consent is asked and after it is given */
    at?: () => HTMLElement | null;
    /** the line that confirms the consent, when it is not the common one */
    said?: string;
    /** a voluntary consent: the second button, which leaves the box as it is */
    skip?: { label: string; said: string; done: () => void };
}
export interface MatyCfg {
    page: 'pet' | 'order'; order: string | null; urls: { message: string; event: string; question: string }; privacy: string; locale: string;
    email: string | null; max: number; teaserMs: number; stallMs: number; i18n: Record<string, string>; [more: string]: unknown;
}
export interface MatyUi {
    cfg: MatyCfg;
    t(key: string, r?: Record<string, string | number>): string;
    /** a line of Maty's, with the buttons under it */
    say(text: string, actions?: MatyAction[], step?: string): void;
    /** the guide looks at the page again (the driver calls it when something changed); `again` = the step the page stands at
     *  is said with its buttons even when it was said before */
    guide(again?: boolean): void;
    /** the panel, opened by the page: only for a refused photo */
    open(why: string): void;
    isOpen(): boolean;
    opened(): boolean;
    /** brings a control of the page into the free part of the window and frames it for a moment */
    point(el: HTMLElement | null): void;
    askConsent(which: string, then?: () => void, step?: string): void;
    askQuestion(): void;
    event(name: string, code?: string, more?: Record<string, string>): void;
    /** a question of Maty's own whose answer is kept as a signal (the order's page, after a long stop) */
    stall(text: string): void;
}
export interface MatyDriver {
    state(): Record<string, unknown>;
    step(): GuideStep | null;
    /** does what the button says on the page; false = nothing could be done */
    act(action: MatyAction): boolean;
    /** the controls the bubble must never lie over */
    guards(): (HTMLElement | null)[];
    consent(which: string): ConsentAsk | null;
}

interface Line { w: 'm' | 'u'; t: string }
interface Kept { talk: string | null; open: boolean; opened: boolean; teased: boolean; seen: string[]; lines: Line[]; guide: string | null }

const KEY = 'mp_maty';
const robot = (): boolean => !!(navigator as Navigator & { webdriver?: boolean }).webdriver;

/** The wording of a consent as eight hex digits: what the visitor agreed to, kept with the consent. */
export function wordingVersion(text: string): string {
    let h = 0x811c9dc5;
    for (const ch of text.replace(/\s+/g, ' ').trim()) { h ^= ch.codePointAt(0)!; h = Math.imul(h, 0x01000193) >>> 0; }
    return h.toString(16).padStart(8, '0');
}

export function bootMaty(makeDriver: (ui: MatyUi) => MatyDriver | null): void {
    const cfg = (window as unknown as { MP_MATY?: MatyCfg }).MP_MATY;
    const root = document.getElementById('maty');
    if (!cfg || !root) return;
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const bubble = $('maty-bubble') as HTMLButtonElement;
    const teaser = $('maty-teaser') as HTMLButtonElement;
    const panel = $('maty-panel');
    const log = $('maty-log');
    const quick = $('maty-quick');
    const form = $('maty-form') as HTMLFormElement;
    const input = $('maty-input') as HTMLInputElement;
    const dot = root.querySelector<HTMLElement>('[data-maty-dot]');
    const t = (key: string, r: Record<string, string | number> = {}): string => Object.entries(r).reduce((s, [a, b]) => s.replace(`:${a}`, String(b)), cfg.i18n[key] ?? key);

    let kept: Kept = { talk: null, open: false, opened: false, teased: false, seen: [], lines: [], guide: null };
    try { kept = { ...kept, ...(JSON.parse(sessionStorage.getItem(KEY) ?? '{}') as Partial<Kept>) }; } catch { /* a private window: the talk lives for this page only */ }
    const save = (): void => { try { sessionStorage.setItem(KEY, JSON.stringify({ ...kept, lines: kept.lines.slice(-30) })); } catch { /* nothing to keep it in */ } };

    let driver: MatyDriver | null = null;
    let busy = false;
    let stalled = false;                 // the next message answers Maty's own question about what stopped the visitor
    let lastSaid = '';
    let hush = 0;                        // until then the guide says no next step (a consent just given is being shown on the page)
    // what a consent was asked for, until it is given: a question typed meanwhile takes the consent's button out of the talk, and
    // the button that brings it back must still lead to the same thing (12 Dec 2026: "Vytvořit sošku" asked for the consent,
    // the visitor asked what happens with the photo, then agreed, and no statue was made)
    let waiting: { which: string; then: () => void } | null = null;

    const event = (name: string, code?: string, more: Record<string, string> = {}): void => {
        if (robot()) return;
        const body = JSON.stringify({ name, code: code ?? null, page: cfg.page, order: cfg.order, talk: kept.talk, ...more });
        void fetch(cfg.urls.event, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body }).catch(() => undefined);
    };

    // ---- the lines ------------------------------------------------------------------------------------------------
    const scrollDown = (): void => { log.scrollTop = log.scrollHeight; };
    const dropButtons = (): void => { log.querySelectorAll('[data-maty-acts], [data-maty-block]').forEach((el) => el.remove()); root.classList.remove('maty-asks'); };
    const row = (who: 'm' | 'u', text: string): HTMLElement => {
        const el = document.createElement('div');
        el.className = who === 'm' ? 'maty-line maty-line-m' : 'maty-line maty-line-u';
        const p = document.createElement('p');
        p.textContent = text;
        el.appendChild(p);
        log.appendChild(el);
        return el;
    };
    const buttons = (host: HTMLElement, actions: MatyAction[]): void => {
        if (!actions.length) return;
        const box = document.createElement('div');
        box.dataset.matyActs = '';
        box.className = 'maty-acts';
        actions.slice(0, 2).forEach((a) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn-secondary maty-act';
            b.dataset.matyAct = a.type;
            b.textContent = a.label;
            b.addEventListener('click', () => press(a));
            box.appendChild(b);
        });
        host.appendChild(box);
    };
    const say = (text: string, actions: MatyAction[] = [], step?: string): void => {
        dropButtons();
        const el = row('m', text);
        if (step) { el.dataset.matyStep = step; kept.guide = step; }
        buttons(el, actions);
        kept.lines.push({ w: 'm', t: text });
        lastSaid = text;
        if (panel.hidden && dot) dot.hidden = false;
        save();
        scrollDown();
    };
    const mine = (text: string): void => { dropButtons(); row('u', text); kept.lines.push({ w: 'u', t: text }); save(); scrollDown(); };
    let typingEl: HTMLElement | null = null;
    const typing = (on: boolean): void => {
        typingEl?.remove(); typingEl = null;
        if (!on) return;
        typingEl = document.createElement('p');
        typingEl.className = 'maty-typing';
        typingEl.textContent = t('typing');
        log.appendChild(typingEl);
        scrollDown();
    };

    // ---- the panel and the bubble ---------------------------------------------------------------------------------
    const isOpen = (): boolean => !panel.hidden;
    const place = (): void => {
        // the bubble stands above the phone's bar (CSS) and steps up from any control of the page it would lie over
        root.style.setProperty('--maty-lift', '0px');
        if (isOpen() || !driver) return;
        let lift = 0;
        // her own boxes: the bubble, and the sentence beside it while it shows (neither has a transition: they are measured at once)
        const own = (): DOMRect[] => [bubble, teaser].filter((e) => !e.hidden).map((e) => e.getBoundingClientRect());
        const guards = driver.guards().filter((g): g is HTMLElement => !!g && g.getClientRects().length > 0).map((g) => g.getBoundingClientRect())
            .filter((r) => r.width > 0 && r.bottom > 0 && r.top < window.innerHeight);
        for (let i = 0; i < 6; i++) {
            let up = 0;
            for (const me of own()) {
                for (const r of guards) {
                    if (r.bottom > me.top - 6 && r.top < me.bottom + 6 && r.right > me.left - 6 && r.left < me.right + 6) up = Math.max(up, me.bottom - r.top + 10);
                }
            }
            if (!up) break;
            lift += up;
            // no free place above within reach: back to the corner (the bar of a phone keeps its room by itself)
            if (lift > window.innerHeight * 0.7) { lift = 0; root.style.setProperty('--maty-lift', '0px'); break; }
            root.style.setProperty('--maty-lift', `${Math.round(lift)}px`);
        }
    };
    let placing = 0;
    const placeSoon = (): void => { if (!placing) placing = requestAnimationFrame(() => { placing = 0; place(); }); };
    const openPanel = (why: string): void => {
        if (isOpen()) return;
        teaser.hidden = true;
        panel.hidden = false;
        bubble.hidden = true;
        bubble.setAttribute('aria-expanded', 'true');
        if (dot) dot.hidden = true;
        const first = !kept.opened;
        kept.open = true; kept.opened = true;
        if (first && !kept.lines.length) say(t('hello'));
        save();
        if (why !== 'kept') event('open', why);
        guide();
        scrollDown();
        document.dispatchEvent(new CustomEvent('mp:maty', { detail: { open: true } }));
    };
    // ---- the phone's keyboard ----------------------------------------------------------------------------------------
    // The panel is pinned to the bottom of the window, and a phone's keyboard lies over the bottom of the window without making
    // the window smaller (iPhone always, Android's Chrome since 108): the field and the answers were under the keys, and nobody
    // saw what he was writing (Roman, 13 Dec 2026). While a field of the panel has the keyboard, the panel stands on the upper
    // edge of the keys and is no taller than what is left of the screen (app.css, .maty-kb).
    const vv = window.visualViewport;
    let keys = '';
    const aboveKeys = (): void => {
        if (!vv) return;
        const gap = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
        const typing = !panel.hidden && gap > 120 && vv.scale <= 1.01 && panel.contains(document.activeElement);
        // the keys' height and what is left of the screen above them: either may change alone (an iPhone pushes the screen)
        const now = typing ? `${gap}/${Math.round(vv.height)}` : '';
        if (now === keys) return;
        keys = now;
        root.classList.toggle('maty-kb', typing);
        if (typing) {
            root.style.setProperty('--maty-kb', `${gap}px`);
            root.style.setProperty('--maty-vvh', `${Math.round(vv.height)}px`);
            scrollDown();
        }
    };
    if (vv) {
        vv.addEventListener('resize', aboveKeys);
        vv.addEventListener('scroll', aboveKeys);
        panel.addEventListener('focusin', () => window.setTimeout(aboveKeys, 60));
        panel.addEventListener('focusout', () => window.setTimeout(aboveKeys, 60));
    }
    const closePanel = (): void => {
        panel.hidden = true;
        aboveKeys();
        document.documentElement.classList.remove('maty-shows');
        bubble.hidden = false;
        bubble.setAttribute('aria-expanded', 'false');
        kept.open = false;
        save();
        placeSoon();
        document.dispatchEvent(new CustomEvent('mp:maty', { detail: { open: false } }));
    };
    const point = (el: HTMLElement | null): void => {
        if (!el) return;
        // a control folded away is opened first
        for (let p: HTMLElement | null = el; p; p = p.parentElement) if (p instanceof HTMLDetailsElement) p.open = true;
        const r = el.getBoundingClientRect();
        // the free part of the window: above the open panel on a phone (where the panel lies over the page's width)
        const pr = panel.getBoundingClientRect();
        const covers = isOpen() && pr.width > window.innerWidth * 0.8;
        // a phone's order page pins the model to the top of the window; with the panel over the lower half nothing of the
        // page would be left to see, so the model runs with the page while she shows a control (.maty-shows, app.css)
        document.documentElement.classList.toggle('maty-shows', covers);
        const free = covers ? Math.max(120, pr.top) : window.innerHeight;
        const top = window.scrollY + r.top - Math.max(8, (free - r.height) / 2);
        const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollTo({ top: Math.max(0, top), behavior: still ? 'auto' : 'smooth' });
        el.classList.add('maty-point');
        window.setTimeout(() => el.classList.remove('maty-point'), 2600);
        // on a wide window the panel stands over a column of the page: when the control is under it, the panel steps to the other side
        if (isOpen() && !covers) {
            window.setTimeout(() => {
                const now = el.getBoundingClientRect();
                const mine = panel.getBoundingClientRect();
                if (now.right > mine.left && now.left < mine.right && now.bottom > mine.top && now.top < mine.bottom) root.classList.toggle('maty-left');
            }, still ? 0 : 500);
        }
    };

    // ---- a consent, asked in the talk -----------------------------------------------------------------------------
    const askConsent = (which: string, then?: () => void, step?: string): void => {
        const ask = driver?.consent(which);
        if (!ask) return;
        then ??= waiting?.which === which ? waiting.then : undefined;
        if (ask.given()) { waiting = null; then?.(); return; }
        waiting = then ? { which, then } : null;
        dropButtons();
        const el = row('m', ask.lead);
        if (step) { el.dataset.matyStep = step; kept.guide = step; }
        lastSaid = ask.lead;
        if (panel.hidden && dot) dot.hidden = false;
        const box = document.createElement('div');
        box.dataset.matyBlock = 'consent';
        box.className = 'maty-acts';
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn-secondary maty-act maty-act-long';
        b.dataset.matyConsent = which;
        b.textContent = ask.label;
        const a = document.createElement('a');
        a.href = ask.link; a.target = '_blank'; a.rel = 'noopener';
        a.className = 'text-xs text-muted underline';
        a.textContent = ask.linkText ?? t('consent.link');
        b.addEventListener('click', () => {
            const version = wordingVersion(ask.label);
            waiting = null;
            ask.give(version);
            event('action', `consent_${which}`, { version });
            box.remove();
            say(ask.said ?? t('consent.given'));
            // the box with its new tick stays in view beside the talk: the guide keeps quiet for a moment (the page's own
            // watcher would otherwise say the next step at once and scroll the tick away), the panel stays small meanwhile
            if (ask.at) {
                hush = Date.now() + 2600;
                root.classList.add('maty-asks');
                point(ask.at());
                window.setTimeout(() => { hush = 0; root.classList.remove('maty-asks'); if (then) then(); else guide(true); }, 2600);
                return;
            }
            root.classList.remove('maty-asks');
            // a consent that was asked for nothing more: the step the page stands at comes back with its button, so the talk
            // never ends on "thank you" with nothing to press
            if (then) then(); else guide(true);
        });
        box.append(b);
        if (ask.skip) {
            const no = document.createElement('button');
            no.type = 'button';
            no.className = 'btn-secondary maty-act';
            no.dataset.matySkip = which;
            no.textContent = ask.skip.label;
            no.addEventListener('click', () => { ask.skip!.done(); event('action', `skip_${which}`); box.remove(); root.classList.remove('maty-asks'); say(ask.skip!.said); guide(); });
            box.append(no);
        }
        box.append(a);
        el.appendChild(box);
        kept.lines.push({ w: 'm', t: ask.lead });
        save();
        scrollDown();
        // the page's box is shown beside the talk, so the visitor sees what the button will tick; on a phone the panel makes
        // room for it (.maty-asks). Not while he is typing into a field of the page: the page must not move under his hands
        if (ask.at) {
            root.classList.add('maty-asks');
            const field = (): HTMLElement | null => (document.activeElement instanceof HTMLElement && document.activeElement.matches('input, textarea, select') && !panel.contains(document.activeElement) ? document.activeElement : null);
            const show = (): void => { if (box.isConnected) point(ask.at!()); };
            const typed = field();
            if (!typed) window.setTimeout(show, 60);
            else {
                // he stopped typing for a moment, or left the field for something that is not another field of the page
                let timer = 0;
                const off = (): void => { window.clearTimeout(timer); typed.removeEventListener('input', wait); typed.removeEventListener('blur', left); };
                const wait = (): void => { window.clearTimeout(timer); timer = window.setTimeout(() => { off(); show(); }, 1500); };
                const left = (): void => { off(); window.setTimeout(() => { if (!field()) show(); }, 50); };
                typed.addEventListener('input', wait);
                typed.addEventListener('blur', left);
                wait();
            }
        }
    };

    // ---- a question left for a person -----------------------------------------------------------------------------
    const askQuestion = (): void => {
        dropButtons();
        const el = row('m', t('question.lead'));
        const f = document.createElement('form');
        f.dataset.matyBlock = 'question';
        f.className = 'maty-question';
        f.noValidate = true;
        const lastMine = [...kept.lines].reverse().find((l) => l.w === 'u')?.t ?? '';
        f.innerHTML = `<label class="sr-only" for="maty-q-email"></label><input id="maty-q-email" type="email" class="field !mt-0 w-full text-base sm:text-sm" maxlength="190" autocomplete="email">`
            + `<label class="sr-only" for="maty-q-text"></label><textarea id="maty-q-text" class="field !mt-0 w-full text-base sm:text-sm" rows="3" maxlength="${cfg.max}"></textarea>`
            + `<p class="text-xs text-muted" data-q-note></p><p class="text-xs font-medium text-red-700" data-q-error role="alert" hidden></p>`
            + `<button type="submit" class="btn-secondary maty-act">${icon('arrow-right')}<span class="ml-1.5" data-q-send></span></button>`;
        const mail = f.querySelector<HTMLInputElement>('#maty-q-email')!;
        const text = f.querySelector<HTMLTextAreaElement>('#maty-q-text')!;
        const error = f.querySelector<HTMLElement>('[data-q-error]')!;
        const labels = f.querySelectorAll('label');
        labels[0].textContent = t('question.email'); labels[1].textContent = t('question.text');
        mail.placeholder = t('question.email'); text.placeholder = t('question.text');
        mail.value = cfg.email ?? ''; text.value = lastMine;
        f.querySelector('[data-q-note]')!.textContent = t('question.note');
        f.querySelector('[data-q-send]')!.textContent = t('question.send');
        const fail = (msg: string): void => { error.textContent = msg; error.hidden = false; };
        f.addEventListener('submit', async (e) => {
            e.preventDefault();
            error.hidden = true;
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail.value.trim())) { fail(t('question.need_email')); mail.focus(); return; }
            if (text.value.trim().length < 3) { fail(t('question.need_text')); text.focus(); return; }
            const send = f.querySelector<HTMLButtonElement>('button')!;
            send.disabled = true;
            try {
                const res = await fetch(cfg.urls.question, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({ email: mail.value.trim(), text: text.value.trim(), page: cfg.page, order: cfg.order, talk: kept.talk }) });
                const body = (await res.json().catch(() => null)) as { ok?: boolean; message?: string; errors?: Record<string, string[]> } | null;
                if (res.ok && body?.ok) { f.remove(); say(body.message ?? ''); return; }
                fail(res.status === 422 ? t(body?.errors?.email ? 'question.need_email' : 'question.need_text') : t('question.failed'));
            } catch { fail(t('question.failed')); }
            send.disabled = false;
        });
        el.appendChild(f);
        scrollDown();
        (mail.value ? text : mail).focus({ preventScroll: true });
    };

    // ---- a button under a line ------------------------------------------------------------------------------------
    const press = (a: MatyAction): void => {
        event('action', a.type);
        if (a.type === 'leave_question') { askQuestion(); return; }
        if (a.type === 'consent') {
            // "make the statue" before the consent to the photo comes as this button (MatyActions): the statue is made once the
            // consent is given, with the wish the button carried
            const wish = a.params?.wish;
            const then = a.params?.then === 'create' ? (): void => { driver?.act({ type: 'create', label: '', params: typeof wish === 'string' ? { wish } : {} }); } : undefined;
            askConsent(String(a.params?.which ?? 'photo'), then);
            return;
        }
        // another page of the site (a bust, a keychain, a map…): opened beside this one, so the statue here stays as it is.
        // The address is the site's own (MatyActions); only an address of this site is opened.
        if (a.type === 'tool') {
            const url = String(a.params?.url ?? '');
            if (!url.startsWith(`${window.location.origin}/`)) return;
            const link = document.createElement('a');
            link.href = url; link.target = '_blank'; link.rel = 'noopener';
            link.click();
            return;
        }
        // a ready question of the guide: sent as the visitor's own message
        if (a.type === 'ask') { void send(String(a.params?.text ?? a.label)); return; }
        // a colour she sets is seen on the model: the phone's page may pin it again
        if (a.type === 'set') document.documentElement.classList.remove('maty-shows');
        const done = driver?.act(a) ?? false;
        if (done && a.type === 'set') {
            const line = t('done.set');
            say(line);
            // "Nastaveno." is not the end: unless the page said something by itself meanwhile, the step it stands at comes back
            // under it with its button (after a new size: the sentence with the new price and "Objednat")
            window.setTimeout(() => { if (lastSaid === line) guide(true); }, 900);
        }
    };

    // ---- a message to the model -----------------------------------------------------------------------------------
    const failed = (): void => say(t('failed'), [{ type: 'leave_question', label: t('act.question') }]);
    const send = async (raw: string): Promise<void> => {
        const text = raw.trim();
        if (!text || busy) return;
        if (text.length > cfg.max) { say(t('too_long')); return; }
        mine(text);
        quick.hidden = true;
        busy = true;
        typing(true);
        const stall = stalled; stalled = false;
        try {
            const res = await fetch(cfg.urls.message, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ text, state: { ...(driver?.state() ?? {}), guide: kept.guide }, page: cfg.page, order: cfg.order, talk: kept.talk, stall, robot: robot() }) });
            const body = (await res.json().catch(() => null)) as { talk?: string | null; say?: string; actions?: MatyAction[] } | null;
            typing(false);
            if (!body || typeof body.say !== 'string' || body.say === '') { failed(); return; }
            if (body.talk) kept.talk = body.talk;
            say(body.say, Array.isArray(body.actions) ? body.actions : []);
        } catch {
            typing(false);
            failed();
        } finally {
            busy = false;
            save();
        }
    };

    // ---- the guide ------------------------------------------------------------------------------------------------
    const guide = (again = false): void => {
        if (!kept.opened || !driver || Date.now() < hush) return;
        const s = driver.step();
        if (!s || (!again && s.name === kept.guide)) return;
        if (s.consent) {
            const ask = driver.consent(s.consent);
            if (!ask || ask.given()) return;
            askConsent(s.consent, undefined, s.name);
            event('guide', s.name);
            return;
        }
        kept.guide = s.name;
        const last = log.lastElementChild as HTMLElement | null;
        // the same sentence is still the last line (the page was loaded again): only its buttons come back
        if (s.text === lastSaid && last?.classList.contains('maty-line-m')) { dropButtons(); buttons(last, s.actions); scrollDown(); } else say(s.text, s.actions, s.name);
        save();
        event('guide', s.name);
    };

    const ui: MatyUi = {
        cfg, t, say,
        guide,
        open: openPanel,
        isOpen,
        opened: () => kept.opened,
        point,
        askConsent,
        askQuestion,
        event,
        // her question about what stopped the visitor is one line more, not the end of the step: the buttons of the step it stands
        // at (or the consent that step asks) stay under it. Roman, 12 Dec 2026: after it the order page had no button left
        // and the guide never came to the terms and the payment.
        stall: (text: string) => {
            stalled = true;
            const s = driver?.step() ?? null;
            say(text, s && !s.consent ? s.actions : []);
            if (s?.consent && driver?.consent(s.consent)?.given() === false) askConsent(s.consent, undefined, s.name);
        },
    };
    driver = makeDriver(ui);
    if (!driver) { root.hidden = true; return; }

    // the talk so far (the visitor came from the figurine's page to the order, or reloaded): the lines without their buttons
    kept.guide = null;                   // a new page: the step it is at is said (or gets its buttons back) once the panel is open
    kept.lines.slice(-30).forEach((l) => row(l.w, l.t));
    lastSaid = [...kept.lines].reverse().find((l) => l.w === 'm')?.t ?? '';
    if (kept.lines.some((l) => l.w === 'u')) quick.hidden = true;

    bubble.addEventListener('click', () => openPanel('tap'));
    teaser.addEventListener('click', () => openPanel('teaser'));
    $('maty-close').addEventListener('click', closePanel);
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && isOpen() && panel.contains(document.activeElement)) closePanel(); });
    form.addEventListener('submit', (e) => { e.preventDefault(); const v = input.value; input.value = ''; void send(v); });
    quick.querySelectorAll<HTMLButtonElement>('[data-maty-quick]').forEach((b) => b.addEventListener('click', () => void send(b.textContent ?? '')));

    // one sentence beside the bubble after a while without any action, once a visit; it goes after some seconds or with the next action
    if (!kept.teased && !kept.opened) {
        let timer = 0;
        const acts = ['pointerdown', 'keydown', 'scroll', 'input'];
        const stop = (): void => { window.clearTimeout(timer); acts.forEach((ev) => window.removeEventListener(ev, again, true)); };
        const show = (): void => {
            stop();
            if (isOpen() || kept.opened || document.visibilityState === 'hidden') return;
            kept.teased = true; save();
            teaser.hidden = false;
            place();
            window.setTimeout(() => { teaser.hidden = true; placeSoon(); }, 12_000);
        };
        const again = (): void => { window.clearTimeout(timer); timer = window.setTimeout(show, cfg.teaserMs); };
        acts.forEach((ev) => window.addEventListener(ev, again, { capture: true, passive: true }));
        again();
    }

    // the window scrolled or resized, and a column of the page scrolled inside itself (the scroll of an element reaches the document only on its way down)
    window.addEventListener('resize', placeSoon, { passive: true });
    document.addEventListener('scroll', placeSoon, { capture: true, passive: true });
    if ('ResizeObserver' in window) new ResizeObserver(placeSoon).observe(document.body);
    if (!kept.seen.includes(cfg.page)) { kept.seen.push(cfg.page); save(); event('seen'); }
    if (kept.open) { kept.open = false; openPanel('kept'); } else placeSoon();
    root.dataset.ready = '1';
}
