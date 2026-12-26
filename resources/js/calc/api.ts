export interface FileInfo {
    product_prices?: Record<number, number[]>;
    /** a figure with a thin leg or neck: the smallest longest side it is offered in, mm (FigureMinSize) */
    min_size_mm?: number;
    uuid: string;
    name: string;
    ext: string;
    status: string;
    /** while the server processes the file: what it does now */
    step?: 'convert' | 'analyse' | null;
    /** … and how long files like it usually take, in seconds; null = nobody knows */
    eta_s?: number | null;
    error: string | null;
    triangles?: number | null;
    big_model?: boolean;          // millions of triangles: thinned before the slice, the slice takes minutes (docs/AL.md §10.11)
    bbox: { x: number; y: number; z: number } | null;
    volume_mm3: number | null;
    area_mm2: number | null;
    issues: string[];
    stl_url: string | null;
    /** a generated model and a guest: the download button leads to the registration (DownloadGate) */
    download_needs_account?: boolean;
    /** what the viewer loads of a big model: a light copy of it with its own triangle ranges by colour (X-Groups); null = stl_url */
    view_url?: string | null;
    /** the coloured look of a generated model (the generator's GLB), for the viewer only; null when there is none or it is too big */
    glb_url?: string | null;
    /** where the viewer sends a still of those colours (the print's video), once per file; null when it has one */
    shot_url?: string | null;
    /** where that GLB lies over the STL, measured by the server (4x4 row-major) and the height (mm) the figure stands on its base; absent for older files */
    glb_matrix?: number[] | null;
    glb_base_top_z?: number | null;
    /** the planes the body was cut by (a classic bust's arms), [nx, ny, nz, d] kept where n.x >= d, in the STL's mm */
    glb_clip?: number[][] | null;
    /** the steps of a pet base under paws that stood higher, [x0, y0, x1, y1, top] in the STL's mm: part of the base */
    glb_risers?: number[][] | null;
    /** the raised name below the base's top: its triangles [from, to) on stl_url and the colour it prints in (ModelPainter::nameOf) */
    glb_name?: { hex: string; runs: number[][] } | null;
    kind?: string;
    hints?: { supports?: boolean; infill?: number; quality?: string; vase?: boolean };
    generation?: { token: string; refinable: boolean; design?: boolean; scad?: boolean; pedestal?: ({ type: string; name: string; dedication: string; sink?: number; tidy?: boolean; cut_controls?: boolean; cut_shift?: number; pitch?: number } & FigureLook) | null; pet?: ({ style: string; type: string; name: string; dedication: string; thinnest_mm: number | null; safe_mm: number; with_person?: boolean; stumps?: number } & FigureLook) | null } | null;
    parts?: string[];
    /** a map made here (/tools/map): its notes, the regions the viewer paints by, and while it is built, the phase */
    map?: Record<string, unknown> | null;
    mold?: { parts?: number; pieces?: number; fill?: boolean; added_ml?: number; undercut_before_pct?: number; cast_url?: string; cast_flags_url?: string; type?: string; axis: string; angle_deg?: number | null; undercut_pct: number; verdict?: string; box: number[]; resin_ml: number; silicone_ml?: number; mold_cm3: number; wall: number; warnings: string[]; keys?: number; variant?: string; cast_ml?: number; core_ml?: number; vents?: number; funnel_at?: string; keys_type?: string; silicone_box_ml?: number; saving_pct?: number } | null;
    tool?: { kind: string; family?: string | null; params: Record<string, unknown>; url: string; pieces_url?: string | null } | null;   // pieces_url: a design whose coloured parts lie in one body (ToolsApiController::paramPieces)
    /** built with its face on the bed (flush colours, a medal's flush motif): the previews show it turned over, motif up (docs/AN.md §26 C) */
    face_down?: boolean;
    nearest?: { hex: string; spool: { code: string; name: string; hex: string; pattern?: string; hexes?: string[]; material: string; finish: string; photo: string | null; in_stock: boolean } }[];
    /** colours painted in a slicer (session 2's analysis on upload, docs/AN.md §19): the runs of the preview STL's triangles by colour */
    groups?: { hex: string; from: number; to: number }[] | null;
    /** the painted colours by share; `merged` = too small to print on its own, given to the body's colour */
    colors?: { hex: string; share: number; merged?: boolean; into?: string }[] | null;
    /** count = colours printed (at most 4, the rest merged: too_many), status of the analysis on upload */
    colors_info?: { count: number; merged: number; too_many: boolean; status: string } | null;
    check?: { status: string; items: { level: 'error' | 'advice' | 'ok'; code: string; params: Record<string, string> }[] };
    /** where the model can be coloured (/tools/paint?from=<uuid>, docs/AS.md); null when the tool is not offered */
    paint_url?: string | null;
    /** a generated model goes to print as this file: painted in the colours of its figure, base and name (ModelPainter::auto) */
    print_uuid?: string | null;
    /** "send me my bust": where a visitor without an account leaves his e-mail at a model from a photo (ModelLeadController); null = not offered */
    keep_url?: string | null;
}

export interface CalcInfo {
    token: string;
    url: string;
    status: string;
    error: string | null;
    params: Record<string, unknown>;
    /** the estimate; minutes_min/max, range and shape say how far the slice may land by the model's shape (docs/M.md §6) */
    rough: { grams: number; minutes: number; price_min: number; price_max: number; minutes_min?: number; minutes_max?: number; range?: { time: [number, number]; price: [number, number] }; shape?: { height_mm: number | null; fill_g_cm3: number | null; overhang_share: number | null }; prices: unknown[] } | null;
    slicer: { grams: number; meters?: number | null; minutes: number; minutes_by_mode?: Record<string, number>; layers?: number | null; dims: { x: number; y: number; z: number }; supports_used: boolean; warnings: string[] } | null;
    prices: { profile: string; label: string | null; total: number; lead_time_days: number; unit: { material: number; time: number; royalty: number }; setup: number; quantity: number }[] | null;
    file: FileInfo | null;
    /** a painted file: the price of one piece in one colour and in colour (with the tower and the changes), in the prices' currency */
    colors?: { one: number; multi: number; count: number } | null;
}

const routes = () => (window as unknown as { MP_ROUTES: Record<string, string> }).MP_ROUTES;

async function json<T>(res: Response): Promise<T> {
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
        const msg = (body as { message?: string }).message ?? `HTTP ${res.status}`;
        throw new Error(msg);
    }
    return body as T;
}

export async function uploadFile(file: File, geometry?: { volume_mm3: number; area_mm2: number }, onProgress?: (pct: number) => void): Promise<FileInfo> {
    const form = new FormData();
    form.append('file', file, file.name);
    if (geometry) {
        form.append('volume_mm3', String(geometry.volume_mm3));
        form.append('area_mm2', String(geometry.area_mm2));
    }
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', routes().uploads);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.withCredentials = true;
        xhr.upload.onprogress = (e) => { if (e.lengthComputable && onProgress) onProgress(Math.round((e.loaded / e.total) * 100)); };
        xhr.onload = () => {
            try {
                const body = JSON.parse(xhr.responseText || '{}');
                if (xhr.status >= 200 && xhr.status < 300) resolve(body.file as FileInfo);
                else reject(new Error(body.message ?? `HTTP ${xhr.status}`));
            } catch (e) { reject(e); }
        };
        xhr.onerror = () => reject(new Error('network'));
        xhr.send(form);
    });
}

/**
 * What a preview says about its model: the header X-Model-Meta. A header has to stay small, so the heaviest notes (the
 * guide of a layered picture, a long outline) may wait on the server; `more` is their key and one more request brings
 * them back to where they belong. null when the response carries no meta.
 */
export async function modelMeta<T extends { notes?: unknown; parts?: unknown }>(res: Response): Promise<T | null> {
    const meta = JSON.parse(res.headers.get('X-Model-Meta') ?? 'null') as (T & { more?: string }) | null;
    if (!meta?.more) return meta;
    const key = meta.more; delete meta.more;
    try {
        const rest = await json<{ notes?: Record<string, unknown>; parts?: unknown }>(await fetch(new URL(`/api/tools/preview/${key}/meta`, res.url || location.href), { credentials: 'same-origin', headers: { Accept: 'application/json' } }));
        meta.notes = { ...(meta.notes as Record<string, unknown> | undefined), ...rest.notes };
        if (rest.parts) meta.parts = rest.parts;
    } catch { /* the rest is gone (an old page): the model is shown without it */ }
    return meta;
}

export async function createCalculation(payload: Record<string, unknown>): Promise<CalcInfo> {
    const res = await fetch(routes().calculations, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload),
    });
    return (await json<{ calculation: CalcInfo }>(res)).calculation;
}

export async function getCalculation(token: string): Promise<CalcInfo> {
    const res = await fetch(`${routes().calcShow}/${token}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    return (await json<{ calculation: CalcInfo }>(res)).calculation;
}

export async function getFile(uuid: string): Promise<FileInfo> {
    const res = await fetch(`${routes().files}/${uuid}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    return (await json<{ file: FileInfo }>(res)).file;
}

/** What a generated figure's page needs to know about its look and the height of its base (PedestalChanger::heightState and lookState). */
export interface FigureLook {
    lowpoly?: boolean;
    faces?: number | null;
    faces_made?: number | null;
    lowpoly_error?: string | null;
    /** the height asked for in mm, null = the automatic one */
    pedestal_h?: number | null;
    /** the slider's range and the automatic height of the base in mm, null for a base without a height */
    height?: { min: number; max: number; auto: number } | null;
    height_now?: number | null;
    /** the rule of stability made the base larger than the paws or the chest need */
    base_grown?: boolean;
}
