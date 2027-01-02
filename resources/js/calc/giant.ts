/**
 * The giant statue page (/tools/giant, docs/AW.md), as a module of the tool page. The window in the viewer takes the figure three ways at once
 * (a photo of a whole person, a model file, an earlier design); the model stands on the stage scaled to the chosen height with the planes of the
 * cut drawn over it (the planes come from the server's CutPlanner, never from Python, so the slider is live). The price under the tiles is a range
 * until the figure is cut; the cut starts when the slider is let go (never at every pixel of it), runs in the queue, and the fixed price of the
 * pieces replaces the range. The button into the order says "Objednat za X Kč" only then. When the cut cannot be made the page says why at once
 * and offers another model or an e-mail, never a person. Every number (heights, pieces, deposit share) comes from the server's config.
 */
import { focusCalm, revealIfHidden } from '../site/sticky';
import type { Stage } from './tool_page';
import type { FileInfo } from './api';
import { uploadFile } from './api';
import { loadGeometryFromUrl } from './loaders';
import { shrinkPhoto, overLimit } from './photo';
import { pickColor, paintSwatch } from './colors';
import { price as money } from '../site/money';
import { startParticles, viewerBox, type Particles } from './particles';
import { refusalOf, failureCode, showRefusal, clearRefusals, type RefusalBody } from './refusal';

interface GiantCfg {
    plan: string; mine: string; cut: string; later: string; quote: string; generate: string; show: string; files: string; home: string; maxMb: number; register: string | null; generator: boolean;
    min: number; max: number; def: number; max_parts: number; pedestal: string; target_mm: number; color_default: string; go: string; i18n: Record<string, string>;
}
interface Deposit { share: number; amount: number; rest: number; rest_paid_at?: string | null }
// `inquiry`: above the farm's inquiry line the server sends no money at all (GiantInquiries::shown): the page asks for an inquiry instead
interface Range { parts: number; grams: [number, number]; minutes: [number, number]; days: [number, number]; total?: [number, number]; parcel: boolean; boxes: number; deposit?: Deposit | null; inquiry?: boolean }
interface Plan {
    planes: { x: number[]; y: number[]; z: number[] } | null; cells: number[] | null; parts_max: number | null; too_many: boolean; too_big: boolean; max_parts: number; wall: number;
    height_cm: number; factor: number; scaled: number[]; base_d: number | null; range: Range | null;
}
interface Quote { inquiry?: boolean; total?: number; currency: string; parts: number; grams: number; minutes: number; days: number; boxes: number; parcel: boolean; deposit: Deposit | null; warnings: string[]; material: string }
interface Generation { token: string; status: string; progress: number; error?: string | null; file: FileInfo | null }
interface EditReport { pieces?: number; pieces_tris?: { name: string; tris: [number, number]; bbox?: number[] }[]; stage?: string; warnings?: string[]; thin_share?: number }
type Info = FileInfo & { edit?: EditReport | null };

const PIECES = ['#C9D3E0', '#E0CDB8', '#C5DDC5', '#DEC5D8', '#E8DFA8', '#B9D8DC'];

export function bootGiant(stage: Stage): void {
    const found = (window as unknown as { MP_GIANT?: GiantCfg }).MP_GIANT;
    const dropEl = document.getElementById('giant-drop');
    if (!found || !dropEl) return;
    const cfg: GiantCfg = found;
    const drop: HTMLElement = dropEl;
    const $ = <T extends HTMLElement>(id: string): T => document.getElementById(id) as T;
    const t = (k: string, r: Record<string, string | number> = {}): string => Object.entries(r).reduce((s, [a, b]) => s.split(`:${a}`).join(String(b)), cfg.i18n[k] ?? stage.t(k));
    const plural = new Intl.PluralRules(stage.cfg.locale);
    const many = (key: string, n: number, more: Record<string, string | number> = {}): string => { const rule = plural.select(n); return t(`${key}.${rule === 'one' ? 'one' : rule === 'few' ? 'few' : 'other'}`, { n, ...more }); };
    const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));
    const nf = new Intl.NumberFormat(stage.cfg.locale, { maximumFractionDigits: 1 });

    const height = $('giant-height') as HTMLInputElement;
    const heightVal = $('giant-height-val');
    const msgEl = $('giant-msg');
    const blockerEl = $('giant-blocker');
    const failBox = $('giant-fail');
    const cutBox = $('giant-cut');
    const cutText = $('giant-cut-text');
    const showParts = $('giant-show-parts');
    const photoInput = document.getElementById('giant-photo') as HTMLInputElement | null;
    const photoGo = document.getElementById('giant-photo-go') as HTMLButtonElement | null;
    const consent = document.getElementById('giant-consent') as HTMLInputElement | null;
    const radio = (name: string): string => document.querySelector<HTMLInputElement>(`input[name="${name}"]:checked`)?.value ?? '';

    let source: Info | null = null;              // the model the statue is made of (the stage shows it scaled)
    let plan: Plan | null = null;
    let made: Info | null = null;                // the cut file, once it is ready
    let quote: Quote | null = null;
    let color = cfg.color_default;
    let seq = 0;                                 // the plans asked: an older answer is thrown away
    let running = false;                         // a cut is going on
    let again = false;                           // … and the visitor asked for another meanwhile: it starts when this one ends
    let busyPhoto = false;
    let planTimer: number | undefined;
    const stageGoBar = document.querySelector<HTMLElement>('[data-action-bar][data-for="tool-go"]');
    if (stageGoBar) stageGoBar.hidden = true;
    stage.go({ disabled: true });

    const say = (s: string): void => { msgEl.textContent = s; msgEl.classList.toggle('hidden', s === ''); };
    const post = (url: string, body: BodyInit | null, json = false): Promise<Response> => fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '', ...(json ? { 'Content-Type': 'application/json' } : {}) }, body,
    });
    const get = async <T,>(url: string): Promise<{ ok: boolean; status: number; body: T }> => {
        const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return { ok: res.ok, status: res.status, body: await res.json().catch(() => ({})) as T };
    };

    // ── the price block and the way into the order ──────────────────────────────────────────────────────────────
    const lines = (o: { days?: string; deposit?: string; ship?: string; warn?: string }): void => {
        [['giant-days', o.days], ['giant-deposit', o.deposit], ['giant-ship', o.ship], ['giant-warn', o.warn]].forEach(([id, text]) => { const el = $(id!); el.textContent = text ?? ''; el.classList.toggle('hidden', !text); });
    };
    const depositLine = (d: Deposit | null | undefined): string => (d ? t('giant.deposit', { percent: Math.round(d.share * 100), amount: money(d.amount), rest: money(d.rest) }) : '');
    const shipLine = (parcel: boolean): string => t(parcel ? 'giant.ship.parcel' : 'giant.ship.pallet');
    const daysLine = (lo: number, hi: number): string => (lo === hi ? many('giant.days', lo) : many('giant.days.range', hi, { from: lo }));
    /** "11 400–16 900 Kč": the short form of a range, for the bar of a phone (the card says it in a sentence) */
    const shortRange = (lo: number, hi: number): string => {
        const a = money(lo); const b = money(hi);
        const unit = b.replace(/^[\d\s  .,]+/, '');
        return unit && unit !== b && a.endsWith(unit) ? `${a.slice(0, a.length - unit.length).trim()}–${b}` : `${a}–${b}`;
    };
    // ── a statue above the inquiry line: no price, the form that sends an inquiry (the offer comes by e-mail) ──
    let asked = false;                           // the inquiry of this cut is sent
    const inquiryBox = $('giant-inquiry');
    const inquiryMode = (on: boolean): void => {
        $('giant-approval').classList.toggle('hidden', on);
        inquiryBox.classList.toggle('hidden', !on || !made);
        if (on) { $('giant-price-amount').textContent = t('giant.inquiry.price'); $('giant-price-note').textContent = t('giant.inquiry.note'); }
    };
    const priceRange = (r: Range | null): void => {
        const amount = $('giant-price-amount');
        $('giant-price-note').textContent = t('giant.price.note.range');
        inquiryMode(false);
        if (!r) { amount.textContent = '–'; lines({}); return; }
        if (r.inquiry || !r.total) { inquiryMode(true); lines({ days: `${daysLine(r.days[0], r.days[1])} ${t('giant.days.note')}`, ship: shipLine(r.parcel) }); return; }
        amount.textContent = r.total[0] === r.total[1] ? money(r.total[0]) : shortRange(r.total[0], r.total[1]);
        lines({ days: `${daysLine(r.days[0], r.days[1])} ${t('giant.days.note')}`, deposit: depositLine(r.deposit), ship: shipLine(r.parcel) });
    };
    const priceFixed = (q: Quote): void => {
        if (q.inquiry || q.total === undefined) {
            inquiryMode(true);
            lines({ days: `${many('giant.days', q.days)} ${t('giant.days.note')}`, ship: shipLine(q.parcel), warn: q.warnings.map((w) => t(`giant.warn.${w}`)).join(' ') });
            return;
        }
        inquiryMode(false);
        $('giant-price-amount').textContent = money(q.total);
        $('giant-price-note').textContent = t('giant.price.note.fixed');
        lines({ days: `${many('giant.days', q.days)} ${t('giant.days.note')}`, deposit: depositLine(q.deposit), ship: shipLine(q.parcel), warn: q.warnings.map((w) => t(`giant.warn.${w}`)).join(' ') });
    };
    /** The button: grey "preparing" while there is no fixed price, then "Order for X". */
    const goState = (): void => {
        const ready = !!made && !!quote;
        const farm = !!stage.cfg.order;
        // the shared word of the button while there is nothing to prepare; "preparing" only while a cut really runs
        if (quote?.inquiry) {
            // the way on is the inquiry: the button brings the form into view (sent: it says so and does nothing more)
            stage.go({ disabled: asked || running, label: asked ? t('giant.inquiry.done_go') : t('giant.inquiry.go'), run: openInquiry });
            if (stageGoBar) stageGoBar.hidden = !source;
            return;
        }
        stage.go({ disabled: !made || (!quote && farm) || running, label: quote && quote.total !== undefined ? t('param.go.buy', { price: money(quote.total) }) : (running ? t('giant.go.preparing') : cfg.go), run: order });
        if (stageGoBar) stageGoBar.hidden = !source;
        if (!ready && !made) stage.go({ disabled: true });
    };

    // ── the status line under the model ──────────────────────────────────────────────────────────────────────────
    const statusLine = (): void => {
        const el = $('tool-status');
        stage.viewer.checkBed(false);
        if (!source || !plan) { el.innerHTML = `<span class="text-muted">${esc(t('toolpage.status.empty'))}</span>`; return; }
        const dims = plan.scaled.map((v) => nf.format(v)).join(' × ');
        const bits = [`<span class="font-medium">${esc(dims)} mm</span>`];
        const r = plan.range;
        const parts = made ? (made.edit?.pieces ?? 0) : (r?.parts ?? plan.parts_max ?? 0);
        if (plan.too_many) bits.push(`<span class="font-medium text-danger">${esc(t('giant.error.too_many_pieces', { max: plan.max_parts }))}</span>`);
        else {
            if (parts) bits.push(esc(made ? many('giant.status.cut', parts) : many('giant.status.parts', parts)));
            const kg = quote ? quote.grams / 1000 : r ? (r.grams[0] + r.grams[1]) / 2000 : 0;
            if (kg) bits.push(esc(t('giant.status.kg', { kg: nf.format(Math.round(kg * 10) / 10) })));
            const days = quote ? quote.days : r ? Math.round((r.days[0] + r.days[1]) / 2) : 0;
            if (days) bits.push(esc(many('giant.status.days', days)));
        }
        el.innerHTML = bits.join('<span class="text-line" aria-hidden="true">·</span>');
    };

    // ── the source on the stage, scaled, with the planes of the cut ──────────────────────────────────────────────
    const showPlanes = (): void => {
        const v = stage.viewer;
        const geom = v.shownGeometry();
        if (made || !plan?.planes || !geom || !source?.bbox) { if (!made) v.setPlanes(null); return; }
        geom.computeBoundingBox();
        const lo = geom.boundingBox!.min;
        const f = plan.factor;
        const b = source.bbox;
        // with a base plate the planes are those of plate and figure together: shifted back to the figure (the plate is not drawn)
        const off = plan.base_d ? { x: (plan.scaled[0] - b.x * f) / 2, y: (plan.scaled[1] - b.y * f) / 2, z: plan.scaled[2] - b.z * f } : { x: 0, y: 0, z: 0 };
        const list = (['x', 'y', 'z'] as const).flatMap((axis) => plan!.planes![axis].map((at) => ({ axis, at: (at - off[axis]) / f })).filter((p) => p.at > 1 && p.at < b[axis] - 1)
            .map((p) => ({ axis, at: p.at + lo[axis] })));
        v.setPlanes(list);
    };
    const replan = async (): Promise<void> => {
        if (!source) return;
        const mine = ++seq;
        const q = new URLSearchParams({ source: source.uuid, height_cm: String(height.value), base: radio('giant_base') || 'none', material: stage.material() });
        const res = await get<Plan & { error?: string }>(`${cfg.plan}?${q.toString()}`).catch(() => null);
        if (mine !== seq || !res) return;
        if (!res.ok) { plan = null; say(t('giant.error.edit_failed')); return; }
        plan = res.body;
        say('');
        if (!made) { stage.viewer.setScale(plan.factor); }
        showPlanes();
        if (!made) { stage.viewer.fitView(); priceRange(plan.too_many ? null : plan.range); }
        if (plan.too_many || plan.too_big) { stage.error(t(plan.too_big ? 'giant.error.too_big' : 'giant.error.too_many_pieces', { max: plan.max_parts })); } else stage.error(null);
        statusLine();
        goState();
    };
    const soonPlan = (): void => { window.clearTimeout(planTimer); planTimer = window.setTimeout(() => { void replan(); }, 250); };

    /** The model on the stage: the window goes, the model stands there at the height of the slider. */
    const useSource = async (info: FileInfo): Promise<boolean> => {
        say(''); failBox.classList.add('hidden'); cutBox.classList.add('hidden'); made = null; quote = null; running = false;
        const ready = await stage.untilReady(info, 120);
        if (ready.status !== 'ready' || !ready.stl_url || !ready.bbox) { stage.busy(false); say(t('giant.upload.failed')); stage.error(t('giant.upload.failed')); return false; }
        source = ready as Info;
        stage.show(await loadGeometryFromUrl(ready.stl_url), { kind: ready.kind ?? null });
        stage.busy(false);
        stage.revealStage();
        await replan();
        wantCut();
        return true;
    };

    // ── the cut ──────────────────────────────────────────────────────────────────────────────────────────────────
    const stageText = (s: string | undefined): string => (s ? (cfg.i18n[`giant.stage.${s}`] ?? t('giant.status.cutting')) : t('giant.status.cutting'));
    const fails = (why: string): void => {
        stage.busy(false);
        failBox.querySelector<HTMLElement>('[data-fail-text]')!.textContent = why;
        failBox.classList.remove('hidden');
        cutBox.classList.add('hidden');
        failBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };
    const errorText = (code: string | null | undefined): string => {
        const c = String(code ?? '');
        if (c.startsWith('too_many_pieces')) return t('giant.error.too_many_pieces', { max: cfg.max_parts });
        if (c.startsWith('too_big')) return t('giant.error.too_big');
        if (c.startsWith('not_watertight') || c.startsWith('too_thin') || c.startsWith('empty_result') || c.startsWith('too_heavy')) return t('giant.error.thin');
        return t('giant.error.edit_failed');
    };
    function wantCut(): void {
        if (!source) return;
        if (running) { again = true; return; }
        void runCut();
    }
    async function runCut(): Promise<void> {
        while (source) {
            again = false; running = true; made = null; quote = null; asked = false;
            priceRange(plan && !plan.too_many ? plan.range : null);
            stage.viewer.setPlanes(null); showPlanes();
            failBox.classList.add('hidden'); goState();
            if (!plan || plan.too_many || plan.too_big) { running = false; cutBox.classList.add('hidden'); goState(); statusLine(); return; }
            cutBox.classList.remove('hidden'); showParts.classList.add('hidden'); cutText.textContent = t('giant.status.cutting');
            const body = JSON.stringify({ source: source.uuid, height_cm: Number(height.value), base: radio('giant_base') || 'none', finish: radio('giant_finish') || 'smooth',
                joint: ($('giant-joint') as HTMLSelectElement).value, numbers: ($('giant-numbers') as HTMLInputElement).checked, wall: Number(($('giant-wall') as HTMLSelectElement).value) || 0 });
            let file: Info | null = null;
            try {
                const res = await post(cfg.cut, body, true);
                const b = await res.json().catch(() => ({})) as { uuid?: string; error?: string; message?: string };
                if (!res.ok || !b.uuid) { running = false; fails(b.message ?? errorText(b.error)); goState(); return; }
                file = await stage.fetchFile(b.uuid) as Info;
                while (file.status !== 'ready' && file.status !== 'failed' && !again) {
                    cutText.textContent = stageText(file.edit?.stage);
                    await new Promise((r) => setTimeout(r, 2000));
                    file = await stage.fetchFile(b.uuid) as Info;
                }
            } catch { running = false; fails(t('giant.error.edit_failed')); goState(); return; }
            if (again) continue;                                   // the visitor wanted something else meanwhile: this result is thrown away
            running = false;
            if (file.status !== 'ready') { fails(errorText(file.error)); goState(); return; }
            made = file;
            cutText.textContent = many('giant.status.cut', file.edit?.pieces ?? 1);
            showParts.classList.remove('hidden');
            saveColor();
            statusLine();
            await priceFixedNow();
            return;
        }
    }
    const priceFixedNow = async (): Promise<void> => {
        if (!made) return;
        const mine = made.uuid;
        const res = await get<{ quote: Quote | null }>(`${cfg.quote}/${mine}/quote?material=${encodeURIComponent(stage.material())}`).catch(() => null);
        if (!made || made.uuid !== mine) return;
        quote = res?.ok ? res.body.quote : null;
        if (quote) priceFixed(quote); else { $('giant-price-note').textContent = t('giant.error.price'); }
        statusLine(); goState();
        if (stage.cfg.order === null || quote) stage.revealResult();
    };
    showParts.addEventListener('click', async () => {
        if (!made?.stl_url) return;
        const v = stage.viewer;
        const geom = await loadGeometryFromUrl(made.stl_url);
        v.setPlanes(null);
        stage.show(geom, { pieces: made.edit?.pieces_tris ?? null });
        v.getPieces().forEach((p, i) => v.setPieceColor(i, p.name.startsWith('piece_') ? PIECES[(Number(p.name.slice(6)) - 1) % PIECES.length] : '#8C9199'));
        v.setScale(1); v.fitView();
        showParts.classList.add('hidden');
    });

    // ── the colour (saved on the cut file: the order opens on the spool nearest to it) ──
    const swatch = $('giant-color');
    paintSwatch(swatch, color);
    const saveColor = (): void => {
        if (!made) return;
        void post(`${cfg.quote}/${made.uuid}/color`, JSON.stringify({ hex: color }), true).catch(() => undefined);
    };
    swatch.addEventListener('click', async () => {
        const picked = await pickColor(color);
        if (!picked) return;
        color = picked; paintSwatch(swatch, color); stage.viewer.setColor(color); saveColor();
    });
    stage.viewer.setColor(color);

    // ── the tiles ────────────────────────────────────────────────────────────────────────────────────────────────
    const cm = (): void => { heightVal.textContent = `${height.value} cm`; };
    height.addEventListener('input', () => { cm(); soonPlan(); });
    height.addEventListener('change', () => { cm(); window.clearTimeout(planTimer); void replan().then(() => { wantCut(); }); });
    document.querySelectorAll<HTMLInputElement>('input[name="giant_base"], input[name="giant_finish"]').forEach((r) => r.addEventListener('change', () => { void replan().then(() => { wantCut(); }); }));
    ['giant-wall', 'giant-joint', 'giant-numbers'].forEach((id) => $(id).addEventListener('change', () => { wantCut(); }));
    ['param-material'].forEach((id) => document.getElementById(id)?.addEventListener('change', () => { if (made) void priceFixedNow(); else soonPlan(); }));
    cm();

    function openInquiry(): void {
        inquiryBox.classList.remove('hidden');
        focusCalm($('giant-inquiry-email'));
        // a phone's viewer sticks over the top of the panel: the form goes just under it, not under the viewer
        let sticky = document.getElementById('tool-viewer') as HTMLElement | null;
        while (sticky && getComputedStyle(sticky).position !== 'sticky') sticky = sticky.parentElement;
        const below = sticky ? sticky.getBoundingClientRect().bottom : 0;
        const top = inquiryBox.getBoundingClientRect().top;
        if (top < below + 8 || top > window.innerHeight * 0.6) window.scrollBy({ top: top - below - 8, behavior: 'smooth' });
    }
    const inquiryMsg = $('giant-inquiry-msg');
    $('giant-inquiry-send').addEventListener('click', async () => {
        if (!made || asked) return;
        const val = (id: string): string => ($(id) as HTMLInputElement).value.trim();
        const send = $('giant-inquiry-send') as HTMLButtonElement;
        send.disabled = true; inquiryMsg.className = 'text-xs text-muted'; inquiryMsg.textContent = t('giant.inquiry.sending');
        try {
            const res = await post(`${cfg.quote}/${made.uuid}/inquiry`, JSON.stringify({ email: val('giant-inquiry-email'), name: val('giant-inquiry-name'), phone: val('giant-inquiry-phone'),
                note: val('giant-inquiry-note'), material: stage.material(), consent: ($('giant-inquiry-consent') as HTMLInputElement).checked }), true);
            const b = await res.json().catch(() => ({})) as { message?: string; errors?: Record<string, string[]> };
            if (res.ok) {
                asked = true;
                inquiryBox.querySelectorAll('input, textarea, button').forEach((el) => { (el as HTMLInputElement).disabled = true; });
                inquiryMsg.className = 'text-sm font-medium text-ok'; inquiryMsg.textContent = b.message ?? t('giant.inquiry.sent');
                goState();
                return;
            }
            inquiryMsg.className = 'text-xs text-danger';
            inquiryMsg.textContent = Object.values(b.errors ?? {})[0]?.[0] ?? b.message ?? t('giant.inquiry.failed');
        } catch {
            inquiryMsg.className = 'text-xs text-danger'; inquiryMsg.textContent = t('giant.inquiry.failed');
        }
        send.disabled = false;
    });

    // ── the order ──
    async function order(): Promise<void> {
        if (!made) return;
        const url = `${cfg.home}?open=${made.uuid}`;
        const o = stage.cfg.order;
        if (!o) { await stage.leave(url); return; }
        const b = $('tool-go') as HTMLButtonElement; const label = $('tool-go-label'); const was = label.textContent ?? '';
        b.disabled = true; label.textContent = o.busy;
        try {
            const res = await post(o.store, JSON.stringify({ file: made.uuid, material: stage.material(), from: 'tool' }), true);
            const j = await res.json().catch(() => ({})) as { url?: string; message?: string };
            if (res.ok && j.url) { location.href = j.url; return; }
            if (j.message) { try { sessionStorage.setItem('mp_order_refused', j.message); } catch { /* private mode */ } }
        } catch { /* offline for a moment: the calculator tries on its own */ }
        b.disabled = false; label.textContent = was;
        await stage.leave(url);
    }
    goState();

    // ── the three ways in ──
    const uploadModel = async (f: File): Promise<void> => {
        say(''); stage.busy(true, t('giant.upload.working'), true);
        try { await useSource(await uploadFile(f)); } catch (e) { stage.busy(false); say((e as Error).message || t('giant.upload.failed')); }
    };
    $('giant-file-pick').addEventListener('click', () => $('giant-file').click());
    $('giant-file').addEventListener('change', () => { const f = ($('giant-file') as HTMLInputElement).files?.[0]; if (f) void uploadModel(f); });

    const mine = $('giant-mine');
    void (async () => {
        const res = await get<{ files: { uuid: string; name: string; preview: string }[] }>(cfg.mine).catch(() => null);
        const list = res?.ok ? res.body.files : [];
        $('giant-mine-none').classList.toggle('hidden', list.length > 0);
        list.forEach((f) => {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'overflow-hidden rounded-lg border border-line bg-slate-50 hover:border-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-action';
            b.title = f.name; b.setAttribute('aria-label', `${t('giant.mine.pick')}: ${f.name}`);
            const img = document.createElement('img'); img.src = f.preview; img.alt = ''; img.loading = 'lazy'; img.className = 'block aspect-square h-full w-full object-cover';
            img.onerror = () => { img.remove(); b.textContent = f.name.slice(0, 18); b.className += ' p-1 text-xs text-muted'; };
            b.appendChild(img);
            b.addEventListener('click', () => { stage.busy(true, t('giant.upload.working'), true); void stage.fetchFile(f.uuid).then(useSource).catch(() => { stage.busy(false); say(t('giant.upload.failed')); }); });
            mine.appendChild(b);
        });
    })();

    // ── the generator at work (minutes): the logo of dots over the viewer with the phase and the percent, as on the bust's page ──
    let dots: Particles | null = null;
    const showWork = (text: string, percent: number | null = 0): void => {
        const box = viewerBox();
        if (box && !dots) { dots = startParticles(box); requestAnimationFrame(() => { stage.revealStage(); }); }
        if (dots) dots.say(text, percent); else stage.busy(true, text);
    };
    /** The work failed: the dots scatter, the window is back and says why (the page goes to that line when it is out of sight). */
    const failWork = (text: string): void => {
        const had = dots;
        dots = null; stage.busy(false);
        say(text);
        void (had ? had.fail() : Promise.resolve()).then(() => { revealIfHidden(msgEl, 'center'); });
    };

    // the photo: a whole person, made into a figure by the generator of the bust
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
        const rows = [...drop.querySelectorAll<HTMLElement>('[data-consent-row]')];
        const labels = [...drop.querySelectorAll<HTMLElement>('[data-consent-label]')];
        let revealed = false;
        const consentOk = (): boolean => (rows.length > 0 && !revealed) || box.checked;
        const syncConsent = (): void => {
            if (rows.length) { rows.forEach((r) => r.classList.toggle('hidden', revealed)); labels.forEach((l) => l.classList.toggle('hidden', !revealed)); return; }
            try { if (sessionStorage.getItem('mp_photo_consent_giant') === '1') box.checked = true; } catch { /* private mode */ }
        };
        const update = (): void => {
            const why = !input.files?.length ? '' : !consentOk() ? t('giant.need_consent') : '';
            blockerEl.textContent = why; blockerEl.classList.toggle('hidden', why === '');
            go.disabled = busyPhoto || !input.files?.length || !consentOk();
        };
        drop.querySelector('[data-consent-change]')?.addEventListener('click', () => { revealed = true; box.checked = false; syncConsent(); update(); focusCalm(box); const url = rows[0]?.dataset.url; if (url) void post(url, null).catch(() => undefined); });
        box.addEventListener('change', () => { try { sessionStorage.setItem('mp_photo_consent_giant', box.checked ? '1' : '0'); } catch { /* nothing to keep it in */ } update(); });
        $('giant-photo-pick').addEventListener('click', () => input.click());
        document.getElementById('giant-photo-shot')?.addEventListener('change', (e) => { const s = e.target as HTMLInputElement; const f = s.files?.[0]; s.value = ''; if (f) put(f); });
        input.addEventListener('change', () => { say(''); clearRefusals(drop); showPhoto(); update(); });
        const touch = (navigator.maxTouchPoints ?? 0) > 0 || window.matchMedia('(pointer: coarse)').matches;
        drop.querySelectorAll<HTMLElement>('[data-touch-only]').forEach((el) => el.classList.toggle('hidden', !touch));
        drop.querySelectorAll<HTMLElement>('[data-desktop-only]').forEach((el) => el.classList.toggle('hidden', touch));
        syncConsent(); update();

        let failedWith: string | null = null;   // the error of the generation `follow` last saw fail (photo_not_prepared: the photo could not be cleaned)
        const follow = async (first: Generation): Promise<Generation | null> => {
            let g: Generation | null = first;
            failedWith = null;
            while (g && g.status !== 'done' && g.status !== 'failed') {
                const now: Generation = g;
                showWork(t('giant.photo.working'), Math.max(5, Math.round(now.progress ?? 0)));
                await new Promise((r) => setTimeout(r, 2000));
                const res: { ok: boolean; body: { generation: Generation } } | null = await get<{ generation: Generation }>(`${cfg.show}/${now.token}`).catch(() => null);
                g = res?.ok ? res.body.generation : null;
            }
            failedWith = g?.status === 'failed' ? (g.error ?? null) : null;
            return g && g.status === 'done' && g.file ? g : null;
        };
        go.addEventListener('click', async () => {
            const f = input.files?.[0];
            if (!f) { say(t('giant.need_photo')); return; }
            if (!consentOk()) { say(t('giant.need_consent')); return; }
            busyPhoto = true; update(); say(''); stage.error(null); clearRefusals(drop); showWork(t('giant.photo.working'));
            // not started or not made (refusal.ts): the dots scatter, the window is back and a lasting box right above the button says why
            // and what to do on this page; the photo stays chosen
            const refuse = (status: number, body: RefusalBody | null): void => {
                const had = dots;
                dots = null; stage.busy(false);
                void (had ? had.fail() : Promise.resolve()).then(() => { showRefusal(go, 'before', refusalOf(status, body)); });
            };
            try {
                const small = await shrinkPhoto(f);
                if (overLimit(small, cfg.maxMb)) { failWork(t('photo.too_big')); return; }
                const data = new FormData();
                data.set('image', small); data.set('kind', 'figure'); data.set('page', 'giant'); data.set('pedestal', cfg.pedestal); data.set('target_mm', String(cfg.target_mm));
                if (consentOk()) data.set('consent', '1');
                const res = await post(cfg.generate, data).catch(() => null);
                if (!res) { refuse(0, null); return; }
                const b = await res.json().catch(() => null) as (RefusalBody & { generation?: Generation }) | null;
                if (!res.ok || !b?.generation) { refuse(res.status, b); return; }
                const done = await follow(b.generation);
                if (!done?.file) { refuse(0, ['not_prepared', 'refused'].includes(failureCode(failedWith)) ? { code: failureCode(failedWith) } : { code: 'failed', error: 'failed', message: t('giant.photo.failed') }); return; }
                // the figure is drawn under the dots, which fade only when it stands on the stage
                if (!(await useSource(done.file))) { failWork(t('giant.upload.failed')); return; }
                dots?.say(t('giant.photo.done'), 100);
                await dots?.finish(); dots = null;
            } catch { refuse(0, { code: 'failed', error: 'failed', message: t('giant.photo.failed') }); } finally { busyPhoto = false; stage.busy(false); update(); }
        });
    }

    // a file or a photo dropped on the empty viewer: a picture is the photo, anything else the model
    const area = document.getElementById('tool-empty') ?? drop;
    area.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('border-ink'); });
    area.addEventListener('dragleave', () => drop.classList.remove('border-ink'));
    area.addEventListener('drop', (e) => {
        e.preventDefault(); drop.classList.remove('border-ink');
        const f = e.dataTransfer?.files?.[0];
        if (!f) return;
        if (f.type.startsWith('image/') && photoInput) { const dt = new DataTransfer(); dt.items.add(f); photoInput.files = dt.files; photoInput.dispatchEvent(new Event('change')); } else void uploadModel(f);
    });

    // ── when it cannot be done: another model, or an e-mail ──
    $('giant-other').addEventListener('click', () => {
        failBox.classList.add('hidden'); cutBox.classList.add('hidden'); stage.error(null);
        source = null; plan = null; made = null; quote = null; stage.viewer.setPlanes(null);
        $('tool-empty').classList.remove('hidden');
        priceRange(null); statusLine(); goState();
    });
    $('giant-later-open').addEventListener('click', () => { $('giant-later').classList.toggle('hidden'); focusCalm($('giant-later-email')); });
    $('giant-later-send').addEventListener('click', async () => {
        const mail = $('giant-later-email') as HTMLInputElement;
        const out = $('giant-later-msg');
        if (!mail.reportValidity()) return;
        const data = new FormData();
        data.set('email', mail.value.trim()); data.set('text', `${height.value} cm`);
        if (($('giant-later-consent') as HTMLInputElement).checked) data.set('consent', '1');
        try {
            const res = await post(cfg.later, data);
            const b = await res.json().catch(() => ({})) as { message?: string; errors?: Record<string, string[]> };
            out.className = res.ok ? 'text-xs text-ok' : 'text-xs text-danger';
            out.textContent = res.ok ? t('giant.later.sent') : (Object.values(b.errors ?? {})[0]?.[0] ?? t('giant.later.failed'));
            if (res.ok) ($('giant-later-send') as HTMLButtonElement).disabled = true;
        } catch { out.className = 'text-xs text-danger'; out.textContent = t('giant.later.failed'); }
    });

    // opened with a file of this visitor (?from=<uuid>: a bust, a figure or a pet made here): it goes straight on the stage
    const from = new URLSearchParams(location.search).get('from');
    if (from && /^[0-9a-f-]{36}$/.test(from)) {
        stage.busy(true, t('giant.upload.working'), true);
        void stage.fetchFile(from).then(useSource).catch(() => { stage.busy(false); });
    }
    height.value = String(cfg.def); cm();
}
