/**
 * Field salespeople's offers of municipality models (docs/W.md section 17): the new-offer page (the place from the ČÚZK search, the
 * cut-out, the aerial preview, the 3D model of the map tool built in the queue, the price at once), the copy-link buttons of the list,
 * and the 3D preview on the recipient's public page. The map tool's own API does the work (MapApiController); this page only asks it.
 */
import type { FacePaint } from './viewer';
import { Viewer, hexRgb } from './viewer';
import { loadGeometryFromUrl } from './loaders';

interface Cfg { suggest: string; pick: string; locate: string; move: string; preview: string; create: string; price: string; files: string; design: Record<string, string>; ownSide?: { min: number; max: number; step: number }; state: State | null; i18n: Record<string, string> }
interface State { id: number; sent: boolean; params: Record<string, unknown>; place: Place; model: string | null; frame: boolean; label: boolean }
interface Place { name: string; lat: number; lon: number; display?: string; kind?: string }
interface Suggestion { text: string; key: string; kind: string }
interface Group { part: string; from: number; to: number; hex: string }
interface Price { tiles: number; unit: number; tiles_total: number; discount_percent: number; discount: number; frame: number; label: number; net: number; vat_percent: number; vat: number; gross: number }
interface Facts { tiles: number; cols: number; rows: number; plate: number; side_m: number; assembled: { x: number; y: number }; scale: string; village: string }
interface FileInfo { uuid: string; status: string; error?: string | null; map?: { stage?: string; groups?: Group[]; design_url?: string; method?: string } | null }

const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
const post = (url: string, body: Record<string, unknown>): Promise<Response> => fetch(url, { method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(body) });
const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));

/** The triangles of a measured map painted by what they show (the file keeps them sorted: `groups`), in the colours of the design. */
function paintOf(groups: Group[], count: number, design: Record<string, string>): FacePaint | null {
    if (!groups.length || groups[groups.length - 1].to !== count) return null;
    const linear = (v: number): number => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
    const rgb = groups.map((g) => (hexRgb(g.hex) ?? hexRgb(design[g.part] ?? '#cccccc') ?? [0.8, 0.8, 0.8]).map(linear) as [number, number, number]);
    const flags = new Uint8Array(count);
    groups.forEach((g, i) => flags.fill(i, g.from, g.to));
    return { flags, color: (f) => rgb[f] ?? rgb[0] };
}

async function showModel(viewer: Viewer, url: string, groups: Group[], design: Record<string, string>): Promise<void> {
    const geom = await loadGeometryFromUrl(url);
    const faces = paintOf(groups, geom.getAttribute('position').count / 3, design);
    viewer.setGeometry(geom, 1, 'map', null, faces, true);
}

export function bootSales(): void {
    // the list: "copy the link" of an offer's public page
    document.querySelectorAll<HTMLButtonElement>('[data-copy]').forEach((b) => {
        b.addEventListener('click', async () => {
            const text = b.dataset.copy ?? '';
            const was = b.textContent ?? '';
            try { await navigator.clipboard.writeText(text); b.textContent = b.dataset.copied ?? '✓'; } catch { window.prompt('', text); }
            window.setTimeout(() => { b.textContent = was; }, 1800);
        });
    });
    // the recipient's page: the model in 3D, painted as the map tool paints it
    document.querySelectorAll<HTMLCanvasElement>('canvas[data-offer-stl]').forEach((canvas) => {
        try {
            const viewer = new Viewer(canvas);
            void showModel(viewer, canvas.dataset.offerStl as string, JSON.parse(canvas.dataset.groups ?? '[]') as Group[], JSON.parse(canvas.dataset.design ?? '{}') as Record<string, string>)
                .catch(() => canvas.classList.add('hidden'));
        } catch { canvas.classList.add('hidden'); }
    });
    bootOfferForm();
}

function bootOfferForm(): void {
    const cfg = (window as unknown as { MP_SALES?: Cfg }).MP_SALES;
    const form = document.getElementById('sales-form') as HTMLFormElement | null;
    if (!cfg || !form) return;
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const t = (k: string, r: Record<string, string | number> = {}): string => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[k] ?? k);
    const nf = new Intl.NumberFormat(document.documentElement.lang || 'cs');
    const czk = new Intl.NumberFormat(document.documentElement.lang || 'cs', { style: 'currency', currency: 'CZK', maximumFractionDigits: 0 });
    const sent = !!cfg.state?.sent;

    let place: Place | null = cfg.state?.place ?? null;
    let model: string | null = cfg.state?.model ?? null;     // the built model's uuid
    let builtKey: string | null = null;                       // the settings the model on show was built of
    let viewer: Viewer | null = null;
    let previewSeq = 0; let priceSeq = 0; let suggestSeq = 0; let polling = 0;
    let previewTimer = 0; let priceTimer = 0; let suggestTimer = 0;

    const pick = (key: string): string => form.querySelector<HTMLInputElement>(`[data-so="${key}"]:checked`)?.value ?? '';
    const area = (): string => pick('area') || 'window';
    const composition = (): boolean => area() !== 'window';
    const params = (): Record<string, unknown> => {
        const p: Record<string, unknown> = { type: 'place', area: area(), side: pick('side'), plate: pick('plate'), ground: '1.5', name: '',
            cols: area() === 'rect' ? pick('cols') : '1', rows: area() === 'rect' ? pick('rows') : '1' };
        form.querySelectorAll<HTMLInputElement>('[data-so-flag]').forEach((i) => { p[i.dataset.soFlag!] = i.checked; });
        if (place) { p.lat = place.lat; p.lon = place.lon; p.place = place.name; }
        return p;
    };
    const keyOf = (p: Record<string, unknown>): string => JSON.stringify(['lat', 'lon', 'area', 'side', 'plate', 'cols', 'rows', 'trees', 'monuments'].map((k) => p[k]));

    // ── what depends on the extent: the rectangle's columns and rows; a tile shows 150 to 500 m ──
    const applyWhen = (): void => {
        form.querySelectorAll<HTMLElement>('[data-so-when]').forEach((el) => el.classList.toggle('hidden', el.dataset.soWhen !== area()));
        let ok = false;
        form.querySelectorAll<HTMLElement>('[data-so-side]').forEach((label) => {
            const on = !composition() || label.dataset.tileSide === '1';
            label.classList.toggle('hidden', !on);
            if (on && label.querySelector<HTMLInputElement>('input')!.checked) ok = true;
        });
        if (!ok) { const fallback = form.querySelector<HTMLInputElement>('[data-so="side"][value="250"]:not(#so-side-own-pick)'); if (fallback) fallback.checked = true; }
        // the side of its own: its metres show while it is picked
        const ownBox = $('so-side-own-box'); const ownOn = !composition() && !!ownPick?.checked;
        ownBox.classList.toggle('hidden', !ownOn); ownBox.classList.toggle('inline-flex', ownOn);
    };
    // ── one window may have a side of its own (MapBuilder::OWN_SIDE): the chip's radio carries the metres typed ──
    const own = cfg.ownSide ?? { min: 150, max: 1000, step: 10 };
    const ownPick = document.getElementById('so-side-own-pick') as HTMLInputElement | null;
    const ownField = document.getElementById('so-side-own') as HTMLInputElement | null;
    const ownMetres = (v: string): number | null => { const n = Number(v); return v.trim() === '' || !Number.isFinite(n) || n <= 0 ? null : Math.max(own.min, Math.min(own.max, Math.round(n))); };
    ownField?.addEventListener('change', () => {
        const m = ownMetres(ownField.value) ?? Number(ownPick?.value ?? own.max);
        ownField.value = String(m);
        if (ownPick) { ownPick.value = String(m); ownPick.checked = true; }
    });
    ownPick?.addEventListener('change', () => { if (ownPick.checked && ownField) window.setTimeout(() => { ownField.focus({ preventScroll: true }); ownField.select(); }, 0); });

    // ── the place: the register's suggestions (ČÚZK), a link or coordinates read by the server ──
    const say = (text: string | null): void => { const el = $('so-place-state'); el.textContent = text ?? ''; el.classList.toggle('hidden', !text); };
    const kindText = (kind: string): string => cfg.i18n[`map.kind.${kind}`] ?? cfg.i18n['map.kind.place'] ?? '';
    const choose = (p: Place): void => {
        place = p;
        $('so-places').classList.add('hidden');
        const chosen = $('so-chosen'); chosen.textContent = t('chosen', { name: p.display || p.name }); chosen.classList.remove('hidden');
        ($('so-place-name') as HTMLInputElement).value = p.name;
        const muni = $('so-municipality') as HTMLInputElement;
        if (!muni.value.trim() || muni.dataset.auto === '1') { muni.value = p.name.replace(/^(obec|město|městys)\s+/i, ''); muni.dataset.auto = '1'; }
        ($('so-build') as HTMLButtonElement).disabled = sent;
        showCentre();
        changed();
    };
    $('so-municipality').addEventListener('input', (e) => { (e.target as HTMLElement).dataset.auto = '0'; });

    // ── one window moved before it is built (as on /tools/map): the server moves the centre by metres, inside Czechia ──
    const sideNow = (): number => Number(pick('side') || 500);
    const showCentre = (): void => { $('so-move-centre').textContent = place ? t('map.move.centre', { lat: place.lat.toFixed(5), lon: place.lon.toFixed(5) }) : ''; };
    let moving = false;
    const moveBy = async (north: number, east: number): Promise<void> => {
        if (!place || sent || composition() || moving || (Math.abs(north) < 0.5 && Math.abs(east) < 0.5)) return;
        moving = true;
        const said = $('so-move-centre'); said.textContent = t('map.move.moving');
        try {
            const res = await post(cfg.move, { lat: place.lat, lon: place.lon, north_m: Math.round(north), east_m: Math.round(east) });
            if (!res.ok) { showCentre(); said.textContent = `${said.textContent} · ${await reason(res)}`; return; }
            const p = (await res.json()).place as Place;
            place = { ...place, lat: p.lat, lon: p.lon };
            showCentre();
            changed();
        } catch { showCentre(); } finally { moving = false; }
    };
    form.querySelectorAll<HTMLButtonElement>('[data-so-move]').forEach((b) => b.addEventListener('click', () => {
        const q = sideNow() / 4; const way = b.dataset.soMove;
        void moveBy(way === 'n' ? q : way === 's' ? -q : 0, way === 'e' ? q : way === 'w' ? -q : 0);
    }));
    const shot = $('so-aerial') as HTMLImageElement;
    let drag: { x: number; y: number; far: boolean } | null = null;
    shot.addEventListener('pointerdown', (e) => { if (!place || sent || composition()) return; drag = { x: e.clientX, y: e.clientY, far: false }; shot.setPointerCapture(e.pointerId); });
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
        if (far) void moveBy(dy / box.height * side, -dx / box.width * side);
    });
    shot.addEventListener('pointercancel', () => { drag = null; shot.style.transform = ''; });
    const offer = (list: Suggestion[]): void => {
        const box = $('so-places'); box.innerHTML = '';
        list.forEach((s) => {
            const b = document.createElement('button');
            b.type = 'button'; b.setAttribute('role', 'option'); b.className = 'block min-h-11 w-full rounded-lg border border-line px-3 py-2 text-left text-sm hover:border-ink';
            b.innerHTML = `<span class="font-medium text-ink">${esc(s.text)}</span> <span class="text-muted">· ${esc(kindText(s.kind))}</span>`;
            b.onmousedown = (e) => e.preventDefault();
            b.onclick = () => { void pickSuggestion(s); };
            box.appendChild(b);
        });
        box.classList.toggle('hidden', !list.length);
    };
    const reason = async (res: Response): Promise<string> => { try { const b = (await res.json()) as { message?: string; errors?: Record<string, string[]> }; return b.message ?? Object.values(b.errors ?? {})[0]?.[0] ?? t('preview.failed'); } catch { return t('preview.failed'); } };
    const pickSuggestion = async (s: Suggestion): Promise<void> => {
        ($('so-place') as HTMLInputElement).value = s.text; suggestSeq++;
        $('so-places').classList.add('hidden'); say(t('searching'));
        try {
            const res = await post(cfg.pick, { key: s.key, text: s.text });
            if (!res.ok) { say(await reason(res)); return; }
            say(null); choose((await res.json()).place as Place);
        } catch { say(t('preview.failed')); }
    };
    const isLink = (q: string): boolean => /:\/\/|^(?:[a-z0-9-]+\.)+[a-z]{2,}\//i.test(q) || (/\d/.test(q) && /^[-\d.,;\s°'"NSEWJVZ]+$/i.test(q) && (q.match(/\d+/g) ?? []).length >= 2);
    const search = async (): Promise<void> => {
        const q = ($('so-place') as HTMLInputElement).value.trim();
        if (q.length < 2) return;
        suggestSeq++; window.clearTimeout(suggestTimer); say(t('searching'));
        try {
            if (isLink(q)) {
                const res = await post(cfg.locate, { text: q });
                if (!res.ok) { say(await reason(res)); return; }
                say(null); choose((await res.json()).place as Place); return;
            }
            const res = await post(cfg.suggest, { q, whole: true });
            if (!res.ok) { say(await reason(res)); return; }
            const found = (await res.json()).suggestions as Suggestion[];
            if (!found.length) { say(t('none')); return; }
            if (found.length === 1) { await pickSuggestion(found[0]); return; }
            say(t('pick')); offer(found);
        } catch { say(t('preview.failed')); }
    };
    $('so-search').addEventListener('click', () => { void search(); });
    const field = $('so-place') as HTMLInputElement;
    field.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); void search(); } });
    field.addEventListener('input', () => {
        window.clearTimeout(suggestTimer);
        const q = field.value.trim();
        if (q.length < 2 || isLink(q)) { $('so-places').classList.add('hidden'); return; }
        suggestTimer = window.setTimeout(async () => {
            const seq = ++suggestSeq;
            try {
                const res = await post(cfg.suggest, { q });
                if (seq !== suggestSeq || !res.ok) return;
                const found = (await res.json()).suggestions as Suggestion[];
                if (seq === suggestSeq) { say(null); offer(found); }
            } catch { /* the button says what is wrong */ }
        }, 300);
    });

    // ── the aerial photograph at once (the map tool's preview of the window or of the composition's grid) ──
    const renderFacts = (f: Facts | null): void => {
        const el = $('so-facts');
        if (!f) { el.textContent = ''; return; }
        el.textContent = f.tiles > 1
            ? t('facts.tiles', { n: f.tiles, c: f.cols, r: f.rows, mm: f.plate, x: f.assembled.x, y: f.assembled.y, s: f.scale, v: f.village ? `${f.village}: ` : '' })
            : t('facts.one', { side: nf.format(f.side_m), plate: f.plate, s: f.scale });
    };
    const preview = async (): Promise<void> => {
        if (!place) return;
        const mine = ++previewSeq;
        $('so-preview-box').classList.remove('hidden'); $('so-preview-empty').classList.add('hidden');
        const busy = $('so-aerial-busy'); busy.classList.remove('hidden'); busy.classList.add('flex');
        try {
            const res = await post(cfg.preview, { params: params() });
            if (mine !== previewSeq) return;
            if (!res.ok) { $('so-facts').textContent = await reason(res); return; }
            const url = URL.createObjectURL(await res.blob());
            const img = $('so-aerial') as HTMLImageElement;
            img.onload = () => URL.revokeObjectURL(url);
            img.src = url;
        } catch { if (mine === previewSeq) $('so-facts').textContent = t('preview.failed'); } finally {
            if (mine === previewSeq) { busy.classList.add('hidden'); busy.classList.remove('flex'); }
        }
    };

    // ── the price at once, by the price list (the server counts it: the same numbers the offer is sent with) ──
    const price = async (): Promise<void> => {
        const box = $('so-price');
        if (!place) { box.innerHTML = `<p class="text-muted">${esc(t('no_place'))}</p>`; return; }
        const mine = ++priceSeq;
        box.classList.add('opacity-60');
        try {
            const res = await post(cfg.price, { params: params(), frame: ($('so-frame') as HTMLInputElement).checked, label: ($('so-label') as HTMLInputElement).checked, model: model && builtKey === keyOf(params()) ? model : null });
            if (mine !== priceSeq) return;
            if (!res.ok) { box.innerHTML = `<p class="text-warn">${esc(await reason(res))}</p>`; renderFacts(null); return; }
            const { price: p, facts } = (await res.json()) as { price: Price; facts: Facts };
            renderFacts(facts);
            const tilesKey = p.tiles === 1 ? 'price.tiles.one' : p.tiles <= 4 ? 'price.tiles.few' : 'price.tiles.many';
            const rows: [string, string][] = [[t(tilesKey, { n: p.tiles, unit: czk.format(p.unit) }), czk.format(p.tiles_total)]];
            if (p.discount > 0) rows.push([t('price.discount', { pct: nf.format(p.discount_percent) }), `− ${czk.format(p.discount)}`]);
            if (p.frame > 0) rows.push([t('price.frame'), czk.format(p.frame)]);
            if (p.label > 0) rows.push([t('price.label'), czk.format(p.label)]);
            box.innerHTML = `<table class="w-full" data-price-net="${p.net}" data-price-gross="${p.gross}"><tbody>${rows.map(([a, b]) => `<tr><td class="py-0.5">${esc(a)}</td><td class="py-0.5 text-right whitespace-nowrap">${esc(b)}</td></tr>`).join('')}
                <tr class="border-t border-line font-semibold"><td class="py-1">${esc(t('price.net'))}</td><td class="py-1 text-right whitespace-nowrap">${esc(czk.format(p.net))}</td></tr>
                <tr><td class="py-0.5">${esc(t('price.vat', { pct: nf.format(p.vat_percent) }))}</td><td class="py-0.5 text-right whitespace-nowrap">${esc(czk.format(p.vat))}</td></tr>
                <tr class="text-base font-bold"><td class="py-1">${esc(t('price.gross'))}</td><td class="py-1 text-right whitespace-nowrap">${esc(czk.format(p.gross))}</td></tr></tbody></table>`;
        } catch { if (mine === priceSeq) box.innerHTML = `<p class="text-warn">${esc(t('price.failed'))}</p>`; } finally { if (mine === priceSeq) box.classList.remove('opacity-60'); }
    };

    // ── the 3D model, built in the queue by the map tool (about a minute; a village of tiles longer): the form stays usable meanwhile ──
    const buildState = (text: string): void => { $('so-build-state').textContent = text; };
    const fetchFile = async (uuid: string): Promise<FileInfo> => (await (await fetch(`${cfg.files}/${uuid}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json()).file as FileInfo;
    const follow = async (info: FileInfo, key: string | null): Promise<void> => {
        const mine = ++polling;
        const button = $('so-build') as HTMLButtonElement;
        for (let i = 0; i < 1200 && info.status !== 'ready' && info.status !== 'failed'; i++) {
            const [phase, count] = (info.map?.stage ?? 'queued').split(':');
            buildState(t('build.stage', { stage: cfg.i18n[`map.stage.${phase}`] ? t(`map.stage.${phase}`, { i: count ?? '' }) : t('build.queued') }));
            await new Promise((r) => setTimeout(r, 2000));
            if (mine !== polling) return;
            try { info = await fetchFile(info.uuid); } catch { /* the next round asks again */ }
        }
        if (mine !== polling) return;
        if (info.status !== 'ready' || !info.map?.design_url) { buildState(t('build.failed')); button.disabled = sent; button.textContent = t('build.again'); return; }
        builtKey = key; model = info.uuid;
        buildState(t('build.ready'));
        button.textContent = t('build.again'); button.disabled = sent || builtKey === keyOf(params());
        $('so-viewer-box').classList.remove('hidden');
        viewer ??= new Viewer($('so-viewer') as HTMLCanvasElement);
        try { await showModel(viewer, info.map.design_url, info.map.groups ?? [], cfg.design); } catch { buildState(t('build.failed')); }
        void price();
    };
    const build = async (): Promise<void> => {
        if (!place) { say(t('no_place')); field.focus(); return; }
        const button = $('so-build') as HTMLButtonElement; button.disabled = true;
        const p = params();
        buildState(t('build.queued'));
        try {
            const res = await post(cfg.create, { params: p });
            if (!res.ok) { buildState(await reason(res)); button.disabled = false; return; }
            await follow((await res.json()).file as FileInfo, keyOf(p));
        } catch { buildState(t('build.failed')); button.disabled = false; }
    };
    $('so-build').addEventListener('click', () => { void build(); });

    /** A setting changed: a new preview and price; a model built of other settings is no longer the offer's. */
    const changed = (): void => {
        applyWhen();
        if (model && builtKey !== null && builtKey !== keyOf(params())) {
            buildState(t('build.stale'));
            ($('so-build') as HTMLButtonElement).disabled = sent || !place;
        }
        window.clearTimeout(previewTimer); previewTimer = window.setTimeout(() => { void preview(); }, 350);
        window.clearTimeout(priceTimer); priceTimer = window.setTimeout(() => { void price(); }, 150);
    };
    form.addEventListener('change', (e) => {
        const el = e.target as HTMLElement;
        if (el.closest('[data-locked]') && sent) return;
        if (el.matches('[data-so], [data-so-flag], #so-frame, #so-label, #so-side-own')) changed();
    });

    // the form goes as it is; the map's settings and the model that fits them ride along
    form.addEventListener('submit', () => {
        if (sent) return;
        ($('so-params') as HTMLInputElement).value = place ? JSON.stringify(params()) : '';
        ($('so-model') as HTMLInputElement).value = model && builtKey === keyOf(params()) ? model : '';
    });

    // an offer opened again: its settings, its preview, its model
    applyWhen();
    showCentre();
    if (cfg.state && place) {
        builtKey = keyOf({ ...params(), lat: place.lat, lon: place.lon });
        void preview(); if (!sent) void price();
        if (model) void fetchFile(model).then((info) => follow(info, builtKey)).catch(() => undefined);
    }
}
