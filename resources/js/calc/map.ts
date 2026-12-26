/**
 * The 3D map of a city or a landscape, as a module of the tool page: a place (searched, or coordinates), the kind
 * and the range of the map, the area drawn from above by the server, the settings, a colour per part, and the model
 * made in the queue (the page asks for the file until it is ready and shows the phase). The viewer, the status line,
 * the price card and the downloads are the page's (tool_page.ts).
 */
import type { Stage } from './tool_page';
import type { FacePaint, Region } from './viewer';
import { hexRgb } from './viewer';
import { colorOf, paintSwatch, pickColor, rememberColor } from './colors';
import { FileInfo } from './api';
import { loadGeometryFromUrl } from './loaders';

interface Cfg { places: string; suggest: string; pick: string; locate: string; move: string; preview: string; create: string; home: string; files: string; from: string | null; sides: Record<string, number[]>; parts: Record<string, string[]>; colors: Record<string, string>; design: Record<string, string>; bigBed?: { x: number; y: number; z: number } | null; tileAdmin?: boolean; ownSide?: { min: number; max: number; step: number }; i18n: Record<string, string> }
interface Place { name: string; kind: string; country: string; display: string; lat: number; lon: number; exact?: boolean }
interface Suggestion { text: string; key: string; kind: string }
interface Group { part: string; from: number; to: number; hex: string }
interface Monument { name?: string; skipped?: string; credit?: { author?: string; licence?: string; url?: string } | null }
interface Tile { label: string; uuid: string; row: number; col: number }
interface TilesQuote { count: number; total: number; currency: string; grams: number }
interface MapNotes { colour_url?: string; tiles?: Tile[]; cols?: number; rows?: number; tile_mm?: number; assembled?: { x: number; y: number; z: number }; village?: string; quote_url?: string; order_url?: string; method?: string; fallback?: string; groups?: Group[]; trees?: number; exaggeration?: number; monuments?: Monument[]; design_url?: string; project_url?: string; stage?: string; scale?: string; buildings?: number; roofs?: number; towers?: number; roads_m?: number; osm_date?: string; relief_m?: number; warnings?: string[]; regions?: Region[]; parts?: string[]; type?: string }
type MapFile = FileInfo & { map?: MapNotes | null; tool?: { kind: string; params: Record<string, unknown>; url: string } | null };

export function bootMap(stage: Stage): void {
    const cfg = (window as unknown as { MP_MAP?: Cfg }).MP_MAP;
    const form = document.getElementById('map-form') as HTMLFormElement | null;
    if (!cfg || !form) return;
    // a text with a count `n` may have forms of its own for one and for a few ("<key>.one", "<key>.few": 1 díl, 2 díly, 5 dílů); the key itself is the rest
    const plurals = new Intl.PluralRules(stage.nf.resolvedOptions().locale);
    const formOf = (k: string, n: unknown): string => { const f = typeof n === 'number' ? `${k}.${plurals.select(n)}` : k; return cfg.i18n[f] && cfg.i18n[f] !== f ? f : k; };
    const t = (k: string, r: Record<string, string | number> = {}) => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[formOf(k, r.n)] ?? stage.t(k));
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const nf = stage.nf;
    const km = (m: number): string => new Intl.NumberFormat(nf.resolvedOptions().locale, { maximumFractionDigits: 1 }).format(m / 1000);     // "16,3 km"
    const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    const post = (url: string, body: Record<string, unknown>) => fetch(url, { method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(body) });
    const firstError = (b: { message?: string; errors?: Record<string, string[]> }, status = 0) => (status === 429 ? (b.message ?? t('param.too_fast')) : Object.values(b.errors ?? {})[0]?.[0] ?? (status >= 500 ? undefined : b.message) ?? t(status >= 500 || status === 0 ? 'param.preview_failed' : 'param.failed'));
    const errorOf = async (res: Response): Promise<string> => { try { return firstError(await res.json(), res.status); } catch { return firstError({}, res.status); } };

    // the details under the model are open only where the window has the room for them: from lg the stage shares the window's
    // height with the viewer, and in a low window the open details left the model a strip (114 px at 1280 × 650)
    const roomy = (): boolean => window.innerWidth < 1024 || window.innerHeight >= 800;
    if (!roomy()) ($('map-more') as HTMLDetailsElement).open = false;

    let place: Place | null = null;
    let searched = '';                       // the words the chosen place was found by
    let suggestSeq = 0; let suggestTimer = 0; // the register's suggestions while typing: the last question wins
    let previewSeq = 0; let previewTimer = 0; let polling = 0;
    let made: MapFile | null = null;
    const partColors: Record<string, string> = {};

    const type = (): string => form.querySelector<HTMLInputElement>('[data-choice="type"]:checked')?.value ?? 'city';
    type PreviewMeta = { labels?: string[]; houses?: number; buildings?: number; roads_m?: number; scale?: string; relief_m?: number; method?: string; tiles?: number; cols?: number; rows?: number; assembled?: { x: number; y: number }; village?: string };
    let previewMeta: PreviewMeta | null = null;
    /** a place made of several tiles (the whole village, a rectangle): docs/W.md section 11 */
    const composition = (): boolean => type() === 'place' && ['village', 'rect'].includes(form.querySelector<HTMLInputElement>('[data-choice="area"]:checked')?.value ?? 'window');
    /** the tiles picked by hand (the admin's clicks into the photograph); null = every tile the server offers */
    let picked: string[] | null = null;
    let fromNone = false;                    // "start from nothing": the next click picks the first tile
    const picks = (list: string[] | null): void => { fromNone = false; picked = list?.length ? list : null; document.getElementById('map-pick-all')?.classList.toggle('hidden', !picked); };
    /** a scale picked instead of the metres a tile shows (MapVillage::SCALES); 0 = by the metres */
    const tileScale = (): number => (composition() ? Number(form.querySelector<HTMLInputElement>('[data-choice="scale"]:checked')?.value) || 0 : 0);
    /** the scale as every part of the page says it: the window against the map's own side, to two digits (MapBuilder::scaleOf) */
    const scaleOf = (sideM: number, mapMm: number): string => { const n = sideM * 1000 / Math.max(1, mapMm); const step = 10 ** Math.max(0, Math.floor(Math.log10(n)) - 1); return `1 : ${nf.format(Math.round(n / step) * step)}`; };
    const placeScale = (): string => {
        const side = Number(form.querySelector<HTMLInputElement>('[data-choice="side"]:checked')?.value ?? 250);
        const plate = Number(form.querySelector<HTMLInputElement>('[data-choice="plate"]:checked')?.value ?? 180);
        if (tileScale()) return `1 : ${nf.format(tileScale())}`;
        return scaleOf(side, plate - (!composition() && ($('map-place-name') as HTMLInputElement).value.trim() ? 12 : 0));
    };
    const roads = (): string => form.querySelector<HTMLInputElement>('[data-choice="roads"]:checked')?.value ?? 'raised';
    /** the parts of this kind of map, each in its own colour; a city without roads has no part in the roads' colour */
    const partsNow = (): string[] => (cfg.parts[type()] ?? []).filter((part) => part !== 'roads' || roads() !== 'none');
    const params = (): Record<string, unknown> => {
        const p: Record<string, unknown> = {};
        form.querySelectorAll<HTMLInputElement>('[data-param]').forEach((i) => { p[i.dataset.param!] = Number(i.value); });
        form.querySelectorAll<HTMLInputElement>('[data-flag]').forEach((i) => { p[i.dataset.flag!] = i.checked; });
        form.querySelectorAll<HTMLInputElement>('[data-choice]:checked').forEach((i) => { p[i.dataset.choice!] = i.value; });
        form.querySelectorAll<HTMLInputElement>('[data-text]').forEach((i) => { p[i.dataset.text!] = i.value; });
        // a place from measurements has its own field for the name (a strip in front of the map, empty unless asked for)
        if (p.type === 'place') p.name = composition() ? '' : ($('map-place-name') as HTMLInputElement).value;
        if (place) { p.lat = place.lat; p.lon = place.lon; p.place = place.name; }
        if (picked && composition()) p.pick = picked;
        p.part_colors = Object.fromEntries(partsNow().map((part) => [part, partColors[part] ?? cfg.colors[part]]));
        return p;
    };
    const fieldOf = (id: string): HTMLInputElement | null => form.querySelector<HTMLInputElement>(`[data-param="${id}"]`);
    const syncRange = (num: HTMLInputElement): void => { const r = form.querySelector<HTMLInputElement>(`[data-range="${num.dataset.param}"]`); if (r && r.value !== num.value) r.value = num.value; };
    form.querySelectorAll<HTMLInputElement>('[data-range]').forEach((r) => r.addEventListener('input', (e) => {
        const num = fieldOf(r.dataset.range!); if (!num) return;
        e.stopPropagation(); num.value = r.value; num.dispatchEvent(new Event('input', { bubbles: true }));
    }));

    // ── a place's one window may have a side of its own (MapBuilder::OWN_SIDE): the chip's radio carries the metres typed ──
    const own = cfg.ownSide ?? { min: 150, max: 1000, step: 10 };
    const ownPick = document.getElementById('map-side-own-pick') as HTMLInputElement | null;
    const ownField = document.getElementById('map-side-own') as HTMLInputElement | null;
    /** whole metres inside the range (what the server keeps too); null for no number */
    const ownMetres = (v: string): number | null => { const n = Number(v); return v.trim() === '' || !Number.isFinite(n) || n <= 0 ? null : Math.max(own.min, Math.min(own.max, Math.round(n))); };
    const setOwn = (metres: number): void => { if (!ownPick || !ownField) return; ownPick.value = String(metres); ownField.value = String(metres); };
    ownField?.addEventListener('input', () => { const m = ownMetres(ownField.value); if (m !== null && ownPick) { ownPick.value = String(m); ownPick.checked = true; } });
    ownField?.addEventListener('change', () => { const m = ownMetres(ownField.value); setOwn(m ?? Number(ownPick?.value ?? own.max)); });
    { const on = ownMetres(form.querySelector<HTMLInputElement>('[data-choice="side"]:checked')?.value ?? ''); if (on !== null) setOwn(on); }
    // the chip picked: the field starts at the range that was on (a preset), and takes the cursor
    ownPick?.addEventListener('change', () => { if (ownPick.checked && ownField) { ownField.focus({ preventScroll: true }); ownField.select(); } });
    form.querySelectorAll<HTMLInputElement>('[data-choice="side"]:not(#map-side-own-pick)').forEach((i) => i.addEventListener('change', () => { const m = ownMetres(i.value); if (i.checked && m !== null && ownField) { ownField.value = String(m); if (ownPick) ownPick.value = String(m); } }));

    // ── the scale of the tiles typed in (the admin; MapVillage::OWN_SCALE): the chip's radio carries the number ──
    const scalePick = document.getElementById('map-scale-own-pick') as HTMLInputElement | null;
    const scaleField = document.getElementById('map-scale-own') as HTMLInputElement | null;
    const setScale = (v: number): void => {
        if (!scalePick || !scaleField || !Number.isFinite(v) || v <= 0) return;
        const step = Number(scaleField.step);
        scalePick.value = String(Math.max(Number(scaleField.min), Math.min(Number(scaleField.max), Math.round(v / step) * step)));
        scaleField.value = scalePick.value;
    };
    // (taken when the number is finished: "1500" goes through "1" and "15", and every change draws the photograph again)
    scaleField?.addEventListener('input', (e) => e.stopPropagation());
    scaleField?.addEventListener('change', () => {
        if (!scalePick) return;
        const was = scalePick.value; setScale(Number(scaleField.value)); scaleField.value = scalePick.value;
        if (was !== scalePick.value) scalePick.dispatchEvent(new Event('input', { bubbles: true }));
    });
    scaleField?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); scaleField.blur(); } });
    scalePick?.addEventListener('change', () => { if (scalePick.checked) { scaleField?.focus({ preventScroll: true }); scaleField?.select(); } });

    /** What belongs to one kind of map only (data-when="type=city"), to the frame (frame=on): folded away otherwise. */
    const applyWhen = (): void => {
        const p = params();
        form.querySelectorAll<HTMLElement>('[data-when]').forEach((el) => {
            const [key, list] = el.dataset.when!.split('=');
            const now = typeof p[key] === 'boolean' ? (p[key] ? 'on' : 'off') : String(p[key] ?? '');
            el.classList.toggle('hidden', !list.split(',').includes(now));
        });
        // the ranges a kind of map offers; a range the kind does not offer falls back to its middle one
        const offered = (cfg.sides[type()] ?? []).filter((v) => !composition() || v <= 500);      // a tile of a composition shows 150 to 500 m
        let ok = false;
        form.querySelectorAll<HTMLElement>('[data-side-for]').forEach((label) => {
            const input = label.querySelector<HTMLInputElement>('input')!;
            const on = offered.includes(Number(input.value));
            label.classList.toggle('hidden', !on);
            if (on && input.checked) ok = true;
        });
        // the side of its own: a place's one window only
        const ownOn = type() === 'place' && !composition();
        form.querySelectorAll<HTMLElement>('[data-side-own]').forEach((el) => el.classList.toggle('hidden', !ownOn));
        form.querySelectorAll<HTMLElement>('[data-side-own-field]').forEach((el) => { el.classList.toggle('hidden', !(ownOn && ownPick?.checked)); el.classList.toggle('inline-flex', ownOn && !!ownPick?.checked && el.tagName === 'SPAN'); });
        if (ownOn && ownPick?.checked) ok = true;
        if (!ok) {
            const pick = form.querySelector<HTMLInputElement>(`[data-choice="side"][value="${offered[1] ?? offered[0]}"]`);
            if (pick) pick.checked = true;
        }
        const scaleOwn = document.getElementById('map-scale-own-field');
        scaleOwn?.classList.toggle('hidden', !scalePick?.checked); scaleOwn?.classList.toggle('inline-flex', !!scalePick?.checked);
        // a scale says the metres by itself
        ['map-sides', 'map-sides-hint'].forEach((id) => { const el = document.getElementById(id); if (el && (tileScale() || id === 'map-sides')) el.classList.toggle('hidden', !!tileScale()); });
        // the grid is as wide as it is: a square picture would squeeze it
        $('map-preview').classList.toggle('aspect-square', !composition());
        $('map-preview').classList.toggle('cursor-move', !composition());
        $('map-preview').classList.toggle('cursor-pointer', composition() && !!cfg.tileAdmin);
        renderParts();
        renderScale();
        // what the page says under the model: of a city's three colours, or of a place's one
        const tip = composition() ? 'tiles' : type() === 'place' ? 'place' : 'city';
        document.querySelectorAll<HTMLElement>('[data-map-tip]').forEach((el) => el.classList.toggle('hidden', el.dataset.mapTip !== tip));
    };

    const renderScale = (): void => {
        const el = $('map-scale'); const size = Number(fieldOf('size')?.value ?? 150);
        const frame = (form.querySelector<HTMLInputElement>('[data-flag="frame"]')?.checked ? Number(fieldOf('frame_mm')?.value ?? 6) : 0);
        const side = Number(form.querySelector<HTMLInputElement>('[data-choice="side"]:checked')?.value ?? 1000);
        const inner = size - 2 * frame;
        if (inner <= 0) { el.textContent = ''; return; }
        const n = side * 1000 / inner;
        const step = 10 ** Math.max(0, Math.floor(Math.log10(n)) - 1);
        el.textContent = t('map.scale', { s: `1 : ${nf.format(Math.round(n / step) * step)}` });
        // a place from measurements: the plate picked, less the strip of the name (one number everywhere: placeScale)
        $('map-scale-place').textContent = t('map.scale', { s: placeScale() });
        renderPreviewFacts();
    };

    // ── the colours: one row per part of the kind of map, the window of colours on a click ──
    const renderParts = (): void => {
        const box = $('map-parts');
        box.innerHTML = '';
        partsNow().forEach((part) => {
            const hex = partColors[part] ?? cfg.colors[part];
            const row = document.createElement('div');
            row.className = 'tool-swatch-row'; row.dataset.part = part;
            row.innerHTML = `<button type="button" class="tool-swatch" aria-label="${esc(t(`map.part.${part}`))}: ${esc(t('toolpage.color.pick'))}"></button>
                <span class="min-w-0 text-sm"><span class="block font-medium text-ink">${esc(t(`map.part.${part}`))}</span><span class="block truncate text-muted">${esc(colorOf(hex)?.name ?? hex)} · ${esc(hex)}</span></span>`;
            const swatch = row.querySelector<HTMLElement>('.tool-swatch')!;
            paintSwatch(swatch, hex);
            swatch.onclick = async () => {
                const picked = await pickColor(hex);
                if (!picked) return;
                partColors[part] = picked; rememberColor(picked);
                renderParts(); previewSoon();
            };
            box.appendChild(row);
        });
    };

    // ── the place: a name searched, the places it may mean, one picked ──
    const say = (text: string | null): void => { const el = $('map-place-state'); el.textContent = text ?? ''; el.classList.toggle('hidden', !text); };
    const choose = (p: Place): void => {
        place = p; picks(null);
        $('map-places').classList.add('hidden');
        const chosen = $('map-chosen'); chosen.textContent = t('map.place.chosen', { name: p.display || p.name }); chosen.classList.remove('hidden');
        const name = form.querySelector<HTMLInputElement>('[data-text="name"]');
        if (name && !name.dataset.typed) name.value = p.kind === 'point' ? '' : p.name;
        // another place after a map was made: the main action makes the next map again (a link would lead to the old one)
        stage.go(made ? { run: create, href: null, disabled: false, label: t('map.go') } : { disabled: false });
        showCentre();
        // the empty stage says what comes next: the area is only chosen, the model shows up here once it is made (Stella, 20 Nov 2026)
        const empty = document.getElementById('tool-empty'); if (empty && !made) empty.textContent = t('map.empty.chosen');
        previewSoon(0);
    };
    /** the places offered under the field, each a button; `pick` is what a click on one does */
    const offer = <T>(items: T[], line: (item: T) => { name: string; kind: string; small?: string }, pick: (item: T) => void): void => {
        const list = $('map-places'); list.innerHTML = '';
        items.forEach((item) => {
            const l = line(item);
            const b = document.createElement('button');
            b.type = 'button'; b.setAttribute('role', 'option'); b.className = 'block w-full rounded-lg border border-line px-3 py-2 text-left text-sm hover:border-ink';
            b.innerHTML = `<span class="font-medium text-ink">${esc(l.name)}</span> <span class="text-muted">· ${esc(l.kind)}</span>${l.small ? `<span class="block truncate text-xs text-muted">${esc(l.small)}</span>` : ''}`;
            // (the field keeps the focus while a place is picked: leaving it would look the typed letters up once more)
            b.onmousedown = (e) => e.preventDefault();
            b.onclick = () => pick(item);
            b.onkeydown = (e) => {
                if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
                e.preventDefault();
                ((e.key === 'ArrowDown' ? b.nextElementSibling : b.previousElementSibling) as HTMLElement | null ?? $('map-place')).focus();
            };
            list.appendChild(b);
        });
        list.classList.toggle('hidden', !items.length);
    };
    const kindText = (kind: string): string => cfg.i18n[`map.kind.${kind}`] ?? cfg.i18n['map.kind.place'] ?? '';
    /** the server's own sentence of an answer that is not a place (also of a 503: it says which service is down) */
    const reasonOf = async (res: Response): Promise<string> => {
        let b: { message?: string; errors?: Record<string, string[]> } = {};
        try { b = await res.json(); } catch { /* no JSON: the general line */ }
        return res.status === 429 ? (b.message ?? t('param.too_fast')) : (Object.values(b.errors ?? {})[0]?.[0] ?? b.message ?? t('param.preview_failed'));
    };
    /** a pasted link of a map site, or text made of coordinates alone ("49.6712N 13.3987E"): read by the server, never looked up by name */
    const isLink = (q: string): boolean => /:\/\/|^(?:[a-z0-9-]+\.)+[a-z]{2,}\//i.test(q);
    const isPoint = (q: string): boolean => /\d/.test(q) && /^[-\d.,;\s°º˚'’′´`"”″NSEWJVZ]+$/i.test(q) && (q.match(/\d+/g) ?? []).length >= 2;
    /** The point a link or coordinates name becomes the centre (the server reads the text only; abroad is refused). */
    const locate = async (text: string, tell: (line: string | null) => void): Promise<boolean> => {
        try {
            const res = await post(cfg.locate, { text });
            if (!res.ok) { tell(await reasonOf(res)); return false; }
            tell(null); choose((await res.json()).place as Place);
            return true;
        } catch { tell(t('param.preview_failed')); return false; }
    };
    /** A suggestion of the register picked: its point is asked for and becomes the centre. */
    const pickSuggestion = async (sug: Suggestion): Promise<boolean> => {
        const field = $('map-place') as HTMLInputElement;
        field.value = sug.text; searched = sug.text; suggestSeq++;
        $('map-places').classList.add('hidden');
        say(t('map.place.searching'));
        try {
            const res = await post(cfg.pick, { key: sug.key, text: sug.text });
            if (!res.ok) { say(await reasonOf(res)); return false; }
            say(null); choose((await res.json()).place as Place);
            return true;
        } catch { say(t('param.preview_failed')); return false; }
    };
    const offerSuggestions = (list: Suggestion[]): void => offer(list, (g) => ({ name: g.text, kind: kindText(g.kind) }), (g) => { void pickSuggestion(g); });
    /**
     * The places a name may mean. A place from measurements is looked up in the Czech register by the survey's own
     * search (a link or coordinates are read instead); a city or a landscape by the general search. One place, or the
     * place of that very name (`exact`: "Prahy" is Prague), is taken at once and the others stay offered under it;
     * `first` takes the first one whatever it is (a wish from the home page named the place: the map opens with it, the
     * visitor changes it in the list). A wish the register does not know (a town abroad) goes on to the general search.
     */
    const search = async (first = false): Promise<void> => {
        const q = ($('map-place') as HTMLInputElement).value.trim();
        if (q.length < 2) return;
        searched = q; suggestSeq++; window.clearTimeout(suggestTimer);
        say(t('map.place.searching'));
        // the button itself shows that the search runs: the line under the field was easy to miss
        const button = $('map-search') as HTMLButtonElement; button.disabled = true; button.setAttribute('aria-busy', 'true');
        const words = button.lastChild; const was = words?.textContent ?? ''; if (words) words.textContent = t('map.place.searching');
        $('map-places').classList.add('hidden');
        try {
            if (isLink(q) || (type() === 'place' && isPoint(q))) { await locate(q, say); return; }
            if (type() === 'place') {
                const res = await post(cfg.suggest, { q, whole: true });
                if (!res.ok && !first) { say(await reasonOf(res)); return; }
                const found = res.ok ? ((await res.json()).suggestions as Suggestion[]) : [];
                if (!found.length && !first) { say(t('map.place.none.cuzk')); return; }
                if (found.length === 1 || (first && found.length)) {
                    if (await pickSuggestion(found[0]) && found.length > 1) { say(t('map.place.others')); offerSuggestions(found.slice(1)); }
                    return;
                }
                if (found.length) { say(t('map.place.pick')); offerSuggestions(found); return; }
            }
            const res = await post(cfg.places, { q });
            if (!res.ok) { say(await errorOf(res)); return; }
            let places = (await res.json()).places as Place[];
            if (!places.length) { say(t('map.place.none')); return; }
            if (places.length === 1) { say(null); choose(places[0]); return; }
            if (first || places[0].exact) { choose(places[0]); places = places.slice(1); say(t('map.place.others')); } else say(t('map.place.pick'));
            offer(places, (p) => ({ name: p.name, kind: [kindText(p.kind), p.country].filter(Boolean).join(' · '), small: p.display }), (p) => { say(null); choose(p); });
        } catch { say(t('param.preview_failed')); } finally { button.disabled = false; button.removeAttribute('aria-busy'); if (words) words.textContent = was; }
    };
    /** Suggestions of the register while a place from measurements is being typed (the last question asked is the one shown). */
    const suggestSoon = (): void => {
        window.clearTimeout(suggestTimer);
        const q = ($('map-place') as HTMLInputElement).value.trim();
        if (type() !== 'place' || q.length < 2 || isLink(q) || isPoint(q)) { $('map-places').classList.add('hidden'); return; }
        suggestTimer = window.setTimeout(async () => {
            const seq = ++suggestSeq;
            try {
                const res = await post(cfg.suggest, { q });
                if (seq !== suggestSeq || !res.ok) return;                  // (a search that does not answer says so only when asked by the button)
                const found = (await res.json()).suggestions as Suggestion[];
                if (seq !== suggestSeq) return;
                say(null); offerSuggestions(found);
            } catch { /* the button asks again and says what is wrong */ }
        }, 300);
    };
    $('map-search').onclick = () => { void search(); };
    ($('map-place') as HTMLInputElement).addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); void search(); }
        if (e.key === 'ArrowDown') { const firstOffered = $('map-places').querySelector<HTMLElement>('button'); if (firstOffered && !$('map-places').classList.contains('hidden')) { e.preventDefault(); firstOffered.focus(); } }
    });
    // another name typed over the chosen place: the old place is no longer what the map is of (it used to stay, and "Vytvořit
    // mapu" made the old town again); the name is looked up when the field is left, or by the main button itself
    ($('map-place') as HTMLInputElement).addEventListener('input', (e) => {
        const typed = (e.target as HTMLInputElement).value.trim();
        if (place && typed === searched) return;
        if (place) { place = null; $('map-chosen').classList.add('hidden'); $('map-preview-box').classList.add('hidden'); }
        stage.go({ run: create, href: null, disabled: typed.length < 2, label: t('map.go') });
        suggestSoon();
    });
    ($('map-place') as HTMLInputElement).addEventListener('change', (e) => { const typed = (e.target as HTMLInputElement).value.trim(); if (typed.length >= 2 && typed !== searched) void search(); });
    form.querySelector<HTMLInputElement>('[data-text="name"]')?.addEventListener('input', (e) => { (e.target as HTMLInputElement).dataset.typed = '1'; });
    // ── the other way to the same centre: a link copied from a map site, or coordinates ──
    const sayLink = (text: string | null): void => { const el = $('map-link-state'); el.textContent = text ?? ''; el.classList.toggle('hidden', !text); };
    const useLink = async (): Promise<void> => {
        const field = $('map-link') as HTMLInputElement; const text = field.value.trim();
        if (!text) { field.focus(); return; }
        const button = $('map-link-use') as HTMLButtonElement; const was = button.textContent ?? '';
        button.disabled = true; button.setAttribute('aria-busy', 'true'); button.textContent = t('map.link.reading');
        // the name typed above is no longer what the map is of: the point is
        const done = await locate(text, sayLink);
        if (done) { ($('map-place') as HTMLInputElement).value = ''; searched = ''; suggestSeq++; window.clearTimeout(suggestTimer); say(null); }
        button.disabled = false; button.removeAttribute('aria-busy'); button.textContent = was;
    };
    $('map-link-use').onclick = () => { void useLink(); };
    ($('map-link') as HTMLInputElement).addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); void useLink(); } });
    ($('map-link') as HTMLInputElement).addEventListener('paste', () => { window.setTimeout(() => { void useLink(); }, 0); });
    ($('map-link') as HTMLInputElement).addEventListener('input', () => sayLink(null));

    // ── the area from above: the server draws it from the data the model is built from ──
    /** what the picture of the area says under it; a place's scale is the page's own number, so it follows the name typed */
    function renderPreviewFacts(): void {
        const meta = previewMeta; if (!meta) return;
        const village = meta.village ? `${decodeURIComponent(meta.village)}: ` : '';
        $('map-preview-facts').textContent = type() === 'place'
            ? meta.tiles
                ? t('map.place.preview.facts.tiles', { v: village, n: meta.tiles, c: meta.cols ?? 1, r: meta.rows ?? 1, x: meta.assembled?.x ?? 0, y: meta.assembled?.y ?? 0, s: placeScale() })
                : t(meta.method === 'measured' ? 'map.place.preview.facts.place' : 'map.place.preview.facts.osm', { s: meta.method === 'measured' ? placeScale() : meta.scale ?? '' })
            : type() === 'landscape'
            ? t('map.place.preview.facts.landscape', { h: nf.format(meta.relief_m ?? 0), s: meta.scale ?? '' })
            : t('map.place.preview.facts', { b: meta.buildings ?? 0, r: km(meta.roads_m ?? 0), s: meta.scale ?? '' });
    }
    const preview = async (): Promise<void> => {
        if (!place) return;
        const mine = ++previewSeq;
        const box = $('map-preview-box'); const busy = $('map-preview-busy'); const img = $('map-preview') as HTMLImageElement;
        box.classList.remove('hidden'); busy.classList.remove('hidden'); busy.classList.add('flex');
        try {
            const res = await post(cfg.preview, { params: params() });
            if (mine !== previewSeq) return;
            if (!res.ok) { stage.error(await errorOf(res)); return; }
            previewMeta = JSON.parse(res.headers.get('X-Map-Meta') ?? '{}') as PreviewMeta;
            const url = URL.createObjectURL(await res.blob());
            img.onload = () => URL.revokeObjectURL(url);
            img.src = url;
            renderPreviewFacts();
            stage.error(null);
        } catch {
            if (mine === previewSeq) stage.error(t('param.preview_failed'));
        } finally {
            if (mine === previewSeq) { busy.classList.add('hidden'); busy.classList.remove('flex'); }
        }
    };
    const previewSoon = (ms = 400): void => { window.clearTimeout(previewTimer); previewTimer = window.setTimeout(() => { void preview(); }, ms); };
    // ── the window moved before it is built (Roman, 6 Dec 2026): the server moves the centre by metres and keeps it in Czechia ──
    const sideNow = (): number => Number(form.querySelector<HTMLInputElement>('[data-choice="side"]:checked')?.value ?? 1000);
    const showCentre = (): void => { $('map-move-centre').textContent = place ? t('map.move.centre', { lat: place.lat.toFixed(5), lon: place.lon.toFixed(5) }) : ''; };
    let moving = false;
    const moveBy = async (north: number, east: number): Promise<void> => {
        if (!place || composition() || moving || (Math.abs(north) < 0.5 && Math.abs(east) < 0.5)) return;
        moving = true;
        const said = $('map-move-centre'); said.textContent = t('map.move.moving');
        try {
            const res = await post(cfg.move, { lat: place.lat, lon: place.lon, north_m: Math.round(north), east_m: Math.round(east) });
            if (!res.ok) { showCentre(); said.textContent = `${said.textContent} · ${await reasonOf(res)}`; return; }
            const p = (await res.json()).place as Place;
            place = { ...place, lat: p.lat, lon: p.lon };
            $('map-chosen').textContent = t('map.place.moved', { name: p.display || p.name });
            // a map made of the old centre: the main action builds it again for the new one (same range, same plate)
            if (made) stage.go({ run: create, href: null, disabled: false, label: t('map.go') });
            showCentre();
            previewSoon(0);
        } catch { showCentre(); } finally { moving = false; }
    };
    form.querySelectorAll<HTMLButtonElement>('[data-map-move]').forEach((b) => b.addEventListener('click', () => {
        const q = sideNow() / 4; const way = b.dataset.mapMove;
        void moveBy(way === 'n' ? q : way === 's' ? -q : 0, way === 'e' ? q : way === 'w' ? -q : 0);
    }));
    // the photograph dragged (the place goes with the finger: the centre moves the other way), or clicked: the centre goes there
    const shot = $('map-preview') as HTMLImageElement;
    let drag: { x: number; y: number; far: boolean } | null = null;
    shot.addEventListener('pointerdown', (e) => {
        if (!place || composition()) return;          // the picture of a composition is its whole grid, not the window round the centre
        drag = { x: e.clientX, y: e.clientY, far: false };
        shot.setPointerCapture(e.pointerId);
    });
    shot.addEventListener('pointermove', (e) => {
        if (!drag) return;
        const dx = e.clientX - drag.x; const dy = e.clientY - drag.y;
        if (Math.hypot(dx, dy) > 5) drag.far = true;
        if (drag.far) shot.style.transform = `translate(${dx}px, ${dy}px)`;
    });
    shot.addEventListener('pointerup', (e) => {
        if (!drag) return;
        const box = shot.getBoundingClientRect(); const side = sideNow();
        const dx = e.clientX - drag.x; const dy = e.clientY - drag.y; const far = drag.far;
        drag = null; shot.style.transform = '';
        if (far) { void moveBy(dy / box.height * side, -dx / box.width * side); return; }
        const fx = (e.clientX - box.left) / box.width - 0.5; const fy = 0.5 - (e.clientY - box.top) / box.height;
        void moveBy(fy * side, fx * side);
    });
    // a composition's tile taken out or put back by a click into its square (the admin)
    shot.addEventListener('click', (e) => {
        const meta = previewMeta;
        if (!cfg.tileAdmin || !composition() || !meta?.labels || !meta.cols || !meta.rows) return;
        const box = shot.getBoundingClientRect();
        const col = Math.min(meta.cols - 1, Math.max(0, Math.floor((e.clientX - box.left) / box.width * meta.cols)));
        const row = Math.min(meta.rows - 1, Math.max(0, Math.floor((e.clientY - box.top) / box.height * meta.rows)));
        const label = `${String.fromCharCode(65 + col)}${row + 1}`;
        const now = fromNone ? [] : picked ?? meta.labels;
        picks(now.includes(label) ? now.filter((l) => l !== label) : [...now, label]);
        if (made) stage.go({ run: create, href: null, disabled: false, label: t('map.go') });
        previewSoon(250);
    });
    document.getElementById('map-pick-none')?.addEventListener('click', () => { fromNone = true; $('map-preview-facts').textContent = t('map.tiles.pick.first'); });
    // … in a picture as large as the window: a village of 72 tiles has squares of 18 px in the panel
    const large = (on: boolean): void => {
        $('map-preview-frame').classList.toggle('map-large', on);
        document.getElementById('map-preview-close')?.classList.toggle('hidden', !on);
        (document.getElementById(on ? 'map-preview-close' : 'map-preview-large') as HTMLElement | null)?.focus({ preventScroll: true });
    };
    document.getElementById('map-preview-large')?.addEventListener('click', () => large(true));
    document.getElementById('map-preview-close')?.addEventListener('click', () => large(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && $('map-preview-frame').classList.contains('map-large')) large(false); });
    document.getElementById('map-pick-all')?.addEventListener('click', () => { picks(null); if (made) stage.go({ run: create, href: null, disabled: !place, label: t('map.go') }); previewSoon(0); });
    shot.addEventListener('pointercancel', () => { drag = null; shot.style.transform = ''; });

    /**
     * The map in its colours: its colour file asked for (made once), then straight to the order page with the map's colours
     * on the nearest spools of the tool changer (Stage.leave makes the order as every tool does; Roman, 6 Dec 2026: it went
     * to the calculation first). Where the farm takes no order from the page, the calculation opens the file as before.
     */
    const orderColours = async (url: string): Promise<void> => {
        stage.go({ disabled: true, label: t('map.colours.preparing') });
        try {
            const res = await post(url, {});
            if (!res.ok) { stage.error(await errorOf(res)); stage.go({ disabled: false, label: t('map.go.colours') }); return; }
            // the colour file is read when it is processed (a big map about half a minute): waited for longer than a tool's file
            await stage.leave(stage.ordered(((await res.json()) as { url: string }).url), t('map.go.colours'), 150);
        } catch {
            stage.error(t('param.preview_failed')); stage.go({ disabled: false, label: t('map.go.colours') });
        }
    };

    // ── the model, made in the queue ──
    // the map is made in the queue for a while: the viewer shows the whole logo of dots with the phase, not only the badge (Stage.busy, docs/AN.md §29)
    const wait = (k: string | null, p: Record<string, string | number> = {}): void => { const el = $('map-wait'); el.textContent = k ? t(k, p) : ''; el.classList.toggle('hidden', !k); if (k) stage.busy(true, el.textContent, 'now'); };
    const untilDone = async (info: MapFile): Promise<MapFile> => {
        const mine = ++polling;
        let begun = false;
        // (a village of tens of tiles takes up to an hour with its downloads)
        for (let i = 0; i < (composition() ? 3000 : 400) && info.status !== 'ready' && info.status !== 'failed'; i++) {
            // no phase before the build begins = the queue; no phase after it began = the model is written and the file is being
            // read (the page used to say "waiting in the queue" again for those seconds)
            const [phase, count] = (info.map?.stage ?? (begun ? 'done' : 'queued')).split(':');       // "tile:3/10": the tile a composition is at
            if (phase !== 'queued') begun = true;
            wait(cfg.i18n[`map.stage.${phase}`] ? `map.stage.${phase}` : 'map.creating', { i: count ?? '' });
            await new Promise((r) => setTimeout(r, 1500));
            if (mine !== polling) return info;
            info = (await stage.fetchFile(info.uuid)) as MapFile;
        }
        return info;
    };
    /**
     * The plate the page measures the map against: the usual one, or the farm's largest when the map (a tile of it) is wider
     * than the usual one and the farm has a machine for it (a plate of 250 or 350 mm is printed there; the page used to say
     * "does not fit" and paint the design red).
     */
    const usualBed = { ...stage.cfg.bed };
    const bedFor = (x: number, y: number): void => {
        const big = cfg.bigBed; const side = Math.max(x, y);
        const over = side > Math.min(usualBed.x, usualBed.y) - 2 * usualBed.margin + 0.05;
        const bed = over && big && Math.min(big.x, big.y) > Math.min(usualBed.x, usualBed.y) ? { ...usualBed, x: big.x, y: big.y, z: big.z } : usualBed;
        if (bed.x === stage.cfg.bed.x && bed.y === stage.cfg.bed.y) return;
        Object.assign(stage.cfg.bed, bed);
        if (document.getElementById('tool-bed')?.getAttribute('aria-pressed') === 'true') stage.viewer.setBed({ x: bed.x, y: bed.y, margin: bed.margin });
    };
    const showResult = async (file: MapFile): Promise<void> => {
        made = file;
        stage.keep(file.uuid);         // a step back or a reload opens the same map again (docs/AH.md §2)
        wait(null);
        const n = file.map ?? {};
        const measured = n.method === 'measured' && !!n.groups?.length && !!n.design_url;
        const legend = $('map-legend'); const method = $('map-method');
        if (measured) {
            // the very solid that is printed, its triangles painted by what they show (the file keeps them sorted: n.groups);
            // a design that cannot be painted (an old answer) is shown in one colour, as it prints
            const geom = await loadGeometryFromUrl(n.design_url!);
            const flags = new Uint8Array(geom.getAttribute('position').count / 3);
            // the swatch's colour is what the eye should see; the viewer lights its faces in linear light, so the colour is
            // taken there first (given as it is, every colour came out pale). Only this page's design is painted this way.
            const linear = (v: number): number => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
            const rgb = n.groups!.map((g) => (hexRgb(g.hex) ?? hexRgb(cfg.design[g.part] ?? '#cccccc') ?? [0.8, 0.8, 0.8]).map(linear) as [number, number, number]);
            n.groups!.forEach((g, i) => flags.fill(i, g.from, g.to));
            const faces: FacePaint | null = n.groups![n.groups!.length - 1].to === flags.length ? { flags, color: (f) => rgb[f] ?? rgb[0] } : null;
            stage.show(geom, { kind: 'map', faces, plain: true });
            legend.querySelectorAll<HTMLElement>('[data-legend]').forEach((li) => li.classList.toggle('hidden', !n.groups!.some((g) => g.part === li.dataset.legend)));
            const project = $('map-project') as HTMLAnchorElement; project.classList.toggle('hidden', !n.project_url); if (n.project_url) project.href = n.project_url;
        } else if (file.stl_url) stage.show(await loadGeometryFromUrl(file.stl_url), { kind: 'map', regions: n.regions ?? null });
        legend.classList.toggle('hidden', !measured);
        $('map-one-colour').classList.toggle('hidden', !measured);
        // which way the map was made: from the survey's measurements, or (outside Czechia, the survey down) from OpenStreetMap
        const asked = file.tool?.params.type === 'place';
        method.textContent = !asked ? '' : measured ? t('map.method.measured') : t(n.fallback === 'outside' ? 'map.method.osm.outside' : 'map.method.osm');
        method.classList.toggle('hidden', !asked);
        const tiles = measured ? (n.tiles ?? []) : [];
        const panel = $('map-tiles');
        panel.classList.toggle('hidden', !tiles.length);
        $('map-tiles-detail').classList.toggle('hidden', !tiles.length);
        // a composition is a wide flat thing and its block is the longest: the details fold, so the viewer keeps its height
        ($('map-more') as HTMLDetailsElement).open = !tiles.length && roomy();
        if (tiles.length) {
            // a composition: the picture shows the whole, every tile is a print of its own and all of them are ONE order
            const mm = n.tile_mm ?? 180;
            bedFor(mm, mm);
            stage.status({ bbox: n.assembled ?? file.bbox, pieces: tiles.length, colors: 1, each: tiles.map(() => [mm, mm, n.assembled?.z ?? 30]) });
            $('map-tiles-list').innerHTML = tiles.map((tl) => `<li><a class="inline-block rounded-md border border-line px-2 py-0.5 text-xs hover:border-ink" href="${esc(`${cfg.home}?open=${tl.uuid}`)}" title="${esc(t('map.tiles.open', { l: tl.label }))}">${esc(tl.label)}</a></li>`).join('');
            // one tile at a time in its colours, on the tool changer (the admin): the way a single map of a place goes
            const inColours = document.getElementById('map-tiles-colours');
            if (inColours) {
                inColours.replaceChildren(...tiles.map((tl) => {
                    const li = document.createElement('li'); const b = document.createElement('button');
                    b.type = 'button'; b.className = 'rounded-md border border-line px-2 py-0.5 text-xs hover:border-ink'; b.textContent = tl.label; b.title = t('map.tiles.colours', { l: tl.label });
                    b.onclick = async () => { await orderColours(`${cfg.create}/${tl.uuid}/colours`); if (made === file) stage.go({ run: () => orderTilesColours(file), href: null, disabled: false, label: t('map.tiles.go.colours', { n: tiles.length }) }); };
                    li.append(b);
                    return li;
                }));
            }
            $('map-tiles-done').classList.add('hidden'); $('map-tiles-orders').classList.add('hidden');
            const price = $('map-tiles-price'); price.textContent = '';
            if (n.quote_url && !cfg.tileAdmin) {
                void post(n.quote_url, { material: stage.material() }).then(async (res) => {
                    const q = res.ok ? ((await res.json()) as { quote: TilesQuote | null }).quote : null;
                    if (made !== file) return;
                    price.textContent = q
                        ? t('map.tiles.price', { n: q.count, total: new Intl.NumberFormat(nf.resolvedOptions().locale, { style: 'currency', currency: q.currency, maximumFractionDigits: 0 }).format(q.total), g: new Intl.NumberFormat(nf.resolvedOptions().locale, { maximumFractionDigits: 1 }).format(q.grams / 1000) })
                        : t('map.tiles.price.none');
                }).catch(() => { price.textContent = t('map.tiles.price.none'); });
            }
            // the admin prints maps of tiles in colours on the tool changer only: every tile an order of its own (MapTileOrders)
            if (cfg.tileAdmin) { $('map-one-colour').classList.add('hidden'); stage.go({ run: () => orderTilesColours(file), href: null, disabled: false, label: t('map.tiles.go.colours', { n: tiles.length }) }); }
            else stage.go({ run: () => orderTiles(file), href: null, disabled: !n.order_url, label: t('map.tiles.go', { n: tiles.length }) });
        } else {
            if (file.bbox) bedFor(file.bbox.x, file.bbox.y);
            stage.status({ bbox: file.bbox, pieces: 1, colors: measured ? 1 : (n.parts ?? []).length });
            stage.fileDownloads(file, (p) => t(`map.part.${p}`));
            const one = `${cfg.home}?open=${file.uuid}`;
            // a map of a place: in its colours on the tool changer (its colour project as a painted file, MapColours), one colour by the link
            const colours = measured && n.colour_url ? n.colour_url : null;
            $('map-colour-order').classList.toggle('hidden', !colours);
            if (colours) $('map-one-colour').classList.add('hidden');
            const oneLink = $('map-order-one') as HTMLAnchorElement;
            oneLink.href = one;
            // one colour goes the same way: straight to its order where the page makes orders
            oneLink.onclick = (e) => { e.preventDefault(); void stage.leave(stage.ordered(one)); };
            if (colours) stage.go({ run: () => orderColours(colours), href: null, disabled: false, label: t('map.go.colours') });
            else stage.go({ href: one, disabled: false, label: t('param.go') });     // the page's own word for the next step (the calculator, or the farm)
        }
        const facts = $('map-facts');
        const laid = (n.monuments ?? []).filter((m) => !m.skipped && m.name).map((m) => m.name as string);
        // whose photographs the monuments' models were made after (author, licence): the credit Wikimedia Commons asks for
        const credited = (n.monuments ?? []).filter((m) => !m.skipped && m.name && m.credit?.author);
        const creditsEl = $('map-credits');
        creditsEl.replaceChildren();
        if (credited.length) {
            const [before, after = ''] = t('map.credits.photos', { list: '\u0000' }).split('\u0000');
            creditsEl.append(before);
            credited.forEach((m, k) => {
                const c = m.credit!;
                if (k) creditsEl.append('; ');
                creditsEl.append(`${m.name}: `);
                if (c.url && /^https:\/\/commons\.wikimedia\.org\//.test(c.url)) {
                    const a = document.createElement('a'); a.href = c.url; a.target = '_blank'; a.rel = 'noopener nofollow'; a.className = 'underline'; a.textContent = c.author ?? '';
                    creditsEl.append(a);
                } else creditsEl.append(c.author ?? '');
                if (c.licence) creditsEl.append(`, ${c.licence}`);
            });
            creditsEl.append(after);
        }
        creditsEl.classList.toggle('hidden', !credited.length);
        facts.textContent = tiles.length
            ? t('map.facts.tiles', { v: n.village ? `${n.village}: ` : '', n: tiles.length, mm: n.tile_mm ?? 180, c: n.cols ?? 1, r: n.rows ?? 1, x: n.assembled?.x ?? 0, y: n.assembled?.y ?? 0, s: n.scale ?? '', b: n.buildings ?? 0, t: nf.format(n.trees ?? 0) }) + (laid.length ? ` ${t('map.facts.place.monuments', { list: laid.join(', ') })}` : '')
            : measured
            ? t('map.facts.place', { b: n.buildings ?? 0, t: nf.format(n.trees ?? 0), s: n.scale ?? '', e: nf.format(n.exaggeration ?? 1) }) + (laid.length ? ` ${t('map.facts.place.monuments', { list: laid.join(', ') })}` : '')
            : n.type === 'landscape'
            ? t('map.facts.landscape', { h: nf.format(n.relief_m ?? 0), e: nf.format(Number((file.tool?.params.exaggeration as number | undefined) ?? 1)), d: n.osm_date ?? '' })
            : t('map.facts.city', { b: n.buildings ?? 0, s: n.roofs ?? 0, t: n.towers ?? 0, r: km(n.roads_m ?? 0), d: n.osm_date ?? '' });
        facts.classList.remove('hidden');
        const warned = (n.warnings ?? []).map((w) => cfg.i18n[`map.warn.${w}`] ? t(`map.warn.${w}`) : w);
        stage.warnings({ place: warned });
        // the same under the result: the panel has moved on to the colours by now and its list is out of sight
        const warnEl = $('map-warnings'); warnEl.textContent = warned.join(' '); warnEl.classList.toggle('hidden', !warned.length);
    };
    /** Every tile ordered in its colours (the admin): the colour files are read in the queue first, then the first tile's order opens. */
    const orderTilesColours = async (file: MapFile): Promise<void> => {
        const count = file.map?.tiles?.length ?? 0; const label = t('map.tiles.go.colours', { n: count });
        stage.go({ disabled: true, label: t('map.colours.preparing') }); stage.error(null);
        try {
            // (half a minute a tile, one after another in the queue)
            for (let i = 0; i < 100 + count * 20; i++) {
                const res = await post(`${cfg.create}/${file.uuid}/tiles/colours`, { wait: i > 0 });
                if (!res.ok) { stage.error(await errorOf(res)); break; }
                const b = (await res.json()) as { url?: string; ready?: number; of?: number };
                if (b.url) { window.location.assign(b.url); return; }
                stage.go({ disabled: true, label: t('map.tiles.colours.preparing', { r: b.ready ?? 0, of: b.of ?? count }) });
                await new Promise((r) => setTimeout(r, 3000));
            }
        } catch { stage.error(t('param.preview_failed')); }
        stage.go({ disabled: false, label });
    };
    /** The composition ordered: ONE order for all its tiles (the farm prints them as its parts); the page goes to it. */
    const orderTiles = async (file: MapFile): Promise<void> => {
        const url = file.map?.order_url; if (!url) return;
        stage.go({ disabled: true, label: t('map.tiles.ordering') });
        stage.busy(true); stage.error(null);
        try {
            const res = await post(url, { material: stage.material() });
            if (!res.ok) { stage.error(await errorOf(res)); stage.go({ disabled: false, label: t('map.tiles.go', { n: file.map?.tiles?.length ?? 0 }) }); return; }
            const b = (await res.json()) as { order: { url: string; tiles: number } };
            const done = $('map-tiles-done'); done.textContent = t('map.tiles.ordered', { n: b.order.tiles }); done.classList.remove('hidden');
            const list = $('map-tiles-orders');
            list.innerHTML = `<li><a class="underline" href="${esc(b.order.url)}">${esc(t('map.tiles.order'))}</a></li>`;
            list.classList.remove('hidden');
            stage.go({ href: b.order.url, run: null, disabled: false, label: t('map.tiles.order') });
            window.location.assign(b.order.url);
        } catch {
            stage.error(t('param.preview_failed')); stage.go({ disabled: false, label: t('map.tiles.go', { n: file.map?.tiles?.length ?? 0 }) });
        } finally {
            stage.busy(false);
        }
    };
    const create = async (): Promise<void> => {
        // a name typed and not looked up yet: looked up now, the first place it means is taken
        if (!place && ($('map-place') as HTMLInputElement).value.trim().length >= 2) await search(true);
        if (!place) { stage.reveal('place', $('map-place')); return; }
        stage.go({ disabled: true, label: t('map.creating') });
        stage.busy(true); stage.error(null);
        try {
            const res = await post(cfg.create, { params: params() });
            if (!res.ok) { stage.error(await errorOf(res)); stage.go({ disabled: false, label: t('map.go') }); return; }
            const queued = composition() ? 'map.queued.tiles' : type() === 'place' ? 'map.queued.place' : 'map.queued';
            const empty = document.getElementById('tool-empty'); if (empty && !made) empty.textContent = t(queued);
            wait(queued);
            const file = await untilDone((await res.json()).file as MapFile);
            if (file.status !== 'ready') {
                const code = (file.error ?? 'map_failed').replace(/:.*$/, '');
                wait(null);
                stage.error(cfg.i18n[`map.error.${code}`] ? t(`map.error.${code}`) : t('map.failed'));
                stage.go({ disabled: false, label: t('map.go') });
                if (empty && !made) empty.textContent = t('map.empty.chosen');       // (the empty viewer went on saying "the model is in the queue")
                return;
            }
            await showResult(file);
            stage.reveal('colors');
        } catch {
            stage.error(t('param.preview_failed')); stage.go({ disabled: false, label: t('map.go') });
            const empty = document.getElementById('tool-empty'); if (empty && !made) empty.textContent = t('map.empty.chosen');
        } finally {
            stage.busy(false);
        }
    };
    stage.go({ run: create, disabled: true, label: t('map.go') });

    form.addEventListener('input', (e) => {
        const el = e.target as HTMLInputElement;
        if (el.dataset.param) syncRange(el);
        if (el.dataset.choice === 'type' || el.dataset.choice === 'roads') {
            const parts = partsNow();
            Object.keys(partColors).forEach((p) => { if (!parts.includes(p)) delete partColors[p]; });
        }
        // another grid: the tiles picked in the old one mean nothing in it; a large scale starts with the ground as it is
        // (enlarged 1.5 times, the hill of Útušice would be over 10 cm tall at 1 : 500)
        if (['type', 'area', 'side', 'scale', 'edge', 'plate', 'cols', 'rows'].includes(el.dataset.choice ?? '')) picks(null);
        if (el.dataset.choice === 'scale' && tileScale()) { const one = form.querySelector<HTMLInputElement>('[data-choice="ground"][value="1"]'); if (one) one.checked = true; }
        applyWhen();
        // a change after a map was made means another map: the main action makes it (the link to the old one goes), the old result stays on show
        if (made) stage.go({ run: create, href: null, disabled: !place, label: t('map.go') });
        if (el.dataset.text !== 'name' && el.id !== 'map-place-name' && el.id !== 'map-link') previewSoon();   // (a link being pasted is not a setting of the map)
    });
    form.addEventListener('submit', (e) => e.preventDefault());

    // a stored design opened again ("edit" from the calculator): the same place and settings, the model on the stage
    const reopen = async (uuid: string): Promise<void> => {
        try {
            const file = (await stage.fetchFile(uuid)) as MapFile;
            if (file.tool?.kind !== 'map') return;
            const p = file.tool.params;
            Object.entries(p).forEach(([k, v]) => {
                const num = fieldOf(k); if (num) { num.value = String(v); syncRange(num); }
                const txt = form.querySelector<HTMLInputElement>(`[data-text="${k}"]`); if (txt) { txt.value = String(v ?? ''); txt.dataset.typed = '1'; }
                const flag = form.querySelector<HTMLInputElement>(`[data-flag="${k}"]`); if (flag) flag.checked = Boolean(v);
                const choice = form.querySelector<HTMLInputElement>(`[data-choice="${k}"][value="${String(v)}"]`); if (choice) choice.checked = true;
            });
            if (p.type === 'place') ($('map-place-name') as HTMLInputElement).value = String(p.name ?? '');
            // a scale typed in (no chip has it)
            if (scalePick && Number(p.scale) > 0 && !form.querySelector(`[data-choice="scale"][value="${String(p.scale)}"]`)) { setScale(Number(p.scale)); scalePick.checked = true; }
            if (Array.isArray(p.pick)) picks(p.pick.map(String));
            // a side of its own (no preset has it): the chip of its own, with the metres
            if (p.type === 'place' && (p.area ?? 'window') === 'window' && !(cfg.sides.place ?? []).includes(Number(p.side))) {
                const m = ownMetres(String(p.side ?? '')); if (m !== null && ownPick) { setOwn(m); ownPick.checked = true; }
            }
            Object.entries((p.part_colors as Record<string, { hex?: string }> | undefined) ?? {}).forEach(([part, c]) => { if (c?.hex) partColors[part] = c.hex; });
            applyWhen();
            if (typeof p.lat === 'number' && typeof p.lon === 'number') {
                place = { name: String(p.place ?? ''), kind: '', country: '', display: String(p.place ?? ''), lat: p.lat, lon: p.lon };
                ($('map-place') as HTMLInputElement).value = place.name;
                const chosen = $('map-chosen'); chosen.textContent = t('map.place.chosen', { name: place.name || `${p.lat}, ${p.lon}` }); chosen.classList.remove('hidden');
                showCentre();
            }
            if (file.status === 'ready') await showResult(file);
            // (the dots that say the phase end here: a map opened again while it is still being made used to keep them over the model)
            else if (file.status !== 'failed') { try { const done = await untilDone(file); if (done.status === 'ready') await showResult(done); else wait(null); } finally { stage.busy(false); } }
            previewSoon(0);
        } catch { /* a design that is gone: the page stays empty */ }
    };
    applyWhen();
    if (cfg.from && /^[0-9a-f-]{36}$/.test(cfg.from)) void reopen(cfg.from);
    else {
        // a wish from the home page (docs/AN.md §25): the place it names is looked up and the map of it made right away, so
        // the page opens with the visitor's own town; a wish that names none ("a map of our town") is asked for it
        const wish = stage.cfg.intake as { params?: { place?: unknown }; ask?: { kind: string } | null } | null | undefined;
        const named = typeof wish?.params?.place === 'string' ? wish.params.place.trim() : '';
        const field = $('map-place') as HTMLInputElement;
        if (named.length >= 2) {
            field.value = named;
            // (the area from above first, then the model: both are made of the same data, fetched once)
            void search(true).then(async () => { if (!place) return; window.clearTimeout(previewTimer); await preview(); if (place && !made) void create(); });
        } else if (wish?.ask?.kind === 'place') {
            stage.reveal('place', field);
            field.focus({ preventScroll: true });
        }
    }
}
