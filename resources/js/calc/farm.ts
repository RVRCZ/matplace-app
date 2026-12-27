/**
 * Print farm ("Rent a printer").
 *   bootFarmCta    calculator: the button makes the order from the shared calculation (/c/{token}), a guest's too (docs/AO.md)
 *   bootFarmStart  /farm: the way in that does not start in the calculator: the model handed over, or an STL uploaded
 *   bootFarmOrder  /farm/orders/{token}: preview of the print pose, presets, colours, pay, progress (polled)
 *   bootFarmDashboard  /admin/farm: buttons post over fetch, the answer is a short toast, cards redraw in place
 */
import { visitorCountry } from '../site/visitor_country';
import { presetColours } from './colour_preset';
import { dotAttrs, dotLabel, look, isPatterned, type DotLook } from './color_dot';
import { icon } from '../site/icon';
import { flash, revealIfHidden } from '../site/sticky';
import { BufferGeometry, Float32BufferAttribute } from 'three';
import { Viewer, FacePaint, cutAtHeight, deep } from './viewer';
import { fetchMesh, loadGeometryFromUrl, type MeshProgress } from './loaders';
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';
import { piecesFromHeader } from './painted';
import { money as moneyText } from '../site/money';
import { timelinePrint, timelineDispatch } from './order_timeline';
import { renderGiant, type GiantState } from './giant_progress';
import { printOnly, shippingText, totalText } from './order_price';
import { estimate as roughEstimate, shapeOf, rangeFactors, type RoughConfig } from './rough';
import { exitStage, exitDone, exitBusy } from './exit_survey';
import { orderQuestionPriceShown, orderQuestionStop } from './order_question';

interface Price { time: number; material: number; fixed: number; min_price_applied: boolean; net: number; vat: number; shipping: number; total: number; print_total: number; royalty?: number; discount?: number; print_before_discount?: number; coupon?: { code: string }; inputs: { vat_percent: number } }
/** A colour on offer: one per colour and kind (`group` joins the kinds of one colour into one tile, docs/AL.md §20). The admin's state names where its spools sit (`codes`, "Farm U #3 · ACE 3"), the customer's names no spool. Its price once sliced; before that the rates the page estimates with. */
interface Color { slot: number; name: string; kind?: string; /** the kind of plastic a patterned colour's group belongs to ("PLA Silk" for "PLA Silk dvoubarevné") */ family?: string; hex: string; pattern?: string | null; hexes?: string[] | null; finish?: string | null; photo: string | null; code?: string | null; codes?: string[]; group?: string; enough: boolean; price: Price | null; total: number | null; rates?: Rates; starts_now: boolean; sliced: boolean; second?: Second[]; color_id?: number; machines?: Machine[] }
/** What the price of a colour is made of on its machine: the kind's price per gram and density, the machine's rate and factors (PriceCalculator). */
interface Rates { price_per_gram: number; density: number; hourly_rate: number; time_factor: number; weight_factor: number }
/** A big model before its slice (docs/AL.md §11): what the rough price is computed from, the way the calculator's first page does it. */
interface EstimateCfg { volume_mm3: number; area_mm2: number | null; overhang_share: number | null; triangles?: number | null; rough: RoughConfig; strengths: Record<string, number>; rates: { fixed_fee: number; min_price: number; vat_percent: number; rounding: number }; royalty_czk: number; royalty_cap: number; eur_rate: number }
/** A spool for a second colour or a part; `main` names the first colour's slot on its machine when it sits in another machine than the chosen spool. */
interface Second { slot: number; name: string; kind?: string; hex: string; pattern?: string | null; hexes?: string[] | null; finish?: string | null; photo: string | null; code?: string | null; main?: number | null }
/** A series of trophies as one order (docs/AX.md §19): its pieces, each in its own colours, and how far they are once it is paid. */
interface SeriesState { count: number; unit: number | null; unit_text: string | null; done: number; printing: number; paid: boolean; pieces: { n: number; line: string; color: string | null; copies: number; state: string; number: string | null }[] }
/** One spool of a machine that holds the first colour (by parts): the colour it is, and its slot there. */
/** `short_for`: the parts (their keys) this spool has not enough filament for, once they are sliced (a purge line and a reserve counted). */
interface Spool { slot: number; color_id: number; name: string; kind?: string; hex: string; pattern?: string | null; hexes?: string[] | null; finish?: string | null; photo: string | null; code?: string | null; short_for?: string[] }
/** One spool position of a machine in the operator's order (docs/AL.md §19): what sits in it, whether it may print a part next to the first colour (`offer`) and, when not, why (`reason`). */
interface Position { slot: number; n: number; label: string; color_id: number | null; name: string | null; kind: string | null; hex: string | null; pattern?: string | null; hexes?: string[] | null; finish?: string | null; photo: string | null; code?: string | null; main: boolean; offer: boolean; reason: string | null }
/** What a tile of the colour chooser shows (docs/AL.md §20): the name, the kind, a part's position (`where`), the admin's codes, why it cannot be chosen (`reason`), a badge ("preselected"), the small mark of the start. */
interface Tile { on: boolean; name: string; kind?: string; hex?: string | null; /** a patterned spool's colours for the swatch (docs/AL.md §27) */ look?: DotLook | null; photo?: string | null; where?: string | null; code?: (string | null | undefined)[]; reason?: string | null; badge?: string; mark?: { text: string; now: boolean } | null; attrs: string; foot?: string }
/** A machine holding the first colour: its slot of it (`main`, with its code), how many colours it takes (`limit`), its positions and its other spools; the parts' colours must all be here. */
interface Machine { main: number; name: string; code?: string | null; key?: string; printer_code?: string | null; limit?: number; changer?: boolean; positions?: Position[]; colors: Spool[] }
/** One spool of the order as chosen so far (FarmOrder::spoolLines). */
interface SpoolLine { role: string; n: number | null; part: string | null; name: string; kind: string; hex: string | null; pattern?: string | null; hexes?: string[] | null; code: string | null }
const UNIT_MM: Record<string, number> = { mm: 1, cm: 10, in: 25.4, m: 1000 };
/** Czech "z" or "ze" before a number ("3 ze 7 barev", "3 z 8 barev"); the other languages carry the word in their text. */
const czOf = (n: number): string => ([2, 3, 4, 6, 7, 12, 13, 14, 16, 17].includes(n) ? 'ze' : 'z');
const clampScale = (v: number, max: number) => Math.max(0.25, Math.min(max || 4, v));

/** One change of the design: where (mm, as printed), the colour it was made in, and the spool chosen for it so far. */
interface Change { z: number; hex: string; code: string | null; slot_id: number | null; name?: string | null; spool_hex?: string | null; label?: string | null }
/** One part of a design printed by parts: its plate, the colour the design names for it, and the spool chosen so far. */
interface Part { part: string; plate: number; label: string; hex: string | null; slot_id: number | null; color_id?: number | null; name?: string | null; copies: number; minutes?: number | null; grams?: number | null; spool_hex?: string | null; model_url?: string | null }
interface FarmState {
    /** a giant statue (docs/AW.md): the deposit {share, amount, rest, rest_paid_at} and what the page says of the approval */
    deposit?: { share: number; amount: number; rest: number; rest_paid_at?: string | null } | null;
    giant_quote?: { parts: number; grams: number; days: number; approval: boolean; parcel: boolean; kind?: string } | null;
    token: string; number: string | null; status: string; status_text: string; stage: string | null; stage_step: number | null; stage_total: number; error: string | null; error_text: string | null; big_model?: string | null;
    /** the admin's view: the spools' places ride with the colours (docs/AL.md §20); `material_kind` = the kind the order was made with, the kind a tile of several opens on */
    admin?: boolean; material_kind?: string | null;
    /** money the bank has given back to the card for this order (docs/AO.md §2) */
    refunded?: number | null;
    /** a big model: sliced only on the customer's word (awaiting_choices), the rough price until then; `choosing` = the colours are on offer right now */
    big?: boolean; choosing?: boolean; slice_minutes?: number | null; slice_run?: number; estimate?: EstimateCfg | null;
    /** nothing is sliced before the customer's word (docs/AN.md §26): a small waiting order has one button, a changed choice makes the price out of date; `face_down` = shown turned over, motif up */
    on_demand?: boolean; face_down?: boolean; tool_url?: string | null;
    /** priced before the slice, binding (docs/AN.md §27): the waiting order shows its price at once and is paid from there */
    quote?: boolean;
    /** a tool's design whose coloured parts lie in one body: its model grouped by piece, for the preview before the parts are prepared */
    pieces_url?: string | null;
    quality: string; strength: string; copies: number; max_copies: number | null; plates: number; plates_done: number; giant?: GiantState | null; series?: SeriesState | null; plate_layout: number[]; plate_now: number | null;
    /** the copies of one plate of parts in a grid [columns, rows] (the parts of a design with flush colours, a painted 3MF); null otherwise */
    copies_grid?: [number, number] | null;
    scale: number; min_scale?: number | null; raw_bbox: { x: number; y: number; z: number } | null; slot: number | null; printer: { name: string; bed: string } | null;
    unit: string; unit_guess: { unit: string; confident: boolean } | null; second_slot?: number | null; changes?: Change[]; first_label?: string | null; first_hex?: string | null; max_colors?: number; colors_over?: { text: string; link: string; url: string | null } | null; by_parts?: boolean; parts?: Part[]; part_count?: number; one_plate?: boolean; filament_changes?: number; one_plate_required?: boolean; painted_colors?: boolean; painted_file?: boolean; painted_auto?: boolean; offer_one_color?: boolean; repeatable?: boolean;
    settings?: Record<string, number> | null; admin_overrides?: Record<string, string> | null;
    dims: { x: number; y: number; z: number } | null; warnings: string[]; orientation_changed: boolean; supports: boolean; supports_mode: string; color_change_mm: number | null; second_color: { name: string; hex: string } | null;
    minutes: number | null; grams: number | null; meters: number | null; price: Price | null; total: number | null; currency: string;
    /** the smallest amount the card can be charged in this currency (the gateway's floor); a smaller shortfall is charged as this */
    min_charge?: number;
    /** the discount code field (docs/AT.md): null while the codes are switched off; the page then has no field at all */
    promo?: { code: string | null; applied: boolean; problem: string | null; editable: boolean } | null;
    shipping: Shipping | null; destination: string | null; tracking_url: string | null;
    colors: Color[]; color: { name: string; hex: string; finish?: string | null; code?: string | null } | null; spools?: SpoolLine[]; delivery: string; balance: number; model_url: string | null; supports_url: string | null;
    queue: { start_in: number; finish_in: number; ahead: number; blocked: string | null } | null; pause?: string | null; stopped?: string | null; cancel_keep: number | null;
    print: { status: string; progress: number; snapshot_url: string | null; snapshot_at: string | null } | null;
    timelapse_url?: string | null;
    /** the finished print photographed in the photo box, on its backdrop */
    photo_url?: string | null;
    /** the last card payment made for this order from its page: what the gateway says and what the webhook did with it */
    card?: { status: string; result: string | null } | null;
    short_url?: string | null;
    can_cancel: boolean; final: boolean;
}
/** What delivery is on offer: per country the price of a parcel to a pickup point and to the door, and of a letter for a print that fits one (null = not offered there). */
interface Shipping { weight_g: number; too_big: boolean; modes: string[]; countries: Record<string, { name: string; point: number | null; home: number | null; letter?: number | null; vendors: Record<string, string>[] }> }
interface Prefill { name: string; phone: string; street: string; city: string; zip: string; country: string; country_known?: boolean; point: { id: string; name: string; carrier_id: string; country: string } | null; email?: string | null }
/** `guest`: an order without an account (docs/AO.md): no credit on the page, the card payment carries the e-mail typed in #farm-email */
interface FarmCfg { state: FarmState; prefill?: Prefill; routes: Record<string, string>; csrf: string; guest?: boolean; paid?: number; i18n: Record<string, string> }

const $ = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T | null;
const show = (el: HTMLElement | null, on: boolean) => el?.classList.toggle('hidden', !on);
const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));
const duration = (min: number) => (min >= 60 ? `${Math.floor(min / 60)} h ${min % 60} min` : `${min} min`);

export function bootFarmCta(): void {
    // a tool's page tried to make the order itself and was refused (tool_page.ts Stage.leave): the reason is said once, on
    // the page that follows (next to the farm's button when the farm is still offered), and never kept for a later one
    let refused = '';
    try { refused = sessionStorage.getItem('mp_order_refused') ?? ''; if (refused) sessionStorage.removeItem('mp_order_refused'); } catch { /* private mode */ }
    const btn = $<HTMLButtonElement>('cta-farm');
    if (!btn) return;
    const note = $('cta-farm-note');
    const wait = note?.textContent ?? '';
    if (refused && note) { note.textContent = refused; show(note, true); }
    btn.addEventListener('click', async () => {
        // the calculator rewrites the address to /c/{token} (/en/c/{token} in another language) once the calculation exists
        const m = location.pathname.match(/^(?:\/[a-z]{2})?\/c\/([A-Za-z0-9_-]+)/);
        if (!m) { if (note) note.textContent = wait; show(note, true); return; }
        // a painted 3MF (docs/AL.md §14): the calculator's two buttons set data-colors on this one (painted | one) before the click
        const start = `${btn.dataset.url}?calc=${encodeURIComponent(m[1])}${btn.dataset.colors === 'one' ? '&colors=one' : ''}`;
        if (!btn.dataset.store) { location.href = start; return; }
        // the order is made now (a guest's under the anonymous session) and its page opens (material, settings, colours, price); the button says it works
        const label = btn.innerHTML;
        btn.disabled = true; show(note, false);
        btn.textContent = btn.dataset.busy || label;
        btn.setAttribute('aria-busy', 'true');
        const done = (): void => { btn.innerHTML = label; btn.disabled = false; btn.removeAttribute('aria-busy'); };
        try {
            const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
            const res = await fetch(btn.dataset.store, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ calc: m[1], copies: Number((document.getElementById('quantity') as HTMLInputElement | null)?.value) || undefined, colors: btn.dataset.colors === 'one' || btn.dataset.colors === 'painted' ? btn.dataset.colors : undefined }) });
            const json = await res.json().catch(() => ({})) as { url?: string; message?: string };
            if (res.ok && json.url) { location.href = json.url; return; }
            // the farm said why not (closed, daily limit, e-mail not confirmed…): said here, the button stays
            if ((res.status === 422 || res.status === 403 || res.status === 429) && json.message) { if (note) note.textContent = json.message; show(note, true); done(); return; }
        } catch { /* offline for a moment: the start page tries again */ }
        location.href = start;
    });
}

/** Admin order page: the model in its print pose; an order by parts as its plates, each in the colour of its spool. */
export function bootFarmAdminViewer(): void {
    const canvas = $<HTMLCanvasElement>('admin-farm-viewer');
    if (!canvas?.dataset.model) return;
    const viewer = new Viewer(canvas);
    let parts: { url: string; hex: string | null }[] = [];
    try { parts = JSON.parse(canvas.dataset.parts ?? '[]'); } catch { parts = []; }
    if (parts.length >= 2) {
        loadParts(parts.map((x) => x.url), canvas.dataset.together === '1').then(({ geom, flags }) => { viewer.setGeometry(geom, 1, null); viewer.paint(partPaint(flags, parts.map((x) => x.hex))); }).catch(() => undefined);
        return;
    }
    loadGeometryFromUrl(canvas.dataset.model).then((g) => viewer.setGeometry(g, 1, null)).catch(() => undefined);
}

/**
 * An order printed by parts as it comes off the machines. Every part on its own plate (prepared on its own, so the parts
 * do not share coordinates): laid side by side 10 mm apart, standing on the bed. All parts on one plate, the machine
 * changing spools (`together`): every part was moved by the same vector, so they stay where they are, assembled. Every
 * triangle is flagged with its part, so FacePaint colours each part in the colour of its spool.
 */
async function loadParts(urls: string[], together = false, on?: MeshProgress): Promise<{ geom: BufferGeometry; flags: Uint8Array }> {
    const got = urls.map(() => [0, 0]);
    const loaded = await Promise.all(urls.map((u, i) => loadGeometryFromUrl(u, on && ((a, b) => {
        got[i] = [a, b];
        on(got.reduce((s, x) => s + x[0], 0), got.every((x) => x[1] > 0) ? got.reduce((s, x) => s + x[1], 0) : 0);
    }))));
    const chunks: Float32Array[] = [];
    const counts: number[] = [];
    let x = 0;
    loaded.forEach((g0) => {
        const g = g0.index ? g0.toNonIndexed() : g0;
        g.computeBoundingBox();
        const b = g.boundingBox!;
        const pos = g.getAttribute('position');
        const out = new Float32Array(pos.count * 3);
        for (let v = 0; v < pos.count; v++) {
            out[v * 3] = together ? pos.getX(v) : pos.getX(v) - b.min.x + x;
            out[v * 3 + 1] = together ? pos.getY(v) : pos.getY(v) - (b.min.y + b.max.y) / 2;
            out[v * 3 + 2] = together ? pos.getZ(v) : pos.getZ(v) - b.min.z;
        }
        chunks.push(out);
        counts.push(pos.count / 3);
        x += b.max.x - b.min.x + 10;
    });
    const all = new Float32Array(chunks.reduce((n, c) => n + c.length, 0));
    let at = 0;
    chunks.forEach((c) => { all.set(c, at); at += c.length; });
    const geom = new BufferGeometry();
    geom.setAttribute('position', new Float32BufferAttribute(all, 3));
    geom.computeVertexNormals();
    const flags = new Uint8Array(all.length / 9);
    let t = 0;
    counts.forEach((n, i) => { flags.fill(i, t, t + n); t += n; });
    return { geom, flags };
}

/**
 * A tool's design by parts before anything was prepared for it (an order waiting for the customer's word, docs/AN.md
 * §26): the design's model with its triangles grouped by piece (ToolsApiController::paramPieces, the one the
 * calculation paints by), every triangle flagged with its part of the order, so the preview shows the motif in the
 * colours chosen instead of one plain body. A piece the order has no part for takes the first part's colour.
 */
async function loadPieces(url: string, parts: string[], on?: MeshProgress): Promise<{ geom: BufferGeometry; flags: Uint8Array }> {
    const { res, body } = await fetchMesh(url, on);
    const loaded = new STLLoader().parse(body);
    const geom = loaded.index ? loaded.toNonIndexed() : loaded;
    const triangles = geom.getAttribute('position').count / 3;
    const pieces = piecesFromHeader(res.headers.get('X-Pieces'), triangles);
    if (!pieces) throw new Error('pieces');
    const flags = new Uint8Array(triangles);
    pieces.forEach((p) => flags.fill(Math.max(0, parts.indexOf(p.name)), p.tris[0], p.tris[1]));
    return { geom, flags };
}

/** The parts in their colours: the spool's as the swatches show it, the viewer's default for a part without one. */
function partPaint(flags: Uint8Array, hexes: (string | null)[]): FacePaint {
    const rgb = hexes.map((h) => deep(rgbOf(h ?? '')));
    return { flags, color: (f) => rgb[f] ?? rgb[0] };
}

/** "#rrggbb" as numbers 0..1; anything else is the default blue of the viewer. */
function rgbOf(hex: string): [number, number, number] {
    const m = /^#?([0-9a-f]{6})$/i.exec(hex);
    const n = m ? parseInt(m[1], 16) : 0x83a6d4;
    return [((n >> 16) & 255) / 255, ((n >> 8) & 255) / 255, (n & 255) / 255];
}

/**
 * Where a new colour starts: a hair above the change. The top face of the layer below lies exactly at the height of
 * the change and belongs to the colour below (measured at the change itself, rounding put the whole face into the
 * new colour and a code was lost in it).
 */
const edge = (changeZ: number): number => changeZ * 1.02;

/** The model as the colours will print it: cut at every change, so each face lies whole in one colour. */
const cutForTones = (geom: BufferGeometry, heights: number[]): BufferGeometry => heights.filter((z) => z > 0).reduce((g, z) => cutAtHeight(g, edge(z)), geom);

/**
 * A plate with a text, a picture in colours one on another: every triangle takes the colour of the highest change
 * below its middle. A change the customer left "the same" keeps the colour printing before it.
 */
function multiTone(geom: BufferGeometry, heights: number[], first: string, picked: (string | null)[]): FacePaint | null {
    const pos = geom.getAttribute('position');
    if (!pos || geom.index) return null;
    const tones: string[] = [first];
    heights.forEach((_, i) => tones.push(picked[i] ?? tones[i]));
    const flags = new Uint8Array(pos.count / 3);
    for (let t = 0; t < flags.length; t++) {
        const z = (pos.getZ(t * 3) + pos.getZ(t * 3 + 1) + pos.getZ(t * 3 + 2)) / 3;
        let k = 0;
        heights.forEach((h, i) => { if (h > 0 && z > edge(h)) k = i + 1; });
        flags[t] = k;
    }
    // the colours as the swatches of the spools show them: a dark code stays dark on a light plate
    const rgb = tones.map((h) => deep(rgbOf(h)));
    return { flags, color: (f) => rgb[f] ?? rgb[0] };
}

export function bootFarmStart(): void {
    const cfg = (window as unknown as { MP_FARM_START?: { upload: string; files: string; maxMb: number; text: Record<string, string> } }).MP_FARM_START;
    // a look at the model: the one handed over (from the calculator, a card, a print made before), or the one just
    // uploaded; colours and settings are chosen on the order page
    const preview = $<HTMLCanvasElement>('farm-preview');
    let viewer: Viewer | null = null;
    const showModel = (url: string, scale: number): void => {
        if (!preview) return;
        viewer ??= new Viewer(preview);
        show($('farm-preview-box'), true);
        loadGeometryFromUrl(url).then((g) => viewer!.setGeometry(g, scale, null)).catch(() => show($('farm-preview-box'), false));
    };
    if (preview?.dataset.model) showModel(preview.dataset.model, Number(preview.dataset.scale || 1) || 1);

    const input = $<HTMLInputElement>('farm-upload');
    if (!cfg || !input) return;
    const status = $('farm-upload-status')!;
    const go = $<HTMLButtonElement>('farm-continue')!;
    const say = (t: string) => { status.textContent = t; show(status, t !== ''); };

    // drag & drop onto the zone hands the file to the input
    const zone = $('farm-dropzone');
    zone?.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('border-action', 'bg-action-soft'); });
    zone?.addEventListener('dragleave', () => zone.classList.remove('border-action', 'bg-action-soft'));
    zone?.addEventListener('drop', (e) => {
        e.preventDefault();
        zone.classList.remove('border-action', 'bg-action-soft');
        const file = e.dataTransfer?.files?.[0];
        if (!file) return;
        const dt = new DataTransfer(); dt.items.add(file); input.files = dt.files;
        input.dispatchEvent(new Event('change'));
    });

    input.addEventListener('change', async () => {
        const file = input.files?.[0];
        go.disabled = true;
        if (!file) return;
        if (!file.name.toLowerCase().endsWith('.stl')) { say(cfg.text.badFormat); return; }
        if (file.size > cfg.maxMb * 1024 * 1024) { say(cfg.text.tooBig); return; }
        say(cfg.text.uploading);
        try {
            const fd = new FormData(); fd.append('file', file);
            const up = await fetch(cfg.upload, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: fd });
            if (!up.ok) throw new Error('upload');
            let info = (await up.json()).file;
            say(cfg.text.processing);
            for (let i = 0; i < 80 && info.status !== 'ready' && info.status !== 'failed'; i++) {
                await new Promise((r) => setTimeout(r, 1500));
                info = (await (await fetch(`${cfg.files}/${info.uuid}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json()).file;
            }
            if (info.status !== 'ready') throw new Error('processing');
            $<HTMLInputElement>('farm-file')!.value = info.uuid;
            say(file.name);
            zone?.querySelector('.btn-primary')?.replaceChildren(document.createTextNode(file.name));
            showModel(`${cfg.files}/${info.uuid}/model.stl`, 1);
            go.disabled = false;
        } catch {
            say(cfg.text.failed);
        }
    });
}

export function bootFarmOrder(): void {
    const cfg = (window as unknown as { MP_FARM?: FarmCfg }).MP_FARM;
    const canvas = $<HTMLCanvasElement>('farm-viewer');
    if (!cfg || !canvas) return;

    // a text with a count `n` may have forms of its own for one and for a few ("<key>.one", "<key>.few": 1 den, 2 dny, 5 dní); the key itself is the rest
    const plurals = new Intl.PluralRules(document.documentElement.lang || 'cs');
    const formOf = (k: string, n: unknown): string => { const f = typeof n === 'number' ? `${k}.${plurals.select(n)}` : k; return cfg.i18n[f] && cfg.i18n[f] !== f ? f : k; };
    const tr = (k: string, p: Record<string, string | number> = {}) => Object.entries(p).reduce((s, [a, b]) => s.replace(`:${a}`, String(b)), cfg.i18n[formOf(k, p.n)] ?? k);
    const viewer = new Viewer(canvas);
    let state = cfg.state;
    /**
     * The model on its way to the viewer, said on the empty canvas: first that the preview is being prepared (the server makes
     * the light copy of a big model), then how many megabytes of it are here. Only for what takes over half a second.
     */
    const meshNote = (): { on: MeshProgress; end: () => void } => {
        const el = $('farm-model-loading');
        const mb = (n: number): string => new Intl.NumberFormat(document.documentElement.lang || 'cs', { maximumFractionDigits: 1, minimumFractionDigits: 1 }).format(n / 1048576);
        let text = tr('farm.order.model_wait');
        const timer = window.setTimeout(() => { if (el) { el.textContent = text; show(el, true); } }, 500);
        return {
            on: (got, total) => { if (total > 0) { text = tr('farm.order.model_mb', { got: mb(got), all: mb(total) }); if (el && !el.classList.contains('hidden')) el.textContent = text; } },
            end: () => { window.clearTimeout(timer); if (el) show(el, false); },
        };
    };
    // how far the customer got on this page before paying (StepController, /admin/stats/campaigns): each step once per
    // page load, only while the order is unpaid and never in the admin's view; `what` = the field or the last step
    const opened = Date.now();
    const told = new Set<string>();
    let lastStep = 'opened';
    const unpaid = (): boolean => !state.admin && ['awaiting_choices', 'uploaded', 'sliced'].includes(state.status);
    const step = (name: string, what?: string, ms?: number): void => {
        exitStage(name);
        if (name === 'o_pay') { exitDone(); orderQuestionStop(); }
        if (told.has(name) || !unpaid() || (navigator as Navigator & { webdriver?: boolean }).webdriver) return;
        told.add(name);
        if (name !== 'o_left') lastStep = name;
        const body = new URLSearchParams({ tool: 'order', step: name });
        if (what && /^[a-z][a-z0-9_-]{0,31}$/.test(what)) body.set('what', what);
        if (ms !== undefined) body.set('ms', String(Math.max(0, Math.min(3600000, Math.round(ms)))));
        try { if (navigator.sendBeacon?.('/api/step', body)) return; } catch { /* fall through to fetch */ }
        void fetch('/api/step', { method: 'POST', body, keepalive: true, credentials: 'same-origin' }).catch(() => undefined);
    };
    // left without paying (not on the way to the gateway): how long the page was open and what was done last
    window.addEventListener('pagehide', () => { if (!told.has('o_pay')) step('o_left', lastStep, Date.now() - opened); });
    // a design built with its face on the bed (flush colours, a medal's flush motif) is shown turned over, motif up, the
    // way it is used; the print pose and the slice stay as they are, a line under the preview says so (docs/AN.md §26 C)
    if (state.face_down) viewer.setTurned(true);
    let shownModel = '';
    let shownSupports = '';
    let supportsOn = true;
    let picked: number | null = state.slot ?? null;                    // the colour the order was made with, if it is still on offer
    let kindShown: string | null = null;                               // the kind of plastic the colours are filtered by; null = all
    // what the order holds; a kind the farm does not offer (any more) is replaced once the offer is drawn
    let delivery = state.delivery || '';
    // amounts of this order, in the currency it is priced in
    const money = (n: number): string => moneyText(n, state.currency);
    // where a parcel would go: the country of the profile when we send there, else the first one on offer
    // … or, with no country in a profile, the one the visitor sits in: a German saw a total with the delivery to Czechia (27 Dec 2026)
    const guessed = cfg.prefill?.country_known ? null : visitorCountry();
    let country = guessed && state.shipping?.countries[guessed] ? guessed : cfg.prefill?.country ?? 'CZ';
    show($('farm-elsewhere'), !!guessed && Object.keys(state.shipping?.countries ?? {}).length > 0 && !state.shipping?.countries[guessed] && unpaid());
    const deliveryKind = (mode: string): 'point' | 'home' | 'letter' | null => (mode === 'packeta_point' ? 'point' : mode === 'packeta_home' ? 'home' : mode === 'letter' ? 'letter' : null);
    const kind = (): 'point' | 'home' | 'letter' | null => deliveryKind(delivery);
    // what the address needs: a courier calls before coming, nobody calls about a letter (Shipping::LETTER)
    const addressFields = (): string[] => (kind() === 'letter' ? ['name', 'street', 'city', 'zip'] : ['name', 'phone', 'street', 'city', 'zip']);
    // no parcel: picked up in person, or "Domluvit individuálně" – a phone and an e-mail, the operator gets in touch (Shipping::INDIVIDUAL)
    const LOCAL = ['pickup', 'individual'];
    const contactVal = (f: string): string => (document.querySelector<HTMLInputElement>(`#farm-individual [name="contact[${f}]"]`)?.value ?? '').trim();
    // a guest's e-mail is the one of the card payment; an account's is in the box (it starts as the account's)
    const contactEmailField = (): HTMLInputElement | null => (cfg.guest ? $<HTMLInputElement>('farm-email') : document.querySelector<HTMLInputElement>('#farm-individual [name="contact[email]"]'));
    const contactMissing = (): HTMLInputElement | null => {
        const phone = document.querySelector<HTMLInputElement>('#farm-individual [name="contact[phone]"]');
        if (phone && (phone.value.match(/\d/g) ?? []).length < 9) return phone;
        const email = contactEmailField();
        return email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim()) ? email : null;
    };
    const pointBox = $('farm-point');
    const pointOf = (): { id: string; name: string; carrier_id: string; country: string } => {
        const v = (f: string) => pointBox?.querySelector<HTMLInputElement>(`[data-pickup="${f}"]`)?.value ?? '';
        return { id: v('id'), name: v('name'), carrier_id: v('carrier_id'), country: v('country') };
    };
    // the price with a parcel comes from the server (the country may change the VAT, the weight the band): asked
    // whenever colour, kind of delivery or country change; until the answer is here there is nothing to pay
    let quoted: { key: string; price: Price; total: number } | null = null;
    let quoting = '';
    // the price depends on the machine, and a second or part spool may move the order to another machine holding the
    // same first colour: the quote carries those spools too
    const otherSlots = (): { change_slots: (number | null)[]; part_slots: Record<string, number | null> | undefined } => ({ change_slots: changes, part_slots: resolved().part_slots });
    // …and the slice it was asked for: after "Přepočítat cenu" the same colour and delivery have another price (found on
    // production 14 Nov 2026: four pieces showed the price of two, 150 Kč, while the order held 260 Kč)
    // … and, priced before the slice, the price of the choices (a changed choice is priced again without a slice)
    const quoteKey = (): string => `${resolved().slot}|${delivery}|${country}|${JSON.stringify(otherSlots())}|${state.slice_run ?? 0}|${state.status}|${state.promo?.code ?? ''}|${state.total ?? ''}`;
    const askQuote = async (): Promise<void> => {
        const key = quoteKey();
        if (!kind() || picked === null || quoted?.key === key || quoting === key) return;
        quoting = key;
        const r = await post(cfg.routes.quote, { slot: resolved().slot, delivery, country, ...otherSlots() });
        if (quoting === key) quoting = '';
        if (r.ok && key === quoteKey()) { quoted = { key, price: r.json.price as unknown as Price, total: Number(r.json.total) }; render(); }
    };
    // the spool of every change of the design (bottom to top); null = no change there, the colour before goes on
    let changes: (number | null)[] = (state.changes ?? []).map((c) => c.slot_id ?? null);
    const byHand = new Set<number>();                                  // rows where "no change" was chosen on purpose
    // printed by parts: the colour of every part (null = the first colour) – the customer picks colours, the farm the machine:
    // the one that holds the first colour and every part's colour (`machine`, found when the colours are rendered); a part
    // stored on the first colour's spool was put there on purpose and stays so
    const partColours: Record<string, number | null> = Object.fromEntries((state.parts ?? []).map((p) => [p.part, p.color_id ?? null]));
    const partByHand = new Set<string>((state.parts ?? []).slice(1).filter((p) => p.slot_id !== null && p.color_id === (state.parts ?? [])[0]?.color_id).map((p) => p.part));
    let machine: Machine | null = null;
    // the chooser by machine (docs/AL.md §19): the card the customer chose (its first-colour slot; null = the machine of the
    // order's spools, else the one meeting most of the design's colours), whether it was just changed (the parts picked again
    // on the new machine are said once), and the parts whose colour the page picked for the customer (shown as preselected)
    let machineByHand: number | null = null;
    let setPreset = false;                                             // the first look at a fresh order: the nearest set of colours is ticked once (renderSecond)
    let machineSwitched = false;
    // what the page said after colours had to give way to one another: stays until the next choice (a render alone must not wipe it)
    let clashNote = '';
    const repickedByClash = new Set<string>();
    const sayClash = (text: string): void => { const el = $('farm-clash-toast'); if (el) { el.textContent = text; show(el, text !== ''); } };
    const partAuto = new Set<string>();
    let partAutoKnown = false;
    // what the server gets: the first colour's slot on that machine and, per part, its colour's slot there – never two machines'
    const resolved = (): { slot: number | null; part_slots: Record<string, number | null> | undefined } => {
        // a plate with a text: once a change has a spool, the first colour's slot on the machine the changes come from (docs/AL.md §20)
        if (!state.by_parts) return { slot: (state.changes ?? []).length && machine && changes.some((s) => s !== null) ? machine.main : picked, part_slots: undefined };
        const main = machine ? machine.main : picked;
        return { slot: main, part_slots: Object.fromEntries((state.parts ?? []).map((p) => { const id = partColours[p.part] ?? null; const s = id !== null && machine ? machine.colors.find((x) => x.color_id === id)?.slot : undefined; return [p.part, s ?? main]; })) };
    };
    // colours chosen that no single machine holds together: said on the page, nothing is sent
    const noMachine = (): boolean => !!state.by_parts && machine === null && (state.parts ?? []).slice(1).some((p) => (partColours[p.part] ?? null) !== null);
    const changeHeights = (): number[] => (state.changes ?? []).map((c) => c.z);
    let geom: BufferGeometry | null = null;
    let partFlags: Uint8Array | null = null;          // an order by parts shown as its plates: the part of every triangle
    let piecesOff = false;                            // the design's pieces could not be had: the plain model is shown instead
    // the colour a part prints in: the spool chosen for it (none = the main colour), the design's own colour before that
    const partHex = (p: Part): string | null => {
        const c = state.colors.find((x) => x.slot === picked);
        if (!state.choosing) return p.spool_hex ?? p.hex ?? state.color?.hex ?? null;
        const id = partColours[p.part] ?? null;
        const spools = (c?.machines ?? []).flatMap((m) => m.colors);
        return (id === null || id === c?.color_id ? c?.hex : spools.find((x) => x.color_id === id)?.hex) ?? p.hex ?? c?.hex ?? null;
    };
    // the model as the machine will print it: the first colour, then every change at its height
    const paintTones = (): void => {
        if (partFlags) {
            viewer.paint(partPaint(partFlags, (state.parts ?? []).map(partHex)));
            return;
        }
        const c = state.colors.find((x) => x.slot === picked);
        const first = (state.choosing ? c?.hex : state.color?.hex) ?? null;
        // every spool a change may name: the first colour here and on every machine that holds it, their other spools, the flat offer
        const spools = c ? [{ slot: c.slot, hex: c.hex }, ...(c.machines ?? []).flatMap((m) => [{ slot: m.main, hex: c.hex }, ...m.colors]), ...(c.second ?? [])] : [];
        // once chosen, the spool's colour, not the design's (F26-000145, 8 Nov 2026: the queued charm showed the design's oranges)
        const picks = (state.changes ?? []).map((w, i) => (state.choosing ? spools.find((s) => s.slot === changes[i])?.hex ?? null : (w.slot_id === null ? null : (w.spool_hex ?? w.hex))));
        viewer.paint(geom && changeHeights().length && first ? multiTone(geom, changeHeights(), first, picks) : null);
    };
    let timer = 0;
    const wanted = { quality: state.quality, strength: state.strength, supports: state.supports_mode || 'auto', unit: state.unit, copies: state.copies || 1, scale: state.scale || 1, by_parts: !!state.by_parts, settings: { ...(state.settings ?? {}) } as Record<string, number | string> };
    // what the page holds differs from what the order was computed with (quality, strength, supports, unit, copies, size,
    // the advanced numbers, by parts): nothing is sliced by itself, one button recalculates
    const choicesChanged = (): boolean => {
        const s = state;
        return wanted.by_parts !== !!s.by_parts || wanted.quality !== s.quality || wanted.strength !== s.strength || wanted.supports !== (s.supports_mode || 'auto') || wanted.unit !== s.unit
            || wanted.copies !== (s.copies || 1) || Math.abs(wanted.scale - (s.scale || 1)) > 0.0005 || settingsOf(wanted.settings) !== settingsOf(s.settings);
    };
    // with the slice on the customer's word (docs/AN.md §26) the price on the page is then out of date: greyed, said so,
    // and nothing can be paid until it is recalculated. With the switch off the page behaves as it did
    const stalePrice = (): boolean => !!state.on_demand && state.status === 'sliced' && choicesChanged();
    // priced before the slice (docs/AN.md §27): the waiting order has its price and is paid like a sliced one
    const priced = (): boolean => state.status === 'sliced' || (state.status === 'awaiting_choices' && !!state.quote);
    // … a changed choice is priced again by the server without a slice, a moment after the last change; meanwhile the
    // price is greyed and nothing is paid for choices the price is not for yet
    const requoting = (): boolean => !!state.quote && state.status === 'awaiting_choices' && choicesChanged();
    let requoteTimer = 0;
    let requoteSent = '';
    const requote = (): void => {
        window.clearTimeout(requoteTimer);
        requoteTimer = window.setTimeout(async () => {
            const key = JSON.stringify(wanted);
            if (!requoting() || requoteSent === key) return;
            requoteSent = key;
            const r = await post(cfg.routes.reslice, { ...wanted, slot: resolved().slot, ...otherSlots() });
            requoteSent = '';
            if (r.ok) { state = r.json as unknown as FarmState; quoted = null; render(); return; }
            const err = $('farm-error')!; err.textContent = String(r.json.message ?? ''); show(err, true); revealIfHidden(err);
        }, 350);
    };
    // the parts of the design printed apart or together: a preset like the others, the order is sliced again
    $('farm-by-parts')?.addEventListener('change', (e) => { wanted.by_parts = (e.target as HTMLInputElement).checked; step('o_by_parts', wanted.by_parts ? 'on' : 'off'); render(); });
    // the "advanced" numbers and choices: what the fields hold, only the filled ones (a select is a word, an input a number)
    const settingInputs = [...document.querySelectorAll<HTMLInputElement | HTMLSelectElement>('#farm-advanced [data-setting]')];
    const settingsOf = (s: Record<string, number | string> | null | undefined): string => JSON.stringify(Object.fromEntries(Object.entries(s ?? {}).filter(([, v]) => v !== null && v !== undefined).sort()));
    settingInputs.forEach((i) => i.addEventListener(i instanceof HTMLSelectElement ? 'change' : 'input', () => {
        const v = i.value.trim();
        if (v === '') delete wanted.settings[i.dataset.setting!]; else wanted.settings[i.dataset.setting!] = i instanceof HTMLSelectElement ? v : Math.round(Number(v));
        step('o_setting');
        render();
    }));
    // the model's own millimetres (in the chosen unit) so a typed dimension gives a factor
    const nativeMm = (): { x: number; y: number; z: number } | null => state.raw_bbox ? { x: state.raw_bbox.x * (UNIT_MM[wanted.unit] ?? 1), y: state.raw_bbox.y * (UNIT_MM[wanted.unit] ?? 1), z: state.raw_bbox.z * (UNIT_MM[wanted.unit] ?? 1) } : null;
    const renderSizeInputs = (): void => {
        const n = nativeMm();
        (['x', 'y', 'z'] as const).forEach((axis) => {
            const el = $<HTMLInputElement>(`farm-size-${axis}`);
            if (el && document.activeElement !== el) el.value = n ? String(Math.round(n[axis] * wanted.scale * 10) / 10) : '';
        });
        const pct = $('farm-size-pct'); if (pct) pct.textContent = n ? `${Math.round(wanted.scale * 100)} %` : '';
        show($('farm-size-reset'), !!n && Math.abs(wanted.scale - leastScale()) > 0.0005);
        // a figure with a thin leg or neck: the smallest size it is printed in, said under the fields
        const least = $('farm-size-min');
        if (least) {
            const held = !!n && (state.min_scale ?? 0) > 0;
            if (held) least.textContent = (least.dataset.text ?? '').replace(':mm', String(Math.ceil(Math.max(n!.x, n!.y, n!.z) * state.min_scale! - 0.05)));
            show(least, held);
        }
    };
    // the original size, or the smallest one a figure with thin legs is printed in (FigureMinSize)
    const leastScale = (): number => Math.max(1, state.min_scale ?? 0);
    $('farm-size-reset')?.addEventListener('click', () => { wanted.scale = leastScale(); render(); });
    (['x', 'y', 'z'] as const).forEach((axis) => $(`farm-size-${axis}`)?.addEventListener('change', (e) => {
        const n = nativeMm(); const v = Number((e.target as HTMLInputElement).value);
        if (n && n[axis] > 0 && v > 0) wanted.scale = Math.round(Math.max(state.min_scale ?? 0, clampScale(v / n[axis], 4)) * 1000) / 1000;
        render();
    }));

    const post = async (url: string, body: unknown): Promise<{ ok: boolean; status: number; json: Record<string, unknown> }> => {
        const res = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, body: JSON.stringify(body) });
        return { ok: res.ok, status: res.status, json: await res.json().catch(() => ({})) };
    };

    const total = (): number | null => {
        const c = state.colors.find((x) => x.slot === picked);
        if (!c) return state.total;
        if (LOCAL.includes(delivery)) return c.total;
        return kind() && quoted?.key === quoteKey() ? quoted.total : null;
    };
    // the price of the print alone (with VAT and the designer's share, without delivery): the big number of the page.
    // Before payment the picked colour's (or the delivery quote's, the country may change the VAT), after it the order's
    const priceNow = (): Price | null => (priced() && ((kind() && quoted?.key === quoteKey() ? quoted.price : null) ?? state.colors.find((x) => x.slot === picked)?.price)) || state.price;
    const printPrice = (): number | null => printOnly(priceNow());
    // the small line under it: what the delivery chosen costs (before payment), or what it cost (after) – order_price.ts
    const shippingLine = (): string => {
        const open = priced();
        return shippingText(open ? delivery : state.delivery, open ? (kind() && quoted?.key === quoteKey() ? quoted.price : null) : state.price, open, tr, money);
    };

    // delivery: the kinds on offer with their price for the chosen country, the country, the pickup point or the address
    const renderDelivery = (): void => {
        const ship = state.shipping;
        const countries = ship?.countries ?? {};
        const codes = Object.keys(countries);
        if (!countries[country]) country = codes[0] ?? 'CZ';
        const here = countries[country];
        const select = $<HTMLSelectElement>('farm-country');
        if (select && select.options.length !== codes.length) {
            select.innerHTML = codes.map((c) => `<option value="${esc(c)}">${esc(countries[c].name)}</option>`).join('');
        }
        if (select) select.value = country;
        const pickup = (ship?.modes ?? []).includes('pickup');
        const local = (mode: string): boolean => LOCAL.includes(mode) && (ship?.modes ?? []).includes(mode);
        const offered = (mode: string): boolean => { const k = deliveryKind(mode); return k === null ? local(mode) : (here?.[k] ?? null) !== null; };
        // a kind that is not offered in the chosen country (or at all) cannot stay chosen: the next one on offer takes its place
        if (ship && !offered(delivery)) delivery = ['packeta_point', 'packeta_home', 'letter', 'pickup', 'individual'].find(offered) ?? '';
        document.querySelectorAll<HTMLButtonElement>('#farm-delivery .seg').forEach((b) => {
            const mode = b.dataset.value!;
            const k = deliveryKind(mode);
            const anywhere = k === null ? local(mode) : codes.some((c) => (countries[c][k] ?? null) !== null);
            const amount = k === null ? 0 : here?.[k] ?? null;
            b.classList.toggle('hidden', !anywhere);
            b.classList.toggle('seg-on', mode === delivery);
            b.disabled = amount === null;
            const label = b.querySelector<HTMLElement>('[data-price]');
            if (label) label.textContent = mode === 'individual' ? tr('farm.delivery.individual_price') : amount === null ? tr('farm.delivery.not_here') : amount > 0 ? money(amount) : tr('farm.delivery.free');
        });
        show($('farm-individual'), delivery === 'individual');
        const note = $('farm-delivery-note');
        if (note) { note.textContent = ship?.too_big ? tr(pickup ? 'farm.delivery.too_big_pickup' : 'farm.delivery.too_big') : ''; show(note, !!ship?.too_big); }
        show($('farm-parcel'), kind() !== null);
        show(pointBox, kind() === 'point');
        document.querySelectorAll<HTMLElement>('#farm-address [data-home]').forEach((el) => show(el, kind() === 'home' || kind() === 'letter'));
        // a letter: what it is (no tracking) instead of the carrier's line about the phone
        show($('farm-letter-hint'), kind() === 'letter');
        show($('farm-phone-hint'), kind() !== 'letter');
        if (pointBox && ship) {
            pointBox.dataset.vendors = JSON.stringify(Object.fromEntries(codes.map((c) => [c, countries[c].vendors])));
            pointBox.dataset.weight = String(ship.weight_g / 1000);
            // the favourite point of another country does not apply here
            const p = pointOf();
            if (p.id && p.country && p.country !== country) pointBox.dispatchEvent(new CustomEvent('pickup:clear'));
        }
        void askQuote();
    };

    /** What is still missing before a parcel can be paid for: null = nothing. */
    const deliveryMissing = (): string | null => {
        if (delivery === 'pickup') return null;
        if (delivery === 'individual') return contactMissing() ? tr('farm.delivery.fill_contact') : null;
        // nothing on offer for this print (too big for a parcel and nobody hands prints over), or nothing chosen yet
        if (!kind()) return tr(state.shipping?.too_big ? 'farm.delivery.too_big' : 'farm.delivery.none');
        const val = (f: string) => (document.querySelector<HTMLInputElement>(`#farm-address [name="address[${f}]"]`)?.value ?? '').trim();
        if (kind() === 'point') return pointOf().id && val('name') ? null : tr('farm.delivery.pick_point');
        return addressFields().every((f) => val(f) !== '') ? null : tr(kind() === 'letter' ? 'farm.delivery.fill_letter' : 'farm.delivery.fill_address');
    };
    // the field the delivery still needs: the way, the pickup point, or the first empty line of the address
    const deliveryField = (): HTMLElement | null => {
        if (delivery === 'individual') return contactMissing() ?? $('farm-individual');
        if (!kind()) return $('farm-delivery');
        const empty = (f: string) => { const i = document.querySelector<HTMLInputElement>(`#farm-address [name="address[${f}]"]`); return i && i.value.trim() === '' ? i : null; };
        // a field not on the page (no picker without the carrier's key): the choice of the way above it instead
        const onPage = (el: HTMLElement | null | undefined) => (el && el.offsetParent !== null ? el : $('farm-delivery'));
        if (kind() === 'point') return onPage(pointOf().id ? empty('name') : pointBox);
        return onPage(addressFields().map(empty).find((i) => i !== null));
    };
    // why the order cannot be paid yet, and where on the page that is fixed; null = ready
    const payBlocker = (): { el: HTMLElement | null; text: string } | null => {
        // a choice changed after the price was computed: the price is out of date, recalculated first (stalePrice)
        if (stalePrice()) return { el: $('farm-reslice'), text: tr('farm.order.price_stale_pay') };
        if (requoting()) return { el: null, text: '' };   // the price of the new choices is on its way
        if (picked === null) return { el: $('farm-material'), text: tr('farm.order.bar.pick_color') };
        if (state.colors.find((c) => c.slot === picked)?.sliced === false) return { el: $('farm-recolor'), text: tr('farm.order.recolor_first') };
        if (noMachine()) return { el: $('farm-material'), text: tr('farm.order.colors_no_machine') };
        const missing = deliveryMissing();
        if (missing) return { el: deliveryField(), text: missing };
        if (total() === null) return { el: null, text: '' };   // the delivery's price is on its way
        // the e-mail of a guest, the terms: in the page's words (the browser's own are in the browser's language)
        const bad = $('farm-pay')?.querySelector<HTMLInputElement>(':invalid');
        return bad ? { el: bad, text: bad.id === 'farm-email' ? tr('farm.order.bar.email') : bad.id === 'farm-terms' ? tr('farm.order.bar.terms') : bad.validationMessage } : null;
    };
    // Maty (resources/js/site/maty_order.ts) reads what the order waits for; she never changes anything through this
    (window as unknown as { MP_ORDER_GUIDE?: unknown }).MP_ORDER_GUIDE = { status: (): string => state.status, priced: (): boolean => priced(), blocker: (): { el: HTMLElement | null; text: string } | null => payBlocker() };
    // what keeps the order from being paid, said under the pay button and in the bar at the bottom ('' = nothing);
    // `hinting` = the words came from a press of the button and follow the choices until nothing is missing
    let hinting = false;
    // the server's refusal of the last press (price changed, a free order for a guest, not signed in): render() redraws the
    // line under the button on every change, so a refusal said once would be wiped at once; it stays until the next press or edit
    let refused = '';
    // a sign-in link is on the page: a guest's free order needs an account, or a signed-out press got a 401
    let signinNeeded = false;
    const say = (text: string, hint = false): void => {
        hinting = hint && text !== '';
        [$('farm-pay-error'), $('farm-bar-error')].forEach((el) => {
            if (!el) return;
            el.textContent = text;
            el.hidden = text === '';
            el.classList.toggle('hidden', text === '');
            el.classList.toggle('text-red-700', hinting); el.classList.toggle('text-slate-600', !hinting);
        });
    };

    // the admin's "Farm U #3 · ACE 3": where a spool sits, small, after the kind; several spools of one colour with commas.
    // The customer's state carries no spool codes at all (docs/AL.md §20), so his tiles never show this line
    const codeTag = (codes: (string | null | undefined)[]): string => { const list = codes.filter(Boolean) as string[]; return list.length ? `<span class="text-[11px] text-slate-500" title="${esc(tr('farm.order.where_hint'))}">${esc(list.join(', '))}</span>` : ''; };
    /** The square of a tile: the spool's photo (zoomable when it has a title), its colour, or a dashed square for an empty position. */
    const swatchOf = (c: DotLook | null | undefined, photo: string | null | undefined, zoom = ''): string => (photo
        // a dual, a triple, a rainbow with a photo: the photo stays, its dot sits on the corner so the colours are said too (docs/AL.md §27)
        ? `${isPatterned(c) ? '<span class="relative shrink-0">' : ''}<img src="${esc(photo)}" alt=""${zoom ? ` data-zoom="${esc(photo)}" data-zoom-title="${esc(zoom)}"` : ''} class="h-10 w-10 shrink-0 ${zoom ? 'cursor-zoom-in ' : ''}rounded-lg object-cover">${isPatterned(c) ? `<span class="absolute -bottom-1 -right-1 h-4 w-4 rounded-full border border-white ring-1 ring-slate-300" ${dotAttrs(c, zoom, esc)}></span></span>` : ''}`
        : c?.hex ? `<span class="h-10 w-10 shrink-0 rounded-lg border border-slate-200" ${dotAttrs(c, zoom, esc)}></span>` : '<span class="h-10 w-10 shrink-0 rounded-lg border border-dashed border-slate-300 bg-slate-50"></span>');
    /**
     * One look for every choice of a colour on the page (docs/AL.md §20): the main colour, a change of a plate with a text, a
     * part. A frame with the swatch, the name, the kind, for a part its position, greyed with the reason when it cannot be
     * chosen, the admin's code; `foot` sits under the button inside the frame (the kind switch of a main colour).
     */
    const tile = (t: Tile): string => `<div class="flex flex-col rounded-xl border bg-white text-sm ${t.on ? 'border-action ring-2 ring-action' : 'border-slate-300'}${t.reason ? ' opacity-60' : ''}" data-tile>
            <button type="button" role="radio" aria-checked="${t.on}" ${t.attrs}${t.reason ? ` disabled title="${esc(t.reason)}"` : ''} class="flex min-w-0 flex-1 items-center gap-2 rounded-xl p-2 text-left">
                ${swatchOf({ hex: t.hex, ...look(t.look) }, t.photo, `${t.name}${t.kind ? ` · ${t.kind}` : ''}`)}<span class="min-w-0 [overflow-wrap:anywhere]">
                    <span class="font-semibold">${esc(t.name).replace(/\//g, '/<wbr>')}</span>${t.badge ? ` <span class="rounded-full bg-action-soft px-1.5 text-[10px] font-semibold text-action-dark">${esc(t.badge)}</span>` : ''}${t.kind ? `<br><span class="text-xs text-slate-500">${esc(t.kind)}</span>` : ''}${t.where ? `<br><span class="text-[11px] text-slate-500">${esc(t.where)}</span>` : ''}${(t.code ?? []).length ? `<br>${codeTag(t.code ?? [])}` : ''}${t.reason ? `<br><span class="text-[11px] text-amber-700">${esc(t.reason)}</span>` : ''}${t.mark ? `<br><span class="text-[10px] font-semibold ${t.mark.now ? 'text-emerald-700' : 'text-slate-500'}">${esc(t.mark.text)}</span>` : ''}
                </span>
            </button>${t.foot ?? ''}
        </div>`;
    // next to a part's or a change's name: the colour the design was made in, so "Colour 2" is seen (Stella, 20 Nov 2026)
    const designTag = (hex: string | null | undefined): string => (hex ? ` <span class="inline-flex items-center gap-1 font-normal text-slate-500"><span class="h-3.5 w-3.5 rounded-full border border-slate-300" style="background:${esc(hex)}"></span>${esc(tr('farm.order.design_color'))}</span>` : '');
    // the colours of one tile: the same name and finish in several kinds of plastic (the server's key, docs/AL.md §20)
    const groupOf = (c: Color): string => c.group ?? String(c.slot);
    const circleKeys = (e: KeyboardEvent): void => {
        const by = ['ArrowRight', 'ArrowDown'].includes(e.key) ? 1 : ['ArrowLeft', 'ArrowUp'].includes(e.key) ? -1 : 0;
        const at = (e.target as HTMLElement | null)?.closest<HTMLButtonElement>('button[data-circle]');
        if (!by || !at) return;
        const all = [...(at.parentElement?.querySelectorAll<HTMLButtonElement>('button[data-circle]:not(:disabled)') ?? [])];
        if (all.length < 2) return;
        e.preventDefault();
        all[(all.indexOf(at) + by + all.length) % all.length].focus();
    };
    const renderColors = (): void => {
        const box = $('farm-colors')!;
        const kindsBox = $('farm-kinds');
        if (!state.colors.length) { box.innerHTML = `<p class="col-span-full text-sm text-slate-600">${esc(tr('farm.order.no_colors'))}</p>`; if (kindsBox) kindsBox.innerHTML = ''; picked = null; return; }
        if (picked === null || !state.colors.some((c) => c.slot === picked && c.enough)) picked = (state.colors.find((c) => c.enough && c.sliced) ?? state.colors.find((c) => c.enough))?.slot ?? null;
        // the kinds loaded right now, the most colours first; the list opens on ALL colours and the kinds only narrow it
        // (Roman, 17 Oct 2026: the customer picks a colour first, the kind of plastic is a filter)
        const count: Record<string, number> = {};
        state.colors.forEach((c) => { const k = c.kind ?? ''; count[k] = (count[k] ?? 0) + 1; });
        // a kind's patterned groups (two-colour, three-colour, rainbow; docs/AL.md §27) stand right after it, in that order
        const familyOf: Record<string, string> = {}; const rank: Record<string, number> = {};
        state.colors.forEach((c) => { const k = c.kind ?? ''; familyOf[k] = c.family ?? k; rank[k] = c.family ? 1 + ['dual', 'triple', 'rainbow'].indexOf(c.pattern ?? '') : 0; });
        const inFamily: Record<string, number> = {};
        Object.keys(count).forEach((k) => { inFamily[familyOf[k]] = (inFamily[familyOf[k]] ?? 0) + count[k]; });
        const kinds = Object.keys(count).sort((a, b) => inFamily[familyOf[b]] - inFamily[familyOf[a]] || familyOf[a].localeCompare(familyOf[b]) || rank[a] - rank[b] || a.localeCompare(b));
        if (kindShown === null || (kindShown !== '*' && !kinds.includes(kindShown))) kindShown = '*';
        const groups = new Set(state.colors.map(groupOf));
        if (kindsBox) {
            const chip = (value: string, label: string): string => `<button type="button" role="radio" aria-checked="${kindShown === value}" data-kind="${esc(value)}" class="seg min-h-0 px-3 py-1.5 text-sm ${kindShown === value ? 'seg-on' : ''}">${esc(label)}</button>`;
            kindsBox.innerHTML = kinds.length > 1
                ? chip('*', tr('farm.order.kind_all', { n: groups.size })) + kinds.map((k) => chip(k, `${k} (${count[k]})`)).join('')
                : `<span class="rounded-full bg-slate-100 px-3 py-1.5 text-sm font-semibold">${esc(kinds[0] || '')}</span>`;
            kindsBox.querySelectorAll<HTMLButtonElement>('button[data-kind]').forEach((b) => b.addEventListener('click', () => {
                kindShown = b.dataset.kind ?? '*';
                // another kind: the chosen colour stays when it comes in that kind too; else the kind's first colour (the
                // machine the order was computed for first) takes its place
                const cur = state.colors.find((x) => x.slot === picked);
                if (kindShown !== '*' && cur?.kind !== kindShown) {
                    const own = state.colors.filter((x) => x.kind === kindShown && x.enough);
                    picked = ((cur ? own.find((x) => groupOf(x) === groupOf(cur)) : undefined) ?? own.find((x) => x.sliced) ?? own[0])?.slot ?? picked;
                }
                render();
            }));
        }
        // one tile per colour, not per colour and kind (docs/AL.md §20): the kinds a colour comes in as a switch inside the
        // tile, open on the kind the order was made with (the calculator's choice), else the first with enough filament;
        // a colour short of filament in every kind goes to the end, greyed, with the reason. `picked` stays the slot
        const shown = state.colors.filter((c) => kindShown === '*' || c.kind === kindShown || c.slot === picked);
        const tiles: Color[][] = [];
        shown.forEach((c) => { const g = tiles.find((t) => groupOf(t[0]) === groupOf(c)); if (g) g.push(c); else tiles.push([c]); });
        tiles.sort((a, b) => Number(!a.some((c) => c.enough)) - Number(!b.some((c) => c.enough)));
        const activeOf = (entries: Color[]): Color => entries.find((c) => c.slot === picked) ?? entries.find((c) => c.enough && c.kind === state.material_kind) ?? entries.find((c) => c.enough) ?? entries[0];
        // the customer: circles, the same ones a design of more colours picks from (docs/AN.md §29) – one row, the chosen
        // colour's name and kind in words above it, every circle named under it and for a screen reader, the ones short of
        // filament greyed at the end with the reason; the kinds a colour comes in as a switch under the row. The admin keeps
        // the tiles with the places of the spools (below)
        const held = box.contains(document.activeElement);
        if (!state.admin) {
            const on = tiles.find((entries) => entries.some((c) => c.slot === picked));
            const cur = on ? activeOf(on) : undefined;
            const circles = tiles.map((entries) => {
                const a = activeOf(entries);
                const why = entries.some((c) => c.enough) ? null : tr('farm.order.low_filament');
                const full = dotLabel(a.name, entries.length > 1 ? '' : (a.kind ?? ''));
                return `<button type="button" role="radio" aria-checked="${a.slot === picked}" data-slot="${a.slot}" data-circle title="${esc(why ? `${full} – ${why}` : full)}" aria-label="${esc(why ? `${full} – ${why}` : full)}"${why ? ' disabled' : ''} class="group flex w-14 flex-col items-center gap-1 rounded-lg text-center disabled:opacity-40">
                    <span class="flex h-11 w-11 items-center justify-center rounded-full ${a.slot === picked ? 'ring-2 ring-action ring-offset-2' : ''}"><span class="h-9 w-9 shrink-0 rounded-full border border-slate-300" ${dotAttrs({ hex: a.hex, ...look(a) }, '', esc)}></span></span>
                    <span class="w-full text-[11px] leading-tight [overflow-wrap:anywhere] ${a.slot === picked ? 'font-semibold text-slate-900' : 'text-slate-600'}" aria-hidden="true">${esc(a.name).replace(/\//g, '/<wbr>')}</span></button>`;
            }).join('');
            const kindsOfIt = on && on.length > 1 ? `<div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-slate-600"><span>${esc(tr('farm.order.kind_switch'))}:</span>${on.map((e) => `<button type="button" aria-pressed="${e.slot === picked}" data-slot="${e.slot}"${e.enough ? '' : ` disabled title="${esc(tr('farm.order.low_filament'))}"`} class="rounded-md border px-2 py-1 text-xs leading-4 disabled:opacity-50 ${e.slot === picked ? 'border-action bg-action-soft font-semibold text-action-dark' : 'border-slate-200 text-slate-600'}">${esc(e.kind ?? '')}</button>`).join('')}</div>` : '';
            const said = cur ? `${cur.photo ? `<img src="${esc(cur.photo)}" alt="" data-zoom="${esc(cur.photo)}" data-zoom-title="${esc(dotLabel(cur.name, cur.kind ?? ''))}" class="h-7 w-7 shrink-0 cursor-zoom-in rounded-md object-cover">` : ''}<span class="font-semibold">${esc(cur.name)}</span>${cur.kind ? `<span class="text-slate-500">· ${esc(cur.kind)}</span>` : ''}` : '';
            box.innerHTML = `<div class="col-span-full rounded-xl border border-slate-200 p-2" data-circles>
                    <div class="flex min-h-7 flex-wrap items-center gap-x-1.5 text-sm text-slate-700" aria-live="polite">${said}</div>
                    <div class="mt-2 flex flex-wrap gap-x-1 gap-y-2">${circles}</div>${kindsOfIt}
                </div>`;
            // the arrows walk the circles as in any group of radios (Tab reaches the group, the arrows move in it)
            box.addEventListener('keydown', circleKeys);
        } else box.innerHTML = tiles.map((entries) => {
            const active = entries.find((c) => c.slot === picked) ?? entries.find((c) => c.enough && c.kind === state.material_kind) ?? entries.find((c) => c.enough) ?? entries[0];
            const many = entries.length > 1;
            const foot = many ? `<span class="flex flex-wrap gap-1 px-2 pb-2" aria-label="${esc(tr('farm.order.kind_switch'))}">${entries.map((e) => `<button type="button" aria-pressed="${e.slot === active.slot}" data-slot="${e.slot}"${e.enough ? '' : ` disabled title="${esc(tr('farm.order.low_filament'))}"`} class="rounded-md border px-1.5 py-0.5 text-[11px] leading-4 disabled:opacity-50 ${e.slot === active.slot ? 'border-action bg-action-soft font-semibold text-action-dark' : 'border-slate-200 text-slate-600'}">${esc(e.kind ?? '')}</button>`).join('')}</span>` : '';
            const enough = entries.some((c) => c.enough);
            return tile({ on: active.slot === picked, name: active.name, kind: many ? '' : (active.kind ?? ''), hex: active.hex, look: active, photo: active.photo, code: active.codes ?? [],
                reason: enough ? null : tr('farm.order.low_filament'),
                // the small mark of the start: the machine is free, or the order waits its turn (the sentence under the list says it for the chosen one)
                mark: enough ? { text: tr(active.starts_now ? 'farm.order.tile_now' : 'farm.order.tile_queue'), now: active.starts_now } : null,
                attrs: `data-slot="${active.slot}"`, foot });
        }).join('');
        // the tile and the kinds inside it both name a slot: the colour in that kind is picked, nothing else changes
        box.querySelectorAll<HTMLButtonElement>('button[data-slot]').forEach((b) => b.addEventListener('click', () => { picked = Number(b.dataset.slot); step('o_color'); clashNote = ''; machineSwitched = true; render(); }));
        // the list was drawn again under the keyboard: the focus stays on the chosen colour
        if (held && !state.admin) box.querySelector<HTMLButtonElement>('button[data-circle][aria-checked="true"]')?.focus({ preventScroll: true });
        const c = state.colors.find((x) => x.slot === picked);
        // the farm is paused (FarmState): the server's sentence with the day instead of "starts now" / "goes to the queue"
        $('farm-start-note')!.textContent = state.pause ?? (c ? tr(delivery === 'individual' ? 'farm.order.individual_start' : c.starts_now ? 'farm.order.starts_now' : 'farm.order.goes_to_queue') : '');
        viewer.setColor(c?.hex ?? null, c?.finish ?? null);   // the spool's finish: silk shines, matte does not
        const colorTitle = $('farm-color-title');
        if (colorTitle) colorTitle.textContent = `${colorTitle.dataset.plain ?? ''}${state.first_label ? `: ${state.first_label}` : ''}`;
        renderSecond(c);
    };

    /**
     * The second choice under the main colour (docs/AL.md §19, §20): the parts of a design printed by parts, or the changes of
     * a plate with a text (a picture in colours one on another). Both come from one machine that holds the first colour: a
     * card per such machine (by parts always, for the changes once there is a choice), its spool positions as the operator
     * sees them and a count of the colours; below it only that machine's spools, so what is sent (resolved) is always one
     * machine's slots. The customer picks colours and, when it matters, the machine; the farm would pick it otherwise.
     */
    const secondHintPlain = $('farm-second')?.querySelector<HTMLElement>('p')?.textContent ?? '';
    const renderSecond = (c: Color | undefined): void => {
        const box = $('farm-second');
        const heading0 = box?.querySelector<HTMLElement>('div');
        const hint0 = box?.querySelector<HTMLElement>('p');
        const list0 = $('farm-second-colors');
        const cards = $('farm-machines');
        const colorTitle = $('farm-color-title');
        const byParts = !!state.by_parts && (state.parts ?? []).length > 0;
        const wanted = byParts ? [] : (state.changes ?? []);
        // the customer's view of more colours: sets and dots (below); off until it is drawn
        const setsOn = (on: boolean): void => { show($('farm-sets-box'), on); show($('farm-main-pick'), !on); };
        setsOn(false);
        if (!byParts && !wanted.length) { machine = null; show(box, false); paintTones(); return; }
        // by parts the first part (the plate, the body) is the colour chosen above: it has no row of its own below, the list above is named after it
        const parts = byParts ? (state.parts ?? []).slice(1) : [];
        const first = byParts ? (state.parts ?? [])[0] : undefined;
        if (first) { partColours[first.part] = null; if (colorTitle) colorTitle.textContent = `${colorTitle.dataset.plain ?? ''}: ${first.label}`; }
        const machines = c?.machines ?? [];
        parts.forEach((p) => { if (partColours[p.part] === c?.color_id) partColours[p.part] = null; });
        const far = (a: string, b: string): number => { const x = rgbOf(a); const y = rgbOf(b); return Math.hypot(x[0] - y[0], x[1] - y[1], x[2] - y[2]); };
        // a dual or a triple carries its first colour as `hex` (docs/AL.md §27): where a plain spool is as near, the plain one is taken
        const farOf = (a: DotLook & { hex: string }, hex: string): number => far(a.hex, hex) + (isPatterned(a) ? 1e-3 : 0);
        const nearestOn = (m: Machine, hex: string | null | undefined): Spool | null => (hex ? [...m.colors].sort((a, b) => farOf(a, hex) - farOf(b, hex))[0] ?? null : null);
        // which machine: the card chosen; before that the machine of the spools the order holds; before that the one where
        // the design meets most of its colours (a spool near the design's colour counts), then the one nearer in all of them
        const designHexes = byParts ? parts.map((p) => p.hex).filter((h): h is string => !!h) : wanted.map((w) => w.hex);
        const stored = (byParts ? (state.parts ?? []).map((p) => p.slot_id) : wanted.map((w) => w.slot_id)).filter((id): id is number => id !== null && id !== undefined);
        const score = (m: Machine): [number, number] => {
            let hits = 0; let dist = 0;
            designHexes.forEach((h) => { const near = nearestOn(m, h); const d = Math.min(near ? far(near.hex, h) : 9, c ? far(c.hex, h) : 9); dist += d; if (d <= 0.3) hits++; });
            return [hits, -dist];
        };
        const best = [...machines].sort((a, b) => { const sa = score(a); const sb = score(b); return sb[0] - sa[0] || sb[1] - sa[1]; })[0] ?? null;
        // The customer picks colours, the page the machine (Stella, 20 Nov 2026: "I pick the first colour and the other
        // offers change"). Every colour that goes with the first one on SOME machine is offered; the machine is the one
        // holding all the colours chosen so far, the present one while it does. A colour that cannot join the others says
        // so on its tile; taking it moves the print to its machine and the colours missing there go to the nearest ones,
        // which the note under the list names. The admin keeps the cards of the machines and their positions.
        const free = !state.admin;
        const has = (m: Machine, k: number): boolean => k === c?.color_id || m.colors.some((o) => o.color_id === k);
        const slotOn = (m: Machine, k: number): number | null => (k === c?.color_id ? m.main : m.colors.find((o) => o.color_id === k)?.slot ?? null);
        const colourOfSlot = (slot: number | null): number | null => {
            if (slot === null) return null;
            for (const x of [...(c ? [c] : []), ...state.colors]) {
                if (x.slot === slot) return x.color_id ?? null;
                for (const m of x.machines ?? []) {
                    if (m.main === slot) return x.color_id ?? null;
                    const o = m.colors.find((y) => y.slot === slot);
                    if (o) return o.color_id;
                }
            }
            return null;
        };
        // every colour that some machine holds together with the first one, once
        const partners: Spool[] = [];
        machines.forEach((m) => m.colors.forEach((o) => { if (!partners.some((x) => x.color_id === o.color_id)) partners.push(o); }));
        const nameOf = (k: number): string => (k === c?.color_id ? c.name : partners.find((o) => o.color_id === k)?.name ?? '');
        const changeIds = byParts ? [] : wanted.map((_, i) => colourOfSlot(changes[i] ?? null));
        const pickedIds = (): number[] => (byParts ? parts.map((p) => partColours[p.part] ?? null) : changeIds).filter((k): k is number => k !== null && k !== c?.color_id);
        const fitsOn = (m: Machine, ids: number[]): boolean => ids.every((k) => has(m, k)) && new Set(ids).size + 1 <= (m.limit ?? state.max_colors ?? 4);
        const before = machine;
        // the machine for colour k next to the others: the one that keeps most of them, the present machine among equals
        const aim = (k: number, others: number[]): { m: Machine; lost: number[] } | null => {
            const cands = machines.filter((m) => has(m, k));
            if (!cands.length) return null;
            const kept = (m: Machine): number => others.filter((o) => has(m, o)).length;
            const m = [...cands].sort((a, b) => kept(b) - kept(a) || Number(b.main === before?.main) - Number(a.main === before?.main) || score(b)[0] - score(a)[0] || score(b)[1] - score(a)[1])[0];
            let lost = others.filter((o) => !has(m, o));
            // every colour is there but the machine takes fewer: the last ones give way
            const room = (m.limit ?? state.max_colors ?? 4) - 1 - (k === c?.color_id ? 0 : 1);
            const stay = [...new Set(others.filter((o) => has(m, o)))];
            if (stay.length > room) lost = [...lost, ...stay.slice(Math.max(0, room))];
            return { m, lost };
        };
        const holding = pickedIds().length ? machines.filter((m) => fitsOn(m, pickedIds())) : [];
        machine = machines.find((m) => m.main === machineByHand)
            ?? holding.find((m) => m.main === before?.main) ?? [...holding].sort((a, b) => score(b)[0] - score(a)[0] || score(b)[1] - score(a)[1])[0]
            ?? machines.find((m) => stored.length > 0 && (m.positions ?? []).some((x) => stored.includes(x.slot)))
            ?? best;
        const limit = machine?.limit ?? state.max_colors ?? 4;
        const offer = machine?.colors ?? [];
        const any = machines.some((m) => m.colors.length > 0);
        show(box, any);
        // the spools of the changes on this machine: the first colour's own slot here counts (a print may go back to it)
        const pool: Second[] = machine && c ? [{ slot: machine.main, name: c.name, kind: c.kind ?? '', hex: c.hex, ...look(c), finish: c.finish, photo: c.photo, code: machine.code ?? c.code ?? null }, ...machine.colors] : [];
        const lostChanges: number[] = [];
        if (!byParts) {
            // the same colours on the machine chosen now (its own slots); a colour it does not hold is picked again below
            if (machine) changes = wanted.map((w, i) => { const k = changeIds[i]; const slot = k === null ? null : slotOn(machine as Machine, k); if (k !== null && slot === null) lostChanges.push(i); return i === 0 && slot === machine?.main ? null : slot; });
            changes = wanted.map((w, i) => (changes[i] !== null && changes[i] !== undefined && pool.some((o) => o.slot === changes[i]) ? changes[i] : null));
            // nothing chosen yet (a fresh order, another machine): the spool nearest to the colour the design was made in
            wanted.forEach((w, i) => {
                if (changes[i] !== null || byHand.has(i) || !pool.length) return;
                const cand = i === 0 ? pool.filter((o) => o.slot !== machine?.main) : pool;
                changes[i] = [...cand].sort((a, b) => farOf(a, w.hex) - farOf(b, w.hex))[0]?.slot ?? null;
            });
        }
        // the colours chosen so far, the first one among them: what the card counts against the machine's positions
        const chosen = (): Set<number> => new Set<number>([c?.color_id ?? -1, ...(byParts
            ? parts.map((p) => partColours[p.part]).filter((x): x is number => x !== null)
            : changes.map((s) => (s === null ? null : s === machine?.main ? (c?.color_id ?? null) : (offer.find((o) => o.slot === s)?.color_id ?? null))).filter((x): x is number => x !== null))]);
        // the machine cards: name, how many colours it takes, the colours chosen so far, its positions in the operator's
        // order (an empty one dashed, the first colour's ringed); stacked on a phone, two abreast from sm. By parts always
        // (the count lives there); for the changes only when more than one machine holds the first colour
        const withCards = any && !free && (byParts || machines.length > 1);
        if (cards) {
            show(cards, withCards);
            cards.classList.toggle('grid', withCards);
            const card = (m: Machine): string => {
                const on = machine?.main === m.main;
                const pos = (m.positions ?? []).map((x) => `<span class="flex w-12 flex-col items-center gap-0.5" title="${esc([x.label, x.name ?? tr('farm.order.pos_reason.empty'), x.kind ?? ''].filter(Boolean).join(' · '))}">
                        <span class="h-6 w-6 rounded-md border ${x.color_id === null ? 'border-dashed border-slate-300 bg-slate-50' : 'border-slate-200'} ${x.main ? 'ring-2 ring-action ring-offset-1' : ''}" ${x.hex ? dotAttrs(x, '', esc) : 'style=""'}></span>
                        <span class="w-12 truncate text-center text-[10px] leading-tight text-slate-500">${esc(x.label)}</span></span>`).join('');
                const n = m.limit ?? (m.positions ?? []).length;
                return `<button type="button" role="radio" aria-checked="${on}" data-machine="${m.main}" class="rounded-xl border bg-white p-2 text-left text-sm ${on ? 'border-action ring-2 ring-action' : 'border-slate-300'}">
                    <span class="flex items-baseline justify-between gap-2"><span class="font-semibold">${esc(m.name)}</span>${m.printer_code ? codeTag([m.printer_code]) : ''}</span>
                    <span class="block text-xs text-slate-500">${esc(tr('farm.order.positions_n', { n }))}${on ? ` · <span class="font-semibold text-slate-700">${esc(tr('farm.order.colors_count', { n: chosen().size, max: n, of: czOf(n) }))}</span>` : ''}${best && best.main === m.main && machines.length > 1 ? ` · ${esc(tr('farm.order.machine_best'))}` : ''}</span>
                    <span class="mt-1.5 flex flex-wrap gap-1">${pos}</span>
                </button>`;
            };
            cards.innerHTML = withCards ? machines.map(card).join('') : '';
            cards.querySelectorAll<HTMLButtonElement>('button[data-machine]').forEach((b) => b.addEventListener('click', () => { machineByHand = Number(b.dataset.machine); machineSwitched = true; render(); }));
        }
        /*
         * The customer's view (Roman, 20 Nov 2026: "free colours are chaos, you never know the combination; offer the
         * combinations"): what one machine holds together is a SET, shown as a square of dots with no machine named. The
         * customer picks a set, then gives every layer or part a colour of that set by a tap on a dot; inside a set nothing
         * ever changes by itself, the order of the colours is theirs. Another set moves each row to its nearest colour
         * there. What is sent stays one machine's slots (resolved()). The admin keeps the machines and their positions.
         */
        if (free && c && c.color_id !== undefined && machine && any) {
            const mainId = c.color_id;
            interface Member { id: number; name: string; kind: string; hex: string; pattern?: string | null; hexes?: string[] | null; photo: string | null; shortFor: string[] }
            interface ColourSet { key: string; printers: string[]; members: Member[] }
            const keyOf = (m: Machine): string => m.key ?? String(m.main);
            const sets: ColourSet[] = [];
            state.colors.forEach((x) => (x.machines ?? []).forEach((m) => {
                if (x.color_id === undefined || !m.colors.length) return;
                const members: Member[] = [{ id: x.color_id, name: x.name, kind: x.kind ?? '', hex: x.hex, ...look(x), photo: x.photo, shortFor: [] }, ...m.colors.map((o) => ({ id: o.color_id, name: o.name, kind: o.kind ?? '', hex: o.hex, ...look(o), photo: o.photo, shortFor: o.short_for ?? [] }))]
                    .filter((a, i, all) => all.findIndex((b) => b.id === a.id) === i).sort((a, b) => a.id - b.id);
                const key = members.map((a) => a.id).join(',');
                const known = sets.find((t) => t.key === key);
                if (!known) sets.push({ key, printers: [keyOf(m)], members });
                else if (!known.printers.includes(keyOf(m))) known.printers.push(keyOf(m));
            }));
            // the colour that can open the print on a machine: its entry of the list above, with enough filament there
            const entryOn = (id: number, printer: string): { entry: Color; m: Machine } | null => {
                const entry = state.colors.find((x) => x.color_id === id && x.enough && (x.machines ?? []).some((m) => keyOf(m) === printer));
                const m = entry?.machines?.find((mm) => keyOf(mm) === printer);
                return entry && m ? { entry, m } : null;
            };
            const here = keyOf(machine);
            const hereKey = [mainId, ...machine.colors.map((o) => o.color_id)].filter((a, i, all) => all.indexOf(a) === i).sort((a, b) => a - b).join(',');
            const current = sets.find((t) => t.key === hereKey) ?? sets.find((t) => t.printers.includes(here)) ?? null;
            // the rows: the first colour, then the parts or the layers, each with the colour it has now
            const rows: { label: string; hex: string | null; id: number; part: string | null }[] = [];
            if (byParts) parts.forEach((p) => rows.push({ label: p.label, hex: p.hex, id: partColours[p.part] ?? mainId, part: p.part }));
            else { let prev = mainId; wanted.forEach((w, i) => { const id = changes[i] === null || changes[i] === undefined ? prev : colourOfSlot(changes[i]) ?? prev; rows.push({ label: w.label ?? (wanted.length === 1 ? tr('farm.order.second_color') : tr('farm.order.change_title', { n: i + 2, z: w.z.toFixed(1) })), hex: w.hex, id, part: null }); prev = id; }); }
            // a spool with too little filament for a part (Roman, 29 Nov 2026): never picked for that part by the page, greyed in its row
            const fits = (a: Member, r: { part: string | null }): boolean => !r.part || !a.shortFor.includes(r.part);
            const fitting = (list: Member[], r: { part: string | null }): Member[] => { const ok = list.filter((a) => fits(a, r)); return ok.length ? ok : list; };
            // a wish (the machine, the first colour, the rows' colours) written into what the page sends
            const apply = (printer: string, main: number, ids: number[]): void => {
                const on = entryOn(main, printer);
                if (!on) return;
                picked = on.entry.slot;
                machineByHand = on.m.main;
                clashNote = '';
                const slotIn = (k: number): number | null => (k === main ? on.m.main : on.m.colors.find((o) => o.color_id === k)?.slot ?? null);
                if (byParts) {
                    parts.forEach((p, i) => { const k = ids[i] === main || slotIn(ids[i]) === null ? null : ids[i]; partColours[p.part] = k; partAuto.delete(p.part); if (k === null) partByHand.add(p.part); else partByHand.delete(p.part); });
                } else {
                    let prev = main;
                    changes = ids.map((k) => { const slot = k === prev ? null : slotIn(k); if (slot !== null || k === prev) prev = k; return slot; });
                    byHand.clear();
                    changes.forEach((slot, i) => { if (slot === null) byHand.add(i); });
                }
                render();
            };
            const nearestIn = (members: Member[], hex: string | null | undefined, fallback: number): number => (hex ? [...members].sort((a, b) => farOf(a, hex) - farOf(b, hex))[0]?.id ?? fallback : fallback);
            // the sets, the one nearest to the design's colours first; the chosen one is marked
            const wantHexes = [byParts ? first?.hex ?? null : null, ...rows.map((r) => r.hex)].filter((h): h is string => !!h);
            const gap = (t: ColourSet): number => wantHexes.reduce((sum, h) => sum + Math.min(...t.members.map((a) => far(a.hex, h))), 0);
            const ordered = [...sets].sort((a, b) => gap(a) - gap(b) || b.members.length - a.members.length);
            /*
             * The first arrival (Roman, 21 Nov 2026): a fresh order opens on the set of colours NEAREST to the design's, and every
             * layer or part gets the nearest colour of that set. Once: whatever the customer does later is theirs, nothing is
             * moved by itself inside a set. An order that holds colours already (stored, or chosen by hand) is left as it is.
             */
            if (!setPreset && ordered.length) {
                setPreset = true;
                const target = ordered[0];
                if (state.slot == null && stored.length === 0 && !byHand.size && !partByHand.size && machineByHand === null && target !== current) {
                    const printer = target.printers.includes(here) ? here : target.printers[0];
                    const openers = target.members.filter((a) => entryOn(a.id, printer));
                    const plateHex = (byParts ? first?.hex : state.first_hex) ?? c.hex;
                    if (openers.length) {
                        const preset = presetColours(openers, target.members, plateHex, rows.map((r) => r.hex), byParts);
                        const ids = preset.ids.map((id, i) => { const m = target.members.find((a) => a.id === id); return m && !fits(m, rows[i]) ? nearestIn(fitting(target.members, rows[i]), rows[i].hex, id) : id; });
                        apply(printer, preset.main, ids);
                        return;
                    }
                }
            }
            const dot = (a: Member, size: string): string => `<span class="${size} shrink-0 rounded-full border border-slate-300" ${dotAttrs(a, dotLabel(a.name, a.kind), esc)}></span>`;
            const setsBox = $('farm-sets');
            if (setsBox) {
                setsBox.innerHTML = ordered.map((t) => {
                    const on = t === current;
                    // one kind for the whole set: said once after the colours; kinds that differ go with their colour ("černá – PLA+,
                    // bílá – PLA"): a list of kinds after the colours did not say which colour was which (Roman, 24 Nov 2026)
                    const kindsOf = [...new Set(t.members.map((a) => a.kind).filter(Boolean))];
                    const names = kindsOf.length > 1 ? t.members.map((a) => (a.kind ? `${a.name} – ${a.kind}` : a.name)).join(', ') : t.members.map((a) => a.name).join(', ');
                    const kinds = kindsOf.length === 1 ? kindsOf[0] : '';
                    return `<button type="button" role="radio" aria-checked="${on}" data-set="${esc(t.key)}" class="flex flex-col gap-2 rounded-xl border bg-white p-3 text-left ${on ? 'border-action ring-2 ring-action' : 'border-slate-300'}">
                        <span class="flex flex-wrap gap-1.5">${t.members.map((a) => dot(a, 'h-7 w-7')).join('')}</span>
                        <span class="text-xs text-slate-600">${esc(names)}${kinds ? ` · ${esc(kinds)}` : ''}</span></button>`;
                }).join('');
                setsBox.querySelectorAll<HTMLButtonElement>('button[data-set]').forEach((b) => b.addEventListener('click', () => {
                    const t = sets.find((x) => x.key === b.dataset.set);
                    if (!t || t === current) return;
                    const printer = t.printers.includes(here) ? here : t.printers[0];
                    // the first colour stays when this set can open the print with it, else the nearest one that can
                    const openers = t.members.filter((a) => entryOn(a.id, printer));
                    if (!openers.length) return;
                    const main = openers.some((a) => a.id === mainId) ? mainId : nearestIn(openers, (byParts ? first?.hex : null) ?? c.hex, openers[0].id);
                    // a row keeps its colour when the set has it; else the nearest one there to the colour it has now, another
                    // one for each colour while the set has colours left (rows that shared a colour go on sharing)
                    const hexNow = (id: number): string => (id === mainId ? c.hex : partners.find((o) => o.color_id === id)?.hex ?? c.hex);
                    const moved = new Map<number, number>();
                    const taken = new Set<number>([main, ...rows.map((r) => r.id).filter((id) => t.members.some((a) => a.id === id))]);
                    rows.forEach((r) => {
                        if (t.members.some((a) => a.id === r.id) || moved.has(r.id)) return;
                        const left = t.members.filter((a) => !taken.has(a.id));
                        const to = r.id === mainId ? main : nearestIn(fitting(left.length ? left : t.members, r), hexNow(r.id), main);
                        moved.set(r.id, to); taken.add(to);
                    });
                    apply(printer, main, rows.map((r) => moved.get(r.id) ?? r.id));
                    // the rows of this set's colours come next (Roman, 29 Nov 2026: on a phone they were 14 sets further down
                    // and it looked as if the colours could not be changed one by one)
                    requestAnimationFrame(() => requestAnimationFrame(toRows));
                }));
            }
            // the rows of dots: one tap gives the row a colour of the set; the machine's number of colours is the only limit
            const members = current?.members ?? [];
            const row = (label: string, hex: string | null, id: number, attr: string, off: (a: Member) => string | null): string => {
                // the colour AND its material, written out: two blacks of one set (PLA+ and PLA Silk) look alike as dots, and a title
                // shows only on hover (Roman, 8 Dec 2026)
                const chosenOne = members.find((a) => a.id === id);
                return `<div class="col-span-full rounded-xl border border-slate-200 p-2">
                    <div class="flex flex-wrap items-center gap-x-1.5 text-sm text-slate-700"><span class="font-semibold">${esc(label)}:</span> <span>${esc(chosenOne?.name ?? '')}</span>${chosenOne?.kind ? `<span class="text-slate-500">${esc(chosenOne.kind)}</span>` : ''}${designTag(hex)}</div>
                    <div class="mt-2 flex flex-wrap gap-x-1 gap-y-2" role="radiogroup" aria-label="${esc(label)}">${members.map((a) => { const why = a.id === id ? null : off(a); return `<button type="button" role="radio" aria-checked="${a.id === id}" ${attr} data-colour="${a.id}" title="${esc(why ?? `${a.name}${a.kind ? ` · ${a.kind}` : ''}`)}" aria-label="${esc(`${a.name}${a.kind ? ` ${a.kind}` : ''}`)}"${why ? ' disabled' : ''} class="flex w-[4.5rem] flex-col items-center gap-1 rounded-lg p-1 text-center disabled:opacity-30"><span class="flex h-11 w-11 items-center justify-center rounded-full ${a.id === id ? 'ring-2 ring-action ring-offset-2' : ''}">${dot(a, 'h-9 w-9')}</span><span class="w-full break-words text-[11px] leading-tight text-slate-700">${esc(a.name)}${a.kind ? `<span class="block text-slate-500">${esc(a.kind)}</span>` : ''}</span></button>`; }).join('')}</div>
                </div>`;
            };
            const overLimit = (main: number, ids: number[]): string | null => (new Set<number>([main, ...ids]).size > limit ? tr('farm.order.pos_reason.limit') : null);
            if (heading0) heading0.textContent = tr('farm.order.sets.rows');
            if (hint0) hint0.textContent = tr('farm.order.sets.rows_hint') + (state.one_plate_required ? ` ${tr(state.painted_colors ? 'farm.order.painted_plate' : 'farm.order.one_plate_required')}` : '');
            show($('farm-machine-note'), false);
            const clashBox = $('farm-clash-toast'); if (clashBox) show(clashBox, false);
            if (list0) {
                list0.innerHTML = row(first?.label ?? state.first_label ?? tr('farm.order.part_main'), byParts ? first?.hex ?? null : null, mainId, 'data-row="main"', (a) => (entryOn(a.id, here) ? overLimit(a.id, rows.map((r) => r.id)) : tr('farm.order.low_filament')))
                    + rows.map((r, i) => row(r.label, r.hex, r.id, `data-row="${i}"`, (a) => (fits(a, r) ? overLimit(mainId, rows.map((q, j) => (j === i ? a.id : q.id))) : tr('farm.order.pos_reason.low')))).join('');
                list0.querySelectorAll<HTMLButtonElement>('button[data-row]').forEach((b) => b.addEventListener('click', () => {
                    const k = Number(b.dataset.colour);
                    if (b.dataset.row === 'main') apply(here, k, rows.map((r) => r.id));
                    else apply(here, mainId, rows.map((r, i) => (String(i) === b.dataset.row ? k : r.id)));
                }));
            }
            setsOn(true);
            machineSwitched = false;
            paintTones();
            return;
        }
        if (byParts) {
            // a part keeps its colour when this machine holds it; else (nothing chosen yet, or the machine changed) the spool nearest
            // to the design's colour, within the machine's number of colours, and it is shown as preselected
            if (!partAutoKnown && machine) {
                parts.forEach((p) => { const cur = partColours[p.part] ?? null; if (cur !== null && nearestOn(machine as Machine, p.hex)?.color_id === cur) partAuto.add(p.part); });
                partAutoKnown = true;
            }
            const repicked: string[] = [];
            const fellBack: string[] = [];
            parts.forEach((p) => {
                const cur = partColours[p.part] ?? null;
                if (cur !== null && offer.some((o) => o.color_id === cur)) return;
                const had = cur !== null || repickedByClash.has(p.part);
                partColours[p.part] = null;
                const near = !partByHand.has(p.part) && offer.length && p.hex && machine ? nearestOn(machine, p.hex) : null;
                if (!near || (!chosen().has(near.color_id) && chosen().size >= limit)) { if (had) fellBack.push(p.label); return; }
                partColours[p.part] = near.color_id;
                partAuto.add(p.part);
                if (had) repicked.push(`${p.label} → ${near.name}`);
            });
            repickedByClash.clear();
            // the machine was just changed: which parts were picked again, which fell to the main colour (nothing fitting here)
            const note = $('farm-machine-note');
            if (note) {
                const said = machineSwitched && (repicked.length > 0 || fellBack.length > 0);
                if (said) clashNote = [repicked.length ? tr(free ? 'farm.order.free.repicked' : 'farm.order.machine_repicked', { parts: repicked.join(', ') }) : '', fellBack.length ? tr(free ? 'farm.order.free.fell_back' : 'farm.order.machine_fell_back', { parts: fellBack.join(', ') }) : ''].filter(Boolean).join(' ');
                note.textContent = clashNote;
                show(note, clashNote !== '');
                sayClash(free ? clashNote : '');
            }
            machineSwitched = false;
            if (heading0) heading0.textContent = tr('farm.order.parts_title');
            if (hint0 && free) hint0.textContent = (noMachine() ? `${tr('farm.order.colors_no_machine')} ` : '') + tr('farm.order.free.hint')
                + (state.one_plate_required ? ` ${tr(state.painted_colors ? 'farm.order.painted_plate' : 'farm.order.one_plate_required')}` : '');
            else if (hint0) hint0.textContent = (noMachine() ? `${tr('farm.order.colors_no_machine')} ` : '')
                + (state.one_plate ? tr('farm.order.parts_one_plate', { n: String(state.filament_changes ?? 0) }) : tr('farm.order.parts_hint', { max: String(limit) }))
                + (state.one_plate_required ? ` ${tr(state.painted_colors ? 'farm.order.painted_plate' : 'farm.order.one_plate_required')}` : '') + (machines.length > 1 ? ` ${tr('farm.order.parts_one_machine')}` : '')
                + ` ${tr('farm.order.machine_hint')}`;
            if (list0 && any && machine) {
                const reasonText = (r: string): string => tr(`farm.order.pos_reason.${r}`);
                const mainPos = (machine.positions ?? []).find((x) => x.main) ?? null;
                // a tile per position of the chosen machine (the first colour's own as "the main colour"): a position that cannot
                // print the part stays visible, greyed, with its reason; a preselected colour says so
                const partTile = (part: string, x: Position | null, on: boolean, disabled: string | null, auto: boolean): string => tile({
                    on, name: x ? (x.name ?? reasonText('empty')) : tr('farm.order.part_main'), kind: x ? (x.kind ?? '') : (c?.name ?? ''),
                    hex: x ? x.hex : (c?.hex ?? '#ffffff'), look: x ?? c, photo: x ? x.photo : (c?.photo ?? null),
                    where: free ? '' : x ? x.label : (mainPos?.label ?? ''), code: [x ? x.code : (machine?.code ?? c?.code ?? null)],
                    reason: disabled, badge: auto && on ? tr('farm.order.preselected') : undefined,
                    attrs: `data-part="${esc(part)}" data-colour="${x?.color_id ?? ''}"`,
                });
                const positions = (machine.positions ?? []).filter((x) => !x.main);
                list0.innerHTML = parts.map((p) => {
                    const cur = partColours[p.part] ?? null;
                    const taken = chosen();
                    const head = `<div class="col-span-full mt-1 flex flex-wrap items-center gap-x-1.5 text-xs font-semibold text-slate-700">${esc(p.label)}${designTag(p.hex)}${p.minutes ? ` <span class="font-normal text-slate-500">· ${p.minutes} min, ${p.grams ?? ''} g</span>` : ''}</div>`;
                    if (free) {
                        // every colour that goes with the first one somewhere; one that cannot join the other parts' colours says with which
                        const others = parts.filter((q) => q.part !== p.part).map((q) => partColours[q.part] ?? null).filter((k): k is number => k !== null && k !== c?.color_id);
                        return head + partTile(p.part, null, cur === null, null, false) + partners.map((o) => {
                            const on = cur === o.color_id;
                            const a = on ? null : aim(o.color_id, others.filter((k) => k !== o.color_id));
                            const lost = [...new Set(a?.lost ?? [])].map(nameOf).filter(Boolean);
                            return tile({ on, name: o.name, kind: o.kind ?? '', hex: o.hex, look: o, photo: o.photo, where: lost.length ? tr('farm.order.free.clash', { names: lost.join(', ') }) : '',
                                badge: partAuto.has(p.part) && on ? tr('farm.order.preselected') : undefined, attrs: `data-part="${esc(p.part)}" data-colour="${o.color_id}"` });
                        }).join('');
                    }
                    return head
                        + partTile(p.part, null, cur === null, null, false)
                        + positions.map((x) => {
                            const on = cur !== null && cur === x.color_id;
                            // one colour more than the machine has positions: said on the tile, not hidden
                            const over = !on && x.color_id !== null && !taken.has(x.color_id) && taken.size >= limit;
                            return partTile(p.part, x, on, !x.offer ? reasonText(x.reason ?? 'off') : over ? reasonText('limit') : null, partAuto.has(p.part));
                        }).join('');
                }).join('');
                list0.querySelectorAll<HTMLButtonElement>('button[data-part]').forEach((b) => b.addEventListener('click', () => {
                    const part = b.dataset.part ?? '';
                    partColours[part] = b.dataset.colour ? Number(b.dataset.colour) : null;
                    step('o_part_color', part);
                    clashNote = '';
                    if (free) {
                        // the machine follows the colour: the one that keeps most of the other parts' colours; what it lacks is picked again and named
                        const k = partColours[part];
                        const others = parts.filter((q) => q.part !== part).map((q) => partColours[q.part] ?? null).filter((x): x is number => x !== null && x !== c?.color_id && x !== k);
                        const a = k === null ? null : aim(k, others);
                        machineByHand = a ? a.m.main : null;
                        if (a?.lost.length) { machineSwitched = true; parts.forEach((q) => { const id = partColours[q.part] ?? null; if (q.part !== part && id !== null && a.lost.includes(id)) { partColours[q.part] = null; partByHand.delete(q.part); repickedByClash.add(q.part); } }); }
                    }
                    partAuto.delete(part);
                    if (partColours[part] === null) partByHand.add(part); else partByHand.delete(part);
                    render();
                }));
            }
            paintTones();      // the model in the parts' colours right away, not only after the next slice
            return;
        }
        // a plate with a raised text, a picture in colours one on another: every change picks a spool of the chosen machine
        if (heading0) heading0.textContent = tr(wanted.length === 1 ? 'farm.order.second_color' : 'farm.order.changes_title');
        if (hint0) hint0.textContent = secondHintPlain + (machines.length > 1 ? (free ? ` ${tr('farm.order.free.hint')}` : ` ${tr('farm.order.changes_one_machine')} ${tr('farm.order.machine_hint')}`) : '');
        const note1 = $('farm-machine-note');
        if (note1) {
            if (machineSwitched && lostChanges.length) clashNote = tr('farm.order.free.repicked', { parts: lostChanges.map((i) => { const label = wanted[i].label ?? tr('farm.order.change_title', { n: i + 2, z: wanted[i].z.toFixed(1) }); const sp = pool.find((o) => o.slot === changes[i]); return sp ? `${label} → ${sp.name}` : label; }).join(', ') });
            note1.textContent = free ? clashNote : '';
            show(note1, free && clashNote !== '');
            sayClash(free ? clashNote : '');
        }
        machineSwitched = false;
        const changeHead = (w: Change, i: number): string => (wanted.length > 1 ? `<div class="col-span-full mt-1 flex flex-wrap items-center gap-x-1.5 text-xs font-semibold text-slate-700">${esc(w.label ?? tr('farm.order.change_title', { n: i + 2, z: w.z.toFixed(1) }))}${designTag(w.hex)}</div>` : '');
        if (list0 && any && free) {
            // every colour that goes with the first one on some machine (the first colour itself too: a print may go back to it)
            const now = wanted.map((_, i) => colourOfSlot(changes[i] ?? null));
            const all: { id: number; name: string; kind: string; hex: string; pattern?: string | null; hexes?: string[] | null; photo: string | null; first: boolean }[] = [
                ...(c && c.color_id !== undefined ? [{ id: c.color_id, name: c.name, kind: c.kind ?? '', hex: c.hex, ...look(c), photo: c.photo, first: true }] : []),
                ...partners.map((o) => ({ id: o.color_id, name: o.name, kind: o.kind ?? '', hex: o.hex, ...look(o), photo: o.photo, first: false }))];
            const othersOf = (i: number, k: number | null): number[] => now.filter((x, j): x is number => j !== i && x !== null && x !== c?.color_id && x !== k);
            list0.innerHTML = wanted.map((w, i) => changeHead(w, i)
                + tile({ on: changes[i] === null, name: tr(i === 0 ? 'farm.order.second_same' : 'farm.order.change_same'), kind: tr(i === 0 ? 'farm.order.second_same_hint' : 'farm.order.change_same_hint'), hex: i === 0 ? c?.hex ?? '#ffffff' : '#ffffff', look: i === 0 ? c : null, attrs: `data-change="${i}" data-colour=""` })
                + all.filter((o) => i > 0 || !o.first).map((o) => {
                    const on = changes[i] !== null && now[i] === o.id;
                    const a = on ? null : aim(o.id, othersOf(i, o.id));
                    const lost = [...new Set(a?.lost ?? [])].map(nameOf).filter(Boolean);
                    return tile({ on, name: o.name, kind: o.first ? tr('farm.order.change_first') : o.kind, hex: o.hex, look: o, photo: o.photo, where: lost.length ? tr('farm.order.free.clash', { names: lost.join(', ') }) : '', attrs: `data-change="${i}" data-colour="${o.id}"` });
                }).join('')).join('');
            list0.querySelectorAll<HTMLButtonElement>('button[data-change]').forEach((b) => b.addEventListener('click', () => {
                const i = Number(b.dataset.change);
                const k = b.dataset.colour ? Number(b.dataset.colour) : null;
                clashNote = '';
                if (k === null) { changes[i] = null; byHand.add(i); render(); return; }
                byHand.delete(i);
                const a = aim(k, othersOf(i, k));
                if (!a) return;
                // the machine follows the colour; the other changes are carried over by their colours at the next render
                if (machine && a.m.main !== machine.main) {
                    const ids = now.slice();
                    changes = ids.map((id, j) => (j === i ? slotOn(a.m, k) : id === null ? null : slotOn(a.m, id) ?? changes[j]));
                } else changes[i] = slotOn(a.m, k);
                machineByHand = a.m.main;
                if (a.lost.length) machineSwitched = true;
                render();
            }));
        } else if (list0 && any) {
            list0.innerHTML = wanted.map((w, i) => changeHead(w, i)
                + tile({ on: changes[i] === null, name: tr(i === 0 ? 'farm.order.second_same' : 'farm.order.change_same'), kind: tr(i === 0 ? 'farm.order.second_same_hint' : 'farm.order.change_same_hint'), hex: i === 0 ? c?.hex ?? '#ffffff' : '#ffffff', look: i === 0 ? c : null, attrs: `data-change="${i}" data-second=""` })
                + pool.filter((o) => i > 0 || o.slot !== machine?.main).map((o) => tile({ on: o.slot === changes[i], name: o.name, kind: o.slot === machine?.main ? tr('farm.order.change_first') : (o.kind ?? ''), hex: o.hex, look: o, photo: o.photo, code: [o.code ?? null], attrs: `data-change="${i}" data-second="${o.slot}"` })).join('')).join('');
            list0.querySelectorAll<HTMLButtonElement>('button[data-change]').forEach((b) => b.addEventListener('click', () => {
                const i = Number(b.dataset.change);
                changes[i] = b.dataset.second ? Number(b.dataset.second) : null;
                if (changes[i] === null) byHand.add(i); else byHand.delete(i);
                render();
            }));
        }
        paintTones();
    };

    /** Step 3: the colours chosen above as tags (the admin's with where the spools sit); only shown here, "Změnit" goes back up. */
    const renderSummary = (): void => {
        const box = $('farm-summary');
        if (!box) return;
        box.innerHTML = summaryTags() ?? `<li class="text-slate-600">${esc(tr('farm.order.no_colors'))}</li>`;
    };
    /** The chosen colours as tags (first colour, then the parts or the changes); null while no colour is chosen. */
    const summaryTags = (): string | null => {
        const c = state.colors.find((x) => x.slot === picked);
        if (!c) return null;
        // every spool a change may have taken: the first colour (here, and on the machine the changes settled on), that machine's others, the flat offer
        const spools: { slot: number; name: string; kind: string; hex: string; pattern?: string | null; hexes?: string[] | null; code: string | null }[] = [{ slot: c.slot, name: c.name, kind: c.kind ?? '', hex: c.hex, ...look(c), code: c.code ?? null },
            ...(machine ? [{ slot: machine.main, name: c.name, kind: c.kind ?? '', hex: c.hex, ...look(c), code: machine.code ?? c.code ?? null }, ...machine.colors.map((s) => ({ slot: s.slot, name: s.name, kind: s.kind ?? '', hex: s.hex, ...look(s), code: s.code ?? null }))] : []),
            ...(c.second ?? []).map((s) => ({ slot: s.slot, name: s.name, kind: s.kind ?? '', hex: s.hex, ...look(s), code: s.code ?? null }))];
        const tag = (label: string, s: { name: string; kind: string; hex: string; pattern?: string | null; hexes?: string[] | null; code: string | null }): string => `<li class="inline-flex items-center gap-1.5 rounded-full border border-line bg-white px-2.5 py-1">
            <span class="h-3.5 w-3.5 shrink-0 rounded-full border border-slate-300" ${dotAttrs(s, dotLabel(s.name, s.kind), esc)}></span>${label ? `<span class="text-slate-500">${esc(label)}</span>` : ''}<span class="font-semibold">${esc(s.name)}</span><span class="text-xs text-slate-500">${esc(s.kind)}</span>${s.code ? codeTag([s.code]) : ''}</li>`;
        // the first colour with the code of its spool on the machine the parts or changes settled on
        const tags = [tag('', machine && machine.main !== c.slot ? { ...spools[0], code: machine.code ?? spools[0].code } : spools[0])];
        if (state.by_parts) {
            const held = machine?.colors ?? (c.machines ?? []).flatMap((m) => m.colors);
            (state.parts ?? []).forEach((p) => { const id = partColours[p.part] ?? null; const s = id === null || id === c.color_id ? null : held.find((x) => x.color_id === id); if (s) tags.push(tag(`${p.label}:`, { name: s.name, kind: s.kind ?? '', hex: s.hex, ...look(s), code: s.code ?? null })); });
        } else {
            (state.changes ?? []).forEach((w, i) => {
                const s = spools.find((x) => x.slot === changes[i]);
                if (s && (i > 0 || (s.slot !== c.slot && s.slot !== machine?.main))) tags.push(tag((state.changes ?? []).length === 1 ? `${tr('farm.order.second_color')}:` : `${w.label ?? tr('farm.order.change_title', { n: i + 2, z: w.z.toFixed(1) })}:`, s));
            });
        }
        return tags.join('');
    };
    /**
     * While the price is being computed, and next to the price once it is there: the colours it is for (Roman, 28 Nov
     * 2026). Only before the payment; a paid order names its spools in the line under its number.
     */
    const renderSliceColors = (working: boolean): void => {
        const box = $('farm-slice-colors');
        if (!box) return;
        const open = !state.number && (working || priced());
        const tags = open ? summaryTags() : null;
        show(box, !!tags);
        if (!tags) return;
        box.querySelector('[data-title]')!.textContent = tr(working ? 'farm.order.slicing_colors' : 'farm.order.sliced_colors');
        box.querySelector('[data-tags]')!.innerHTML = tags;
    };

    /**
     * A big model before (or during) its slice: the price estimated from the model's volume and surface and the choices
     * on the page, the way the calculator's first page estimates (rough.ts) and the way the farm prices (PriceCalculator:
     * hours × factor × rate + grams × factor × price per gram + fee, the minimum, VAT, rounded up), as a range the way the
     * first page shows it. Null until a colour is picked (the kind and the machine set the rates).
     */
    const roundUp = (v: number, step: number): number => (step <= 0 ? Math.round(v * 100) / 100 : Math.round(Math.ceil(Math.round((v / step) * 1e6) / 1e6) * step * 100) / 100);
    const estimateNow = (): { low: number; high: number; minutes: number } | null => {
        const e = state.estimate;
        const c = state.colors.find((x) => x.slot === picked);
        if (!e || !c?.rates) return null;
        const infill = Number(wanted.settings.infill ?? e.strengths[wanted.strength] ?? 15);
        const per = roughEstimate(e.rough, c.rates.density, { volume_mm3: e.volume_mm3, area_mm2: e.area_mm2 }, { material: c.kind ?? '', quality: wanted.quality, infill, supports: null, scale: wanted.scale * (UNIT_MM[wanted.unit] ?? 1), quantity: 1 });
        const copies = Math.max(1, wanted.copies);
        const grams = per.grams * copies;
        const minutes = per.minutes * copies;
        const r = c.rates;
        const f = e.rates;
        const sum = (minutes / 60) * r.time_factor * r.hourly_rate + grams * r.weight_factor * r.price_per_gram + f.fixed_fee;
        const print = roundUp(Math.max(sum, f.min_price) * (1 + f.vat_percent / 100), f.rounding);
        const royalty = e.royalty_czk > 0 ? Math.floor(Math.min(e.royalty_czk, (e.royalty_cap * print) / copies)) * copies : 0;
        const total = print + royalty;
        const step = Math.max(1, f.rounding);
        const floor = roundUp(f.min_price * (1 + f.vat_percent / 100), f.rounding);
        // crowns are where the rates are defined; an account in euros sees them at the farm's rate, rounded up to ten cents
        const toCur = (czk: number): number => (state.currency === 'EUR' ? Math.ceil((czk / e.eur_rate) * 10) / 10 : czk);
        // the range by the shape, as the first page counts it (rough.ts rangeFactors, docs/M.md §6): the model's box as it
        // prints, the estimated grams, the overhang share the first page measured (unknown counts on the wide side), the supports choice
        const factors = rangeFactors(e.rough.range, shapeOf(state.dims, 1, per.grams, e.overhang_share ?? null, e.triangles ?? null), wanted.supports === 'on' ? true : wanted.supports === 'off' ? false : null, per.minutes);
        return { low: toCur(Math.max(floor, Math.floor((total * factors.price[0]) / step) * step)), high: toCur(Math.ceil((total * factors.price[1]) / step) * step), minutes };
    };
    const renderEstimate = (awaiting: boolean, working: boolean): void => {
        const box = $('farm-estimate');
        if (!box) return;
        const est = state.big && (awaiting || working) ? estimateNow() : null;
        show(box, est !== null);
        if (!est) return;
        $('farm-estimate-price')!.textContent = tr('farm.order.estimate_range', { from: money(est.low), to: money(est.high) });
        $('farm-estimate-time')!.textContent = tr('farm.order.estimate_time', { time: duration(est.minutes) });
        const n = state.slice_minutes ?? 1;
        $('farm-estimate-wait')!.textContent = tr(awaiting ? 'farm.order.estimate_wait' : 'farm.order.estimate_running', { n });
    };

    // what the price was made of before a new calculation: said again when the new one comes back with another price
    // what the page shows now: the result box through a recalculation, the print price and the sum of the bar (both ringed
    // when they change), the payment box with its bar
    let resultShown = false;
    let shownPrice: number | null = null;
    let shownTotal = '';
    let payShown = false;
    let before: { total: number | null; printer: string | null; kind: string | null; minutes: number | null; settings: string } | null = null;
    const kindOf = (): string | null => state.colors.find((c) => c.slot === picked)?.kind ?? null;
    const settingsKey = (): string => [state.quality, state.strength, state.supports_mode, state.copies, state.scale, state.unit, !!state.by_parts, settingsOf(state.settings)].join('|');
    const sayWhy = (): void => {
        const box = $('farm-price-why');
        if (!box || !before || state.status !== 'sliced') return;
        const now = printPrice();
        if (now === null) return;                                       // the delivery quote is not back yet
        const was = before; before = null;
        if (was.total === null || Math.abs(now - was.total) < 0.005) { show(box, false); return; }
        const printer = state.printer?.name ?? null;
        const kind = kindOf();
        const reasons = [
            printer && was.printer && printer !== was.printer ? tr('farm.order.why.printer', { from: was.printer, to: printer }) : '',
            kind && was.kind && kind !== was.kind ? tr('farm.order.why.kind', { from: was.kind, to: kind }) : '',
            settingsKey() !== was.settings ? tr('farm.order.why.settings') : '',
            state.minutes !== null && was.minutes !== null && state.minutes !== was.minutes ? tr('farm.order.why.time', { from: duration(was.minutes), to: duration(state.minutes) }) : '',
        ].filter(Boolean);
        box.textContent = `${tr('farm.order.why.lead', { from: money(was.total), to: money(now) })} ${reasons.join(', ')}.`.replace(/:\s*\.$/, '.');
        show(box, true);
    };
    // A phone: while the customer chooses, the model stays at the top of the window, so a tap on a colour is seen on it at
    // once (Stella, 20 Nov 2026: "I scroll to the preview and back after every change"), and the slice's animation is seen
    // whatever was pressed. Under the colours too, down to the delivery and the payment (Roman, 28 Nov 2026: "fixovat i pod
    // barvy"; it let go there before and a press of "Přepočítat" lower down left the model out of sight).
    // Not while a line of the delivery or the e-mail is typed: with the phone's keyboard up the pinned model would leave
    // the field almost no room.
    let pinWanted = false; let typing = false;
    const pin = (): void => { $('farm-order')?.toggleAttribute('data-pin', pinWanted && !typing); };
    const typed = (e: Event): boolean => (e.target as HTMLElement | null)?.matches?.('input:not([type=radio]):not([type=checkbox]), textarea, select') ?? false;
    $('farm-pay')?.addEventListener('focusin', (e) => { if (typed(e)) { typing = true; pin(); } });
    $('farm-pay')?.addEventListener('focusout', () => { typing = false; pin(); });
    // A slice that ends in this page view, on a phone: the model stays at the top and the delivery and the payment come
    // right under it (Roman, 28 Nov 2026: "po slicování ... ve spodní části obrazovky rovnou najede na volbu dopravy a platbu")
    const toPayment = (): void => {
        if (window.matchMedia('(min-width: 64rem)').matches) return;
        const form = $('farm-pay');
        const card = $('farm-viewer')?.parentElement;
        if (!form || form.classList.contains('hidden') || !card) return;
        const under = (parseFloat(getComputedStyle(card).top) || 8) + card.getBoundingClientRect().height + 8;   // the pinned card's top (--pin-top) and a gap
        window.scrollTo({ top: Math.max(0, window.scrollY + form.getBoundingClientRect().top - under), behavior: 'smooth' });
    };
    // A press of "Spočítat/Přepočítat cenu" on a phone: the pinned model with the slice's animation at the top and the
    // state of the slice right under it. The choices under them fold away while the slice runs (the page lost 2 300 px and
    // the window was left at the footer: Roman, 28 Nov 2026 "stránka mě hodila dolů"), so the window goes to what stays.
    const toStage = (): void => {
        if (window.matchMedia('(min-width: 64rem)').matches) { revealIfHidden($('farm-viewer'), 'center'); return; }
        const status = $('farm-card');
        const card = $('farm-viewer')?.parentElement;
        if (!status || !card) return;
        const under = (parseFloat(getComputedStyle(card).top) || 8) + card.getBoundingClientRect().height + 8;
        window.scrollTo({ top: Math.max(0, window.scrollY + status.getBoundingClientRect().top - under), behavior: 'smooth' });
    };
    // A colour set picked: the rows "which part in which colour" of that set, on a phone right under the pinned model
    const toRows = (): void => {
        const rows = $('farm-second');
        if (!rows || rows.classList.contains('hidden')) return;
        if (window.matchMedia('(min-width: 64rem)').matches) { revealIfHidden(rows, 'start'); return; }
        const card = $('farm-viewer')?.parentElement;
        const under = card ? (parseFloat(getComputedStyle(card).top) || 8) + card.getBoundingClientRect().height + 8 : 8;
        window.scrollTo({ top: Math.max(0, window.scrollY + rows.getBoundingClientRect().top - under), behavior: 'smooth' });
    };
    // the slice was asked for in this page view: when its price comes (after a slice seen running, or at once when the
    // server knew it), the delivery and the payment come under the model
    let pressed = false;
    let wasWorking: boolean | null = null;
    /** A series of trophies once paid: how many pieces are printed and the state of every piece (the list itself is the page's, _trophy_series). */
    const renderSeries = (series: SeriesState | null): void => {
        const box = document.getElementById('farm-series');
        if (!box || !series) return;
        const progress = $('farm-series-progress');
        if (progress) { progress.textContent = series.paid ? tr('trophy.series_order.progress', { done: series.done, total: series.pieces.length }) : ''; show(progress, series.paid); }
        series.pieces.forEach((p) => {
            const el = box.querySelector<HTMLElement>(`[data-piece="${p.n}"] [data-piece-state]`);
            if (el) el.textContent = series.paid ? tr(`trophy.series_order.state.${p.state}`) : '';
        });
    };

    /**
     * The money of a giant statue under the price (docs/AW.md §E.4), outside the block of the progress: before the payment "you pay a deposit of X,
     * the rest before shipping" and the approval sentence; after it "deposit paid, the rest Y" with a button that pays it (from credit, else by card);
     * then "the rest is paid". Nothing for any other order.
     */
    const renderGiantMoney = (s: FarmState): void => {
        let box = document.getElementById('farm-giant-money');
        if (!s.giant_quote) { box?.remove(); return; }
        if (!box) {
            box = document.createElement('div');
            box.id = 'farm-giant-money';
            box.className = 'mt-2 space-y-1 text-sm text-ink';
            document.getElementById('farm-total-line')?.after(box);
        }
        const d = s.deposit ?? null;
        const paid = !(s.status === 'awaiting_choices' || s.status === 'sliced');
        const lines: string[] = [];
        if (d && !paid) lines.push(tr('farm.giant.deposit', { amount: money(d.amount), rest: money(d.rest) }));
        if (d && paid) lines.push(d.rest_paid_at ? tr('farm.giant.rest_paid') : tr('farm.giant.deposit_paid', { rest: money(d.rest) }));
        if (s.giant_quote.days) lines.push(tr(s.giant_quote.kind === 'map' ? 'farm.giant.days_map' : 'farm.giant.days', { n: s.giant_quote.days }));
        lines.push(tr('farm.giant.approval'));
        box.innerHTML = lines.map((l) => `<p>${l.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c] as string))}</p>`).join('');
        if (d && paid && !d.rest_paid_at) {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'btn-primary mt-1 text-sm'; b.textContent = tr('farm.giant.pay_rest');
            b.addEventListener('click', async () => {
                b.disabled = true;
                const url = `/farm/orders/${s.token}/rest`;
                let r = await post(url, { expected: d.rest });
                if (r.status === 402) r = await post(url, { expected: d.rest, card: 1 });      // the credit does not cover it: the card pays
                const next = r.json as { checkout_url?: string; message?: string };
                if (next.checkout_url) { location.href = next.checkout_url; return; }
                if (r.ok) { state = r.json as unknown as FarmState; render(); return; }
                b.disabled = false; box!.insertAdjacentHTML('beforeend', `<p class="text-xs text-danger"></p>`); box!.lastElementChild!.textContent = String(next.message ?? '');
            });
            box.appendChild(b);
        }
    };

    const render = (): void => {
        const s = state;
        const working = s.status === 'uploaded';
        exitBusy(working);                // being sliced: the customer waits for the price, nobody asks why they leave
        if (!unpaid()) orderQuestionStop();
        // while the order is being prepared and sliced the model is shown being printed; a print that runs on the farm is
        // shown at its progress, climbing with every report (Roman, 29 Nov 2026: the model pinned at the top of a phone, growing)
        const live = s.status === 'printing' && s.print && ['sent', 'printing', 'paused', 'unknown'].includes(s.print.status) ? s.print : null;
        viewer.setPrinting(working || !!live, live ? Math.min(1, Math.max(0, (live.progress ?? 0) / 100)) : null);
        // a slice started from the choices further down: the page goes up to the model being "printed" (Roman, 19 Nov 2026)
        if (working && wasWorking === false) requestAnimationFrame(() => requestAnimationFrame(toStage));
        const sliceEnded = (wasWorking === true || pressed) && !working && s.status === 'sliced';
        if (!working && s.status !== 'awaiting_choices') pressed = false;
        wasWorking = working;
        // a big model (docs/AL.md §11): waiting for the choices and the colour before any slice; while its slice runs a
        // change of the choices starts it over
        const awaiting = s.status === 'awaiting_choices';
        const restartable = working && !!s.big && !s.number;
        // paid and being prepared (a price paid before the slice, or another spool's machine): no "working out the price"
        $('farm-status')!.textContent = working && s.number ? tr('farm.order.preparing_paid')
            : (working && s.stage ? tr(`farm.stage.${s.stage}`) : s.status_text) + (working && s.big_model ? ` ${s.big_model}` : '');
        // what is happening right now, as a step of the whole preparation
        const step = working && s.stage_step ? s.stage_step : 0;
        show($('farm-progress'), step > 0);
        if (step > 0) {
            ($('farm-progress-bar') as HTMLElement).style.width = `${Math.round(((step - 0.5) / (s.stage_total || 5)) * 100)}%`;
            $('farm-progress-step')!.textContent = tr('farm.stage_step', { n: step, total: s.stage_total || 5 });
        }
        show($('farm-spinner'), working || s.status === 'printing');
        // "F26-000077 · PLA+ Modrá, druhá barva: bílá": every spool of the order; the admin reads where each sits "(Farm U #3 · ACE 3)"
        const spoolLine = (l: SpoolLine): string => (l.role === 'second' ? tr('farm.order.second_line', { name: l.name }) : l.role === 'change' ? tr('farm.order.change_line', { n: l.n ?? 2, name: l.name }) : l.role === 'part' ? tr('farm.order.part_line', { part: l.part ?? '', name: l.name }) : `${l.kind} ${l.name}`.trim()) + (l.code ? ` (${l.code})` : '');
        const num = $('farm-number')!; num.textContent = s.number ? [s.number, (s.spools ?? []).map(spoolLine).join(', ') || s.color?.name || ''].filter(Boolean).join(' · ') : ''; show(num, !!s.number);
        const pr = $('farm-printer'); if (pr) { pr.textContent = s.printer ? tr('farm.order.printer', { name: s.printer.name, bed: s.printer.bed }) : ''; show(pr, !!s.printer); }
        const err = $('farm-error')!; err.textContent = s.error_text ?? ''; show(err, s.status === 'failed' && !!s.error_text);
        show($('farm-one-color'), !!s.offer_one_color);
        const refunded = $('farm-refunded'); if (refunded) { refunded.textContent = s.refunded ? tr('farm.order.refunded', { amount: money(s.refunded) }) : ''; show(refunded, !!s.refunded); }
        $('farm-warnings')!.innerHTML = s.warnings.map((w) => `<li class="flex items-start gap-1.5">${icon('triangle-alert', 'mt-0.5 h-4 w-4')}<span>${esc(w)}</span></li>`).join('');
        $('farm-dims')!.textContent = s.dims ? `${s.dims.x.toFixed(1)} × ${s.dims.y.toFixed(1)} × ${s.dims.z.toFixed(1)} mm` : '';
        show($('farm-edit-design'), !!s.tool_url);   // the way back to the tool, until the order is paid
        // "shown in the pose it prints in" is not true of a design shown turned over (face_down): its own line says how it prints
        show($('farm-oriented'), s.orientation_changed && s.status !== 'failed' && !s.face_down);
        const balance = $('farm-balance'); if (balance) balance.textContent = money(s.balance);   // a guest has none

        // while the customer chooses, the model and the price stay in the window on a desktop (the left column, order.blade.php)
        const choosing = ['uploaded', 'awaiting_choices', 'sliced'].includes(s.status) || (s.status === 'failed' && !s.number);
        $('farm-order')?.toggleAttribute('data-choosing', choosing);
        $('farm-side')?.classList.toggle('stick-stage', choosing);
        // on a phone the model stays at the top while the colours are chosen and, once paid, while it waits and prints
        // (Roman, 29 Nov 2026): the state, the progress, the camera and the rest scroll under it
        pinWanted = choosing || ['paid', 'queued', 'printing'].includes(s.status); pin();
        // after the whole render (the payment's card is shown further down in it) and the browser's layout
        if (sliceEnded) requestAnimationFrame(() => requestAnimationFrame(toPayment));
        const hasResult = s.minutes !== null && s.status !== 'uploaded' && !(s.status === 'failed' && !s.number);
        // a recalculation keeps the last numbers in place, greyed, until the new ones come (the page under the finger does
        // not shrink and nothing below moves up, docs/AO.md §5); the payment box and its bar stay the same way
        const stale = working && resultShown;
        resultShown = hasResult || stale;
        show($('farm-result'), resultShown);
        // … and a price that a changed choice made out of date is greyed the same way, with the sentence above it
        const outdated = stalePrice();
        // … and so is a price before the slice while the new choices are being priced (docs/AN.md §27)
        const repricing = requoting();
        if (repricing) requote();
        $('farm-result')?.classList.toggle('opacity-50', stale || outdated || repricing);
        show($('farm-price-final'), !!s.quote && awaiting);
        show($('farm-stale-note'), outdated);
        // a small order waiting for the customer's word: what the button does, and that nothing is ordered or paid by it
        show($('farm-await-note'), awaiting && !s.big && !s.quote);
        if (!stale) show($('farm-total-line'), false);   // filled below once the delivery on offer is known (sliced)
        if (hasResult) {
            const print = printPrice();
            $('farm-price')!.textContent = print !== null ? money(print) : '—';
            // another price than the one shown: a ring that fades round the card, where the customer's eyes are not
            if (print !== null && shownPrice !== null && Math.abs(print - shownPrice) > 0.005) flash($('farm-card'));
            if (print !== null) shownPrice = print;
            // "Proč zatím neobjednáváte?" 25 s after the price, while the order waits for its customer (order_question.ts)
            if (print !== null && unpaid()) orderQuestionPriceShown();
            const shipLine = $('farm-shipping-line');
            if (shipLine) { shipLine.textContent = shippingLine(); show(shipLine, shipLine.textContent !== ''); }
            const copiesLine = $('farm-copies-line');
            if (copiesLine) {
                // "9 pieces on 2 plates (5 + 4), printed one after another" when one plate is not enough; the parts of a design
                // on one plate say their grid ("4 pieces on one plate (2 × 2)", docs/AL.md §10.13)
                copiesLine.textContent = s.plates > 1 && (!s.by_parts || s.one_plate) ? tr('farm.copies.plates', { n: s.copies, p: s.plates, layout: (s.plate_layout ?? []).join(' + ') })
                    : s.copies > 1 && s.one_plate && s.copies_grid ? tr('farm.copies.grid', { n: s.copies, g: `${s.copies_grid[0]} × ${s.copies_grid[1]}` })
                        : s.copies > 1 ? tr('farm.copies.note', { n: s.copies }) : '';
                show(copiesLine, s.copies > 1);
            }
            $('farm-time')!.textContent = duration(s.minutes!);
            // the print line follows the order: the time on the printer, what is left while it prints, printed (order_timeline.ts)
            const tlPrint = $('farm-tl-print');
            const printLine = timelinePrint(s, tr, duration);
            if (tlPrint) tlPrint.textContent = printLine ?? '';
            show($('farm-timeline'), printLine !== null);
            const tlDispatch = $('farm-tl-dispatch-text');
            if (tlDispatch) tlDispatch.textContent = timelineDispatch(s, tr) ?? tlDispatch.dataset.rule ?? '';
            const tlDelivery = $('farm-tl-delivery');
            const chosen = priced() ? delivery : s.delivery;
            if (tlDelivery) tlDelivery.textContent = tr(chosen === 'pickup' ? 'farm.order.tl.pickup' : chosen === 'individual' ? 'farm.order.tl.individual' : chosen === 'letter' ? 'farm.order.tl.letter' : chosen ? 'farm.order.tl.parcel' : 'farm.order.tl.none');
            show($('farm-tl-dispatch'), !LOCAL.includes(chosen ?? ''));
            $('farm-grams')!.textContent = `${s.grams} g${s.meters ? ` · ${s.meters} m` : ''}`;
            // before the slice nobody knows yet whether the slicer props the model: "where needed", not "none needed"
            $('farm-supports')!.textContent = tr(s.supports ? 'farm.order.supports_yes' : s.supports_mode === 'off' ? 'farm.order.supports_off' : s.quote && s.status === 'awaiting_choices' ? 'farm.order.supports_auto' : 'farm.order.supports_no');
        }

        // presets stay editable until the order is paid; a failed check can be retried with other units
        const editable = s.status === 'sliced' || (s.status === 'failed' && !s.number);
        // the choices stay on the page while the slice runs (Roman, 24 Oct 2026: "after Recalculate all the choices
        // vanished"): what is changed meanwhile waits for the button, which comes back with the result – for a big
        // model the button is there at once and starts the slice over
        // a series of trophies has nothing to choose: every piece comes with its colours and its settings (its own block lists them)
        show($('farm-presets'), (editable || working || awaiting) && !s.series);
        const wait = $('farm-presets-wait');
        if (wait) { wait.textContent = tr(restartable ? 'farm.order.while_slicing_big' : 'farm.order.while_slicing'); show(wait, working); }
        document.querySelectorAll<HTMLElement>('#farm-presets [data-group]').forEach((g) => g.querySelectorAll<HTMLElement>('.seg').forEach((b) => b.classList.toggle('seg-on', b.dataset.value === String(wanted[g.dataset.group as 'quality' | 'strength' | 'supports']))));
        ($('farm-unit') as HTMLSelectElement).value = wanted.unit;
        renderSizeInputs();
        // a giant statue (docs/AW.md) is one statue cut for its size: its unit, size and number of copies are not choices here (the server refuses them too)
        ['farm-unit', 'farm-size-x', 'farm-size-y', 'farm-size-z', 'farm-copies'].forEach((id) => { const el = document.getElementById(id) as HTMLInputElement | HTMLSelectElement | null; if (el) el.disabled = !!s.giant_quote; });
        const copiesInput = $<HTMLInputElement>('farm-copies');
        if (copiesInput && document.activeElement !== copiesInput) copiesInput.value = String(wanted.copies);
        const copiesNote = $('farm-copies-note');
        if (copiesNote) {
            const more = s.max_copies && wanted.copies > s.max_copies ? ` ${tr('farm.copies.more_plates', { p: Math.ceil(wanted.copies / s.max_copies) })}` : '';
            // how many fit the plate once the slice has measured it; before that, a design whose copies share one plate (a painted
            // 3MF, a tool's design with flush colours, docs/AL.md §10.13) says that the rest goes on the next plate
            copiesNote.textContent = s.max_copies ? tr('farm.copies.max', { n: s.max_copies }) + more
                : (s.painted_colors || s.one_plate_required) && wanted.copies > 1 ? tr('farm.order.painted_copies') : '';
            show(copiesNote, copiesNote.textContent !== '');
        }
        const note = $('farm-unit-note')!;
        const guess = s.unit_guess;
        note.textContent = guess && guess.unit !== 'mm' ? (guess.confident && s.unit === guess.unit ? tr('farm.units.guess', { unit: tr(`farm.units.${guess.unit}`) }) : (!guess.confident && s.unit === 'mm' ? tr('farm.units.ask') : '')) : '';
        show(note, note.textContent !== '');
        settingInputs.forEach((i) => { if (document.activeElement !== i) { const v = wanted.settings[i.dataset.setting!]; i.value = v === undefined ? '' : String(v); } });
        const adv = $('farm-advanced') as HTMLDetailsElement | null;
        if (adv && Object.keys(wanted.settings).length && !adv.open) adv.open = true;
        const partsBox = $('farm-by-parts-box');
        if (partsBox) {
            // a giant statue's pieces are its nature, not a choice: no "by parts" box for it (docs/AW.md)
            const many = !!s.choosing && (s.part_count ?? 0) >= 2 && !s.giant_quote;
            partsBox.classList.toggle('hidden', !many); partsBox.classList.toggle('flex', many);
            ($('farm-by-parts') as HTMLInputElement).checked = wanted.by_parts;
            const over = $('farm-colors-over');
            if (over) {
                const link = s.colors_over?.url ? `<a href="${esc(s.colors_over.url)}" class="font-semibold underline">${esc(s.colors_over.link)}</a>` : '';
                over.innerHTML = s.colors_over ? `${esc(s.colors_over.text)} ${link}` : '';
                show(over, !!s.colors_over);
            }
            // a painted model: ticked = in its painted colours on one plate, unticked = all one colour (the "parts" are its colours)
            $('farm-by-parts-title')!.textContent = tr(s.painted_auto ? 'farm.order.by_parts_auto' : s.painted_file ? 'farm.order.by_parts_painted' : 'farm.order.by_parts', { n: s.part_count ?? 0 });
            const hint = $('farm-by-parts-hint');
            // priced before the slice (docs/AN.md §27): the price follows a change by itself, nothing to recalculate
            const q = s.quote ? '_quote' : '';
            if (hint) hint.textContent = s.painted_auto ? tr('farm.order.by_parts_auto_hint' + q) : s.painted_file ? tr('farm.order.by_parts_painted_hint' + q) : (hint.dataset.plain ?? '');
        }
        const changed = choicesChanged();
        const reslice = $<HTMLButtonElement>('farm-reslice');
        // while a big model is being sliced another colour is a change too: the running slice is for the one it started with
        show(reslice, (editable && changed) || (restartable && (changed || (picked !== null && picked !== s.slot))));
        if (reslice && !reslice.disabled) reslice.textContent = tr(restartable ? 'farm.order.restart_slice' : outdated ? 'farm.order.recalculate_price' : 'farm.recalculate');
        // the one thing to do while the price is out of date: the button stands out like the page's other main actions
        if (reslice) { reslice.classList.toggle('btn-primary', outdated); reslice.classList.toggle('btn-secondary', !outdated); }
        // an order waiting for the choices: one button starts the computation for the colour and the settings above. A big
        // model's says how long it takes (docs/AL.md §11); a small one's that nothing is ordered or paid by it (docs/AN.md §26)
        // priced before the slice there is nothing to ask for: the price is on the page and the order is paid (docs/AN.md §27)
        const asking = awaiting && !s.quote;
        show($('farm-slice-box'), asking);
        const priceBar = $('farm-price-bar');
        if (priceBar) priceBar.hidden = !asking;
        if (asking) {
            const start = $<HTMLButtonElement>('farm-slice-start');
            if (start && start.dataset.label === undefined) {
                start.disabled = picked === null || noMachine() || !s.colors.length;
                start.textContent = tr(s.big ? 'farm.order.slice_start' : 'farm.order.price_start');
            }
            $('farm-slice-hint')!.textContent = s.big ? tr('farm.order.slice_start_hint', { n: s.slice_minutes ?? 1 }) : tr('farm.order.price_start_hint');
        }

        // … never for a paid order being prepared (sliced after its payment): it has nothing left to pay
        payShown = priced() || (working && payShown && !s.number);
        show($('farm-pay'), payShown);
        const payForm = $('farm-pay');
        if (payForm) { payForm.inert = payShown && !priced(); payForm.classList.toggle('opacity-50', payForm.inert); }
        // the bar at the bottom: while the payment box is on the page (components/action-bar, hidden by the attribute)
        const bar = $('farm-bar');
        if (bar) bar.hidden = !payShown;
        if (!payShown) say('');
        $('farm-bar-total')?.classList.toggle('opacity-50', !!payForm?.inert || outdated || repricing);
        if (payForm?.inert) $('farm-pay-btn')?.setAttribute('aria-disabled', 'true');
        show($('farm-material'), !!s.choosing);
        if (s.choosing && !priced()) renderColors();
        renderEstimate(awaiting, working);   // after the colours: the picked colour's kind and machine set the rates
        if (priced()) {
            renderColors();
            renderSummary();
            renderDelivery();
            renderPromo();
            // short of credit: the button pays what is missing by card (the order starts when the bank confirms it);
            // a top-up of the account stays as the second way
            // the sum with the delivery right under the price: exact from the quote, until then from the carrier's list
            const totalLine = $('farm-total-line');
            const k = kind();
            const offered = k ? (s.shipping?.countries[country]?.[k] ?? null) : null;
            const quotedNow = k && quoted?.key === quoteKey() ? quoted.price : null;
            if (totalLine) {
                totalLine.textContent = totalText(delivery, printPrice(), quotedNow, offered, tr, money);
                show(totalLine, totalLine.textContent !== '');
            }
            const payBtn = $('farm-pay-btn') as HTMLButtonElement;
            // a giant statue is paid by its deposit first (state.deposit): that is what the credit has to cover now
            const dueNow = (): number | null => (total() !== null && s.deposit && !s.deposit.rest_paid_at && (s.status === 'awaiting_choices' || s.status === 'sliced') ? Math.min(s.deposit.amount, total()!) : total());
            const short = dueNow() !== null ? Math.max(0, dueNow()! - s.balance) : 0;
            renderGiantMoney(s);
            // what the card takes: the shortfall rounded up to whole crowns or euros, never under the gateway's smallest charge
            const need = short > 0.005 ? Math.max(Math.ceil(short), s.min_charge ?? 0) : 0;
            payBtn.dataset.need = need > 0 ? String(need) : '';
            // the whole sentence on the button, the short one for the bar on a phone (data-bar-label, site/sticky.ts)
            if (!payBtn.dataset.busy) {
                // a coupon that covered the whole print: say so, the customer pays the delivery alone (or nothing)
                const freePrint = (printPrice() ?? 1) <= 0.005;
                const t = total();
                payBtn.textContent = need > 0
                    ? (s.balance > 0.005 ? tr('farm.order.pay_card_rest', { amount: money(need), balance: money(s.balance) })
                        : tr(freePrint ? 'farm.order.pay_card_delivery' : 'farm.order.pay_card', { amount: money(need) }))
                    : freePrint && t !== null && t <= 0.005 ? tr('farm.order.pay_free')
                        : freePrint && t !== null ? tr('farm.order.pay_delivery', { amount: money(t) })
                            : tr('farm.order.pay');
                payBtn.dataset.barLabel = need > 0
                    ? (s.balance > 0.005 ? tr('farm.order.bar.pay_card_rest', { amount: money(need) }) : tr('farm.order.bar.pay_card'))
                    : freePrint && t !== null && t <= 0.005 ? tr('farm.order.bar.pay_free')
                        : freePrint && t !== null ? tr('farm.order.bar.pay_delivery')
                            : tr('farm.order.bar.pay');
            }
            // a choice or a colour changed after the price was computed (Roman, 29 Nov 2026: "the button goes grey and the
            // customer has to find the recalculation"): the main button itself recalculates, on the page and in the bar;
            // a change taken back again leaves nothing to recalculate and the button pays as before
            const again = !payBtn.dataset.busy && (stalePrice() || (picked !== null && s.colors.find((c) => c.slot === picked)?.sliced === false));
            if (again) { payBtn.textContent = tr('farm.order.recalculate_price'); payBtn.dataset.barLabel = tr('farm.order.recalculate_price'); payBtn.dataset.again = '1'; } else delete payBtn.dataset.again;
            // not ready yet: the button looks off but still answers, by showing what is missing (payBlocker)
            payBtn.setAttribute('aria-disabled', String(!!payBtn.dataset.busy || (!again && payBlocker() !== null)));
            // the bar: the amount big (it must fit next to the button on a phone), what it is under it – the sum with the
            // delivery, the sum with the carrier's list price, or the print alone with the line about the delivery
            const print = printPrice();
            const [amount, what] = print === null ? [null, ''] : LOCAL.includes(delivery) ? [print, tr('farm.order.bar.total')] : quotedNow ? [quotedNow.total, tr('farm.order.bar.total')]
                : k && offered !== null ? [Math.round((print + offered) * 100) / 100, tr('farm.order.bar.total_estimate')] : [print, shippingLine()];
            const barTotal = $('farm-bar-total');
            if (barTotal) {
                const text = amount !== null ? money(amount) : '—';
                if (shownTotal && text !== shownTotal) flash(barTotal);
                barTotal.textContent = shownTotal = text;
            }
            const barSub = $('farm-bar-sub');
            if (barSub) { barSub.textContent = what; barSub.hidden = what === ''; }
            // a hint shown by a press of the button follows the choices: the next thing missing, or gone once nothing is
            // what is still missing (the delivery, the terms, a guest's e-mail) is said under the button and in the bar at once,
            // calmly (Roman, 29 Nov 2026: a grey button said nothing); a press of the button says it in red and brings the field
            say(refused !== '' ? refused : again && !hinting ? '' : payBlocker()?.text ?? '', hinting || refused !== '');
            // under the button: the card takes a little more than the shortfall (rounding, or the gateway's floor), the rest stays as credit
            const payNote = $('farm-pay-note');
            const guestFree = !!cfg.guest && priced() && total() !== null && total()! <= 0.005;
            show($('farm-signin'), guestFree || signinNeeded);
            if (payNote) {
                // a guest's order with nothing to pay has no card to confirm it: it needs an account (the server refuses it as well)
                payNote.textContent = guestFree ? tr('farm.refuse.free_needs_account') : need > 0 && need - short > 0.005 ? tr(need - Math.ceil(short) > 0.005 ? 'farm.order.pay_note_min' : 'farm.order.pay_note_round', { amount: money(need) }) : '';
                show(payNote, payNote.textContent !== '');
            }
            // the sum is said here, where it is paid: the print and the delivery
            const payTotal = $('farm-pay-total');
            if (payTotal) {
                const sum = total(); const print = printPrice();
                payTotal.textContent = sum !== null && print !== null && delivery ? tr('farm.order.pay_total', { total: money(sum), print: money(print), shipping: money(Math.max(0, sum - print)) }) : '';
                show(payTotal, payTotal.textContent !== '');
            }
            const topup = $<HTMLAnchorElement>('farm-topup');
            if (topup && payBtn.dataset.need && !cfg.guest) { topup.href = `${cfg.routes.topup}&need=${payBtn.dataset.need}`; show(topup, true); } else show(topup, false);
            // back from the card payment: the page waits for the bank's word; a payment that arrived but could not start the order says so
            const note = $('farm-card-note');
            const pending = (cfg.paid && !s.card) || s.card?.status === 'pending' || (s.card?.status === 'paid' && !s.card.result);
            const kept = s.card?.status === 'paid' && s.card.result && s.card.result !== 'paid';
            if (note) { note.textContent = kept ? tr('farm.order.card_kept', { reason: s.card!.result! }) : pending ? tr('farm.order.card_pending') : ''; show(note, !!(kept || pending)); }
            // another colour may mean another machine and another kind of filament: the numbers above must be computed again first
            const recolor = picked !== null && state.colors.find((c) => c.slot === picked)?.sliced === false;
            show($('farm-recolor'), recolor); show($('farm-recolor-note'), recolor); show($('farm-pay-recolor'), recolor);
            sayWhy();
        }

        renderSliceColors(working);

        const print = s.print && ['sent', 'printing', 'paused', 'done', 'unknown'].includes(s.print.status) && ['queued', 'printing', 'done', 'handed_over'].includes(s.status) ? s.print : null;
        show($('farm-print'), !!print || !!s.timelapse_url);
        const photo = $<HTMLImageElement>('farm-photo');
        if (photo) {
            show($('farm-photo-box'), !!s.photo_url);
            if (s.photo_url && photo.getAttribute('src') !== s.photo_url) photo.src = s.photo_url;
        }
        const video = $<HTMLVideoElement>('farm-timelapse');
        if (video) {
            show(video.parentElement, !!s.timelapse_url);
            if (s.timelapse_url && video.getAttribute('src') !== s.timelapse_url) video.src = s.timelapse_url;
        }
        const short = $<HTMLAnchorElement>('farm-short');
        if (short) {
            show(short, !!s.short_url);
            if (s.short_url) short.href = s.short_url;
        }
        if (print) {
            const plateNow = s.plates > 1 ? ` · ${tr('farm.copies.plate_of', { i: s.plate_now ?? Math.min(s.plates, s.plates_done + 1), p: s.plates })}` : '';
            $('farm-progress-val')!.textContent = `${Math.round(print.progress)} %${plateNow}`;
            $('farm-progress-bar')!.style.width = `${Math.min(100, print.progress)}%`;
            show($('farm-camera'), !!print.snapshot_url);
            if (print.snapshot_url) {
                const img = $<HTMLImageElement>('farm-camera-img')!;
                if (img.getAttribute('src') !== print.snapshot_url) img.src = print.snapshot_url;
                $('farm-camera-at')!.textContent = print.snapshot_at ? new Date(print.snapshot_at).toLocaleTimeString() : '';
            }
        }
        renderGiant(s.giant);
        renderSeries(s.series ?? null);
        const q = $('farm-queue')!;
        if (s.giant) {
            q.textContent = s.stopped ?? '';   // its own block says when it will be ready
        } else if (s.queue && s.status !== 'printing') {
            const lines = [s.queue.ahead > 0 ? tr('farm.order.queue_ahead', { n: s.queue.ahead }) : '', s.queue.start_in > 0 ? tr('farm.order.queue_start', { time: duration(s.queue.start_in) }) : tr('farm.order.queue_starting'), tr('farm.order.queue_finish', { time: duration(s.queue.finish_in) })];
            // a paused farm: no start and finish times, they would not be true; the sentence of the pause alone
            if (s.queue.blocked === 'pause') lines.splice(0, lines.length, s.pause ?? '');
            else if (s.queue.blocked === 'individual') lines.splice(0, lines.length, tr('farm.order.blocked_individual'));
            else if (s.queue.blocked) lines.unshift(tr(`farm.order.blocked_${s.queue.blocked}`));
            q.innerHTML = lines.filter(Boolean).map(esc).join('<br>');
        } else if (s.queue) {
            q.textContent = tr('farm.order.queue_finish', { time: duration(s.queue.finish_in) });
        } else if (s.stopped) {
            // the print stopped and waits for the farm's operator: no times, nothing that says it prints, the sentence alone
            q.textContent = s.stopped;
        }
        show(q, (!!s.queue && !s.giant) || !!s.stopped);
        // a paid parcel: where it goes, and the link to follow it once it has left
        const dest = $('farm-destination');
        if (dest) {
            dest.innerHTML = s.destination && !priced()
                ? `${esc(tr('farm.delivery.to'))} ${esc(s.destination)}${s.tracking_url ? ` · <a class="font-semibold text-action-dark underline" target="_blank" rel="noopener" href="${esc(s.tracking_url)}">${esc(tr('farm.delivery.track'))}</a>` : ''}`
                : '';
            show(dest, dest.innerHTML !== '');
        }
        show($('farm-cancel'), s.can_cancel);
        // from the payment on the same model can be ordered again with today's colours: a new order, straight away
        show($('farm-repeat'), !!s.repeatable);

        // the model in the colour that will print it; once paid, the chosen colour
        if (!s.choosing) viewer.setColor(s.color?.hex ?? null, s.color?.finish ?? null);
        // printed by parts: every part's own plate, side by side in its colour (the print STL is the first plate alone)
        const partUrls = s.by_parts ? (s.parts ?? []).map((p) => p.model_url ?? '') : [];
        const asParts = partUrls.length >= 2 && partUrls.every((u) => u !== '');
        // … and before the parts are prepared (the order waits for the customer's word, or its first slice runs): the
        // design's own pieces, so the motif shows in the colours chosen; the plain model when they cannot be had
        const piecesUrl = !asParts && !piecesOff && s.by_parts && (s.parts ?? []).length >= 2 && s.pieces_url ? s.pieces_url : null;
        const modelKey = asParts ? (s.one_plate ? '1 ' : '') + partUrls.join(' ') : piecesUrl ? `pieces ${piecesUrl}` : s.model_url;
        if (modelKey && modelKey !== shownModel) {
            shownModel = modelKey;
            shownSupports = '';
            if (asParts) {
                viewer.setSupports(null);
                const note = meshNote();
                loadParts(partUrls, !!s.one_plate, note.on).finally(note.end).then(({ geom: g, flags }) => { geom = g; partFlags = flags; viewer.setGeometry(g, 1, null); paintTones(); }).catch(() => { shownModel = ''; });
            } else if (piecesUrl) {
                viewer.setSupports(null);
                const note = meshNote();
                loadPieces(piecesUrl, (s.parts ?? []).map((p) => p.part), note.on).finally(note.end).then(({ geom: g, flags }) => { if (shownModel !== modelKey) return; geom = g; partFlags = flags; viewer.setGeometry(g, 1, null); paintTones(); })
                    .catch(() => { piecesOff = true; shownModel = ''; render(); });
            } else {
                partFlags = null;
                const note = meshNote();
                loadGeometryFromUrl(modelKey, note.on).finally(note.end).then((g) => { geom = cutForTones(g, (s.changes ?? []).map((x) => x.z)); viewer.setGeometry(geom, 1, null); viewer.setColor((s.choosing ? state.colors.find((x) => x.slot === picked)?.hex : s.color?.hex) ?? null); paintTones(); showSupports(); }).catch(() => { shownModel = ''; });
            }
        } else {
            showSupports();
        }
    };

    // the supports the slicer built, drawn as thin lines; the customer can hide them to see the piece alone
    const toggle = $<HTMLButtonElement>('farm-supports-toggle');
    const showSupports = (): void => {
        // a design shown turned over (face_down) is not in its print pose: the slicer's supports would hang in the air
        const url = state.face_down ? null : state.supports_url;
        show(toggle, !!url);
        if (!url) { if (shownSupports) { viewer.setSupports(null); shownSupports = ''; } return; }
        if (url === shownSupports || !shownModel || partFlags) return;      // the supports belong to the first plate alone
        shownSupports = url;
        fetch(url, { credentials: 'same-origin' }).then((r) => (r.ok ? r.arrayBuffer() : Promise.reject())).then((buf) => { if (shownSupports === url) viewer.setSupports(buf, supportsOn); }).catch(() => { shownSupports = ''; });
    };
    toggle?.addEventListener('click', () => {
        supportsOn = !supportsOn;
        viewer.showSupports(supportsOn);
        toggle.setAttribute('aria-pressed', String(supportsOn));
        toggle.textContent = tr(supportsOn ? 'farm.order.supports_hide' : 'farm.order.supports_show');
    });

    const poll = async (): Promise<void> => {
        window.clearTimeout(timer);
        if (state.final) return;
        try {
            const res = await fetch(cfg.routes.status, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (res.ok) { state = await res.json(); render(); }
        } catch { /* offline for a moment: try again */ }
        const fast = state.status === 'uploaded';
        const live = ['paid', 'queued', 'printing', 'stopped', 'sliced', 'awaiting_choices', 'done'].includes(state.status);
        // while it prints the page follows the camera: a new picture every 15 s
        if (fast || live) timer = window.setTimeout(poll, fast ? 2000 : state.status === 'printing' ? 15000 : ['sliced', 'awaiting_choices'].includes(state.status) ? 20000 : 8000);
    };

    document.querySelectorAll<HTMLElement>('#farm-presets [data-group] .seg').forEach((b) => b.addEventListener('click', () => {
        wanted[(b.parentElement as HTMLElement).dataset.group as 'quality' | 'strength' | 'supports'] = b.dataset.value!; render();
    }));
    $('farm-unit')?.addEventListener('change', (e) => { wanted.unit = (e.target as HTMLSelectElement).value; render(); });
    $('farm-copies')?.addEventListener('input', (e) => { const v = Number((e.target as HTMLInputElement).value); wanted.copies = Math.max(1, Math.min(64, Math.round(v) || 1)); render(); });
    // a painted 3MF that cannot print in colour: the same order in one colour, recalculated like any other change
    $('farm-one-color')?.addEventListener('click', () => { wanted.by_parts = false; ($('farm-presets') as HTMLFormElement | null)?.requestSubmit(); });
    $('farm-presets')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        // a slice of a small model is running: the choices made now are taken when it is done. A big model's slice is
        // started over with the new choices (the server drops the running one's result, docs/AL.md §11)
        if (state.status === 'uploaded' && !state.big) return;
        step('o_slice');
        // the page goes up to the model at the press, not only when the answer says a slice runs: a price the server
        // already knew comes back at once (no "running" in between) and the page stayed down (Roman, 28 Nov 2026)
        toStage();
        const btn = $<HTMLButtonElement>('farm-reslice');
        const recolor = $<HTMLButtonElement>('farm-recolor');
        const start = $<HTMLButtonElement>('farm-slice-start');
        const main = $<HTMLButtonElement>('farm-pay-btn');
        before = { total: printPrice(), printer: state.printer?.name ?? null, kind: kindOf(), minutes: state.minutes, settings: settingsKey() };
        // the request takes a moment: the buttons say so and cannot be pressed twice (the pay button too when it recalculates)
        [btn, recolor, start, main].forEach((b) => { if (b && (b !== main || b.dataset.again)) { b.disabled = true; b.dataset.label = b.textContent ?? ''; b.textContent = tr('farm.order.reslicing'); if (b === main) b.dataset.barLabel = tr('farm.order.reslicing'); } });
        show($('farm-error'), false);
        // the spools of the parts travel with the first colour: the server keeps them on its machine (20 Oct 2026, order 198)
        const r = await post(cfg.routes.reslice, { ...wanted, slot: resolved().slot, ...otherSlots() });
        [btn, recolor, start, main].forEach((b) => { if (b && b.dataset.label !== undefined) { b.disabled = false; b.textContent = b.dataset.label ?? ''; delete b.dataset.label; } });
        // a refusal is said in the card with the price; on a phone that card is above the choices, so it is brought into sight
        if (r.ok) { state = r.json as unknown as FarmState; picked = state.slot ?? null; wanted.by_parts = !!state.by_parts; pressed = true; render(); poll(); } else { before = null; const err = $('farm-error')!; err.textContent = String(r.json.message ?? ''); show(err, true); revealIfHidden(err); }
    });
    document.querySelectorAll<HTMLElement>('#farm-delivery .seg').forEach((b) => b.addEventListener('click', () => { delivery = b.dataset.value!; step('o_delivery', delivery); render(); }));
    $('farm-country')?.addEventListener('change', (e) => { country = (e.target as HTMLSelectElement).value; render(); });
    pointBox?.addEventListener('pickup:change', () => render());
    $('farm-address')?.addEventListener('input', () => render());
    $('farm-individual')?.addEventListener('input', () => render());
    $('farm-recolor')?.addEventListener('click', () => ($('farm-presets') as HTMLFormElement | null)?.requestSubmit());
    // "Spočítat přesnou cenu": the same request as a recalculation, the first one of a waiting big model
    $('farm-slice-start')?.addEventListener('click', () => ($('farm-presets') as HTMLFormElement | null)?.requestSubmit());
    // "Změnit" in the summary: back up to the colours, chosen only there
    $('farm-change-colors')?.addEventListener('click', (e) => { e.preventDefault(); revealIfHidden($('farm-material'), 'start'); });
    $('farm-terms')?.addEventListener('change', () => { step('o_terms'); render(); });
    $('farm-email')?.addEventListener('input', () => { step('o_email'); render(); });

    // the pay button (and the bar's, which presses it) before the order is complete: what is missing is said under it and in
    // the bar, and its field comes into sight with the focus, without the page jumping (docs/AO.md §5)
    const payBtn = $<HTMLButtonElement>('farm-pay-btn');
    const guide = (): boolean => {
        if (payBtn?.dataset.busy) return true;
        const b = payBlocker();
        if (!b) return false;
        step('o_blocked', b.el?.id || 'wait');
        say(b.text, true);
        const field = b.el && (b.el.matches('input, select, textarea, button') ? b.el : b.el.querySelector<HTMLElement>('button:not(.hidden), input:not([type=hidden]), select, textarea'));
        // the words make the bar taller: the field is brought into sight once the page knows the bar's new height
        // a box to tick comes with its sentence
        requestAnimationFrame(() => requestAnimationFrame(() => {
            if (!field) { revealIfHidden(b.el); return; }
            field.focus({ preventScroll: true });
            revealIfHidden(field.closest('label') ?? field);
        }));
        return true;
    };
    payBtn?.addEventListener('click', (e) => {
        // the button says "Přepočítat cenu": the recalculation at the click itself, before the browser checks the form's
        // required fields (an empty e-mail or an unticked box would stop the submit and nothing would happen)
        if (payBtn.dataset.again) { e.preventDefault(); ($('farm-presets') as HTMLFormElement | null)?.requestSubmit(); return; }
        if (payBtn.getAttribute('aria-disabled') === 'true') { e.preventDefault(); guide(); }
    });

    // an edit answers the refusal: the line under the button goes back to what is missing
    $('farm-pay')?.addEventListener('input', () => { refused = ''; });

    $('farm-pay')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = payBtn!;
        const form = e.target as HTMLFormElement;
        // the button says "Přepočítat cenu": the same recalculation as the buttons by the choices (farm-presets)
        if (btn.dataset.again) { ($('farm-presets') as HTMLFormElement | null)?.requestSubmit(); return; }
        if (guide()) return;   // Enter in a field of an order not complete yet
        step('o_pay');
        const address: Record<string, unknown> = { country };
        new FormData(form).forEach((v, k) => { const m = k.match(/^address\[(\w+)\]$/); if (m) address[m[1]] = String(v); });
        if (kind() === 'point') address.point = pointOf();
        const contact = delivery === 'individual' ? { name: contactVal('name'), phone: contactVal('phone'), email: contactEmailField()?.value.trim() ?? '' } : null;
        btn.dataset.busy = '1'; btn.setAttribute('aria-disabled', 'true'); btn.textContent = tr('farm.order.paying'); refused = ''; say(''); show($('farm-topup'), false);
        // short of credit: the gateway's page for what is missing; the webhook then pays the order with these very choices.
        // A guest has no credit and no right to POST /pay (it needs an account: a bare 401): always the checkout, which
        // refuses a free order with free_needs_account instead
        const r = await post(btn.dataset.need || cfg.guest ? cfg.routes.checkout : cfg.routes.pay, {
            slot: resolved().slot, change_slots: changes, part_slots: resolved().part_slots, delivery, terms: ($('farm-terms') as HTMLInputElement).checked, expected_total: total(),
            video_consent: ($('farm-video-consent') as HTMLInputElement | null)?.checked ?? false,
            // the terms agreed by the button in Maty's talk (maty_order.ts): where, and the version of the wording agreed to
            ...($('farm-terms')?.dataset.via === 'maty' && ($('farm-terms') as HTMLInputElement).checked ? { terms_via: 'maty', terms_version: $('farm-terms')!.dataset.version ?? null } : {}),
            note: (form.elements.namedItem('note') as HTMLTextAreaElement).value, address: kind() ? address : contact,
            // a guest: the e-mail the account is made for when the bank confirms the payment
            ...(cfg.guest ? { email: ($('farm-email') as HTMLInputElement | null)?.value.trim() ?? '' } : {}),
        });
        if (r.ok && r.json.checkout_url) { window.location.href = String(r.json.checkout_url); return; }
        delete btn.dataset.busy;
        // paid from credit: the choices give way to the order's state, which is brought into sight instead of the page's end
        if (r.ok) { state = r.json as unknown as FarmState; render(); revealIfHidden($('farm-card')); poll(); return; }
        // not signed in (a session that ran out, a guest's order that needs an account): never silent, the way in is shown
        if (r.status === 401 || r.json.error === 'free_needs_account') signinNeeded = true;
        refused = r.status === 401 ? tr('farm.order.signin_needed') : String(r.json.message ?? (r.json.errors ? Object.values(r.json.errors as Record<string, string[]>)[0][0] : ''));
        say(refused, true);
        if (r.status === 402 && r.json.topup_url) { const a = $<HTMLAnchorElement>('farm-topup')!; a.href = String(r.json.topup_url); show(a, true); }
        quoted = null;   // whatever went wrong, the price is asked again
        if (r.json.error === 'price_changed' || r.json.error === 'color_gone' || r.json.error === 'filament_low') await poll();
        render();
    });

    // the discount code (docs/AT.md): the field only sends the code; the price with it is the server's (the answer is the order's state)
    const promoBox = $('farm-promo');
    const promoMsg = $('farm-promo-msg');
    let promoSaid: { text: string; ok: boolean } | null = null;
    const promoSay = (text: string, ok: boolean): void => { promoSaid = text ? { text, ok } : null; renderPromo(); };
    const renderPromo = (): void => {
        if (!promoBox || !state.promo) return;
        const input = $<HTMLInputElement>('farm-promo-code')!;
        const code = state.promo.code;
        const open = priced() && state.promo.editable;
        show(promoBox, open || !!code);
        input.disabled = !open || !!code;
        if (code && document.activeElement !== input) input.value = code;
        show($('farm-promo-apply'), open && !code);
        show($('farm-promo-remove'), open && !!code);
        const off = priceNow()?.discount;
        // what is said: the server's refusal of the last try, else why a code on the order takes nothing, else what it takes
        const text = promoSaid?.text ?? (state.promo.problem ?? (code && state.promo.applied && off ? `${tr('farm.promo.applied', { code })} ${tr('farm.promo.line', { code })}: −${money(off)}` : ''));
        if (promoMsg) { promoMsg.textContent = text; show(promoMsg, text !== ''); promoMsg.classList.toggle('text-red-700', !!promoSaid && !promoSaid.ok || (!promoSaid && !!state.promo.problem)); promoMsg.classList.toggle('text-ok', !!text && !(!!promoSaid && !promoSaid.ok) && !(!promoSaid && !!state.promo.problem)); }
    };
    const sendPromo = async (code: string): Promise<void> => {
        const r = await post(cfg.routes.promo, { code });
        if (r.ok) { state = r.json as unknown as FarmState; quoted = null; promoSaid = null; render(); return; }
        promoSay(String(r.json.message ?? (r.json.errors ? Object.values(r.json.errors as Record<string, string[]>)[0][0] : '')), false);
    };
    $('farm-promo-apply')?.addEventListener('click', () => { const v = ($('farm-promo-code') as HTMLInputElement).value.trim(); if (v === '') { promoSay(tr('farm.promo.empty'), false); return; } void sendPromo(v); });
    $('farm-promo-remove')?.addEventListener('click', () => { ($('farm-promo-code') as HTMLInputElement).value = ''; void sendPromo(''); });
    $('farm-promo-code')?.addEventListener('keydown', (e) => { if ((e as KeyboardEvent).key === 'Enter') { e.preventDefault(); $('farm-promo-apply')?.click(); } });

    $('farm-cancel')?.addEventListener('click', async () => {
        const keep = state.status === 'printing' ? state.cancel_keep : null;
        if (!window.confirm(keep !== null ? tr('farm.order.cancel_running_confirm', { amount: money(keep) }) : tr('farm.order.cancel_confirm'))) return;
        const r = await post(cfg.routes.cancel, {});
        if (r.ok) { state = r.json as unknown as FarmState; render(); } else { const err = $('farm-error')!; err.textContent = String(r.json.message ?? ''); show(err, true); }
    });

    render();
    poll();
}

/**
 * Admin "Printers and queue". Every button used to post a form and come back through a redirect, which reloaded the
 * page and threw the operator to the top. Now the form posts over fetch, the answer pops up as a toast for a moment
 * and the cards are redrawn in place from a fresh copy of the page - the scroll position never moves. The same
 * in-place redraw replaces the meta refresh (kept in <noscript>).
 */
export function bootFarmDashboard(): void {
    const box = $('farm-dashboard');
    if (!box) return;
    const toast = $('farm-toast');
    let hideAt: number | undefined;
    const say = (text: string, ok: boolean): void => {
        const pill = toast?.firstElementChild as HTMLElement | null;
        if (!toast || !pill) return;
        pill.textContent = text;
        pill.classList.toggle('bg-red-700', !ok);
        pill.classList.toggle('bg-slate-900', ok);
        toast.classList.remove('opacity-0');
        window.clearTimeout(hideAt);
        hideAt = window.setTimeout(() => toast.classList.add('opacity-0'), 3500);
    };

    let posting = false;
    const refresh = async (): Promise<void> => {
        // not under the operator's hands: a request in flight, a menu being chosen, or a tab nobody looks at
        const a = document.activeElement;
        if (posting || document.hidden || (a && box.contains(a) && /^(SELECT|INPUT|TEXTAREA)$/.test(a.tagName))) return;
        try {
            const r = await fetch(box.dataset.refresh!, { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' });
            if (!r.ok) return;
            const fresh = new DOMParser().parseFromString(await r.text(), 'text/html').getElementById('farm-dashboard');
            if (fresh) box.innerHTML = fresh.innerHTML;
        } catch {
            // offline for a moment: the next tick tries again
        }
    };
    window.setInterval(() => void refresh(), Number(box.dataset.every || '30') * 1000);

    box.addEventListener('submit', async (e) => {
        const form = e.target as HTMLFormElement;
        if (!form.matches('form[data-ajax]')) return;
        e.preventDefault();
        const submitter = e.submitter as HTMLButtonElement | null;
        const body = new FormData(form);
        if (submitter?.name) body.append(submitter.name, submitter.value);
        // only the buttons that were live get locked while the request runs (a server-disabled one stays disabled)
        const live = Array.from(form.querySelectorAll<HTMLButtonElement>('button')).filter((b) => !b.disabled);
        live.forEach((b) => { b.disabled = true; });
        posting = true;
        try {
            const r = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, credentials: 'same-origin' });
            const data = (await r.json().catch(() => null)) as { ok?: boolean; message?: string } | null;
            say(data?.message || box.dataset.error || '', r.ok && data?.ok === true);
        } catch {
            say(box.dataset.error || '', false);
        } finally {
            posting = false;
            live.forEach((b) => { b.disabled = false; });
        }
        void refresh();
    });
}
