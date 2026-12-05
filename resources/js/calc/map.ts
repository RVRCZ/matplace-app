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

interface Cfg { places: string; preview: string; create: string; home: string; files: string; from: string | null; sides: Record<string, number[]>; parts: Record<string, string[]>; colors: Record<string, string>; design: Record<string, string>; i18n: Record<string, string> }
interface Place { name: string; kind: string; country: string; display: string; lat: number; lon: number; exact?: boolean }
interface Group { part: string; from: number; to: number; hex: string }
interface Monument { name?: string; skipped?: string }
interface MapNotes { method?: string; fallback?: string; groups?: Group[]; trees?: number; exaggeration?: number; monuments?: Monument[]; design_url?: string; project_url?: string; stage?: string; scale?: string; buildings?: number; roofs?: number; towers?: number; roads_m?: number; osm_date?: string; relief_m?: number; warnings?: string[]; regions?: Region[]; parts?: string[]; type?: string }
type MapFile = FileInfo & { map?: MapNotes | null; tool?: { kind: string; params: Record<string, unknown>; url: string } | null };

export function bootMap(stage: Stage): void {
    const cfg = (window as unknown as { MP_MAP?: Cfg }).MP_MAP;
    const form = document.getElementById('map-form') as HTMLFormElement | null;
    if (!cfg || !form) return;
    const t = (k: string, r: Record<string, string | number> = {}) => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[k] ?? stage.t(k));
    const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;
    const nf = stage.nf;
    const km = (m: number): string => new Intl.NumberFormat(nf.resolvedOptions().locale, { maximumFractionDigits: 1 }).format(m / 1000);     // "16,3 km"
    const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    const post = (url: string, body: Record<string, unknown>) => fetch(url, { method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(body) });
    const firstError = (b: { message?: string; errors?: Record<string, string[]> }, status = 0) => (status === 429 ? (b.message ?? t('param.too_fast')) : Object.values(b.errors ?? {})[0]?.[0] ?? (status >= 500 ? undefined : b.message) ?? t(status >= 500 || status === 0 ? 'param.preview_failed' : 'param.failed'));
    const errorOf = async (res: Response): Promise<string> => { try { return firstError(await res.json(), res.status); } catch { return firstError({}, res.status); } };

    let place: Place | null = null;
    let searched = '';                       // the words the chosen place was found by
    let previewSeq = 0; let previewTimer = 0; let polling = 0;
    let made: MapFile | null = null;
    const partColors: Record<string, string> = {};

    const type = (): string => form.querySelector<HTMLInputElement>('[data-choice="type"]:checked')?.value ?? 'city';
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
        if (p.type === 'place') p.name = ($('map-place-name') as HTMLInputElement).value;
        if (place) { p.lat = place.lat; p.lon = place.lon; p.place = place.name; }
        p.part_colors = Object.fromEntries(partsNow().map((part) => [part, partColors[part] ?? cfg.colors[part]]));
        return p;
    };
    const fieldOf = (id: string): HTMLInputElement | null => form.querySelector<HTMLInputElement>(`[data-param="${id}"]`);
    const syncRange = (num: HTMLInputElement): void => { const r = form.querySelector<HTMLInputElement>(`[data-range="${num.dataset.param}"]`); if (r && r.value !== num.value) r.value = num.value; };
    form.querySelectorAll<HTMLInputElement>('[data-range]').forEach((r) => r.addEventListener('input', (e) => {
        const num = fieldOf(r.dataset.range!); if (!num) return;
        e.stopPropagation(); num.value = r.value; num.dispatchEvent(new Event('input', { bubbles: true }));
    }));

    /** What belongs to one kind of map only (data-when="type=city"), to the frame (frame=on): folded away otherwise. */
    const applyWhen = (): void => {
        const p = params();
        form.querySelectorAll<HTMLElement>('[data-when]').forEach((el) => {
            const [key, list] = el.dataset.when!.split('=');
            const now = typeof p[key] === 'boolean' ? (p[key] ? 'on' : 'off') : String(p[key] ?? '');
            el.classList.toggle('hidden', !list.split(',').includes(now));
        });
        // the ranges a kind of map offers; a range the kind does not offer falls back to its middle one
        const offered = cfg.sides[type()] ?? [];
        let ok = false;
        form.querySelectorAll<HTMLElement>('[data-side-for]').forEach((label) => {
            const input = label.querySelector<HTMLInputElement>('input')!;
            const on = offered.includes(Number(input.value));
            label.classList.toggle('hidden', !on);
            if (on && input.checked) ok = true;
        });
        if (!ok) {
            const pick = form.querySelector<HTMLInputElement>(`[data-choice="side"][value="${offered[1] ?? offered[0]}"]`);
            if (pick) pick.checked = true;
        }
        renderParts();
        renderScale();
        // what the page says under the model: of a city's three colours, or of a place's one
        document.querySelectorAll<HTMLElement>('[data-map-tip]').forEach((el) => el.classList.toggle('hidden', (el.dataset.mapTip === 'place') !== (type() === 'place')));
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
        // a place from measurements: the plate picked, less the strip of the name
        const plate = Number(form.querySelector<HTMLInputElement>('[data-choice="plate"]:checked')?.value ?? 180) - (($('map-place-name') as HTMLInputElement).value.trim() ? 12 : 0);
        const k = side * 1000 / plate;
        const stepK = 10 ** Math.max(0, Math.floor(Math.log10(k)) - 1);
        $('map-scale-place').textContent = t('map.scale', { s: `1 : ${nf.format(Math.round(k / stepK) * stepK)}` });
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
        place = p;
        $('map-places').classList.add('hidden');
        const chosen = $('map-chosen'); chosen.textContent = t('map.place.chosen', { name: p.display || p.name }); chosen.classList.remove('hidden');
        const name = form.querySelector<HTMLInputElement>('[data-text="name"]');
        if (name && !name.dataset.typed) name.value = p.kind === 'point' ? '' : p.name;
        // another place after a map was made: the main action makes the next map again (a link would lead to the old one)
        stage.go(made ? { run: create, href: null, disabled: false, label: t('map.go') } : { disabled: false });
        // the empty stage says what comes next: the area is only chosen, the model shows up here once it is made (Stella, 20 Nov 2026)
        const empty = document.getElementById('tool-empty'); if (empty && !made) empty.textContent = t('map.empty.chosen');
        previewSoon(0);
    };
    /**
     * The places a name may mean. One place, or the place of that very name (`exact`: "Prahy" is Prague), is taken at
     * once and the others stay offered under it; `first` takes the first one whatever it is (a wish from the home
     * page named the place: the map opens with it, the visitor changes it in the list).
     */
    const search = async (first = false): Promise<void> => {
        const q = ($('map-place') as HTMLInputElement).value.trim();
        if (q.length < 2) return;
        searched = q;
        say(t('map.place.searching'));
        // the button itself shows that the search runs: the line under the field was easy to miss
        const button = $('map-search') as HTMLButtonElement; button.disabled = true; button.setAttribute('aria-busy', 'true');
        const words = button.lastChild; const was = words?.textContent ?? ''; if (words) words.textContent = t('map.place.searching');
        $('map-places').classList.add('hidden');
        try {
            const res = await post(cfg.places, { q });
            if (!res.ok) { say(await errorOf(res)); return; }
            let places = (await res.json()).places as Place[];
            if (!places.length) { say(t('map.place.none')); return; }
            if (places.length === 1) { say(null); choose(places[0]); return; }
            if (first || places[0].exact) { choose(places[0]); places = places.slice(1); say(t('map.place.others')); } else say(t('map.place.pick'));
            const list = $('map-places'); list.innerHTML = '';
            places.forEach((p) => {
                const b = document.createElement('button');
                b.type = 'button'; b.className = 'block w-full rounded-lg border border-line px-3 py-2 text-left text-sm hover:border-ink';
                b.innerHTML = `<span class="font-medium text-ink">${esc(p.name)}</span> <span class="text-muted">· ${esc([p.kind, p.country].filter(Boolean).join(' · '))}</span><span class="block truncate text-xs text-muted">${esc(p.display)}</span>`;
                b.onclick = () => { say(null); choose(p); };
                list.appendChild(b);
            });
            list.classList.remove('hidden');
        } catch { say(t('param.preview_failed')); } finally { button.disabled = false; button.removeAttribute('aria-busy'); if (words) words.textContent = was; }
    };
    $('map-search').onclick = () => { void search(); };
    ($('map-place') as HTMLInputElement).addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); void search(); } });
    // another name typed over the chosen place: the old place is no longer what the map is of (it used to stay, and "Vytvořit
    // mapu" made the old town again); the name is looked up when the field is left, or by the main button itself
    ($('map-place') as HTMLInputElement).addEventListener('input', (e) => {
        const typed = (e.target as HTMLInputElement).value.trim();
        if (place && typed === searched) return;
        if (place) { place = null; $('map-chosen').classList.add('hidden'); $('map-preview-box').classList.add('hidden'); }
        stage.go({ run: create, href: null, disabled: typed.length < 2, label: t('map.go') });
    });
    ($('map-place') as HTMLInputElement).addEventListener('change', (e) => { const typed = (e.target as HTMLInputElement).value.trim(); if (typed.length >= 2 && typed !== searched) void search(); });
    form.querySelector<HTMLInputElement>('[data-text="name"]')?.addEventListener('input', (e) => { (e.target as HTMLInputElement).dataset.typed = '1'; });

    // ── the area from above: the server draws it from the data the model is built from ──
    const preview = async (): Promise<void> => {
        if (!place) return;
        const mine = ++previewSeq;
        const box = $('map-preview-box'); const busy = $('map-preview-busy'); const img = $('map-preview') as HTMLImageElement;
        box.classList.remove('hidden'); busy.classList.remove('hidden'); busy.classList.add('flex');
        try {
            const res = await post(cfg.preview, { params: params() });
            if (mine !== previewSeq) return;
            if (!res.ok) { stage.error(await errorOf(res)); return; }
            const meta = JSON.parse(res.headers.get('X-Map-Meta') ?? '{}') as { buildings?: number; roads_m?: number; scale?: string; relief_m?: number; method?: string };
            const url = URL.createObjectURL(await res.blob());
            img.onload = () => URL.revokeObjectURL(url);
            img.src = url;
            $('map-preview-facts').textContent = type() === 'place'
                ? t(meta.method === 'measured' ? 'map.place.preview.facts.place' : 'map.place.preview.facts.osm', { s: meta.scale ?? '' })
                : type() === 'landscape'
                ? t('map.place.preview.facts.landscape', { h: nf.format(meta.relief_m ?? 0), s: meta.scale ?? '' })
                : t('map.place.preview.facts', { b: meta.buildings ?? 0, r: km(meta.roads_m ?? 0), s: meta.scale ?? '' });
            stage.error(null);
        } catch {
            if (mine === previewSeq) stage.error(t('param.preview_failed'));
        } finally {
            if (mine === previewSeq) { busy.classList.add('hidden'); busy.classList.remove('flex'); }
        }
    };
    const previewSoon = (ms = 400): void => { window.clearTimeout(previewTimer); previewTimer = window.setTimeout(() => { void preview(); }, ms); };
    // a click in the picture of the area moves the centre of the map there (the picture shows the window, north up)
    ($('map-preview') as HTMLImageElement).addEventListener('click', (e) => {
        if (!place) return;
        const box = (e.currentTarget as HTMLElement).getBoundingClientRect();
        const side = Number(form.querySelector<HTMLInputElement>('[data-choice="side"]:checked')?.value ?? 1000);
        const fx = (e.clientX - box.left) / box.width - 0.5; const fy = 0.5 - (e.clientY - box.top) / box.height;
        const lat = place.lat + fy * side / 111320;
        const lon = place.lon + fx * side / (111320 * Math.cos(place.lat * Math.PI / 180));
        if (Math.abs(lat) > 85 || Math.abs(lon) > 180) return;
        place = { ...place, lat: Math.round(lat * 1e6) / 1e6, lon: Math.round(lon * 1e6) / 1e6 };
        const chosen = $('map-chosen'); chosen.textContent = t('map.place.moved', { name: `${place.lat.toFixed(5)}, ${place.lon.toFixed(5)}` });
        if (made) stage.go({ run: create, href: null, disabled: false, label: t('map.go') });
        previewSoon(0);
    });

    // ── the model, made in the queue ──
    const wait = (k: string | null, p: Record<string, string | number> = {}): void => { const el = $('map-wait'); el.textContent = k ? t(k, p) : ''; el.classList.toggle('hidden', !k); };
    const untilDone = async (info: MapFile): Promise<MapFile> => {
        const mine = ++polling;
        for (let i = 0; i < 400 && info.status !== 'ready' && info.status !== 'failed'; i++) {
            const phase = info.map?.stage ?? 'queued';
            wait(cfg.i18n[`map.stage.${phase}`] ? `map.stage.${phase}` : 'map.creating');
            await new Promise((r) => setTimeout(r, 1500));
            if (mine !== polling) return info;
            info = (await stage.fetchFile(info.uuid)) as MapFile;
        }
        return info;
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
            const rgb = n.groups!.map((g) => hexRgb(g.hex) ?? hexRgb(cfg.design[g.part] ?? '#cccccc') ?? [0.8, 0.8, 0.8] as [number, number, number]);
            n.groups!.forEach((g, i) => flags.fill(i, g.from, g.to));
            const faces: FacePaint | null = n.groups![n.groups!.length - 1].to === flags.length ? { flags, color: (f) => rgb[f] ?? rgb[0] } : null;
            stage.show(geom, { kind: 'map', faces, plain: true });
            legend.querySelectorAll<HTMLElement>('[data-legend]').forEach((li) => li.classList.toggle('hidden', !n.groups!.some((g) => g.part === li.dataset.legend)));
            const project = $('map-project') as HTMLAnchorElement; project.classList.toggle('hidden', !n.project_url); if (n.project_url) project.href = n.project_url;
        } else if (file.stl_url) stage.show(await loadGeometryFromUrl(file.stl_url), { kind: 'map', regions: n.regions ?? null });
        legend.classList.toggle('hidden', !measured);
        // which way the map was made: from the survey's measurements, or (outside Czechia, the survey down) from OpenStreetMap
        const asked = file.tool?.params.type === 'place';
        method.textContent = !asked ? '' : measured ? t('map.method.measured') : t(n.fallback === 'outside' ? 'map.method.osm.outside' : 'map.method.osm');
        method.classList.toggle('hidden', !asked);
        stage.status({ bbox: file.bbox, pieces: 1, colors: measured ? 1 : (n.parts ?? []).length });
        stage.fileDownloads(file, (p) => t(`map.part.${p}`));
        stage.go({ href: `${cfg.home}?open=${file.uuid}`, disabled: false, label: t('param.go') });     // the page's own word for the next step (the calculator, or the farm)
        const facts = $('map-facts');
        const laid = (n.monuments ?? []).filter((m) => !m.skipped && m.name).map((m) => m.name as string);
        facts.textContent = measured
            ? t('map.facts.place', { b: n.buildings ?? 0, t: nf.format(n.trees ?? 0), s: n.scale ?? '', e: nf.format(n.exaggeration ?? 1) }) + (laid.length ? ` ${t('map.facts.place.monuments', { list: laid.join(', ') })}` : '')
            : n.type === 'landscape'
            ? t('map.facts.landscape', { h: nf.format(n.relief_m ?? 0), e: nf.format(Number((file.tool?.params.exaggeration as number | undefined) ?? 1)), d: n.osm_date ?? '' })
            : t('map.facts.city', { b: n.buildings ?? 0, s: n.roofs ?? 0, t: n.towers ?? 0, r: km(n.roads_m ?? 0), d: n.osm_date ?? '' });
        facts.classList.remove('hidden');
        stage.warnings({ place: (n.warnings ?? []).map((w) => cfg.i18n[`map.warn.${w}`] ? t(`map.warn.${w}`) : w) });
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
            const empty = document.getElementById('tool-empty'); if (empty && !made) empty.textContent = t(type() === 'place' ? 'map.queued.place' : 'map.queued');
            wait(type() === 'place' ? 'map.queued.place' : 'map.queued');
            const file = await untilDone((await res.json()).file as MapFile);
            if (file.status !== 'ready') {
                const code = (file.error ?? 'map_failed').replace(/:.*$/, '');
                wait(null);
                stage.error(cfg.i18n[`map.error.${code}`] ? t(`map.error.${code}`) : t('map.failed'));
                stage.go({ disabled: false, label: t('map.go') });
                return;
            }
            await showResult(file);
            stage.reveal('colors');
        } catch {
            stage.error(t('param.preview_failed')); stage.go({ disabled: false, label: t('map.go') });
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
        applyWhen();
        // a change after a map was made means another map: the main action makes it (the link to the old one goes), the old result stays on show
        if (made) stage.go({ run: create, href: null, disabled: !place, label: t('map.go') });
        if (el.dataset.text !== 'name') previewSoon();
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
            Object.entries((p.part_colors as Record<string, { hex?: string }> | undefined) ?? {}).forEach(([part, c]) => { if (c?.hex) partColors[part] = c.hex; });
            applyWhen();
            if (typeof p.lat === 'number' && typeof p.lon === 'number') {
                place = { name: String(p.place ?? ''), kind: '', country: '', display: String(p.place ?? ''), lat: p.lat, lon: p.lon };
                ($('map-place') as HTMLInputElement).value = place.name;
                const chosen = $('map-chosen'); chosen.textContent = t('map.place.chosen', { name: place.name || `${p.lat}, ${p.lon}` }); chosen.classList.remove('hidden');
            }
            if (file.status === 'ready') await showResult(file);
            else if (file.status !== 'failed') { const done = await untilDone(file); if (done.status === 'ready') await showResult(done); }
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
