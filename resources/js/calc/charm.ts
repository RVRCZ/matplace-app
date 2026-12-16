import type { DecorPanel } from './decor';
import { colorOf } from './colors';

type Design = Record<string, unknown>;
type CharmOptions = {
    form: HTMLFormElement;
    decor: DecorPanel;
    text: (key: string) => string;
    presets: Record<string, Design>;
    apply: (values: Design) => void;
    changed: () => void;
    side: (back: boolean) => void;
    upload: () => void;
    ink: () => string;
    lineLimit: number;
    base: () => string | null;
};

export function backInk(base: string | null, motif: string | null): string {
    const plate = colorOf(base)?.hex.toLowerCase();
    const ink = colorOf(motif)?.hex.toLowerCase();
    const brightness = (hex: string) => {
        const rgb = parseInt(hex.slice(1), 16);
        return (rgb >> 16) * .299 + ((rgb >> 8) & 255) * .587 + (rgb & 255) * .114;
    };
    const light = brightness(plate ?? '#ffffff');
    if (motif && ink && Math.abs(brightness(ink) - light) >= 70) return motif;
    return light > 140 ? '#1a1a1a' : '#ffffff';
}

export function bootCharm(o: CharmOptions) {
    const { form, decor, text } = o;
    const field = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const start = field('charm-start');
    const panel = field('tool-panel');
    const desktop = window.matchMedia('(min-width: 1024px)');
    // Keep the entire work area available for editing, even on a short laptop screen.
    const placeStart = () => {
        if (desktop.matches) panel.prepend(start);
        else field('tool-head').append(start);
    };
    placeStart();
    desktop.addEventListener('change', placeStart);
    // The pinned preview changes height when dimensions wrap or the phone rotates.
    const preview = field('tool-viewer-card');
    const nav = field('tool-nav');
    const measure = new ResizeObserver(() => {
        panel.style.setProperty('--charm-preview', preview.offsetHeight + 'px');
        panel.style.setProperty('--charm-nav', nav.offsetHeight + 'px');
    });
    measure.observe(preview);
    measure.observe(nav);
    const qty = field<HTMLInputElement>('param-qty');
    const front = form.querySelector<HTMLInputElement>('[data-flag="flush"]')!;
    const name = form.querySelector<HTMLInputElement>('[data-text="line1"]')!;
    const names = field<HTMLTextAreaElement>('charm-list');
    const select = field<HTMLSelectElement>('charm-select');
    const info = (id: string, key: string) => {
        const el = field(id);
        el.textContent = key ? text('charm.' + key) : '';
        el.hidden = !key;
    };
    const artwork = () => form.dataset.artwork || '';
    const onBack = () => decor.read().filter(d => d.face === 'back');
    // A photo relief needs to face up even when its surface is engraved.
    const needsFlatFront = () => onBack().some(d => d.kind === 'photo' || d.mode === 'raised');
    const setFront = (flush: boolean) => {
        front.checked = flush;
        form.querySelector<HTMLInputElement>('input[name="charm-front"][value="' + (flush ? 'flush' : 'raised') + '"]')!.checked = true;
    };
    const raiseBack = () => {
        if (front.checked) return;
        setFront(true);
        info('charm-back-info', 'switchFront');
    };
    const quantityOK = () => {
        const ok = qty.validity.valid;
        qty.setAttribute('aria-invalid', String(!ok));
        field('charm-qty-error').hidden = ok;
        start.querySelectorAll<HTMLButtonElement>('[data-charm-delta]').forEach(btn => {
            btn.disabled = Number(btn.dataset.charmDelta) < 0 ? Number(qty.value) <= 1 : Number(qty.value) >= Number(qty.max);
        });
        return ok;
    };
    start.querySelectorAll<HTMLButtonElement>('[data-charm-delta]').forEach(btn => {
        btn.onclick = () => {
            if (Number(btn.dataset.charmDelta) < 0) qty.stepDown(); else qty.stepUp();
            qty.dispatchEvent(new Event('input', { bubbles: true }));
        };
    });
    const sync = () => {
        setFront(front.checked);
        const back = onBack();
        field('charm-blank').hidden = back.length > 0;
        field('charm-logo-upload').hidden = !back.length || !artwork();
        const at = back.length ? 'both' : artwork() ? 'image' : 'name';
        field('charm-image-label').textContent = text(back.length ? 'charm.change' : 'charm.image');
        start.querySelectorAll<HTMLButtonElement>('[data-charm-start]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.charmStart === at)));
        if (!back.length) {
            info('charm-start-info', '');
            info('charm-back-info', '');
        }
        if (!needsFlatFront()) {
            info('charm-front-info', '');
            info('charm-back-info', '');
        }
        quantityOK();
    };
    const checkContrast = () => {
        const plate = colorOf(o.base())?.hex.toLowerCase();
        const bad = onBack().some(d => d.mode === 'flush' && (!d.color || colorOf(String(d.color))?.hex.toLowerCase() === plate)
            && (d.image || (Array.isArray(d.lines) && d.lines.length)));
        const el = field('charm-contrast');
        el.hidden = !bad;
        return !bad;
    };
    form.querySelectorAll<HTMLInputElement>('[name="charm-front"]').forEach(radio => {
        radio.oninput = () => {
            const blocked = radio.value === 'raised' && needsFlatFront();
            setFront(blocked || radio.value === 'flush');
            info('charm-front-info', blocked ? 'blocked' : '');
            o.side(false);
        };
    });
    const focus = (el: HTMLElement) => {
        el.focus({ preventScroll: true });
        if (desktop.matches) {
            panel.scrollTop += el.getBoundingClientRect().top - panel.getBoundingClientRect().top - 95;
        } else {
            const top = preview.offsetHeight + nav.offsetHeight + 50;
            window.scrollBy({ top: el.getBoundingClientRect().top - top, behavior: 'instant' });
        }
    };
    const editBack = (person?: string) => {
        const items = decor.read();
        let index = items.findIndex(d => d.face === 'back' && d.kind === 'text');
        if (index < 0) {
            index = items.length;
            decor.add({ kind: 'text', face: 'back', mode: 'flush', color: o.ink(), autoInk: true, size: 76,
                typeface: 'sans', depth: 0.6, lines: [person ?? '', ''] });
        }
        const card = field('decor-texts').querySelector<HTMLElement>('[data-decor-item="' + index + '"]');
        if (!card) { field('decor-texts').scrollIntoView({ block: 'center' }); return; }
        card.querySelector<HTMLButtonElement>('button[aria-expanded="false"]')?.click();
        const lines = card.querySelectorAll<HTMLInputElement>('input.field:not([type="number"])');
        if (lines[0]) {
            lines[0].placeholder = text('charm.person');
            if (lines[1]) lines[1].placeholder = text('charm.year');
            if (person !== undefined) {
                lines[0].value = person;
                lines[0].dispatchEvent(new Event('input', { bubbles: true }));
            }
            focus(lines[0]);
        }
        o.side(true);
        sync();
    };
    field('sec-decor').addEventListener('click', event => {
        if (!(event.target as Element).closest('[data-decor-add], [data-decor-item] button')) return;
        sync();
        if (onBack().length) o.side(true);
    });
    start.querySelector<HTMLButtonElement>('[data-charm-start="image"]')!.onclick = o.upload;
    field('charm-logo-upload').onclick = o.upload;
    start.querySelector<HTMLButtonElement>('[data-charm-start="name"]')!.onclick = () => {
        if (onBack().length || (artwork() && artwork() !== o.presets.matplace.artwork)) {
            if (!window.confirm(text('charm.single'))) return;
        }
        if (artwork() || onBack().length) {
            o.apply({ ...o.presets.name, decor: [], line1: name.value || o.presets.name.line1 });
            o.changed();
        }
        field<HTMLDetailsElement>('charm-name').open = true;
        o.side(false);
        focus(name); name.select();
    };
    start.querySelector<HTMLButtonElement>('[data-charm-start="both"]')!.onclick = () => {
        if (!onBack().length) {
            const defaults: Design = { body: 'rect', frame: 2, relief: 0.6, flush: false };
            if (!artwork()) {
                defaults.artwork = o.presets.matplace.artwork;
                defaults.line1 = ''; defaults.line2 = '';
            }
            const person = !artwork() ? name.value : undefined;
            o.apply(defaults);
            editBack(person);
            o.changed();
        } else editBack();
        info('charm-start-info', 'schoolHint');
    };
    // Only the active name enters the model, undo stack and order. The list stays in this tab.
    names.oninput = () => {
        const rows = names.value.split(/\r?\n/).map(s => s.trim()).filter(Boolean);
        const tooLong = rows.some(s => s.length > o.lineLimit);
        field('charm-list-error').hidden = !tooLong;
        field('charm-select-label').hidden = tooLong || !rows.length;
        select.replaceChildren(new Option(text('charm.select'), ''));
        if (!tooLong) rows.forEach(s => select.add(new Option(s, s)));
    };
    select.onchange = () => { if (select.value) editBack(select.value); };
    field('decor-texts').addEventListener('input', e => {
        if (e.isTrusted && e.target === field('decor-texts').querySelector('input.field:not([type="number"])')) select.value = '';
    });
    for (const id of ['input', 'decor']) {
        const back = id === 'decor';
        document.querySelector('[data-nav="' + id + '"]')?.addEventListener('click', () => o.side(back));
        field('sec-' + id).addEventListener('focusin', e => {
            if ((e.target as HTMLElement).matches('input, textarea, select')) o.side(back);
        });
    }
    sync();
    return { sync, raiseBack, quantityOK, checkContrast };
}
