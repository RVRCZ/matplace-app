/**
 * The tool page of a technical part (/tools/part, docs/AV.md round 2), as a module of the tool page: up to three photos with their meaning
 * and a sentence in the window of the viewer, the question about two or three dimensions with an estimate to confirm, the design (the dots
 * of the logo, then the model on the stage), and in the panel the dimensions as sliders, the colour, the range of the price and the way into
 * the order. The shape and the ways of the bust's page (figure.ts): a running or finished design has an address (?generation=<token>), the
 * button into the order is the page's own (Stage.go / Stage.leave), and when the machine cannot do it the page says so at once and offers
 * the customer's own model or an e-mail, never a person.
 *
 * The photos are not a form: the window holds three file inputs (data-slot-input) and this script posts what it has. A photo the server has
 * seen already (it came with the question) is not sent again with the design.
 */
import { focusCalm } from '../site/sticky';
import type { Stage } from './tool_page';
import type { FileInfo } from './api';
import { startParticles, viewerBox, type Particles } from './particles';
import { shrinkPhoto, overLimit } from './photo';
import { pickColor, paintSwatch } from './colors';
import { estimate, price, profilesFor, range, rangeFactors, shapeOf } from './rough';
import { price as money } from '../site/money';
import { exitBusy, exitDone, exitStage } from './exit_survey';
import { refusalOf, showRefusal, clearRefusals, type RefusalBody } from './refusal';

interface PartCfg { ask: string; design: string; later: string; color: string; show: string; home: string; maxMb: number; register: string | null; color_default: string; i18n: Record<string, string> }
interface Question { key: string; label: string; estimate: number; unit: string; min: number; max: number; step: number; source: string }
interface Asked { intake: string; ok: boolean; why: string; kind: string; note: string | null; failed: boolean; questions: Question[] }
interface Param { key: string; label: string; value: number; min: number; max: number; step: number; unit: string; source?: string }
interface Design { params: Param[]; echoes?: string[]; summary: string; notes: string | null; source_url: string | null; color?: string | null }
interface Generation { token: string; status: string; progress: number; error: string | null; kind: string | null; design: Design | null; file: FileInfo | null }

const ROLES = ['part', 'place', 'ruler'] as const;
type Role = typeof ROLES[number];
const FIELD: Record<Role, string> = { part: 'image', place: 'image_place', ruler: 'image_ruler' };

export function bootPart(stage: Stage): void {
    const found = (window as unknown as { MP_PART?: PartCfg }).MP_PART;
    const dropEl = document.getElementById('part-drop');
    if (!found || !dropEl) return;
    // a constant of its own: the functions below are declarations, which do not keep the check above
    const cfg: PartCfg = found;
    const drop: HTMLElement = dropEl;
    const t = (k: string, r: Record<string, string | number> = {}): string => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[k] ?? stage.t(k));
    const $ = <T extends HTMLElement>(id: string): T => document.getElementById(id) as T;
    const create = $('part-create') as HTMLButtonElement;
    const createText = create.querySelector<HTMLElement>('[data-create-text]')!;
    const blockerEl = $('part-blocker');
    const msgEl = $('part-msg');
    const failBox = $('part-fail');
    const text = $('part-text') as HTMLTextAreaElement;
    const consent = $('part-consent') as HTMLInputElement;
    const slot = (role: Role): HTMLElement => drop.querySelector<HTMLElement>(`[data-slot="${role}"]`)!;
    const input = (role: Role): HTMLInputElement => slot(role).querySelector<HTMLInputElement>('[data-slot-input]')!;

    let intake: string | null = stage.cfg.intake?.token ?? null;   // the router's wish, else the one the first question makes
    let asked: Asked | null = null;
    let asking = false;
    let busy = false;
    let made: FileInfo | null = null;
    let current: Generation | null = null;                        // the part on the stage
    let color = cfg.color_default;
    let dots: Particles | null = null;
    const sent = new Map<Role, File>();                            // the photos the server has (they came with the question)
    // a phone: the bar with the way on comes with the first model, not over an empty window (as the bust's page)
    const goBar = document.querySelector<HTMLElement>('[data-action-bar][data-for="tool-go"]');
    if (goBar) goBar.hidden = true;
    stage.go({ disabled: true });

    // ── the three places for a photo ───────────────────────────────────────────────────────────────────────
    const files = (): Role[] => ROLES.filter((r) => input(r).files?.length);
    const put = (role: Role, f: File): void => {
        const dt = new DataTransfer(); dt.items.add(f); input(role).files = dt.files;
        input(role).dispatchEvent(new Event('change'));
    };
    const free = (): Role => ROLES.find((r) => !input(r).files?.length) ?? 'part';
    const mark = (role: Role, bad: boolean): void => {
        slot(role).classList.toggle('border-red-600', bad);
        slot(role).classList.toggle('bg-red-50', bad);
    };
    const showSlot = (role: Role): void => {
        const f = input(role).files?.[0];
        const img = slot(role).querySelector<HTMLImageElement>('[data-slot-preview]')!;
        if (img.src.startsWith('blob:')) URL.revokeObjectURL(img.src);
        if (f) img.src = URL.createObjectURL(f); else img.removeAttribute('src');
        img.classList.toggle('hidden', !f);
        slot(role).querySelector('[data-slot-remove]')?.classList.toggle('hidden', !f);
    };
    ROLES.forEach((role) => {
        const el = slot(role);
        el.querySelector('[data-slot-pick]')?.addEventListener('click', () => input(role).click());
        input(role).addEventListener('change', () => {
            mark(role, false); say(''); showSlot(role);
            if (input(role).files?.length) exitStage('photo');
            update(); soon();
        });
        el.querySelector<HTMLInputElement>('[data-slot-shot]')?.addEventListener('change', (e) => {
            const shot = e.target as HTMLInputElement; const f = shot.files?.[0]; shot.value = '';
            if (f) put(role, f);
        });
        el.querySelector('[data-slot-remove]')?.addEventListener('click', () => { input(role).value = ''; sent.delete(role); mark(role, false); say(''); showSlot(role); update(); });
    });
    // a phone shows the camera, a computer the drop (the same test as the bust's page)
    const touch = (navigator.maxTouchPoints ?? 0) > 0 || window.matchMedia('(pointer: coarse)').matches;
    document.querySelectorAll<HTMLElement>('#part-drop [data-touch-only]').forEach((el) => el.classList.toggle('hidden', !touch));
    document.querySelectorAll<HTMLElement>('#part-drop [data-desktop-only]').forEach((el) => el.classList.toggle('hidden', touch));
    const area = $('tool-empty') ?? drop;
    area.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('border-ink'); });
    area.addEventListener('dragleave', () => drop.classList.remove('border-ink'));
    area.addEventListener('drop', (e) => {
        e.preventDefault(); drop.classList.remove('border-ink');
        [...(e.dataTransfer?.files ?? [])].filter((f) => f.type.startsWith('image/')).slice(0, ROLES.length).forEach((f) => put(free(), f));
    });
    // what the router handed over: the sentence (its photo goes into the first place, intake_preload.ts)
    if (stage.cfg.intake?.text && !text.value) text.value = stage.cfg.intake.text.slice(0, text.maxLength > 0 ? text.maxLength : 600);

    // ── the consent, as the bust's page keeps it: the row of a signed-in customer who gave it, else the box (kept for the visit) ──
    const rows = [...document.querySelectorAll<HTMLElement>('#part-drop [data-consent-row]')];
    const labels = [...document.querySelectorAll<HTMLElement>('#part-drop [data-consent-label]')];
    let revealed = false;
    const consentKey = 'mp_photo_consent_part';
    const consentOk = (): boolean => (rows.length > 0 && !revealed) || consent.checked;
    const syncConsent = (): void => {
        if (rows.length) {
            const given = !revealed;
            rows.forEach((r) => r.classList.toggle('hidden', !given));
            labels.forEach((l) => l.classList.toggle('hidden', given));
            return;
        }
        try { if (sessionStorage.getItem(consentKey) === '1') consent.checked = true; } catch { /* private mode: the box starts empty */ }
    };
    consent.addEventListener('change', () => {
        try { sessionStorage.setItem(consentKey, consent.checked ? '1' : '0'); } catch { /* nothing to keep it in */ }
        update(); soon();
    });
    document.querySelectorAll<HTMLElement>('#part-drop [data-consent-change]').forEach((b) => b.addEventListener('click', () => {
        revealed = true; consent.checked = false; syncConsent(); update();
        focusCalm(consent);
        const url = rows[0]?.dataset.url;
        if (url) void fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => undefined);
    }));
    syncConsent();

    // ── what stands in the way, said in grey under the button before anybody presses it ──
    const words = (): string => text.value.trim();
    const hasInput = (): boolean => files().length > 0 || words().length >= 3;
    const blocker = (): string => {
        if (busy) return '';
        if (asking) return t('part.block.asking');
        if (!hasInput()) return t('part.block.input');
        if (files().length && !consentOk()) return t('part.block.consent');
        return '';
    };
    const update = (): void => {
        const why = blocker();
        blockerEl.textContent = why;
        create.disabled = busy || why !== '';
    };
    const say = (s: string): void => { msgEl.textContent = s; msgEl.classList.toggle('hidden', s === ''); };
    text.addEventListener('input', () => { say(''); update(); soon(); });
    const setCreate = (on: boolean, label?: string): void => { createText.textContent = on ? (label ?? t('part.creating')) : t('part.create'); create.setAttribute('aria-busy', on ? 'true' : 'false'); };

    // ── the question: one call after the first photo or the sentence, with what to confirm ──
    let timer: number | undefined;
    const soon = (): void => {
        window.clearTimeout(timer);
        if (asked || asking || busy || current) return;
        if (!hasInput() || (files().length && !consentOk())) return;
        // a sentence is typed over seconds, a photo is there at once
        timer = window.setTimeout(() => { void ask(); }, files().length ? 300 : 1200);
    };
    const body = (): FormData => {
        const data = new FormData();
        data.set('text', words());
        if (intake) data.set('intake', intake);
        if (consentOk()) data.set('consent', '1');
        return data;
    };
    /** The photos as they go: 2 000 px at most; false when one is still too big (said at its place). */
    const addPhotos = async (data: FormData): Promise<boolean> => {
        for (const role of files()) {
            const f = input(role).files![0];
            if (sent.get(role) === f) continue;
            const small = await shrinkPhoto(f);
            if (overLimit(small, cfg.maxMb)) { mark(role, true); say(t('photo.too_big')); return false; }
            data.set(FIELD[role], small);
        }
        return true;
    };
    const rejected = (b: RefusalBody & { view?: string }): void => {
        const role = (ROLES as readonly string[]).includes(b.view ?? '') ? b.view as Role : 'part';
        input(role).value = ''; sent.delete(role); showSlot(role); mark(role, true);
        // the server's sentence for this page in a box that stays, right above the button (refusal.ts)
        clearRefusals(drop);
        showRefusal(create, 'before', refusalOf(422, { error: 'photo_rejected', ...b }));
    };
    const renderAsked = (a: Asked): void => {
        const box = $('part-asked');
        const list = $('part-asked-list');
        list.innerHTML = '';
        a.questions.forEach((q) => {
            const row = document.createElement('label');
            row.className = 'grid grid-cols-[1fr_auto] items-center gap-x-3 text-sm';
            const name = document.createElement('span'); name.className = 'font-medium text-ink'; name.textContent = q.label;
            const tag = document.createElement('span'); tag.className = 'ml-2 rounded-full bg-studio px-2 py-0.5 text-xs font-normal text-muted'; tag.dataset.source = q.source; tag.textContent = t(`design.source.${q.source}`);
            name.appendChild(tag);
            const num = document.createElement('input');
            num.type = 'number'; num.step = 'any'; num.inputMode = 'decimal'; num.value = String(q.estimate); num.dataset.askKey = q.key; num.dataset.estimate = String(q.estimate);
            num.min = '0'; num.className = 'w-24 rounded-lg border border-slate-300 px-2 py-1 text-right text-sm';
            // a number typed by the customer is theirs now (the tag says so)
            num.addEventListener('input', () => { tag.dataset.source = Number(num.value) === q.estimate ? q.source : 'given'; tag.textContent = t(`design.source.${tag.dataset.source}`); });
            const unit = document.createElement('span'); unit.className = 'ml-1 text-xs text-muted'; unit.textContent = q.unit;
            const right = document.createElement('span'); right.className = 'flex items-center'; right.append(num, unit);
            row.append(name, right);
            list.appendChild(row);
        });
        const note = $('part-asked-note');
        note.textContent = a.note ?? ''; note.classList.toggle('hidden', !a.note);
        box.classList.toggle('hidden', a.questions.length === 0 && !a.note);
    };
    const answers = (): Record<string, number> => {
        const out: Record<string, number> = {};
        document.querySelectorAll<HTMLInputElement>('#part-asked-list input[data-ask-key]').forEach((i) => { const v = Number(i.value); if (i.value !== '' && Number.isFinite(v)) out[i.dataset.askKey!] = v; });
        return out;
    };
    const post = async (url: string, data: FormData): Promise<Response> => fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: data });
    const fails = (why: string): void => {
        failBox.querySelector<HTMLElement>('[data-fail-text]')!.textContent = why;
        failBox.classList.remove('hidden');
        failBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };
    const ask = async (): Promise<void> => {
        if (asking || asked || busy) return;
        asking = true; update();
        try {
            const data = body();
            if (!(await addPhotos(data))) return;
            const res = await post(cfg.ask, data);
            const b = await res.json().catch(() => ({})) as Asked & { error?: string; view?: string; message?: string };
            if (b.intake) intake = b.intake;
            if (res.status === 422 && b.error === 'photo_rejected') { rejected(b); return; }
            if (!res.ok) { if (res.status !== 429) say(b.message ?? ''); return; }       // a refused question is no stop: the design asks again for the same
            files().forEach((r) => sent.set(r, input(r).files![0]));
            asked = b;
            if (!b.ok) { fails(b.why || t('part.failed')); return; }
            renderAsked(b);
        } catch { /* the question is a help, not a step: the part can be designed without it */ } finally { asking = false; update(); }
    };
    create.addEventListener('click', () => { void submit(); });

    // ── the design ───────────────────────────────────────────────────────────────────────────────────────
    const address = (token: string | null): void => {
        const url = new URL(location.href);
        if (token) url.searchParams.set('generation', token); else url.searchParams.delete('generation');
        history.replaceState(null, '', url);
    };
    const idle = (): void => { busy = false; exitBusy(false); setCreate(false); void dots?.fail(); dots = null; stage.busy(false); update(); };
    const working = (what: string): void => {
        busy = true; exitBusy(true); setCreate(true); update();
        const box = viewerBox();
        if (box && !dots) dots = startParticles(box);
        dots?.say(what, 0);
        stage.revealStage();
    };
    const fetchGeneration = async (token: string): Promise<Generation | null> => {
        const res = await fetch(`${cfg.show}/${token}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return res.ok ? (await res.json()).generation as Generation : null;
    };
    const failed = (g: Generation | null): void => {
        address(null);
        idle();
        // the generic sentence of the first round speaks of a person: this page says only what is so and what can be done
        const own = g?.error && g.error !== cfg.i18n['ai_designer.failed'] ? g.error : t('part.failed');
        fails(own);
    };
    /** Waits for a design to end; false when it did not end well. */
    const follow = async (first: Generation): Promise<Generation | null> => {
        let g: Generation | null = first;
        while (g && g.status !== 'done' && g.status !== 'failed') {
            dots?.say(t('part.generating'), Math.max(5, g.progress));
            await new Promise((r) => setTimeout(r, 2000));
            g = await fetchGeneration(g.token);
        }
        return g && g.status === 'done' && g.file ? g : (failed(g), null);
    };
    async function submit(): Promise<void> {
        const why = blocker();
        if (why) { blockerEl.textContent = why; return; }
        say(''); clearRefusals(drop); failBox.classList.add('hidden'); stage.error(null);
        const data = body();
        Object.entries(answers()).forEach(([k, v]) => data.set(`answers[${k}]`, String(v)));
        if (!(await addPhotos(data))) return;
        exitStage('create');
        working(t('part.generating'));
        try {
            const res = await post(cfg.design, data);
            const b = await res.json().catch(() => ({})) as { generation?: Generation; intake?: string; error?: string; message?: string; view?: string; login_url?: string | null };
            if (b.intake) intake = b.intake;
            if (res.status === 422 && b.error === 'photo_rejected') { idle(); rejected(b); return; }
            if (res.status === 429 || res.status === 422 || res.status === 503) {
                idle();
                const sentence = b.message && b.error ? b.message : t('figure.limit.tomorrow');
                say(sentence); stage.error(sentence);
                if (b.login_url || (res.status === 429 && !b.error && cfg.register)) {
                    const a = document.createElement('a'); a.href = b.login_url ?? cfg.register ?? ''; a.className = 'ml-1 font-medium text-ink underline'; a.textContent = t('figure.limit.register');
                    msgEl.append(' ', a);
                }
                return;
            }
            if (!res.ok || !b.generation) throw new Error('design');
            files().forEach((r) => sent.set(r, input(r).files![0]));
            address(b.generation.token);
            const g = await follow(b.generation);
            if (g) await present(g);
        } catch { failed(null); }
    }

    // ── the part on the stage ──
    const swatch = $('part-color');
    paintSwatch(swatch, color);
    let chosen = false;                          // the visitor picked a colour on this page: it beats the one saved on a part that comes
    const paint = (): void => { stage.viewer.setColor(color); };
    const saveColor = (): void => {
        if (!current) return;
        const data = new FormData(); data.set('hex', color);
        void fetch(`${cfg.color}/${current.token}/color`, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '' }, body: data }).catch(() => undefined);
    };
    swatch.addEventListener('click', async () => {
        const picked = await pickColor(color);
        if (!picked) return;
        color = picked; chosen = true; paintSwatch(swatch, color); paint(); saveColor();
    });

    /**
     * The label of the way into the order: while the price is only a range it is the page's own (NextStep::text, "param.go.order": the same
     * button on every tool); "Order for X" once a binding price exists (the price before the slice waits for session 5a), then the page names it here.
     */
    const goLabel = (binding: string | null = null): string | undefined => (binding ? t('param.go.buy', { price: binding }) : undefined);

    /** The range of the price from the estimate: the calculator's own count (rough.ts), the farm's list of the material and the shape's range. */
    const priced = (): void => {
        const box = $('part-price');
        const out = $('part-price-amount');
        const p = stage.cfg.price;
        const f = made;
        const profiles = p ? profilesFor(p.orientation_profiles, stage.material()) : [];
        if (!p || !f || f.volume_mm3 == null || !profiles.length) { box.classList.add('hidden'); out.textContent = ''; return; }
        const code = stage.material();
        const density = (p.materials.find((m) => m.code === code) ?? p.materials[0])?.density ?? 1.24;
        const q = stage.quantity();
        const est = estimate(p.rough, density, { volume_mm3: f.volume_mm3, area_mm2: f.area_mm2 }, { material: code, quality: 'standard', infill: 15, supports: null, scale: 1, quantity: q });
        const factors = rangeFactors(p.rough.range, shapeOf(f.bbox, 1, est.grams, null, f.triangles ?? null), null, est.minutes);
        const [lo, hi] = range(p.round_to, profiles.map((pr) => price(p.round_to, pr, est.grams, est.minutes, q).total), factors.price);
        out.textContent = lo === hi ? money(lo) : t('part.price.range', { from: money(lo), to: money(hi) });
        $('part-price-note').textContent = t('part.price.note');
        box.classList.remove('hidden');
        void quoted();
    };
    /**
     * The binding price the waiting order would show at once (OrderService::quoteForFile, docs/AN.md §27): the same machine,
     * kind and defaults, so the page can say "Objednat za X Kč" before the order exists. While the farm gives none (the switch
     * off, no machine, a moment offline) the range from the estimate above stays, and the button keeps its shared word.
     */
    let quoteSeq = 0;
    const quoted = async (): Promise<void> => {
        if (!current || !made) return;
        const seq = ++quoteSeq;
        const q = new URLSearchParams({ copies: String(stage.quantity()), material: stage.material() });
        try {
            const res = await fetch(`${cfg.color}/${current.token}/quote?${q.toString()}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const b = await res.json().catch(() => ({})) as { quote?: { total: number } | null };
            if (seq !== quoteSeq || !res.ok || !b.quote) return;
            const shown = money(b.quote.total);
            $('part-price-amount').textContent = shown;
            $('part-price-note').textContent = t('part.price.note.quote');
            $('part-price').classList.remove('hidden');
            if (stage.cfg.order) stage.go({ disabled: !made, label: goLabel(shown) });
        } catch { /* the range from the estimate stays */ }
    };
    ['param-material', 'param-qty'].forEach((id) => { $(id)?.addEventListener('input', priced); $(id)?.addEventListener('change', priced); });

    // the dimensions: a slider and a number for every parameter of the script (the page of the calculator has the same, calculator.ts showScadParams)
    const list = $('part-dims-list');
    const dimsMsg = $('part-dims-msg');
    let rows2: { p: Param; num: HTMLInputElement; range: HTMLInputElement; tag: HTMLElement }[] = [];
    let sendTimer: number | undefined;
    const lock = (on: boolean): void => {
        const at = document.activeElement as HTMLElement | null;
        rows2.forEach((r) => { r.num.disabled = on; r.range.disabled = on; });
        stage.go({ disabled: on || !made });
        if (!on && at && list.contains(at)) at.focus();
    };
    const renderDims = (g: Generation): void => {
        const d = g.design;
        if (!d) return;
        $('part-dims-empty').classList.add('hidden');
        $('part-dims').classList.remove('hidden');
        $('part-summary').textContent = d.summary;
        const notes = $('part-notes'); notes.textContent = d.notes ?? ''; notes.classList.toggle('hidden', !d.notes);
        const src = $('part-source') as HTMLAnchorElement;
        src.classList.toggle('hidden', !d.source_url);
        if (d.source_url) { src.href = d.source_url; src.textContent = t('design.source'); }
        $('part-echoes').classList.toggle('hidden', !d.echoes?.length);
        $('part-echoes-list').textContent = (d.echoes ?? []).join('\n');
        dimsMsg.textContent = d.params.length ? t('design.params.hint') : '';
        // the same parameters as before (a render with other values): the rows stay as they are, only the guides and the tags follow, so a number being typed is not lost
        if (rows2.length === d.params.length && rows2.every((r, i) => r.p.key === d.params[i].key)) {
            rows2.forEach((r, i) => {
                const p = d.params[i];
                r.range.min = String(Math.min(Number(r.range.min), p.min)); r.range.max = String(Math.max(Number(r.range.max), p.max));
                r.tag.dataset.source = p.source ?? 'default'; r.tag.textContent = t(`design.source.${p.source ?? 'default'}`);
                r.p = p;
            });
            return;
        }
        list.innerHTML = '';
        rows2 = d.params.map((p) => {
            const row = document.createElement('div');
            row.className = 'grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-1';
            const label = document.createElement('span'); label.className = 'text-sm font-semibold'; label.textContent = p.label;
            // where the value comes from: written by the customer, worked out from the photos, or a starting value without ground
            const tag = document.createElement('span'); tag.className = 'ml-2 rounded-full bg-studio px-2 py-0.5 text-xs font-normal text-muted'; tag.dataset.source = p.source ?? 'default'; tag.textContent = t(`design.source.${p.source ?? 'default'}`);
            label.appendChild(tag);
            const num = document.createElement('input'); num.type = 'number'; num.value = String(p.value); num.step = 'any'; num.inputMode = 'decimal';
            num.className = 'w-24 rounded-lg border border-slate-300 px-2 py-1 text-right text-sm'; num.setAttribute('aria-label', p.label);
            const rng = document.createElement('input'); rng.type = 'range'; rng.min = String(p.min); rng.max = String(p.max); rng.step = String(p.step); rng.value = String(p.value);
            rng.className = 'col-span-2 w-full accent-action'; rng.setAttribute('aria-label', p.label);
            const unit = document.createElement('span'); unit.className = 'ml-1 text-xs text-muted'; unit.textContent = p.unit;
            const right = document.createElement('span'); right.className = 'flex items-center'; right.append(num, unit);
            rng.addEventListener('input', () => { num.value = rng.value; changed(); });
            // an exact value with decimals, even beyond the guide of the slider (it stretches to it; the server has its own wide limit)
            num.addEventListener('input', () => {
                const v = Number(num.value);
                if (num.value === '' || !Number.isFinite(v) || (v <= 0 && Number(rng.min) > 0)) return;
                if (v < Number(rng.min)) rng.min = String(v);
                if (v > Number(rng.max)) rng.max = String(v);
                rng.value = String(v);
                changed();
            });
            row.append(label, right, rng);
            list.appendChild(row);
            return { p, num, range: rng, tag };
        });
    };
    const changed = (): void => { window.clearTimeout(sendTimer); sendTimer = window.setTimeout(() => { void rerender(); }, 500); };
    /** Other values, the same script: seconds on the server, no model asked. The button into the order waits meanwhile. */
    async function rerender(): Promise<void> {
        if (!current) return;
        const values: Record<string, number> = {};
        rows2.forEach((r) => { values[r.p.key] = Number(r.num.value); });
        lock(true); dimsMsg.textContent = t('design.params.rendering'); stage.busy(true, t('design.params.rendering'), true);
        try {
            const res = await fetch(`${cfg.show}/${current.token}/params`, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ values }) });
            const b = await res.json().catch(() => ({})) as { generation?: Generation; message?: string };
            if (!res.ok || !b.generation) { dimsMsg.textContent = b.message ?? t('design.params.failed'); return; }
            let g: Generation | null = b.generation;
            for (let i = 0; i < 200 && g && g.status !== 'done' && g.status !== 'failed'; i++) {
                await new Promise((r) => setTimeout(r, 1500));
                g = await fetchGeneration(g.token);
            }
            if (!g || g.status !== 'done' || !g.file) { dimsMsg.textContent = t('design.params.failed'); return; }
            address(g.token);
            await present(g);
        } catch { dimsMsg.textContent = t('design.params.failed'); } finally { stage.busy(false); lock(false); }
    }

    /** The finished part on the stage: the model, its size, the dimensions, the range of the price and the way into the order. */
    async function present(g: Generation): Promise<void> {
        const ready = await stage.untilReady(g.file!);
        if (ready.status !== 'ready') return failed(g);
        dots?.say(t('part.done'), 100);
        // a plain solid in the picked colour, however flat (never the sign plate's gradient: a 6 mm gear went white after a slider move, Roman 1 Dec 2026)
        try { await stage.fileResult(ready, { plain: true }); } catch { return failed(g); }
        await dots?.finish(); dots = null;
        made = ready; current = g; busy = false;
        // the colour saved on the part (a page opened by its address, a part re-rendered or revised: the new file inherits it) unless the
        // visitor picked one on this page meanwhile; then the viewer gets it at once and the file of this generation too
        if (!chosen && g.design?.color && /^#[0-9a-f]{6}$/i.test(g.design.color)) { color = g.design.color.toLowerCase(); paintSwatch(swatch, color); }
        paint(); saveColor();
        renderDims(g);
        priced();
        $('part-refine').classList.remove('hidden');
        stage.go({ disabled: false, ...(stage.cfg.order && goLabel() ? { label: goLabel() } : {}) });
        if (goBar) goBar.hidden = false;
        setCreate(false); exitBusy(false); update();
        stage.revealResult();
    }
    document.querySelectorAll('#tool-go, [data-action-bar][data-for="tool-go"] [data-bar-button]').forEach((b) => b.addEventListener('click', () => exitDone()));

    // "Want to change something?": a new script from the old one and the wish, the part is drawn again
    const refine = $('part-refine') as HTMLFormElement;
    refine.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!current) return;
        const field = $('part-refine-text') as HTMLInputElement;
        const out = $('part-refine-msg');
        const instruction = field.value.trim();
        if (instruction.length < 3) { field.focus(); return; }
        const button = refine.querySelector('button')!; button.disabled = true;
        out.textContent = t('part.refine.working'); stage.busy(true, t('part.refine.working'), true); stage.go({ disabled: true });
        try {
            const res = await fetch(`${cfg.show}/${current.token}/refine`, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ instruction }) });
            const b = await res.json().catch(() => ({})) as { generation?: Generation; message?: string };
            if (!res.ok || !b.generation) { out.textContent = res.status === 429 ? (b.message ?? t('figure.limit.tomorrow')) : t('part.failed'); return; }
            let g: Generation | null = b.generation;
            while (g && g.status !== 'done' && g.status !== 'failed') { await new Promise((r) => setTimeout(r, 2000)); g = await fetchGeneration(g.token); }
            if (!g || g.status !== 'done' || !g.file) { out.textContent = g?.error && g.error !== cfg.i18n['ai_designer.failed'] ? g.error : t('part.failed'); return; }
            field.value = ''; out.textContent = '';
            rows2 = [];                                   // the script may have other parameters now
            address(g.token);
            await present(g);
        } catch { out.textContent = t('part.failed'); } finally { button.disabled = false; stage.busy(false); stage.go({ disabled: !made }); }
    });

    // ── "write to me when it can be done": an e-mail and a consent, nothing is promised ──
    const laterBox = $('part-later');
    $('part-later-open').addEventListener('click', () => { laterBox.classList.toggle('hidden'); focusCalm($('part-later-email')); });
    $('part-later-send').addEventListener('click', async () => {
        const mail = $('part-later-email') as HTMLInputElement;
        const out = $('part-later-msg');
        if (!mail.reportValidity()) return;
        const data = new FormData();
        data.set('email', mail.value.trim()); data.set('text', words());
        if (($('part-later-consent') as HTMLInputElement).checked) data.set('consent', '1');
        if (intake) data.set('intake', intake);
        try {
            const res = await post(cfg.later, data);
            const b = await res.json().catch(() => ({})) as { message?: string; errors?: Record<string, string[]> };
            out.className = res.ok ? 'text-xs text-ok' : 'text-xs text-danger';
            out.textContent = res.ok ? t('part.later.sent') : (Object.values(b.errors ?? {})[0]?.[0] ?? t('part.later.failed'));
            if (res.ok) ($('part-later-send') as HTMLButtonElement).disabled = true;
        } catch { out.className = 'text-xs text-danger'; out.textContent = t('part.later.failed'); }
    });

    // a design opened by its address (?generation=): the same part, as soon as it is there
    const token = new URLSearchParams(location.search).get('generation');
    if (token && /^[a-z0-9]{6,40}$/.test(token)) {
        void (async () => {
            working(t('part.restored'));
            try {
                let g = await fetchGeneration(token);
                if (!g || g.kind !== 'scad') { address(null); idle(); say(t('part.gone')); return; }
                if (g.status !== 'done') { const done = await follow(g); if (!done) return; g = done; }
                if (g.status === 'failed' || !g.file) { failed(g); return; }
                await present(g);
            } catch { failed(null); }
        })();
    }
    update();
    soon();
}
