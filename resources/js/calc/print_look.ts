/**
 * Under the preview of a statuette made from a photo (tools/_print_look.blade.php): the photo's colours, or the
 * statuette as we print it, in filament colours, and the dots of the colours the figure can be had in. Roman,
 * 12 Dec 2026: the page showed the dog in the photo's colours, the order a copper statuette, and the visitors left
 * there. The look is the viewer's (Viewer.setPrintLook); a colour other than the model's own is asked of the server
 * only when the visitor goes on to the order (POST …/print-colour: the model's painted twin in that colour), so trying
 * colours costs nothing.
 */
import type { Stage } from './tool_page';
import type { FileInfo } from './api';

export interface PrintLookFile extends FileInfo { print_look?: { figure: string; base: string; name: string | null } | null }

export interface PrintLookControls {
    /** a model came to the stage (or a changed one): its own colours; the look and the dot chosen stay as they were */
    fromFile(file: PrintLookFile): void;
}

const near = (a: string, b: string): number => {
    const n = (h: string): number[] => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
    const [x, y] = [n(a), n(b)];
    return Math.hypot(x[0] - y[0], x[1] - y[1], x[2] - y[2]);
};

export function bindPrintLook(stage: Stage, step: (name: string, what?: string) => void): PrintLookControls {
    const box = document.getElementById('figure-look');
    const photo = document.getElementById('figure-look-photo');
    const print = document.getElementById('figure-look-print');
    if (!box || !photo || !print) return { fromFile: () => undefined };
    const dots = [...box.querySelectorAll<HTMLButtonElement>('#figure-look-colours button[data-colour]')];
    let file: PrintLookFile | null = null;
    let on = false;
    let chosen: { id: number; hex: string } | null = null;

    const own = (): { figure: string; base: string; name: string | null } | null => file?.print_look ?? null;
    // the dot of the model's own colour (the nearest one, when a spool of about that colour is offered)
    const ownDot = (): HTMLButtonElement | null => {
        const o = own();
        if (!o) return null;
        const best = dots.map((d) => ({ d, far: near(String(d.dataset.hex), o.figure) })).sort((a, b) => a.far - b.far)[0];
        return best && best.far < 40 ? best.d : null;
    };
    const apply = (): void => {
        const o = own();
        const figure = chosen?.hex ?? o?.figure ?? null;
        // a name that prints in the figure's colour (a pet's) follows it; a name of its own colour (a bust's gold) stays
        const name = o && o.name && o.name.toLowerCase() !== o.figure.toLowerCase() ? o.name : figure;
        stage.viewer.setPrintLook(on && o && figure ? { figure, base: o.base, name } : null);
        photo.setAttribute('aria-pressed', String(!on));
        print.setAttribute('aria-pressed', String(on));
        const mine = chosen ? dots.find((d) => Number(d.dataset.colour) === chosen!.id) ?? null : ownDot();
        dots.forEach((d) => d.setAttribute('aria-pressed', String(on && d === mine)));
    };
    photo.addEventListener('click', () => { on = false; step('look_photo'); apply(); });
    print.addEventListener('click', () => { on = true; step('look_print'); apply(); });
    dots.forEach((d) => d.addEventListener('click', () => {
        chosen = { id: Number(d.dataset.colour), hex: String(d.dataset.hex) };
        on = true;
        step('look_color', `c${chosen.id}`);
        apply();
    }));

    // on the way to the order: the model's twin in the colour chosen, when it is another one than the model's own
    stage.beforeLeave = async (uuid: string): Promise<string> => {
        const o = own();
        if (!chosen || !file || !o || uuid !== (file as FileInfo & { print_uuid?: string | null }).print_uuid || chosen.hex.toLowerCase() === o.figure.toLowerCase()) return uuid;
        const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
        const res = await fetch(String(box.dataset.url).replace(':uuid', file.uuid), { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ color: chosen.id }) });
        const json = await res.json().catch(() => ({})) as { print_uuid?: string; print_look?: PrintLookFile['print_look'] };
        if (!res.ok || !json.print_uuid) return uuid;
        (file as FileInfo & { print_uuid?: string | null }).print_uuid = json.print_uuid;
        file.print_look = json.print_look ?? file.print_look;
        return json.print_uuid;
    };

    return {
        fromFile(f: PrintLookFile): void {
            file = f;
            box.classList.toggle('hidden', !f.print_look || !f.glb_url);
            apply();
        },
    };
}
