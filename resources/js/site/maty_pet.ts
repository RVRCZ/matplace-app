/**
 * Maty on the pet figurine's page (/tools/pet-figurine): what the page is at, read from its own controls and from what
 * figure.ts tells (the document event `mp:figure`), the guide's fixed sentences for each step, and the buttons, which do
 * what the visitor's own tap on the page's control would do, bring that control into view and frame it for a moment.
 * The colours of a figurine are not chosen here but on the order's page (maty_order.ts).
 */
import type { ConsentAsk, GuideStep, MatyAction, MatyDriver, MatyUi } from './maty';

interface FigureNews { step: string; code?: string; text?: string; ticket?: string | null; rechecked?: boolean }

export function petDriver(ui: MatyUi): MatyDriver | null {
    const form = document.getElementById('figure-form') as HTMLFormElement | null;
    const photo = document.getElementById('figure-photo') as HTMLInputElement | null;
    if (!form || !photo) return null;
    const { t } = ui;
    const el = <T extends HTMLElement>(id: string) => document.getElementById(id) as T | null;
    const seen = (e: HTMLElement | null): e is HTMLElement => !!e && e.offsetParent !== null;
    const size = el<HTMLInputElement>('figure-size');
    const box = el<HTMLInputElement>('figure-consent');
    const nameInput = (): HTMLInputElement | null => form.querySelector<HTMLInputElement>('input[name="pedestal_name"]');
    const act = (type: string, label: string, params?: Record<string, unknown>): MatyAction => ({ type, label, params });

    let sending = false;                 // the photo is on its way and being checked: no figurine is being made yet
    let making = false;
    let ready = false;
    let failed = false;
    let limit = false;
    let priced = false;                  // after "here it is": the sentence with the price and the way to the order
    let priceTimer = 0;
    let refusal: { code: string; ticket: string | null } | null = null;

    const hasPhoto = (): boolean => !!photo.files?.length;
    const consentGiven = (): boolean => !!box?.checked;
    const withOwner = (): boolean => form.querySelector<HTMLInputElement>('input[name="with_person"]:checked')?.value === '1';
    const checked = (name: string): string | null => form.querySelector<HTMLInputElement>(`input[name="${name}"]:checked`)?.value ?? null;
    const price = (): string => {
        const host = el('figure-price');
        const shown = host?.querySelector<HTMLElement>('[data-price-text]');
        if (!host || !seen(host) || !shown) return '';
        const [pre, post] = (host.dataset.label ?? ':price').split(':price');
        const text = (shown.textContent ?? '').trim();
        return text.startsWith(pre) && text.endsWith(post ?? '') ? text.slice(pre.length, text.length - (post ?? '').length).trim() : text;
    };
    const shipping = (): string => { const s = el('tool-go-shipping'); return s && !s.hidden ? (s.dataset.from ?? '').trim() : ''; };
    const sizeText = (): string => `${(Number(size?.value ?? 0) / 10).toLocaleString(ui.cfg.locale)} cm`;

    const shown = (): Record<string, HTMLElement | null> => ({
        name: nameInput(),
        second_line: form.querySelector<HTMLInputElement>('input[name="pedestal_dedication"]'),
        size,
        wish: form.querySelector<HTMLTextAreaElement>('textarea[name="wish"]'),
        look: el('figure-look'),
    });
    const state = (): Record<string, unknown> => ({
        has_photo: hasPhoto(),
        last_refusal: refusal?.code ?? null,
        recheck: !!refusal?.ticket,
        making: making || sending,
        statue_ready: ready,
        failed,
        limit_reached: limit,
        consent_photo: consentGiven(),
        values: { size_mm: Number(size?.value ?? 0) || null, style: checked('style'), base: checked('pedestal'), name: nameInput()?.value ?? '', name_side: form.querySelector<HTMLSelectElement>('select[name="name_side"]')?.value ?? null },
        price: price(),
        delivery_from: shipping(),
        // the controls a "show" button may bring into view, of those on the page right now (MatyActions::SHOW)
        controls: Object.entries(shown()).filter(([, e]) => seen(e)).map(([name]) => name),
    });

    const step = (): GuideStep | null => {
        if (sending) return null;        // the page's own progress says it; her next word comes with the answer
        if (making) return { name: 'wait', text: t('guide.wait'), actions: [] };
        if (ready) {
            if (!priced) return { name: 'ready', text: t('guide.ready'), actions: [act('focus_name', t('act.name')), act('focus_size', t('act.size'))] };
            // a closed farm takes no order and the page shows no price (PricesShown): said plainly, with the way to a person
            if (ui.cfg.farm === 'closed') return { name: 'closed', text: t('guide.closed'), actions: [act('leave_question', t('act.question'))] };
            const p = price();
            return { name: 'price', text: p ? t('guide.price', { size: sizeText(), price: p, shipping: shipping() }).replace(/\s+\./, '.') : t('guide.price.plain', { size: sizeText() }), actions: [act('order', t('act.order'))] };
        }
        if (refusal) return null;        // the refusal's own line is the last word until another photo comes
        if (limit) return { name: 'limit', text: t('guide.limit'), actions: [] };
        if (failed) return { name: 'failed', text: t('guide.failed'), actions: [act('pick_photo', t('act.pick_other'))] };
        if (!hasPhoto()) return { name: 'photo', text: t('guide.photo'), actions: [act('pick_photo', t('act.pick_photo'))] };
        return { name: 'create', text: t('guide.create'), actions: [act('create', t('create'))] };
    };

    // the page's own button for a thing: the one in the photo dialog while it shows, else the panel's
    const pickButton = (): HTMLElement | null => [el('figure-drop-pick'), form.querySelector<HTMLElement>(`label[for="${photo.id}"]`), photo.closest('label')].find(seen) ?? null;
    const createButton = (): HTMLElement | null => [el('figure-create'), el('figure-submit')].find(seen) ?? null;
    const orderButton = (): HTMLElement | null => [el('tool-go'), document.querySelector<HTMLElement>('[data-action-bar][data-for="tool-go"] [data-bar-button]')].find(seen) ?? null;
    const fire = (target: HTMLElement, ...names: string[]): void => names.forEach((n) => target.dispatchEvent(new Event(n, { bubbles: true })));

    // a wish (what should differ from the photo) goes into the page's own field first, so the visitor sees it and the page sends it
    const create = (wish?: unknown): void => {
        const field = form.querySelector<HTMLTextAreaElement>('textarea[name="wish"]');
        if (typeof wish === 'string' && wish.trim() !== '' && field) { field.value = wish.trim().slice(0, field.maxLength > 0 ? field.maxLength : 300); fire(field, 'input', 'change'); }
        ui.point(createButton());
        form.requestSubmit();
    };
    const set = (p: Record<string, unknown>): boolean => {
        let first: HTMLElement | null = null;
        let base = false;
        const touch = (target: HTMLElement | null): void => { first ??= target; };
        if (typeof p.size_mm === 'number' && size) { size.value = String(p.size_mm); fire(size, 'input', 'change'); touch(size); }
        for (const [key, field] of [['style', 'style'], ['base', 'pedestal']] as const) {
            const radio = typeof p[key] === 'string' ? form.querySelector<HTMLInputElement>(`input[name="${field}"][value="${CSS.escape(String(p[key]))}"]`) : null;
            if (radio && !radio.disabled) { radio.checked = true; fire(radio, 'input', 'change'); touch(radio.closest('label') ?? radio); base ||= key === 'base'; }
        }
        const name = nameInput();
        if (typeof p.name === 'string' && name) { name.value = p.name.slice(0, name.maxLength > 0 ? name.maxLength : 24); fire(name, 'input', 'change'); touch(name); base = true; }
        const side = form.querySelector<HTMLSelectElement>('select[name="name_side"]');
        if (typeof p.name_side === 'string' && side && [...side.options].some((o) => o.value === p.name_side)) { side.value = p.name_side; fire(side, 'input', 'change'); touch(side); base = true; }
        if (!first) return false;
        ui.point(first);
        // the figurine on the stage gets the new base or name the way the page's own "use the changes" does (no new figurine is made)
        if (ready && base) window.setTimeout(() => { const again = el<HTMLButtonElement>('figure-rebase'); if (again && !again.disabled) again.click(); }, 150);
        return true;
    };

    const actOn = (a: MatyAction): boolean => {
        const p = a.params ?? {};
        switch (a.type) {
            case 'pick_photo': { ui.point(pickButton()); photo.click(); return true; }
            case 'create':
                if (!hasPhoto()) { ui.point(pickButton()); return false; }
                if (!consentGiven()) { ui.askConsent('photo', () => create(p.wish)); return true; }
                create(p.wish);
                return true;
            case 'recheck_photo':
                if (!refusal?.ticket || !hasPhoto()) return false;
                form.dataset.recheck = refusal.ticket;
                refusal = { code: refusal.code, ticket: null };
                ui.say(t('recheck.working'));
                if (!consentGiven()) { ui.askConsent('photo', () => form.requestSubmit()); return true; }
                form.requestSubmit();
                return true;
            case 'order': { const go = el<HTMLButtonElement>('tool-go'); ui.point(orderButton()); if (!go || go.disabled) return false; go.click(); return true; }
            case 'set': return set(p);
            case 'show': {
                // only brought into view and framed: the visitor writes or chooses there himself
                const at = shown()[String(p.what ?? '')] ?? null;
                if (!seen(at)) return false;
                ui.point(at);
                if (at.matches('input, textarea')) at.focus({ preventScroll: true });
                return true;
            }
            case 'focus_name': { const n = nameInput(); ui.point(n); n?.focus({ preventScroll: true }); soonPrice(); return !!n; }
            case 'focus_size': { ui.point(size); size?.focus({ preventScroll: true }); soonPrice(); return !!size; }
            default: return false;
        }
    };

    const consent = (which: string): ConsentAsk | null => {
        if (which !== 'photo' || !box) return null;
        const label = [...document.querySelectorAll<HTMLElement>(`[data-consent="${withOwner() ? '1' : '0'}"]`)].map((s) => (s.textContent ?? '').trim()).find(Boolean) ?? '';
        if (!label) return null;
        return {
            which, lead: t('guide.consent'), label, link: ui.cfg.privacy, given: consentGiven,
            give: (version: string) => {
                // the page's own boxes are ticked, as by the visitor's hand (figure.ts keeps the tick for the visit)
                [box, el<HTMLInputElement>('figure-drop-consent')].forEach((b) => { if (b && !b.checked) { b.checked = true; fire(b, 'change'); } });
                form.dataset.consentVia = 'maty';
                form.dataset.consentVersion = version;
            },
        };
    };

    const soonPrice = (): void => {
        if (!ready || priced) return;
        window.clearTimeout(priceTimer);
        priceTimer = window.setTimeout(() => { priced = true; ui.guide(); }, 15_000);
    };
    form.addEventListener('change', () => { if (ready && !priced && !making) { priced = true; window.clearTimeout(priceTimer); window.setTimeout(() => ui.guide(), 400); } else ui.guide(); });

    document.addEventListener('mp:figure', (e) => {
        const d = (e as CustomEvent<FigureNews>).detail;
        switch (d.step) {
            case 'photo': case 'photo_off': refusal = null; failed = false; break;
            case 'sent': sending = true; failed = false; refusal = null; break;
            case 'working': sending = false; making = true; failed = false; refusal = null; break;
            case 'ready': sending = false; making = false; ready = true; failed = false; refusal = null; soonPrice(); break;
            case 'limit': sending = false; making = false; limit = true; break;
            case 'refused': {
                // the one time the panel opens by itself: the sentence of the refusal and the ways on
                sending = false; making = false; failed = false;
                refusal = { code: d.code ?? 'unknown', ticket: d.ticket ?? null };
                const again = refusal.ticket ? [act('recheck_photo', t('act.recheck'))] : (d.rechecked ? [act('leave_question', t('act.question'))] : []);
                ui.open('refused');
                ui.say(`${d.rechecked ? `${t('recheck.refused')} ` : ''}${d.text ?? ''}`.trim(), [act('pick_photo', t('act.pick_other')), ...again], 'refused');
                ui.event('guide', 'refused');
                return;
            }
            case 'refusal':
                // anything else that stopped a figurine: only a model that did not come out is the guide's "let us try another photo"
                // (a missing field, the limit of tries a minute or a lost connection have the page's own box and no step of hers)
                failed = ['failed', 'unfit', 'not_prepared', 'refused'].includes(d.code ?? '');
                limit ||= ['limit', 'global_limit', 'credit'].includes(d.code ?? '');
                sending = false; making = false;
                break;
            default: return;
        }
        // the page's script finishes its own work first
        window.setTimeout(() => ui.guide(), 50);
    });
    photo.addEventListener('change', () => window.setTimeout(() => ui.guide(), 50));

    return {
        state, step, act: actOn, consent,
        guards: () => [el('figure-drop-pick'), el('figure-create'), el('figure-submit'), el('figure-price'), el('tool-go'), el('figure-drop-go'), el('figure-drop-thumbs'), el('figure-drop-more'), el('figure-rebase'),
            document.querySelector<HTMLElement>('[data-action-bar]'), el('tool-download')],
    };
}
