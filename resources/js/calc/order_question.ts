/**
 * "Proč zatím neobjednáváte?" under the price of an unpaid order (resources/views/partials/order_question.blade.php; Roman, 8 Dec 2026).
 * farm.ts says when the price is on the page (orderQuestionPriceShown) and when the order is no longer the customer's to decide
 * (orderQuestionStop: paid, sent to the gateway). 25 s after the first price the bar opens in the page, nothing over it; one tap
 * sends the reason (POST /api/exit, trigger `question`), "Něco jiného" lets words follow with the answer's ref. Closing it sends
 * `closed`, so neither this browser (localStorage) nor the server (ExitAnswer::questionDone) asks again on that order. A browser
 * driven by a script (webdriver) is never asked; the staff never get the bar from the server.
 */
const DELAY_MS = 25_000;
const KEY = 'oq_done:';

let timer = 0;
let stopped = false;

const box = (): HTMLElement | null => document.getElementById('order-question');

const done = (el: HTMLElement): boolean => {
    try { return localStorage.getItem(KEY + (el.dataset.order ?? '')) !== null; } catch { return false; }
};

const remember = (el: HTMLElement): void => {
    try { localStorage.setItem(KEY + (el.dataset.order ?? ''), String(Date.now())); } catch { /* a private window: the server remembers */ }
};

const step = (): void => {
    const body = new URLSearchParams({ tool: 'order', step: 'oq_seen' });
    try { if (navigator.sendBeacon?.('/api/step', body)) return; } catch { /* fall through to fetch */ }
    void fetch('/api/step', { method: 'POST', body, keepalive: true, credentials: 'same-origin' }).catch(() => undefined);
};

/** The price is on the page of an unpaid order: the bar opens 25 s later (once a page, never twice). */
export function orderQuestionPriceShown(): void {
    const el = box();
    if (!el || timer || stopped || (navigator as Navigator & { webdriver?: boolean }).webdriver || done(el)) return;
    timer = window.setTimeout(() => open(el), DELAY_MS);
}

/** The order went on (paid, on its way to the gateway) or is no longer unpaid: nothing is asked, an open bar goes. */
export function orderQuestionStop(): void {
    stopped = true;
    window.clearTimeout(timer);
    const el = box();
    if (el && !el.hidden && !el.dataset.answered) el.hidden = true;
}

/** Maty's panel is open (resources/js/site/maty.ts): she goes through the order with the customer, the bar does not ask beside her. */
const matyOpen = (): boolean => { const p = document.getElementById('maty-panel'); return !!p && !p.hidden; };
document.addEventListener('mp:maty', (e) => {
    const el = box();
    if (!el || el.dataset.answered) return;
    if ((e as CustomEvent<{ open: boolean }>).detail?.open) { if (!el.hidden) { el.hidden = true; el.dataset.matyHid = '1'; } } else if (el.dataset.matyHid && !stopped) { delete el.dataset.matyHid; el.hidden = false; }
});

function open(el: HTMLElement): void {
    if (stopped || done(el)) return;
    // while Maty's panel is open the bar waits; it is tried again later, and comes when she is closed
    if (matyOpen()) { timer = window.setTimeout(() => open(el), 5000); return; }
    const opened = Date.now();
    let ref: string | null = null;
    let reason = '';
    const send = async (text?: string): Promise<void> => {
        const body = { reason, page: 'order', trigger: 'question', order: el.dataset.order || null, ms: Math.min(3_600_000, Date.now() - opened + DELAY_MS), ref, text: text || null };
        try {
            const r = await fetch(el.dataset.url!, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
            if (r.ok) ref = ((await r.json()) as { ref: string | null }).ref ?? ref;
        } catch { /* the answer is lost; the customer is not bothered with it */ }
    };
    const ask = el.querySelector<HTMLElement>('[data-oq-ask]')!;
    const more = el.querySelector<HTMLFormElement>('[data-oq-more]')!;
    const sent = el.querySelector<HTMLElement>('[data-oq-sent]')!;
    let first: Promise<void> = Promise.resolve();

    el.querySelectorAll<HTMLButtonElement>('[data-oq-reason]').forEach((b) => b.addEventListener('click', () => {
        reason = b.dataset.oqReason!;
        el.dataset.answered = '1';
        remember(el);
        ask.hidden = true;
        first = send();
        if (reason === 'other') {
            more.hidden = false;
            more.querySelector('input')?.focus();
        } else {
            sent.hidden = false;
            window.setTimeout(() => { el.hidden = true; }, 2500);
        }
    }));
    more.addEventListener('submit', (e) => {
        e.preventDefault();
        const text = more.querySelector('input')!.value.trim();
        more.hidden = true;
        sent.hidden = false;
        // the words join the answer the tap made (its ref), so they wait for it
        void first.then(() => (text ? send(text) : undefined));
        window.setTimeout(() => { el.hidden = true; }, 2500);
    });
    el.querySelector<HTMLElement>('[data-oq-close]')!.addEventListener('click', () => {
        el.hidden = true;
        if (el.dataset.answered) return;
        el.dataset.answered = '1';
        remember(el);
        reason = 'closed';
        void send();
    });

    el.hidden = false;
    step();
}
