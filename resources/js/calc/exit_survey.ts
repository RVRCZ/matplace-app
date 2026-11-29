/**
 * "Why are you leaving?" (Roman, 29 Nov 2026): the admin's stream shows where visitors leave, not why. On a tool's page
 * and on an unpaid order (resources/views/partials/exit_survey.blade.php) a visitor about to leave is asked once:
 *   - a computer: the pointer leaves the page upwards (to the tabs, the address, the cross),
 *   - a phone: the page comes back after being put away, or nothing was touched for a minute.
 * One click on a reason sends it (POST /api/exit); words may follow. Asked at most once in 30 days in a browser, never
 * in the first seconds, never over another window, never after the visitor went on to the order or the payment, and not
 * while a model or a price is being made, by any of the three ways (the wait is not leaving; exitBusy and the steps). Shown / skipped are steps of the page (/api/step).
 */
const KEY = 'exit_asked';
const DAYS = 30;
const MIN_OPEN_MS = 12_000;     // a visitor who leaves sooner saw nothing to judge
const IDLE_MS = 60_000;
const AWAY_MS = 4_000;
// the page works and the visitor waits: a model up to ten minutes (until it is shown or fails), a price three
const BUSY: Record<string, number> = { create: 600_000, o_slice: 180_000 };
const END = ['shown', 'error', 'rejected', 'limit'];

let stage = 'opened';
let busyUntil = 0;
let done = false;
let working = false;

/** The pages' own steps (figure.ts, farm.ts) tell how far the visitor is; sent with the answer. */
export function exitStage(name: string): void {
    if (name.startsWith('exit_') || name.endsWith('_left')) return;
    stage = name;
    if (BUSY[name]) busyUntil = Date.now() + BUSY[name];
    else if (END.includes(name)) busyUntil = 0;
}

/** The page itself makes the visitor wait (a model is being made, an order is being sliced): nothing is asked meanwhile. */
export function exitBusy(on: boolean): void { working = on; if (!on) busyUntil = 0; }

/** The visitor went on (to the order, to the payment): leaving this page is no loss, nothing is asked. */
export function exitDone(): void { done = true; }

const asked = (): boolean => {
    try { return Date.now() - Number(localStorage.getItem(KEY) || 0) < DAYS * 86_400_000; } catch { return false; }
};

export function bootExitSurvey(): void {
    const d = document.getElementById('exit-survey') as HTMLDialogElement | null;
    if (!d || typeof d.showModal !== 'function' || (navigator as Navigator & { webdriver?: boolean }).webdriver || asked()) return;
    const page = d.dataset.page || 'page';
    const opened = Date.now();
    let shown = false;
    let answered = false;
    let ref: string | null = null;
    let reason = '';

    const step = (name: string): void => {
        const body = new URLSearchParams({ tool: page, step: name });
        try { if (navigator.sendBeacon?.('/api/step', body)) return; } catch { /* fall through to fetch */ }
        void fetch('/api/step', { method: 'POST', body, keepalive: true, credentials: 'same-origin' }).catch(() => undefined);
    };
    const send = async (text?: string): Promise<void> => {
        const body = { reason, page, step: /^[a-z][a-z0-9_-]{0,23}$/.test(stage) ? stage : null, trigger: d.dataset.trigger || null, ms: Math.min(3_600_000, Date.now() - opened), order: d.dataset.order || null, ref, text: text || null };
        try {
            const r = await fetch(d.dataset.url!, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
            if (r.ok) ref = ((await r.json()) as { ref: string | null }).ref ?? ref;
        } catch { /* the answer is lost; the visitor is not bothered with it */ }
    };
    const open = (trigger: string): void => {
        if (shown || done || working || Date.now() < busyUntil || asked() || Date.now() - opened < MIN_OPEN_MS || document.hidden || document.querySelector('dialog[open]')) return;
        shown = true;
        try { localStorage.setItem(KEY, String(Date.now())); } catch { /* a private window: asked once a page then */ }
        d.dataset.trigger = trigger;
        d.showModal();
        step('exit_seen');
    };

    let first: Promise<void> = Promise.resolve();
    d.querySelectorAll<HTMLButtonElement>('[data-exit-reason]').forEach((b) => b.addEventListener('click', () => {
        reason = b.dataset.exitReason!;
        answered = true;
        d.querySelector<HTMLElement>('[data-exit-ask]')!.hidden = true;
        d.querySelector<HTMLElement>('[data-exit-more]')!.hidden = false;
        d.querySelector<HTMLTextAreaElement>('textarea')?.focus();
        first = send();
    }));
    d.querySelector<HTMLFormElement>('[data-exit-more]')!.addEventListener('submit', (e) => {
        e.preventDefault();
        const text = d.querySelector<HTMLTextAreaElement>('textarea')!.value.trim();
        (e.currentTarget as HTMLElement).hidden = true;
        d.querySelector<HTMLElement>('[data-exit-sent]')!.hidden = false;
        // the words go to the answer the click made (its ref), so they wait for it
        void first.then(() => (text ? send(text) : undefined)).then(() => window.setTimeout(() => d.close(), 1200));
    });
    d.querySelectorAll<HTMLElement>('[data-exit-close]').forEach((b) => b.addEventListener('click', () => d.close()));
    d.addEventListener('click', (e) => { if (e.target === d) d.close(); });   // a click on the backdrop
    d.addEventListener('close', () => { if (!answered) step('exit_skip'); });

    // a computer: the pointer goes up out of the page
    document.documentElement.addEventListener('mouseleave', (e) => { if (e.clientY <= 0) open('mouse'); });
    // a phone: the page was put away and came back
    let hiddenAt = 0;
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) { hiddenAt = Date.now(); return; }
        if (hiddenAt && Date.now() - hiddenAt >= AWAY_MS && Date.now() >= busyUntil) window.setTimeout(() => open('return'), 600);
    });
    // nothing touched for a minute (not while the page itself makes the visitor wait)
    let last = Date.now();
    const touched = (): void => { last = Date.now(); };
    ['pointerdown', 'keydown', 'scroll', 'touchstart', 'pointermove'].forEach((n) => window.addEventListener(n, touched, { passive: true, capture: true }));
    window.setInterval(() => { if (!shown && Date.now() - last >= IDLE_MS && Date.now() >= busyUntil) open('idle'); }, 5_000);
}
