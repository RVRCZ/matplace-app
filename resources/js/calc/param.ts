/**
 * Made-to-measure tools (organizer, box, phone stand, sign, logo, QR, vase…) as a module of the tool page:
 * numbers, texts and a picture → the live solid from the server (exact, the same one that is exported) → rough price
 * → the calculator, the farm or a download. The viewer, the status line, the price card and the download menu are
 * the page's (tool_page.ts); this file is the form and what the answer of the server means for it.
 */
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';
import { Region, FILAMENT, Piece } from './viewer';
import type { Stage, MenuItem, PriceConfig } from './tool_page';
import { colorOf, spoolCode, paintSwatch, pickColor, recentColors, rememberColor, materialLabel } from './colors';
import { pickArtwork, uploadArtwork, PickedArtwork } from './artwork';
import { openImageWindow } from './imgwindow';
import { icon } from '../site/icon';
import { modelMeta } from './api';
import { partLabel as sharedPartLabel } from './parts';
import { bootDecor, DecorCfg, DecorFace, DecorPlaced } from './decor';
import { bootCharm, backInk } from './charm';
import { productPrice } from './product_price';

interface Cfg {
    /** price bands of the charm in the visitor's currency, per number of pieces (App\Domain\Farm\CharmPrice::forPage); absent = no price shown */
    charmPrices?: { tolerance: number; bands: [number, string[]][] };
    kind: string; family: string | null; familyWhen?: { rule: string; family: string } | null; sample: string | null; preset: string | null; captioned: boolean; preview: string; create: string; home: string; locale: string; artworkUrl: string; files: string; from: string | null;
    decor: Omit<DecorCfg, 'library' | 'file'> | null;  // the tool takes decorations: the limits of the panel "Decoration"
    design: { url: string; tool: string } | null;      // the page has the field "describe what it should look like"
    presets: Record<string, Record<string, number | string>>;
    fills: Record<string, Record<string, Record<string, number | string>>>;
    config: PriceConfig & { currency: string };
    handles: Record<string, 'x' | 'y' | 'z'>;
    warnAt: Record<string, string>;
    i18n: Record<string, string>;
}
interface Hole { wall: string; shape: string; w: number; h: number; x: number; z: number }
interface Bin { x: number; y: number; w: number; h: number; color: string }
interface BomLine { size: string; w_mm: number; d_mm: number; color: string; count: number }
/** One colour of a picture as the tool read it: its part, its number in the list, the colour in the picture, the filament it got. */
interface ShapeColor { part: string; index: number; rgb: string; code: string; hex: string; share: number }
interface ShapeNotes {
    colors?: ShapeColor[]; paint?: Record<string, string>; parts?: string[]; body_color?: { code: string; hex: string }; rim_color?: { code: string; hex: string };
    filaments?: number; multi_material?: boolean; one_plate_required?: boolean; color_changes?: { z: number }[]; found?: number; wanted?: number; each?: number[]; copies?: number;
    eyelet?: { x: number; y: number; z: number }; outline?: [number, number][]; thickened?: number; magnet?: { d: number; h: number; mount: string }; chain?: { links: number; length: number }; ribbon?: { w: number; slot: [number, number]; bar: number }; pockets?: { kind: string; count: number; depth: number }; pin?: { d: number; head: number; height: number }; stand?: number[]; source?: string;
    frame?: [number, number, number]; draw_z?: number;
    qr?: { code: string; hex: string; module_mm: number; modules: number; quiet_zone_mm: number };
    layers?: { part: string; index: number; box: [number, number, number, number]; z: number }[]; outer?: number[];
}
/** What the tool says about a papel picado portrait: its two parts and their filaments, where the picture lies in its window, the small picture of the result. */
interface PapelNotes {
    parts?: string[]; paint?: Record<string, string>; part_colors?: Record<string, { code: string; hex: string }>; color_changes?: { z: number }[]; filaments?: number; outer?: number[];
    portrait?: { box: [number, number, number, number]; z: number; window: [number, number]; placed: boolean; crop?: number[] }; preview?: string; rembg?: boolean | null; isolated?: boolean;
}
/** A layer of a composition: a text, a picture (of the library or the visitor's own) or a shape; where its middle lies, how wide it is, how it is turned, its filament. */
interface Layer { kind: string; text: string; typeface: string; art: string; art_name: string; shape: string; x: number; y: number; w: number; turn: number; code: string; hidden: boolean }

/** A stroke of icing drawn on a biscuit: the filament, the width in mm, the nib, the points in shares of the picture's width. */
interface Stroke { c: string; w: number; t: string; p: [number, number][] }
interface Meta { bbox: { x: number; y: number; z: number }; volume_mm3: number; area_mm2: number; notes: Record<string, unknown>; parts?: Piece[] }

export function bootParam(stage: Stage): void {
    const cfg = (window as unknown as { MP_PARAM?: Cfg }).MP_PARAM;
    const form = document.getElementById('param-form') as HTMLFormElement | null;
    if (!cfg || !form) return;

    const t = (k: string, r: Record<string, string | number> = {}) => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[k] ?? stage.t(k));
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const nf = stage.nf;
    const goWord = stage.el('tool-go-label').textContent ?? '';      // the main button's own word, before any price is put on it
    const viewer = stage.viewer;
    const holes: Hole[] = [];
    const bins: Bin[] = [];
    let binColor = spoolCode('blue'); let binStart: { x: number; y: number } | null = null; let binSelected = -1;
    let seq = 0; let timer = 0; let lastMeta: Meta | null = null; let valid = false;
    let artwork: string | null = null;      // uploaded SVG / picture / library silhouette reference
    let artworkShown: { name: string; url: string | null } | null = null;
    let viewPart = 'all';                   // which part the preview shows
    const partColors: Record<string, string> = {};   // part → code of the spool it is printed from
    const ownColors = $('tool-parts')?.dataset.ownColors === '1';   // the design carries its colours itself (QR sign, modular set)
    let commit: () => void = () => undefined;
    // opened from a wish that speaks of a picture only the visitor has (docs/AN.md §25): until one is given (or words are
    // typed instead) the page asks for it over the empty stage and shows no sample of ours
    let asking = stage.cfg.intake?.ask?.kind === 'picture';
    // a picture in colours (pendant, earrings, ornament, magnet, coaster): which of its colours were joined and their order, bottom to top
    // the family of the tool; a sign whose style is `picture` is built and painted as a picture tool (cfg.familyWhen), so `shape` follows the form (applyWhen)
    let shape = cfg.family === 'shape';
    let merge: number[][] = []; let order: number[] = [];
    const shapeNotes = (): ShapeNotes => (lastMeta?.notes ?? {}) as ShapeNotes;
    // a biscuit: the icing drawn on it by hand
    const cookie = cfg.kind === 'cookie';
    const compose = cfg.kind === 'compose';
    // papel picado: as a portrait it has two parts in two filaments and a picture that can be moved in its window
    const papel = cfg.kind === 'papel';
    const papelNotes = (): PapelNotes => (lastMeta?.notes ?? {}) as PapelNotes;
    let papelTouched = false;               // the visitor chose cut-out or portrait himself: a new picture no longer chooses for him
    let papelFit = false;                   // a photo was just uploaded: the panel takes the photo's proportions once it is known how the photo is cut
    let noCutOut = false;                   // the server cannot cut a person out of a photo: the tick stays off
    let cutoutChosen = false;               // the phone stand: the visitor (or a design they asked for) said what is cut out of the rest
    let motifChosen = false;                // the medal: the visitor, a stored design or a step back said how the motif prints (flush face down, raised face up)
    const layers: Layer[] = []; let chosen = 0;         // a composition: its layers from the bottom up, and which one is being edited
    const strokes: Stroke[] = [];
    let drawing = false; let pen = spoolCode('white');
    // decorations (a text, a relief from a photo, a logo on a face of the product): one panel for every tool that takes them
    const decorHost = document.getElementById('decor-panel');
    let charm: ReturnType<typeof bootCharm> | undefined;
    const charmInk = () => backInk(shapeCode('body'), shapeCode('color_1'));
    // a photo handed over from the home page with the wish "a relief of it" (the router's params.decor, or ?decor=photo in the address)
    let reliefWanted = (stage.cfg.intake?.params as { decor?: unknown } | undefined)?.decor === 'photo' || new URLSearchParams(location.search).get('decor') === 'photo';
    // (the texts are listed in the first step, under the tool's own name: every text of the product in one place)
    const decor = decorHost && cfg.decor ? bootDecor(decorHost, { ...cfg.decor, library: stage.cfg.artwork.library, file: stage.cfg.artwork.file }, (k, r) => t(k, r), stage.nf, () => soon(60),
        { texts: document.getElementById('decor-texts'), onOpen: () => decorOpened(),
            ...(cfg.kind === 'charm' ? { backInk: charmInk, raiseBack: () => charm?.raiseBack() } : {}),
            // a charm's front belongs to its picture or its name (a raised text would sink into the colours): decorations go on the back
            faces: () => (cfg.kind === 'charm' && (artwork || ['line1', 'line2'].some((k) => (form.querySelector<HTMLInputElement>(`[data-text="${k}"]`)?.value ?? '').trim() !== ''))) ? ['back'] : ['front', 'back'] }) : null;
    let decorOpened: () => void = () => undefined;
    /** A new picture has new colours: what was said about the old ones (which filament, which order) no longer holds. */
    const forgetColours = (): void => {
        merge = []; order = [];
        Object.keys(partColors).forEach((p) => { if (p.startsWith('color_')) delete partColors[p]; });
    };

    const colorName = (code: string): string => colorOf(code)?.name ?? (cfg.i18n[`color.${code}`] ?? code);

    const params = (): Record<string, unknown> => {
        const p: Record<string, unknown> = {};
        form.querySelectorAll<HTMLInputElement>('[data-param]').forEach((i) => { p[i.dataset.param!] = Number(i.value); });
        form.querySelectorAll<HTMLInputElement>('[data-flag]').forEach((i) => { p[i.dataset.flag!] = i.checked; });
        form.querySelectorAll<HTMLInputElement>('[data-choice]:checked, [data-choice][data-color]').forEach((i) => { p[i.dataset.choice!] = i.value; });
        form.querySelectorAll<HTMLInputElement>('[data-text]').forEach((i) => { p[i.dataset.text!] = i.value; });
        if (artwork) p.artwork = artwork;
        if (cfg.kind === 'box') p.holes = holes;
        if (cfg.kind === 'modular') p.bins = bins;
        if (shape && merge.length) p.merge = merge;
        if (shape && order.length) p.order = order;
        if (cookie && strokes.length) p.strokes = strokes;
        if (compose) p.layers = layers;
        if (decor) { const laid = decor.read(); if (laid.length) p.decor = laid; }
        if (Object.keys(partColors).length) p.part_colors = { ...partColors };
        // a medal with no number and no motif of its own, only decorations, prints face up unless somebody chose
        // otherwise: a text raised on its front comes out raised, not sunk into a face that lies on the bed (docs/AR.md §9)
        if (cfg.kind === 'medallion' && !motifChosen && p.motif === 'flush' && p.decor && !artwork && !String(p.line1 ?? '').trim() && !String(p.line2 ?? '').trim()) {
            const up = form.querySelector<HTMLInputElement>('[data-choice="motif"][value="raised"]');
            if (up) {
                up.checked = true; p.motif = 'raised';
                up.dispatchEvent(new Event('input', { bubbles: true }));       // the fields of the raised motif show, as after a click
            }
        }
        return p;
    };

    /** Browser-side range check: marks the field, the server checks again. A required text (the sign's first line) counts too. */
    const fieldsOk = (): boolean => {
        let ok = true;
        form.querySelectorAll<HTMLInputElement>('[data-param]').forEach((i) => {
            const v = Number(i.value);
            const bad = i.value === '' || Number.isNaN(v) || v < Number(i.min) || v > Number(i.max);
            i.setAttribute('aria-invalid', bad ? 'true' : 'false');
            i.classList.toggle('border-red-600', bad);
            if (bad) ok = false;
        });
        let textMissing = false;
        form.querySelectorAll<HTMLInputElement>('[data-text][required]').forEach((i) => {
            const bad = i.value.trim() === '';
            i.setAttribute('aria-invalid', bad ? 'true' : 'false');
            i.classList.toggle('border-red-600', bad);
            if (bad) { ok = false; textMissing = true; }
        });
        if (textMissing) showError(t('param.text_required')); else if ($('tool-error').textContent === t('param.text_required')) showError(null);
        stage.stale(textMissing);      // the model of the old text fades, not just the button (docs/AF.md §4)
        return ok;
    };

    const showError = (msg: string | null): void => {
        stage.error(msg);
        // the charm says a refusal in ONE box: the engine's reason, then the two ways on; the red box stays for the other messages
        const refused = document.getElementById('charm-refused');
        const real = !!msg && msg !== t('param.text_required');
        if (refused) {
            refused.classList.toggle('hidden', !real);
            const why = refused.querySelector('[data-reason]');
            if (why) why.textContent = real ? (msg ?? '') : '';
        }
        if (refused && real) stage.error(null);
        stage.go({ disabled: !!msg || !!(charm && (!charm.quantityOK() || !charm.checkContrast())), ...(refused && real && cfg.charmPrices ? { label: goWord } : {}) });
    };

    /** Facts the tool measured (outer and inner size, a cell, what it fits…): rows under the status line. */
    const renderDims = (m: Meta): void => {
        const n = m.notes as { outer?: number[]; inner?: number[]; cell?: number[]; slot?: number; fits?: number[]; module_mm?: number; modules?: number; quiet_zone_mm?: number; saucer_d?: number; drainage_holes?: number; needs?: string[]; led_m?: number; bridges?: number; ties?: number; open_pct?: number; things?: number[][] };
        const rows: [string, string][] = [];
        const dims = (a: number[]) => `${a.map((v) => nf.format(v)).join(' × ')} mm`;
        if (n.inner) rows.push([t('param.inner'), dims(n.inner)]);
        if (n.cell) rows.push([t('param.cell'), dims(n.cell)]);
        if (n.slot) rows.push([t('param.slot'), `${nf.format(n.slot)} mm`]);
        if (n.fits) rows.push([t('param.fits'), dims(n.fits)]);
        const facts: string[] = [];
        if (n.module_mm) facts.push(t('param.qr.facts', { m: nf.format(n.module_mm), q: nf.format(n.quiet_zone_mm ?? 0), c: n.modules ?? 0 }));
        if (n.bridges) facts.push(t('param.bridges', { n: n.bridges }));
        if (n.ties) facts.push(t('param.papel.ties', { n: n.ties, o: n.open_pct ?? 0 }));
        if (n.things) facts.push(t('param.insert.things', { n: n.things.length, s: n.things.map((s) => s.map((v) => nf.format(v)).join(' × ')).join(', ') }));
        if (n.led_m) facts.push(t('param.lightbox.led', { m: nf.format(n.led_m) }));
        if (n.saucer_d) facts.push(t('param.saucer', { d: nf.format(n.saucer_d), h: n.drainage_holes ?? 0 }));
        const beadCount = (m.notes as { count?: number; each?: number[] });
        if (cfg.kind === 'beads' && beadCount.count && beadCount.each) facts.push(t('param.beads.count', { n: beadCount.count, s: beadCount.each.map((v) => nf.format(v)).join(' × ') }));
        const pocket = (m.notes as { pocket_mm?: number }).pocket_mm;
        if (pocket) facts.push(t('param.cup.pocket', { w: nf.format(pocket) }));
        const magnet = shapeNotes().magnet;
        if (shape && magnet && magnet.mount !== 'through') facts.push(t('shape.magnet.fact', { d: nf.format(magnet.d), h: nf.format(magnet.h) }));
        const code = shapeNotes().qr;
        if (shape && code) facts.push(t('qrk.fact', { c: code.modules - 8, m: nf.format(code.module_mm) }));
        const chain = shapeNotes().chain;
        if (shape && chain) facts.push(t('shape.chain.fact', { n: chain.links, l: nf.format(chain.length / 10) }));
        const ribbon = shapeNotes().ribbon;
        if (shape && ribbon) facts.push(t('shape.ribbon.fact', { w: nf.format(ribbon.slot[0]), h: nf.format(ribbon.slot[1]) }));
        const pin = shapeNotes().pin;
        if (shape && pin) facts.push(t('shape.pin.fact', { d: nf.format(pin.d), h: nf.format(pin.head), l: nf.format(pin.height) }));
        const base = shapeNotes().stand;
        if (shape && base) facts.push(t('shape.stand.fact', { w: nf.format(base[0]), d: nf.format(base[1]), h: nf.format(base[2]) }));
        const pockets = shapeNotes().pockets;
        if (shape && pockets && pockets.kind !== 'open') facts.push(t(`shape.pockets.${pockets.kind}`, { n: pockets.count, d: nf.format(pockets.depth) }));
        if ((n.needs ?? []).length) facts.push(`${t('param.needs')}: ${(n.needs ?? []).map((x) => t(`param.need.${x}`)).join(', ')}`);
        const el = $('param-dims');
        const pairs = rows.map(([k, v]) => `<div class="flex justify-between gap-3"><dt class="text-muted">${k}</dt><dd class="font-medium text-ink">${v}</dd></div>`).join('');
        el.innerHTML = (pairs ? '<dl class="grid gap-x-6 gap-y-1 sm:col-span-2 sm:grid-cols-2">' + pairs + '</dl>' : '')
            + facts.map((f) => `<div class="text-muted sm:col-span-2">${f.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c] as string))}</div>`).join('');
        const on = rows.length + facts.length > 0;
        el.classList.toggle('hidden', !on); el.classList.toggle('grid', on);
    };

    let saving = false;      // the design is being saved: the button says so, the price label stays out of it
    // "Order for X" on the main button while a saved band prices the piece by its longest side (the same rule as the order:
    // up to the band's limit plus the tolerance); over the last band, or without bands, the label stays the page's own, the word of every tool ("Continue", docs/AN.md §29)
    let totals: number[] = [];
    const charmLabel = (qty: number): void => {
        if (charm && !saving && document.getElementById('product-price')) {
            const price = productPrice(totals, qty, [5, 10, 20, 30, 50, 64]);
            stage.go({ label: price && stage.cfg.order ? t('param.go.buy', { price }) : goWord });
            document.querySelector<HTMLElement>('[data-hint-plain]')?.toggleAttribute('hidden', !!price);
            document.querySelector<HTMLElement>('[data-hint-priced]')?.toggleAttribute('hidden', !price);
            return;
        }
        const bands = cfg.charmPrices;
        if (!bands || !lastMeta || saving) return;
        const size = Math.max(lastMeta.bbox.x, lastMeta.bbox.y, lastMeta.bbox.z);
        const hit = bands.bands.find(([upTo]) => size <= upTo * (1 + bands.tolerance) + 1e-6);
        const text = hit && qty <= hit[1].length ? t('param.go.buy', { price: hit[1][qty - 1] }) : goWord;
        stage.go({ label: text });
        const priced = !!hit && qty <= hit[1].length;
        document.querySelector<HTMLElement>('[data-hint-plain]')?.toggleAttribute('hidden', priced);
        document.querySelector<HTMLElement>('[data-hint-priced]')?.toggleAttribute('hidden', !priced);
    };

    const renderPrice = (): void => {
        if (charm && !charm.quantityOK()) {
            productPrice([], 1, []);
            stage.go({ disabled: true, label: goWord });
            return;
        }
        if (!lastMeta) return;
        const qty = Math.max(1, Math.min(1000, Number(($('param-qty') as HTMLInputElement).value) || 1));
        charmLabel(qty);
        // a plain vase is priced the way it will be printed: one spiralled wall, no infill (the calculator gets the same hint)
        const vaseMode = cfg.kind === 'vase' && (params().purpose ?? 'vase') === 'vase';
        stage.price(cfg.config, { volume_mm3: lastMeta.volume_mm3, area_mm2: lastMeta.area_mm2 }, {
            material: ($('param-material') as HTMLSelectElement).value, quantity: qty, vase: vaseMode,
            subText: (g, time, q) => t('param.estimate', { g: nf.format(g), t: time, q }),
        });
    };

    /** Separately printed parts of the current design (mirrors UploadController::partsOf). */
    const partsNow = (): string[] => {
        const p = params();
        if (shape) return shapeNotes().parts ?? [];
        if (papel) return papelNotes().parts ?? [];              // the backing and what lies on it, only as a portrait
        if (cfg.kind === 'box' && p.lid) return ['body', 'lid'];
        if (cfg.kind === 'vase' && p.purpose === 'pot' && p.saucer) return ['body', 'saucer'];
        if (cfg.kind === 'stamp' && p.handle === 'knob') return ['body', 'handle'];
        if (cfg.kind === 'logo' && p.mode === 'standing') return ['body', 'stand'];
        if (['notes', 'candle_stand'].includes(cfg.kind)) return ['body', 'stand'];      // the silhouette and the base its foot is pushed into
        if (cfg.kind === 'phone_stand' && p.style === 'flatpack') return ['body', 'stand'];     // the patterned plate and the leg pushed through it
        if (cfg.kind === 'phone_stand' && p.style === 'ribbon') return ['body', 'stripe'];      // the Z band and the stripe pressed into its groove
        if (cfg.kind === 'headband') return p.mount !== 'fused' && p.decoration !== 'none' ? ['body', 'details'] : [];   // the band and the decoration pushed into it
        if (cfg.kind === 'hair_tie') return ['body', 'stand', 'post'];                   // … and the post for the ties, pushed through the base from below
        if (cfg.kind === 'sign' && p.two_color && p.style !== 'engrave') return ['plate', 'text'];
        if (cfg.kind === 'beads' && p.style === 'raised') return ['body', 'text'];
        if (cfg.kind === 'qr' && p.stand) return ['body', 'stand'];
        if (cfg.kind === 'lightbox') return ['body', 'face', 'diffuser', 'back'];
        if (cfg.kind === 'cutter') return ((lastMeta?.notes as { parts?: string[] } | undefined)?.parts ?? []);   // a stamp only when the drawing had inner lines
        if (cfg.kind === 'modular') return [...(p.tray ? ['tray'] : []), ...new Set(bins.map((b) => `bin_${b.w}x${b.h}`))];
        return [];
    };

    /** "body" and "stand" mean different things per product: parts.ts, the same words as the calculation's download panel */
    const partLabel = (v: string): string => sharedPartLabel(v, cfg.kind, shape ? 'shape' : null, cfg.i18n);

    /** Assembly / single parts / (stamp) the imprint it leaves: buttons over the viewer. */
    const renderViews = (): void => {
        const box = document.getElementById('param-views');
        if (!box) return;
        if (cfg.kind === 'qr_keychain') {
            // the logo is on the front, the code on the back: the model turned over by a button, as in the hand
            if (box.childElementCount) return;
            box.setAttribute('aria-label', t('qrk.side'));
            // on a phone the other views wait behind a button; the back with the code is half of this product, so its switch stays out
            if (window.matchMedia('(max-width: 1023px)').matches) {
                box.classList.add('pointer-events-auto', 'mt-2');
                document.getElementById('tool-view-toggle')?.parentElement?.after(box);
            }
            [false, true].forEach((back) => {
                const b = document.createElement('button');
                b.type = 'button'; b.className = `chip !py-1 text-xs shadow-sm ${back ? '' : 'chip-on'}`; b.textContent = t(back ? 'qrk.side.back' : 'qrk.side.front');
                b.dataset.side = back ? 'back' : 'front'; b.setAttribute('aria-pressed', back ? 'false' : 'true');
                b.onclick = () => {
                    viewer.setTurned(back); viewer.setView('top');
                    box.querySelectorAll('button').forEach((x) => { x.classList.toggle('chip-on', x === b); x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
                };
                box.appendChild(b);
            });
            return;
        }
        if (shape || papel) { box.innerHTML = ''; viewPart = 'all'; return; }      // the colours lie on one plate: nothing to look at one by one
        // a threaded cap: the thread is inside, a look at the cut model shows it
        const views = ['all', ...partsNow().filter((p) => !['plate', 'text'].includes(p)), ...(cfg.kind === 'stamp' ? ['imprint'] : []), ...(cfg.kind === 'cap' && params().style === 'thread' ? ['cut'] : [])];
        if (!views.includes(viewPart)) viewPart = 'all';
        box.innerHTML = '';
        if (views.length < 2) return;
        views.forEach((v) => {
            const b = document.createElement('button');
            b.type = 'button'; b.className = `chip !py-1 text-xs shadow-sm ${v === viewPart ? 'chip-on' : ''}`; b.textContent = partLabel(v);
            b.setAttribute('aria-pressed', v === viewPart ? 'true' : 'false');
            b.onclick = () => { viewPart = v; refresh(); };
            box.appendChild(b);
        });
    };

    /** Bill of parts of a modular set: what gets printed, how many times and in which colour. */
    const bomText = (m: Meta): string[] => ((m.notes as { bom?: BomLine[] }).bom ?? []).map((b) => t('param.bom.line', { n: b.count, s: b.size.replace('x', ' × '), w: nf.format(b.w_mm), d: nf.format(b.d_mm), c: colorName(b.color) }));
    const renderBom = (m: Meta): void => {
        const el = document.getElementById('param-bom'); if (!el) return;
        const n = m.notes as { bom?: BomLine[]; unit?: number[]; free_cells?: number; tray_size?: number[] };
        if (!n.bom) { el.classList.add('hidden'); return; }
        const lines = bomText(m);
        if (n.tray_size) lines.unshift(`1 × ${t('param.part.tray')} ${n.tray_size.map((v) => nf.format(v)).join(' × ')} mm`);
        el.innerHTML = `<div class="font-semibold text-ink">${t('param.bom')}</div><ul class="mt-1 list-disc space-y-0.5 pl-5 text-ink">${lines.map((l) => `<li>${l}</li>`).join('')}</ul>`
            + `<p class="mt-2 text-muted">${t('param.unit', { x: nf.format(n.unit?.[0] ?? 0), y: nf.format(n.unit?.[1] ?? 0) })}${n.free_cells ? ` ${t('param.bins.free', { n: n.free_cells })}` : ''}</p>`;
        el.classList.remove('hidden');
    };

    /** Warnings go to the section they are about (a thin line → the input, weak contrast → the colours, the rest → the sizes). */
    const renderWarnings = (m: Meta | null): void => {
        const by: Record<string, string[]> = {};
        const add = (section: string, line: string): void => { (by[section] = by[section] ?? []).push(line); };
        const n = (m?.notes ?? {}) as { warnings?: string[]; missing_chars?: string[]; thin_pct?: number; pieces?: number };
        (n.warnings ?? []).forEach((w) => add(cfg.warnAt[w] ?? 'size', t(cfg.i18n[`shape.warn.${w}`] ? `shape.warn.${w}` : `param.warn.${w}`, { n: n.thin_pct ?? 0, c: (n.missing_chars ?? []).join(' '), p: n.pieces ?? 0 })));
        const thickened = shapeNotes().thickened;
        if (shape && m && thickened) add('size', t('shape.thickened', { t: nf.format(thickened) }));
        // a decoration in a filament of its own: how that prints, said where the decoration is made. More colours than the
        // farm's machine has spools (max_colors, ColorLimit::farm) cannot be printed at all
        const tinted = ((m?.notes as { decor?: DecorPlaced[] } | undefined)?.decor ?? []).filter((d) => d.part).length;
        if (decor && m && tinted) {
            const sn = shapeNotes(); const spools = sn.filaments ?? 1; const most = cfg.config.max_colors ?? 4; const swaps = (sn.color_changes ?? []).length;
            // A normal colour change is explained below the charm and in Colours.
            if (spools > most) add('decor', t('decor.print.many', { c: spools, max: most }));
            else if (!charm) add('decor', sn.multi_material ? t('decor.print.plate', { c: spools }) : t('decor.print.swap', { n: swaps }));
        }
        // a spool that is out of stock: the design keeps its colour, the visitor is told to pick another
        const used = [...form.querySelectorAll<HTMLInputElement>('[data-choice][data-color]')].map((i) => i.value).concat(Object.values(partColors), cfg.kind === 'modular' ? bins.map((b) => b.color) : []);
        if (used.some((code) => { const c = colorOf(code); return c !== null && !c.in_stock; })) add('colors', stage.t('toolpage.color.out'));
        stage.warnings(by);
    };

    const post = (body: Record<string, unknown>) => fetch(cfg.preview, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
    // the server's first validation message, or our own words for a rate limit (Laravel's "Too Many Attempts." is English only)
    // 429: too fast; 5xx or no answer at all: the preview did not come back (a web server that dropped it), not the shape's fault
    const firstError = (b: { message?: string; errors?: Record<string, string[]> }, status = 0) => (status === 429 ? t('param.too_fast') : Object.values(b.errors ?? {})[0]?.[0] ?? (status >= 500 ? undefined : b.message) ?? t(status >= 500 || status === 0 ? 'param.preview_failed' : 'param.failed'));
    /** The text field the server's first error names ("params.url"), marked the way a bad number is; the mark goes when no field is named. */
    const markNamed = (errors?: Record<string, string[]>): void => {
        form.querySelectorAll<HTMLInputElement>('[data-text][data-named]').forEach((i) => { i.removeAttribute('data-named'); i.setAttribute('aria-invalid', 'false'); i.classList.remove('border-red-600'); });
        const key = Object.keys(errors ?? {})[0]?.replace(/^params\./, '') ?? '';
        const el = key ? form.querySelector<HTMLInputElement>(`[data-text="${key}"]`) : null;
        if (el) { el.setAttribute('data-named', ''); el.setAttribute('aria-invalid', 'true'); el.classList.add('border-red-600'); }
    };
    const errorOf = async (res: Response): Promise<string> => { try { const b = await res.json() as { message?: string; errors?: Record<string, string[]> }; markNamed(b.errors); return firstError(b, res.status); } catch { markNamed(); return firstError({}, res.status); } };

    /** The pieces of the shown model that are the given part, as indexes into the viewer's list. */
    const piecesOf = (part: string): number[] => viewer.getPieces().map((p, i) => (p.name === part ? i : -1)).filter((i) => i >= 0);

    /**
     * A design that is one body in two colours (a sign: the plate and the text raised on it) is painted by regions, and
     * the tool says which part each region is. A region whose part was given a colour is shown in exactly that colour.
     * Such a design is not painted piece by piece: its one piece is the whole model (see paintParts).
     */
    const tinted = (regions: Region[] | null): Region[] | null => regions?.map((r) => {
        const hex = r.part && partColors[r.part] ? colorOf(partColors[r.part])?.hex : null;
        return hex ? { ...r, color: hex, exact: true } : r;
    }) ?? null;
    // the model on show and its regions, kept so that a new colour repaints it at once, without asking the server again
    let lastStl: ArrayBuffer | null = null; let lastRegions: Region[] | null = null;
    const repaintRegions = (): void => {
        if (!lastStl || !lastRegions?.some((r) => r.part && partColors[r.part])) return;
        stage.show(new STLLoader().parse(lastStl), { kind: cfg.kind, regions: tinted(lastRegions), pieces: lastMeta?.parts ?? null });
    };

    /** Paints the pieces in the colours picked for their parts. A one-body design takes the colour of its only row. */
    const paintParts = (): void => {
        // a set of bins: each bin whole in its own colour (the region its middle lies in), outer walls included
        if (shape || compose) {
            // every colour is a piece of its own and the tool said which filament it is
            const paint = shapeNotes().paint ?? {};
            viewer.getPieces().forEach((piece, i) => viewer.setPieceColor(i, paint[piece.name] ?? null));
            return;
        }
        const regions = (lastMeta?.notes as { regions?: Region[] } | undefined)?.regions ?? [];
        if (cfg.kind === 'modular' && viewPart === 'all' && viewer.getPieces().length > 1) {
            viewer.getPieces().forEach((piece, i) => {
                if (!piece.bbox) return;
                const cx = (piece.bbox[0] + piece.bbox[3]) / 2; const cy = (piece.bbox[1] + piece.bbox[4]) / 2;
                const r = regions.find((g) => cx >= g.x0 && cx <= g.x1 && cy >= g.y0 && cy <= g.y1);
                if (r) viewer.setPieceColor(i, colorOf(r.color)?.hex ?? null);
            });
            return;
        }
        if (ownColors) return;
        if (viewPart !== 'all') {
            // one part shown on its own: in the colour it was given
            const hex = partColors[viewPart] ? colorOf(partColors[viewPart])?.hex ?? null : null;
            if (hex) viewer.getPieces().forEach((_, i) => viewer.setPieceColor(i, hex));
            return;
        }
        // the regions already carry the colours of the parts (tinted): a piece painted over them would hide one of the two
        if (lastRegions?.some((r) => r.part)) { viewer.getPieces().forEach((_, i) => viewer.setPieceColor(i, null)); return; }
        const pieces = viewer.getPieces();
        const rows = partRows();
        const own = papel ? (papelNotes().paint ?? {}) : {};      // a portrait comes with the filaments the tool gave it
        pieces.forEach((piece, i) => {
            const part = rows.includes(piece.name) ? piece.name : rows.length === 1 ? rows[0] : piece.name;
            viewer.setPieceColor(i, partColors[part] ? colorOf(partColors[part])?.hex ?? null : own[part] ?? null);
        });
    };

    /** The filament of a part: the visitor's own choice, else the one the tool gave it (a portrait: the backing light, the frame dark). */
    const partCode = (part: string): string | null => partColors[part] ?? (papel ? papelNotes().part_colors?.[part]?.code || null : null);

    /** The rows of the colours section: the parts printed separately, or the one body. */
    const partRows = (): string[] => { const p = partsNow(); return p.length ? p : ['body']; };

    /** The filament of a part of a picture: the visitor's own choice, else the one the tool matched to the picture. */
    const shapeCode = (part: string): string | null => {
        const n = shapeNotes();
        if (partColors[part]) return partColors[part];
        if (part === 'body') return n.body_color?.code ?? null;
        if (part === 'rim') return n.rim_color?.code ?? null;
        if (part === 'qr') return n.qr?.code ?? null;
        return n.colors?.find((c) => c.part === part)?.code ?? null;
    };
    const setShapeColor = (part: string, code: string): void => {
        rememberColor(code);
        if (part.startsWith('icing_')) {
            // icing has the colour it was drawn in: another filament for it is another filament for its strokes
            const was = shapeCode(part);
            strokes.forEach((s) => { if (s.c === was) s.c = code; });
            if (pen === was) pen = code;
        } else partColors[part] = code;
        void refresh().then(commit);
    };
    /**
     * The colours of the picture as a list, the top layer first and the plate last: each with the filament it is printed
     * from (a click opens the colour window), the colour it had in the picture and how much of it there is. A colour can
     * be moved up or down (what lies on what) and joined with the one under it.
     */
    const renderShapeColors = (): void => {
        const box = document.getElementById('tool-parts'); if (!box) return;
        const n = shapeNotes(); const every = n.colors ?? [];
        const colors = every.filter((c) => c.part.startsWith('color_'));      // the picture's own colours: only these can be reordered and joined
        // the ring round the eyelet takes a colour of the picture: only those there are can be chosen
        form.querySelectorAll<HTMLInputElement>('[data-choice="eye_ring"]').forEach((i) => {
            i.closest('label')?.classList.toggle('hidden', i.value !== 'none' && !i.checked && !colors.some((c) => String(c.index) === i.value));
        });
        box.innerHTML = '';
        const rows = [...(n.rim_color ? ['rim'] : []), ...every.map((c) => c.part).reverse(), 'body', ...(n.qr ? ['qr'] : [])];
        rows.forEach((part) => {
            const c = colors.find((x) => x.part === part);
            const pos = c ? colors.indexOf(c) : -1;
            const code = shapeCode(part); const spool = colorOf(code);
            const row = document.createElement('div');
            row.className = 'tool-swatch-row'; row.dataset.part = part;
            const fact = c ? `<span class="inline-block h-3 w-3 shrink-0 rounded-full border border-line" style="background:${c.rgb}" title="${t('shape.colors.picture')}"></span><span class="font-normal text-muted">${t('shape.colors.share', { p: nf.format(Math.round(c.share * 1000) / 10) })}</span>` : '';
            const move = (act: string, label: string, name: string, off: boolean): string => `<button type="button" data-act="${act}" class="chip !min-h-8 !px-2 !py-1" aria-label="${label}" title="${label}" ${off ? 'disabled' : ''}>${icon(name, 'h-3.5 w-3.5')}</button>`;
            const tools = c && colors.length > 1 ? `<span class="flex shrink-0 gap-1">${move('up', t('shape.colors.up'), 'arrow-up', pos === colors.length - 1)}${move('down', t('shape.colors.down'), 'arrow-down', pos === 0)}${move('merge', pos > 0 ? t('shape.colors.merge.into', { n: colors[pos - 1].index }) : t('shape.colors.merge'), 'layers', pos === 0)}</span>` : '';
            row.innerHTML = `<button type="button" class="tool-swatch" aria-label="${partLabel(part)}: ${stage.t('toolpage.color.pick')}"></button>
                <span class="min-w-0 flex-1 text-sm"><span class="flex items-center gap-1.5 font-medium text-ink">${partLabel(part)}${fact}</span><span class="block truncate text-muted">${spool ? `${spool.name} · ${materialLabel(spool)}` : stage.t('toolpage.color.pick')}</span></span>${tools}`;
            const swatch = row.querySelector<HTMLElement>('.tool-swatch')!;
            paintSwatch(swatch, code);
            swatch.onclick = async () => { lastColorTarget = () => (picked) => setShapeColor(part, picked); const picked = await pickColor(code); if (picked) setShapeColor(part, picked); };
            row.querySelectorAll<HTMLButtonElement>('[data-act]').forEach((b) => {
                b.onclick = () => {
                    const now = colors.map((x) => x.index);
                    if (b.dataset.act === 'merge') {
                        merge = [...merge, [c!.index, colors[pos - 1].index]];
                        delete partColors[part];
                    } else {
                        const to = pos + (b.dataset.act === 'up' ? 1 : -1);
                        [now[pos], now[to]] = [now[to], now[pos]];
                        order = now;
                    }
                    void refresh().then(commit);
                };
            });
            box.appendChild(row);
        });
        if (merge.length || order.length) {
            const undo = document.createElement('button');
            undo.type = 'button'; undo.className = 'text-left text-sm text-muted underline'; undo.textContent = t('shape.colors.split');
            undo.onclick = () => { merge = []; order = []; void refresh().then(commit); };
            box.appendChild(undo);
        }
        ($('param-color') as HTMLInputElement).value = shapeCode('body') ? colorName(shapeCode('body')!) : '';
        const found = document.getElementById('shape-found');
        if (found) found.textContent = n.source !== 'text' && n.found && n.wanted && n.found < n.wanted ? t('shape.colors.found', { n: n.found, w: n.wanted }) : '';
        const print = document.getElementById('shape-print');
        const swaps = (n.color_changes ?? []).length;
        // one print on the farm takes as many spools as its machine has positions (max_colors, ColorLimit::farm: the Core One
        // with the INDX 8, a Kobra 4): a design of more different colours is told so (a colour may come back, that costs no spool)
        const spools = n.filaments ?? 1;
        const maxColors = cfg.config.max_colors ?? 4;
        const detail = document.getElementById('charm-print');
        const layered = swaps > 1 ? t('shape.print.swap', { n: swaps }) : swaps ? t('shape.print.swap1') : t('shape.print.one');
        const method = n.multi_material ? t(detail ? 'charm.multi' : 'shape.print.multi') : layered;
        // Above the farm limit, only the Colours panel gives the options for this model.
        if (detail) detail.textContent = spools > maxColors ? '' : method;
        if (print) {
            if (n.one_plate_required && (!detail || spools > maxColors)) {
                print.textContent = t(spools > maxColors ? 'shape.print.plate.many' : 'shape.print.plate', { c: spools, max: maxColors });
            } else {
                print.textContent = !n.multi_material && spools > maxColors ? t('shape.print.many', { n: swaps, c: spools, max: maxColors }) : method;
            }
        }
        renderRecent();
    };

    const renderParts = (): void => {
        const box = document.getElementById('tool-parts'); if (!box) return;
        if (shape) { renderShapeColors(); return; }
        if (ownColors) { box.innerHTML = ''; renderRecent(); return; }
        const rows = partRows();
        Object.keys(partColors).forEach((p) => { if (!rows.includes(p)) delete partColors[p]; });
        box.innerHTML = '';
        // (a portrait lists the frame and the picture first, the backing under them, as they lie)
        (papel ? [...rows].reverse() : rows).forEach((part) => {
            const row = document.createElement('div');
            row.className = 'tool-swatch-row'; row.dataset.part = part;
            const code = partCode(part); const c = colorOf(code);
            row.innerHTML = `<button type="button" class="tool-swatch" aria-label="${rows.length > 1 ? partLabel(part) : stage.t('toolpage.color.one')}: ${stage.t('toolpage.color.pick')}"></button>
                <span class="min-w-0 text-sm"><span class="block font-medium text-ink">${rows.length > 1 ? partLabel(part) : stage.t('toolpage.color.one')}</span><span class="block truncate text-muted">${c ? `${c.name} · ${materialLabel(c)}` : stage.t('toolpage.color.pick')}</span></span>`;
            const swatch = row.querySelector<HTMLElement>('.tool-swatch')!;
            paintSwatch(swatch, code);
            swatch.onclick = async () => { const picked = await pickColor(code); if (picked) setPartColor(part, picked); };
            box.appendChild(row);
        });
        // the order starts from the colour of the first part
        ($('param-color') as HTMLInputElement).value = partCode(rows[0]) ? colorName(partCode(rows[0])!) : '';
        if (papel && rows.length > 1) {
            // how the two filaments get into one print
            const swap = papelNotes().color_changes?.[0]?.z;
            const note = document.createElement('p');
            note.className = 'rounded-lg bg-page p-3 text-sm text-ink';
            note.textContent = swap ? t('param.papel.swap', { z: nf.format(swap) }) : t('param.papel.one');
            box.appendChild(note);
        }
        renderRecent();
    };

    const setPartColor = (part: string, code: string): void => {
        partColors[part] = code; rememberColor(code);
        repaintRegions();
        renderParts(); paintParts(); renderWarnings(lastMeta); renderStatus(); commit();
    };

    /** "Used recently": one click gives the colour to the part (or the colour field) touched last. */
    let lastColorTarget: (() => ((code: string) => void)) | null = null;
    const renderRecent = (): void => {
        const wrap = document.getElementById('tool-recent'); const list = document.getElementById('tool-recent-list');
        if (!wrap || !list) return;
        const recent = recentColors();
        wrap.classList.toggle('hidden', recent.length === 0);
        list.innerHTML = '';
        recent.forEach((code) => {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'tool-swatch-sm'; paintSwatch(b, code); b.setAttribute('aria-label', colorName(code));
            b.onclick = () => {
                if (lastColorTarget) { lastColorTarget()(code); return; }
                if (shape) { setShapeColor('body', code); return; }
                const field = form.querySelector<HTMLInputElement>('[data-choice][data-color]');
                if (field) setChoiceColor(field, code); else if (cfg.kind === 'modular') setBinColor(code); else setPartColor(partRows()[0], code);
            };
            list.appendChild(b);
        });
    };

    // colours that are part of the design (the plate and the code of a QR sign)
    const paintChoice = (input: HTMLInputElement): void => {
        const key = input.dataset.choice!;
        const sw = form.querySelector<HTMLElement>(`[data-swatch-for="${key}"]`); const name = form.querySelector<HTMLElement>(`[data-swatch-name="${key}"]`);
        const c = colorOf(input.value);
        if (sw) paintSwatch(sw, input.value);
        if (name) name.textContent = c ? `${c.name} · ${materialLabel(c)}` : colorName(input.value);
    };
    const setChoiceColor = (input: HTMLInputElement, code: string): void => {
        input.value = code; rememberColor(code); paintChoice(input); renderRecent();
        input.dispatchEvent(new Event('input', { bubbles: true }));
    };
    form.querySelectorAll<HTMLInputElement>('[data-choice][data-color]').forEach((input) => {
        paintChoice(input);
        const sw = form.querySelector<HTMLElement>(`[data-swatch-for="${input.dataset.choice}"]`);
        if (sw) sw.onclick = async () => { lastColorTarget = () => (code) => setChoiceColor(input, code); const picked = await pickColor(input.value); if (picked) setChoiceColor(input, picked); };
    });

    const colorCount = (): number => {
        if (cfg.kind === 'modular') return new Set(bins.map((b) => b.color)).size;
        const own = [...form.querySelectorAll<HTMLInputElement>('[data-choice][data-color]')].map((i) => i.value);
        if (own.length) return new Set(own).size;
        const regions = (lastMeta?.notes as { regions?: Region[] } | undefined)?.regions;
        const picked = new Set(Object.values(partColors)).size;
        return Math.max(picked, regions?.length ? new Set(regions.map((r) => r.color)).size : 0);
    };

    const renderStatus = (): void => {
        if (!lastMeta) { stage.status(null); return; }
        if (shape) {
            // one thing (two for a pair of earrings), measured as it comes off the bed; the colours are filaments, not parts
            const n = shapeNotes(); const e = n.each ?? [lastMeta.bbox.x, lastMeta.bbox.y, lastMeta.bbox.z];
            stage.status({ bbox: { x: e[0], y: e[1], z: e[2] }, pieces: n.copies ?? 1, colors: n.filaments ?? 1 });
            return;
        }
        if (papel && partsNow().length) {
            // one panel; its two parts are filaments, not pieces
            const o = papelNotes().outer ?? [lastMeta.bbox.x, lastMeta.bbox.y, lastMeta.bbox.z];
            stage.status({ bbox: { x: o[0], y: o[1], z: o[2] }, pieces: 1, colors: papelNotes().filaments ?? 1 });
            return;
        }
        const pieces = viewer.getPieces();
        const sizes = pieces.filter((p) => p.bbox).map((p) => [p.bbox![3] - p.bbox![0], p.bbox![4] - p.bbox![1], p.bbox![5] - p.bbox![2]]);
        const outer = (lastMeta.notes as { outer?: number[] }).outer;
        const parts = partsNow().length;
        stage.status({
            bbox: viewPart === 'all' && outer ? { x: outer[0], y: outer[1], z: outer[2] } : lastMeta.bbox,
            pieces: viewPart === 'all' ? Math.max(pieces.length, parts, cfg.kind === 'modular' ? bins.length + (params().tray ? 1 : 0) : 0) : 1,
            colors: colorCount(),
            // what has to fit the bed is each piece alone; a set shown assembled is measured by its outer size
            each: sizes.length > 1 ? sizes : undefined,
        });
    };

    // the charm's name lines: closed with a picture, open at once without one (the start "With a name")
    let nameHadPicture: boolean | null = null;
    const syncName = (): void => {
        const d = document.getElementById('charm-name') as HTMLDetailsElement | null;
        if (!d || !!artwork === nameHadPicture) return;
        nameHadPicture = !!artwork;
        d.open = !artwork || [...d.querySelectorAll<HTMLInputElement>('[data-text]')].some((i) => i.value.trim() !== '');
    };

    const refresh = async (recolour = true): Promise<void> => {
        syncName();
        if (charm) decor?.syncInk();
        charm?.sync();
        if (asking) {
            const worded = [...form.querySelectorAll<HTMLInputElement>('[data-text]')].some((i) => i.value.trim() !== '');
            if (!artwork && !worded) { valid = false; stage.go({ disabled: true }); showAsk(); return; }
            asking = false;
            document.getElementById('tool-ask')?.remove();
        }
        if (!fieldsOk() || (charm && !charm.checkContrast())) {
            ++seq; valid = false; stage.busy(false); stage.go({ disabled: true }); return;
        }
        if (charm) { valid = false; stage.go({ disabled: true }); }
        const mine = ++seq;
        stage.busy(true, undefined, true);
        try {
            renderViews();
            const res = await post({ kind: cfg.kind, params: params(), view: 'use', part: viewPart, pieces: true });
            if (mine !== seq) return;                       // a newer change is already on its way
            if (!res.ok) { valid = false; decor?.settle(); showError(await errorOf(res)); return; }
            // the model first: a big one (a relief is megabytes) must not wait behind the request for the rest of its notes
            const stl = await res.arrayBuffer();
            const meta = await modelMeta<Meta>(res);
            if (mine !== seq) return;
            lastMeta = meta;
            if (charm && viewPart === 'all') totals = JSON.parse(res.headers.get('X-Product-Totals') ?? '[]');
            // A replacement logo is colour-matched by the engine. Resolve any automatic
            // back lettering against that palette once, before showing or exporting it.
            if (charm && recolour && decor?.syncInk()) return refresh(false);
            // the colours of a QR sign go by height alone, so they hold for the sign and the stand shown on their own too
            const regions = viewPart === 'all' || cfg.kind === 'qr' ? ((lastMeta?.notes as { regions?: Region[] } | undefined)?.regions ?? null) : null;
            lastStl = stl; lastRegions = regions;
            stage.show(new STLLoader().parse(lastStl), { kind: cfg.kind, regions: tinted(regions), pieces: lastMeta?.parts ?? null });
            valid = true; showError(null); markNamed();
            if (lastMeta) { renderDims(lastMeta); renderBom(lastMeta); if (viewPart === 'all') renderPrice(); }
            renderParts(); paintParts(); renderWarnings(lastMeta); renderStatus();
            // (what the engine made of the decorations first: the frame in the preview is drawn round the open one by it)
            decor?.placed((lastMeta?.notes as { decor?: DecorPlaced[] } | undefined)?.decor, Boolean((lastMeta?.notes as { turned_up?: boolean } | undefined)?.turned_up));
            // (an engraving two layers deep reads in the preview only when its floor is a shade darker than the face)
            if (decor) viewer.setSunk(viewPart === 'all' ? ((lastMeta?.notes as { decor?: DecorPlaced[] } | undefined)?.decor ?? []).filter((d) => d.view && d.view.floor !== undefined).map((d) => ({ box: d.view!.box, z: d.view!.floor! })) : []);
            renderDownloads(); placeEyelet(); placeFrame();
            if (papel) papelShow();
            if (cookie) { renderPen(); armDraw(); }
        } catch {
            if (mine === seq) { valid = false; decor?.settle(); showError(t('param.preview_failed')); }
        } finally {
            if (mine === seq) stage.busy(false);
        }
    };
    const soon = (ms = 350): void => {
        if (charm && totals.length) { totals = []; charmLabel(1); }
        if (charm) { ++seq; valid = false; stage.go({ disabled: true }); }
        window.clearTimeout(timer);
        timer = window.setTimeout(() => { void refresh().then(commit); }, ms);
    };

    /** One part (or the whole plate) as an STL, built from what the form says right now. */
    const downloadPart = async (part: string): Promise<void> => {
        if (!valid) return;
        const res = await post({ kind: cfg.kind, params: params(), part, download: true });
        if (!res.ok) { showError(await errorOf(res)); return; }
        stage.save(await res.blob(), `${cfg.kind.replace('_', '-')}${part === 'all' ? '' : `-${part}`}.stl`);
    };
    const downloadZip = async (): Promise<void> => {
        if (!valid) return;
        const res = await fetch(stage.cfg.zip, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ kind: cfg.kind, params: params() }) });
        if (!res.ok) { showError(await errorOf(res)); return; }
        stage.save(await res.blob(), `${cfg.kind.replace('_', '-')}.zip`);
    };

    /** The project with colours first, then the STL: the whole plate, all parts in one archive, each part alone. */
    const renderDownloads = (): void => {
        const parts = partsNow();
        const items: MenuItem[] = [
            { label: stage.t('toolpage.download.project'), hint: stage.t('toolpage.download.project.hint'), icon: 'file-box', run: () => save(true) },
        ];
        if (parts.length) items.push({ label: stage.t('toolpage.download.zip'), icon: 'package', run: downloadZip });
        items.push({ label: stage.t('toolpage.download.whole'), run: () => downloadPart('all') });
        if (parts.length) {
            items.push({ heading: stage.t('toolpage.download.parts') });
            parts.forEach((p) => items.push({ label: stage.t('toolpage.download.part', { name: partLabel(p) }), run: () => downloadPart(p) }));
        }
        stage.downloads(valid ? items : []);
    };

    // ── openings in the box walls ──────────────────────────────────────────
    const renderHoles = (): void => {
        const list = document.getElementById('holes');
        if (!list) return;
        list.innerHTML = '';
        holes.forEach((h, i) => {
            const row = document.createElement('div');
            row.className = 'grid grid-cols-2 gap-2 rounded-xl border border-line p-2';
            const sel = (key: 'wall' | 'shape', opts: string[], prefix: string) => `<label class="text-xs text-muted"><select data-h="${key}" class="field !mt-0 !min-h-10 text-sm">${opts.map((o) => `<option value="${o}" ${h[key] === o ? 'selected' : ''}>${t(`${prefix}.${o}`)}</option>`).join('')}</select></label>`;
            const numIn = (key: 'w' | 'h' | 'x' | 'z', label: string, hidden = false) => `<label class="text-xs text-muted ${hidden ? 'hidden' : ''}">${label}<input data-h="${key}" type="number" inputmode="decimal" min="0" step="0.5" value="${h[key]}" class="field !mt-0 !min-h-10 text-sm"></label>`;
            row.innerHTML = `<span class="col-span-2 text-sm font-medium text-ink">${t('param.hole')} ${i + 1} <button type="button" data-h="remove" class="ml-2 text-sm font-normal text-muted underline">${t('param.hole.remove')}</button></span>`
                + sel('wall', ['front', 'back', 'left', 'right'], 'param.wall') + sel('shape', ['circle', 'rect'], 'param.shape')
                + numIn('w', h.shape === 'circle' ? t('param.hole.d') : t('param.hole.w')) + numIn('h', t('param.hole.h'), h.shape === 'circle')
                + numIn('x', t('param.hole.x')) + numIn('z', t('param.hole.z'));
            row.querySelectorAll<HTMLInputElement | HTMLSelectElement>('[data-h]').forEach((inp) => {
                const key = inp.dataset.h!;
                if (key === 'remove') { (inp as unknown as HTMLButtonElement).onclick = () => { holes.splice(i, 1); renderHoles(); soon(); }; return; }
                inp.onchange = () => {
                    if (key === 'wall' || key === 'shape') { h[key] = inp.value; renderHoles(); } else { (h as unknown as Record<string, number>)[key] = Number(inp.value); }
                    soon();
                };
            });
            list.appendChild(row);
        });
    };
    const addHole = document.getElementById('add-hole');
    if (addHole) {
        addHole.onclick = () => {
            if (holes.length >= 8) { showError(t('param.too_many_holes')); return; }
            const p = params() as { inner_w: number; inner_h: number };
            holes.push({ wall: 'front', shape: 'circle', w: 8, h: 8, x: Math.round(p.inner_w / 2), z: Math.round(Math.max(6, p.inner_h / 2 - 2)) });
            renderHoles(); soon();
        };
    }

    /** Fill the form from a preset, a stored design or a step back in the history. */
    // the font picker scrolls inside its box: the face a design was made with must be the one in view
    const showFace = (): void => {
        const box = form.querySelector<HTMLElement>('[data-font-picker]'); const on = box?.querySelector<HTMLInputElement>('input:checked')?.closest<HTMLElement>('label');
        if (box && on) box.scrollTop = Math.max(0, on.offsetTop - box.clientHeight / 2 + on.clientHeight / 2);
    };
    let syncQr: (() => void) | undefined;
    const applyValues = (set: Record<string, unknown>): void => {
        Object.entries(set).forEach(([k, v]) => {
            const num = form.querySelector<HTMLInputElement>(`[data-param="${k}"]`); if (num) { num.value = String(v); syncRange(num); }
            const txt = form.querySelector<HTMLInputElement>(`[data-text="${k}"]`); if (txt) { txt.value = String(v ?? ''); return; }
            const flag = form.querySelector<HTMLInputElement>(`[data-flag="${k}"]`); if (flag) flag.checked = Boolean(v);
            // a colour: designs stored before the farm's catalogue carry a name (white, black…) — it becomes the nearest spool
            const colour = form.querySelector<HTMLInputElement>(`[data-choice="${k}"][data-color]`);
            if (colour && typeof v === 'string' && v) { colour.value = spoolCode(v); paintChoice(colour); return; }
            const choice = form.querySelector<HTMLInputElement>(`[data-choice="${k}"][value="${String(v)}"]`); if (choice) choice.checked = true;
        });
        if ('typeface' in set) showFace();
        if ('cutout' in set) cutoutChosen = true;      // a stored design, a step back or a design from a description says what is cut out of the rest
        if (compose && Array.isArray(set.layers)) {
            layers.splice(0, layers.length, ...(set.layers as Partial<Layer>[]).map((l) => ({
                kind: String(l.kind ?? 'shape'), text: String(l.text ?? ''), typeface: String(l.typeface ?? 'sans'), art: String(l.art ?? ''), art_name: String(l.art_name ?? ''), shape: String(l.shape ?? 'rounded'),
                x: Number(l.x ?? 0), y: Number(l.y ?? 0), w: Number(l.w ?? 50), turn: Number(l.turn ?? 0), code: spoolCode(String(l.code ?? 'white')), hidden: Boolean(l.hidden),
            })));
            chosen = Math.min(chosen, layers.length - 1);
            renderLayers();
        }
        if (Array.isArray(set.holes)) { holes.splice(0, holes.length, ...(set.holes as Hole[]).map((h) => ({ ...h }))); renderHoles(); }
        if (Array.isArray(set.bins)) { bins.splice(0, bins.length, ...(set.bins as Bin[]).map((b) => ({ x: b.x, y: b.y, w: b.w, h: b.h, color: spoolCode(b.color) }))); renderGrid(); }
        if ('artwork' in set) {
            if (typeof set.artwork === 'string' && set.artwork) setArtwork({ ref: set.artwork, name: (set._artwork_name as string) ?? '', url: null });
            else setArtwork(null);
        }
        if (decor && 'decor' in set) decor.write(set.decor);
        if ('strokes' in set) strokes.splice(0, strokes.length, ...(Array.isArray(set.strokes) ? (set.strokes as Stroke[]).map((s) => ({ c: spoolCode(s.c), w: Number(s.w), t: String(s.t), p: s.p.map((pt) => [Number(pt[0]), Number(pt[1])] as [number, number]) })) : []));
        if ('merge' in set) merge = Array.isArray(set.merge) ? (set.merge as number[][]).map((pair) => [Number(pair[0]), Number(pair[1])]) : [];
        if ('order' in set) order = Array.isArray(set.order) ? (set.order as number[]).map(Number) : [];
        if (set.part_colors && typeof set.part_colors === 'object') {
            Object.keys(partColors).forEach((p) => delete partColors[p]);
            Object.entries(set.part_colors as Record<string, unknown>).forEach(([part, c]) => { const code = typeof c === 'string' ? c : (c as { code?: string } | null)?.code; if (code) partColors[part] = spoolCode(code); });
        }
        syncQr?.();
        applyWhen();   // a preset or a reopened design may have changed the choice the visible fields depend on
    };

    // ── a picture instead of the text: upload, the library, own pictures ───
    /** The photo's own sliders show at once on the small picture; the model follows a moment later. */
    const adjustThumb = (): void => {
        const img = document.querySelector<HTMLImageElement>('#param-artwork-thumb img'); if (!img || !shape) return;
        const v = (k: string): number => Number(form.querySelector<HTMLInputElement>(`[data-param="${k}"]`)?.value ?? 100);
        img.style.filter = `contrast(${v('contrast')}%) brightness(${v('brightness')}%) saturate(${v('saturation')}%)`;
    };
    /** The wish needs a picture and none came: the stage says so, with the wish's own words and the button that opens the picture window. */
    const showAsk = (): void => {
        const ask = stage.cfg.intake?.ask; const host = document.getElementById('tool-viewer')?.parentElement;
        if (!ask || !host || document.getElementById('tool-ask')) return;
        const box = document.createElement('div');
        box.id = 'tool-ask';
        box.className = 'absolute inset-0 z-10 flex items-center justify-center bg-studio p-6';
        const card = document.createElement('div');
        card.className = 'max-w-md rounded-2xl bg-card p-5 text-center shadow-sm';
        const lead = document.createElement('p');
        lead.className = 'text-base font-semibold text-ink';
        lead.textContent = ask.text;
        card.append(lead);
        const words = (stage.cfg.intake?.text ?? '').trim();
        if (words) {
            const said = document.createElement('p');
            said.className = 'mt-2 text-sm text-muted';
            said.textContent = `„${words.length > 160 ? `${words.slice(0, 157)}…` : words}“`;
            card.append(said);
        }
        const open = document.getElementById('param-artwork-open');
        if (open && ask.button) {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'btn-primary mt-4'; b.textContent = ask.button;
            b.onclick = () => open.click();
            card.append(b);
        }
        box.append(card);
        host.append(box);
    };
    const setArtwork = (picked: PickedArtwork | null): void => {
        if (shape && (picked?.ref ?? null) !== artwork) { forgetColours(); strokes.length = 0; }      // another picture: what was drawn on the old one does not fit it
        artwork = picked?.ref ?? null;
        form.dataset.artwork = artwork ?? '';
        // the thumbnail by the reference wherever it can be: an address of this very page load would not survive a reload
        const lib = /^lib:(.+)$/.exec(picked?.ref ?? ''); const own = /^[0-9a-f-]{36}$/.test(picked?.ref ?? '');
        if (picked) picked = { ...picked, url: lib ? `${stage.cfg.artwork.library}/${lib[1]}.svg` : own ? `${stage.cfg.artwork.file}/${picked.ref}` : picked.url };
        artworkShown = picked ? { name: picked.name, url: picked.url } : null;
        const state = document.getElementById('param-artwork-state'); const thumb = document.getElementById('param-artwork-thumb'); const open = document.getElementById('param-artwork-open');
        if (!state || !thumb || !open) return;
        // (a tool that takes its photo right on the page names the button after what the window is still for)
        const label = open.lastChild; if (label) label.textContent = open.dataset.label ?? stage.t(picked ? 'toolpage.artwork.change' : 'toolpage.artwork.choose');
        thumb.innerHTML = picked?.url ? `<img src="${picked.url.replace(/"/g, '&quot;')}" alt="" class="max-h-full max-w-full object-contain">` : '';
        thumb.classList.toggle('hidden', !picked?.url); thumb.classList.toggle('flex', !!picked?.url);
        adjustThumb();
        state.textContent = '';
        if (!picked || !form.querySelector('[data-text]')) return;      // nothing to fall back on: the picture can only be changed
        const b = document.createElement('button'); b.type = 'button'; b.className = 'text-left text-sm text-muted underline'; b.textContent = stage.t('toolpage.artwork.remove');
        b.onclick = () => { setArtwork(null); void refresh().then(commit); };
        state.appendChild(b);
    };
    const artOpen = document.getElementById('param-artwork-open');
    /** A picture has no direction of its own: its straw topper's clip goes where the visitor drags it, and the field for that shows. */
    const strawPicked = (): void => {
        const across = form.querySelector<HTMLInputElement>('[data-choice="text_dir"][value="across"]');
        if (across) { across.checked = true; applyWhen(); }
    };
    if (artOpen) artOpen.onclick = async () => { const picked = await pickArtwork('library', cfg.kind === 'cookie' ? 'cookies' : ''); if (picked) { setArtwork(picked); strawPicked(); if (papel) papelPicked(picked); void refresh().then(commit); } };

    // ── a photo straight onto the page: the field of the first step, a drop anywhere, a paste from the clipboard ──
    const dropZone = document.getElementById('param-artwork-drop');
    const fileInput = document.getElementById('param-artwork-file') as HTMLInputElement | null;
    if (dropZone && fileInput) {
        const said = document.getElementById('param-artwork-msg');
        const say = (text: string, bad = false): void => {
            if (!said) return;
            said.textContent = text;
            said.className = text ? `text-sm ${bad ? 'text-danger' : 'text-muted'}` : 'hidden text-sm';
        };
        const sendFile = async (file: File | undefined | null): Promise<void> => {
            if (!file) return;
            say(t('param.artwork.uploading'));
            try {
                const picked = await uploadArtwork(file);
                say('');
                setArtwork(picked);
                strawPicked();
                if (papel) papelPicked(picked);
                void refresh().then(commit);
            } catch (e) {
                say((e as Error).message || t('param.artwork.failed'), true);
            }
            fileInput.value = '';
        };
        fileInput.onchange = () => { void sendFile(fileInput.files?.[0]); };
        const brings = (e: DragEvent): boolean => [...(e.dataTransfer?.types ?? [])].includes('Files');
        const lit = (on: boolean): void => { dropZone.classList.toggle('border-ink', on); dropZone.classList.toggle('bg-page', on); };
        let over = 0;
        window.addEventListener('dragenter', (e) => { if (brings(e)) { over++; lit(true); } });
        window.addEventListener('dragleave', (e) => { if (brings(e) && --over <= 0) { over = 0; lit(false); } });
        window.addEventListener('dragover', (e) => { if (brings(e)) e.preventDefault(); });
        window.addEventListener('drop', (e) => {
            if (!brings(e) || (e.target as HTMLElement | null)?.closest('dialog')) return;       // the picture window has its own field
            e.preventDefault(); over = 0; lit(false);
            void sendFile(e.dataTransfer?.files?.[0]);
        });
        window.addEventListener('paste', (e) => {
            const file = [...(e.clipboardData?.files ?? [])].find((f) => f.type.startsWith('image/'));
            if (file && !(e.target as HTMLElement | null)?.closest('input, textarea, dialog')) { e.preventDefault(); void sendFile(file); }
        });
    }
    // the hidden picture field of the shape tools (the window has its own fields): a file put there is uploaded like a
    // picked one; the home page's router hands its photo over this way (intake_preload.ts, docs/AN.md §22)
    const hiddenArt = document.getElementById('param-artwork') as HTMLInputElement | null;
    if (hiddenArt && !fileInput) {
        hiddenArt.onchange = async () => {
            const file = hiddenArt.files?.[0];
            if (!file) return;
            const state = document.getElementById('param-artwork-state');
            if (state) state.textContent = t('param.artwork.uploading');
            try {
                const picked = await uploadArtwork(file);
                if (decor && reliefWanted) {
                    // the wish was a relief of this photo (a medal with a face on it): the photo is a decoration of the front,
                    // not the tool's own picture in colours; the words that came with it go on the back
                    reliefWanted = false;
                    const said = (stage.cfg.intake?.params as { text?: unknown } | undefined)?.text;
                    setArtwork(null);
                    const plain = [...form.querySelectorAll<HTMLInputElement>('[data-choice="body"]')].find((r) => r.value !== 'image');
                    applyValues({ line1: '', line2: '', ...(plain ? { body: plain.value } : {}) });
                    if (state) state.textContent = '';
                    decor.add({ kind: 'photo', face: 'front', image: picked.ref, image_name: picked.name });
                    if (typeof said === 'string' && said.trim()) decor.add({ kind: 'text', face: 'back', mode: 'engraved', lines: [said.trim()] });
                    stage.reveal('decor');
                } else {
                    setArtwork(picked);
                    strawPicked();
                }
                void refresh().then(commit);
            } catch (e) {
                if (state) state.textContent = (e as Error).message || t('param.artwork.failed');
            }
            hiddenArt.value = '';
        };
    }

    // ── modular organizer: bins on the customer's own grid ─────────────────
    const grid = document.getElementById('bin-grid');
    const gridSize = (): [number, number] => {
        const v = (k: string, d: number) => Math.max(1, Math.min(12, Math.round(Number(form.querySelector<HTMLInputElement>(`[data-param="${k}"]`)?.value) || d)));
        return [v('cols', 6), v('rows', 3)];
    };
    const binAt = (x: number, y: number): number => bins.findIndex((b) => x >= b.x && x < b.x + b.w && y >= b.y && y < b.y + b.h);
    const say = (k: string, r: Record<string, string | number> = {}): void => { const el = document.getElementById('bins-state'); if (el) el.textContent = k ? t(k, r) : ''; };
    const rgb = (c: string): [number, number, number] => FILAMENT[c] ?? FILAMENT.white;
    const css = (c: string): string => `rgb(${rgb(c).map((v) => Math.round(v * 255)).join(',')})`;
    const light = (c: string): boolean => { const [r, g, b] = rgb(c); return 0.299 * r + 0.587 * g + 0.114 * b > 0.6; };
    const renderGrid = (): void => {
        if (!grid) return;
        const [cols, rows] = gridSize();
        for (let i = bins.length - 1; i >= 0; i--) if (bins[i].x + bins[i].w > cols || bins[i].y + bins[i].h > rows) bins.splice(i, 1);   // the grid shrank
        if (binSelected >= bins.length) binSelected = -1;
        grid.style.gridTemplateColumns = `repeat(${cols}, minmax(0, 1fr))`;
        grid.innerHTML = '';
        for (let y = rows - 1; y >= 0; y--) {                                   // row 0 is the front of the drawer: drawn at the bottom
            for (let x = 0; x < cols; x++) {
                const i = binAt(x, y);
                const cell = document.createElement('button');
                cell.type = 'button'; cell.setAttribute('role', 'gridcell');
                cell.className = 'aspect-square min-h-7 rounded-md border text-xs font-semibold';
                if (i >= 0) {
                    const b = bins[i];
                    cell.style.background = css(b.color); cell.style.color = light(b.color) ? '#172B4D' : '#fff';
                    cell.style.borderColor = i === binSelected ? '#C94714' : 'transparent'; cell.style.borderWidth = i === binSelected ? '3px' : '1px';
                    cell.textContent = x === b.x && y === b.y + b.h - 1 ? `${b.w}×${b.h}` : '';
                    cell.setAttribute('aria-label', t('param.bins.bin', { s: `${b.w} × ${b.h}`, c: colorName(b.color) }));
                } else {
                    const start = binStart && binStart.x === x && binStart.y === y;
                    cell.className += start ? ' border-ink bg-slate-200' : ' border-dashed border-slate-300 bg-white';
                    cell.setAttribute('aria-label', t('param.bins.empty', { x: x + 1, y: y + 1 }));
                }
                cell.onclick = () => clickCell(x, y);
                grid.appendChild(cell);
            }
        }
    };
    /** Two taps make a bin: the first corner, then the opposite one. A tap on a bin selects it (colour, remove). */
    const clickCell = (x: number, y: number): void => {
        const hit = binAt(x, y);
        if (hit >= 0 && !binStart) { binSelected = hit === binSelected ? -1 : hit; if (binSelected >= 0) binColor = bins[hit].color; renderColors(); renderGrid(); return; }
        if (!binStart) { binStart = { x, y }; binSelected = -1; say('param.bins.pick_end'); renderGrid(); return; }
        const nb = { x: Math.min(binStart.x, x), y: Math.min(binStart.y, y), w: Math.abs(binStart.x - x) + 1, h: Math.abs(binStart.y - y) + 1, color: binColor };
        binStart = null;
        const clash = bins.some((b) => nb.x < b.x + b.w && nb.x + nb.w > b.x && nb.y < b.y + b.h && nb.y + nb.h > b.y);
        if (clash) { say('param.bins.taken'); renderGrid(); return; }
        if (bins.length >= 24) { renderGrid(); return; }
        bins.push(nb); say(''); renderGrid(); soon();
    };
    const setBinColor = (code: string): void => {
        binColor = code; rememberColor(code);
        if (binSelected >= 0) { bins[binSelected].color = code; renderGrid(); soon(); }
        renderColors(); renderRecent();
    };
    /** The colour new bins get (and the selected bin has): one swatch that opens the colour window, the recent ones beside it. */
    const renderColors = (): void => {
        const box = document.getElementById('bin-colors'); if (!box) return;
        box.innerHTML = '';
        const main = document.createElement('button');
        main.type = 'button'; main.className = 'tool-swatch'; paintSwatch(main, binColor); main.setAttribute('aria-label', `${colorName(binColor)}: ${stage.t('toolpage.color.pick')}`);
        main.onclick = async () => { const picked = await pickColor(binColor); if (picked) setBinColor(picked); };
        const name = document.createElement('span'); name.className = 'text-sm text-muted'; name.textContent = colorName(binColor);
        box.append(main, name);
        [...new Set([...bins.map((b) => b.color), ...recentColors()])].filter((c) => c !== binColor).slice(0, 6).forEach((c) => {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'tool-swatch-sm'; paintSwatch(b, c); b.setAttribute('aria-label', colorName(c));
            b.onclick = () => setBinColor(c);
            box.appendChild(b);
        });
    };
    if (grid) {
        // a sensible start: a long tray for pens at the back, small bins in front (like a desk drawer)
        const [blue, orange, white] = ['blue', 'orange', 'white'].map(spoolCode);
        bins.push({ x: 0, y: 2, w: 4, h: 1, color: blue }, { x: 4, y: 1, w: 2, h: 2, color: orange }, { x: 0, y: 0, w: 2, h: 2, color: white },
            { x: 2, y: 0, w: 2, h: 2, color: blue }, { x: 4, y: 0, w: 2, h: 1, color: white });
        document.getElementById('bins-fill')!.onclick = () => {
            const [cols, rows] = gridSize();
            for (let y = 0; y < rows; y++) for (let x = 0; x < cols; x++) if (binAt(x, y) < 0 && bins.length < 24) bins.push({ x, y, w: 1, h: 1, color: binColor });
            renderGrid(); soon();
        };
        document.getElementById('bins-remove')!.onclick = () => { if (binSelected >= 0) { bins.splice(binSelected, 1); binSelected = -1; renderGrid(); soon(); } };
        document.getElementById('bins-clear')!.onclick = () => { bins.splice(0, bins.length); binSelected = -1; binStart = null; renderGrid(); soon(); };
        form.querySelectorAll<HTMLInputElement>('[data-param="cols"],[data-param="rows"]').forEach((i) => i.addEventListener('input', renderGrid));
        renderColors(); renderGrid();
    }

    // ── presets, inputs, order choices ─────────────────────────────────────
    form.querySelectorAll<HTMLButtonElement>('[data-preset]').forEach((b) => {
        b.onclick = () => {
            applyValues(cfg.presets[b.dataset.preset!] ?? {});
            form.querySelectorAll('[data-preset]').forEach((o) => o.classList.toggle('chip-on', o === b));
            void refresh().then(commit);
        };
    });
    // a symbol goes where the cursor was in the text field used last
    let lastText = form.querySelector<HTMLInputElement>('[data-text]');
    form.querySelectorAll<HTMLInputElement>('[data-text]').forEach((i) => i.addEventListener('focus', () => { lastText = i; }));
    form.querySelectorAll<HTMLButtonElement>('[data-symbol]').forEach((b) => b.addEventListener('click', () => {
        const input = lastText;
        if (!input) return;
        const at = input.selectionStart ?? input.value.length;
        const end = input.selectionEnd ?? at;
        const next = input.value.slice(0, at) + b.dataset.symbol! + input.value.slice(end);
        if (input.maxLength > 0 && next.length > input.maxLength) return;
        input.value = next;
        input.focus();
        const caret = at + b.dataset.symbol!.length;
        input.setSelectionRange(caret, caret);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }));

    // a slider and its number are one value
    const syncRange = (num: HTMLInputElement): void => { const r = form.querySelector<HTMLInputElement>(`[data-range="${num.dataset.param}"]`); if (r && r.value !== num.value) r.value = num.value; };
    form.querySelectorAll<HTMLInputElement>('[data-range]').forEach((r) => r.addEventListener('input', (e) => {
        const num = form.querySelector<HTMLInputElement>(`[data-param="${r.dataset.range}"]`);
        if (!num) return;
        e.stopPropagation();                                 // the number speaks for both
        num.value = r.value;
        num.dispatchEvent(new Event('input', { bubbles: true }));
    }));

    // ── sizes dragged in the viewer: an arrow on the wall a size moves ─────
    const fieldOf = (id: string): HTMLInputElement | null => form.querySelector<HTMLInputElement>(`[data-param="${id}"]`);
    const shownField = (id: string): boolean => { const f = fieldOf(id); return !!f && !f.closest('.is-off'); };
    let dragFrom: number | null = null;
    const setHandles = (): void => {
        const list = viewPart === 'all' ? Object.entries(cfg.handles ?? {}).filter(([id]) => shownField(id)).map(([id, axis]) => ({ id, axis })) : [];
        viewer.setHandles(list, (id, mm, phase) => {
            const input = fieldOf(id); if (!input) return;
            if (dragFrom === null) dragFrom = Number(input.value);
            // a size that grows to both sides counts the dragged way twice (the model stays centred), the height once
            const step = Number(input.step) || 1;
            const raw = dragFrom + mm * (cfg.handles[id] === 'z' ? 1 : 2);
            const value = Math.max(Number(input.min), Math.min(Number(input.max), Math.round(raw / step) * step));
            const text = String(Math.round(value * 100) / 100);
            if (input.value !== text) { input.value = text; syncRange(input); applyWhen(); renderPrice(); soon(150); }
            if (phase === 'end') { dragFrom = null; soon(0); }
            const label = input.closest('[data-field]')?.querySelector('label')?.textContent?.trim() ?? '';
            return `${label} ${stage.t('toolpage.handle.mm', { v: nf.format(value) })}`.trim();
        });
    };

    // ── the eyelet of a pendant: a grip on the outline, dragged in the viewer ──
    /** The eyelet on top (`top`) or at `eye_pos` round the outline (`free`), where the tool has the choice (a charm). */
    const eyeAt = (value: 'top' | 'free'): boolean => {
        const radio = form.querySelector<HTMLInputElement>(`[data-choice="eye_at"][value="${value}"]`);
        if (!radio) return false;
        radio.checked = true;
        return true;
    };
    const placeEyelet = (): void => {
        const n = shapeNotes();
        // (on the back of the product the grip would lie mirrored: the eyelet is moved from the front)
        if (!shape || !n.eyelet || !n.outline || viewPart !== 'all' || drawing || viewer.isTurned()) { viewer.setMarker(null, null); return; }
        viewer.setMarker({ path: n.outline, z: n.eyelet.z, at: [n.eyelet.x, n.eyelet.y] }, (share, phase) => {
            const input = fieldOf('eye_pos'); if (!input) return;
            eyeAt('free');       // dragged: it stays where it was put
            const value = String((Math.round(share * 200) / 2) % 100);
            if (input.value !== value) { input.value = value; syncRange(input); soon(phase === 'end' ? 0 : 150); } else if (phase === 'end') soon(0);
            return `${nf.format(Number(value))} %`;
        });
    };
    document.getElementById('shape-eyelet-top')?.addEventListener('click', () => {
        if (eyeAt('top')) { applyWhen(); soon(0); return; }
        const input = fieldOf('eye_pos'); if (!input) return;
        input.value = '0'; syncRange(input); soon(0);
    });

    // ── the chosen layer of a composition: a frame in the viewer to move, resize and turn it by ──
    const showSlide = (l: Layer, k: 'w' | 'x' | 'y' | 'turn'): void => {
        const s = document.querySelector<HTMLInputElement>(`#compose-edit [data-layer-slide="${k}"]`);
        if (s) s.value = String(l[k]);
        const v = document.querySelector<HTMLElement>(`#compose-edit [data-layer-value="${k}"]`);
        if (v) v.textContent = `${nf.format(l[k])} ${k === 'turn' ? '°' : t('compose.unit')}`;
    };
    // ── papel picado as a portrait: the picture in its window, moved, sized and turned by the same frame ──
    const PAPEL_MODES: Record<string, Record<string, number | string>> = {
        cutout: { border: 'flowers', scallop_edge: 'bottom', backdrop: 'plain', border_mm: 20, width: 150, height: 200 },
        portrait: { border: 'folk', scallop_edge: 'all', backdrop: 'pattern', border_mm: 12, width: 190, height: 190 },
    };
    /** Cut-out or portrait: what the visitor left as the other one starts with follows (the border, the scallops, the size). */
    const papelMode = (to: string): void => {
        const mine = PAPEL_MODES[to]; const other = PAPEL_MODES[to === 'portrait' ? 'cutout' : 'portrait'];
        if (!mine) return;
        const now = params();
        const set: Record<string, number | string> = { treatment: to };
        Object.keys(mine).forEach((k) => { if (String(now[k]) === String(other[k])) set[k] = mine[k]; });
        applyValues(set);
    };
    /** A photo becomes a portrait, a drawing or a silhouette of the library a cut-out, until the visitor says otherwise; a new picture lies in the middle again. */
    const papelPicked = (picked: PickedArtwork): void => {
        // (the library's drawings in colours are read like photos: the face it has is there to try a portrait with)
        const photo = picked.ref.startsWith('lib:colour/') || (!picked.ref.startsWith('lib:') && !/\.svg$/i.test(picked.name));
        const to = photo ? 'portrait' : 'cutout';
        if (!papelTouched && params().treatment !== to) papelMode(to);
        applyValues({ portrait_scale: 1, portrait_x: 0, portrait_y: 0, portrait_turn: 0 });
        papelFit = photo;
    };
    /**
     * After an upload the panel takes the proportions of the photo (as the server cut it: the person, trimmed below
     * the shoulders), so the face fills the window instead of being cut off at the sides or the top; the width stays,
     * the height follows, within what the tool allows. Once, right after the upload; the visitor's own sizes stay his.
     */
    const papelFitPanel = (): void => {
        const crop = papelNotes().portrait?.crop;
        if (!papelFit || params().treatment !== 'portrait' || !crop || crop.length !== 4) return;
        papelFit = false;
        const aspect = (crop[3] - crop[1]) / Math.max(1, crop[2] - crop[0]);
        const width = fieldOf('width'); const height = fieldOf('height');
        if (!width || !height || !(aspect > 0)) return;
        // the window is the panel less its border and its scallops: the photo's proportions belong to the window
        const rim = 2 * (Number(fieldOf('border_mm')?.value ?? 12) + 5);
        const wanted = Math.max(Number(height.min), Math.min(Number(height.max), Math.round(rim + (Number(width.value) - rim) * aspect)));
        if (Math.abs(wanted - Number(height.value)) < 4) return;
        height.value = String(wanted); syncRange(height);
        soon(0);
    };
    /** The two small pictures of the step "Photo" (as it came, as it is printed) and the tick the server cannot keep. */
    const papelShow = (): void => {
        const n = papelNotes();
        const box = document.getElementById('papel-thumbs'); const before = document.getElementById('papel-original'); const after = document.getElementById('papel-portrait');
        if (box && before && after) {
            const on = typeof n.preview === 'string' && /^[A-Za-z0-9+/=]+$/.test(n.preview);
            if (on) {
                before.innerHTML = artworkShown?.url ? `<img src="${artworkShown.url.replace(/"/g, '&quot;')}" alt="" class="max-h-full max-w-full object-contain">` : '';
                before.parentElement?.classList.toggle('hidden', !artworkShown?.url);
                after.innerHTML = `<img src="data:image/png;base64,${n.preview}" alt="" class="max-h-full max-w-full object-contain">`;
            }
            box.classList.toggle('hidden', !on); box.classList.toggle('grid', on);
        }
        if (n.rembg === false) noCutOut = true;
        papelFitPanel();
        const tick = form.querySelector<HTMLInputElement>('[data-flag="isolate"]');
        if (tick && noCutOut) {
            tick.checked = false; tick.disabled = true;
            tick.closest('label')?.classList.add('opacity-60');
            document.getElementById('papel-isolate-off')?.classList.remove('hidden');
        }
    };
    const placePortrait = (): void => {
        const at = papelNotes().portrait;
        if (!at || !at.placed || !valid || viewPart !== 'all') { viewer.setFrame(null, null); return; }
        let from: { x: number; y: number; scale: number; turn: number } | null = null;
        viewer.setFrame({ box: at.box, z: at.z }, (c, phase) => {
            const [x, y, size, turn] = ['x', 'y', 'scale', 'turn'].map((k) => fieldOf(`portrait_${k}`));
            if (!x || !y || !size || !turn) return undefined;
            from ??= { x: Number(x.value), y: Number(y.value), scale: Number(size.value), turn: Number(turn.value) };
            const put = (input: HTMLInputElement, v: number, reach = Infinity): void => {
                input.value = String(Math.round(Math.max(Number(input.min), -reach, Math.min(Number(input.max), reach, v)) * 100) / 100);
                syncRange(input);
            };
            // the middle of the picture stays in its window
            put(x, Math.round((from.x + c.dx) * 2) / 2, Math.floor(at.window[0]) / 2);
            put(y, Math.round((from.y + c.dy) * 2) / 2, Math.floor(at.window[1]) / 2);
            put(size, Math.round(from.scale * c.scale * 20) / 20);
            put(turn, Math.round(from.turn + c.turn));
            const said = c.turn ? `${nf.format(Number(turn.value))}°` : c.scale !== 1 ? t('param.papel.place.size', { s: nf.format(Number(size.value)) }) : t('param.papel.place.at', { x: nf.format(Number(x.value)), y: nf.format(Number(y.value)) });
            if (phase === 'end') { from = null; void refresh().then(commit); }
            return said;
        });
    };
    document.getElementById('papel-place-reset')?.addEventListener('click', () => {
        applyValues({ portrait_scale: 1, portrait_x: 0, portrait_y: 0, portrait_turn: 0 });
        soon(0);
    });

    // ── decorations in the preview: the side on show (front or back), the open decoration's frame to drag, resize and turn ──
    const decorFace = (): DecorFace | null => (lastMeta?.notes as { decor_face?: DecorFace } | undefined)?.decor_face ?? null;
    const sideBar = decor ? document.createElement('div') : null;
    let decorLooked = false;                // the preview already looks at the face the open decoration lies on
    /** The preview looks straight at the face of the product, close: a medal lies small beside its chain, and a decoration is dragged on its face. */
    const lookAtFace = (back: boolean): void => {
        const face = decorFace();
        if (face) viewer.focus([face.centre[0], face.centre[1], back ? face.back_z : face.front_z], face.width * 1.2); else viewer.setView('top');
        decorLooked = true;
    };
    /** The front or the back of the product on show: the model turned over, looked at straight, the buttons pressed to match. */
    const showSide = (back: boolean, look = true): void => {
        const turn = viewer.isTurned() !== back;
        if (turn) viewer.setTurned(back);
        if (look) lookAtFace(back);
        sideBar?.querySelectorAll<HTMLButtonElement>('[data-decor-side]').forEach((b) => b.setAttribute('aria-pressed', (b.dataset.decorSide === 'back') === back ? 'true' : 'false'));
        placeEyelet(); placeFrame();
    };
    if (decor && sideBar) {
        // the two buttons lie over the preview's lower left corner, a thumb away on a phone
        sideBar.className = 'tool-bar pointer-events-auto absolute bottom-3 left-3 z-[5]'; sideBar.setAttribute('role', 'group'); sideBar.setAttribute('aria-label', t('decor.side')); sideBar.id = 'decor-side';
        (['front', 'back'] as const).forEach((side) => {
            const b = document.createElement('button'); b.type = 'button'; b.className = 'tool-bar-btn min-h-11 px-3 text-sm'; b.dataset.decorSide = side;
            // (on a phone the short word, so the two fit beside the "working" mark; the whole name for a reader and on wider screens)
            b.setAttribute('aria-pressed', side === 'front' ? 'true' : 'false'); b.setAttribute('aria-label', t(`decor.side.${side}`)); b.title = t(`decor.side.${side}`);
            b.innerHTML = `<span class="sm:hidden">${t(`decor.face.${side}`)}</span><span class="max-sm:hidden">${t(`decor.side.${side}`)}</span>`;
            b.onclick = () => showSide(side === 'back');
            sideBar.appendChild(b);
        });
        document.getElementById('tool-viewer')?.parentElement?.appendChild(sideBar);
        decorOpened = () => {
            // the open decoration is looked at: the preview turns to its side (and stays there when it closes)
            const now = decor.active();
            if (now) showSide(now.face === 'back', !decorLooked || (now.face === 'back') !== viewer.isTurned()); else placeFrame();
        };
    }
    /** The frame of the open decoration; false when no decoration is open on the side on show (the frame is free for a layer). */
    const placeDecor = (): boolean => {
        const now = decor?.active(); const face = decorFace();
        if (!decor || !now || !now.placed.view || !face || !valid || viewPart !== 'all' || drawing) { if (!now) decorLooked = false; return false; }
        if ((now.face === 'back') !== viewer.isTurned()) return false;
        if (!decorLooked) lookAtFace(viewer.isTurned());        // a decoration just built (a photo uploaded): the preview comes to it
        // a preview that comes back while the next drag is already under way must not take the frame out of the hand:
        // the drag's own end asks for a new preview, and that one draws the frame where the decoration then lies
        if (viewer.framingNow()) return true;
        viewer.setFrame({ box: now.placed.view.box, z: now.face === 'back' ? face.back_z : face.front_z },
            (c, phase) => decor.drag(c, phase, face), (c) => decor.hold(c, face));
        return true;
    };

    const placeFrame = (): void => {
        if (placeDecor()) return;
        if (papel) { placePortrait(); return; }
        const l = layers[chosen]; const n = shapeNotes();
        // the tool numbers the layers it built: the hidden ones are not among them
        const at = l && !l.hidden ? layers.slice(0, chosen).filter((x) => !x.hidden).length + 1 : 0;
        const built = n.layers?.find((x) => x.index === at);
        if (!compose || !l || !built || !valid || viewPart !== 'all' || viewer.isTurned()) { viewer.setFrame(null, null); return; }
        let from: { x: number; y: number; w: number; turn: number } | null = null;
        viewer.setFrame({ box: built.box, z: n.outer?.[2] ?? built.z }, (c, phase) => {
            from ??= { x: l.x, y: l.y, w: l.w, turn: l.turn };
            const within = (v: number, lo: number, hi: number): number => Math.max(lo, Math.min(hi, v));
            l.x = within(Math.round((from.x + c.dx) * 2) / 2, -150, 150);
            l.y = within(Math.round((from.y + c.dy) * 2) / 2, -150, 150);
            l.w = within(Math.round(from.w * c.scale), 5, 250);
            l.turn = ((Math.round(from.turn + c.turn) + 540) % 360) - 180;
            (['w', 'x', 'y', 'turn'] as const).forEach((k) => showSlide(l, k));
            const said = c.turn ? `${nf.format(l.turn)}°` : c.scale !== 1 ? `${nf.format(l.w)} ${t('compose.unit')}` : `${nf.format(l.x)} × ${nf.format(l.y)} ${t('compose.unit')}`;
            if (phase === 'end') { from = null; void refresh().then(commit); }
            return said;
        });
    };

    // ── a composition: its layers and the fields of the chosen one ──
    /** What a picture is called in the list: the name it came with, or the last word of its place in the library. */
    const artName = (l: Layer): string => l.art_name || (l.art.startsWith('lib:') ? (l.art.split('/').pop() ?? '') : '');
    const renderLayers = (): void => {
        const box = document.getElementById('compose-layers'); const edit = document.getElementById('compose-edit');
        if (!compose || !box || !edit) return;
        box.innerHTML = layers.length ? '' : `<p class="text-sm text-muted">${t('compose.empty')}</p>`;
        // the list shows the layers as they lie: the top one first
        layers.map((l, i) => i).reverse().forEach((i) => {
            const l = layers[i];
            const row = document.createElement('div');
            row.className = `flex items-center gap-1 rounded-lg border px-2 py-1 text-sm ${i === chosen ? 'border-ink bg-white' : 'border-transparent'} ${l.hidden ? 'opacity-50' : ''}`;
            const what = l.kind === 'text' ? (l.text || '…') : l.kind === 'art' ? artName(l) : (document.querySelector<HTMLOptionElement>(`#compose-shape option[value="${l.shape}"]`)?.textContent ?? l.shape);
            const act = (name: string, sign: string, off = false): string => `<button type="button" class="chip !min-h-8 !px-2 !py-0.5" data-layer-act="${name}" aria-label="${t(`compose.layer.${name}`)}" title="${t(`compose.layer.${name}`)}" ${off ? 'disabled' : ''}>${sign}</button>`;
            row.innerHTML = `<button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left" data-layer-pick>
                    <span class="inline-block h-3 w-3 shrink-0 rounded-full border border-line" style="background:${colorOf(l.code)?.hex ?? '#888888'}"></span>
                    <span class="min-w-0 truncate text-ink" title="${what.replace(/[<>&"]/g, '')}">${t(`compose.layer.${l.kind}`)}: ${what.replace(/[<>&]/g, '')}</span></button>
                ${act('up', '↑', i === layers.length - 1)}${act('down', '↓', i === 0)}${act(l.hidden ? 'show' : 'hide', l.hidden ? '○' : '●')}${act('copy', '⧉', layers.length >= 12)}${act('remove', '×')}`;
            row.querySelector<HTMLButtonElement>('[data-layer-pick]')!.onclick = () => { chosen = i; decor?.close(); showSide(false, false); renderLayers(); placeFrame(); };
            row.querySelectorAll<HTMLButtonElement>('[data-layer-act]').forEach((b) => {
                b.onclick = () => {
                    const a = b.dataset.layerAct;
                    if (a === 'up' || a === 'down') { const to = i + (a === 'up' ? 1 : -1); [layers[i], layers[to]] = [layers[to], layers[i]]; chosen = to; }
                    if (a === 'hide' || a === 'show') l.hidden = !l.hidden;
                    if (a === 'copy') { layers.splice(i + 1, 0, { ...l, x: l.x + 6, y: l.y - 6 }); chosen = i + 1; }
                    if (a === 'remove') { layers.splice(i, 1); chosen = Math.max(0, Math.min(chosen, layers.length - 1)); }
                    renderLayers(); void refresh().then(commit);
                };
            });
            box.appendChild(row);
        });
        const l = layers[chosen];
        edit.classList.toggle('hidden', !l);
        if (!l) return;
        edit.querySelectorAll<HTMLElement>('[data-layer-for]').forEach((el) => el.classList.toggle('hidden', el.dataset.layerFor !== l.kind));
        ($('compose-text') as HTMLInputElement).value = l.text;
        ($('compose-font') as HTMLSelectElement).value = l.typeface;
        ($('compose-shape') as HTMLSelectElement).value = l.shape;
        $('compose-art-name').textContent = artName(l);
        paintSwatch($('compose-color'), l.code);
        $('compose-color-name').textContent = colorOf(l.code) ? `${colorOf(l.code)!.name} · ${materialLabel(colorOf(l.code)!)}` : colorName(l.code);
        edit.querySelectorAll<HTMLInputElement>('[data-layer-slide]').forEach((s) => {
            const k = s.dataset.layerSlide as 'w' | 'x' | 'y' | 'turn';
            s.value = String(l[k]);
            edit.querySelector<HTMLElement>(`[data-layer-value="${k}"]`)!.textContent = `${nf.format(l[k])} ${k === 'turn' ? '°' : t('compose.unit')}`;
        });
    };
    if (compose) {
        const changed = (): void => { renderLayers(); void refresh().then(commit); };
        const now = (): Layer | undefined => layers[chosen];
        // these fields belong to a layer, not to the design: the form's own listener must not take them for parameters
        const own = (el: HTMLElement, on: string, f: () => void): void => el.addEventListener(on, (e) => { e.stopPropagation(); f(); });
        own($('compose-text'), 'input', () => { const l = now(); if (l) l.text = ($('compose-text') as HTMLInputElement).value; });
        own($('compose-text'), 'change', changed);
        own($('compose-font'), 'input', () => undefined);
        own($('compose-font'), 'change', () => { const l = now(); if (l) { l.typeface = ($('compose-font') as HTMLSelectElement).value; changed(); } });
        own($('compose-shape'), 'input', () => undefined);
        own($('compose-shape'), 'change', () => { const l = now(); if (l) { l.shape = ($('compose-shape') as HTMLSelectElement).value; changed(); } });
        document.querySelectorAll<HTMLInputElement>('#compose-edit [data-layer-slide]').forEach((s) => {
            const k = s.dataset.layerSlide as 'w' | 'x' | 'y' | 'turn';
            own(s, 'input', () => { const l = now(); if (!l) return; l[k] = Number(s.value); document.querySelector<HTMLElement>(`#compose-edit [data-layer-value="${k}"]`)!.textContent = `${nf.format(l[k])} ${k === 'turn' ? '°' : t('compose.unit')}`; });
            own(s, 'change', changed);
        });
        $('compose-color').onclick = async () => {
            const l = now(); if (!l) return;
            lastColorTarget = () => (code) => { l.code = code; changed(); };
            const picked = await pickColor(l.code);
            if (picked) { l.code = picked; rememberColor(picked); changed(); }
        };
        $('compose-art').onclick = async () => {
            const l = now(); if (!l) return;
            const picked = await pickArtwork('library');
            if (picked) { l.art = picked.ref; l.art_name = picked.name; changed(); }
        };
        document.querySelectorAll<HTMLButtonElement>('[data-add-layer]').forEach((b) => {
            b.onclick = async () => {
                if (layers.length >= 12) { showError(t('compose.limit')); return; }
                const kind = b.dataset.addLayer!;
                const fresh: Layer = { kind, text: kind === 'text' ? 'Text' : '', typeface: 'sans', art: '', art_name: '', shape: 'rounded', x: 0, y: 0, w: kind === 'shape' ? 80 : 40, turn: 0, code: spoolCode(layers.length ? 'black' : 'white'), hidden: false };
                if (kind === 'art') {
                    const picked = await pickArtwork('library');
                    if (!picked) return;
                    fresh.art = picked.ref; fresh.art_name = picked.name;
                }
                layers.push(fresh); chosen = layers.length - 1;
                changed();
            };
        });
    }

    // ── icing piped on a biscuit: strokes drawn in the viewer ──
    let penChosen = false;
    const renderPen = (): void => {
        if (!cookie) return;
        if (!penChosen && !strokes.length) {
            // the pen starts with the lightest filament the biscuit already has: two near-whites would be two spools
            const light = (hex: string): number => { const v = parseInt(hex.slice(1), 16); return (0.299 * (v >> 16) + 0.587 * ((v >> 8) & 255) + 0.114 * (v & 255)) / 255; };
            const lightest = [...(shapeNotes().colors ?? [])].sort((x, y) => light(y.hex) - light(x.hex))[0];
            pen = lightest && light(lightest.hex) > 0.75 ? lightest.code : spoolCode('white');
        }
        paintSwatch($('cookie-pen'), pen);
        $('cookie-pen-name').textContent = colorOf(pen) ? `${colorOf(pen)!.name} · ${materialLabel(colorOf(pen)!)}` : colorName(pen);
        $('cookie-count').textContent = strokes.length ? t('cookie.count', { n: strokes.length }) : t('cookie.hint');
        $('cookie-width-v').textContent = `${nf.format(Number(($('cookie-width') as HTMLInputElement).value))} mm`;
        renderStrokes();
    };
    /** Every stroke drawn so far, each with its own arrows and its own way out: any of them can be nudged or taken away, not only the last. */
    const renderStrokes = (): void => {
        const box = document.getElementById('cookie-strokes'); if (!box) return;
        box.innerHTML = '';
        const moves: [string, number, number][] = [['←', -1, 0], ['↑', 0, 1], ['↓', 0, -1], ['→', 1, 0]];
        strokes.forEach((s, i) => {
            const row = document.createElement('div');
            row.className = 'flex items-center gap-1 text-sm';
            row.innerHTML = `<span class="inline-block h-3 w-3 shrink-0 rounded-full border border-line" style="background:${colorOf(s.c)?.hex ?? '#888888'}"></span>
                <span class="min-w-0 flex-1 truncate text-ink">${t('cookie.stroke', { n: i + 1 })} · ${t(`cookie.nib.${s.t}`)}</span>
                ${moves.map(([sign], k) => `<button type="button" class="chip !min-h-8 !px-2 !py-0.5" data-move="${k}" aria-label="${t('cookie.stroke.move')} ${sign}" title="${t('cookie.stroke.move')}">${sign}</button>`).join('')}
                <button type="button" class="chip !min-h-8 !px-2 !py-0.5" data-remove aria-label="${t('cookie.stroke.remove')}" title="${t('cookie.stroke.remove')}">×</button>`;
            row.querySelectorAll<HTMLButtonElement>('[data-move]').forEach((b) => {
                b.onclick = () => {
                    const [, dx, dy] = moves[Number(b.dataset.move)];
                    // two hundredths of the picture's width a step: 1.6 mm on a biscuit of 80 mm
                    s.p = s.p.map(([x, y]) => [Math.round((x + dx * 0.02) * 10000) / 10000, Math.round((y + dy * 0.02) * 10000) / 10000]);
                    void refresh().then(commit);
                };
            });
            row.querySelector<HTMLButtonElement>('[data-remove]')!.onclick = () => { strokes.splice(i, 1); renderPen(); void refresh().then(commit); };
            box.appendChild(row);
        });
    };
    /** Points of a stroke no closer than 0.6 mm, at most 48 of them: what the hand drew, light enough to send. */
    const thinned = (pts: [number, number][]): [number, number][] => {
        const kept: [number, number][] = [];
        pts.forEach((p, i) => { const last = kept[kept.length - 1]; if (!last || i === pts.length - 1 || Math.hypot(p[0] - last[0], p[1] - last[1]) >= 0.6) kept.push(p); });
        if (kept.length <= 48) return kept;
        return Array.from({ length: 48 }, (_, i) => kept[Math.round((i * (kept.length - 1)) / 47)]);
    };
    const armDraw = (): void => {
        const n = shapeNotes();
        if (!cookie || !drawing || !n.frame) { viewer.setDraw(null, null); return; }
        viewer.setMarker(null, null);
        viewer.setDraw({ z: n.draw_z ?? 0, color: colorOf(pen)?.hex ?? '#f4f4f2' }, (pts) => {
            const frame = shapeNotes().frame; if (!frame) return;
            if (strokes.length >= 60) { showError(t('cookie.limit')); return; }
            const share = (v: number): number => Math.round(v * 10000) / 10000;
            strokes.push({
                c: pen, w: Number(($('cookie-width') as HTMLInputElement).value), t: form.querySelector<HTMLInputElement>('input[name="cookie-nib"]:checked')?.value ?? 'round',
                p: thinned(pts).map(([x, y]) => [share((x - frame[0]) / frame[2]), share((y - frame[1]) / frame[2])]),
            });
            renderPen(); void refresh().then(commit);
        });
    };
    if (cookie) {
        const drawBtn = $('cookie-draw');
        drawBtn.onclick = () => {
            drawing = !drawing;
            drawBtn.setAttribute('aria-pressed', drawing ? 'true' : 'false');
            drawBtn.querySelector('span')!.textContent = t(drawing ? 'cookie.draw.on' : 'cookie.draw');
            armDraw(); placeEyelet();
        };
        $('cookie-pen').onclick = async () => {
            lastColorTarget = () => (code) => { pen = code; penChosen = true; renderPen(); armDraw(); };
            const picked = await pickColor(pen);
            if (picked) { pen = picked; penChosen = true; rememberColor(picked); renderPen(); armDraw(); }
        };
        // the pen's own controls are not part of the design: they must not start a new preview
        $('cookie-width').addEventListener('input', (e) => { e.stopPropagation(); renderPen(); });
        form.querySelectorAll<HTMLInputElement>('input[name="cookie-nib"]').forEach((r) => r.addEventListener('input', (e) => e.stopPropagation()));
        $('cookie-undo').onclick = () => { if (strokes.pop()) { renderPen(); void refresh().then(commit); } };
        $('cookie-clear').onclick = () => { if (strokes.length) { strokes.length = 0; renderPen(); void refresh().then(commit); } };
        renderPen();
    }

    // fields and flags that belong to one choice only ("data-when=style=desk,wedge") fold away for the other choices;
    // the key may be a flag too ("data-when=mount=on"), and one of several conditions is enough ("cutout=shape|style=silhouette").
    // A choice that is itself folded away says nothing: a cut-out picked for one type asks for no picture under another.
    const applyWhen = (): void => {
        const holds = (rule: string): boolean => {
            const [key, list] = rule.split('=');
            const flag = form.querySelector<HTMLInputElement>(`[data-flag="${key}"]`);
            const choice = form.querySelector<HTMLInputElement>(`[data-choice="${key}"]:checked`);
            if ((choice ?? flag)?.closest('.is-off')) return false;
            return (list ?? '').split(',').includes(choice?.value ?? (flag ? (flag.checked ? 'on' : 'off') : ''));
        };
        // twice: what a choice folds away may itself be a choice others depend on, whatever their order on the page
        for (let pass = 0; pass < 2; pass++) {
            form.querySelectorAll<HTMLElement>('[data-when]').forEach((el) => {
                const off = !(el.dataset.when ?? '').split('|').some(holds);
                el.classList.toggle('is-off', off);
                el.toggleAttribute('inert', off);
            });
        }
        // a text that is optional while a choice says so (the sign that is a picture): the field is `required` only otherwise, in
        // both directions, so a form that cannot be sent never silently stops the preview
        const wasShape = shape;
        shape = cfg.family === 'shape' || (!!cfg.familyWhen && cfg.familyWhen.family === 'shape' && holds(cfg.familyWhen.rule));
        if (shape !== wasShape && lastMeta) { lastMeta = null; lastRegions = null; }      // the notes of the other kind of model do not fit the new one: it is asked for again
        form.querySelectorAll<HTMLInputElement>('[data-req]').forEach((el) => { const rule = el.dataset.optionalWhen; el.required = !(rule && holds(rule)); });
        // the charm's eyelet tiles: "no eyelet" is the tick `eyelet` off, shown as the third tile of the group of `eye_at`
        const none = form.querySelector<HTMLInputElement>('[data-eye-none]');
        const eyeFlag = form.querySelector<HTMLInputElement>('[data-flag="eyelet"]');
        if (none && eyeFlag) {
            if (!eyeFlag.checked) none.checked = true;
            else if (none.checked) eyeAt('top');      // the eyelet ticked on again in the fold: back on top, the page's start (a stored design says its own)
        }
        setHandles();
    };
    applyWhen();
    // capture: the tick `eyelet` follows the tile before any other listener reads the form (else "none" would win over the tile just chosen)
    form.addEventListener('input', (e) => {
        const r = e.target as HTMLInputElement;
        if (!r.matches?.('[data-choice="eye_at"], [data-eye-none]')) return;
        const flag = form.querySelector<HTMLInputElement>('[data-flag="eyelet"]');
        if (flag) flag.checked = !r.matches('[data-eye-none]');
    }, true);
    if (cfg.kind === 'qr' || cfg.kind === 'qr_keychain') {
        // the kind of content says which field has to be filled; the address shows under its field as the code will carry it
        const need = (): void => {
            const c = form.querySelector<HTMLInputElement>('[data-choice="content"]:checked')?.value ?? 'web';
            (['url', 'text', 'ssid'] as const).forEach((k) => form.querySelector<HTMLInputElement>(`[data-text="${k}"]`)?.toggleAttribute('required', (k === 'url' && c === 'web') || (k === 'text' && c === 'text') || (k === 'ssid' && c === 'wifi')));
        };
        const urlIn = form.querySelector<HTMLInputElement>('[data-text="url"]');
        const result = document.getElementById('qr-url-result');
        const whole = (): void => {
            if (!urlIn || !result) return;
            const v = urlIn.value.trim();
            const full = v && !/^[a-z][a-z0-9+.-]*:/i.test(v) ? `https://${v}` : v;
            result.hidden = !full;
            result.textContent = full ? t(cfg.kind === 'qr' ? 'param.qr.url.result' : 'qrk.url.result', { u: full }) : '';
        };
        form.querySelectorAll<HTMLInputElement>('[data-choice="content"]').forEach((r) => r.addEventListener('input', need));
        urlIn?.addEventListener('input', whole);
        syncQr = () => { need(); whole(); };
        syncQr();
        // the password stays hidden as typed; one button shows it
        form.querySelectorAll<HTMLButtonElement>('[data-reveal]').forEach((b) => b.addEventListener('click', () => {
            const i = form.querySelector<HTMLInputElement>(`[data-text="${b.dataset.reveal}"]`);
            if (!i) return;
            const show = i.type === 'password';
            i.type = show ? 'text' : 'password';
            b.setAttribute('aria-pressed', show ? 'true' : 'false');
            b.textContent = t(show ? 'param.qr.password.hide' : 'param.qr.password.show');
        }));
    }
    // a standard picked by name (an M10 thread) writes its numbers into the fields; a number edited by hand means "custom"
    const fills = cfg.fills ?? {};
    form.addEventListener('input', (e) => {
        const el = e.target as HTMLInputElement;
        if (el.dataset.param === 'eye_pos') eyeAt('free');      // the slider moved the eyelet: it is no longer the one on top
        if (el.dataset.choice && fills[el.dataset.choice]?.[el.value]) applyValues(fills[el.dataset.choice][el.value]);
        if (papel && el.dataset.choice === 'treatment') { papelTouched = true; papelMode(el.value); }
        if (cfg.kind === 'phone_stand' && el.dataset.choice === 'cutout') cutoutChosen = true;
        if (cfg.kind === 'medallion' && el.dataset.choice === 'motif' && e.isTrusted) motifChosen = true;
        if (cfg.kind === 'phone_stand' && el.dataset.choice === 'style' && !cutoutChosen) {
            const now = form.querySelector<HTMLInputElement>(`[data-choice="cutout"][value="${el.value === 'desk' ? 'window' : 'none'}"]`);
            if (now) now.checked = true;
        }
        // what changes the colours the picture is read in also empties what was said about them
        if (shape && (['colors_n', 'bg_strength', 'contrast', 'brightness', 'saturation'].includes(el.dataset.param ?? '') || el.dataset.flag === 'remove_bg')) { forgetColours(); adjustThumb(); }
        if (el.dataset.param) {
            syncRange(el);
            Object.entries(fills).forEach(([choice, table]) => {
                if (!Object.values(table).some((v) => el.dataset.param! in v)) return;
                const radios = form.querySelectorAll<HTMLInputElement>(`[data-choice="${choice}"]`);
                if (radios.length && !radios[0].checked) radios[0].checked = true;
            });
        }
    });
    // (a wish being typed is no change of the design yet: the preview waits for what the designer makes of it)
    form.addEventListener('input', (e) => { if ((e.target as HTMLElement).closest('#holes, #param-design, #charm-names, #param-qty')) return; applyWhen(); soon(); renderPrice(); });
    form.addEventListener('submit', (e) => e.preventDefault());

    // ── the design in the customer's own words: the designer answers with the values of the form ──
    const wish = document.getElementById('param-design');
    if (wish && cfg.design) {
        const design = cfg.design;
        const text = $<HTMLTextAreaElement>('param-design-text'); const go = $<HTMLButtonElement>('param-design-go'); const out = $('param-design-result');
        const label = go.querySelector('span')!;
        let busy = false;
        const counted = (): void => {
            $('param-design-count').textContent = t('param.design.chars', { n: text.value.length, max: text.maxLength });
            go.disabled = busy || text.value.trim().length < 3;
        };
        /** What the designer says under the field: why it chose what it chose, and what the generator cannot do. */
        const say = (note: string, unmet: string[] = [], failed = false): void => {
            out.replaceChildren();
            out.classList.toggle('hidden', !note && !unmet.length);
            out.classList.toggle('text-red-700', failed);
            if (note) { const p = document.createElement('p'); p.textContent = note; out.appendChild(p); }
            if (unmet.length) {
                const head = document.createElement('p'); head.className = `font-medium${note ? ' mt-2' : ''}`; head.textContent = t('param.design.unmet');
                const list = document.createElement('ul'); list.className = 'mt-1 list-disc pl-5';
                unmet.forEach((u) => { const li = document.createElement('li'); li.textContent = u; list.appendChild(li); });
                out.append(head, list);
            }
        };
        const ask = async (): Promise<void> => {
            if (busy || text.value.trim().length < 3) return;
            busy = true; label.textContent = t('param.design.working'); counted();
            try {
                const res = await fetch(design.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ tool: design.tool, text: text.value.trim(), params: params() }) });
                const body = await res.json().catch(() => ({})) as { params?: Record<string, unknown>; note?: string; unmet?: string[]; error?: string; message?: string; errors?: Record<string, string[]> };
                if (!res.ok || !body.params) {
                    // the day's limit and a failed design say so themselves; too many clicks in a minute is the page's usual "slow down"
                    const own = body.error ? body.message : Object.values(body.errors ?? {})[0]?.[0];
                    say(own ?? t(res.status === 429 ? 'param.too_fast' : 'param.design.failed'), [], true);
                    return;
                }
                applyValues(body.params);       // like a preset: the form takes the values, the fields of the chosen type show
                form.querySelectorAll('[data-preset]').forEach((o) => o.classList.remove('chip-on'));
                say(body.note ?? '', Array.isArray(body.unmet) ? body.unmet : []);
                renderPrice();
                await refresh(); commit();
            } catch {
                say(t('param.design.failed'), [], true);
            } finally {
                busy = false; label.textContent = go.dataset.label ?? ''; counted();
            }
        };
        text.addEventListener('input', counted);
        // Ctrl+Enter sends the wish; a plain Enter is a new line of it
        text.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); void ask(); } });
        go.addEventListener('click', () => { void ask(); });
        wish.querySelectorAll<HTMLButtonElement>('[data-design-example]').forEach((b) => b.addEventListener('click', () => { text.value = b.textContent ?? ''; counted(); text.focus(); }));
        counted();
        wish.hidden = false;
    }

    // a click on a piece in the viewer: the panel jumps to what belongs to it
    viewer.onPiecePicked((index, piece, at) => {
        // a decoration under the click (on the side on show): it opens, and its frame is there to drag it by
        const face = decorFace(); const laid = (lastMeta?.notes as { decor?: DecorPlaced[] } | undefined)?.decor;
        if (decor && face && laid && at && viewPart === 'all') {
            const side = viewer.isTurned() ? 'back' : 'front';
            const under = laid.filter((d) => d.face === side && d.view && at[0] >= d.view.box[0] && at[0] <= d.view.box[2] && at[1] >= d.view.box[1] && at[1] <= d.view.box[3])
                .sort((a, b) => (a.view!.box[2] - a.view!.box[0]) * (a.view!.box[3] - a.view!.box[1]) - (b.view!.box[2] - b.view!.box[0]) * (b.view!.box[3] - b.view!.box[1]))[0];
            if (under && decor.openPlaced(under.index)) { viewer.select(-1); placeFrame(); return; }
        }
        viewer.select(index);
        stage.note(piece && viewer.getPieces().length > 1 ? stage.t('toolpage.status.piece', { name: partLabel(piece.name) }) : null);
        if (!piece) return;
        if (piece.name.startsWith('decor_')) { viewer.select(-1); stage.reveal('decor'); return; }      // a decoration in its own colour: its place is the panel
        if (cfg.kind === 'modular') { stage.reveal('size', document.getElementById('bin-grid')); return; }
        if (compose) {
            // the piece is a band of the print; its layer is the one of that number among the shown ones
            const shown = layers.map((l, i) => (l.hidden ? -1 : i)).filter((i) => i >= 0);
            const i = shown[Number(piece.name.replace('layer_', '')) - 1];
            if (i === undefined) return;
            viewer.select(-1);
            decor?.close();
            if (i !== chosen) { chosen = i; renderLayers(); }
            placeFrame();
            return;
        }
        const row = document.querySelector<HTMLElement>(`#tool-parts [data-part="${piece.name}"]`) ?? document.querySelector<HTMLElement>('#tool-parts [data-part]');
        if (row) { lastColorTarget = () => (code) => setPartColor(row.dataset.part!, code); stage.reveal('colors', row); } else stage.reveal('colors');
    });

    // the design is saved (our own geometry, free) and opens in the calculation; "download" opens the printer picker there
    const save = async (download: boolean): Promise<void> => {
        if (!valid || (charm && (!charm.quantityOK() || !charm.checkContrast()))) return;
        saving = true;
        const label = stage.el('tool-go-label').textContent ?? '';
        stage.go({ disabled: true, ...(download ? {} : { label: t('param.creating') }) });
        try {
            const res = await fetch(cfg.create, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ kind: cfg.kind, params: params() }) });
            if (!res.ok) { saving = false; showError(await errorOf(res)); stage.go({ disabled: false, label }); return; }
            const body = await res.json();
            // what the colours of the parts are travels on as a note: the farm and a printer read it with the order
            const rows = partRows();
            const colourNote = shape ? rows.filter((p) => shapeCode(p)).map((p) => `${partLabel(p)}: ${colorName(shapeCode(p)!)}`).join('; ')
                : rows.length > 1 ? rows.filter((p) => partCode(p)).map((p) => `${partLabel(p)}: ${colorName(partCode(p)!)}`).join('; ') : '';
            const note = [lastMeta ? bomText(lastMeta).join('; ') : '', colourNote ? `${stage.t('toolpage.color.note')}: ${colourNote}` : ''].filter(Boolean).join(' | ');
            const plate = params().plate_color;      // a two-colour design: the plate is "the colour", the second one travels with the design
            const q = new URLSearchParams({
                ...(note ? { note: note.slice(0, 900) } : {}), open: body.file.uuid, material: stage.material(), quantity: String(stage.quantity()),
                color: typeof plate === 'string' ? colorName(plate) : ($('param-color') as HTMLInputElement).value, ...(download ? { download: '1' } : {}),
            });
            // straight to the order where the page does that, else (and for a download) the calculator as before (Stage.leave)
            await stage.leave(`${cfg.home}?${q}`, label);
        } catch {
            saving = false; showError(t('param.failed')); stage.go({ disabled: false, label });
        }
    };
    stage.go({ run: () => save(false), disabled: true });
    const project = document.getElementById('param-3mf') as HTMLButtonElement | null;
    if (project) project.onclick = () => { void save(true); };

    // what undo, redo and "restore my last settings" carry: the whole form
    const track = (offerSaved: boolean): void => {
        commit = stage.track({
            read: () => ({ ...params(), holes: holes.map((h) => ({ ...h })), bins: bins.map((b) => ({ ...b })), merge: merge.map((pair) => [...pair]), order: [...order], strokes: strokes.map((s) => ({ ...s, p: s.p.map((pt) => [...pt]) })), decor: decor?.read() ?? [], artwork: artwork ?? '', _artwork_name: artworkShown?.name ?? '', part_colors: { ...partColors },
                _material: ($('param-material') as HTMLSelectElement).value, _qty: ($('param-qty') as HTMLInputElement).value }),
            write: (s) => {
                if ('motif' in s) motifChosen = true;       // a step back or the last settings keep the mode they had
                applyValues(s);
                if (typeof s._material === 'string') ($('param-material') as HTMLSelectElement).value = s._material;
                if (typeof s._qty === 'string') ($('param-qty') as HTMLInputElement).value = s._qty;
                void refresh();
            },
        }, offerSaved);
    };
    $('param-material').addEventListener('change', () => { renderPrice(); commit(); });
    $('param-qty').addEventListener('input', () => {
        if (charm) stage.go({ disabled: saving || !valid || !charm.quantityOK() || !charm.checkContrast() });
        renderPrice(); commit();
    });

    if (cfg.kind === 'charm' && decor && cfg.decor && document.getElementById('charm-start')) {
        charm = bootCharm({
            form, decor, presets: cfg.presets, text: t, apply: applyValues, ink: charmInk, base: () => shapeCode('body'),
            lineLimit: cfg.decor.line, changed: () => { void refresh().then(commit); },
            side: back => showSide(back),
            upload: () => {
                openImageWindow({ stage, explicit: true, artwork: { upload: uploadArtwork, apply: async picked => {
                    if (!artwork && !decor.read().length) applyValues(cfg.presets.matplace);
                    setArtwork(picked); showSide(false);
                    await refresh().then(commit);
                } } });
                if (!document.getElementById('imgwin')) hiddenArt?.click();
            },
        });
    }

    // reopen a stored design ("edit" from the calculator): same numbers, same artwork
    if (cfg.from && /^[0-9a-f-]{36}$/.test(cfg.from)) {
        fetch(`${cfg.files}/${cfg.from}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((b) => { if (b?.file?.tool?.kind === cfg.kind) { motifChosen = true; applyValues(b.file.tool.params); if (!('eye_at' in b.file.tool.params)) eyeAt('free'); } })      // a stored design keeps the mode it has
            .catch(() => undefined)
            .finally(() => { track(false); void refresh(); });
    } else {
        const qs = new URLSearchParams(location.search);
        // the wish from the home page, already in this form's own values (App\Domain\Intake\IntakePrefill, docs/AN.md §24.3):
        // a preset (the place on a medal), texts, numbers, choices, colours of parts; `_qty` and `_material` for the last step
        const given: Record<string, unknown> = { ...((stage.cfg.intake as { values?: Record<string, unknown> } | null | undefined)?.values ?? {}) };
        const wished: Record<string, unknown> = {};
        Object.entries(given).forEach(([k, v]) => { if (k !== 'preset' && !k.startsWith('_')) wished[k] = v; });
        // (`_plain`: the wish names its own words or picture, or waits for the visitor's: the sample this page of the tool
        // starts with, our logo on the charm or the golfer on the coaster, would be shown as if it were the answer)
        const plain = given._plain === true;
        const preset = (typeof given.preset === 'string' && cfg.presets[given.preset] ? given.preset : null) ?? qs.get('preset') ?? (plain ? null : cfg.preset);      // from the wish, asked for in the address, or the one this page of the tool starts with
        if (preset && cfg.presets[preset]) {
            applyValues(cfg.presets[preset]);
            form.querySelectorAll('[data-preset]').forEach((o) => o.classList.toggle('chip-on', (o as HTMLElement).dataset.preset === preset));
            applyWhen();
        }
        if (papel) applyValues({ border_mm: PAPEL_MODES.cutout.border_mm });      // the page opens as a cut-out: a thin sheet wants the wider border it always had
        const typed: Record<string, string> = {};
        form.querySelectorAll<HTMLInputElement>('[data-text]').forEach((i) => { const v = qs.get(i.dataset.text!); if (v) typed[i.dataset.text!] = v.slice(0, i.maxLength > 0 ? i.maxLength : 40); });
        if (Object.keys(typed).length) applyValues(typed);
        if (Object.keys(wished).length) {
            if ('motif' in wished) motifChosen = true;
            applyValues(wished);
            // a name of the wish stands instead of our sample picture, like a name typed in the address
            form.querySelectorAll<HTMLInputElement>('[data-text]').forEach((i) => { const k = i.dataset.text!; if (typeof wished[k] === 'string' && wished[k]) typed[k] = String(wished[k]); });
        }
        if (typeof given._qty === 'string' && Number(given._qty) >= 1) ($('param-qty') as HTMLInputElement).value = given._qty;
        const plastic = $('param-material') as HTMLSelectElement;
        if (typeof given._material === 'string' && [...plastic.options].some((o) => o.value === given._material)) plastic.value = given._material;
        // a tool that needs a picture opens with one of ours, so the first thing a visitor sees is a finished thing
        // (a name typed in the address stands instead of the picture, unless the tool puts it under the picture)
        if (!plain && (cfg.captioned || !Object.keys(typed).length) && cfg.sample && !artwork && (shape ? !preset : preset === cfg.preset)) setArtwork({ ref: cfg.sample, name: '', url: null });
        track(!preset && !Object.keys(typed).length && !Object.keys(wished).length);
        void refresh();
        // the picture window: a plain visit to a tool of pictures (no wish, no stored design, no texts in the address) asks for the picture first
        if (!charm && !plain && !qs.get('preset') && !Object.keys(typed).length && !Object.keys(wished).length && !stage.cfg.intake && !asking && !qs.get('decor')) {
            // what each tool does with the picture: the sign becomes the picture (style "picture"), the medal offers its two ways
            // (layers of colour, or a relief of the photo on its face), the cutter takes its outline, the others lay it in colours
            const medal = cfg.kind === 'medallion' && !!decor;
            openImageWindow({
                stage,
                modes: medal ? [{ id: 'layers', label: t('imgwin.mode_layers') }, { id: 'relief', label: t('imgwin.mode_relief') }] : undefined,
                artwork: {
                    upload: uploadArtwork,
                    apply: async (picked, mode) => {
                        if (medal && mode === 'relief') {
                            // a relief of the photo on the front of the medal (decor.ts: lighter = higher), the number and the motif out of the way
                            setArtwork(null);
                            applyValues({ line1: '', line2: '' });
                            decor!.add({ kind: 'photo', face: 'front', image: picked.ref, image_name: picked.name });
                            stage.reveal('decor');
                        } else {
                            setArtwork(picked);
                            if (cfg.kind === 'sign') applyValues({ style: 'picture', line1: '', line2: '' });
                            strawPicked(); if (papel) papelPicked(picked);
                        }
                        await refresh().then(commit);
                    },
                },
            });
        }
    }
}
