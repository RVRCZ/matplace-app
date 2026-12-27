/**
 * The one page every tool lives on (resources/views/tools/page.blade.php). What all tools share is here: the viewer
 * with its views, x-ray, spread view, print bed and picking; the status line; the main action and the download menu;
 * warnings shown in the section they belong to; the marked step as the panel scrolls;
 * undo / redo and the settings kept in this browser. What differs is the input of each tool: a text, a file,
 * a photo. That part is a module (param.ts, relief.ts, mold.ts, repair.ts, check.ts, figure.ts) handed this Stage.
 */
import { visitorCountry } from '../site/visitor_country';
import { fitWindow, flash, revealIfHidden } from '../site/sticky';
import { BoxGeometry, BufferGeometry, Matrix4 } from 'three';
import { Viewer, Region, FacePaint, Piece, ViewName } from './viewer';
import type { RoughConfig, Profile } from './rough';
import { initPalette, PalettePayload } from './colors';
import { initArtwork } from './artwork';
import { bootParam } from './param';
import { bootRelief } from './relief';
import { bootMoldPage } from './mold';
import { bootRepairPage } from './repair';
import { bootCheckPage } from './check';
import { bootFigure } from './figure';
import { bootPart } from './part';
import { bootGiant } from './giant';
import { bootTrophy } from './trophy';
import { bootArt } from './art';
import { bootEdit } from './edit';
import { bootMap } from './map';
import { bootPaint } from './paint';
import { FileInfo } from './api';
import { loadGeometryFromUrl } from './loaders';
import { startParticles, viewerBox, type Particles } from './particles';
import { loadColoredModel, previewFit } from './color_model';
import { preloadIntake, showUnderstood, IntakePayload } from './intake_preload';

export interface ToolCfg {
    tool: string; module: string; locale: string; next: 'inquiry' | 'farm' | 'download'; home: string; files: string; tools: string; zip: string; shared?: string;
    bed: { x: number; y: number; z: number; margin: number };
    standardBed?: { x: number; y: number; z: number };
    colors: PalettePayload;
    price: PriceConfig | null;
    artwork: { upload: string; library: string; mine: string; file: string };
    i18n: Record<string, unknown>;
    /** the picture-upload window opens on this tool (imgwindow.ts); clean = the server can redraw a photo (AI_CLEAN_ARTWORK) */
    imgwin?: { clean: boolean; clean_url: string; max_mb: number } | null;
    intake?: IntakePayload | null;   // opened from the home page's router: the photo and the parameters to start with (docs/AN.md §22)
    /** the main button makes the farm order itself and opens its page, the calculation left out (Stage.leave, docs/AN.md §26); null = the calculation as before */
    order?: { store: string; busy: string; max_copies: number } | null;
    /** a closed farm for a visitor who is not an admin (App\Support\PricesShown, docs/AL.md §23.9): the page has no main button
     *  (#tool-go) and no phone bar, the download is the way on; nothing a module does to the button can bring it back */
    closed?: boolean;
}
export interface PriceConfig { rough: RoughConfig; orientation_profiles: Profile[]; round_to: number; materials: { code: string; density: number }[]; default_material?: string; max_colors?: number }
export type MenuItem = { heading: string } | { label: string; hint?: string; icon?: string; href?: string; download?: string; run?: () => void | Promise<void> };
export interface PriceOptions { material?: string; quantity?: number; vase?: boolean; infill?: number; supports?: boolean; subText?: (grams: number, time: string, qty: number) => string }
/** `plain`: a solid in one filament colour whatever its shape (a designed part): no plate gradient, no sculpture bronze */
export interface Shown { scale?: number; kind?: string | null; regions?: Region[] | null; faces?: FacePaint | null; pieces?: Piece[] | null; plain?: boolean; flat?: boolean }
export interface Status { bbox: { x: number; y: number; z: number } | null; pieces?: number; colors?: number; each?: number[][]; extra?: string[] }
type Replace = Record<string, string | number>;

const icon = (name: string, cls = 'h-4 w-4'): string => `<svg class="${cls} shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#i-${name}"/></svg>`;
const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));

export class Stage {
    readonly viewer: Viewer;
    readonly nf: Intl.NumberFormat;
    private plural: Intl.PluralRules;
    private first = true;
    private goAction: (() => void | Promise<void>) | null = null;
    private goHref: string | null = null;
    private againAction: (() => void | Promise<void>) | null = null;
    private history: { stack: string[]; at: number; io: TrackIo } | null = null;

    constructor(readonly cfg: ToolCfg, canvas: HTMLCanvasElement) {
        this.nf = new Intl.NumberFormat(cfg.locale, { maximumFractionDigits: 1 });
        this.plural = new Intl.PluralRules(cfg.locale);
        this.viewer = new Viewer(canvas);
        initPalette(cfg.colors, this.t, (cfg.i18n['farm.finish'] ?? {}) as Record<string, string>);
        initArtwork(cfg.artwork, this.t);
        this.toolbar();
        this.menu();
        this.emptyTakesFile();
        this.spy();
        this.el('tool-go').addEventListener('click', () => { if (this.goHref) void this.leave(this.ordered(this.goHref)); else void this.goAction?.(); });
        this.shippingLine();
        // the second action (secondary(): the card's button beside the main one)
        document.addEventListener('click', (e) => { if ((e.target as HTMLElement).closest('[data-again]')) void this.againAction?.(); });
        // a phone has one button in its bar (Roman, 28 Nov 2026: two buttons and the line why took most of the screen): while
        // the design was changed after the model it is that change ("Použít změny" / "Přegenerovat"), else the way on
        document.querySelector('[data-action-bar][data-for="tool-go"]')?.addEventListener('click', (e) => {
            if (!this.againAction || !(e.target as HTMLElement).closest('[data-bar-button]')) return;
            e.stopPropagation();
            void this.againAction();
        }, true);
        // a row with a colour swatch (class tool-swatch-row): the whole row opens the colour window, not the small circle
        // alone – people click the words "pick a colour". The row's other buttons (move, join) keep their own work.
        document.addEventListener('click', (e) => {
            const at = e.target as HTMLElement;
            const row = at.closest<HTMLElement>('.tool-swatch-row');
            if (!row || at.closest('button, a, input, select, label')) return;
            row.querySelector<HTMLElement>('.tool-swatch')?.click();
        });
    }

    /** A text of the page (lang/<locale>/toolpage.php), with :name placeholders filled in. */
    t = (key: string, replace: Replace = {}): string => {
        const text = this.cfg.i18n[key];
        return Object.entries(replace).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), typeof text === 'string' ? text : key);
    };

    el<T extends HTMLElement>(id: string): T { return (document.getElementById(id) ?? this.stub(id)) as T; }

    /** The main button and its label where the page has none (a closed farm, cfg.closed): a detached element, so a module that
     *  relabels or switches the button changes nothing on the page and nothing breaks. Every other missing id stays null. */
    private stubs = new Map<string, HTMLElement>();
    private stub(id: string): HTMLElement | null {
        if (id !== 'tool-go' && id !== 'tool-go-label') return null;
        let el = this.stubs.get(id);
        if (!el) { el = document.createElement(id === 'tool-go' ? 'button' : 'span'); this.stubs.set(id, el); }
        return el;
    }

    /** "2 díly", "5 dílů": the form of the word the number asks for. */
    count(key: string, n: number): string {
        const rule = this.plural.select(n);
        const form = rule === 'one' ? 'one' : rule === 'few' ? 'few' : 'other';
        return this.t(`${key}.${form}`, { n });
    }

    // ── the viewer ──────────────────────────────────────────────────────────────────────────────────

    /** Shows a model; from the second one on the visitor's own view is kept (numbers change, the camera does not jump). */
    show(geom: BufferGeometry, o: Shown = {}): void {
        this.viewer.setGeometry(geom, o.scale ?? 1, o.kind ?? null, o.regions ?? null, o.faces ?? null, o.plain ?? false, o.flat ?? false);
        this.viewer.setPieces(o.pieces ?? null);
        // the bed comes with the first model: under an empty viewer it would be a stray line across the picture
        if (this.first) { this.first = false; this.viewer.keepView(true); if (this.el('tool-bed').getAttribute('aria-pressed') === 'true') this.viewer.setBed({ x: this.cfg.bed.x, y: this.cfg.bed.y, margin: this.cfg.bed.margin }); }
        this.el('tool-empty').classList.add('hidden');
        this.shows++;
        const many = this.viewer.getPieces().length > 1;
        const wrap = this.el('tool-spread-wrap');
        wrap.classList.toggle('hidden', !many); wrap.classList.toggle('flex', many);
        const spread = this.el<HTMLInputElement>('tool-spread');
        if (!many) spread.value = '0'; else if (spread.value !== '0') this.viewer.setSpread(Number(spread.value) / 100);
    }

    private toolbar(): void {
        // under lg the bar is folded under one button (the CSS hides #tool-viewbar until it is open)
        const fold = this.el('tool-view-toggle'); const bar = this.el('tool-viewbar');
        fold.addEventListener('click', () => { const on = !bar.hasAttribute('data-open'); bar.toggleAttribute('data-open', on); fold.setAttribute('aria-expanded', on ? 'true' : 'false'); });
        const views = this.el('tool-views');
        // the pressed button, and the same cube on the folded bar's button
        const pressed = (view: string): void => {
            views.querySelectorAll('[data-view]').forEach((o) => o.setAttribute('aria-pressed', (o as HTMLElement).dataset.view === view ? 'true' : 'false'));
            fold.querySelector('[data-view-now] use')?.setAttribute('href', `#i-view-${view}`);
        };
        views.querySelectorAll<HTMLButtonElement>('[data-view]').forEach((b) => b.addEventListener('click', () => {
            this.viewer.setView(b.dataset.view as ViewName);
            pressed(b.dataset.view as string);
        }));
        this.el('tool-fit').addEventListener('click', () => {
            this.viewer.fitView();
            pressed('iso');
        });
        const toggle = (id: string, set: (on: boolean) => void): void => {
            const b = this.el(id);
            b.addEventListener('click', () => { const on = b.getAttribute('aria-pressed') !== 'true'; b.setAttribute('aria-pressed', on ? 'true' : 'false'); set(on); });
        };
        toggle('tool-xray', (on) => this.viewer.setXray(on));
        toggle('tool-bed', (on) => this.viewer.setBed(on ? { x: this.cfg.bed.x, y: this.cfg.bed.y, margin: this.cfg.bed.margin } : null));
        this.el<HTMLInputElement>('tool-spread').addEventListener('input', (e) => this.viewer.setSpread(Number((e.target as HTMLInputElement).value) / 100));
    }

    /**
     * The model on the stage no longer matches the form (a required text was emptied): it fades with its numbers and
     * cannot be downloaded or taken on, until the form is whole again.
     */
    stale(on: boolean): void {
        const stage = this.el('tool-stage');
        if (stage.hasAttribute('data-stale') === on) return;
        stage.toggleAttribute('data-stale', on);
        const dl = this.el<HTMLButtonElement>('tool-download');
        dl.disabled = on || this.el('tool-download-menu').childElementCount === 0;
    }

    /**
     * A model made after a wait (a photo tool): on a phone the stage is above the form, so the page goes up to the
     * model and the way on; on lg both are in view and the panel moves on to its last step.
     */
    revealResult(): void {
        if (!this.revealStage()) this.reveal('print');
    }

    /**
     * On a phone (under lg) the viewer is above the options: the page goes up to the model being made or shown when it is
     * out of sight (Roman, 28 Nov 2026: "the picture should come up to the animation"; it only got a ring before, docs/AN.md
     * §18), and the card gets the ring. A model already on show stays at the top anyway (app.css #tool-viewer-card), so
     * nothing moves then. False on lg, where both are in view.
     */
    revealStage(): boolean {
        if (window.matchMedia('(min-width: 64rem)').matches) return false;
        const card = this.el('tool-viewer-card');
        revealIfHidden(card, 'start');
        flash(card);
        return true;
    }

    /** The empty viewer of a tool that takes a model: a file dropped on it goes into the panel's field (a tap is the label's). */
    private emptyTakesFile(): void {
        const zone = document.querySelector<HTMLElement>('#tool-empty[data-file-for]');
        const input = zone ? document.getElementById(zone.dataset.fileFor!) as HTMLInputElement | null : null;
        if (!zone || !input) return;
        zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('border-ink'); });
        zone.addEventListener('dragleave', () => zone.classList.remove('border-ink'));
        zone.addEventListener('drop', (e) => {
            e.preventDefault(); zone.classList.remove('border-ink');
            const f = e.dataTransfer?.files?.[0];
            if (!f) return;
            const dt = new DataTransfer(); dt.items.add(f); input.files = dt.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }

    /** How long a job may show only the small badge before the whole show of dots takes over (docs/AN.md §29). */
    static readonly LONG_MS = 4000;
    private busyOn = false;
    private busyTimer = 0;
    private busyDots: Particles | null = null;
    private busyFrom = { empty: false, shows: 0 };       // how the viewer stood when the dots began
    private shows = 0;                                   // models shown so far

    /**
     * The spinner over the model; `text` says what is going on, larger (the bust's printable model being made under its colours).
     *
     * `long`: the work is a job that can take a while (a model computed by the server, an upload, a save), not a note beside a
     * model that stays in view. Then the badge is only its first moments: after LONG_MS, or at once with 'now', the viewer
     * shows the logo of dots with the same words (resources/js/calc/particles.ts), as the generation of a bust does. The
     * dots end with the work; when they began over an empty viewer and no model came, the empty viewer (the window for a
     * file, the hint) comes back as it was.
     */
    busy(on: boolean, text?: string, long: boolean | 'now' = false): void {
        const b = this.el('tool-busy');
        b.classList.toggle('hidden', !on); b.classList.toggle('flex', on);
        const label = b.querySelector<HTMLElement>('[data-busy-text]');
        if (label) label.textContent = on && text ? text : (label.dataset.default ?? '');
        const loud = on && !!text;
        b.classList.toggle('text-sm', loud); b.classList.toggle('font-medium', loud); b.classList.toggle('text-ink', loud);
        b.classList.toggle('px-4', loud); b.classList.toggle('py-2', loud); b.classList.toggle('text-xs', !loud);

        this.busyOn = on;
        window.clearTimeout(this.busyTimer);
        if (on && (long || this.busyDots)) {
            const words = text || label?.dataset.default || '';
            const start = (): void => {
                const box = viewerBox();
                if (!this.busyOn || !box) return;
                if (!this.busyDots) {
                    this.busyFrom = { empty: !this.el('tool-empty').classList.contains('hidden'), shows: this.shows };
                    this.busyDots = startParticles(box);
                }
                this.busyDots.say(words);
            };
            if (this.busyDots || long === 'now') start(); else this.busyTimer = window.setTimeout(start, Stage.LONG_MS);
        } else if (!on && this.busyDots) {
            const dots = this.busyDots;
            this.busyDots = null;
            void (this.busyFrom.empty && this.shows === this.busyFrom.shows ? dots.fail() : dots.finish());
        }
    }

    error(message: string | null): void {
        const el = this.el('tool-error');
        el.textContent = message ?? '';
        el.classList.toggle('hidden', !message);
    }

    // ── the status line ─────────────────────────────────────────────────────────────────────────────

    /**
     * "97,8 × 143 × 4,4 mm · 2 díly · 2 barvy · vejde se na 250 mm", or in red what does not fit and by how much.
     * `each`: the sizes of the separately printed pieces: what has to fit the bed is every piece alone.
     */
    status(s: Status | null): void {
        const largePrint = this.cfg.standardBed ? document.getElementById('pet-large-print') : null;
        if (largePrint) largePrint.hidden = true;
        const el = this.el('tool-status');
        if (!s?.bbox) { el.innerHTML = `<span class="text-muted">${esc(this.t('toolpage.status.empty'))}</span>`; this.viewer.checkBed(true); return; }
        const dims = `${[s.bbox.x, s.bbox.y, s.bbox.z].map((v) => this.nf.format(v)).join(' × ')} mm`;
        const bits = [`<span class="font-medium">${esc(dims)}</span>`];
        if ((s.pieces ?? 0) > 1) bits.push(esc(this.count('toolpage.status.parts', s.pieces!)));
        if ((s.colors ?? 0) > 1) bits.push(esc(this.count('toolpage.status.colors', s.colors!)));
        (s.extra ?? []).forEach((x) => bits.push(esc(x)));
        const bed = this.cfg.bed;
        const pieces = s.each?.length ? s.each : [[s.bbox.x, s.bbox.y, s.bbox.z]];
        const oversized = (area: { x: number; y: number; z: number }): number => {
            const usable = [area.x - 2 * bed.margin, area.y - 2 * bed.margin].sort((a, b) => b - a);
            let worst = 0;
            pieces.forEach(([x, y, z]) => {
                const flat = [x, y].sort((a, b) => b - a);
                if (flat[0] > usable[0] + 0.05) worst = Math.max(worst, flat[0]);
                if (flat[1] > usable[1] + 0.05) worst = Math.max(worst, flat[1]);
                if (z > area.z + 0.05) worst = Math.max(worst, z);
            });
            return worst;
        };
        const worst = oversized(bed);
        if (largePrint && this.cfg.standardBed && !worst) largePrint.hidden = !oversized(this.cfg.standardBed);
        // the viewer paints red what hangs over the bed only when the line below says so too
        this.viewer.checkBed(worst > 0);
        const size = `${this.nf.format(bed.x)} × ${this.nf.format(bed.y)}`;
        bits.push(worst
            ? `<span class="inline-flex items-center gap-1 font-medium text-danger" title="${esc(this.t('toolpage.status.nofit.hint', { bed: size }))}">${icon('triangle-alert', 'h-3.5 w-3.5')}${esc(this.t('toolpage.status.nofit', { mm: this.nf.format(worst) }))}</span>`
            : `<span class="inline-flex items-center gap-1 text-ok">${icon('check', 'h-3.5 w-3.5')}${esc(this.t('toolpage.status.fits', { bed: this.nf.format(Math.min(bed.x, bed.y)) }))}</span>`);
        el.innerHTML = bits.join('<span class="text-line" aria-hidden="true">·</span>');
    }

    /** One more line in the status row for a moment: which piece was picked. */
    note(text: string | null): void {
        const el = this.el('tool-status');
        el.querySelector('[data-note]')?.remove();
        if (!text) return;
        el.insertAdjacentHTML('beforeend', `<span data-note class="ml-auto rounded-full bg-slate-100 px-2 py-0.5 text-xs">${esc(text)}</span>`);
    }

    // ── what the calculator opens with ──────────────────────────────────────────────────────────────

    /** The material picked in the last step of the page (the default one on a page without that step). */
    material(): string {
        const picked = (document.getElementById('param-material') as HTMLSelectElement | null)?.value;
        return picked || this.cfg.price?.default_material || this.cfg.price?.materials[0]?.code || 'PLA';
    }

    /** How many pieces the last step of the page asks for: 1 to 1000. */
    quantity(): number {
        return Math.max(1, Math.min(1000, Math.round(Number((document.getElementById('param-qty') as HTMLInputElement | null)?.value) || 1)));
    }

    /**
     * An address of the calculator opening a file made here (…?open=<file>) with the material and the number of pieces
     * of this page added; any other address as it is. Asked at the moment of the click: what was picked after the model
     * was made counts too.
     */
    ordered(url: string): string {
        const u = new URL(url, location.href);
        if (!u.searchParams.has('open')) return url;
        if (!u.searchParams.has('material')) u.searchParams.set('material', this.material());
        if (!u.searchParams.has('quantity')) u.searchParams.set('quantity', String(this.quantity()));
        return u.toString();
    }

    /**
     * The way on with a finished model file: every tool leaves through here (the main button's link, and the modules
     * that save their design first: param, art, paint). `url` is the calculator opening the file (…?open=<file>…).
     *
     * Where the page goes straight to the order (cfg.order: the farm is offered, orders wait for the customer's word,
     * the tool is public; docs/AN.md §26) the order is made here – the file, the number of pieces and the kind of plastic
     * of this page, what the calculator's own button would send for it – and its page opens, waiting for the choices;
     * nothing is sliced, ordered or paid by that. A download (…&download=1) and every page without cfg.order go to the
     * calculator as before. So does an order that could not be made (the farm closed meanwhile, a guest's limit, a
     * refusal, the file not ready, the network): the calculator opens the very same file and says the reason next to
     * its own button (farm.ts bootFarmCta reads it) – never a dead end, never a lost design.
     *
     * `idle`: the button's label to go back to when the visitor returns with the browser's back button (a module that
     * changed it to "creating…" before calling).
     */
    /** The size the order is made in, as a factor of the file's own (a figure resized on its page after it was made). */
    orderScale(k: number): void { this.scaleForOrder = Math.abs(k - 1) < 0.005 ? 1 : k; }

    private scaleForOrder = 1;

    /** a generated model's painted twin (FileInfo.print_uuid) → the model itself, to go on with when the twin failed */
    private plainOf = new Map<string, string>();

    /**
     * Asked on the way to the order with the file about to be ordered: a module may name another file instead (a statuette's
     * twin in the colour picked under its preview, print_look.ts). Any failure leaves the file as it was.
     */
    beforeLeave: ((uuid: string) => Promise<string>) | null = null;

    async leave(url: string, idle?: string, tries = 40): Promise<void> {
        const u = new URL(url, location.href);
        let uuid0 = u.searchParams.get('open');
        const o = this.cfg.order;
        if (!o || !uuid0 || u.searchParams.has('download')) { location.href = url; return; }
        const b = this.el<HTMLButtonElement>('tool-go');
        const label = this.el('tool-go-label');
        const was = idle ?? label.textContent ?? '';
        b.disabled = true; b.setAttribute('aria-busy', 'true'); label.textContent = o.busy;
        // back from the next page out of the browser's cache: the button works again
        window.addEventListener('pageshow', (e) => { if (e.persisted) { b.disabled = false; b.removeAttribute('aria-busy'); label.textContent = was; } }, { once: true });
        let why = '';
        if (this.beforeLeave) {
            const other = await this.beforeLeave(uuid0).catch(() => uuid0);
            if (other && other !== uuid0) {
                const plain = this.plainOf.get(uuid0);
                if (plain) this.plainOf.set(other, plain);
                uuid0 = other;
                u.searchParams.set('open', other);
                url = u.toString();
            }
        }
        let uuid = uuid0;
        try {
            // the file is processed after it is saved (seconds): the order takes a ready one. A generated model's painted
            // twin (its figure, base and name in colours) is written after it: waited for longer, and when it could not
            // be made the model goes on as it is, in one colour
            const plain = this.plainOf.get(uuid0);
            // (`tries`: a file made just now that takes longer to process, the colour file of a map)
            let info = await this.untilReady(await this.fetchFile(uuid0), plain ? 120 : tries);
            if (plain && info.status !== 'ready') {
                uuid = plain;
                u.searchParams.set('open', plain);
                url = u.toString();
                info = await this.untilReady(await this.fetchFile(plain), 40);
            }
            if (info.status === 'ready') {
                const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
                const res = await fetch(o.store, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ file: uuid, copies: Math.min(this.quantity(), o.max_copies), material: u.searchParams.get('material') ?? this.material(), from: 'tool', ...(this.scaleForOrder !== 1 ? { scale: Math.round(this.scaleForOrder * 1000) / 1000 } : {}) }) });
                const json = await res.json().catch(() => ({})) as { url?: string; message?: string };
                if (res.ok && json.url) { location.href = json.url; return; }
                why = json.message ?? '';
            }
        } catch { /* offline for a moment: the calculator tries on its own */ }
        try { if (why) sessionStorage.setItem('mp_order_refused', why); } catch { /* private mode: the calculator opens without the reason */ }
        location.href = url;
    }

    /**
     * Was the rough price of the model. The tool pages show no estimate any more (Roman, 16 Oct 2026: the price shows
     * first in the calculation); kept as a no-op for the modules that still call it (param.ts).
     */
    price(_c: PriceConfig, _g: { volume_mm3: number; area_mm2: number | null } | null, _o: PriceOptions = {}): void { /* no estimate on the tool page */ }

    /**
     * The line of delivery under the main button (tools/page.blade.php #tool-go-shipping) is written for Czechia; a visitor from
     * another country gets the price to it, one from where we do not deliver is told so before an order is made. The phone's bar
     * mirrors the line as its second line (components/action-bar `sub`).
     */
    private shippingLine(): void {
        const line = document.getElementById('tool-go-shipping');
        const country = visitorCountry();
        if (!line || !country || country === 'CZ') return;
        let to: [string, string] | undefined;
        try { to = (JSON.parse(line.dataset.countries ?? '{}') as Record<string, [string, string]>)[country]; } catch { return; }
        const from = to ? (line.dataset.to ?? '').replace(':country', to[0]).replace(':price', to[1]) : '';
        if (to) line.textContent = (line.textContent ?? '').replace(line.dataset.from ?? '', from);
        else line.textContent = line.dataset.elsewhere ?? '';
        line.dataset.from = from;
    }

    /** The main action: one orange button on the page. A link (a finished model) or a function (save the design first). */
    go(o: { label?: string; href?: string | null; run?: (() => void | Promise<void>) | null; disabled?: boolean }): void {
        const b = this.el<HTMLButtonElement>('tool-go');
        if (o.label !== undefined) this.el('tool-go-label').textContent = o.label;
        if (o.href !== undefined) this.goHref = o.href;
        if (o.run !== undefined) this.goAction = o.run;
        if (o.disabled !== undefined) b.disabled = o.disabled;
    }

    /**
     * A second action beside the main one, with the line that says why it is there (the card and the phone's bar both
     * have it, data-again / data-again-why); `null` takes it away. The main button stays as it is; the phone's bar, which has
     * room for one button, shows this one in its place while it is there (data-bar-label, read by site/sticky.ts).
     */
    secondary(o: { label: string; why: string; run: () => void | Promise<void> } | null): void {
        this.againAction = o?.run ?? null;
        const go = this.el('tool-go');
        if (o) go.dataset.barLabel = o.label; else delete go.dataset.barLabel;
        document.querySelectorAll<HTMLElement>('[data-again]').forEach((b) => { b.hidden = !o; if (o) b.textContent = o.label; });
        document.querySelectorAll<HTMLElement>('[data-again-why]').forEach((p) => { p.hidden = !o; if (o) p.textContent = o.why; });
    }

    // ── the download menu ───────────────────────────────────────────────────────────────────────────

    private menu(): void {
        const b = this.el<HTMLButtonElement>('tool-download'); const m = this.el('tool-download-menu');
        const open = (on: boolean): void => { m.classList.toggle('hidden', !on); b.setAttribute('aria-expanded', on ? 'true' : 'false'); };
        b.addEventListener('click', (e) => { e.stopPropagation(); open(m.classList.contains('hidden')); });
        document.addEventListener('click', (e) => { if (!m.contains(e.target as Node)) open(false); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') open(false); });
        m.addEventListener('click', () => open(false));
    }

    /** What can be downloaded, the slicer project with colours first; an empty list switches the button off. */
    /** A generated model and a guest (DownloadGate): the links then open the registration, so they must not save its page as a file. */
    private gated = false;
    gate(on: boolean): void { this.gated = on; }

    downloads(items: MenuItem[]): void {
        const b = this.el<HTMLButtonElement>('tool-download'); const m = this.el('tool-download-menu');
        b.disabled = items.length === 0 || this.el('tool-stage').hasAttribute('data-stale');
        m.innerHTML = '';
        items.forEach((item) => {
            if ('heading' in item) { m.insertAdjacentHTML('beforeend', `<div class="px-3 pb-1 pt-2 text-xs font-medium uppercase tracking-wide text-muted">${esc(item.heading)}</div>`); return; }
            const row = document.createElement(item.href ? 'a' : 'button') as HTMLAnchorElement & HTMLButtonElement;
            row.className = 'tool-menu-item'; row.setAttribute('role', 'menuitem');
            if (item.href) {
                row.href = item.href; if (item.download && !this.gated) row.setAttribute('download', item.download); row.dataset.track = 'download';
                // a project for a slicer opens in the calculator: with the material and the number of pieces as they are now
                row.addEventListener('click', () => { row.href = this.ordered(item.href!); });
            } else row.type = 'button';
            row.innerHTML = `${icon(item.icon ?? 'download', 'mt-0.5 h-4 w-4')}<span><span class="block font-medium">${esc(item.label)}</span>${item.hint ? `<span class="block text-xs text-muted">${esc(item.hint)}</span>` : ''}</span>`;
            if (item.run) row.addEventListener('click', async () => { row.setAttribute('disabled', ''); try { await item.run!(); } catch { this.error(this.t('toolpage.download.failed')); } finally { row.removeAttribute('disabled'); } });
            m.appendChild(row);
        });
    }

    /** Hands the browser a file made on the fly. */
    save(blob: Blob, name: string): void {
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url; a.download = name;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 5000);
    }

    /** The usual downloads of a finished model file: the project for a slicer, the STL, its parts. */
    fileDownloads(file: FileInfo, partLabel: (part: string) => string = (p) => p): void {
        this.gate(!!file.download_needs_account);
        const open = `${this.cfg.home}?open=${file.uuid}&download=1`;
        const items: MenuItem[] = [
            { label: this.t('toolpage.download.project'), hint: this.t('toolpage.download.project.hint'), icon: 'file-box', href: open },
        ];
        // ?download=1: the server counts the STL as a download only when the link says so (the 3D preview fetches the same file)
        if (file.stl_url) items.push({ label: this.t('toolpage.download.whole'), href: `${file.stl_url}?download=1`, download: `${file.name.replace(/\.[^.]+$/, '')}.stl` });
        if ((file.parts ?? []).length) {
            items.push({ heading: this.t('toolpage.download.parts') });
            (file.parts ?? []).forEach((p) => items.push({ label: this.t('toolpage.download.part', { name: partLabel(p) }), href: `${this.cfg.files.replace(/\/files$/, '')}/tools/param/${file.uuid}/${p}.stl` }));
        }
        this.downloads(items);
    }

    // ── tools that end with a model file (a relief, a mold, a repaired or checked model, a figure) ──

    async fetchFile(uuid: string): Promise<FileInfo> {
        return (await (await fetch(`${this.cfg.files}/${uuid}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json()).file;
    }

    /** Waits until the server has processed a file (about five minutes at most); the answer may still say "failed". */
    async untilReady(info: FileInfo, tries = 200): Promise<FileInfo> {
        for (let i = 0; i < tries && info.status !== 'ready' && info.status !== 'failed'; i++) {
            await new Promise((r) => setTimeout(r, 1500));
            info = await this.fetchFile(info.uuid);
        }
        return info;
    }

    /**
     * A finished model on the stage: in the viewer, its size and parts in the status line, the downloads, and the
     * main action leading to the exact price (the calculator opens the very same file, with the
     * material and the number of pieces picked here: `ordered` adds them when the button or a project is clicked).
     */
    async fileResult(file: FileInfo, o: Shown & { goLabel?: string; partLabel?: (part: string) => string; colored?: boolean } = {}): Promise<void> {
        let geom: BufferGeometry | null = null;
        if (file.stl_url) { geom = await loadGeometryFromUrl(file.stl_url); this.show(geom, { kind: o.kind ?? file.kind ?? null, faces: o.faces ?? null, regions: o.regions ?? null, plain: o.plain ?? false, flat: o.flat ?? false }); }
        this.status({ bbox: file.bbox, pieces: (file.parts ?? []).length || 1 });
        this.fileDownloads(file, o.partLabel);
        this.keepBox(file.keep_url ?? null);
        // a generated bust or pet goes to print painted: figure light, base dark, name gold (ModelPainter::auto); the
        // order's tick prints it in one colour. The link to share stays the model itself
        if (file.print_uuid) this.plainOf.set(file.print_uuid, file.uuid);
        this.go({ href: `${this.cfg.home}?open=${file.print_uuid ?? file.uuid}`, disabled: false, ...(o.goLabel ? { label: o.goLabel } : {}) });
        this.shareable(`${this.cfg.home}?open=${file.uuid}`);
        const paint = document.getElementById('tool-paint') as HTMLAnchorElement | null;
        if (paint) { paint.hidden = !file.paint_url; if (file.paint_url) paint.href = file.paint_url; }
        // a generated model that came with its colours (the page asked for them): the grey STL is on show already; the colours replace
        // it when they are loaded and fit, and any failure leaves the STL as it is
        if (o.colored && geom && file.glb_url) {
            // the viewer may have welded the STL into its own copy (generated models): the swap must name THAT geometry
            const shown = this.viewer.shownGeometry() ?? geom;
            void loadColoredModel(file.glb_url)
                .then((color) => {
                    if (!this.viewer.showColored(color, shown, file.glb_matrix && file.glb_matrix.length === 16 ? { matrix: file.glb_matrix, baseTopZ: Number(file.glb_base_top_z) || 0, clip: file.glb_clip ?? [], risers: file.glb_risers ?? [], name: file.glb_name ?? null } : null)) { console.debug('colored preview not applied (another model shown, or it did not fit)'); return; }
                    // the print's video opens with this design in its colours (Roman, 28 Nov 2026); raw.glb is gone after a few days
                    if (file.shot_url) void this.sendShot(file.shot_url, shown);
                })
                .catch((e) => { console.debug('colored preview failed, the STL stays', e); });
        }
    }

    /** The coloured model as a still in the two sizes of the print's video, sent once; any failure only leaves the video without it. */
    private async sendShot(url: string, shown: BufferGeometry): Promise<void> {
        await new Promise((r) => setTimeout(r, 400));
        const portrait = await this.viewer.still(1080, 1920, shown);
        const landscape = portrait ? await this.viewer.still(1920, 1080, shown) : null;
        if (!portrait || !landscape) return;
        const form = new FormData();
        form.append('portrait', portrait, 'portrait.jpg');
        form.append('landscape', landscape, 'landscape.jpg');
        await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '' }, body: form })
            .catch(() => undefined);
    }

    /** "Send me my bust" (tools/page.blade.php #tool-keep): the e-mail goes to `url`, the box says it went or failed. */
    private keepBox(url: string | null): void {
        const form = document.getElementById('tool-keep') as HTMLFormElement | null;
        if (!form) return;
        form.hidden = !url;
        const msg = form.querySelector<HTMLElement>('[data-keep-msg]');
        if (msg) msg.textContent = '';
        form.onsubmit = async (e) => {
            e.preventDefault();
            if (!url) return;
            const email = form.querySelector<HTMLInputElement>('input[name=email]');
            if (!email?.reportValidity()) return;
            const remind = form.querySelector<HTMLInputElement>('input[name=remind]')?.checked ?? false;
            const button = form.querySelector<HTMLButtonElement>('button[type=submit]');
            if (button) button.disabled = true;
            try {
                const res = await fetch(url, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '' },
                    body: JSON.stringify({ email: email.value, remind }),
                });
                if (!res.ok) throw new Error(String(res.status));
                if (msg) { msg.textContent = form.dataset.sent ?? ''; msg.className = 'mt-1 text-xs text-ok'; }
            } catch {
                if (msg) { msg.textContent = form.dataset.failed ?? ''; msg.className = 'mt-1 text-xs text-danger'; }
            } finally {
                if (button) button.disabled = false;
            }
        };
    }

    /**
     * The generator's coloured model alone, while the printable file is still being made (a box of its size stands in for the
     * STL: the viewer frames and seats it). `stillWanted` is asked after the download, a finished model may have come meanwhile.
     * Returns false when nothing was shown; the caller keeps whatever it showed before.
     */
    async previewColored(url: string, targetMm: number, stillWanted: () => boolean, turns = 0, withBase = false): Promise<boolean> {
        const color = await loadColoredModel(url);
        const fit = previewFit(color, targetMm, turns);
        if (!fit || !stillWanted()) return false;
        const [w, d, h] = fit.size;
        // a base was asked for: a low dark plate under the whole figure stands in for it, the figure on top of it
        const bh = withBase ? Math.max(3, 0.1 * h) : 0;
        const margin = withBase ? Math.max(2, 0.04 * Math.max(w, d)) : 0;
        const box = new BoxGeometry(w + 2 * margin, d + 2 * margin, h + bh);
        box.translate(w / 2, d / 2, (h + bh) / 2);
        this.show(box, {});
        const base = withBase ? new BoxGeometry(w + 2 * margin, d + 2 * margin, bh).translate(w / 2, d / 2, bh / 2) : null;
        const lifted = new Matrix4().makeTranslation(0, 0, bh).multiply(fit.matrix);
        return this.viewer.showPreview(color, this.viewer.shownGeometry() ?? box, lifted, base);
    }

    /**
     * The result can be shared: the link to the model in the calculator through the phone's share sheet, else copied
     * (the button says so for a moment). One `share` event in our statistics, nothing about the model (docs/AN.md §12).
     */
    shareable(url: string | null): void {
        const b = this.el<HTMLButtonElement>('tool-share');
        b.hidden = url === null;
        if (url === null) return;
        const label = b.innerHTML;
        b.onclick = async () => {
            const full = new URL(url, location.href).toString();
            let how: 'share' | 'copy' = 'copy';
            if (navigator.share) { try { await navigator.share({ title: document.title, url: full }); how = 'share'; } catch { return; } }
            else { try { await navigator.clipboard.writeText(full); } catch { return; } }
            b.textContent = b.dataset.copied ?? ''; setTimeout(() => { b.innerHTML = label; }, 1500);
            if (this.cfg.shared) fetch(this.cfg.shared, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ kind: 'tool', tool: this.cfg.tool, how }), keepalive: true }).catch(() => undefined);
        };
    }

    /** A drop zone with a hidden file input: a click, a drop, or the keyboard hand over one file. */
    dropZone(zone: HTMLElement | null, input: HTMLInputElement, take: (file: File) => void): void {
        input.addEventListener('change', () => { if (input.files?.[0]) take(input.files[0]); });
        if (!zone) return;
        zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('border-ink'); });
        zone.addEventListener('dragleave', () => zone.classList.remove('border-ink'));
        zone.addEventListener('drop', (e) => { e.preventDefault(); zone.classList.remove('border-ink'); const f = e.dataTransfer?.files?.[0]; if (f) take(f); });
    }

    // ── warnings, in the section they are about ─────────────────────────────────────────────────────

    /** section id → lines; a section that is not on the page hands its lines to the first one that is. */
    warnings(by: Record<string, string[]>): void {
        const lists = [...document.querySelectorAll<HTMLElement>('[data-warnings]')];
        const spare: string[] = [];
        Object.entries(by).forEach(([id, lines]) => { if (!lists.some((l) => l.dataset.warnings === id)) spare.push(...lines); });
        lists.forEach((list, i) => {
            const lines = [...(by[list.dataset.warnings!] ?? []), ...(i === 0 ? spare : [])];
            list.innerHTML = lines.map((l) => `<li class="tool-warn">${icon('triangle-alert', 'mt-0.5 h-4 w-4')}<span>${esc(l)}</span></li>`).join('');
            list.classList.toggle('hidden', lines.length === 0);
        });
    }

    // ── the steps of the panel ──────────────────────────────────────────────────────────────────────

    /** Every section stays on the page; the step whose section is in view is the marked one. */
    private spy(): void {
        const links = [...document.querySelectorAll<HTMLElement>('#tool-nav [data-nav]')];
        const sections = [...document.querySelectorAll<HTMLElement>('[data-section]')];
        if (!links.length || !sections.length) return;
        const mark = (id: string): void => links.forEach((l) => l.setAttribute('aria-current', l.dataset.nav === id ? 'true' : 'false'));
        mark(sections[0].dataset.section!);
        // a step switches its section inside the panel; the browser's own jump to the anchor (and the page) stays out of it
        links.forEach((l) => l.addEventListener('click', (e) => { e.preventDefault(); const id = l.dataset.nav!; document.getElementById(`sec-${id}`)?.closest('details')?.setAttribute('open', ''); revealIfHidden(document.getElementById(`sec-${id}`), 'start'); mark(id); }));
        if (this.cfg.tool === 'charm') {
            // The pinned preview and the wrapping dimensions change the top of the
            // visible editor. Use the actual navigation bar on phone and desktop.
            const nav = this.el('tool-nav');
            const sync = () => {
                const y = nav.getBoundingClientRect().bottom + 8;
                const current = sections.find(s => s.getBoundingClientRect().bottom > y) ?? sections[sections.length - 1];
                mark(current.dataset.section!);
            };
            this.el('tool-panel').addEventListener('scroll', sync, { passive: true });
            window.addEventListener('scroll', sync, { passive: true });
            new ResizeObserver(sync).observe(nav);
            return;
        }
        const seen = new Map<string, number>();
        const io = new IntersectionObserver((entries) => {
            entries.forEach((e) => seen.set((e.target as HTMLElement).dataset.section!, e.isIntersecting ? e.intersectionRatio : 0));
            // the topmost section that is at least partly in the upper half of the window
            const top = sections.find((s) => (seen.get(s.dataset.section!) ?? 0) > 0);
            if (top) mark(top.dataset.section!);
        }, { rootMargin: '-56px 0px -55% 0px', threshold: [0, 0.2, 0.6] });
        sections.forEach((s) => io.observe(s));
    }

    /** Brings a section (and one element in it) into view and marks it for a moment: "the panel jumps to the part". */
    reveal(sectionId: string, target: HTMLElement | null = null): void {
        const el = target ?? document.getElementById(`sec-${sectionId}`);
        if (!el) return;
        el.closest('details')?.setAttribute('open', '');      // a section in the folded "More settings" opens it
        revealIfHidden(el);   // inside the panel on lg (it scrolls itself); only when it is not already in view
        el.animate([{ boxShadow: '0 0 0 3px rgb(201 71 20 / 0.55)' }, { boxShadow: '0 0 0 3px rgb(201 71 20 / 0)' }], { duration: 1200, easing: 'ease-out' });
    }

    // ── undo, redo, and the settings kept in this browser ───────────────────────────────────────────

    /**
     * The model this page works on, in its address (?from=<uuid>): back from the calculator and a reload open it
     * again (every tool that takes a file reads `from`). null takes it out.
     */
    keep(uuid: string | null): void {
        const url = new URL(location.href);
        if (uuid) url.searchParams.set('from', uuid); else url.searchParams.delete('from');
        history.replaceState(history.state, '', url);
    }

    /**
     * read: the settings as plain data; write: put such data back into the form (the module then refreshes itself).
     * commit() is called by the module whenever a change has settled. `offerSaved`: show "restore my last settings"
     * when this browser holds some (not when the page was opened with a design or a preset in its address).
     * `onReturn`: a visitor coming back to the page (the step back from the calculator, a reload) finds what they
     * had set, without a click (docs/AH.md §2); a page that rebuilds itself from its address says false.
     */
    track(io: TrackIo, offerSaved = true, onReturn = true): () => void {
        const key = `mp_tool_${this.cfg.tool}`;
        const start = JSON.stringify(io.read());
        this.history = { stack: [start], at: 0, io };
        const undo = this.el<HTMLButtonElement>('tool-undo'); const redo = this.el<HTMLButtonElement>('tool-redo');
        const buttons = (): void => { undo.disabled = this.history!.at === 0; redo.disabled = this.history!.at >= this.history!.stack.length - 1; };
        const move = (by: number): void => {
            const h = this.history!; const to = h.at + by;
            if (to < 0 || to >= h.stack.length) return;
            h.at = to;
            io.write(JSON.parse(h.stack[to]));
            try { localStorage.setItem(key, h.stack[to]); } catch { /* private mode */ }
            buttons();
        };
        undo.addEventListener('click', () => move(-1));
        redo.addEventListener('click', () => move(1));
        document.addEventListener('keydown', (e) => {
            if (!(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'z') return;
            // a text being typed keeps the browser's own undo
            const el = e.target as HTMLElement;
            if (el instanceof HTMLTextAreaElement || (el instanceof HTMLInputElement && !['number', 'range', 'checkbox', 'radio'].includes(el.type))) return;
            e.preventDefault();
            move(e.shiftKey ? 1 : -1);
        });
        let saved: string | null = null;
        try { saved = localStorage.getItem(key); } catch { /* private mode */ }
        const chip = this.el('tool-restore');
        const nav = (performance.getEntriesByType?.('navigation')[0] as PerformanceNavigationTiming | undefined)?.type;
        if (onReturn && (nav === 'back_forward' || nav === 'reload') && saved && saved !== start) {
            // after the module has set itself up (presets, samples), so the visitor's own settings win
            window.setTimeout(() => { try { io.write(JSON.parse(saved!)); } catch { return; } commit(); }, 0);
        } else if (offerSaved && saved && saved !== start) {
            chip.classList.remove('hidden'); chip.classList.add('inline-flex');
            chip.addEventListener('click', () => {
                chip.classList.add('hidden'); chip.classList.remove('inline-flex');
                try { io.write(JSON.parse(saved!)); } catch { return; }
                commit();
            });
        }
        const commit = (): void => {
            const h = this.history!; const now = JSON.stringify(io.read());
            if (now === h.stack[h.at]) return;
            h.stack.splice(h.at + 1); h.stack.push(now);
            if (h.stack.length > 60) h.stack.shift();
            h.at = h.stack.length - 1;
            try { localStorage.setItem(key, now); } catch { /* private mode */ }
            chip.classList.add('hidden'); chip.classList.remove('inline-flex');
            buttons();
        };
        buttons();
        return commit;
    }
}

export interface TrackIo { read: () => unknown; write: (state: Record<string, unknown>) => void }

function bootPrintSamples(): void {
    const box = document.querySelector<HTMLDialogElement>('#print-samples');
    if (!box) return;
    const videos = box.querySelectorAll('video');
    document.querySelectorAll<HTMLButtonElement>('[data-open-prints]').forEach(button => {
        button.onclick = () => {
            box.showModal();
            box.scrollTop = 0;
        };
    });
    box.addEventListener('click', event => {
        if (event.target !== box) return;
        const rect = box.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) box.close();
    });
    videos.forEach(video => {
        const cover = video.parentElement!.querySelector<HTMLButtonElement>('[data-play-print]')!;
        cover.onclick = () => {
            if (!video.src) video.src = video.dataset.src!;
            cover.hidden = true;
            video.hidden = false;
            video.focus({ preventScroll: true });
            void video.play().catch(() => { /* Keep native controls if the browser blocks playback. */ });
        };
        video.onplay = () => videos.forEach(other => { if (other !== video) other.pause(); });
        box.addEventListener('close', () => {
            video.pause();
            if (video.readyState) video.currentTime = 0;
            video.hidden = true;
            cover.hidden = false;
        });
    });
}

export function bootToolPage(): void {
    bootPrintSamples();
    const cfg = (window as unknown as { MP_TOOL?: ToolCfg }).MP_TOOL;
    const root = document.getElementById('tool-page');
    const canvas = document.getElementById('tool-viewer') as HTMLCanvasElement | null;
    if (!cfg || !root || !canvas) return;
    fitWindow(root);   // from lg the grid fills the window under the header; the panel scrolls inside it (docs/AN.md §18)
    // On a phone the pinned preview is taller than the browser's default focus margin.
    const preview = document.getElementById('tool-viewer-card');
    root.addEventListener('focusin', ({ target }) => {
        if (!preview || !(target instanceof HTMLElement) || preview.contains(target)) return;
        requestAnimationFrame(() => {
            if (document.activeElement !== target || !target.matches(':focus-visible') || getComputedStyle(preview).position !== 'sticky') return;
            const bottom = preview.getBoundingClientRect().bottom;
            const field = target.closest('label') ?? target;
            const top = field.getBoundingClientRect().top;
            if (top < bottom + 12 && bottom < innerHeight) window.scrollBy({ top: top - bottom - 12, behavior: 'instant' });
        });
    });
    const stage = new Stage(cfg, canvas);
    const modules: Record<string, (stage: Stage) => void> = { param: bootParam, relief: bootRelief, mold: bootMoldPage, repair: bootRepairPage, check: bootCheckPage, figure: bootFigure, part: bootPart, giant: bootGiant, trophy: bootTrophy, art: bootArt, edit: bootEdit, map: bootMap, paint: bootPaint };
    modules[cfg.module]?.(stage);
    // what the visitor handed in on the home page: the one hook for every module (intake_preload.ts)
    if (cfg.intake) { showUnderstood(cfg.intake); void preloadIntake(cfg.intake); }
}
