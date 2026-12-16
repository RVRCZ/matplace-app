/**
 * The trophy page (/tools/trophy, docs/AX.md), as a module of the tool page. The window in the viewer offers our ready-made figures first (one tile a
 * sport, each with several figures to choose from) and, smaller under them, three more ways (a photo of a person or an animal, a model file, a description
 * in words). Whatever the way, the window asks once what is to be written on the trophy before it is made (docs/AX.md §11). While the generator makes a
 * figure (photo, words) the viewer shows the logo of dots with the phase and the percent (particles.ts). The model stands on the stage on its base. Every change of the base, the height or the
 * name makes a new file from the closed figure kept on the server (no new generation) half a second after the visitor stops; the style and the size of a figure
 * from a photo are asked of the generator again only on the visitor's word. Under the tiles: the names of a series (one line one piece, "Jan Novák; Hráč
 * sezóny"), checked for their length at once, and the price – one piece the fixed price of its size, two or more pieces × the price of one piece by the
 * height of the figure (docs/AX.md §19), ordered as ONE order; a size the farm has no price for goes to an inquiry instead. Every number comes from the server.
 * One trophy may go straight to its order in gold, silver or bronze ("Barva trofeje"): the model is made in that colour and the order comes with its
 * spools chosen; "Jiná barva" leaves the colours to the order page, as before.
 *
 * A line of the series may carry its placing and the colour of its figure (docs/AX.md §18): "Jan Novák; kapitán; 1. místo". The placing is lettered in
 * front (the big first line over the name and the second line; the owner, 6 Dec 2026) or on another chosen side of the base, the colour (gold, silver,
 * bronze) is a word at the end of the line or follows the placing ("barvy podle umístění", on from the start). The list under the lines shows where the
 * placing goes and the colour of every piece; the dots of the legend show each colour on the model without making the pieces, with a note over the stage
 * of where its placing will be.
 *
 * The stage shows what is made (docs/AX.md §19.6; the owner, 6 Dec 2026): nothing typed in the series box = the front fields in the colour chosen
 * under the price; lines typed = their FIRST piece, its text and its colour, with a note of it in the series box. A piece without a colour of its
 * own is made in the colour chosen under the price, which for a series reads "the colour of the pieces without their own".
 */
import type { Stage } from './tool_page';
import type { FileInfo } from './api';
import { uploadFile } from './api';
import { loadGeometryFromUrl, loadView } from './loaders';
import { shrinkPhoto, overLimit } from './photo';
import { price as money, fromCzk, money as amountText } from '../site/money';
import { average, offerWords } from './product_price';
import { focusCalm, revealIfHidden } from '../site/sticky';
import { paintGroups, type ColorGroup } from './painted';
import { startParticles, viewerBox, type Particles } from './particles';
import { refusalOf, showRefusal, clearRefusals, type RefusalBody } from './refusal';

interface Cfg {
    bands: [number, number][]; tolerance: number;
    api: string; generate: string; show: string; files: string; home: string; maxMb: number; generator: boolean; min: number; max: number; def: number; defBase: string; defHeight: number; named: string[]; sides: Record<string, Side[]>; textMin: number; textMax: number; maxPieces: number;
    /** The least height (mm) of each base under a series whose front carries a placing over the name and the second line (TrophyMaker::MIN_HEIGHT_PLACED). */
    placedHeight: Record<string, number>;
    bases: { figure: string[]; pet: string[] }; go: string; i18n: Record<string, string>;
    colors: Record<ColorKey, ColorOffer>; colorWords: Record<ColorKey, string[]>; baseHex: string;
    /** The participants' colours of the tournament set (TrophyColors::others, docs/AX.md §20): the farm's plain spools, never black; the default one. */
    others: Others;
}
interface Others { list: { key: string; hex: string; name: string }[]; default: string | null }
/** The kinds of piece in a tournament set: the three winners' and the participants'. */
type Medal = 'gold' | 'silver' | 'bronze';
type View = Medal | 'crowd';
type ColorKey = 'gold' | 'silver' | 'bronze';
const COLORS: ColorKey[] = ['gold', 'silver', 'bronze'];
/** A colour of a placing as the farm has it now: its hex, whether a spool of it is loaded in a machine with a changer, and the spool's name. */
interface ColorOffer { hex: string; available: boolean; spool: string | null }
interface Quote { count: number; total: number; unit: number | null; size_mm: number | null; band_mm: number | null; inquiry: boolean; currency: string; single?: number; three?: number }
interface Generation { token: string; status: string; progress: number; error?: string | null; file: FileInfo | null }
interface LineFit { width_mm: number; fits: boolean }
interface Plan { face_mm: number; plaque_w: number; face_max_mm: number; fits: boolean; lines: { name: LineFit; dedication: LineFit; place?: LineFit }[]; sides?: Record<string, { fits: boolean; width_mm: number[] }>; colors?: Record<ColorKey, ColorOffer>; others?: Others }
type Side = 'back' | 'left' | 'right';
const SIDES: Side[] = ['back', 'left', 'right'];
/** Where a placing is lettered: in front (the default) or on one of the other sides. */
type PlaceSide = 'front' | Side;
/** A line of the series: the name, the second line, and (when the line gives them) its placing and the colour its last word names. */
interface Row { name: string | null; dedication: string | null; place?: string; color?: string; group?: View }
/** The pieces with the same line; `color` is the colour they are made in (the word of the line, or the one of its placing). */
interface Group { name: string | null; dedication: string | null; place?: string; color?: string; copies: number }
type Info = FileInfo;

export function bootTrophy(stage: Stage): void {
    const found = (window as unknown as { MP_TROPHY?: Cfg }).MP_TROPHY;
    const dropEl = document.getElementById('trophy-drop');
    if (!found || !dropEl) return;
    const cfg: Cfg = found;
    const drop: HTMLElement = dropEl;
    // on a phone the window is as tall as its tiles need and the canvas gives way to it until the dots or the model come: the shared rule of every
    // tool that starts in a window (app.css `#tool-empty[data-input-window]`, docs/AN.md §29), no script here
    const $ = <T extends HTMLElement>(id: string): T => document.getElementById(id) as T;
    const t = (k: string, r: Record<string, string | number> = {}): string => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[k] ?? stage.t(k));
    const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));
    const radio = (name: string): string => document.querySelector<HTMLInputElement>(`input[name="${name}"]:checked`)?.value ?? '';

    const msgEl = $('trophy-msg');
    const blockerEl = $('trophy-blocker');
    const sizeEl = $('trophy-size') as HTMLInputElement;
    const facesEl = $('trophy-faces') as HTMLInputElement;
    const heightEl = $('trophy-height') as HTMLInputElement;
    const nameEl = $('trophy-name') as HTMLInputElement;
    const dedEl = $('trophy-ded') as HTMLInputElement;
    const namesEl = $('trophy-names') as HTMLTextAreaElement;
    const countEl = $('trophy-count') as HTMLInputElement;        // the participants of the tournament set: how many identical pieces
    const crowdNameEl = $('trophy-crowd-name') as HTMLInputElement;
    const crowdDedEl = $('trophy-crowd-ded') as HTMLInputElement;
    const askCount = document.getElementById('trophy-ask-count') as HTMLInputElement | null;
    const photoInput = document.getElementById('trophy-photo') as HTMLInputElement | null;
    const photoGo = document.getElementById('trophy-photo-go') as HTMLButtonElement | null;
    const consent = document.getElementById('trophy-consent') as HTMLInputElement | null;

    let file: Info | null = null;            // the model on the stage (a figure on its base; never the coloured twin)
    let kind: 'photo' | 'figure' | 'file' = 'figure';      // a figure from words is a 'file' once made: its style and size need no generator
    let madeWith = { style: 'smooth', faces: Number(facesEl.value), size: cfg.def };     // what a figure from a photo was generated with
    let quote: Quote | null = null;
    let plan: Plan | null = null;            // what the server measured of the lines in the font of the models: the width of each, the plaque it needs
    let planFor = '';                        // the text the plan was measured for
    let pieces: { file: string; copies: number }[] = [];                 // the pieces of the series made for an inquiry
    let token = '';
    let working = false;
    let busyPhoto = false;
    let timer: number | undefined;
    let quoteTimer: number | undefined;
    let seq = 0;
    let madeLook: { uuid: string; key: string; mm?: number } | null = null;        // the file on the stage and what of the lettering and the colour it was made with (lookOf)
    const coarse = (navigator.maxTouchPoints ?? 0) > 0 || window.matchMedia('(pointer: coarse)').matches;
    let fresh = false;                       // the next model on the stage is the first of its trophy: the hint about the lettering may come
    // the hint over the stage, at the base: "your lettering comes here". Only for a trophy made without a line; gone once one is typed or it is closed.
    const hintEl = document.getElementById('trophy-hint');
    let hintOff = false;
    if (hintEl) (document.getElementById('tool-viewer')?.parentElement ?? viewerBox())?.appendChild(hintEl);
    const hint = (on: boolean): void => { const show = on && !hintOff; hintEl?.classList.toggle('hidden', !show); hintEl?.classList.toggle('flex', show); };
    hintEl?.querySelector('button')?.addEventListener('click', () => { hintOff = true; hint(false); });
    // the switch over the stage: which kind of piece of the tournament set it shows (docs/AX.md §20)
    const viewEl = document.getElementById('trophy-view');
    if (viewEl) (document.getElementById('tool-viewer')?.parentElement ?? viewerBox())?.appendChild(viewEl);
    const stageGoBar = document.querySelector<HTMLElement>('[data-action-bar][data-for="tool-go"]');
    if (stageGoBar) stageGoBar.hidden = true;
    stage.go({ disabled: true });

    const say = (s: string): void => {
        msgEl.textContent = s; msgEl.classList.toggle('hidden', s === '');
        if (file) {
            stage.error(s || null);
            if (s) {
                const error = $('tool-error');
                // A sticky viewer covers the centre of a short phone screen.
                if (getComputedStyle($('tool-viewer-card')).position === 'sticky') {
                    error.scrollIntoView({ block: 'end', behavior: 'instant' });
                } else revealIfHidden(error, 'center');
            }
        }
    };
    const post = (url: string, body: BodyInit | null, json = false): Promise<Response> => fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '', ...(json ? { 'Content-Type': 'application/json' } : {}) }, body,
    });
    const get = async <T,>(url: string): Promise<{ ok: boolean; status: number; body: T }> => {
        const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return { ok: res.ok, status: res.status, body: await res.json().catch(() => ({})) as T };
    };
    const newToken = (): string => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now().toString(16)}-${Math.random().toString(16).slice(2)}-${Math.random().toString(16).slice(2)}`).slice(0, 40);

    // ── what the tiles say ──────────────────────────────────────────────────────────────────────────────────────
    const pet = (): boolean => kind === 'photo' && radio('trophy_subject') === 'pet';
    // ── the lettering of the other sides of the base (docs/AX.md §16): what is typed for each side; a side the chosen base does not have keeps
    //    its words but is not sent (they are back when the square base is chosen again) ──
    const sideText: Record<Side, [string, string]> = { back: ['', ''], left: ['', ''], right: ['', ''] };
    const side1 = $('trophy-side-1') as HTMLInputElement;
    const side2 = $('trophy-side-2') as HTMLInputElement;
    const sideMsg = $('trophy-side-msg');
    const sidesHere = (): Side[] => (pet() ? [] : (cfg.sides[radio('trophy_base') || cfg.defBase] ?? []));
    const sideNow = (): Side => { const here = sidesHere(); const s = radio('trophy_side') as Side; return here.includes(s) ? s : (here[0] ?? 'back'); };
    /** The sides that carry something on this base: what goes to the server. */
    const sides = (): Partial<Record<Side, [string, string]>> => {
        const out: Partial<Record<Side, [string, string]>> = {};
        sidesHere().forEach((k) => { const [a, b] = sideText[k]; if (a.trim() !== '' || b.trim() !== '') out[k] = [a.trim(), b.trim()]; });
        return out;
    };
    const sideName = (k: string): string => t(`trophy.side.${k}.on`);
    let sideRefused: { side: PlaceSide; text: string; message: string } | null = null;       // what the server would not set on a side (too long for its real width)
    /** What a refusal of the front was about: the lines of the front and the one line of the series whose placing goes over them. */
    const frontText = (): string => JSON.stringify([namesEl.value.trim(), nameEl.value.trim(), dedEl.value.trim()]);
    /** The text a refusal of `side` is remembered with: that side's lines, or for the front the lines it carries. */
    const refusedText = (side: PlaceSide, sent: Partial<Record<Side, [string, string]>>): string => (side === 'front' ? frontText() : JSON.stringify(sent[side] ?? null));
    /** The side whose lettering does not fit, with what to say: the server's refusal of this very text, else the plan's word, else the count of characters. */
    const sideBad = (): { side: PlaceSide; message: string } | null => {
        const now = sides();
        if (sideRefused && refusedText(sideRefused.side, now) === sideRefused.text) return { side: sideRefused.side, message: sideRefused.message };
        for (const k of Object.keys(now) as Side[]) {
            const [a, b] = now[k] as [string, string];
            const planned = planFor === planKey() ? plan?.sides?.[k] : undefined;
            if (a.length > 24 || b.length > 40 || (planned && !planned.fits)) return { side: k, message: t('trophy.error.side_long', { side: sideName(k), mm: Math.round(plan?.face_max_mm ?? 130) }) };
        }
        return null;
    };
    const options = (): Record<string, unknown> => {
        // the height always goes with the rest: 0 is the automatic one (no word at all would be the trophy's own 30 mm, TrophyMaker::clean)
        const o: Record<string, unknown> = { pedestal: radio('trophy_base') || cfg.defBase, style: radio('trophy_style') || 'smooth', faces: Number(facesEl.value), target_mm: Number(sizeEl.value), pedestal_h: Math.max(0, Number(heightEl.value) || 0) };
        if (plan && planFor === planKey() && plan.plaque_w > plan.face_mm) o.plaque_w = plan.plaque_w;
        // the stage shows what is made (docs/AX.md §19.6; the owner, 6 Dec 2026): with lines typed in the series box the FIRST piece – its name,
        // second line, placing and colour, exactly as series/piece makes it; without them the front fields and the colour under the price.
        // The lines always go with the rest, empty ones too: a line taken away must leave the base (what is not said stays as the trophy has it)
        const first = lead();
        // a piece of the set has its lines as they are (an empty one is none); a line of the series box without a name of its own takes the
        // front's lines, as series/piece does
        const own = !!first?.group || !!first?.name;
        o.name = own ? (first?.name ?? '') : nameEl.value.trim();
        o.dedication = own ? (first?.dedication ?? '') : dedEl.value.trim();
        o.sides = sides();
        // the first piece's placing in front (over the name) or on the chosen side
        const at = placeSide();
        if (first?.place && at && at !== 'front') o.sides = { ...sides(), [at]: [first.place, sides()[at]?.[1] ?? ''] };
        // always said, empty too: a placing taken away must leave the front
        o.place = first?.place && at === 'front' ? first.place : '';
        // the colour of the figure and the lettering (always said: null brings the trophy's own colours back)
        o.figure_color = stageColor();
        // a line of the series with a placing over its name and second line: the trophy on the stage stands on the series' taller base, so the
        // model and the price are those of every piece (always said: false brings the base of the slider back)
        o.series_placed = seriesPlaced();
        return o;
    };
    const showValues = (): void => {
        $('trophy-size-val').textContent = `${sizeEl.value} mm`;
        $('trophy-faces-val').textContent = t('trophy.faces.value', { faces: facesEl.value });
        $('trophy-height-val').textContent = Number(heightEl.value) > 0 ? `${heightEl.value} mm` : t('trophy.height.auto');
        $('trophy-faces-row').classList.toggle('hidden', radio('trophy_style') !== 'lowpoly');
    };
    /** The bases of a person and of an animal differ: the square plinth is first for a figure, the plaque for an animal; both carry the two lines. */
    const showBases = (): void => {
        const allowed = cfg.bases[pet() ? 'pet' : 'figure'];
        document.querySelectorAll<HTMLElement>('[data-base-for]').forEach((el) => {
            const on = allowed.includes(el.dataset.baseFor ?? '');
            el.classList.toggle('hidden', !on);
            const input = el.querySelector<HTMLInputElement>('input');
            if (input && !on && input.checked) { const first = document.querySelector<HTMLInputElement>(`[data-base-for="${allowed[0]}"] input`); if (first) first.checked = true; }
        });
        // an animal's bases are the generator's own: only its plaque takes both lines here
        const lined = pet() ? radio('trophy_base') === 'plaque' : cfg.named.includes(radio('trophy_base'));
        dedEl.disabled = !lined; nameEl.disabled = !lined;
        showSides();
        showPlaces();        // the side of the placings is one of the sides this base has
    };
    // the hint over the stage that there is lettering on another side: its button turns the model there, and back to the front
    const sideHintEl = document.getElementById('trophy-side-hint');
    if (sideHintEl) (document.getElementById('tool-viewer')?.parentElement ?? viewerBox())?.appendChild(sideHintEl);
    let looking: 'front' | Side = 'front';
    const look = (to: 'front' | Side): void => { looking = to; if (file) stage.viewer.lookAtSide(to); };
    sideHintEl?.querySelector('button')?.addEventListener('click', () => {
        const order: ('front' | Side)[] = [...(Object.keys(sides()) as Side[]), 'front'];
        look(order[(order.indexOf(looking) + 1) % order.length] ?? 'front');
    });
    /** The tile of the other sides as the base and the words stand: which sides there are, which carry something, what does not fit, how wide the side is. */
    function showSides(): void {
        const here = sidesHere();
        const now = sides();
        $('trophy-sides').classList.toggle('hidden', here.length === 0);
        document.querySelectorAll<HTMLElement>('[data-side-for]').forEach((el) => {
            const k = el.dataset.sideFor as Side;
            el.classList.toggle('hidden', !here.includes(k));
            el.querySelector('[data-side-mark]')?.classList.toggle('hidden', !now[k]);
        });
        const k = sideNow();
        const input = document.querySelector<HTMLInputElement>(`input[name="trophy_side"][value="${k}"]`);
        if (input && !input.checked) input.checked = true;
        if (document.activeElement !== side1 && side1.value !== sideText[k][0]) side1.value = sideText[k][0];
        if (document.activeElement !== side2 && side2.value !== sideText[k][1]) side2.value = sideText[k][1];
        $('trophy-side-only').classList.toggle('hidden', here.length !== 1);
        const bad = sideBad();
        sideMsg.textContent = bad?.message ?? ''; sideMsg.classList.toggle('hidden', !bad);
        // how wide the side really is on the trophy that stands on the stage (what the engine measured: the plinth, or the arc of a round wall)
        const params = file?.tool?.params as { plinth_mm?: number[]; pedestal?: string; text_sides?: Record<string, { face_mm?: number }> } | undefined;
        const square = params?.pedestal === (radio('trophy_base') || cfg.defBase) && ['square', 'plaque'].includes(params?.pedestal ?? '') && Array.isArray(params?.plinth_mm);
        const wide = params?.text_sides?.[k]?.face_mm ?? (square ? (params?.plinth_mm as number[])[k === 'back' ? 0 : 1] : null);
        $('trophy-side-width').textContent = wide ? t('trophy.side.width', { mm: Math.round(wide) }) : '';
        const lettered = Object.keys(now) as Side[];
        const on = !!file && lettered.length > 0;
        sideHintEl?.classList.toggle('hidden', !on); sideHintEl?.classList.toggle('flex', on);
        const text = sideHintEl?.querySelector<HTMLElement>('[data-side-hint-text]');
        if (text) text.textContent = lettered.length === 1 ? t('trophy.side.hint', { side: sideName(lettered[0]) }) : t('trophy.side.hint.many');
        $('trophy-series-sides').classList.toggle('hidden', lettered.length === 0);
    }
    const stale = (): void => {
        // a figure from a photo is made with its style and size: another one needs the generator again (it counts as a new generation)
        const differs = kind === 'photo' && !!file && (radio('trophy_style') !== madeWith.style || Number(sizeEl.value) !== madeWith.size || (radio('trophy_style') === 'lowpoly' && Number(facesEl.value) !== madeWith.faces));
        $('trophy-regen').classList.toggle('hidden', !differs);
        if (differs) $('trophy-regen').querySelector<HTMLElement>('[data-regen-text]')!.textContent = t('trophy.regen.hint');
    };

    // ── the names of a series ───────────────────────────────────────────────────────────────────────────────────
    const byPlaceEl = $('trophy-by-place') as HTMLInputElement;
    const placeSideEl = $('trophy-place-side') as HTMLSelectElement;
    let offer: Record<ColorKey, ColorOffer> = cfg.colors;        // which colours the farm has a spool for; every fit check brings it anew
    let others: Others = cfg.others ?? { list: [], default: null };        // the participants' colours, the same
    const wordOf = (x: string): string => x.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    /** The colour a word names ("zlatá", "silver"), as the server reads it (TrophyColors::fromWord). */
    const colorWord = (w: string): ColorKey | null => { const p = wordOf(w); return p === '' ? null : (COLORS.find((k) => (cfg.colorWords[k] ?? []).includes(p)) ?? null); };
    /** The colour of a placing that starts with 1., 2., 3. ("1. místo", "2nd place"), as the server reads it (TrophyColors::fromPlace). */
    const colorOfPlace = (place: string): ColorKey | null => { const m = /^\s*([1-3])(?:\s*[.ºª°](?!\d)|(?:st|nd|rd|er|do|ro)\b)/i.exec(place); return m ? COLORS[Number(m[1]) - 1] : null; };
    /** The colour a line asks for: its own word, else (with the switch on) the one of its placing. */
    const colorOf = (r: Row): string | null => r.color ?? (byPlaceEl.checked && r.place ? colorOfPlace(r.place) : null);
    /** The sides a placing may go to on this base: the front of a base with lines (not an animal's), then its other sides. */
    const placeSides = (): PlaceSide[] => (pet() || !cfg.named.includes(radio('trophy_base') || cfg.defBase) ? [] : ['front', ...sidesHere()]);
    /** The side the placings are lettered on: the chosen one when the base has it, else the front; null on a base with no lettering. */
    const placeSide = (): PlaceSide | null => { const here = placeSides(); const s = placeSideEl.value as PlaceSide; return here.includes(s) ? s : (here[0] ?? null); };
    /**
     * Whether a line of the series carries its placing in front over a name and a second line (three lines): then the whole series, the trophy
     * on the stage too, stands on one taller base (TrophyMaker::MIN_HEIGHT_PLACED; the owner, 6 Dec 2026), so the name stays big and every
     * piece is as tall as the others.
     */
    const seriesPlaced = (): boolean => placeSide() === 'front' && rows().some((r) => !!r.name && !!r.dedication && !!r.place);
    /** The height of that base: the series' least one, or the slider's when it is taller. */
    const placedHeight = (): number => Math.max(Number(heightEl.value) || 0, cfg.placedHeight[radio('trophy_base') || cfg.defBase] ?? 0);
    const rows = (): Row[] => {
        const out: Row[] = [];
        namesEl.value.split(/\r?\n/).forEach((line) => {
            const l = line.trim();
            if (!l) return;
            // name; second line; placing; colour – a line of one or two fields is what it always was (TrophySeries::parse)
            const f = l.split(';').map((x) => x.trim());
            const more = f.slice(2);
            const color = more.length ? colorWord(more[more.length - 1]) : null;
            if (color) more.pop();
            const place = more.filter((x) => x !== '').join('; ');
            out.push({ name: f[0], dedication: f[1] ?? '', ...(place ? { place } : {}), ...(color ? { color } : {}) });
        });
        if (out.length) return out;
        return setRows();
    };
    // ── the tournament set (docs/AX.md §20; the owner, 6 Dec 2026): gold, silver, bronze for the winners with their own lines, the participants'
    //    identical pieces with their common lines and colour; all one size and base, one order. Lines typed in the series box replace it. ──
    const MEDALS: Medal[] = ['gold', 'silver', 'bronze'];
    const medalOn: Record<Medal, boolean> = { gold: true, silver: false, bronze: false };
    const medalName = (k: Medal): HTMLInputElement => (k === 'gold' ? nameEl : $(`trophy-name-${k}`) as HTMLInputElement);
    const medalDed = (k: Medal): HTMLInputElement => (k === 'gold' ? dedEl : $(`trophy-ded-${k}`) as HTMLInputElement);
    const crowdCount = (): number => Math.max(0, Math.min(cfg.maxPieces, Math.floor(Number(countEl.value) || 0)));
    const quantityError = (): string => {
        if (typedNames()) return rows().length > cfg.maxPieces ? t('trophy.error.too_many', { max: cfg.maxPieces }) : '';
        if (!kinds().length) return t('trophy.set.last');
        const max = cfg.maxPieces - MEDALS.filter((k) => medalOn[k]).length;
        return countEl.validity.badInput || !Number.isInteger(Number(countEl.value)) || Number(countEl.value) < 0 || Number(countEl.value) > max
            ? t('trophy.quick.quantity', { max }) : '';
    };
    /** The participants' colour: the one ticked (the farm's spools, white from the start when loaded); null = the trophy's usual colours. */
    const crowdColor = (): string | null => radio('trophy_crowd_color') || null;
    /** Whether lines are typed in the series box: then they are the pieces and the set waits. */
    const typedNames = (): boolean => namesEl.value.trim() !== '';
    /** The pieces of the set: each winner's trophy that is on, then the participants' pieces; at least one piece (the gold one). */
    function setRows(): Row[] {
        const out: Row[] = [];
        MEDALS.forEach((k) => { if (medalOn[k]) out.push({ name: medalName(k).value.trim(), dedication: medalDed(k).value.trim(), color: k, group: k }); });
        const crowd = crowdColor();
        for (let i = 0; i < crowdCount(); i++) out.push({ name: crowdNameEl.value.trim(), dedication: crowdDedEl.value.trim(), ...(crowd ? { color: crowd } : {}), group: 'crowd' });
        return out.length ? out : [{ name: nameEl.value.trim(), dedication: dedEl.value.trim(), color: 'gold', group: 'gold' }];
    }
    /** The kinds the set has now, in the order of the switch over the stage. */
    const kinds = (): View[] => [...MEDALS.filter((k) => medalOn[k]), ...(crowdCount() > 0 ? ['crowd' as View] : [])];
    let view: View = 'gold';                 // the kind of piece the stage shows (the switch over the stage; typing a kind's lines shows it)
    const viewNow = (): View => { const ks = kinds(); return ks.includes(view) ? view : (ks[0] ?? 'gold'); };
    const groups = (rs: Row[]): Group[] => {
        const g = new Map<string, Group>();
        rs.forEach((r) => {
            const color = wantColor(r);
            const k = JSON.stringify([r.name, r.dedication, r.place, color]);
            const at = g.get(k);
            if (at) at.copies++; else g.set(k, { name: r.name, dedication: r.dedication, ...(r.place ? { place: r.place } : {}), ...(color ? { color } : {}), copies: 1 });
        });
        return [...g.values()];
    };
    /**
     * The piece the stage shows (docs/AX.md §19.6): the first line typed in the series box – one line is the trophy itself, more are a series
     * whose first piece stands on the stage – or null when nothing is typed (the front fields, for one trophy or for pieces all alike).
     */
    function lead(): Row | null {
        const rs = rows();
        if (typedNames()) return rs[0] ?? null;
        // the tournament set: the kind the switch over the stage names (docs/AX.md §20)
        const k = viewNow();
        return rs.find((r) => r.group === k) ?? rs[0] ?? null;
    }
    /** Whether the farm has a spool of this colour now: gold, silver, bronze by the offer, any other by the participants' colours. */
    const colorAvailable = (c: string): boolean => ((COLORS as string[]).includes(c) ? !!offer[c as ColorKey]?.available : others.list.some((o) => o.key === c));
    const colorHex = (c: string): string => ((COLORS as string[]).includes(c) ? offer[c as ColorKey].hex : c);
    /** The colour a piece asks for: its own (a winner's medal, the participants' colour, a line's word or placing); a line of the series box without one takes the participants' colour. */
    const wantColor = (r: Row): string | null => colorOf(r) ?? (r.group ? null : crowdColor());
    /**
     * The colour a piece is made in: the one it asks for (wantColor) when the farm has a spool of it; one the farm lacks gives the trophy's
     * usual colours, as series/piece answers `color_missing`.
     */
    function pieceColor(r: Row): string | null {
        const c = wantColor(r);
        return c && colorAvailable(c) ? c : null;
    }
    /** The colour of the trophy on the stage: the first piece's, or (nothing typed) the one chosen under the price. */
    function stageColor(): string | null {
        return pieceColor(lead() ?? { name: null, dedication: null });
    }
    /** What of the lettering and the colour a file was made with: the stage is made again whenever this differs from what it shows. */
    const lookOf = (o: Record<string, unknown>): string => JSON.stringify([o.pedestal, o.pedestal_h, o.plaque_w, ...(kind === 'photo' ? [] : [o.target_mm, o.style, o.faces]), o.name ?? '', o.dedication ?? '', o.place ?? '', o.figure_color ?? null, !!o.series_placed, o.sides ?? {}]);
    /** Whether the trophy on the stage is what the page now says it is (the front fields or the first piece of the series, its colour, its base). */
    const looksMade = (): boolean => !!file && madeLook?.uuid === file.uuid && madeLook.key === lookOf(options());
    /** The set as it stands: the boxes of the winners that are on, the participants' lines and colour, the total, the switch over the stage; all of it waits while lines are typed in the series box. */
    function showSet(): void {
        const names = typedNames();
        MEDALS.forEach((k) => {
            const b = document.querySelector<HTMLButtonElement>(`[data-medal="${k}"]`);
            b?.setAttribute('aria-pressed', String(medalOn[k]));
            if (b) b.disabled = names;
            b?.querySelector('[data-medal-out]')?.classList.toggle('hidden', !!offer[k]?.available);
            document.querySelector(`[data-medal-box="${k}"]`)?.classList.toggle('hidden', !medalOn[k] || names);
        });
        countEl.max = String(cfg.maxPieces - MEDALS.filter((k) => medalOn[k]).length);
        countEl.disabled = names; crowdNameEl.disabled = names; crowdDedEl.disabled = names;
        const crowd = crowdCount() > 0;
        $('trophy-crowd-box').classList.toggle('hidden', !crowd || names);
        // the participants' colour: for their pieces, and with lines typed for the lines without a colour of their own
        $('trophy-crowd-colors-box').classList.toggle('hidden', !crowd && !names);
        document.querySelectorAll<HTMLElement>('[data-crowd-legend]').forEach((el) => el.classList.toggle('hidden', (el.dataset.crowdLegend === 'names') !== names));
        const n = rows().length;
        const error = quantityError();
        countEl.setAttribute('aria-invalid', String(!names && !!error));
        $('trophy-set-total').textContent = names ? '' : error || (n > 1 ? t('trophy.set.total', { n }) : t('trophy.set.total.one'));
        $('trophy-set-total').classList.toggle('text-danger', !!error);
        // the switch over the stage: the kinds the set has, when it has two or more
        const ks = names ? [] : kinds();
        const on = !!file && ks.length > 1;
        viewEl?.classList.toggle('hidden', !on); viewEl?.classList.toggle('flex', on);
        viewEl?.querySelectorAll<HTMLButtonElement>('[data-view]').forEach((b) => {
            const k = b.dataset.view as View;
            b.classList.toggle('hidden', !ks.includes(k)); b.classList.toggle('inline-flex', ks.includes(k));
            b.setAttribute('aria-checked', String(k === viewNow()));
            if (k === 'crowd') { const c = crowdColor(); const d = b.querySelector<HTMLElement>('[data-view-dot]'); if (d) d.style.background = c ? colorHex(c) : '#ffffff'; }
        });
    }
    /** The first line that does not fit: at once by the characters the base takes, then by the width the server measured (the plan of the very same text). */
    const bad = (r: Row, i: number): boolean => (r.name ?? '').length > 24 || (r.dedication ?? '').length > 40 || (placeSide() !== null && (r.place ?? '').length > 24)
        || (planFor === planKey() && plan?.lines[i] ? !(plan.lines[i].name.fits && plan.lines[i].dedication.fits && (plan.lines[i].place?.fits ?? true)) : false);
    // ── the colours of the lines: the legend whose dots show a colour on the model (no piece is made for it), what the farm lacks ──
    let tint: string | null = null;                 // the colour of the legend the model is shown in; null = as it was made
    const placePreviewEl = document.getElementById('trophy-place-preview');
    if (placePreviewEl) (document.getElementById('tool-viewer')?.parentElement ?? viewerBox())?.appendChild(placePreviewEl);
    let painted: { uuid: string; groups: ColorGroup[]; tris: number } | null = null;        // the colour runs of the model on the stage
    const colorName = (k: string): string => ((COLORS as string[]).includes(k) ? t(`trophy.color.${k}`) : (others.list.find((o) => o.key === k)?.name ?? k));
    const dot = (k: string): string => `<span class="inline-block h-3 w-3 shrink-0 rounded-full border border-slate-400 align-[-1px]" style="background:${esc(colorHex(k))}"></span>`;
    /** The model in the colour of the legend: every run but the base's takes it (the figure and the lettering, as the piece will be made). */
    const applyTint = (): void => {
        if (!painted || painted.uuid !== file?.uuid) return;
        const hex = tint ? colorHex(tint) : null;
        const base = cfg.baseHex.toLowerCase();
        paintGroups(stage.viewer, painted.groups.map((g) => (hex && g.hex.toLowerCase() !== base ? { ...g, hex } : g)), painted.tris);
    };
    /** The box of the placings: shown once a line gives a placing or a colour; the side picker by the sides of the base, the legend, the colours the farm lacks. */
    const showPlaces = (): void => {
        const rs = rows();
        // only for lines typed in the series box: the set has its colours in its own tiles
        const any = typedNames() && rs.some((r) => !!r.place || !!r.color);
        $('trophy-places').classList.toggle('hidden', !any);
        const here = placeSides();
        placeSideEl.querySelectorAll('option').forEach((o) => { o.hidden = !here.includes(o.value as PlaceSide); o.disabled = o.hidden; });
        if (here.length && !here.includes(placeSideEl.value as PlaceSide)) placeSideEl.value = here[0];
        const placed = rs.some((r) => !!r.place);
        $('trophy-place-side-row').classList.toggle('hidden', !placed || here.length === 0);
        $('trophy-place-none').classList.toggle('hidden', !placed || here.length > 0);
        const front = placeSide() === 'front';
        document.querySelector('[data-place-note="front"]')?.classList.toggle('hidden', !front);
        document.querySelector('[data-place-note="side"]')?.classList.toggle('hidden', front);
        // the taller base of the whole series, said with its height
        const tall = seriesPlaced();
        const heightNote = $('trophy-place-height');
        heightNote.textContent = tall ? t('trophy.places.height', { mm: placedHeight() }) : '';
        heightNote.classList.toggle('hidden', !tall);
        const count = new Map<string, number>();
        // a row without a colour of its own is in the participants' colour
        rs.forEach((r) => { const c = wantColor(r); if (c) count.set(c, (count.get(c) ?? 0) + 1); });
        const shown = [...count.keys()].filter(colorAvailable);
        const lacking = [...count.keys()].filter((k) => !colorAvailable(k));
        if (tint && !shown.includes(tint)) { tint = null; applyTint(); }
        const legend = $('trophy-legend');
        legend.innerHTML = '';
        shown.forEach((k) => {
            const b = document.createElement('button');
            b.type = 'button'; b.dataset.tint = k; b.setAttribute('aria-pressed', String(tint === k));
            b.className = `inline-flex min-h-8 items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium text-ink hover:border-ink ${tint === k ? 'border-ink ring-1 ring-ink' : 'border-line'}`;
            b.innerHTML = `${dot(k)}<span>${esc(colorName(k))}</span><span class="num text-muted">× ${count.get(k)}</span>`;
            b.addEventListener('click', () => { tint = tint === k ? null : k; applyTint(); showPlaces(); });
            legend.appendChild(b);
        });
        $('trophy-legend-row').classList.toggle('hidden', shown.length === 0);
        $('trophy-legend-row').classList.toggle('flex', shown.length > 0);
        const miss = $('trophy-color-missing');
        miss.textContent = lacking.length ? t('trophy.color.missing', { color: lacking.map(colorName).join(', ') }) : '';
        miss.classList.toggle('hidden', lacking.length === 0);
        showPlacePreview(rs);
    };
    /** The note over the stage while a colour of the legend is shown: where the placing of its rows will be (the model shows the colour only, no piece is made). */
    function showPlacePreview(rs: Row[]): void {
        const at = placeSide();
        const places = tint && at ? [...new Set(rs.filter((r) => r.place && colorOf(r) === tint).map((r) => r.place as string))] : [];
        const on = !!file && places.length > 0;
        placePreviewEl?.classList.toggle('hidden', !on); placePreviewEl?.classList.toggle('flex', on);
        if (!placePreviewEl || !on || !tint || !at) return;
        placePreviewEl.innerHTML = `${dot(tint)}<span>${esc(t('trophy.places.preview', { color: colorName(tint), place: places.join(', '), where: at === 'front' ? t('trophy.places.preview.front') : t(`trophy.places.at.${at}`) }))}</span>`;
    }
    const tooLong = (rs: Row[]): number => rs.findIndex((r, i) => bad(r, i));
    const renderList = (): void => {
        const list = $('trophy-list');
        const typed = namesEl.value.trim() !== '';
        list.innerHTML = '';
        const rs = rows();
        if (typed) {
            rs.forEach((r, i) => {
                const isBad = bad(r, i);
                const li = document.createElement('li');
                li.className = isBad ? 'font-medium text-danger' : 'text-ink';
                const c = wantColor(r);
                // the colour the piece is made in (its own, else the one chosen under the price); one the farm has no spool for is named and said
                // to be missing (the piece comes in the usual colours)
                const colour = !c ? '' : colorAvailable(c) ? ` ${dot(c)} <span class="text-muted">${esc(colorName(c))}</span>` : ` <span class="text-muted line-through">${esc(colorName(c))}</span> <span class="text-danger">${esc(t('trophy.color.out'))}</span>`;
                // the placing with where it goes ("1. místo (vpředu)"); a base with no side for it letters none, the placing only gives the colour
                const at = placeSide();
                const where = r.place && at ? ` <span class="text-muted">(${esc(t(`trophy.places.at.${at}`))})</span>` : '';
                li.innerHTML = `<span class="num text-muted">${i + 1}.</span> ${esc(r.name ?? '')}${r.dedication ? ` <span class="text-muted">/ ${esc(r.dedication)}</span>` : ''}${r.place ? ` <span class="text-muted">·</span> ${esc(r.place)}${where}` : ''}${colour}${isBad ? ` – ${esc(t('trophy.series.long', { mm: Math.round(plan?.face_max_mm ?? 130) }))}` : ''}`;
                list.appendChild(li);
            });
        }
        const total = rs.length;
        $('trophy-names-note').textContent = typed ? quantityError() || t('trophy.series.count', { n: total }) : t('trophy.series.hint', { max: cfg.maxPieces });
        showPlaces();
        showSet();
        showLead(rs);
    };
    /**
     * What the stage shows, said where the lines are typed (the owner, 6 Dec 2026: the lettering changed to the first line's placing while
     * the colour stayed the one of the single trophy): with lines typed the stage is their first piece – its text and its colour – and the
     * front fields wait until the lines are gone; a colour chosen under the price colours the pieces without one of their own.
     */
    function showLead(rs: Row[]): void {
        const first = typedNames() ? lead() : null;
        const note = $('trophy-series-preview');
        const overridden = $('trophy-text-series');
        overridden.classList.toggle('hidden', !first);
        if (!first) { note.textContent = ''; note.classList.add('hidden'); } else {
            const c = colorOf(first);
            const shade = pieceColor(first);
            // the colour as it will be made: its own, the one under the price, or the usual colours (a colour the farm lacks is named as missing)
            const colour = shade ? colorName(shade) : c ? `${colorName(c)} ${t('trophy.color.out')} → ${t('trophy.series_order.default_colors')}` : t('trophy.series_order.default_colors');
            const name = first.name ? [first.name, first.dedication ?? ''] : [nameEl.value.trim(), dedEl.value.trim()];
            const what = [...name, first.place ?? '', colour].filter((x) => x !== '').join(' · ');
            note.innerHTML = `${shade ? `${dot(shade)} ` : ''}${esc(t(rs.length > 1 ? 'trophy.series.preview' : 'trophy.series.preview.one', { what }))}`;
            note.classList.remove('hidden');
        }
        // the lines without a colour of their own take the participants' colour: said in the series box
        const tinted = crowdColor();
        const plain = !!first && rs.length > 1 && !!tinted && rs.some((r) => !colorOf(r));
        const tintNote = $('trophy-series-tint');
        tintNote.textContent = plain && tinted ? t('trophy.series.tint', { color: colorName(tinted) }) : '';
        tintNote.classList.toggle('hidden', !plain);
    }
    /** The text the server measures: the lines of the textarea, or the name and the second line of the tiles, at the size of the figure. */
    /** The lines the server measures: those typed in the series box, else the pieces of the set ("name; second line", one line one piece). */
    const fitNames = (): string => (typedNames() ? namesEl.value : rows().map((r) => `${(r.name ?? '').replace(/;/g, ',')}; ${(r.dedication ?? '').replace(/;/g, ',')}`).join('\n'));
    const planKey = (): string => JSON.stringify([fitNames(), nameEl.value.trim(), dedEl.value.trim(), sizeEl.value, radio('trophy_base'), sides(), placeSide()]);
    const refreshFit = async (): Promise<void> => {
        if (quantityError()) return;
        const key = planKey();
        const q = new URLSearchParams({ target_mm: sizeEl.value, names: fitNames(), name: nameEl.value.trim(), dedication: dedEl.value.trim(), count: '1', pedestal: radio('trophy_base') || cfg.defBase });
        Object.entries(sides()).forEach(([k, two]) => { q.set(`sides[${k}][0]`, (two as [string, string])[0]); q.set(`sides[${k}][1]`, (two as [string, string])[1]); });
        const at = placeSide();
        if (at) q.set('place_side', at);
        const res = await get<Plan>(`${cfg.api}/fit?${q.toString()}`).catch(() => null);
        if (key !== planKey()) return;
        if (!res?.ok) { syncLook(); return; }
        plan = res.body; planFor = key;
        if (plan.colors) offer = plan.colors;
        if (plan.others) others = plan.others;
        if (askRun) askSummary();
        $('trophy-text-limit').textContent = t('trophy.text.limit', { mm: Math.round(plan.face_max_mm) });
        renderList(); showPrice(); goState(); showSides();
        // A text measurement does not change the unit price or the quantity.
        // In particular, do not overwrite a price request or a retry in progress.
        if (quote && quote.count !== rows().length) soonPrice();
        syncLook();        // a colour the farm no longer has (or has again) changes what the stage is to show
    };
    let fitTimer: number | undefined;
    /** Once per edit, 300 ms after the last key: the server measures the text with the font. */
    const soonFit = (): void => { window.clearTimeout(fitTimer); fitTimer = window.setTimeout(() => { void refreshFit(); }, 300); };

    // ── the price and the button ────────────────────────────────────────────────────────────────────────────────
    const sizeChanged = (): boolean => kind !== 'photo' && madeLook?.mm != null && madeLook.mm !== Number(sizeEl.value);
    let pricing = false;
    const goState = (): void => {
        const rs = rows();
        const bad = !!quantityError() || tooLong(rs) >= 0 || sideBad() !== null;
        const retry = !!file && !quote && !bad && !pricing && !working && stage.cfg.next === 'farm';
        const label = retry ? t('trophy.quick.retry') : pricing ? t('trophy.price.working') : quote?.inquiry && rs.length > 1 ? t('trophy.go.inquiry') : quote ? t('param.go.buy', { price: money(quote.total) }) : (working ? t('trophy.go.working') : cfg.go);
        stage.go({ disabled: !file || working || bad || pricing, label, run: retry ? retryQuote : order });
        if (stageGoBar) stageGoBar.hidden = !file;
    };
    const priceNow = async (): Promise<void> => {
        if (!file) return;
        window.clearTimeout(quoteTimer);
        const mine = ++seq;
        const rs = rows();
        if (sizeChanged() || quantityError() || tooLong(rs) >= 0) { pricing = false; quote = null; showPrice(); goState(); return; }
        pricing = true; quote = null; showPrice(); goState();
        const copies = groups(rs).map((g) => g.copies).join(',');
        const res = await get<{ quote: Quote | null }>(`${cfg.api}/${file.uuid}/quote?copies=${copies}&material=${encodeURIComponent(stage.material())}`).catch(() => null);
        if (mine !== seq) return;
        pricing = false;
        quote = res?.ok && res.body?.quote?.count === rows().length ? res.body.quote : null;
        showPrice(); goState();
    };
    const soonPrice = (): void => {
        if (!file) return;
        ++seq;
        window.clearTimeout(quoteTimer);
        quote = null; pricing = !quantityError() && tooLong(rows()) < 0;
        showPrice(); goState();
        if (pricing && !sizeChanged()) quoteTimer = window.setTimeout(() => { void priceNow(); }, 400);
    };
    const retryQuote = async (): Promise<void> => {
        if (working || pricing) return;
        // A retry can precede the text-fit response. Only a change of height
        // requires a different file for pricing.
        if (!sizeChanged()) await priceNow();
        else { window.clearTimeout(timer); await remake(); }
    };
    $('trophy-retry').addEventListener('click', () => { void retryQuote(); });
    const showPrice = (): void => {
        const rs = rows();
        showSet();
        const amount = $('trophy-price-amount'); const note = $('trophy-price-note'); const disc = $('trophy-discount'); const inq = $('trophy-inquiry-note');
        disc.classList.add('hidden'); inq.classList.add('hidden');
        $('trophy-retry').classList.add('hidden');
        if (quantityError()) { amount.textContent = '–'; note.textContent = quantityError(); return; }
        if (pricing) { amount.textContent = '–'; note.textContent = t('trophy.price.working'); return; }
        if (tooLong(rs) >= 0) { amount.textContent = '–'; note.textContent = t('trophy.error.name_too_long', { mm: Math.round(plan?.face_max_mm ?? 130) }); return; }
        const badSide = sideBad();
        if (badSide) { amount.textContent = '–'; note.textContent = badSide.message; return; }
        if (!quote) { $('trophy-retry').classList.toggle('hidden', !file); amount.textContent = '–'; note.textContent = file ? t('trophy.price.none') : ''; return; }
        if (quote.single && quote.three) {
            const total = fromCzk(quote.total);
            const n = quote.count;
            amount.textContent = amountText(total);
            note.textContent = n === 1 ? offerWords(disc, 'trophy') : offerWords(disc, 'average', { n, unit: average(total, n) });
            const batch = n === 1 ? fromCzk(quote.three) : total;
            const savings = fromCzk(quote.single) * (n === 1 ? 3 : n) - batch;
            disc.textContent = offerWords(disc, n === 1 ? 'three' : 'saved', { saving: amountText(savings), total: amountText(batch) });
            disc.classList.toggle('hidden', savings < 0.005);
            return;
        }
        if (rs.length === 1) { amount.textContent = money(quote.total); note.textContent = t('trophy.price.one'); return; }
        if (quote.inquiry) { amount.textContent = '–'; note.textContent = ''; inq.textContent = t('trophy.inquiry.we_send'); inq.classList.remove('hidden'); return; }
        // pieces × the price of one piece by the height of the figure (docs/AX.md §19)
        amount.textContent = money(quote.total);
        note.textContent = t('trophy.price.series', { n: quote.count, unit: quote.unit !== null ? money(quote.unit) : '–' });
    };
    const statusLine = (): void => {
        const el = $('tool-status');
        stage.viewer.checkBed(false);
        el.innerHTML = file?.bbox ? `<span class="font-medium">${esc(t('trophy.status.size', { mm: `${Math.round(file.bbox.x)} × ${Math.round(file.bbox.y)} × ${Math.round(file.bbox.z)}` }))}</span>` : `<span class="text-muted">${esc(t('toolpage.status.empty'))}</span>`;
    };

    // ── the model on the stage ──────────────────────────────────────────────────────────────────────────────────
    /** The figure in the colours it prints in (gold figure, black base, gold name): the coloured twin replaces the grey model when it is ready. */
    const colour = async (base: FileInfo): Promise<void> => {
        try {
            const twin = await stage.untilReady(await stage.fetchFile(base.print_uuid as string), 60);
            if (file?.uuid !== base.uuid || twin.status !== 'ready' || !twin.stl_url || !twin.groups?.length) return;
            // the colour runs come with the preview of a painted file (the header of its STL), else from its description
            const { geom, groups } = await loadView(twin.stl_url);
            if (file?.uuid !== base.uuid) return;
            stage.show(geom, { kind: twin.kind ?? null, flat: radio('trophy_style') === 'lowpoly' });
            const tris = geom.index ? geom.index.count / 3 : geom.attributes.position.count / 3;
            const runs = (groups ?? twin.groups) as ColorGroup[];
            if (!paintGroups(stage.viewer, runs, tris)) { stage.show(await loadGeometryFromUrl(base.stl_url as string), { kind: base.kind ?? null, flat: radio('trophy_style') === 'lowpoly' }); return; }
            // the runs stay at hand: a dot of the legend shows the model in the colour of a placing
            painted = { uuid: base.uuid, groups: runs, tris };
            if (tint) applyTint();
        } catch (e) { console.debug('trophy colours not applied, the grey model stays', e); }
    };
    const useFile = async (info: FileInfo): Promise<boolean> => {
        const ready = await stage.untilReady(info, 120);
        if (ready.status !== 'ready' || !ready.stl_url) { stage.busy(false); say(t('trophy.upload.failed')); stage.error(t('trophy.upload.failed')); return false; }
        file = ready;
        stage.show(await loadGeometryFromUrl(ready.stl_url), { kind: ready.kind ?? null, flat: radio('trophy_style') === 'lowpoly' });
        // the trophy can be downloaded like every tool's model (the menu stayed empty, so the button was always grey; with the
        // farm closed it is the page's only way on: Roman, 9 Dec 2026)
        stage.fileDownloads(ready);
        stage.busy(false); stage.error(null); say('');
        stage.revealStage();
        if (fresh) {
            fresh = false;
            const empty = nameEl.value.trim() === '' && dedEl.value.trim() === '' && !nameEl.disabled;
            hint(empty);
            if (empty && !coarse) focusCalm(nameEl);
        }
        if (ready.print_uuid) void colour(ready);
        statusLine(); showBases(); showValues(); stale(); renderList(); goState();
        if (looking !== 'front' && !sides()[looking]) looking = 'front';
        await priceNow();
        return true;
    };
    /** Another base, name or height: a new file from the closed figure, half a second after the last touch. */
    const remake = async (): Promise<boolean> => {
        if (!file || working || quantityError() || tooLong(rows()) >= 0) return false;
        if (sideBad()) { showSides(); goState(); return false; }        // a side that does not fit is not asked of the server again: the trophy on the stage stays
        const sent = sides();
        working = true; goState(); stage.busy(true, t('trophy.making'));
        // a second or two is the small badge over the model (the card stays at the top of a phone's window, so it is in view); a re-make that
        // takes longer gets the whole show of dots, as the first make does
        let mine = false;        // the dots are this re-make's own (not a generation's that runs beside it)
        const long = window.setTimeout(() => { if (busyPhoto || dots) return; mine = true; stage.busy(false); showWork(t('trophy.making'), null); }, LONG_MS);
        let shown = false;
        try {
            const body = options();
            const res = await post(`${cfg.api}/${file.uuid}/base`, JSON.stringify(body), true);
            const b = await res.json().catch(() => ({})) as { file?: FileInfo; message?: string; error?: string; side?: PlaceSide };
            if (b.file) madeLook = { uuid: b.file.uuid, key: lookOf(body), mm: Number(body.target_mm) };
            if (res.status === 422 && b.error === 'side_too_long' && b.side) {
                // the lettering of a side (or the front with a placing) does not fit its real width: said at the side's fields and over the viewer; the trophy stays as it was
                sideRefused = { side: b.side, text: refusedText(b.side, sent), message: b.message ?? t('trophy.error.failed') };
                showSides(); showPrice(); say(sideRefused.message); return false;
            }
            if (!res.ok || !b.file) { say(b.message ?? t('trophy.error.failed')); return false; }
            shown = await useFile(b.file);
        } catch { say(t('trophy.error.failed')); } finally {
            window.clearTimeout(long);
            stage.busy(false);
            if (mine && dots) await endWork(shown);
            working = false;
            if (!shown && sizeChanged()) { pricing = false; showPrice(); }
            goState();
        }
        // what was typed or chosen while it was being made: made too (only after a success, so that a failing make is not asked again and again)
        if (shown) syncLook();
        return shown;
    };
    /** The stage is made again (half a second after the last touch) when it does not show what the page now says: the front or the first piece, its colour, its base. */
    function syncLook(): void { if (file && !working && !quantityError() && !looksMade()) soonRemake(); }
    // any change asks the server anew: a side refused for its width may fit a bigger figure, a taller or a wider base
    const soonRemake = (): void => {
        sideRefused = null;
        window.clearTimeout(timer);
        timer = window.setTimeout(() => { if (!looksMade()) void remake(); }, 500);
    };

    // ── the three ways in ───────────────────────────────────────────────────────────────────────────────────────
    /** A ready-made figure or a model of the visitor's own gets its base: the window gives way to the dots until the trophy stands on the stage (as for a photo). */
    const makeFrom = async (body: Record<string, unknown>): Promise<void> => {
        say(''); stage.error(null); showWork(t('trophy.making'), null);
        try {
            const sent = { ...options(), ...body };
            const res = await post(`${cfg.api}/make`, JSON.stringify(sent), true);
            const b = await res.json().catch(() => ({})) as { file?: FileInfo; message?: string; error?: string; side?: PlaceSide };
            if (b.file) madeLook = { uuid: b.file.uuid, key: lookOf(sent), mm: Number(sent.target_mm) };
            if (res.status === 422 && b.error === 'side_too_long' && b.side) sideRefused = { side: b.side, text: refusedText(b.side, sides()), message: b.message ?? '' };
            if (!res.ok || !b.file) { failWork(b.message ?? t('trophy.error.failed')); showSides(); return; }
            if (await useFile(b.file)) { await endWork(true); syncLook(); } else failWork(t('trophy.upload.failed'));
        } catch { failWork(t('trophy.error.failed')); }
    };

    // ── the question every way ends with: what is to be written on the trophy (the owner, 3 Dec 2026: "vybere trofej a hned se ho to zeptá na nápis
    //    na podstavec a vysvětlení, že to lze později změnit"). What is typed goes with the first make request: the trophy comes with its lettering. ──
    const pickEl = $('trophy-pick');
    const askEl = $('trophy-ask');
    const askName = $('trophy-ask-name') as HTMLInputElement;
    const podium = $('trophy-podium') as HTMLInputElement;
    const askDed = $('trophy-ask-ded') as HTMLInputElement;
    const askMsg = $('trophy-ask-msg');
    let checking = false;
    const askSummary = (): void => {
        const podiumSize = podium.checked ? 3 : 1;
        const max = cfg.maxPieces - podiumSize;
        if (askCount) askCount.max = String(max);
        const invalid = !!askCount && !askCount.validity.valid;
        const n = podiumSize + Number(askCount?.value || 0);
        const price = cfg.bands.find(([mm]) => Number(sizeEl.value) <= mm * (1 + cfg.tolerance) + 1e-6)?.[1];
        const unavailable = MEDALS.slice(0, podiumSize).filter((k) => !colorAvailable(k));
        const colors = $('trophy-ask-colors');
        colors.textContent = unavailable.length ? t('trophy.quick.colors', { color: unavailable.map(colorName).join(', ') }) : '';
        colors.classList.toggle('hidden', !unavailable.length);
        const summary = $('trophy-ask-total');
        summary.textContent = invalid ? '' : [t('trophy.quick.total', { n }),
            price && !$('trophy-ask-figure').classList.contains('hidden') ? t('trophy.quick.estimate', { price: money(n * price) }) : '',
        ].filter(Boolean).join(' · ');
        askMsg.textContent = invalid ? t('trophy.quick.quantity', { max }) : '';
        askMsg.classList.toggle('hidden', !invalid);
        askCount?.setAttribute('aria-invalid', String(invalid));
        $('trophy-podium-note').classList.toggle('hidden', !podium.checked);
        for (const id of ['trophy-ask-go', 'trophy-ask-skip']) ($<HTMLButtonElement>(id)).disabled = checking || invalid;
    };
    podium.addEventListener('change', askSummary);
    askCount?.addEventListener('input', askSummary);
    sizeEl.addEventListener('input', () => { if (askRun) askSummary(); });
    const variantsEl = $('trophy-variants');
    let askRun: (() => void) | null = null;       // what goes on once the question is answered
    let chosen = '';                              // the ready-made figure chosen: the sport's first one, or the variant clicked
    const showStep = (asking: boolean): void => { pickEl.classList.toggle('hidden', asking); askEl.classList.toggle('hidden', !asking); askEl.classList.toggle('flex', asking); drop.scrollTop = 0; if (drop.getBoundingClientRect().top < 0) drop.scrollIntoView({ block: 'start' }); };
    const pickVariant = (key: string): void => {
        chosen = key;
        variantsEl.querySelectorAll<HTMLButtonElement>('[data-figure]').forEach((b) => {
            const on = b.dataset.figure === key;
            b.setAttribute('aria-checked', String(on));
            ['border-ink', 'ring-2', 'ring-ink'].forEach((c) => b.classList.toggle(c, on));
            b.classList.toggle('border-line', !on);
        });
    };
    /** Shows the question; `sport` is the tile of a ready-made figure, whose figures are then offered beside it (the first one chosen). */
    const ask = (run: () => void, sport?: HTMLElement): void => {
        askRun = run; say(''); askMsg.classList.add('hidden');
        // Keep the draft when the visitor goes back to compare two sports.
        if (!askName.dataset.started) {
            askName.value = nameEl.value; askDed.value = dedEl.value;
            if (askCount) askCount.value = String(crowdCount());
            askName.dataset.started = 'true';
        }
        $('trophy-ask-figure').classList.toggle('hidden', !sport);
        if (sport) {
            $('trophy-ask-sport').textContent = sport.dataset.label ?? '';
            let list: { key: string; image: string }[] = [];
            try { list = JSON.parse(sport.dataset.variants ?? '[]') as { key: string; image: string }[]; } catch { list = []; }
            variantsEl.innerHTML = '';
            list.forEach((v, i) => {
                const b = document.createElement('button');
                b.type = 'button'; b.dataset.figure = v.key; b.setAttribute('role', 'radio');
                b.setAttribute('aria-label', (variantsEl.dataset.item ?? ':n').replace(':n', String(i + 1)));
                b.className = 'overflow-hidden rounded-lg border border-line bg-white p-1 hover:border-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-action';
                const img = document.createElement('img');
                img.src = v.image; img.alt = ''; img.width = 150; img.height = 150; img.className = 'mx-auto block aspect-square w-full object-contain';
                b.appendChild(img);
                b.addEventListener('click', () => pickVariant(v.key));
                variantsEl.appendChild(b);
            });
            pickVariant(list[0]?.key ?? sport.dataset.sport ?? '');
        }
        showStep(true);
        askSummary();
        if (!coarse) focusCalm(askName);          // no keyboard popping up on a phone
    };
    /** "Pokračovat" (with the lines typed) or "Bez nápisu": the lines go to the fields of the panel, are measured like there, and the way goes on. */
    const askDone = async (withText: boolean): Promise<void> => {
        if (!askRun || checking || (askCount && !askCount.reportValidity())) return;
        const run = askRun;
        checking = true;
        askSummary();
        const button = $('trophy-ask-go');
        const label = button.textContent;
        button.textContent = t('trophy.go.working');
        askEl.setAttribute('aria-busy', 'true');
        askEl.inert = true;
        try {
            const set = podium.checked;
            medalOn.gold = true; medalOn.silver = set; medalOn.bronze = set;
            view = 'gold';
            for (const k of MEDALS) {
                medalName(k).value = withText ? (k === 'gold' && askName.value.trim() ? askName.value.trim() : set ? t('trophy.quick.' + k) : '') : '';
                medalDed(k).value = withText ? askDed.value.trim() : '';
            }
            if (askCount) countEl.value = String(Number(askCount.value || 0));
            renderList();
            window.clearTimeout(fitTimer);
            if (nameEl.value || dedEl.value) {
                await refreshFit();
                if (tooLong(rows()) >= 0) {
                    askMsg.textContent = t('trophy.error.name_too_long', { mm: Math.round(plan?.face_max_mm ?? 130) });
                    askMsg.classList.remove('hidden');
                    return;
                }
            }
            askRun = null; fresh = true; showStep(false);
            run();
        } finally {
            checking = false;
            button.textContent = label;
            askEl.removeAttribute('aria-busy');
            askEl.inert = false;
            for (const id of ['trophy-ask-go', 'trophy-ask-skip']) $<HTMLButtonElement>(id).disabled = false;
        }
    };
    $('trophy-ask-go').addEventListener('click', () => { void askDone(true); });
    $('trophy-ask-skip').addEventListener('click', () => { void askDone(false); });
    $('trophy-ask-back').addEventListener('click', () => { askRun = null; showStep(false); });
    askName.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); askDed.focus(); } });
    askDed.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); void askDone(true); } });
    drop.querySelectorAll<HTMLButtonElement>('[data-sport]').forEach((b) => b.addEventListener('click', () => ask(() => { kind = 'figure'; void makeFrom({ figure: chosen }); }, b)));
    // Start from the photographed figure only during selection. Keep the customer's own inscription.
    const samples = document.querySelector<HTMLDialogElement>('#print-samples');
    const chess = drop.querySelector<HTMLButtonElement>('[data-sport="chess"]');
    if (samples && chess) {
        const variants = JSON.parse(chess.dataset.variants ?? '[]') as { key: string }[];
        const picking = () => !!pickEl.offsetWidth && !checking && !drop.closest('[inert]');
        samples.querySelectorAll<HTMLButtonElement>('[data-print-variant]').forEach(button => {
            const key = button.dataset.printVariant!;
            if (!variants.some(v => v.key === key)) return;
            document.querySelectorAll('[data-open-prints]').forEach(trigger =>
                trigger.addEventListener('click', () => { button.hidden = !picking(); }));
            button.onclick = () => {
                if (!picking()) return;
                samples.close();
                chess.click();
                pickVariant(key);
                askEl.scrollIntoView({ block: 'nearest' });
            };
        });
    }
    drop.querySelectorAll<HTMLButtonElement>('[data-open-way]').forEach((button) => button.addEventListener('click', () => {
        const animal = button.dataset.openWay === 'pet';
        const target = drop.querySelector<HTMLElement>(animal ? 'details[data-way="photo"]' : '[data-other-ways]');
        if (!target) return;
        if (animal) {
            target.setAttribute('open', '');
            target.querySelector<HTMLInputElement>('input[value="pet"]')?.click();
        }
        focusCalm(target.querySelector<HTMLElement>('summary') ?? target);
        target.scrollIntoView({ block: 'start' });
    }));
    // the search over the figures: by the name as it reads, accents or not ("hokej", "sachy")
    const plain = (x: string): string => x.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    const findEl = document.getElementById('trophy-figure-find') as HTMLInputElement | null;
    findEl?.addEventListener('input', () => {
        const q = plain(findEl.value);
        let shown = 0;
        drop.querySelectorAll<HTMLButtonElement>('[data-sport]').forEach((el) => { const on = q === '' || plain(el.dataset.name ?? '').includes(q) || (el.dataset.sport ?? '').includes(q); el.classList.toggle('hidden', !on); if (on) shown++; });
        document.getElementById('trophy-figure-none')?.classList.toggle('hidden', shown > 0);
    });
    const uploadModel = async (f: File): Promise<void> => {
        say(''); stage.error(null); showWork(t('trophy.upload.working'), null);
        try { const up = await uploadFile(f); const ready = await stage.untilReady(up, 120); if (ready.status !== 'ready') { failWork(t('trophy.upload.failed')); return; } kind = 'file'; await makeFrom({ file: ready.uuid }); } catch (e) { failWork((e as Error).message || t('trophy.upload.failed')); }
    };
    $('trophy-file-pick').addEventListener('click', () => $('trophy-file').click());
    $('trophy-file').addEventListener('change', () => { const el = $('trophy-file') as HTMLInputElement; const f = el.files?.[0]; el.value = ''; if (f) ask(() => { void uploadModel(f); }); });

    // ── the generator at work (a photo, a description): the logo of dots over the viewer with the phase and the percent ──
    let dots: Particles | null = null;
    const LONG_MS = 4000;        // a re-make longer than this shows the dots instead of the small badge
    /** The dots come (once) and say what is going on; the window of the ways is under them and comes back if the work fails. */
    const showWork = (text: string, percent: number | null = 0): void => {
        const box = viewerBox();
        // the page goes to the dots once the window has given way to them (a phone: the window is as tall as its tiles, the dots take its place)
        if (box && !dots) { dots = startParticles(box); requestAnimationFrame(() => { stage.revealStage(); }); }
        if (dots) dots.say(text, percent); else stage.busy(true, text);
    };
    /** The work failed: the dots scatter, the window is back and says why. */
    const failWork = (text: string, loud = false): void => {
        const had = dots;
        dots = null; stage.busy(false);
        say(text);
        // with a model already on the stage the window (and its line) is gone: the reason goes over the viewer
        const over = loud || !!file;
        if (over) stage.error(text);
        // the reason is said where the visitor looks: the page goes to it once the window is back (on a phone it is taller than the screen)
        void (had ? had.fail() : Promise.resolve()).then(() => { revealIfHidden(over ? $('tool-error') : msgEl, 'center'); });
    };
    /**
     * A figure that was not started or did not come out (refusal.ts; the owner's phone, 5 Dec 2026: the reason was one small line
     * under the whole window): the window is back, the way that was used is open and a lasting box right above its button says why
     * and what to do here (a whole-body photo, a ready-made figure, a description). The photo, the words and the lettering stay.
     */
    const refuse = (way: 'photo' | 'describe', status: number, body: RefusalBody | null): void => {
        const r = refusalOf(status, body);
        failWork('');
        if (file) { stage.error(r.text); return; }        // a model already stands on the stage: the window is gone, the reason goes over the viewer
        const box = drop.querySelector<HTMLDetailsElement>(`details[data-way="${way}"]`);
        const go = way === 'photo' ? photoGo : describeGo;
        if (!box || !go) { say(r.text); return; }
        box.open = true;
        showRefusal(go, 'before', r);
    };
    let failedWith: string | null = null;         // the error of the generation `follow` last saw fail (photo_unfit: the model did not match the photo)
    /** Waits for a generation to end, telling its percent; null when it did not end with a model. */
    const follow = async (first: Generation, text: string): Promise<Generation | null> => {
        let g: Generation | null = first;
        while (g && g.status !== 'done' && g.status !== 'failed') {
            const now: Generation = g;
            showWork(text, Math.max(5, Math.round(now.progress ?? 0)));
            await new Promise((r) => setTimeout(r, 2000));
            const next: { ok: boolean; body: { generation: Generation } } | null = await get<{ generation: Generation }>(`${cfg.show}/${now.token}`).catch(() => null);
            g = next?.ok ? next.body.generation : null;
        }
        failedWith = g?.status === 'failed' ? (g.error ?? null) : null;
        return g && g.status === 'done' && g.file ? g : null;
    };
    /** The model is here: it is drawn under the dots, which fade only when it stands on the stage. */
    const endWork = async (shown: boolean): Promise<void> => {
        if (shown) { dots?.say(t('trophy.done'), 100); await dots?.finish(); } else void dots?.fail();
        dots = null;
    };

    // the photo: a person or an animal, made into a figure by the generator of the figure page
    let photoFile: File | null = null;
    const generate = async (f: File): Promise<void> => {
        kind = 'photo';
        showBases();
        busyPhoto = true; say(''); clearRefusals(drop); stage.error(null); showWork(t('trophy.photo.working')); updateDescribe();
        try {
            const small = await shrinkPhoto(f);
            if (overLimit(small, cfg.maxMb)) { failWork(t('photo.too_big')); return; }
            const o = options();
            const data = new FormData();
            data.set('tool', 'trophy');
            data.set('image', small); data.set('kind', radio('trophy_subject') || 'figure'); data.set('pedestal', String(o.pedestal)); data.set('target_mm', String(o.target_mm)); data.set('style', pet() ? (o.style === 'lowpoly' ? 'lowpoly' : 'realistic') : String(o.style));
            if (o.style === 'lowpoly') data.set('faces', String(o.faces));
            if (o.pedestal_h) data.set('pedestal_h', String(o.pedestal_h));
            if (o.name) data.set('pedestal_name', String(o.name));
            if (o.dedication) data.set('pedestal_dedication', String(o.dedication));
            if (consent?.checked || drop.querySelector('[data-consent-row]:not(.hidden)')) data.set('consent', '1');
            const res = await post(cfg.generate, data).catch(() => null);
            if (!res) { refuse('photo', 0, null); return; }
            const b = await res.json().catch(() => null) as (RefusalBody & { generation?: Generation }) | null;
            if (!res.ok || !b?.generation) { refuse('photo', res.status, b); return; }
            const g = await follow(b.generation, t('trophy.photo.working'));
            if (!g?.file) { refuse('photo', 0, { code: failedWith === 'photo_unfit' ? 'unfit' : failedWith === 'photo_not_prepared' ? 'not_prepared' : 'failed' }); return; }
            kind = 'photo';
            madeWith = { style: String(o.style), faces: Number(o.faces), size: Number(o.target_mm) };
            // the generator knows the two lines of the front only: the placing, the colour, the series' base and the other sides come with a new base, at once
            madeLook = { uuid: g.file.uuid, key: lookOf({ ...o, sides: {}, place: '', figure_color: null, series_placed: false }) };
            const shown = await useFile(g.file);
            await endWork(shown);
            if (shown) syncLook();
        } catch { refuse('photo', 0, { code: 'failed' }); } finally { busyPhoto = false; stage.busy(false); updatePhoto(); updateDescribe(); }
    };

    // the description: the generator makes a statuette from the words (the server leads them with "a trophy statuette"), then it gets its
    // base like a model of the visitor's own, so the style, the size, the base and the lines need no generator afterwards
    const describeEl = document.getElementById('trophy-describe') as HTMLTextAreaElement | null;
    const describeGo = document.getElementById('trophy-describe-go') as HTMLButtonElement | null;
    const words = (): string => (describeEl?.value ?? '').trim().replace(/\s+/g, ' ');
    function updateDescribe(): void { if (describeGo) describeGo.disabled = busyPhoto || words().length < cfg.textMin; }
    const describe = async (): Promise<void> => {
        const text = words();
        if (text.length < cfg.textMin || text.length > cfg.textMax) { say(t('trophy.describe.need', { min: cfg.textMin, max: cfg.textMax })); return; }
        if (busyPhoto) return;
        busyPhoto = true; say(''); clearRefusals(drop); stage.error(null); showWork(t('trophy.describe.working')); updateDescribe(); updatePhoto();
        try {
            const res = await post(cfg.generate, JSON.stringify({ prompt: text, tool: 'trophy', target_mm: Number(sizeEl.value) }), true).catch(() => null);
            if (!res) { refuse('describe', 0, null); return; }
            const b = await res.json().catch(() => null) as (RefusalBody & { generation?: Generation }) | null;
            if (!res.ok || !b?.generation) { refuse('describe', res.status, b); return; }
            const g = await follow(b.generation, t('trophy.describe.working'));
            if (!g) { refuse('describe', 0, { code: 'failed', error: 'failed', message: t('trophy.describe.failed') }); return; }
            showWork(t('trophy.making'), 100);
            const sent = options();
            const made = await post(`${cfg.api}/make`, JSON.stringify({ ...sent, generation: g.token }), true);
            const m = await made.json().catch(() => ({})) as { file?: FileInfo; message?: string };
            if (!made.ok || !m.file) { failWork(m.message ?? t('trophy.describe.failed')); return; }
            kind = 'file';
            madeLook = { uuid: m.file.uuid, key: lookOf(sent), mm: Number(sent.target_mm) };
            const shown = await useFile(m.file);
            await endWork(shown);
            if (shown) syncLook();
        } catch { failWork(t('trophy.describe.failed')); } finally { busyPhoto = false; stage.busy(false); updateDescribe(); updatePhoto(); }
    };
    describeEl?.addEventListener('input', () => { say(''); clearRefusals(drop); updateDescribe(); });
    const askDescribe = (): void => {
        const text = words();
        if (text.length < cfg.textMin || text.length > cfg.textMax) { say(t('trophy.describe.need', { min: cfg.textMin, max: cfg.textMax })); return; }
        if (!busyPhoto) ask(() => { void describe(); });
    };
    describeEl?.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); askDescribe(); } });
    describeGo?.addEventListener('click', askDescribe);
    updateDescribe();
    let updatePhoto = (): void => undefined;
    if (photoInput && photoGo && consent) {
        const input = photoInput; const go = photoGo; const box = consent;
        const showPhoto = (): void => {
            const f = input.files?.[0];
            const img = drop.querySelector<HTMLImageElement>('[data-photo-preview]')!;
            if (img.src.startsWith('blob:')) URL.revokeObjectURL(img.src);
            if (f) img.src = URL.createObjectURL(f); else img.removeAttribute('src');
            img.classList.toggle('hidden', !f);
        };
        const put = (f: File): void => { const dt = new DataTransfer(); dt.items.add(f); input.files = dt.files; input.dispatchEvent(new Event('change')); };
        const rowsEl = [...drop.querySelectorAll<HTMLElement>('[data-consent-row]')];
        const labels = [...drop.querySelectorAll<HTMLElement>('[data-consent-label]')];
        let revealed = false;
        const consentOk = (): boolean => (rowsEl.length > 0 && !revealed) || box.checked;
        const syncConsent = (): void => { if (rowsEl.length) { rowsEl.forEach((r) => r.classList.toggle('hidden', revealed)); labels.forEach((l) => l.classList.toggle('hidden', !revealed)); } };
        updatePhoto = (): void => {
            const why = !input.files?.length ? '' : !consentOk() ? t('trophy.need_consent') : '';
            blockerEl.textContent = why; blockerEl.classList.toggle('hidden', why === '');
            go.disabled = busyPhoto || !input.files?.length || !consentOk();
        };
        drop.querySelector('[data-consent-change]')?.addEventListener('click', () => { revealed = true; box.checked = false; syncConsent(); updatePhoto(); focusCalm(box); const url = rowsEl[0]?.dataset.url; if (url) void post(url, null).catch(() => undefined); });
        box.addEventListener('change', updatePhoto);
        $('trophy-photo-pick').addEventListener('click', () => input.click());
        document.getElementById('trophy-photo-shot')?.addEventListener('change', (e) => { const s = e.target as HTMLInputElement; const f = s.files?.[0]; s.value = ''; if (f) put(f); });
        input.addEventListener('change', () => { say(''); clearRefusals(drop); photoFile = input.files?.[0] ?? null; showPhoto(); updatePhoto(); });
        document.querySelectorAll<HTMLInputElement>('input[name="trophy_subject"]').forEach((r) => r.addEventListener('change', () => { showBases(); }));
        const touch = coarse;
        drop.querySelectorAll<HTMLElement>('[data-touch-only]').forEach((el) => el.classList.toggle('hidden', !touch));
        drop.querySelectorAll<HTMLElement>('[data-desktop-only]').forEach((el) => el.classList.toggle('hidden', touch));
        syncConsent(); updatePhoto();
        go.addEventListener('click', () => { const f = input.files?.[0]; if (!f) { say(t('trophy.need_photo')); return; } if (!consentOk()) { say(t('trophy.need_consent')); return; } ask(() => { void generate(f); }); });
    }
    $('trophy-regen-go').addEventListener('click', () => { if (photoFile) { $('trophy-regen').classList.add('hidden'); void generate(photoFile); } });

    // a file or a photo dropped on the empty viewer
    const area = document.getElementById('tool-empty') ?? drop;
    area.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('border-ink'); });
    area.addEventListener('dragleave', () => drop.classList.remove('border-ink'));
    area.addEventListener('drop', (e) => {
        e.preventDefault(); drop.classList.remove('border-ink');
        const f = e.dataTransfer?.files?.[0];
        if (!f) return;
        if (f.type.startsWith('image/') && photoInput) { const dt = new DataTransfer(); dt.items.add(f); photoInput.files = dt.files; photoInput.dispatchEvent(new Event('change')); drop.querySelector<HTMLDetailsElement>('details[data-way="photo"]')?.setAttribute('open', ''); } else ask(() => { void uploadModel(f); });
    });

    // ── the tiles ───────────────────────────────────────────────────────────────────────────────────────────────
    const changed = (needsFile: boolean): void => { showValues(); showBases(); stale(); if (needsFile) soonRemake(); };
    sizeEl.addEventListener('input', () => {
        showValues(); stale();
        if (file && kind !== 'photo') soonPrice();
    });
    sizeEl.addEventListener('change', () => { soonFit(); changed(kind !== 'photo'); });
    facesEl.addEventListener('input', showValues);
    facesEl.addEventListener('change', () => changed(kind !== 'photo'));
    heightEl.addEventListener('input', showValues);
    heightEl.addEventListener('change', () => changed(true));
    document.querySelectorAll<HTMLInputElement>('input[name="trophy_style"]').forEach((r) => r.addEventListener('change', () => changed(kind !== 'photo')));
    document.querySelectorAll<HTMLInputElement>('input[name="trophy_base"]').forEach((r) => r.addEventListener('change', () => { soonFit(); changed(true); }));
    // the colour of one trophy: the model is made again in it (the base and the lines as they are), "Jiná barva" brings the trophy's own colours back
    // ── the tournament set: a winner's tile on or off, the participants' count, lines and colour; the stage follows the kind being set ──
    /** The set changed: the list, the price, the measured lines and the stage (a kind gone from the set leaves the stage to the first one there is). */
    const setChanged = (): void => { renderList(); soonFit(); soonPrice(); syncLook(); };
    document.querySelectorAll<HTMLButtonElement>('[data-medal]').forEach((b) => b.addEventListener('click', () => {
        const k = b.dataset.medal as Medal;
        // the last piece of the set stays: a set without a winner's trophy needs a participant
        if (medalOn[k] && kinds().length === 1) { $('trophy-set-total').textContent = t('trophy.set.last'); return; }
        medalOn[k] = !medalOn[k];
        if (medalOn[k]) { view = k; if (!coarse) focusCalm(medalName(k)); }
        setChanged();
    }));
    document.querySelectorAll<HTMLInputElement>('input[name="trophy_crowd_color"]').forEach((r) => r.addEventListener('change', () => { if (crowdCount() > 0 && !typedNames()) view = 'crowd'; showSet(); setChanged(); }));
    viewEl?.querySelectorAll<HTMLButtonElement>('[data-view]').forEach((b) => b.addEventListener('click', () => { view = b.dataset.view as View; showSet(); syncLook(); }));
    // Editing the inscription previews its piece. A quantity edit keeps the current view.
    document.querySelectorAll<HTMLInputElement>('#trophy-set [data-group]').forEach((el) => el.addEventListener('focus', () => {
        const k = el.dataset.group as View;
        if (el !== countEl && !typedNames() && kinds().includes(k) && view !== k) { view = k; showSet(); syncLook(); }
    }));
    [crowdNameEl, crowdDedEl].forEach((el) => el.addEventListener('input', () => { view = 'crowd'; setChanged(); }));
    // the front fields: the stage shows them unless lines are typed in the series box (then its first piece stands there)
    [nameEl, dedEl, ...(['silver', 'bronze'] as Medal[]).flatMap((k) => [medalName(k), medalDed(k)])].forEach((el) => el.addEventListener('input', () => {
        if (el.value.trim() !== '') { hintOff = true; hint(false); }
        const k = (el.dataset.group ?? 'gold') as View;
        if (!typedNames()) view = k;
        soonFit(); renderList(); goState(); syncLook();
    }));
    // the other sides: the button opens their tile, the picker chooses whose two lines the fields hold, the model turns to the side being typed
    const sideAdd = $('trophy-side-add');
    const sideBox = $('trophy-side-box');
    sideAdd.addEventListener('click', () => {
        const open = sideBox.classList.toggle('hidden') === false;
        sideAdd.setAttribute('aria-expanded', String(open));
        if (open) { showSides(); if (!coarse) focusCalm(side1); }
    });
    const sideTyped = (): void => {
        const k = sideNow();
        sideText[k] = [side1.value, side2.value];
        sideRefused = null;
        showSides(); showPrice(); goState(); soonFit();
        if (file) { soonRemake(); if (looking !== k && (side1.value.trim() !== '' || side2.value.trim() !== '')) look(k); }
    };
    [side1, side2].forEach((el) => el.addEventListener('input', sideTyped));
    document.querySelectorAll<HTMLInputElement>('input[name="trophy_side"]').forEach((r) => r.addEventListener('change', () => {
        const k = sideNow();
        side1.value = sideText[k][0]; side2.value = sideText[k][1];
        showSides(); look(k);
    }));
    $('trophy-side-show').addEventListener('click', () => look(sideNow()));
    $('trophy-side-front').addEventListener('click', () => look('front'));
    $('trophy-side-clear').addEventListener('click', () => { side1.value = ''; side2.value = ''; sideTyped(); look('front'); });
    // the lines of the series: the stage follows their first piece (its text, colour and the series' base); the lines after it change only the list
    // and the price, so typing them makes nothing again
    namesEl.addEventListener('input', () => { renderList(); goState(); soonFit(); soonPrice(); syncLook(); });
    // the colours by the placing on or off, the side of the placings: the list and the pieces change, the price is asked again
    byPlaceEl.addEventListener('change', () => { renderList(); goState(); soonPrice(); syncLook(); });
    placeSideEl.addEventListener('change', () => { renderList(); goState(); soonFit(); syncLook(); });
    // Wait for the text measurement before comparing widths. An unchanged inscription
    // should not rebuild the model just because the number of copies changed.
    countEl.addEventListener('input', () => { renderList(); soonFit(); soonPrice(); });
    document.getElementById('param-material')?.addEventListener('change', soonPrice);
    showValues(); showBases(); renderList(); statusLine(); goState(); soonFit();

    // ── the order ───────────────────────────────────────────────────────────────────────────────────────────────
    const work = (text: string): void => { $('trophy-work-text').textContent = text; $('trophy-work').classList.toggle('hidden', text === ''); };
    const ready = async (info: FileInfo): Promise<FileInfo> => {
        const r = await stage.untilReady(info, 120);
        if (r.print_uuid) await stage.untilReady(await stage.fetchFile(r.print_uuid), 120);
        return r;
    };
    let inquiryDesign = '';
    const design = (): string => JSON.stringify([file?.uuid, groups(rows()), options(), placeSide(), typedNames(), stage.material()]);
    const openInquiry = (): void => {
        inquiryDesign = design();
        $('trophy-inquiry').classList.remove('hidden');
        $('trophy-inq-msg').textContent = '';
        $<HTMLButtonElement>('trophy-inq-send').disabled = false;
    };
    async function order(): Promise<void> {
        if (!file || working || pricing || quantityError() || (!quote && stage.cfg.next === 'farm')) return;
        const rs = rows();
        if (planFor !== planKey()) {
            window.clearTimeout(fitTimer);
            working = true; goState();
            try { await refreshFit(); } finally { working = false; goState(); }
            if (planFor !== planKey() || pricing || JSON.stringify(rs) !== JSON.stringify(rows())) {
                say(t('trophy.quick.changed'));
                syncLook();
                return;
            }
        }
        if (tooLong(rs) >= 0) { say(t('trophy.error.name_too_long', { mm: Math.round(plan?.face_max_mm ?? 130) })); return; }
        const badSide = sideBad();
        if (badSide) { say(badSide.message); return; }
        // the trophy on the stage is what is ordered (one piece) or the series' preview and its price (the first piece, on the base every piece
        // will have): made again first when it is not yet what the page says; a placing that does not fit its side stops the order with the reason
        if (!looksMade()) {
            window.clearTimeout(timer);
            if (!(await remake()) || !file) return;
        }
        if ((!quote && stage.cfg.next === 'farm') || !looksMade() || JSON.stringify(rs) !== JSON.stringify(rows())) { say(t('trophy.quick.changed')); return; }
        if (rs.length === 1) {
            // one piece: the fixed price of its size, the order of the figure page, in the colour it stands on the stage in (its line's, else the one under the price)
            const color = stageColor();
            if (color) {
                // gold, silver or bronze: the order is made here with its spools chosen (TrophyColors::pick), the customer only pays
                working = true; goState(); say(''); work(t('trophy.go.working'));
                try {
                    await ready(file);
                    const res = await post(`${cfg.api}/order`, JSON.stringify({ file: file.uuid, color, material: stage.material() }), true);
                    const b = await res.json().catch(() => ({})) as { url?: string; message?: string };
                    if (res.ok && b.url) { location.href = b.url; return; }
                    say(b.message ?? t('trophy.error.failed'));
                } catch { say(t('trophy.error.failed')); } finally { work(''); working = false; goState(); }
                return;
            }
            await stage.leave(`${cfg.home}?open=${file.print_uuid ?? file.uuid}`);
            return;
        }
        const panel = $('tool-panel');
        inquiryDesign = '';
        $('trophy-inquiry').classList.add('hidden');
        panel.inert = true;
        if (viewEl) viewEl.inert = true;
        working = true; goState(); say(''); token = newToken();
        try {
            const gs = groups(rs);
            pieces = [];
            for (let i = 0; i < gs.length; i++) {
                work(t('trophy.series.piece', { n: i + 1, m: gs.length }));
                const body: Record<string, unknown> = { file: file.uuid, token, target_mm: Number(sizeEl.value), ...(plan && planFor === planKey() && plan.plaque_w > plan.face_mm ? { plaque_w: plan.plaque_w } : {}) };
                if (gs[i].name !== null) { body.name = gs[i].name; body.dedication = gs[i].dedication; }
                // a piece of the tournament set has its lines as they are: an empty one is none, not the lines of the trophy on the stage
                if (!typedNames()) body.own_lines = true;
                // the placing of the piece in front or on the chosen side, its figure in its colour (one the farm lacks comes back as missing: the usual colours)
                if (gs[i].place) { body.place = gs[i].place; body.place_side = placeSide() ?? 'front'; }
                // … a winner's medal, the participants' colour, or for a line without one the participants' colour (as the list and the stage show it)
                if (gs[i].color) body.color = gs[i].color;
                // one base height for the whole series: every piece stands on the taller one when any carries three lines in front
                body.series_placed = seriesPlaced();
                const res = await post(`${cfg.api}/series/piece`, JSON.stringify(body), true);
                const b = await res.json().catch(() => ({})) as { file?: FileInfo; message?: string };
                if (!res.ok || !b.file) { work(''); say(b.message ?? t('trophy.error.failed')); return; }
                const piece = await ready(b.file);
                if (piece.status !== 'ready') { work(''); say(t('trophy.error.failed')); return; }
                pieces.push({ file: piece.uuid, copies: gs[i].copies });
            }
            work(t('trophy.go.working'));
            if (quote?.inquiry) { work(''); openInquiry(); return; }
            const res = await post(`${cfg.api}/series/order`, JSON.stringify({ token, pieces, material: stage.material() }), true);
            const b = await res.json().catch(() => ({})) as { order?: { url: string; copies: number; note: string }; error?: string; message?: string };
            work('');
            if (res.status === 422 && b.error === 'series_inquiry') { openInquiry(); return; }
            if (!res.ok || !b.order) { say(b.message ?? t('trophy.error.failed')); return; }
            // ONE order for the whole series (docs/AX.md §19): its page shows the pieces, the price and the delivery, and is paid once
            const ul = $('trophy-orders'); ul.innerHTML = '';
            const li = document.createElement('li'); li.innerHTML = `<a class="underline" href="${esc(b.order.url)}">${esc(b.order.note)}</a>`; ul.appendChild(li);
            $('trophy-done').classList.remove('hidden');
            location.href = b.order.url;
        } catch { work(''); say(t('trophy.error.failed')); } finally {
            panel.inert = false;
            if (inquiryDesign) focusCalm($('trophy-inq-email'));
            if (viewEl) viewEl.inert = false;
            working = false;
            goState();
        }
    }
    $('trophy-inq-send').addEventListener('click', async () => {
        const mail = $('trophy-inq-email') as HTMLInputElement; const out = $('trophy-inq-msg');
        if (working || pricing || quantityError() || !inquiryDesign || inquiryDesign !== design()) {
            out.className = 'text-xs text-danger'; out.textContent = t('trophy.quick.changed'); return;
        }
        if (!mail.reportValidity()) return;
        const body = { token, pieces, material: stage.material(), email: mail.value.trim(), phone: ($('trophy-inq-phone') as HTMLInputElement).value.trim(), consent: ($('trophy-inq-consent') as HTMLInputElement).checked };
        try {
            const res = await post(`${cfg.api}/series/inquiry`, JSON.stringify(body), true);
            const b = await res.json().catch(() => ({})) as { message?: string; errors?: Record<string, string[]> };
            out.className = res.ok ? 'text-xs text-ok' : 'text-xs text-danger';
            out.textContent = res.ok ? t('trophy.inquiry.sent') : (Object.values(b.errors ?? {})[0]?.[0] ?? t('trophy.inquiry.failed'));
            if (res.ok) ($('trophy-inq-send') as HTMLButtonElement).disabled = true;
        } catch { out.className = 'text-xs text-danger'; out.textContent = t('trophy.inquiry.failed'); }
    });

    // opened with a file of this visitor (?from=<uuid>): a figure made here or a trophy, straight on the stage
    const from = new URLSearchParams(location.search).get('from');
    if (from && /^[0-9a-f-]{36}$/.test(from)) {
        showWork(t('trophy.upload.working'), null);
        // the file is taken as the page now says it is: it is made again only on the visitor's next change
        void stage.fetchFile(from).then((f) => { kind = 'figure'; madeLook = { uuid: f.uuid, key: lookOf(options()), mm: Number(sizeEl.value) }; return useFile(f); }).then((shown) => (shown ? endWork(true) : failWork(t('trophy.upload.failed')))).catch(() => { failWork(t('trophy.upload.failed')); });
    }
}
