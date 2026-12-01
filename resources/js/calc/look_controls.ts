/**
 * Two controls of the figure pages (the bust, the figure and the pet): "Hrubost" (how many facets the faceted figure has)
 * and "Výška podstavce" (the height of the base in mm). The page brings the elements (tools/_look_controls.blade.php),
 * this script skips what is not there.
 *
 * The height has an automatic value (nothing is sent): the slider then shows it, and moving the slider sends the number
 * in the hidden field `pedestal_h`. The ranges mirror PedestalChanger::heightRange; once a model exists the automatic
 * height is the measured one.
 */
import type { FileInfo, FigureLook } from './api';

const SHAPED: Record<string, number> = { classic: 0.11, classic_round: 0.085, classic_stem: 0.16, socle: 0.35, antique: 0.25 };

/** [min, max, auto] in mm of the base, or null for a base without a height (the same numbers as PedestalChanger::heightRange). */
export function heightRange(pet: boolean, type: string, target: number, measuredAuto: number | null = null): { min: number; max: number; auto: number } | null {
    const low = Math.max(3, target * 0.05);
    let auto: number;
    if (type === 'none' || type === 'cut' || type === '') return null;
    if (type === 'plaque') auto = pet ? Math.max(12, 0.13 * target) : Math.max(12, low * 2.6);
    else if (type === 'column') auto = low * 2.2;
    else if (type in SHAPED) auto = 0.85 * target * SHAPED[type];
    else auto = pet ? Math.max(4, 0.05 * target) : low;
    if (measuredAuto !== null && measuredAuto > 0) auto = measuredAuto;
    const [min, max] = type in SHAPED ? [0.6 * auto, 1.6 * auto] : [type === 'plaque' ? 8 : 2, 40];
    const r = (v: number) => Math.round(v * 10) / 10;
    return { min: r(min), max: r(max), auto: r(auto) };
}

export interface LookControls {
    /** put the state of a made model (its measured automatic height, the stability note) into the controls */
    fromFile(file: FileInfo | null): void;
    /** a stored generation's choices put back (the page opened by its address) */
    fill(options: Record<string, string | number>): void;
}

export function bindLook(form: HTMLFormElement, pet: boolean): LookControls {
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T | null;
    const picked = (name: string): string => form.querySelector<HTMLInputElement>(`input[name="${name}"]:checked`)?.value ?? '';
    const size = $('figure-size') as HTMLInputElement | null;
    const mm = (v: number) => `${String(Math.round(v * 10) / 10).replace('.', ',')} mm`;

    // facets: only for the faceted style, and only then it travels with the form
    const facesBox = $('figure-faces-box');
    const faces = $('figure-faces') as HTMLInputElement | null;
    const facesOut = $('figure-faces-val');
    const facets = (): void => {
        const on = picked('style') === 'lowpoly';
        facesBox?.classList.toggle('hidden', !on);
        if (faces) faces.disabled = !on;
        // the faceted look has no texture and no colours of its own to pick: the page says so in this box
        if (facesOut && faces) facesOut.textContent = faces.value;
    };
    faces?.addEventListener('input', () => { if (facesOut) facesOut.textContent = faces.value; });
    form.querySelectorAll('input[name="style"]').forEach((r) => r.addEventListener('change', facets));

    // height of the base
    const box = $('figure-height-box');
    const slider = $('figure-height') as HTMLInputElement | null;
    const out = $('figure-height-val');
    const hidden = $('figure-ped-h') as HTMLInputElement | null;
    const reset = $('figure-height-auto');
    const stable = $('figure-stable');
    let measured: { type: string; auto: number } | null = null;     // the automatic height of the model on the stage
    const target = (): number => Number(size?.value) || 80;
    const range = (): ReturnType<typeof heightRange> => {
        const type = picked('pedestal');
        return heightRange(pet, type, target(), measured && measured.type === type ? measured.auto : null);
    };
    const send = (value: string): void => {
        if (!hidden || hidden.value === value) return;
        hidden.value = value;
        hidden.dispatchEvent(new Event('input', { bubbles: true }));
        hidden.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const heights = (): void => {
        if (!box || !slider || !hidden) return;
        const r = range();
        box.classList.toggle('hidden', r === null);
        if (!r) { send(''); return; }
        slider.min = String(r.min); slider.max = String(r.max);
        const own = hidden.value !== '' ? Math.min(r.max, Math.max(r.min, Number(hidden.value))) : null;
        slider.value = String(own ?? r.auto);
        if (own !== null && String(own) !== hidden.value) send(String(own));
        if (out) out.textContent = own === null ? `${mm(r.auto)} (${box.dataset.auto ?? 'auto'})` : mm(own);
        reset?.classList.toggle('hidden', own === null);
    };
    slider?.addEventListener('input', () => { send(slider.value); heights(); });
    reset?.addEventListener('click', () => { send(''); heights(); });
    form.querySelectorAll('input[name="pedestal"]').forEach((r) => r.addEventListener('change', () => { measured = null; heights(); }));
    size?.addEventListener('input', heights);
    form.addEventListener('figure:filled', () => { facets(); heights(); });
    facets();
    heights();

    return {
        fromFile(file) {
            const state: (FigureLook & { type?: string }) | null | undefined = file?.generation?.pet ?? file?.generation?.pedestal;
            measured = state?.height && state.type ? { type: state.type, auto: state.height.auto } : null;
            // the base was enlarged by the rule of stability: said at the height of the base
            const grown = Boolean((state as { base_grown?: boolean } | null | undefined)?.base_grown);
            stable?.classList.toggle('hidden', !grown);
            heights();
        },
        fill(o) {
            if (faces && o.faces !== undefined && o.faces !== null) { faces.value = String(o.faces); if (facesOut) facesOut.textContent = faces.value; }
            if (hidden) hidden.value = o.pedestal_h !== undefined && o.pedestal_h !== null ? String(o.pedestal_h) : '';
            facets();
            heights();
        },
    };
}
