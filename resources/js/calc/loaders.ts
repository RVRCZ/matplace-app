import { BufferGeometry, Group, Mesh } from 'three';
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';
import { OBJLoader } from 'three/examples/jsm/loaders/OBJLoader.js';
import { ThreeMFLoader } from 'three/examples/jsm/loaders/3MFLoader.js';
import { mergeGeometries } from 'three/examples/jsm/utils/BufferGeometryUtils.js';
import type { ColorGroup } from './painted';

/** Formats the browser can parse itself for the instant estimate. Others wait for the server. */
export const BROWSER_FORMATS = ['stl', '3mf', 'obj'];

export function extensionOf(name: string): string {
    return (name.split('.').pop() ?? '').toLowerCase();
}

export async function loadGeometry(file: File): Promise<BufferGeometry | null> {
    const ext = extensionOf(file.name);
    if (!BROWSER_FORMATS.includes(ext)) return null;
    const buf = await file.arrayBuffer();
    if (ext === 'stl') return new STLLoader().parse(buf);
    if (ext === 'obj') return collect(new OBJLoader().parse(new TextDecoder().decode(buf)));
    if (ext === '3mf') return collect(new ThreeMFLoader().parse(buf));
    return null;
}

export async function loadGeometryFromUrl(url: string, on?: MeshProgress): Promise<BufferGeometry> {
    return (await loadView(url, on)).geom;
}

/** Bytes of a model that are here, of how many (0 = not known). */
export type MeshProgress = (got: number, total: number) => void;

/** A mesh from the server, told as it comes; its whole size is in X-Mesh-Bytes (a compressed answer has no length). */
export async function fetchMesh(url: string, on?: MeshProgress): Promise<{ res: Response; body: ArrayBuffer }> {
    const res = await fetch(url, { credentials: 'same-origin' });
    if (!res.ok) throw new Error('stl fetch failed');
    if (!on || !res.body) return { res, body: await res.arrayBuffer() };
    const total = Number(res.headers.get('X-Mesh-Bytes') ?? 0) || 0;
    const reader = res.body.getReader();
    const chunks: Uint8Array[] = [];
    let got = 0;
    on(0, total);
    for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        chunks.push(value);
        got += value.length;
        on(got, total);
    }
    const all = new Uint8Array(got);
    let at = 0;
    chunks.forEach((c) => { all.set(c, at); at += c.length; });
    return { res, body: all.buffer };
}

/** A model for the viewer: a light copy of a big one brings its own triangle ranges by colour (X-Groups), null = the file's. */
export async function loadView(url: string, on?: MeshProgress): Promise<{ geom: BufferGeometry; groups: ColorGroup[] | null }> {
    const { res, body } = await fetchMesh(url, on);
    let groups: ColorGroup[] | null = null;
    try { groups = JSON.parse(res.headers.get('X-Groups') ?? 'null') as ColorGroup[] | null; } catch { groups = null; }
    return { geom: new STLLoader().parse(body), groups };
}

/** Merge every mesh in a loaded group into one world-space, non-indexed geometry. */
function collect(root: Group): BufferGeometry | null {
    root.updateMatrixWorld(true);
    const parts: BufferGeometry[] = [];
    root.traverse((o) => {
        const m = o as Mesh;
        if (m.isMesh && m.geometry) {
            const g = (m.geometry as BufferGeometry).clone();
            g.applyMatrix4(m.matrixWorld);
            const plain = g.index ? g.toNonIndexed() : g;
            for (const key of Object.keys(plain.attributes)) if (key !== 'position') plain.deleteAttribute(key);
            parts.push(plain);
        }
    });
    if (!parts.length) return null;
    const merged = parts.length === 1 ? parts[0] : mergeGeometries(parts, false);
    if (!merged) return null;
    merged.computeVertexNormals();
    return merged;
}
