/**
 * Maty on the page of an unpaid order of a pet figurine (resources/views/farm/order.blade.php, docs/AN.md §30.3). She goes
 * on with the talk of the figurine's page and leads through what the order still waits for: the colour, the delivery, the
 * e-mail, the terms, the pay button. What is missing is not guessed here: the page's own script says it (farm.ts,
 * window.MP_ORDER_GUIDE.blocker, the very check its pay button uses), everything else is read from the page's controls.
 *
 * Her buttons press the page's own controls (a colour, a way of delivery), or only bring a control into view and frame it.
 * "Zaplatit" never pays: it shows the page's button, the customer presses that himself. The two consents are given only
 * by the tap on the button that carries the wording of the page's box; the one to the video is voluntary and asked once.
 */
import type { ConsentAsk, GuideStep, MatyAction, MatyDriver, MatyUi } from './maty';

interface Bridge { status(): string; priced(): boolean; blocker(): { el: HTMLElement | null; text: string } | null }
interface Colour { code: string; name: string; short: string; on: boolean; el: HTMLButtonElement }

const ROLES = ['statue', 'base', 'name'] as const;
type Role = (typeof ROLES)[number];
const PARAM: Record<Role, string> = { statue: 'color', base: 'base_color', name: 'name_color' };

export function orderDriver(ui: MatyUi): MatyDriver | null {
    const bridge = (): Bridge | null => (window as unknown as { MP_ORDER_GUIDE?: Bridge }).MP_ORDER_GUIDE ?? null;
    const root = document.getElementById('farm-order');
    if (!root || !ui.cfg.order) return null;
    const { t } = ui;
    const el = <T extends HTMLElement>(id: string) => document.getElementById(id) as T | null;
    const seen = (e: HTMLElement | null): e is HTMLElement => !!e && !e.classList.contains('hidden') && e.getClientRects().length > 0;
    const text = (id: string): string => { const e = el(id); return seen(e) ? (e.textContent ?? '').replace(/\s+/g, ' ').trim() : ''; };
    const act = (type: string, label: string, params?: Record<string, unknown>): MatyAction => ({ type, label, params });
    const terms = (): HTMLInputElement | null => el<HTMLInputElement>('farm-terms');
    const video = (): HTMLInputElement | null => el<HTMLInputElement>('farm-video-consent');
    const wording = (box: HTMLInputElement | null): string => (box?.closest('label')?.querySelector('span')?.textContent ?? '').replace(/\s+/g, ' ').trim();

    // what this visit already went through on this order (the tab's own memory, like the talk)
    const KEY = `mp_maty_order:${ui.cfg.order}`;
    let kept: { colour: boolean; video: boolean; stalled: boolean } = { colour: false, video: false, stalled: false };
    try { kept = { ...kept, ...(JSON.parse(sessionStorage.getItem(KEY) ?? '{}') as Partial<typeof kept>) }; } catch { /* a private window */ }
    const save = (): void => { try { sessionStorage.setItem(KEY, JSON.stringify(kept)); } catch { /* nothing to keep it in */ } };

    // ---- the colours the page offers, by their role ---------------------------------------------------------------
    // a figurine painted by its parts has a row for each part (the figure, the base, the name); otherwise one list of colours
    const colours = (role: Role): Colour[] => {
        const rows = [...document.querySelectorAll<HTMLButtonElement>('#farm-material button[data-row][data-colour]')];
        // which row is the figure's is said by the row's own label ("Figura", "Podstavec", "Nápis": the page's words, handed over
        // in `partWords`), not by its place: the first row is the colour printed first, and that is the base as often as the
        // figure (Roman, 12 Dec 2026: "uvádí barvu jen podstavce" for a brass statue on a black base). Rows without those
        // labels are read by their place as before.
        const words = (ui.cfg.partWords ?? {}) as Partial<Record<Role, string>>;
        const rowOf = (b: HTMLElement): string => b.closest('[role="radiogroup"]')?.getAttribute('aria-label') ?? '';
        const labelled = rows.some((b) => Object.values(words).includes(rowOf(b)));
        const mine = (b: HTMLButtonElement): boolean => (labelled ? rowOf(b) === words[role] : b.dataset.row === (role === 'statue' ? 'main' : role === 'base' ? '0' : '1'));
        const list = rows.length
            ? rows.filter(mine).map((b) => ({ b, code: `c${b.dataset.colour}` }))
            : role === 'statue' ? [...document.querySelectorAll<HTMLButtonElement>('#farm-colors button[data-slot][role="radio"]')].map((b) => ({ b, code: `s${b.dataset.slot}` })) : [];
        return list.filter(({ b }) => !b.disabled && b.getAttribute('aria-disabled') !== 'true').map(({ b, code }) => ({
            code, el: b, on: b.getAttribute('aria-checked') === 'true',
            name: (b.getAttribute('aria-label') ?? b.title ?? b.textContent ?? '').replace(/\s+/g, ' ').trim().slice(0, 40),
            // the colour's name without its material ("mosazná zlatá"), for a sentence that names two colours
            short: ((b.title.includes(' · ') ? b.title.split(' · ')[0] : '') || (b.getAttribute('aria-label') ?? b.title ?? b.textContent ?? '')).replace(/\s+/g, ' ').trim().slice(0, 40),
        }));
    };
    const coloursState = (): Record<string, unknown> => {
        const out: Record<string, unknown> = {};
        for (const role of ROLES) {
            const list = colours(role);
            if (list.length) out[role] = { chosen: list.find((c) => c.on)?.code ?? null, offered: list.slice(0, 40).map(({ code, name }) => ({ code, name })) };
        }
        return out;
    };
    const ways = (): HTMLButtonElement[] => [...document.querySelectorAll<HTMLButtonElement>('#farm-delivery .seg')].filter((b) => !b.classList.contains('hidden'));

    // what the delivery still waits for, by the field the page's own check points at: the way, the pickup point, a line
    // of the address or of the contact; null = nothing (or the page waits for something else first)
    const needs = (): string | null => {
        const at = bridge()?.blocker()?.el ?? null;
        if (!at || ['farm-email', 'farm-terms', 'farm-material', 'farm-reslice', 'farm-recolor'].includes(at.id)) return null;
        return at.id === 'farm-delivery' ? 'way' : at.id === 'farm-point' ? 'point' : 'address';
    };

    const status = (): string => bridge()?.status() ?? '';
    // the farm is closed and this order would only wait (Maty::farm): she does not lead towards the payment
    const closed = ui.cfg.farm === 'closed';
    // paused (or closed): the page's own sentence about when the print starts, said before the way to the pay button
    const hold = typeof ui.cfg.farmLine === 'string' ? ui.cfg.farmLine : '';
    // the page offers no colour at all (no printer is ready; farm.ts says so where the colours would be): nothing to choose
    const noColour = (): boolean => ['awaiting_choices', 'sliced'].includes(status()) && colours('statue').length === 0;
    let emptySince = 0;
    const state = (): Record<string, unknown> => {
        const b = bridge();
        const st = status();
        return {
            order_state: st,
            calculating: st === 'uploaded',
            failed: st === 'failed',
            can_pay: !!b && ['awaiting_choices', 'sliced'].includes(st) && b.priced() && b.blocker() === null,
            // the page knows the way back to the statue's own page (the name, the base, the size are changed there)
            statue_page: typeof ui.cfg.statueUrl === 'string' && ui.cfg.statueUrl !== '',
            price: text('farm-price'),
            delivery_price: text('farm-shipping-line'),
            total: text('farm-total-line') || text('farm-pay-total'),
            print_time: text('farm-time'),
            arrival: text('farm-tl-delivery'),
            colors: coloursState(),
            colour_unavailable: noColour(),
            delivery: { chosen: ways().find((w) => w.classList.contains('seg-on'))?.dataset.value ?? null, offered: ways().map((w) => w.dataset.value), country: el<HTMLSelectElement>('farm-country')?.value || null, needs: needs() },
            email_filled: !el('farm-email') || el<HTMLInputElement>('farm-email')!.checkValidity(),
            consent_terms: !!terms()?.checked,
            consent_video: !!video()?.checked,
            coat: typeof ui.cfg.coat === 'string' ? ui.cfg.coat : null,
            // the controls a "show" button may bring into view, of those on the page right now (MatyActions::SHOW)
            controls: Object.entries({ colors: el('farm-material'), delivery: el('farm-delivery'), email: el('farm-email'), code: el('farm-promo-code'), terms: terms(), video: video() })
                .filter(([, e]) => seen(e)).map(([name]) => name),
        };
    };

    // ---- the guide ------------------------------------------------------------------------------------------------
    // The delivery waits for one of three things, and each is said by its own name with a button that does it (Roman,
    // 12 Dec 2026: "je tam cyklus s dopravou": with Zásilkovna already chosen and only the pickup point missing she kept
    // saying "vyberte dopravu" with a button that showed the choice again). The way itself; the pickup point (the button
    // opens the page's own picker); a line of the address or of the contact (the button goes to the first empty one).
    const deliveryStep = (at: HTMLElement): GuideStep => {
        if (at.id === 'farm-delivery') return { name: 'o_delivery', text: t('guide.o_delivery'), actions: [act('show', t('act.delivery'), { what: 'delivery' })] };
        if (at.id === 'farm-point') return { name: 'o_point', text: t('guide.o_point'), actions: [act('show', t('act.point'), { what: 'point' })] };
        return { name: 'o_address', text: t('guide.o_address'), actions: [act('show', t('act.address'), { what: 'delivery' })] };
    };
    const step = (): GuideStep | null => {
        const b = bridge();
        if (!b) return null;
        const st = b.status();
        if (st === 'failed') return { name: 'o_failed', text: t('guide.o_failed'), actions: [act('leave_question', t('act.question'))] };
        if (st === 'uploaded') return { name: 'o_wait', text: t('guide.o_wait'), actions: [] };
        if (!['awaiting_choices', 'sliced'].includes(st)) return null;
        const person = [act('leave_question', t('act.question'))];
        if (closed) return { name: 'o_closed', text: t('guide.o_closed'), actions: person };
        if (noColour()) {
            // the page may still be drawing its colours: said only once they have stayed away for a while
            emptySince ||= Date.now();
            return Date.now() - emptySince < 2500 ? null : { name: 'o_nocolor', text: t('guide.o_nocolor'), actions: person };
        }
        emptySince = 0;
        const recalc: GuideStep = { name: 'o_recalc', text: t('guide.o_recalc'), actions: [act('show', t('act.recalc'), { what: 'recalc' })] };
        if (!b.priced()) return seen(el('farm-slice-start')) ? recalc : null;
        const miss = b.blocker();
        const at = miss?.el ?? null;
        if (miss && !at) return null;                    // a price on its way: the step said last stays
        const pick: GuideStep = { name: 'o_color', text: t('guide.o_color.pick'), actions: [act('show', t('act.show_colors'), { what: 'colors' }), act('ask', t('act.ask_color'), { text: t('q.color') })] };
        if (at?.id === 'farm-reslice' || at?.id === 'farm-recolor') return recalc;
        // colours are chosen, but the page cannot print them together (its own sentence says what to change)
        if (at?.id === 'farm-material') return miss?.text && colours('statue').some((c) => c.on) ? { name: 'o_color', text: miss.text, actions: [act('show', t('act.show_colors'), { what: 'colors' })] } : pick;
        // the colour the order came with: said once, with the way to another one
        if (!kept.colour) {
            const now = colours('statue').find((c) => c.on);
            if (!now) return pick;
            // a statue on a base of another colour: both are said, each by its name
            const base = colours('base').find((c) => c.on);
            const said = base && base.code !== now.code ? t('guide.o_color.both', { color: now.short, base: base.short }) : t('guide.o_color', { color: now.name });
            return { name: 'o_color', text: said, actions: [act('keep_color', t('act.keep_color')), act('ask', t('act.ask_color'), { text: t('q.color') })] };
        }
        if (at?.id === 'farm-email') return { name: 'o_email', text: t('guide.o_email'), actions: [act('show', t('act.email'), { what: 'email' })] };
        if (at?.id === 'farm-terms') return { name: 'o_terms', text: t('guide.o_terms'), actions: [], consent: 'terms' };
        if (at) return deliveryStep(at);
        if (video() && !video()!.checked && !kept.video) return { name: 'o_video', text: t('guide.o_video'), actions: [], consent: 'video' };
        return { name: 'o_pay', text: hold ? t('guide.o_pay.hold', { line: hold }) : t('guide.o_pay'), actions: [act('pay', t('act.pay'))] };
    };

    const show = (what: string): boolean => {
        const b = bridge();
        if (what === 'point') {
            // the page's own button of the picker, pressed for the customer: the map of the pickup points opens
            const box = el('farm-point');
            if (!seen(box)) return show('delivery');
            ui.point(box);
            const choose = box.querySelector<HTMLButtonElement>('[data-pickup="choose"]');
            if (choose) window.setTimeout(() => choose.click(), 350);
            return true;
        }
        const box = (b: HTMLInputElement | null): HTMLElement | null => (b?.closest('label') as HTMLElement | null) ?? b;
        const target = what === 'colors' ? el('farm-material')
            : what === 'code' ? el('farm-promo-code')
            : what === 'terms' ? box(terms())
            : what === 'video' ? box(video())
            : what === 'email' ? el('farm-email')
                : what === 'recalc' ? [el('farm-reslice'), el('farm-recolor'), el('farm-slice-start')].find(seen) ?? null
                    : what === 'delivery' ? (b?.blocker()?.el && !['farm-email', 'farm-terms', 'farm-material'].includes(b.blocker()!.el!.id) ? b.blocker()!.el : el('farm-delivery'))
                        : null;
        if (!target) return false;
        ui.point(target);
        if (target.matches('input, select, textarea')) target.focus({ preventScroll: true });
        return true;
    };

    const press = (action: MatyAction): boolean => {
        const p = action.params ?? {};
        switch (action.type) {
            case 'show':
                return show(String(p.what ?? ''));
            case 'keep_color':
                kept.colour = true; save();
                ui.guide();
                return true;
            case 'to_statue': {
                // back to the statue's own page with this statue on it; the talk is kept in the tab and goes on there
                const url = typeof ui.cfg.statueUrl === 'string' ? ui.cfg.statueUrl : '';
                if (url === '') return false;
                window.location.assign(url);
                return true;
            }
            case 'pay': {
                // never pays: the page's own button comes into view, the customer presses it himself
                const btn = el('farm-pay-btn');
                if (!seen(btn)) return false;
                ui.point(btn);
                return true;
            }
            case 'set': {
                let done = false;
                for (const role of ROLES) {
                    const want = p[PARAM[role]];
                    const c = typeof want === 'string' ? colours(role).find((x) => x.code === want) : undefined;
                    if (c) { if (!c.on) c.el.click(); ui.point(c.el); done = true; kept.colour = true; save(); }
                }
                const way = typeof p.delivery === 'string' ? ways().find((w) => w.dataset.value === p.delivery) : undefined;
                if (way) { way.click(); ui.point(el('farm-delivery')); done = true; }
                if (done) window.setTimeout(() => ui.guide(), 400);
                return done;
            }
        }
        return false;
    };

    const consent = (which: string): ConsentAsk | null => {
        const box = which === 'terms' ? terms() : which === 'video' ? video() : null;
        const label = wording(box);
        if (!box || !label) return null;
        const give = (version: string): void => {
            box.checked = true;
            // where the consent was given and to which wording, kept on the box for the page's own request
            box.dataset.via = 'maty'; box.dataset.version = version;
            box.dispatchEvent(new Event('input', { bubbles: true }));
            box.dispatchEvent(new Event('change', { bubbles: true }));
            if (which === 'video') { kept.video = true; save(); }
            ui.point(box.closest('label') as HTMLElement | null ?? box);
        };
        const ask: ConsentAsk = {
            which, label, lead: t(which === 'terms' ? 'guide.o_terms' : 'guide.o_video'), given: () => box.checked, give,
            // the page's own box: brought into view when the consent is asked and when it is given, so the tick is seen to land
            at: () => box.closest('label') as HTMLElement | null ?? box,
            said: which === 'terms' ? t('consent.given.terms') : undefined,
            link: which === 'terms' ? String(ui.cfg.termsUrl ?? ui.cfg.privacy) : ui.cfg.privacy,
            linkText: which === 'terms' ? t('consent.link.terms') : undefined,
        };
        // the video is voluntary: one tap leaves it out, and it is not asked for again
        if (which === 'video') ask.skip = { label: t('act.skip'), said: t('consent.skipped'), done: () => { kept.video = true; save(); } };
        return ask;
    };

    // ---- what the page does by itself -----------------------------------------------------------------------------
    // the page's script draws the order again after every choice and every answer of the server: the guide looks then
    let since = Date.now();
    let last = '';
    const look = (): void => {
        ui.guide();
        const name = step()?.name ?? '';
        if (name !== last) { last = name; since = Date.now(); }
        // a long stop on one step with nothing done: she asks once what holds the customer back; the answer is kept as a signal
        const waits = ['o_color', 'o_delivery', 'o_point', 'o_address', 'o_email', 'o_terms', 'o_video', 'o_pay', 'o_recalc'].includes(name);
        if (waits && !kept.stalled && ui.opened() && document.visibilityState === 'visible' && Date.now() - since >= ui.cfg.stallMs) {
            kept.stalled = true; save();
            ui.stall(t('guide.o_stall'));
            ui.event('guide', 'o_stall');
        }
    };
    // a box the customer ticks himself afterwards is his own tick again, not the talk's
    [terms(), video()].forEach((box) => box?.addEventListener('change', (e) => { if (e.isTrusted) { delete box.dataset.via; delete box.dataset.version; } }));
    const active = (): void => { since = Date.now(); };
    ['pointerdown', 'keydown', 'input'].forEach((ev) => window.addEventListener(ev, active, { capture: true, passive: true }));
    // a colour chosen by the customer's own tap: the step of the colour is done
    el('farm-material')?.addEventListener('click', (e) => { if ((e.target as HTMLElement).closest('button[data-slot], button[data-row], button[data-part]')) { kept.colour = true; save(); } });
    el('farm-delivery')?.addEventListener('click', () => { if (!kept.colour) { kept.colour = true; save(); } });
    root.addEventListener('change', () => window.setTimeout(look, 300));
    root.addEventListener('click', () => window.setTimeout(look, 300));
    window.setInterval(look, 1500);

    return {
        state,
        step,
        act: press,
        guards: () => [el('farm-pay-btn'), el('farm-price'), el('farm-slice-start'), el('farm-recolor'), el('farm-reslice'), el('farm-terms')?.closest('label') as HTMLElement | null ?? null,
            document.querySelector<HTMLElement>('#farm-bar [data-bar-button]'), document.querySelector<HTMLElement>('#farm-price-bar [data-bar-button]'), el('order-question')],
        consent,
    };
}
