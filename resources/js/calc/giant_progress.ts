/**
 * A giant statue on its order page (App\Domain\Farm\GiantPrints): how many of its parts are printed and the statue from the
 * front, the printed parts filled in. Every word comes from the server with the state.
 */
export interface GiantState {
    done: number;
    total: number;
    printing: number;
    paid: boolean;
    text: string;
    finish: string | null;
    front: { w: number; h: number; cells: { x: number; y: number; w: number; h: number; n: string; done: number; printing: boolean }[] } | null;
    plan_url: string | null;
    delivery: string | null;
}

const NS = 'http://www.w3.org/2000/svg';

export function renderGiant(g: GiantState | null | undefined): void {
    const box = document.getElementById('farm-giant');
    if (!box) return;
    box.classList.toggle('hidden', !g);
    if (!g) return;
    const el = (id: string) => document.getElementById(id);
    const line = (id: string, text: string | null) => {
        const p = el(id);
        if (!p) return;
        p.textContent = text ?? '';
        p.classList.toggle('hidden', !text);
    };
    el('farm-giant-text')!.textContent = g.text;
    el('farm-giant-bar')!.style.width = `${g.total ? Math.round((g.done / g.total) * 100) : 0}%`;
    line('farm-giant-finish', g.finish);
    line('farm-giant-delivery', g.delivery);
    const plan = el('farm-giant-plan') as HTMLAnchorElement | null;
    if (plan) {
        plan.classList.toggle('hidden', !g.plan_url);
        if (g.plan_url) plan.href = g.plan_url;
    }
    const map = el('farm-giant-map');
    if (!map) return;
    map.classList.toggle('hidden', !g.front);
    // a map's grid of tiles is folded while the order is being chosen and opens by itself once it is paid (once: the customer may fold it again)
    const fold = map.closest('details');
    if (fold) {
        fold.classList.toggle('hidden', !g.front);
        if (g.paid && !fold.dataset.opened) { fold.open = true; fold.dataset.opened = '1'; }
    }
    if (!g.front) return;
    const svg = map.querySelector('svg')!;
    const pad = Math.max(g.front.w, g.front.h) * 0.01;
    svg.setAttribute('viewBox', `${-pad} ${-pad} ${g.front.w + 2 * pad} ${g.front.h + 2 * pad}`);
    svg.replaceChildren();
    for (const c of g.front.cells) {
        const rect = (w: number, h: number, y: number, fill: string, stroke: string) => {
            const r = document.createElementNS(NS, 'rect');
            r.setAttribute('x', String(c.x));
            r.setAttribute('y', String(y));
            r.setAttribute('width', String(w));
            r.setAttribute('height', String(h));
            r.setAttribute('fill', fill);
            r.setAttribute('stroke', stroke);
            r.setAttribute('stroke-width', String(pad * 0.4));
            svg.append(r);
        };
        rect(c.w, c.h, c.y, c.printing ? '#fef3c7' : '#ffffff', 'none');
        // the printed share of the parts that lie one behind another in this box, from the bottom up
        if (c.done > 0) rect(c.w, c.h * c.done, c.y + c.h * (1 - c.done), '#5eead4', 'none');
        rect(c.w, c.h, c.y, 'none', '#64748b');
        const size = Math.min(c.h * 0.28, (c.w / Math.max(3, c.n.length)) * 1.5);
        const t = document.createElementNS(NS, 'text');
        t.setAttribute('x', String(c.x + c.w / 2));
        t.setAttribute('y', String(c.y + c.h / 2));
        t.setAttribute('font-size', String(size));
        t.setAttribute('text-anchor', 'middle');
        t.setAttribute('dominant-baseline', 'central');
        t.setAttribute('fill', '#0f172a');
        t.textContent = c.n;
        svg.append(t);
    }
}
