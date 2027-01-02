/**
 * A refusal that looks like one (the owner on his phone, 5 Dec 2026: a face photo on the trophy page was refused three times
 * and the page "crashed" for him – the reason was one small red line under the whole window, below the fold). When a model
 * is not started (the photo or the wish was refused, the limit is reached, a field is missing, the server or the connection
 * failed) the page shows one box that stays, right at the input the visitor used, and brings it into view: a title, why,
 * and what to do next in the words of this page. The sentences are the server's (App\Domain\Generation\Refusals): an answer
 * carries `code`, `title` and `message`; what only the browser sees (no connection, an answer that is no JSON) is read from
 * window.MP_REFUSALS, which the page prints from the same texts. The input stays as it was for another try.
 */
export interface RefusalBody {
    error?: string; code?: string; title?: string; message?: string; advice?: string; reason?: string; errors?: Record<string, string[]>;
    limit?: number; login_limit?: number; price?: string; missing?: string;
}
export interface Refusal { code: string; title: string; text: string }
interface Texts { page: string; titles: Record<string, string>; groups: Record<string, string>; messages: Record<string, string>; wish_keep: string }

const texts = (): Texts | null => (window as unknown as { MP_REFUSALS?: Texts }).MP_REFUSALS ?? null;

/** The code of an answer that names none: by its status and its `error`. Status 0 = the request never got an answer. */
function codeOf(status: number, body: RefusalBody | null): string {
    if (body?.code) return body.code;
    if (status === 0) return 'network';
    if (status === 429) return body?.error === 'global_limit' || body?.error === 'credit' ? body.error : (body?.error ? 'limit' : 'throttled');
    if (status === 422 && body?.error === 'photo_rejected') return 'unknown';
    if (status === 422 && body?.error === 'wish_rejected') return 'wish';
    if (status === 422 && body?.errors) return 'validation';
    if (status === 503) return 'unavailable';
    return 'failed';
}

/** The code of a generation that failed, by its `error` (Refusals::failureCode): each of them has its own sentence. */
export function failureCode(error: string | null | undefined): 'unfit' | 'not_prepared' | 'refused' | 'failed' {
    return error === 'photo_unfit' ? 'unfit' : error === 'photo_not_prepared' ? 'not_prepared' : error === 'photo_refused' ? 'refused' : 'failed';
}

/**
 * What to tell the visitor about an answer that started no model. `body` null = no JSON came (a server error page, no
 * connection with status 0). An answer's own sentence is used only when it is ours (it names an `error` or a `code`):
 * the framework's English "Too Many Attempts." is not shown to anybody.
 */
export function refusalOf(status: number, body: RefusalBody | null): Refusal {
    const d = texts();
    const code = codeOf(status, body);
    const fill = (s: string): string => s.replace(':n', String(body?.limit ?? '')).replace(':m', String(body?.login_limit ?? '')).replace(':price', body?.price ?? '').replace(':missing', body?.missing ?? '');
    const own = typeof body?.message === 'string' && body.message !== '' && (body.code || body.error) ? body.message : '';
    const text = own || fill(d?.messages[code] ?? d?.messages.failed ?? '');
    const advice = typeof body?.advice === 'string' ? body.advice : (code === 'wish' && !body?.advice ? d?.wish_keep ?? '' : '');
    return { code, title: body?.title ?? d?.titles[d.groups[code] ?? 'failed'] ?? '', text: advice ? `${text} ${advice}` : text };
}

const ICON = '<svg class="mt-0.5 h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>';

/**
 * Shows the box at `target` (before it, or as the first / the last thing inside it) and brings it into view. It stays until
 * clearRefusals(): the next try, or another photo. Returns the box, for a link the page wants to add to its sentence.
 */
export function showRefusal(target: HTMLElement, how: 'before' | 'prepend' | 'append', r: Refusal, scroll = true): HTMLElement {
    const box = document.createElement('div');
    box.dataset.refusal = r.code;
    box.setAttribute('role', 'alert');
    box.tabIndex = -1;
    box.className = 'w-full rounded-xl border-2 border-red-600 bg-red-50 p-3 text-left text-sm leading-snug text-ink';
    const head = document.createElement('p');
    head.className = 'flex items-start gap-2 text-base font-semibold text-red-800';
    head.innerHTML = ICON;
    const title = document.createElement('span'); title.textContent = r.title;
    head.appendChild(title);
    const body = document.createElement('p');
    body.dataset.refusalText = '';
    body.className = 'mt-1';
    body.textContent = r.text;
    if (r.title) box.append(head, body); else box.append(body);
    if (how === 'before') target.before(box); else if (how === 'prepend') target.prepend(box); else target.append(box);
    if (scroll) bringIntoView(box);
    return box;
}

/**
 * Brings the box into the window once it can be seen, and again when the page moved under it. The window of the ways is hidden
 * while the dots are over the viewer and comes back only when they have scattered (particles.ts), and the page may still be
 * on its way to the viewer: the box is looked at for three seconds, until it sits whole in the window twice in a row. A
 * visitor who touches the page meanwhile is left alone.
 */
function bringIntoView(box: HTMLElement): void {
    let tries = 0;
    let settled = 0;
    let hands = false;
    const stop = (): void => { hands = true; };
    const events = ['touchstart', 'wheel', 'keydown', 'mousedown'] as const;
    events.forEach((e) => window.addEventListener(e, stop, { passive: true, once: true }));
    const look = (): void => {
        if (hands || !box.isConnected || ++tries > 20) { events.forEach((e) => window.removeEventListener(e, stop)); return; }
        if (box.offsetParent !== null) {
            const r = box.getBoundingClientRect();
            const whole = r.top >= 0 && r.bottom <= window.innerHeight && !clipped(box, r);
            settled = whole ? settled + 1 : 0;
            if (!whole) box.scrollIntoView({ behavior: tries > 1 ? 'auto' : 'smooth', block: r.height > window.innerHeight * 0.8 ? 'start' : 'center' });
            if (settled >= 2) { events.forEach((e) => window.removeEventListener(e, stop)); return; }
        }
        window.setTimeout(look, 150);
    };
    requestAnimationFrame(look);
}

/** Whether a window that scrolls inside the page (the photo window over the viewer) hides a part of the box. */
function clipped(box: HTMLElement, r: DOMRect): boolean {
    for (let p = box.parentElement; p && p !== document.body; p = p.parentElement) {
        const flow = getComputedStyle(p).overflowY;
        if (flow === 'visible') continue;
        const c = p.getBoundingClientRect();
        if (r.top < c.top - 1 || r.bottom > c.bottom + 1) return true;
    }
    return false;
}

/** Takes every box away (inside `root`, or on the whole page). */
export function clearRefusals(root: ParentNode = document): void {
    root.querySelectorAll('[data-refusal]').forEach((el) => el.remove());
}
