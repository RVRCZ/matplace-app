import {
    AmbientLight, BufferGeometry, Color, ConeGeometry, CylinderGeometry, DirectionalLight, GridHelper, Group, HemisphereLight, Line, LineBasicMaterial,
    LineSegments, Material, Mesh, MeshBasicMaterial, MeshStandardMaterial, PerspectiveCamera, Raycaster, Scene, SphereGeometry, Vector2, Vector3,
    WebGLRenderer, Box3, Object3D, Float32BufferAttribute, PlaneGeometry, EdgesGeometry, DoubleSide, Plane, RingGeometry, Matrix4,
    BackSide, FrontSide, SRGBColorSpace,
} from 'three';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';
import { mergeVertices } from 'three/examples/jsm/utils/BufferGeometryUtils.js';
import { colorHolder, type ExactFit } from './color_model';
type Mat4 = Matrix4;

/** Default colour of a previewed model: a calm, slightly desaturated blue, like a light-blue PLA spool. */
export const MODEL_COLOR = 0x83a6d4;

/**
 * How a printed filament takes the light, by the finish of its spool (farm_colors.finish): [roughness, metalness].
 * A plain PLA or PETG has a soft sheen, a silk one shines, a matte one does not; a colour picked freely is a plain one.
 * The metalness stays low or none: it darkens the colour itself, and a part has to stay in the colour that was picked.
 * The shine comes from the lamps alone, as on the bust: a room to mirror (RoomEnvironment) was tried and washed the
 * colours out, flat walls most of all.
 */
const GLOSS: Record<string, [number, number]> = {
    solid: [0.38, 0], silk: [0.26, 0.15], glitter: [0.32, 0.1], matte: [0.82, 0], cf: [0.78, 0], flex: [0.58, 0],
};
/** Faces that meet at less than this angle shade as one smooth surface; a sharper edge stays an edge (a box, raised letters). */
const CREASE_DEGREES = 38;
/** The finish of the spools of the farm's catalogue, by their code and by their hex ('#rrggbb'), lower case (see setPalette). */
const FINISH: Record<string, string> = {};
const finishKey = (color: string): string => (/^[0-9a-f]{6}$/i.test(color) ? `#${color}` : color).toLowerCase();
/** The look (a key of GLOSS) of a colour given by its hex or the code of its spool; `finish` when the caller knows it. */
const lookOf = (color: string | null | undefined, finish?: string | null): string => {
    const key = finish || (color ? FINISH[finishKey(color)] : '') || 'solid';
    return GLOSS[key] ? key : 'solid';
};

/** Small three.js viewer: one mesh, orbit controls, auto-fit, resize aware, touch friendly. */
export class Viewer {
    private renderer: WebGLRenderer;
    private scene = new Scene();
    private camera: PerspectiveCamera;
    private controls: OrbitControls;
    private mesh: Mesh | null = null;
    private supports: LineSegments | null = null;
    private grid: GridHelper | null = null;
    private frontal = false;
    // one look for every tool and the calculator: a filament with a soft sheen, shaded smooth where the surface is smooth
    // (creaseNormals keeps every real edge sharp, so boxes and embossed letters stay readable)
    private material = new MeshStandardMaterial({ color: MODEL_COLOR, roughness: GLOSS.solid[0], metalness: GLOSS.solid[1], flatShading: false });
    // parts in their own filament colours (vertex colours): the same look, one material for every finish that is on show
    private paints = new Map<string, MeshStandardMaterial>();
    // generated busts and figures: light bronze and smooth shading, so the preview reads as a small sculpture, not as facets
    private sculptureMaterial = new MeshStandardMaterial({ color: 0xc98f5a, roughness: 0.42, metalness: 0.25, flatShading: false });
    // the faceted (low-poly) figure: gold like the bear it is made after, every triangle shaded on its own
    private facetMaterial = new MeshStandardMaterial({ color: 0xd4a531, roughness: 0.4, metalness: 0.35, flatShading: true });
    // plates (signs, reliefs, lithophanes): colour follows the height, so letters and pictures read like a two-colour print
    private plateMaterial = new MeshStandardMaterial({ color: 0xffffff, roughness: 0.85, metalness: 0.0, flatShading: true, vertexColors: true });
    private xray = false;
    private look = 'solid';                             // the finish of the colours setGeometry or paint gave the model
    private plainLook = 'solid';                        // the finish of the plain model's colour (setColor)

    // ── the tool page's additions (see "Tool page" below); every other page leaves them untouched ──
    private pieces: Piece[] = [];
    private basePos: Float32Array | null = null;        // positions as the file has them (the spread view moves copies)
    private baseCol: Float32Array | null = null;        // colours as setGeometry painted them, null = plain material
    private baseMaterial: Material | null = null;
    private pieceColors = new Map<number, [number, number, number]>();
    private facetLook = false;                         // the model on show is a faceted figure (flat): its pieces take their colours but keep the facets
    private pieceLooks = new Map<number, string>();     // the finish of a piece's filament, where its colour is a spool's
    private selected = -1;
    private highlight: Mesh | null = null;
    private spread = 0;
    private spreadAxis: 'x' | 'y' | 'z' | null = null;      // a stack of plates comes apart along one axis, in order
    private planes: Group | null = null;                    // cutting planes drawn on the model (the split tool)
    private hold = false;
    private framed = false;
    private framedSize = 0;
    private bed: { x: number; y: number; margin: number } | null = null;
    private bedGroup: Group | null = null;
    private over = false;
    private bedCheck = true;
    private handles: { id: string; axis: 'x' | 'y' | 'z'; group: Group; dir: Vector3 }[] = [];
    private onHandle: ((id: string, mm: number, phase: 'move' | 'end') => string | void) | null = null;
    private handleLabel: HTMLElement | null = null;
    private onPick: ((index: number, piece: Piece | null, at: [number, number, number] | null) => void) | null = null;
    private tilt = 0;                                // preview of the bust's lean in degrees (setTilt), before the server cuts it
    private turned = false;                             // the model is shown turned over, its back up (setTurned)
    private sunk: Uint8Array | null = null;             // one flag per triangle that is the floor of something sunk into the model (setSunk)
    private marker: { group: Group; path: [number, number][]; z: number } | null = null;
    private onMarker: ((share: number, phase: 'move' | 'end') => string | void) | null = null;
    private draw: { z: number; color: string } | null = null;
    private onDraw: ((points: [number, number][]) => void) | null = null;
    private frame: { group: Group; grips: Mesh[]; box: [number, number, number, number]; z: number } | null = null;
    private onFrame: ((change: FrameChange, phase: 'move' | 'end') => string | void) | null = null;
    private frameWithin: ((change: FrameChange) => FrameChange) | null = null;      // what a drag of the frame is held to (the face of a product)
    private framing: { mode: 'move' | 'size' | 'turn'; from: Vector3; change: FrameChange; x: number; y: number; moved: boolean } | null = null;
    private listening = false;
    private anim: { from: Vector3; to: Vector3; t0: number; ms: number; next?: Vector3 } | null = null;

    constructor(private canvas: HTMLCanvasElement) {
        this.renderer = new WebGLRenderer({ canvas, antialias: true, alpha: false });
        this.renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        this.scene.background = new Color(0xf8fafc);
        this.camera = new PerspectiveCamera(40, 1, 0.1, 100000);
        this.controls = new OrbitControls(this.camera, canvas);
        this.controls.enableDamping = true;
        this.scene.add(new AmbientLight(0xffffff, 0.9));
        this.scene.add(new HemisphereLight(0xffffff, 0x94a3b8, 1.2));
        const key = new DirectionalLight(0xffffff, 2.6);   // raking light from the front-left: relief casts readable shading
        key.position.set(-1.5, 2.2, 2.5);
        this.scene.add(key);
        const fill = new DirectionalLight(0xffffff, 1.0);
        fill.position.set(2.5, 1.0, -1.5);
        this.scene.add(fill);
        new ResizeObserver(() => this.resize()).observe(canvas);
        this.resize();
        this.loop();
    }

    /**
     * kind: what the model is ('lithophane' previews as if lit from behind: thin = bright)
     * faces: one number per triangle of the file and the colours they stand for; the triangles keep their order
     */
    /** `plain`: one solid in the filament colour of setColor(), whatever its shape or kind – never the plate's gradient nor the sculpture's bronze (a designed part) */
    setGeometry(geom: BufferGeometry, scale = 1, kind: string | null = null, regions: Region[] | null = null, faces: FacePaint | null = null, plain = false, flat = false): void {
        if (this.mesh) {
            this.scene.remove(this.mesh);
            this.mesh.geometry.dispose();
        }
        this.colored = false;
        this.overStl = false;
        this.lidPlane = null;
        this.clipSync = null;
        if (this.baseMesh) {
            (this.baseMesh.material as Material).dispose();
            this.baseMesh.children.forEach((c) => { (c as Mesh).geometry?.dispose(); ((c as Mesh).material as Material | undefined)?.dispose(); });
            this.baseMesh = null;
        }
        this.dropPreview();
        if (this.grid) this.scene.remove(this.grid);
        const painted = !!faces && paintByFaces(geom, faces);
        // `flat`: a faceted figure keeps its facets: no welded vertices, no smooth normals, no crease pass (a normal per triangle)
        const facets = flat && !plain && !regions?.length && !painted;
        this.facetLook = facets;
        const sculpture = !facets && !plain && kind === 'generated' && !regions?.length && !painted;
        if (facets) {
            geom.deleteAttribute('normal');
            if (geom.index) geom = geom.toNonIndexed();
            geom.computeVertexNormals();
        }
        if (sculpture) {
            // STL has no shared vertices; weld them so the normals blend across faces
            geom.deleteAttribute('normal');
            geom = mergeVertices(geom, 1e-4);
            geom.computeVertexNormals();
        }
        if (!geom.getAttribute('normal')) geom.computeVertexNormals();
        // a real two-colour print changes colour at one height: no triangle may reach across it
        const change = regions?.find((r) => r.exact);
        if (change && !painted) geom = cutAtHeight(geom, change.z0);
        // in the colours of its filaments (faces, parts), or a plate whose colour follows the height, or plain
        const filament = painted || (!!regions?.length && paintByRegion(geom, regions));
        // a designed part is a plain solid however flat it is (a thin gear is no sign plate; Roman, 1 Dec 2026: the gear went white after a slider move)
        const plate = !plain && !filament && !regions?.length && paintByHeight(geom, kind === 'lithophane', kind === 'qr');
        // the plate is drawn in facets, as it was; the bust got its smooth normals above
        if (!plate && !sculpture && !facets) creaseNormals(geom, CREASE_DEGREES);
        const looks = new Set((painted ? [] : regions ?? []).map((r) => lookOf(r.color)));
        this.look = looks.size === 1 ? [...looks][0] : 'solid';
        geom.clearGroups();
        // Z-up files (all print formats) → three.js Y-up
        this.mesh = new Mesh(geom, filament ? this.paintOf(this.look) : plate ? this.plateMaterial : facets ? this.facetMaterial : sculpture ? this.sculptureMaterial : this.material);
        this.frontal = sculpture || facets;
        this.mesh.rotation.x = -Math.PI / 2;
        this.tilt = 0;
        if (this.turned) this.mesh.rotation.y = Math.PI;        // a model that comes while the back is on show is shown from the back too
        this.mesh.scale.setScalar(scale);
        this.scene.add(this.mesh);
        this.fit();
        this.afterGeometry();
    }

    /** True while a generator's coloured model (GLB) is drawn instead of the STL's grey, see showColored(). */
    private colored = false;
    private static readonly HIDDEN = new MeshBasicMaterial({ colorWrite: false, depthWrite: false });

    /**
     * Draws the coloured model a generator made (its GLB) in place of the STL that was set last, fitted to that STL. The STL
     * stays in the scene unseen (its size, the picking and the framing are the same), so a failure anywhere here leaves the
     * grey model on show. Returns false when nothing was changed (another model has come meanwhile, or it did not fit).
     */
    /** The geometry of the model on show, as the viewer holds it (setGeometry may have welded a copy). */
    shownGeometry(): BufferGeometry | null {
        return this.mesh?.geometry ?? null;
    }

    /**
     * The generator's coloured model alone, in place of a model that does not exist yet: `geom` is a box of its size that was
     * just set (kept unseen, the framing and the bed use it), `fit` the matrix of previewFit(). The next setGeometry removes it.
     */
    showPreview(color: Object3D, geom: BufferGeometry, fit: Mat4, base: BufferGeometry | null = null): boolean {
        const mesh = this.mesh;
        if (!mesh || mesh.geometry !== geom) return false;
        const holder = new Group();
        holder.matrixAutoUpdate = false;
        holder.matrix.copy(fit);
        holder.add(color);
        mesh.add(holder);
        // the base the printable file will stand on, in its graphite, until the file itself comes (the bust stood bare for
        // half a minute and its base popped up later: Roman, 24 Nov 2026)
        if (base) mesh.add(new Mesh(base, new MeshStandardMaterial({ color: 0x3a3d42, roughness: 0.85, metalness: 0 })));
        mesh.material = Viewer.HIDDEN;
        this.colored = true;
        this.previewHolder = holder;
        return true;
    }
    private previewHolder: Group | null = null;

    /** Frees what the coloured preview held (its textures are tens of megabytes). */
    private dropPreview(): void {
        const h = this.previewHolder;
        this.previewHolder = null;
        h?.traverse((o) => {
            const m = o as Mesh;
            if (!m.isMesh) return;
            m.geometry?.dispose();
            (Array.isArray(m.material) ? m.material : [m.material]).forEach((x) => { (x as MeshBasicMaterial).map?.dispose(); x.dispose(); });
        });
    }

    showColored(color: Object3D, geom: BufferGeometry, exact?: ExactFit | null): boolean {
        const mesh = this.mesh;
        if (!mesh || mesh.geometry !== geom) return false;
        const holder = colorHolder(color, geom, exact);
        if (!holder) return false;
        mesh.add(holder);
        // what the generator left loose (a paw in the air under a dog, Roman 24 Nov 2026) was cleaned out of the printable
        // file: the colours show only what is printed
        const covered = exact ? Viewer.hideStrays(holder, geom, mesh) : null;
        // the printed base is ours, not the generator's: under `top` the STL itself is drawn, solid in dark graphite, and the
        // colours are cut off there; the planes a classic bust's arms were cut by cut the colours too (clipping planes per
        // frame, the mesh may be turned or leaned). Without a base and planes nothing is cut.
        const top = Number(holder.userData.baseTopZ);
        const hasBase = Number.isFinite(top) && top > 0.05;
        // the base's flat top lies exactly at `top`: cut there it vanished and the base looked like an open tray (24 Nov 2026)
        const lid = hasBase ? top + 0.4 : 0;
        // the steps of a pet base under paws that stood higher (Roman, 26 Nov 2026): base, not animal, above the lid too
        const risers = hasBase ? ((holder.userData.risers ?? []) as number[][]) : [];
        const own: Plane[] = ((holder.userData.clip ?? []) as number[][]).map((p) => new Plane(new Vector3(p[0], p[1], p[2]).normalize(), -Number(p[3])));
        if (hasBase) own.push(new Plane(new Vector3(0, 0, 1), -lid));
        if (own.length) {
            const keepBelow = new Plane(new Vector3(0, 0, -1), lid);
            const world = { colour: own.map((p) => p.clone()), below: keepBelow.clone() };
            // a cut leaves the generator's shell open: looking into it one saw the inside of the shirt (Dan, 24 Nov 2026). The
            // outside keeps its colours, the inside is drawn flat in one colour of the model, so a cut reads as a closed face
            const shells: Mesh[] = [];
            holder.traverse((o) => { if ((o as Mesh).isMesh) shells.push(o as Mesh); });
            for (const m of shells) {
                const mats = Array.isArray(m.material) ? m.material : [m.material];
                mats.forEach((x) => { x.clippingPlanes = world.colour; x.side = FrontSide; x.needsUpdate = true; });
                const cap = new Mesh(m.geometry, new MeshBasicMaterial({ color: Viewer.capColor(mats[0]), side: BackSide, clippingPlanes: world.colour }));
                cap.position.copy(m.position); cap.quaternion.copy(m.quaternion); cap.scale.copy(m.scale);
                (m.parent ?? holder).add(cap);
            }
            // … but a chest cut on both sides is a tunnel with nothing behind its openings (one saw through the shoulders, Roman
            // 24 Nov 2026): the printable file is closed, its own flat faces on the planes are drawn there in that colour
            const sides = own.slice(0, own.length - (hasBase ? 1 : 0));
            const flats = sides.length ? Viewer.facesOn(geom, sides) : null;
            if (flats) {
                const firstMat = shells[0] ? (Array.isArray(shells[0].material) ? shells[0].material[0] : shells[0].material) : null;
                // every point of a cut face takes the colour of the model's surface next to it (the shirt black, the skin
                // skin): one colour for all of it drew a light band under a black shirt that looked like a gap (Roman, 24 Nov 2026)
                const painted = Viewer.paintCut(flats, shells, mesh, sides);
                const face = new MeshStandardMaterial({ color: painted ? 0xffffff : (firstMat ? Viewer.capColor(firstMat) : 0x8a8f96), vertexColors: painted,
                    roughness: 0.9, metalness: 0, side: DoubleSide, clippingPlanes: hasBase ? [world.colour[own.length - 1]] : [] });
                const cut = new Mesh(flats, face); cut.name = 'look-colour';
                mesh.add(cut);
            }
            // … and what the printable file has where the colours have nothing (a paw the server moved onto the body, Roman
            // 24 Nov 2026: the leg ended in the air) is drawn in the model's colour; the cut faces of a bust are drawn above
            if (covered && !sides.length) {
                const bare = Viewer.uncovered(geom, covered, lid, risers);
                const firstMat = shells[0] ? (Array.isArray(shells[0].material) ? shells[0].material[0] : shells[0].material) : null;
                if (bare) { const b = new Mesh(bare, new MeshStandardMaterial({ color: firstMat ? Viewer.capColor(firstMat) : 0x8a8f96, roughness: 0.9, metalness: 0, side: DoubleSide })); b.name = 'look-colour'; mesh.add(b); }
            }
            // the planes in `world` follow the mesh in clipSync(); `own` / keepBelow are the truth in the file's own millimetres
            if (hasBase) {
                const graphite = new MeshStandardMaterial({ color: 0x3a3d42, roughness: 0.85, metalness: 0, side: DoubleSide, clippingPlanes: [world.below] });
                const base = new Mesh(geom, graphite);
                mesh.add(base);
                this.baseMesh = base;
                const steps = risers.length ? Viewer.riserFaces(geom, risers, lid) : null;
                // (the offset: in the print look the figure's own colour is drawn on the same faces, setPrintLook)
                if (steps) { const st = new Mesh(steps, new MeshStandardMaterial({ color: 0x3a3d42, roughness: 0.85, metalness: 0, side: DoubleSide, polygonOffset: true, polygonOffsetFactor: -1, polygonOffsetUnits: -1 })); st.name = 'look-base'; base.add(st); }
                // the raised name in the colour it prints in (ModelPainter::nameOf), drawn over the graphite: on a pet's plinth it
                // stands on the front face, below the base's top, and was lost in the graphite (Roman, 10 Dec 2026)
                const name = holder.userData.name as { hex: string; runs: number[][] } | null | undefined;
                const letters = name ? Viewer.trianglesOf(geom, name.runs) : null;
                if (letters && name) {
                    const l = new Mesh(letters, new MeshStandardMaterial({ color: new Color(name.hex), roughness: 0.55, metalness: 0.15, side: DoubleSide,
                        polygonOffset: true, polygonOffsetFactor: -2, polygonOffsetUnits: -2 }));
                    l.name = 'look-name'; l.userData.hex = name.hex;
                    base.add(l);
                }
            }
            holder.userData.fit = holder.matrix.clone();
            holder.userData.lid = lid;
            this.clipSync = () => {
                mesh.updateMatrixWorld(true);
                own.forEach((p, i) => world.colour[i].copy(p).applyMatrix4(mesh.matrixWorld));
                world.below.copy(keepBelow).applyMatrix4(mesh.matrixWorld);
            };
            this.clipSync();
            this.renderer.localClippingEnabled = true;
            this.lidPlane = hasBase ? world.colour[own.length - 1] : null;
        }
        mesh.material = Viewer.HIDDEN;
        this.colored = true;
        this.previewHolder = holder;
        this.overStl = true;
        if (this.printLook) this.setPrintLook(this.printLook);
        return true;
    }

    /** The plane (in the world, kept by clipSync) above which the figure stands on its base; null without a base. */
    private lidPlane: Plane | null = null;
    private printLook: PrintLook | null = null;
    /** the colours lie over the printable file itself (showColored), not over the box of a model still being made (showPreview) */
    private overStl = false;
    private printMaterial: MeshStandardMaterial | null = null;

    /** True when a generator's coloured model is on show over the printable one: only then is there a look to switch. */
    hasColours(): boolean {
        return this.colored && this.overStl && !!this.previewHolder;
    }

    /**
     * The coloured model as it will be printed (Roman, 12 Dec 2026: the page showed the photo's colours, the order a
     * statuette in one filament): the generator's colours are put away and the printable file itself is drawn, the
     * figure in `figure`, its base in `base`, the raised name in `name` (filament colours, CSS hex). Null brings the
     * photo's colours back. Kept for a model whose colours are still loading. False when no coloured model is on show.
     */
    setPrintLook(look: PrintLook | null): boolean {
        this.printLook = look;
        const mesh = this.mesh;
        const holder = this.previewHolder;
        if (!mesh || !this.colored || !this.overStl || !holder) return false;
        holder.visible = !look;
        mesh.children.forEach((c) => { if (c.name === 'look-colour') c.visible = !look; });
        if (look) {
            const m = this.printMaterial ?? (this.printMaterial = new MeshStandardMaterial({ color: 0xffffff }));
            const [roughness, metalness] = GLOSS[lookOf(look.figure, look.finish ?? null)] ?? GLOSS.solid;
            m.color.set(look.figure); m.roughness = roughness; m.metalness = metalness;
            // above the base alone: under its top the base's own colour is drawn on the very same faces
            m.clippingPlanes = this.lidPlane ? [this.lidPlane] : [];
            m.needsUpdate = true;
            mesh.material = m;
        } else {
            mesh.material = Viewer.HIDDEN;
        }
        const base = this.baseMesh;
        if (base) {
            const tone = (o: Object3D, hex: string | null | undefined, plain: number | string): void => { ((o as Mesh).material as MeshStandardMaterial).color.set(look && hex ? hex : plain); };
            tone(base, look?.base, 0x3a3d42);
            base.children.forEach((c) => {
                if (c.name === 'look-base') tone(c, look?.base, 0x3a3d42);
                if (c.name === 'look-name') tone(c, look?.name ?? look?.figure, String(c.userData.hex ?? '#d4a531'));
            });
        }
        return true;
    }
    /** The triangles of `geom` that lie flat in one of `planes` (a face the server cut there), as a geometry of their own; null when none. */
    private static facesOn(geom: BufferGeometry, planes: Plane[]): BufferGeometry | null {
        const pos = geom.getAttribute('position');
        if (!pos) return null;
        const index = geom.getIndex();
        const n = index ? index.count : pos.count;
        const out: number[] = [];
        const a = new Vector3(); const b = new Vector3(); const c = new Vector3(); const nrm = new Vector3(); const e = new Vector3();
        for (let i = 0; i + 2 < n; i += 3) {
            const ia = index ? index.getX(i) : i; const ib = index ? index.getX(i + 1) : i + 1; const ic = index ? index.getX(i + 2) : i + 2;
            a.fromBufferAttribute(pos, ia); b.fromBufferAttribute(pos, ib); c.fromBufferAttribute(pos, ic);
            for (const p of planes) {
                if (Math.abs(p.distanceToPoint(a)) > 0.08 || Math.abs(p.distanceToPoint(b)) > 0.08 || Math.abs(p.distanceToPoint(c)) > 0.08) continue;
                // the cut face looks out of the part that is kept, away from the plane's normal
                nrm.subVectors(c, b).cross(e.subVectors(a, b)).normalize();
                if (nrm.dot(p.normal) > -0.98) continue;
                out.push(a.x, a.y, a.z, b.x, b.y, b.z, c.x, c.y, c.z);
                break;
            }
        }
        if (!out.length) return null;
        const g = new BufferGeometry();
        g.setAttribute('position', new Float32BufferAttribute(out, 3));
        g.computeVertexNormals();
        return g;
    }

    /**
     * Colours the cut faces `flats` (the STL's millimetres) point by point after the coloured model's surface beside them:
     * the shells' vertices within a few millimetres of a plane, their texture read at their UV, the nearest one wins.
     * False when nothing could be read (no texture, a texture of another origin): the caller then uses one colour.
     */
    private static paintCut(flats: BufferGeometry, shells: Mesh[], root: Object3D, planes: Plane[]): boolean {
        try {
            const CELL = 3;
            const key = (x: number, y: number, z: number): string => `${Math.floor(x / CELL)},${Math.floor(y / CELL)},${Math.floor(z / CELL)}`;
            const grid = new Map<string, number[]>();
            const pts: number[] = [];   // x, y, z, r, g, b
            root.updateMatrixWorld(true);
            const toRoot = new Matrix4().copy(root.matrixWorld).invert();
            const v = new Vector3();
            for (const m of shells) {
                const mat = (Array.isArray(m.material) ? m.material[0] : m.material) as MeshStandardMaterial;
                const img = mat.map?.image as (CanvasImageSource & { width: number; height: number }) | undefined;
                const pos = m.geometry.getAttribute('position');
                const uv = m.geometry.getAttribute('uv');
                if (!img || !pos || !uv || !(img.width > 0)) continue;
                const W = Math.min(1024, img.width); const H = Math.min(1024, img.height);
                const c = document.createElement('canvas');
                c.width = W; c.height = H;
                const g = c.getContext('2d', { willReadFrequently: true });
                if (!g) continue;
                g.drawImage(img, 0, 0, W, H);
                const data = g.getImageData(0, 0, W, H).data;   // throws on a texture of another origin
                const to = new Matrix4().multiplyMatrices(toRoot, m.matrixWorld);
                const flipY = !!mat.map?.flipY;
                for (let i = 0; i < pos.count; i++) {
                    v.fromBufferAttribute(pos, i).applyMatrix4(to);
                    let near = false;
                    for (const p of planes) { const d = p.distanceToPoint(v); if (d >= -0.5 && d < 2.5) { near = true; break; } }
                    if (!near) continue;
                    const u = uv.getX(i) - Math.floor(uv.getX(i)); let t = uv.getY(i) - Math.floor(uv.getY(i));
                    if (flipY) t = 1 - t;
                    const px = Math.min(W - 1, Math.floor(u * W)); const py = Math.min(H - 1, Math.floor(t * H));
                    const o = (py * W + px) * 4;
                    const at = pts.length / 6;
                    pts.push(v.x, v.y, v.z, data[o] / 255, data[o + 1] / 255, data[o + 2] / 255);
                    const k = key(v.x, v.y, v.z);
                    const cell = grid.get(k);
                    if (cell) cell.push(at); else grid.set(k, [at]);
                }
            }
            if (!pts.length) return false;
            const fpos = flats.getAttribute('position');
            const colors = new Float32Array(fpos.count * 3);
            const col = new Color();
            for (let i = 0; i < fpos.count; i++) {
                v.fromBufferAttribute(fpos, i);
                const cx = Math.floor(v.x / CELL); const cy = Math.floor(v.y / CELL); const cz = Math.floor(v.z / CELL);
                let best = -1; let bestD = Infinity;
                for (let r = 1; r <= 4 && best < 0; r++) {
                    for (let dx = -r; dx <= r; dx++) for (let dy = -r; dy <= r; dy++) for (let dz = -r; dz <= r; dz++) {
                        for (const j of grid.get(`${cx + dx},${cy + dy},${cz + dz}`) ?? []) {
                            const d = (pts[j * 6] - v.x) ** 2 + (pts[j * 6 + 1] - v.y) ** 2 + (pts[j * 6 + 2] - v.z) ** 2;
                            if (d < bestD) { bestD = d; best = j; }
                        }
                    }
                }
                if (best < 0) { colors.set([0.3, 0.3, 0.3], i * 3); continue; }
                col.setRGB(pts[best * 6 + 3], pts[best * 6 + 4], pts[best * 6 + 5], SRGBColorSpace).multiplyScalar(0.85);
                colors.set([col.r, col.g, col.b], i * 3);
            }
            flats.setAttribute('color', new Float32BufferAttribute(colors, 3));
            return true;
        } catch {
            return false;
        }
    }

    /**
     * Hides the triangles of the coloured model that lie far from the printable file (`geom`, in `root`'s millimetres): bits
     * the generator left loose that the server cleaned away. A thickened leg or a cut keeps its colours (a few millimetres
     * are allowed); when much would go the fit is not trusted and nothing is hidden.
     */
    private static hideStrays(holder: Object3D, geom: BufferGeometry, root: Object3D): Set<string> | null {
        const shown = new Set<string>();   // the cells the colours still cover, for uncovered()
        try {
            const CELL = 4;
            const pos = geom.getAttribute('position');
            if (!pos) return null;
            const cells = new Set<string>();
            for (let i = 0; i < pos.count; i++) cells.add(`${Math.floor(pos.getX(i) / CELL)},${Math.floor(pos.getY(i) / CELL)},${Math.floor(pos.getZ(i) / CELL)}`);
            const near = (x: number, y: number, z: number): boolean => {
                const cx = Math.floor(x / CELL); const cy = Math.floor(y / CELL); const cz = Math.floor(z / CELL);
                for (let dx = -1; dx <= 1; dx++) for (let dy = -1; dy <= 1; dy++) for (let dz = -1; dz <= 1; dz++) if (cells.has(`${cx + dx},${cy + dy},${cz + dz}`)) return true;
                return false;
            };
            root.updateMatrixWorld(true);
            const toRoot = new Matrix4().copy(root.matrixWorld).invert();
            const v = new Vector3();
            const shells: Mesh[] = [];
            holder.traverse((o) => { if ((o as Mesh).isMesh) shells.push(o as Mesh); });
            for (const m of shells) {
                const g = m.geometry;
                const p = g.getAttribute('position');
                if (!p || g.groups.length > 1) continue;   // ranges of materials would not survive a new index
                const to = new Matrix4().multiplyMatrices(toRoot, m.matrixWorld);
                const ok = new Uint8Array(p.count);
                let far = 0;
                for (let i = 0; i < p.count; i++) {
                    v.fromBufferAttribute(p, i).applyMatrix4(to);
                    ok[i] = near(v.x, v.y, v.z) ? 1 : 0;
                    if (!ok[i]) far++;
                }
                // more than a tenth away: the fit is off, better all of it than a model with holes
                const hide = far > 0 && far <= 0.1 * p.count;
                for (let i = 0; i < p.count; i++) {
                    if (hide && !ok[i]) continue;
                    v.fromBufferAttribute(p, i).applyMatrix4(to);
                    shown.add(`${Math.floor(v.x / CELL)},${Math.floor(v.y / CELL)},${Math.floor(v.z / CELL)}`);
                }
                if (!hide) continue;
                const index = g.getIndex();
                const n = index ? index.count : p.count;
                const kept: number[] = [];
                for (let i = 0; i + 2 < n; i += 3) {
                    const a = index ? index.getX(i) : i; const b = index ? index.getX(i + 1) : i + 1; const c = index ? index.getX(i + 2) : i + 2;
                    if (ok[a] || ok[b] || ok[c]) kept.push(a, b, c);
                }
                g.setIndex(kept);
            }
            return shown.size ? shown : null;
        } catch {
            return null;   // the colours as they came
        }
    }

    /** The triangles of the printable file above `lid` that no colour covers (all three corners away from `covered`), or null. */
    /** Is the point inside one of the steps of a pet base ([x0, y0, x1, y1, top], mm), with a little room? */
    /**
     * The triangles of runs [from, to) of a geometry as one geometry of their own (the raised name of a generated model). The
     * runs count the triangles of the STL as it was sent; welding keeps their order. Null when a run lies outside the
     * geometry (another file, a light copy): then nothing is drawn rather than the wrong triangles.
     */
    private static trianglesOf(geom: BufferGeometry, runs: number[][]): BufferGeometry | null {
        const pos = geom.attributes.position;
        const index = geom.index;
        const count = index ? index.count / 3 : pos.count / 3;
        let total = 0;
        for (const [from, to] of runs) {
            if (!(from >= 0 && to > from && to <= count)) return null;
            total += to - from;
        }
        if (total === 0) return null;
        const out = new Float32Array(total * 9);
        let o = 0;
        for (const [from, to] of runs) {
            for (let t = from; t < to; t++) {
                for (let c = 0; c < 3; c++) {
                    const k = index ? index.getX(t * 3 + c) : t * 3 + c;
                    out[o++] = pos.getX(k); out[o++] = pos.getY(k); out[o++] = pos.getZ(k);
                }
            }
        }
        const g = new BufferGeometry();
        g.setAttribute('position', new Float32BufferAttribute(out, 3));
        g.computeVertexNormals();
        return g;
    }

    private static inRiser(risers: number[][], x: number, y: number, z: number): boolean {
        return risers.some(([x0, y0, x1, y1, top]) => x >= x0 - 0.3 && x <= x1 + 0.3 && y >= y0 - 0.3 && y <= y1 + 0.3 && z <= top + 0.05);
    }

    /** The triangles of the steps above the lid (under it the base is drawn whole), as a geometry of their own; null when none. */
    private static riserFaces(geom: BufferGeometry, risers: number[][], lid: number): BufferGeometry | null {
        const pos = geom.getAttribute('position');
        if (!pos) return null;
        const index = geom.getIndex();
        const n = index ? index.count : pos.count;
        const out: number[] = [];
        for (let i = 0; i + 2 < n; i += 3) {
            const t = [index ? index.getX(i) : i, index ? index.getX(i + 1) : i + 1, index ? index.getX(i + 2) : i + 2];
            if (t.every((k) => pos.getZ(k) <= lid) || !t.every((k) => Viewer.inRiser(risers, pos.getX(k), pos.getY(k), pos.getZ(k)))) continue;
            for (const k of t) out.push(pos.getX(k), pos.getY(k), pos.getZ(k));
        }
        if (!out.length) return null;
        const g = new BufferGeometry();
        g.setAttribute('position', new Float32BufferAttribute(out, 3));
        g.computeVertexNormals();
        return g;
    }

    private static uncovered(geom: BufferGeometry, covered: Set<string>, lid: number, risers: number[][] = []): BufferGeometry | null {
        const CELL = 4;
        const pos = geom.getAttribute('position');
        if (!pos) return null;
        const index = geom.getIndex();
        const n = index ? index.count : pos.count;
        const near = (i: number): boolean => {
            const cx = Math.floor(pos.getX(i) / CELL); const cy = Math.floor(pos.getY(i) / CELL); const cz = Math.floor(pos.getZ(i) / CELL);
            for (let dx = -1; dx <= 1; dx++) for (let dy = -1; dy <= 1; dy++) for (let dz = -1; dz <= 1; dz++) if (covered.has(`${cx + dx},${cy + dy},${cz + dz}`)) return true;
            return false;
        };
        const out: number[] = [];
        for (let i = 0; i + 2 < n; i += 3) {
            const t = [index ? index.getX(i) : i, index ? index.getX(i + 1) : i + 1, index ? index.getX(i + 2) : i + 2];
            if (t.some((k) => pos.getZ(k) <= lid) || t.some((k) => near(k))) continue;
            if (risers.length && t.every((k) => Viewer.inRiser(risers, pos.getX(k), pos.getY(k), pos.getZ(k)))) continue;
            for (const k of t) out.push(pos.getX(k), pos.getY(k), pos.getZ(k));
        }
        // a few stray triangles are noise; a whole part is what is missing
        if (out.length < 9 * 30 || out.length > 9 * 0.2 * (n / 3)) return null;
        const g = new BufferGeometry();
        g.setAttribute('position', new Float32BufferAttribute(out, 3));
        g.computeVertexNormals();
        return g;
    }

    /** The colour a cut face of the coloured model is drawn in: the average of its texture a shade darker, else its own colour. */
    private static capColor(material: Material): Color {
        const fallback = new Color(0x8a8f96);
        try {
            const m = material as MeshStandardMaterial;
            const img = m.map?.image as CanvasImageSource | undefined;
            if (img) {
                const c = document.createElement('canvas');
                c.width = c.height = 1;
                const g = c.getContext('2d');
                if (g) {
                    g.drawImage(img, 0, 0, 1, 1);
                    const [r, gr, b] = g.getImageData(0, 0, 1, 1).data;
                    return new Color().setRGB(r / 255, gr / 255, b / 255).convertSRGBToLinear().multiplyScalar(0.8);
                }
            }
            return m.color ? m.color.clone().multiplyScalar(0.8) : fallback;
        } catch {
            return fallback;   // a texture another origin lent (tainted canvas): the cut is grey
        }
    }

    /** Keeps the world-space clipping planes of the coloured model on the model's own base height while the mesh is turned or leaned. */
    private clipSync: (() => void) | null = null;
    private baseMesh: Mesh | null = null;

    /**
     * The model turned over, like a medal in the hand: about the axis that runs up its face, so what was on its right is
     * on its left and its back is up, lying on the grid. Everything given in the millimetres of the file (pieces, the
     * frame, the marker) keeps meaning the same place of the model. The camera stays where it is.
     */
    setTurned(on: boolean): void {
        if (this.turned === on) return;
        this.turned = on;
        const mesh = this.mesh;
        if (!mesh) return;
        mesh.rotation.set(-Math.PI / 2, on ? Math.PI : 0, 0);
        mesh.position.set(0, 0, 0);
        mesh.updateMatrixWorld(true);
        if (this.grid) this.scene.remove(this.grid);
        const was = this.hold; this.hold = true;
        this.fit();
        this.hold = was;
        if (this.bed) this.drawBed();
        this.placeHandles();
    }

    /** Preview of the lean of a bust (degrees, + towards the front) before the server cuts it again; the file itself is not changed. */
    setTilt(deg: number): void {
        if (this.tilt === deg) return;
        this.tilt = deg;
        const mesh = this.mesh;
        if (!mesh) return;
        // the coloured bust on its graphite base: only the figure leans, about the top of the base, and is cut flat there as
        // the server will cut it; the base stays level (the whole model leaning, base and all, misled: Roman, 24 Nov 2026)
        const holder = this.previewHolder;
        if (this.colored && this.baseMesh && holder?.userData.fit) {
            const geom = mesh.geometry;
            if (!geom.boundingBox) geom.computeBoundingBox();
            const c = geom.boundingBox!.getCenter(new Vector3());
            const pivot = new Vector3(c.x, c.y, Number(holder.userData.lid) || 0);
            const lean = new Matrix4().makeTranslation(pivot.x, pivot.y, pivot.z)
                .multiply(new Matrix4().makeRotationX((deg * Math.PI) / 180))
                .multiply(new Matrix4().makeTranslation(-pivot.x, -pivot.y, -pivot.z));
            holder.matrix.copy(lean.multiply(holder.userData.fit as Matrix4));
            holder.matrixWorldNeedsUpdate = true;
            return;
        }
        // a lean of the head to the front (-Y of the file) is a turn about the file's X axis, which stays X after the model is stood up
        mesh.rotation.set(-Math.PI / 2 + (deg * Math.PI) / 180, this.turned ? Math.PI : 0, 0);
        mesh.position.set(0, 0, 0);
        mesh.updateMatrixWorld(true);
        if (this.grid) this.scene.remove(this.grid);
        const was = this.hold; this.hold = true;
        this.fit();
        this.hold = was;
        if (this.bed) this.drawBed();
        this.placeHandles();
    }

    /**
     * A look straight at one place of the model from above, close enough for `size` millimetres of it to fill the view:
     * the face of a medal that lies small beside its chain, when something on it is to be dragged. `at` is in the
     * millimetres of the file. "Fit" frames the whole model again.
     */
    focus(at: [number, number, number], size: number, ms = 300): void {
        if (!this.mesh) return;
        this.mesh.updateMatrixWorld(true);
        const target = this.mesh.localToWorld(new Vector3(...at));
        const half = (this.camera.fov * Math.PI) / 360;
        const dist = ((size * this.mesh.scale.x) / 2 / Math.tan(half) / Math.min(1, this.camera.aspect || 1)) * 1.1;
        this.controls.target.copy(target);
        this.anim = { from: this.camera.position.clone(), to: new Vector3(0, 1, 0.0005).normalize().multiplyScalar(dist).add(target), t0: performance.now(), ms: Math.max(1, ms) };
    }

    /**
     * The floors of what is sunk into a flat face (a text engraved two layers deep), drawn a shade darker: lit from
     * above, a floor and the face round it are the same colour, and a shallow engraving could not be read in the preview.
     * `box` is where the engraving lies and `z` the height of its floor, in the millimetres of the file. Holds until the
     * next model.
     */
    setSunk(floors: { box: [number, number, number, number]; z: number }[]): void {
        const pos = this.mesh?.geometry.getAttribute('position');
        this.sunk = null;
        if (pos && floors.length && !this.mesh!.geometry.index && this.spread === 0) {
            const flags = new Uint8Array(pos.count / 3); let any = false;
            for (let t = 0; t < flags.length; t++) {
                const z = [pos.getZ(t * 3), pos.getZ(t * 3 + 1), pos.getZ(t * 3 + 2)];
                const x = (pos.getX(t * 3) + pos.getX(t * 3 + 1) + pos.getX(t * 3 + 2)) / 3; const y = (pos.getY(t * 3) + pos.getY(t * 3 + 1) + pos.getY(t * 3 + 2)) / 3;
                if (floors.some((f) => z.every((v) => Math.abs(v - f.z) < 0.03) && x >= f.box[0] && x <= f.box[2] && y >= f.box[1] && y <= f.box[3])) { flags[t] = 1; any = true; }
            }
            if (any) this.sunk = flags;
        }
        this.repaint();
    }

    /** Whether the model is shown with its back up. */
    isTurned(): boolean { return this.turned; }

    /** A picture of the model as it is framed now (drawn in this very call, so no kept drawing buffer is needed). */
    async snapshot(type = 'image/webp', quality = 0.85): Promise<Blob | null> {
        this.resize();
        this.controls.update();
        this.renderer.render(this.scene, this.camera);
        const data = this.canvas.toDataURL(type, quality);
        return data.startsWith('data:image/') ? (await fetch(data)).blob() : null;
    }

    /**
     * A still of the coloured model (showColored) for the print's video, `width` x `height` exactly: framed from the front
     * three-quarter view on the plain light ground of the server's model pictures, the bed, grid and handles left out. Drawn
     * by a renderer of its own, so the visitor's view does not move. Null when the colours are not on `geom` (another model
     * came meanwhile) or drawing failed.
     */
    async still(width: number, height: number, geom: BufferGeometry | null = null, background = 0xf4f3f0): Promise<Blob | null> {
        const mesh = this.mesh;
        if (!mesh || !this.colored || (geom && mesh.geometry !== geom)) return null;
        const canvas = document.createElement('canvas');
        canvas.width = width; canvas.height = height;
        let r: WebGLRenderer | null = null;
        const hidden: Object3D[] = [];
        const ground = this.scene.background;
        try {
            r = new WebGLRenderer({ canvas, antialias: true, alpha: false, preserveDrawingBuffer: true });
            r.setPixelRatio(1);
            r.setSize(width, height, false);
            r.outputColorSpace = this.renderer.outputColorSpace;
            r.toneMapping = this.renderer.toneMapping;
            r.localClippingEnabled = this.renderer.localClippingEnabled;
            mesh.updateMatrixWorld(true);
            // the printable STL frames it (unseen, under the colours): the generator's whole body would frame a bust too small
            mesh.geometry.computeBoundingBox();
            const box = mesh.geometry.boundingBox?.clone().applyMatrix4(mesh.matrixWorld);
            if (!box || box.isEmpty()) { r.dispose(); return null; }
            const corners: Vector3[] = [];
            for (const x of [box.min.x, box.max.x]) for (const y of [box.min.y, box.max.y]) for (const z of [box.min.z, box.max.z]) corners.push(new Vector3(x, y, z));
            const cam = new PerspectiveCamera(30, width / height, 0.1, 100000);
            const dir = (this.frontal ? new Vector3(0.38, 0.22, 0.9) : new Vector3(0.62, 0.45, 0.7)).normalize();
            const target = box.getCenter(new Vector3());
            let dist = (0.5 * box.getSize(new Vector3()).length() || 1) * 4;
            // a few passes: centre the box in the picture, then bring the camera to where it fills 84 % of the width or 70 % of the height
            for (let i = 0; i < 5; i++) {
                cam.position.copy(target).addScaledVector(dir, dist);
                cam.lookAt(target);
                cam.updateMatrixWorld(true);
                let x0 = Infinity; let x1 = -Infinity; let y0 = Infinity; let y1 = -Infinity;
                for (const c of corners) {
                    const p = c.clone().project(cam);
                    x0 = Math.min(x0, p.x); x1 = Math.max(x1, p.x); y0 = Math.min(y0, p.y); y1 = Math.max(y1, p.y);
                }
                const halfH = Math.tan((cam.fov * Math.PI) / 360) * dist;
                const right = new Vector3().setFromMatrixColumn(cam.matrixWorld, 0);
                const up = new Vector3().setFromMatrixColumn(cam.matrixWorld, 1);
                target.addScaledVector(right, ((x0 + x1) / 2) * halfH * cam.aspect).addScaledVector(up, ((y0 + y1) / 2) * halfH);
                dist *= Math.max((x1 - x0) / 2 / 0.84, (y1 - y0) / 2 / 0.7) || 1;
            }
            cam.position.copy(target).addScaledVector(dir, dist);
            cam.lookAt(target);
            cam.updateMatrixWorld(true);
            for (const o of this.scene.children) {
                if (o !== mesh && !(o as { isLight?: boolean }).isLight && o.visible) { o.visible = false; hidden.push(o); }
            }
            this.scene.background = new Color(background);
            this.clipSync?.();
            r.render(this.scene, cam);
        } catch {
            r?.dispose();
            return null;
        } finally {
            // back before the next frame of the visitor's view
            this.scene.background = ground;
            hidden.forEach((o) => { o.visible = true; });
        }
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
        r.dispose();
        r.forceContextLoss();
        return blob;
    }

    setScale(scale: number): void {
        if (!this.mesh) return;
        this.mesh.scale.setScalar(scale);
    }

    /**
     * The plain model in a filament colour (CSS hex); null goes back to the default blue. `finish` is the spool's
     * (silk, matte…); left out, a colour of the farm's catalogue is known by its hex and any other one is a plain filament.
     */
    setColor(hex: string | null, finish: string | null = null): void {
        this.material.color.set(hex && /^#?[0-9a-f]{6}$/i.test(hex) ? (hex.startsWith('#') ? hex : `#${hex}`) : MODEL_COLOR);
        this.plainLook = lookOf(hex, finish);
        const [roughness, metalness] = GLOSS[this.plainLook];
        this.material.roughness = roughness;
        this.material.metalness = metalness;
    }

    /** The material of parts painted in their filament colours, for one finish. */
    private paintOf(look: string): MeshStandardMaterial {
        let m = this.paints.get(look);
        if (!m) {
            const [roughness, metalness] = GLOSS[look] ?? GLOSS.solid;
            m = new MeshStandardMaterial({ color: 0xffffff, roughness, metalness, flatShading: false, vertexColors: true });
            this.dim(m);
            this.paints.set(look, m);
        }
        return m;
    }

    /** See-through or solid, as the x-ray switch says. */
    private dim(m: Material): void {
        m.transparent = this.xray; m.opacity = this.xray ? 0.35 : 1; m.depthWrite = !this.xray; m.needsUpdate = true;
    }

    /**
     * Support structures from the slicer (App\Engines\Gcode\SupportLines): float32 header of 8 (version, count,
     * model footprint min x, min y, max x, max y) then count × two points, in printer coordinates. They are hung under
     * the mesh and shifted so the footprint of the sliced part lands on the STL. null removes them.
     */
    setSupports(buffer: ArrayBuffer | null, visible = true): void {
        if (this.supports) {
            this.supports.parent?.remove(this.supports);
            this.supports.geometry.dispose();
            this.supports = null;
        }
        if (!buffer || !this.mesh || buffer.byteLength < 32) return;
        const head = new Float32Array(buffer, 0, 8);
        const n = Math.min(head[1], Math.floor((buffer.byteLength - 32) / 24));
        if (head[0] !== 1 || n < 1) return;
        const pts = new Float32Array(buffer, 32, n * 6);
        this.mesh.geometry.computeBoundingBox();
        const b = this.mesh.geometry.boundingBox!;
        const dx = (b.min.x + b.max.x) / 2 - (head[2] + head[4]) / 2;
        const dy = (b.min.y + b.max.y) / 2 - (head[3] + head[5]) / 2;
        const geom = new BufferGeometry();
        geom.setAttribute('position', new Float32BufferAttribute(pts, 3));
        this.supports = new LineSegments(geom, new LineBasicMaterial({ color: 0x64748b, transparent: true, opacity: 0.55 }));
        this.supports.position.set(dx, dy, b.min.z);
        this.supports.visible = visible;
        this.mesh.add(this.supports);
    }

    /** Paints the shown model triangle by triangle, or (null) gives it its plain colour back; the view stays as it is. */
    paint(faces: FacePaint | null): boolean {
        if (this.colored) return false;
        if (!this.mesh) return false;
        const painted = !!faces && paintByFaces(this.mesh.geometry, faces);
        // a plate was drawn in facets until now; in a filament's colours it is shaded like everything else
        if (this.mesh.material !== this.sculptureMaterial && this.mesh.material !== this.facetMaterial) creaseNormals(this.mesh.geometry, CREASE_DEGREES);
        this.mesh.geometry.clearGroups();
        // the layers of one print in several filaments: the finish of the colour the model had as a whole
        this.mesh.material = painted ? this.paintOf(this.look = this.plainLook) : this.material;
        return painted;
    }

    showSupports(on: boolean): void {
        if (this.supports) this.supports.visible = on;
    }


    private fit(): void {
        if (!this.mesh) return;
        const box = new Box3().setFromObject(this.mesh);
        const size = box.getSize(new Vector3());
        const center = box.getCenter(new Vector3());
        this.mesh.position.sub(center);
        this.mesh.position.y += size.y / 2; // stand on the grid
        const radius = Math.max(size.x, size.y, size.z) || 1;
        this.grid = new GridHelper(radius * 2.5, 10, 0xcbd5e1, 0xe2e8f0);
        this.grid.visible = !this.bed;
        this.scene.add(this.grid);
        // frame the bounding sphere: whatever the proportions, the model fills the view without being cut off
        const sphere = 0.5 * Math.hypot(size.x, size.y, size.z) || 1;
        const half = (this.camera.fov * Math.PI) / 360;
        const dist = (sphere / Math.sin(half)) * 1.08 / Math.min(1, this.camera.aspect || 1);
        // flat things (signs, plates, reliefs) are looked at from above, tall things from the side
        const flat = size.y / radius < 0.2;
        const standingPlate = !flat && size.z / radius < 0.2; // lithophane standing on its edge: look at its face
        // a bust is looked at almost from the front, like a portrait
        const dir = flat ? new Vector3(0.14, 0.86, 0.5) : standingPlate ? new Vector3(0.25, 0.18, 0.95) : this.frontal ? new Vector3(0.38, 0.22, 0.9) : new Vector3(0.62, 0.45, 0.7);
        // the tool page keeps the visitor's own view while numbers change (keepView); "fit" frames again
        // …unless the model has become a clearly different thing (a lid laid next to its box): then it is framed anew
        const keep = this.hold && this.framed && Math.abs(sphere - this.framedSize) / (this.framedSize || 1) < 0.2;
        if (!keep) this.framedSize = sphere;
        if (!keep) this.camera.position.copy(dir.normalize().multiplyScalar(dist)).add(new Vector3(0, size.y / 2, 0));
        this.camera.near = Math.min(radius / 100, keep ? this.camera.near : Infinity);
        this.camera.far = Math.max(radius * 100, keep ? this.camera.far : 0);
        this.camera.updateProjectionMatrix();
        if (!keep) this.controls.target.set(0, size.y / 2, 0);
        this.controls.update();
        this.framed = true;
    }

    // ── "Being printed": what the visitor watches while the slicer works (the order page, the calculator) ──────

    private printing: { plane: Plane; ghost: Mesh; head: Group; ring: Mesh; t0: number; still: boolean; progress: number | null; shown: number } | null = null;

    /**
     * While on, the model is shown as if it were being printed: a pale ghost of the whole, the solid part growing from
     * the bed layer by layer under a nozzle that runs over it, again and again until it is switched off. It shows that
     * something is being worked on; it is not the progress of the slicer (nobody knows that). A visitor who asked the
     * system for less motion gets the ghost and the model half built, standing still.
     *
     * With `progress` (0 to 1, the farm's word on a running print; Roman, 29 Nov 2026) the solid part stands at that
     * height and rises to each new word, and nothing runs about: a real print takes hours and grows a little at a time,
     * so whoever looks sees how far it stands, not a nozzle racing over it (Roman, 29 Nov 2026).
     */
    setPrinting(on: boolean, progress: number | null = null): void {
        if (on && this.printing) { this.printing.progress = progress; return; }
        if (on === (this.printing !== null)) return;
        if (!on) {
            const p = this.printing!;
            this.printing = null;
            [this.material, this.sculptureMaterial, this.facetMaterial, this.plateMaterial, ...this.paints.values(), this.mesh?.material as Material | undefined]
                .forEach((m) => { if (m && m.clippingPlanes) { m.clippingPlanes = null; m.needsUpdate = true; } });
            this.printSides.forEach((side, m) => { m.side = side; m.needsUpdate = true; });
            this.printSides.clear();
            this.scene.remove(p.ghost, p.head, p.ring);
            (p.ghost.material as Material).dispose();
            p.head.traverse((o) => { const m = o as Mesh; if (m.geometry) { m.geometry.dispose(); (m.material as Material).dispose(); } });
            p.ring.geometry.dispose(); (p.ring.material as Material).dispose();
            return;
        }
        this.renderer.localClippingEnabled = true;
        const ghost = new Mesh(new BufferGeometry(), new MeshBasicMaterial({ color: 0x64748b, transparent: true, opacity: 0.13, depthWrite: false }));
        ghost.renderOrder = 2;
        // the nozzle: a cone on its tip under a short block, in the ink of the page, with a hot orange tip
        const head = new Group();
        const cone = new Mesh(new ConeGeometry(1, 1.6, 20), new MeshStandardMaterial({ color: 0x1e293b, roughness: 0.5, metalness: 0.4 }));
        cone.rotation.x = Math.PI; cone.position.y = 0.8;
        const block = new Mesh(new CylinderGeometry(1.25, 1.25, 1.1, 20), new MeshStandardMaterial({ color: 0x334155, roughness: 0.5, metalness: 0.4 }));
        block.position.y = 2.15;
        const tip = new Mesh(new SphereGeometry(0.28, 12, 8), new MeshBasicMaterial({ color: 0xf97316 }));
        head.add(cone, block, tip);
        // the layer being laid: a thin orange ring round the nozzle's tip, lying in the layer
        const ring = new Mesh(new RingGeometry(0.7, 1, 32), new MeshBasicMaterial({ color: 0xf97316, transparent: true, opacity: 0.55, side: DoubleSide, depthWrite: false }));
        ring.rotation.x = -Math.PI / 2; ring.renderOrder = 3;
        this.scene.add(ghost, head, ring);
        const still = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.printing = { plane: new Plane(new Vector3(0, -1, 0), 0), ghost, head, ring, t0: performance.now(), still, progress, shown: 0 };
    }

    private printSides = new Map<Material, Material['side']>();

    /** One frame of the print: how high the solid part stands and where the nozzle is. */
    private printTick(): void {
        const p = this.printing;
        const mesh = this.mesh;
        if (!p) return;
        p.ghost.visible = !!mesh;
        p.head.visible = p.ring.visible = !!mesh && p.progress === null;      // a real print shows no nozzle
        if (!mesh) return;
        // the ghost is the model itself, wherever it stands now (a new model, a turn, another scale)
        if (p.ghost.geometry !== mesh.geometry) p.ghost.geometry = mesh.geometry;
        p.ghost.position.copy(mesh.position); p.ghost.rotation.copy(mesh.rotation); p.ghost.scale.copy(mesh.scale);
        const m = mesh.material as Material;
        if (!m.clippingPlanes || m.clippingPlanes[0] !== p.plane) {
            if (!this.printSides.has(m)) this.printSides.set(m, m.side);
            m.clippingPlanes = [p.plane]; m.side = DoubleSide; m.needsUpdate = true;      // the cut shows the inside of the shell, not a hole
        }
        const box = new Box3().setFromObject(mesh);
        const size = box.getSize(new Vector3());
        const center = box.getCenter(new Vector3());
        let k: number; let eased: number;
        if (p.progress !== null) {
            // a real print: the solid part climbs to the height the farm reports, smoothly, and waits there for the next word
            p.shown = p.still ? p.progress : p.shown + (p.progress - p.shown) * 0.04;
            k = p.shown >= p.progress - 0.001 && p.progress >= 0.999 ? 1 : p.shown;
            eased = Math.max(0, Math.min(1, k));
        } else {
            // one print takes a few seconds whatever the height, rests a moment when done, and starts again
            const build = 5200 + Math.min(2800, size.y * 20), rest = 900;
            const t = p.still ? build * 0.55 : (performance.now() - p.t0) % (build + rest);
            k = Math.min(1, t / build);
            eased = k * k * (3 - 2 * k) * 0.85 + k * 0.15;
        }
        const y = box.min.y + Math.max(size.y * eased, size.y * 0.02);
        p.plane.constant = y;
        if (p.progress !== null) return;
        // the nozzle runs a figure over the footprint, a little inside its box, and lifts off when the print is done
        const s = Math.max(size.x, size.z, size.y) || 1;
        const a = (performance.now() - p.t0) / 1000;
        const done = k >= 1;
        const hx = p.still ? 0 : Math.sin(a * 2.3) * size.x * 0.3, hz = p.still ? 0 : Math.sin(a * 3.1 + 0.7) * size.z * 0.3;
        p.head.scale.setScalar(s * 0.045);
        p.head.position.set(center.x + hx, y + (done ? s * 0.08 : 0), center.z + hz);
        p.ring.scale.setScalar(s * 0.05);
        p.ring.position.set(center.x + hx, y + s * 0.002, center.z + hz);
        p.ring.visible = !done;
    }

    private resize(): void {
        const w = this.canvas.clientWidth || 300;
        const h = this.canvas.clientHeight || 300;
        this.renderer.setSize(w, h, false);
        this.camera.aspect = w / h;
        this.camera.updateProjectionMatrix();
    }

    private loop = (): void => {
        this.tick();
        this.printTick();
        this.clipSync?.();
        this.controls.update();
        this.renderer.render(this.scene, this.camera);
        requestAnimationFrame(this.loop);
    };

    // ── Tool page: pieces, picking, colours, spread view, x-ray, fixed views, print bed, size handles ──────────

    /** Called at the end of setGeometry: what was set for the previous model does not hold for the new one. */
    private afterGeometry(): void {
        if (this.highlight) { this.highlight.geometry.dispose(); this.highlight = null; }
        this.selected = -1;
        this.pieces = [];
        this.sunk = null;
        // the colours belonged to the pieces of the model before (a copper box, then a plain upload)
        this.pieceColors.clear();
        this.pieceLooks.clear();
        this.basePos = null;
        this.baseCol = null;
        this.baseMaterial = this.mesh ? (this.mesh.material as Material) : null;
        if (this.mesh && !this.mesh.geometry.index) {
            const col = this.mesh.geometry.getAttribute('color');
            const coloured = this.mesh.material !== this.material && this.mesh.material !== this.sculptureMaterial && this.mesh.material !== this.facetMaterial;
            this.baseCol = col && coloured ? new Float32Array(col.array as Float32Array) : null;
        }
        if (this.bed) this.drawBed();
        this.placeHandles();
    }

    /**
     * The scene, the camera, the controls and the renderer, for a module that draws a mesh of its own in this viewer
     * (the colouring tool, paint.ts): it lives in the same picture, turns with the same views and is drawn by the same loop.
     */
    host(): ViewerHost {
        return { scene: this.scene, camera: this.camera, controls: this.controls, renderer: this.renderer, canvas: this.canvas };
    }

    /** While on, a new model keeps the camera where the visitor left it (numbers change, the view does not jump). */
    keepView(on: boolean): void { this.hold = on; }

    /** Frame the model again from the default side. */
    fitView(): void {
        if (!this.mesh) return;
        const was = this.hold; this.hold = false;
        if (this.grid) this.scene.remove(this.grid);
        this.fit();
        this.hold = was;
        this.placeHandles();
    }

    /**
     * Which triangles are which piece (the order of the file; from the preview's `parts`). Pieces that do not cover
     * the shown triangles exactly (the model was cut for two colours, welded for smooth shading) become one piece.
     */
    setPieces(pieces: Piece[] | null): void {
        const pos = this.mesh?.geometry.getAttribute('position');
        const count = pos && !this.mesh!.geometry.index ? pos.count / 3 : 0;
        const ok = !!pieces?.length && pieces[pieces.length - 1].tris[1] === count && pieces.every((p, i) => p.tris[0] === (i ? pieces[i - 1].tris[1] : 0));
        this.pieces = ok ? pieces! : count ? [{ name: 'body', tris: [0, count] }] : [];
        this.pieceColors.clear();
        this.pieceLooks.clear();
        this.basePos = pos && count ? new Float32Array(pos.array as Float32Array) : null;
        if (this.spread) this.setSpread(this.spread);
    }

    getPieces(): Piece[] { return this.pieces; }

    /** A click (not a drag) on the model tells which piece was hit; -1 and null for a click beside it. */
    /** A plain click on the model: the piece under it (-1 and null when there is none) and where on the model it was, in the millimetres of the file. */
    onPiecePicked(cb: (index: number, piece: Piece | null, at: [number, number, number] | null) => void): void {
        this.onPick = cb;
        this.listen();
    }

    /** Marks one piece (an orange veil over it); -1 takes the mark away. */
    select(index: number): void {
        if (this.highlight) { this.highlight.parent?.remove(this.highlight); this.highlight.geometry.dispose(); this.highlight = null; }
        this.selected = index >= 0 && index < this.pieces.length && this.pieces.length > 1 ? index : -1;
        const pos = this.mesh?.geometry.getAttribute('position');
        if (this.selected < 0 || !pos || !this.mesh) return;
        const [a, b] = this.pieces[this.selected].tris;
        const geom = new BufferGeometry();
        geom.setAttribute('position', new Float32BufferAttribute((pos.array as Float32Array).slice(a * 9, b * 9), 3));
        this.highlight = new Mesh(geom, new MeshBasicMaterial({ color: 0xc94714, transparent: true, opacity: 0.3, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -2, polygonOffsetUnits: -2 }));
        this.highlight.renderOrder = 5;
        this.mesh.add(this.highlight);
    }

    /** One piece in a filament colour (CSS hex), or null to give it back the colour the model came with; `finish` as in setColor. */
    setPieceColor(index: number, hex: string | null, finish: string | null = null): void {
        const rgb = hex ? hexRgb(hex) : null;
        if (rgb) { this.pieceColors.set(index, deep(rgb)); this.pieceLooks.set(index, lookOf(hex, finish)); } else { this.pieceColors.delete(index); this.pieceLooks.delete(index); }
        this.repaint();
    }

    /** Colours of the pieces and the red of what hangs over the bed, laid over the colours setGeometry gave the model. */
    private repaint(): void {
        if (this.colored) return;
        const mesh = this.mesh;
        const pos = mesh?.geometry.getAttribute('position');
        if (!mesh || !pos || mesh.geometry.index || !this.baseMaterial || this.baseMaterial === this.sculptureMaterial || (this.baseMaterial === this.facetMaterial && !this.pieceColors.size)) return;
        const beyond = this.bed && this.bedCheck ? this.beyondBed() : null;
        this.over = !!beyond;
        mesh.geometry.clearGroups();
        const sunk = this.sunk && this.sunk.length === pos.count / 3 ? this.sunk : null;
        if (!this.pieceColors.size && !beyond && !sunk) {
            if (this.baseCol) mesh.geometry.setAttribute('color', new Float32BufferAttribute(this.baseCol.slice(), 3)); else mesh.geometry.deleteAttribute('color');
            mesh.material = this.baseMaterial;
            return;
        }
        const plain = new Color(MODEL_COLOR);
        const col = this.baseCol ? this.baseCol.slice() : new Float32Array(pos.count * 3).map((_, i) => [plain.r, plain.g, plain.b][i % 3]);
        this.pieceColors.forEach((c, index) => {
            const piece = this.pieces[index]; if (!piece) return;
            for (let v = piece.tris[0] * 3; v < piece.tris[1] * 3; v++) { col[v * 3] = c[0]; col[v * 3 + 1] = c[1]; col[v * 3 + 2] = c[2]; }
        });
        if (sunk) for (let t = 0; t < sunk.length; t++) if (sunk[t]) for (let k = 0; k < 9; k++) col[t * 9 + k] *= 0.62;
        if (beyond) for (let t = 0; t < beyond.length; t++) if (beyond[t]) for (let k = 0; k < 3; k++) { col[(t * 3 + k) * 3] = 0.62; col[(t * 3 + k) * 3 + 1] = 0.03; col[(t * 3 + k) * 3 + 2] = 0.03; }
        mesh.geometry.setAttribute('color', new Float32BufferAttribute(col, 3));
        // a plate coloured by its height stays the plate it was (only what hangs over the bed is marked on it);
        // once its parts are given filaments of their own, it shines as they do, like everything else
        if (this.baseMaterial === this.plateMaterial && !this.pieceColors.size && !sunk) { mesh.material = this.plateMaterial; return; }
        if (!this.facetLook) creaseNormals(mesh.geometry, CREASE_DEGREES);
        const rest = this.baseCol ? this.look : this.plainLook;
        const looks = this.pieces.map((_, i) => (this.pieceColors.has(i) ? this.pieceLooks.get(i) ?? 'solid' : rest));
        const kinds = [...new Set(looks)];
        if (kinds.length < 2) { mesh.material = this.paintOf(kinds[0] ?? rest); return; }
        // filaments of several finishes side by side: each piece is drawn with the material of its own
        this.pieces.forEach((piece, i) => mesh.geometry.addGroup(piece.tris[0] * 3, (piece.tris[1] - piece.tris[0]) * 3, kinds.indexOf(looks[i])));
        mesh.material = kinds.map((k) => this.paintOf(k));
    }

    /** 0…1: the pieces move apart from the middle of the whole, so each can be seen and picked. */
    setSpread(k: number): void {
        this.spread = Math.max(0, Math.min(1, k));
        const mesh = this.mesh; const pos = mesh?.geometry.getAttribute('position');
        if (!mesh || !pos || !this.basePos || this.pieces.length < 2) return;
        const out = pos.array as Float32Array; const base = this.basePos;
        const centre = (a: number, b: number): [number, number, number, number] => {
            const lo = [Infinity, Infinity, Infinity]; const hi = [-Infinity, -Infinity, -Infinity];
            for (let i = a * 9; i < b * 9; i += 3) for (let k = 0; k < 3; k++) { if (base[i + k] < lo[k]) lo[k] = base[i + k]; if (base[i + k] > hi[k]) hi[k] = base[i + k]; }
            return [(lo[0] + hi[0]) / 2, (lo[1] + hi[1]) / 2, (lo[2] + hi[2]) / 2, Math.hypot(hi[0] - lo[0], hi[1] - lo[1], hi[2] - lo[2]) / 2];
        };
        const whole = centre(0, base.length / 9);
        this.pieces.forEach((piece, n) => {
            const c = centre(piece.tris[0], piece.tris[1]);
            let d = [c[0] - whole[0], c[1] - whole[1], c[2] - whole[2]];
            let len = Math.hypot(d[0], d[1], d[2]);
            if (len < 0.5) { d = [0, 0, n % 2 ? 1 : -1]; len = 1; }                   // pieces that share a centre (a lid on its box) part along the height
            let move = this.spread * Math.max(len * 0.7, whole[3] * 0.3);
            if (this.spreadAxis) {
                // plates of a stack: each one further along the axis than the one before it, in the order of the list
                d = [this.spreadAxis === 'x' ? 1 : 0, this.spreadAxis === 'y' ? 1 : 0, this.spreadAxis === 'z' ? 1 : 0]; len = 1;
                move = this.spread * n * Math.max(whole[3] * 0.18, 4);
            }
            const o = [d[0] / len * move, d[1] / len * move, d[2] / len * move];
            for (let i = piece.tris[0] * 9; i < piece.tris[1] * 9; i += 3) { out[i] = base[i] + o[0]; out[i + 1] = base[i + 1] + o[1]; out[i + 2] = base[i + 2] + o[2]; }
        });
        pos.needsUpdate = true;
        mesh.geometry.computeBoundingBox(); mesh.geometry.computeBoundingSphere();
        if (this.selected >= 0) this.select(this.selected);
        this.handles.forEach((h) => { h.group.visible = this.spread === 0; });
    }

    /** The spread view moves the pieces along this axis of the file, one after another (a stack of plates); null: apart from the middle. */
    setSpreadAxis(axis: 'x' | 'y' | 'z' | null): void {
        this.spreadAxis = axis;
        if (this.spread) this.setSpread(this.spread);
    }

    /**
     * Cutting planes across the model (the split tool): `at` in the millimetres of the file along `axis`, drawn as
     * orange sheets over the whole model; null takes them away. They belong to the shown model and go with it.
     */
    setPlanes(planes: { axis: 'x' | 'y' | 'z'; at: number }[] | null): void {
        if (this.planes) { this.planes.parent?.remove(this.planes); this.planes.traverse((o) => { const m = o as Mesh; m.geometry?.dispose?.(); }); this.planes = null; }
        if (!planes?.length || !this.mesh) return;
        const geom = this.mesh.geometry;
        if (!geom.boundingBox) geom.computeBoundingBox();
        const box = geom.boundingBox!;
        const size = new Vector3(); box.getSize(size);
        const mid = new Vector3(); box.getCenter(mid);
        const group = new Group();
        const fill = new MeshBasicMaterial({ color: 0xc94714, transparent: true, opacity: 0.22, side: DoubleSide, depthWrite: false });
        const edge = new LineBasicMaterial({ color: 0xc94714 });
        planes.forEach((p) => {
            const grow = 1.06;
            const w = (p.axis === 'x' ? size.z : size.x) * grow; const h = (p.axis === 'z' ? size.y : p.axis === 'y' ? size.z : size.y) * grow;
            const sheet = new Mesh(new PlaneGeometry(w, h), fill);
            const outline = new LineSegments(new EdgesGeometry(sheet.geometry), edge);
            sheet.add(outline);
            if (p.axis === 'x') { sheet.rotation.y = Math.PI / 2; sheet.position.set(p.at, mid.y, mid.z); }
            else if (p.axis === 'y') { sheet.rotation.x = Math.PI / 2; sheet.position.set(mid.x, p.at, mid.z); }
            else sheet.position.set(mid.x, mid.y, p.at);
            sheet.renderOrder = 6;
            group.add(sheet);
        });
        this.planes = group;
        this.mesh.add(group);
    }

    /** See-through walls (35 %): what is inside a hollow thing. */
    setXray(on: boolean): void {
        this.xray = on;
        [this.material, this.sculptureMaterial, this.facetMaterial, this.plateMaterial, ...this.paints.values()].forEach((m) => this.dim(m));
    }

    /** A fixed view, reached in 300 ms; the distance and what is looked at stay. */
    setView(view: ViewName, ms = 300): void {
        const dirs: Record<ViewName, [number, number, number]> = { iso: [0.62, 0.45, 0.7], top: [0, 1, 0.0005], bottom: [0, -1, 0.0005], front: [0, 0, 1], side: [1, 0, 0] };
        const target = this.controls.target;
        const dist = this.camera.position.distanceTo(target) || 100;
        const to = new Vector3(...dirs[view]).normalize().multiplyScalar(dist).add(target);
        this.anim = { from: this.camera.position.clone(), to, t0: performance.now(), ms: Math.max(1, ms) };
    }

    /**
     * The camera goes round the model to look at it from a side of the file (the front of a figure is the file's -Y), a little from
     * above; the distance and what is looked at stay. The trophy page turns the model to the side whose lettering is being typed.
     */
    lookAtSide(side: 'front' | 'back' | 'left' | 'right', ms = 500): void {
        const dirs = { front: [0, 0.22, 1], back: [0, 0.22, -1], left: [-1, 0.22, 0], right: [1, 0.22, 0] } as const;
        const target = this.controls.target;
        const dist = this.camera.position.distanceTo(target) || 100;
        const to = new Vector3(...dirs[side]).normalize().multiplyScalar(dist).add(target);
        const from = this.camera.position.clone();
        // to the opposite side the camera goes round the model, not over its top: first a quarter of the way round, then the rest
        const a = from.clone().sub(target).setY(0);
        const b = to.clone().sub(target).setY(0);
        if (a.lengthSq() > 0 && a.angleTo(b) > 2.1) {
            const turn = a.clone().cross(new Vector3(0, 1, 0)).normalize();          // the side to the camera's left
            const mid = turn.setY(0.22).normalize().multiplyScalar(dist).add(target);
            this.anim = { from, to: mid, t0: performance.now(), ms: Math.max(1, ms / 2), next: to };
            return;
        }
        this.anim = { from, to, t0: performance.now(), ms: Math.max(1, ms) };
    }

    /** The print bed under the model (mm, the margin the farm keeps free); null takes it away. What hangs over turns red. */
    setBed(bed: { x: number; y: number; margin: number } | null): void {
        this.bed = bed;
        if (this.grid) this.grid.visible = !bed;
        this.drawBed();
    }

    /**
     * Whether what hangs over the bed is painted red. A set shown assembled (bins in their tray) may be wider than the
     * bed while every piece of it fits: the page knows, and switches the red off.
     */
    checkBed(on: boolean): void {
        if (this.bedCheck === on) return;
        this.bedCheck = on;
        this.drawBed();
    }

    /** True when the shown model does not fit the usable part of the bed. */
    overBed(): boolean { return this.over; }

    private drawBed(): void {
        if (this.bedGroup) { this.scene.remove(this.bedGroup); this.bedGroup = null; }
        if (!this.bed) { this.repaint(); return; }
        this.repaint();
        const { x, y, margin } = this.bed;
        const g = new Group();
        const lines = (pts: number[], color: number, opacity = 1): LineSegments => {
            const geom = new BufferGeometry(); geom.setAttribute('position', new Float32BufferAttribute(pts, 3));
            return new LineSegments(geom, new LineBasicMaterial({ color, transparent: opacity < 1, opacity }));
        };
        const rect = (w: number, d: number): number[] => { const a = w / 2; const b = d / 2; return [-a, 0, -b, a, 0, -b, a, 0, -b, a, 0, b, a, 0, b, -a, 0, b, -a, 0, b, -a, 0, -b]; };
        const cells: number[] = [];
        for (let i = 25; i < x; i += 25) cells.push(-x / 2 + i, 0, -y / 2, -x / 2 + i, 0, y / 2);
        for (let i = 25; i < y; i += 25) cells.push(-x / 2, 0, -y / 2 + i, x / 2, 0, -y / 2 + i);
        g.add(lines(cells, 0xe2e8f0));
        g.add(lines(rect(x, y), this.over ? 0xb42318 : 0x94a3b8));
        if (margin > 0) g.add(lines(rect(x - 2 * margin, y - 2 * margin), this.over ? 0xb42318 : 0xcbd5e1, 0.9));
        this.bedGroup = g;
        this.scene.add(g);
    }

    /** One flag per triangle that reaches beyond the usable bed (the model stands centred on it); null when all fits. */
    private beyondBed(): Uint8Array | null {
        const mesh = this.mesh; const pos = mesh?.geometry.getAttribute('position');
        if (!mesh || !pos || !this.bed || mesh.geometry.index) return null;
        const s = mesh.scale.x; const hx = this.bed.x / 2 - this.bed.margin; const hy = this.bed.y / 2 - this.bed.margin;
        const flags = new Uint8Array(pos.count / 3); let any = false;
        for (let t = 0; t < flags.length; t++) {
            for (let k = 0; k < 3; k++) {
                const wx = pos.getX(t * 3 + k) * s * (this.turned ? -1 : 1) + mesh.position.x; const wz = -pos.getY(t * 3 + k) * s + mesh.position.z;
                if (Math.abs(wx) > hx + 0.01 || Math.abs(wz) > hy + 0.01) { flags[t] = 1; any = true; break; }
            }
        }
        return any ? flags : null;
    }

    /**
     * Arrows on the walls of the model for the sizes that can be dragged: x (width, right wall), y (depth, back wall),
     * z (height, top). The callback gets how far the wall was dragged along its axis in mm and may answer with the
     * text shown at the arrow ("120 mm"). The model itself is rebuilt by the page, not by the viewer.
     */
    setHandles(handles: { id: string; axis: 'x' | 'y' | 'z' }[], cb: ((id: string, mm: number, phase: 'move' | 'end') => string | void) | null): void {
        this.handles.forEach((h) => this.scene.remove(h.group));
        this.onHandle = cb;
        const ink = new MeshBasicMaterial({ color: 0x172b4d, depthTest: false, transparent: true, opacity: 0.92 });
        this.handles = handles.map((h) => {
            const group = new Group();
            const shaft = new Mesh(new CylinderGeometry(0.035, 0.035, 0.7, 10), ink); shaft.position.y = 0.35;
            const tip = new Mesh(new ConeGeometry(0.14, 0.34, 16), ink); tip.position.y = 0.86;
            const grab = new Mesh(new SphereGeometry(0.42, 8, 8), new MeshBasicMaterial({ visible: false })); grab.position.y = 0.6;
            [shaft, tip, grab].forEach((m) => { m.renderOrder = 10; m.userData.handle = h.id; group.add(m); });
            // file axes → the scene (Z of the file is up): x right, y away from the eye, z up
            const dir = h.axis === 'x' ? new Vector3(1, 0, 0) : h.axis === 'y' ? new Vector3(0, 0, -1) : new Vector3(0, 1, 0);
            group.quaternion.setFromUnitVectors(new Vector3(0, 1, 0), dir);
            this.scene.add(group);
            return { id: h.id, axis: h.axis, group, dir };
        });
        if (handles.length) this.listen();
        this.placeHandles();
    }

    /**
     * A grip that travels along a closed line lying on the model: the eyelet on the outline of a pendant. `path` is the
     * line in the millimetres of the file (x, y), its points evenly spread along its length; `z` the height it lies at;
     * `at` where the grip is now. Dragging reports the share of the line (0…1 from its first point) nearest to the pointer.
     */
    setMarker(marker: { path: [number, number][]; z: number; at: [number, number] } | null, cb: ((share: number, phase: 'move' | 'end') => string | void) | null): void {
        if (this.marker) this.scene.remove(this.marker.group);
        this.marker = null; this.onMarker = cb;
        if (!marker || !this.mesh || marker.path.length < 3) return;
        const group = new Group();
        const dot = new Mesh(new SphereGeometry(0.16, 20, 14), new MeshBasicMaterial({ color: 0xc94714, depthTest: false, transparent: true, opacity: 0.95 }));
        const halo = new Mesh(new SphereGeometry(0.24, 20, 14), new MeshBasicMaterial({ color: 0xffffff, depthTest: false, transparent: true, opacity: 0.55 }));
        const grab = new Mesh(new SphereGeometry(0.5, 8, 8), new MeshBasicMaterial({ visible: false }));
        halo.renderOrder = 10; dot.renderOrder = 11;
        group.add(halo, dot, grab);
        this.scene.add(group);
        this.marker = { group, path: marker.path, z: marker.z };
        this.moveMarker(marker.at[0], marker.at[1]);
        this.listen();
    }

    /**
     * Drawing on the model with the pointer: icing piped on a biscuit. While it is on, a press and a drag on the model
     * is a stroke (the view is seen from above and does not turn); `cb` gets its points in the millimetres of the file
     * when the pointer is lifted, a single point for a tap. `z` is the height the strokes are drawn at.
     */
    setDraw(draw: { z: number; color: string } | null, cb: ((points: [number, number][]) => void) | null): void {
        const starting = !!draw && !this.draw;
        this.draw = draw; this.onDraw = cb;
        this.controls.enableRotate = !draw;
        this.canvas.style.cursor = draw ? 'crosshair' : '';
        if (starting) { this.setView('top'); this.listen(); }
    }

    /**
     * A frame round a thing lying on the model that the visitor moves, resizes and turns with the pointer: a layer of
     * a composition. `box` is the frame in the millimetres of the file (x0, y0, x1, y1), `z` the height it is drawn at.
     * A drag inside it moves the thing, a drag by a corner resizes it about its middle, the knob above it turns it.
     * `cb` gets what has changed since the press; the model itself stays as it is until the caller builds it anew.
     * `within` may hold the drag back (a decoration stays on the face of its product): it gets the change the pointer
     * asks for and answers with the one that is allowed; the frame follows the answer.
     */
    setFrame(frame: { box: [number, number, number, number]; z: number } | null, cb: ((change: FrameChange, phase: 'move' | 'end') => string | void) | null, within: ((change: FrameChange) => FrameChange) | null = null): void {
        if (this.frame) {
            this.scene.remove(this.frame.group);
            this.frame.group.traverse((o) => { (o as Mesh).geometry?.dispose(); });
        }
        if (this.framing) { this.framing = null; this.controls.enabled = true; this.handleLabel?.classList.add('hidden'); }
        this.frame = null; this.onFrame = cb; this.frameWithin = within;
        if (!frame || !this.mesh) { this.canvas.style.cursor = this.draw ? 'crosshair' : ''; return; }
        this.mesh.updateMatrixWorld();
        const [x0, y0, x1, y1] = frame.box; const z = frame.z + 0.05;
        const mid = this.mesh.localToWorld(new Vector3((x0 + x1) / 2, (y0 + y1) / 2, z));
        const at = (x: number, y: number): Vector3 => this.mesh!.localToWorld(new Vector3(x, y, z)).sub(mid);
        const knob = y1 + Math.max(3, (y1 - y0) * 0.18);
        const group = new Group();
        group.position.copy(mid);
        const line = new Line(
            new BufferGeometry().setFromPoints([at((x0 + x1) / 2, knob), at((x0 + x1) / 2, y1), at(x1, y1), at(x1, y0), at(x0, y0), at(x0, y1), at((x0 + x1) / 2, y1)]),
            new LineBasicMaterial({ color: 0xc94714, depthTest: false, transparent: true }),
        );
        line.renderOrder = 10; line.frustumCulled = false;
        group.add(line);
        const grip = (p: Vector3, mode: 'size' | 'turn'): Mesh => {
            const dot = new Mesh(new SphereGeometry(0.13, 16, 12), new MeshBasicMaterial({ color: mode === 'turn' ? 0xc94714 : 0xffffff, depthTest: false, transparent: true }));
            const rim = new Mesh(new SphereGeometry(0.17, 16, 12), new MeshBasicMaterial({ color: mode === 'turn' ? 0xffffff : 0xc94714, depthTest: false, transparent: true }));
            // (a finger covers more than a mouse pointer points at: its grip is twice as wide)
            const grab = new Mesh(new SphereGeometry(window.matchMedia?.('(pointer: coarse)').matches ? 0.9 : 0.45, 8, 8), new MeshBasicMaterial({ visible: false }));
            rim.renderOrder = 11; dot.renderOrder = 12;
            grab.add(rim, dot);
            grab.position.copy(p); grab.userData.mode = mode;
            group.add(grab);
            return grab;
        };
        const grips = [grip(at(x0, y0), 'size'), grip(at(x1, y0), 'size'), grip(at(x1, y1), 'size'), grip(at(x0, y1), 'size'), grip(at((x0 + x1) / 2, knob), 'turn')];
        this.scene.add(group);
        this.frame = { group, grips, box: frame.box, z: frame.z };
        this.listen();
    }

    /** Whether the frame is being dragged right now (a caller that would draw it anew waits for the drag to end). */
    framingNow(): boolean { return this.framing !== null; }

    /** What of the frame lies under the pointer: a corner, the knob, its inside, or nothing. */
    private frameUnder(ray: Raycaster): { mode: 'move' | 'size' | 'turn'; at: Vector3 } | null {
        if (!this.frame || !this.onFrame) return null;
        const p = this.fileAt(ray, this.frame.z);
        if (!p) return null;
        const hit = ray.intersectObjects(this.frame.grips, false)[0];
        if (hit) return { mode: hit.object.userData.mode, at: p };
        const [x0, y0, x1, y1] = this.frame.box;
        return p.x >= x0 && p.x <= x1 && p.y >= y0 && p.y <= y1 ? { mode: 'move', at: p } : null;
    }

    /** Where the pointer's ray meets the height z of the model, in the millimetres of the file. */
    private fileAt(ray: Raycaster, z: number): Vector3 | null {
        if (!this.mesh) return null;
        this.mesh.updateMatrixWorld();
        const height = this.mesh.localToWorld(new Vector3(0, 0, z)).y;
        const k = (height - ray.ray.origin.y) / (ray.ray.direction.y || 1e-9);
        return k > 0 ? this.mesh.worldToLocal(ray.ray.origin.clone().addScaledVector(ray.ray.direction, k)) : null;
    }

    private moveMarker(x: number, y: number): void {
        if (!this.marker || !this.mesh) return;
        this.mesh.updateMatrixWorld();
        this.marker.group.position.copy(this.mesh.localToWorld(new Vector3(x, y, this.marker.z)));
    }

    /** The point of the marker's line nearest to where the pointer's ray meets the line's height: [share, x, y] in file millimetres. */
    private markerUnder(ray: Raycaster): [number, number, number] | null {
        if (!this.marker || !this.mesh) return null;
        const p = this.fileAt(ray, this.marker.z);
        if (!p) return null;
        const path = this.marker.path; const n = path.length;
        let best: [number, number, number] | null = null; let bestD = Infinity;
        for (let i = 0; i < n; i++) {
            const a = path[i]; const b = path[(i + 1) % n];
            const dx = b[0] - a[0]; const dy = b[1] - a[1];
            const t = Math.max(0, Math.min(1, ((p.x - a[0]) * dx + (p.y - a[1]) * dy) / (dx * dx + dy * dy || 1)));
            const x = a[0] + dx * t; const y = a[1] + dy * t;
            const d = (p.x - x) ** 2 + (p.y - y) ** 2;
            if (d < bestD) { bestD = d; best = [(i + t) / n, x, y]; }
        }
        return best;
    }

    private placeHandles(): void {
        if (!this.mesh || !this.handles.length) return;
        const box = new Box3().setFromObject(this.mesh);
        const mid = box.getCenter(new Vector3());
        this.handles.forEach((h) => {
            h.group.position.set(h.axis === 'x' ? box.max.x : mid.x, h.axis === 'z' ? box.max.y : mid.y, h.axis === 'y' ? box.min.z : mid.z);
            h.group.visible = this.spread === 0;
        });
    }

    /** Every frame: the running change of view, and the arrows kept the same size on the screen. */
    private tick(): void {
        if (this.anim) {
            const k = Math.min(1, (performance.now() - this.anim.t0) / this.anim.ms);
            const e = k < 0.5 ? 2 * k * k : 1 - (-2 * k + 2) ** 2 / 2;
            const target = this.controls.target;
            const dist = this.anim.to.distanceTo(target);
            // along the sphere round the target, not through the model
            this.camera.position.lerpVectors(this.anim.from, this.anim.to, e).sub(target).setLength(dist).add(target);
            // a way round to the opposite side goes in two legs (lookAtSide): the second starts where the first ends
            if (k >= 1) this.anim = this.anim.next ? { from: this.camera.position.clone(), to: this.anim.next, t0: performance.now(), ms: this.anim.ms } : null;
        }
        for (const h of this.handles) h.group.scale.setScalar(this.camera.position.distanceTo(h.group.position) * 0.055);
        if (this.marker) this.marker.group.scale.setScalar(this.camera.position.distanceTo(this.marker.group.position) * 0.055);
        if (this.frame) {
            const k = this.camera.position.distanceTo(this.frame.group.position) * 0.055 / this.frame.group.scale.x;
            for (const g of this.frame.grips) g.scale.setScalar(k);
        }
    }

    /** Pointer events of the tool page: a handle is dragged before the orbit controls see the press; a plain click picks a piece. */
    private listen(): void {
        if (this.listening) return;
        this.listening = true;
        const ray = new Raycaster();
        const at = (e: PointerEvent): Vector2 => { const r = this.canvas.getBoundingClientRect(); return new Vector2(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1); };
        let down: { x: number; y: number } | null = null;
        let drag: { id: string; x: number; y: number; px: Vector2; mm: number } | null = null;
        let grip: { share: number } | null = null;           // the marker is being dragged along its line
        let stroke: { pts: [number, number][]; line: Line } | null = null;      // a stroke is being drawn
        const endStroke = (): [number, number][] | null => {
            if (!stroke) return null;
            const pts = stroke.pts;
            this.scene.remove(stroke.line); stroke.line.geometry.dispose();
            stroke = null; this.controls.enabled = true;
            return pts;
        };
        const label = (text: string | void, e: PointerEvent): void => {
            if (!this.handleLabel) {
                this.handleLabel = document.createElement('div');
                this.handleLabel.className = 'num pointer-events-none absolute z-10 hidden rounded-md bg-ink px-2 py-1 text-xs font-semibold text-white shadow-sm';
                this.canvas.parentElement?.appendChild(this.handleLabel);
            }
            const r = this.canvas.getBoundingClientRect();
            this.handleLabel.textContent = text || '';
            this.handleLabel.classList.toggle('hidden', !text);
            this.handleLabel.style.left = `${e.clientX - r.left + 14}px`; this.handleLabel.style.top = `${e.clientY - r.top - 10}px`;
        };
        this.canvas.addEventListener('pointerdown', (e) => {
            down = { x: e.clientX, y: e.clientY };
            if (this.draw && this.onDraw && e.button === 0) {
                ray.setFromCamera(at(e), this.camera);
                const p = this.fileAt(ray, this.draw.z);
                if (!p) return;
                e.stopImmediatePropagation(); e.preventDefault();
                const line = new Line(new BufferGeometry(), new LineBasicMaterial({ color: new Color(this.draw.color), depthTest: false, transparent: true }));
                line.renderOrder = 12; line.frustumCulled = false;
                this.scene.add(line);
                stroke = { pts: [[p.x, p.y]], line };
                this.controls.enabled = false;
                this.canvas.setPointerCapture(e.pointerId);
                return;
            }
            if (this.marker && this.onMarker && this.marker.group.visible) {
                ray.setFromCamera(at(e), this.camera);
                if (ray.intersectObjects(this.marker.group.children, false).length) {
                    e.stopImmediatePropagation(); e.preventDefault();
                    grip = { share: this.markerUnder(ray)?.[0] ?? 0 };
                    this.controls.enabled = false;
                    this.canvas.setPointerCapture(e.pointerId);
                    return;
                }
            }
            if (this.frame && this.onFrame && e.button === 0) {
                ray.setFromCamera(at(e), this.camera);
                const under = this.frameUnder(ray);
                if (under) {
                    e.stopImmediatePropagation(); e.preventDefault();
                    this.framing = { mode: under.mode, from: under.at, change: { dx: 0, dy: 0, scale: 1, turn: 0 }, x: e.clientX, y: e.clientY, moved: false };
                    this.controls.enabled = false;
                    this.canvas.setPointerCapture(e.pointerId);
                    return;
                }
            }
            if (!this.handles.length || !this.onHandle) return;
            ray.setFromCamera(at(e), this.camera);
            const hit = ray.intersectObjects(this.handles.filter((h) => h.group.visible).flatMap((h) => h.group.children), false)[0];
            const h = hit && this.handles.find((x) => x.id === hit.object.userData.handle);
            if (!h) return;
            e.stopImmediatePropagation(); e.preventDefault();
            // how many pixels one millimetre along the axis is on the screen, here and now
            const r = this.canvas.getBoundingClientRect();
            const px = (p: Vector3): Vector2 => { const q = p.clone().project(this.camera); return new Vector2((q.x + 1) / 2 * r.width, (1 - q.y) / 2 * r.height); };
            const a = px(h.group.position); const b = px(h.group.position.clone().addScaledVector(h.dir, 10));
            drag = { id: h.id, x: e.clientX, y: e.clientY, px: b.sub(a).divideScalar(10), mm: 0 };
            this.controls.enabled = false;
            this.canvas.setPointerCapture(e.pointerId);
            label(this.onHandle(h.id, 0, 'move'), e);
        }, { capture: true });
        this.canvas.addEventListener('pointermove', (e) => {
            if (stroke && this.draw && this.mesh) {
                ray.setFromCamera(at(e), this.camera);
                const p = this.fileAt(ray, this.draw.z);
                const last = stroke.pts[stroke.pts.length - 1];
                if (!p || Math.hypot(p.x - last[0], p.y - last[1]) < 0.4) return;
                stroke.pts.push([p.x, p.y]);
                const z = this.draw.z + 0.05;
                const world = stroke.pts.flatMap(([x, y]) => this.mesh!.localToWorld(new Vector3(x, y, z)).toArray());
                stroke.line.geometry.setAttribute('position', new Float32BufferAttribute(world, 3));
                return;
            }
            if (grip && this.onMarker) {
                ray.setFromCamera(at(e), this.camera);
                const hit = this.markerUnder(ray);
                if (!hit) return;
                grip.share = hit[0];
                this.moveMarker(hit[1], hit[2]);
                label(this.onMarker(hit[0], 'move'), e);
                return;
            }
            if (this.framing && this.frame && this.onFrame && this.mesh) {
                const f = this.framing; const [x0, y0, x1, y1] = this.frame.box; const cx = (x0 + x1) / 2; const cy = (y0 + y1) / 2;
                if (!f.moved && Math.hypot(e.clientX - f.x, e.clientY - f.y) <= 5) return;      // a click, not a drag yet
                f.moved = true;
                ray.setFromCamera(at(e), this.camera);
                const p = this.fileAt(ray, this.frame.z);
                if (!p) return;
                const group = this.frame.group;
                const asked: FrameChange = { ...f.change };
                if (f.mode === 'move') {
                    asked.dx = p.x - f.from.x; asked.dy = p.y - f.from.y;
                } else if (f.mode === 'size') {
                    asked.scale = Math.max(0.05, Math.min(20, Math.hypot(p.x - cx, p.y - cy) / (Math.hypot(f.from.x - cx, f.from.y - cy) || 1)));
                } else {
                    const deg = (Math.atan2(p.y - cy, p.x - cx) - Math.atan2(f.from.y - cy, f.from.x - cx)) * 180 / Math.PI;
                    asked.turn = Math.round(((deg + 540) % 360) - 180);
                }
                f.change = this.frameWithin ? this.frameWithin(asked) : asked;
                if (f.mode === 'move') group.position.copy(this.mesh.localToWorld(new Vector3(cx + f.change.dx, cy + f.change.dy, this.frame.z + 0.05)));
                else if (f.mode === 'size') group.scale.setScalar(f.change.scale);
                else group.rotation.y = (this.turned ? -1 : 1) * f.change.turn * Math.PI / 180;
                label(this.onFrame({ ...f.change }, 'move'), e);
                return;
            }
            if (this.frame && this.onFrame && !drag && !grip && !stroke && e.buttons === 0) {
                ray.setFromCamera(at(e), this.camera);
                const mode = this.frameUnder(ray)?.mode;
                this.canvas.style.cursor = mode === 'move' ? 'move' : mode === 'size' ? 'nwse-resize' : mode === 'turn' ? 'grab' : '';
            }
            if (!drag || !this.onHandle) return;
            const len = drag.px.lengthSq() || 1;
            drag.mm = ((e.clientX - drag.x) * drag.px.x + (e.clientY - drag.y) * drag.px.y) / len;
            label(this.onHandle(drag.id, drag.mm, 'move'), e);
        });
        const up = (e: PointerEvent): void => {
            const drawn = endStroke();
            if (drawn) { down = null; this.onDraw?.(drawn); return; }
            if (grip) {
                this.onMarker?.(grip.share, 'end');
                grip = null; this.controls.enabled = true;
                this.handleLabel?.classList.add('hidden');
                down = null;
                return;
            }
            if (drag) {
                this.onHandle?.(drag.id, drag.mm, 'end');
                drag = null; this.controls.enabled = true;
                this.handleLabel?.classList.add('hidden');
                down = null;
                return;
            }
            if (this.framing) {
                const f = this.framing;
                this.framing = null; this.controls.enabled = true;
                this.handleLabel?.classList.add('hidden');
                if (f.moved) { down = null; this.onFrame?.({ ...f.change }, 'end'); return; }
                // a press without a drag is a click on the piece under the pointer, as anywhere else
            }
            if (!down || !this.onPick || !this.mesh || Math.hypot(e.clientX - down.x, e.clientY - down.y) > 5) { down = null; return; }
            down = null;
            ray.setFromCamera(at(e), this.camera);
            const hit = ray.intersectObject(this.mesh, false)[0];
            const tri = hit?.faceIndex ?? -1;
            const index = tri < 0 ? -1 : this.pieces.findIndex((p) => tri >= p.tris[0] && tri < p.tris[1]);
            const where = hit ? this.mesh.worldToLocal(hit.point.clone()) : null;
            this.onPick(index, index >= 0 ? this.pieces[index] : null, where ? [where.x, where.y, where.z] : null);
        };
        this.canvas.addEventListener('pointerup', up);
        this.canvas.addEventListener('pointercancel', () => { endStroke(); if (grip) { grip = null; this.controls.enabled = true; this.handleLabel?.classList.add('hidden'); } if (drag) { drag = null; this.controls.enabled = true; this.handleLabel?.classList.add('hidden'); } if (this.framing) { this.framing = null; this.controls.enabled = true; this.handleLabel?.classList.add('hidden'); } down = null; });
    }
}

/** A separately printed piece of the shown model: its name and its triangles [from, to) in the order of the file. */
export interface Piece { name: string; tris: [number, number]; bbox?: number[] }

export interface ViewerHost { scene: Scene; camera: PerspectiveCamera; controls: OrbitControls; renderer: WebGLRenderer; canvas: HTMLCanvasElement }
/** What a drag of the frame has changed since the press: a shift in millimetres, a ratio of sizes, a turn in degrees (anticlockwise). */
export interface FrameChange { dx: number; dy: number; scale: number; turn: number }

export type ViewName = 'iso' | 'top' | 'front' | 'side' | 'bottom';

/** '#rrggbb' → [r, g, b] 0..1 as the swatch shows it; null for anything else. */
export function hexRgb(hex: string): [number, number, number] | null {
    const m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex);
    return m ? [parseInt(m[1], 16) / 255, parseInt(m[2], 16) / 255, parseInt(m[3], 16) / 255] : null;
}

/**
 * The farm's colour catalogue joins the built-in filament colours: everything that paints by a colour name
 * (regions of a preview, bins of a modular set) then knows the spools by their code.
 */
export function setPalette(items: { code: string; hex: string; finish?: string }[]): void {
    items.forEach((c) => {
        const rgb = hexRgb(c.hex);
        if (rgb) FILAMENT[c.code] = rgb;
        // the finish goes with the spool; two spools of one hex are told apart by nothing here, the first one is taken
        if (rgb && c.finish) { FINISH[finishKey(c.code)] ??= c.finish; FINISH[finishKey(c.hex)] ??= c.finish; }
    });
}

/**
 * Normals for smooth shading that keep the edges: each corner of each triangle gets the sum of the normals of the faces
 * round its point that lie within `degrees` of its own face, so a curved wall is smooth and the rim of a box stays
 * sharp. The triangles stay as the file has them (pieces, picking and the paint by faces count on their order): the
 * points are matched, not welded. Done once for a geometry.
 */
function creaseNormals(geom: BufferGeometry, degrees: number): void {
    const pos = geom.getAttribute('position');
    if (!pos || geom.index || geom.userData.creased || !(pos.array instanceof Float32Array) || pos.itemSize !== 3 || pos.array.length !== pos.count * 3) return;
    const p = pos.array; const corners = pos.count - (pos.count % 3); const tris = corners / 3;    // the normal of each face: whole (as long as twice its area, so a large face weighs more) and of length one
    const whole = new Float32Array(tris * 3); const unit = new Float32Array(tris * 3);
    for (let t = 0, i = 0; t < tris; t++, i += 9) {
        const ax = p[i + 3] - p[i]; const ay = p[i + 4] - p[i + 1]; const az = p[i + 5] - p[i + 2];
        const bx = p[i + 6] - p[i]; const by = p[i + 7] - p[i + 1]; const bz = p[i + 8] - p[i + 2];
        const x = ay * bz - az * by; const y = az * bx - ax * bz; const z = ax * by - ay * bx;
        const len = Math.sqrt(x * x + y * y + z * z);
        whole[t * 3] = x; whole[t * 3 + 1] = y; whole[t * 3 + 2] = z;
        if (len > 0) { unit[t * 3] = x / len; unit[t * 3 + 1] = y / len; unit[t * 3 + 2] = z / len; }
    }
    // which corners are one point: a hash of the coordinates rounded to a ten-thousandth of a millimetre
    let size = 1024; while (size < corners * 2) size *= 2;
    const mask = size - 1;
    const table = new Int32Array(size).fill(-1);
    const at = new Int32Array(corners * 3);
    const point = new Int32Array(corners);
    let points = 0;
    for (let c = 0; c < corners; c++) {
        const x = Math.round(p[c * 3] * 1e4) | 0; const y = Math.round(p[c * 3 + 1] * 1e4) | 0; const z = Math.round(p[c * 3 + 2] * 1e4) | 0;
        let h = (Math.imul(x, 73856093) ^ Math.imul(y, 19349663) ^ Math.imul(z, 83492791)) & mask;
        for (;;) {
            const v = table[h];
            if (v < 0) { table[h] = points; at[points * 3] = x; at[points * 3 + 1] = y; at[points * 3 + 2] = z; point[c] = points++; break; }
            if (at[v * 3] === x && at[v * 3 + 1] === y && at[v * 3 + 2] === z) { point[c] = v; break; }
            h = (h + 1) & mask;
        }
    }
    // the faces round each point, one after another
    const start = new Int32Array(points + 1);
    for (let c = 0; c < corners; c++) start[point[c] + 1]++;
    for (let v = 0; v < points; v++) start[v + 1] += start[v];
    const next = start.slice(0, points);
    const round = new Int32Array(corners);
    for (let c = 0; c < corners; c++) round[next[point[c]]++] = (c / 3) | 0;
    const cos = Math.cos((degrees * Math.PI) / 180);
    const out = new Float32Array(pos.count * 3);
    for (let c = 0; c < corners; c++) {
        const f = ((c / 3) | 0) * 3; const v = point[c];
        const ux = unit[f]; const uy = unit[f + 1]; const uz = unit[f + 2];
        let x = 0; let y = 0; let z = 0;
        // the middle of a large fan (the lid of a cylinder) lies in one plane with its faces: its own normal will do
        if (start[v + 1] - start[v] > 512) { x = ux; y = uy; z = uz; } else {
            for (let k = start[v]; k < start[v + 1]; k++) {
                const g = round[k] * 3;
                if (g === f || ux * unit[g] + uy * unit[g + 1] + uz * unit[g + 2] >= cos) { x += whole[g]; y += whole[g + 1]; z += whole[g + 2]; }
            }
        }
        const len = Math.sqrt(x * x + y * y + z * z);
        if (len > 0) { out[c * 3] = x / len; out[c * 3 + 1] = y / len; out[c * 3 + 2] = z / len; } else { out[c * 3] = ux; out[c * 3 + 1] = uy; out[c * 3 + 2] = uz || 1; }
    }
    geom.setAttribute('normal', new Float32BufferAttribute(out, 3));
    geom.userData.creased = true;
}

/** One number per triangle (in the order of the file) and the colour each number stands for, as [r, g, b] 0..1. */
/** The filament colours a coloured model is shown in instead of the photo's (Viewer.setPrintLook), CSS hex; `finish` of the figure's spool. */
export interface PrintLook { figure: string; base?: string | null; name?: string | null; finish?: string | null }

export interface FacePaint { flags: Uint8Array; color: (flag: number) => [number, number, number] }

function paintByFaces(geom: BufferGeometry, paint: FacePaint): boolean {
    const pos = geom.getAttribute('position');
    if (!pos || geom.index || paint.flags.length * 3 !== pos.count) return false;
    const colors = new Float32Array(pos.count * 3);
    for (let t = 0; t < paint.flags.length; t++) {
        const c = paint.color(paint.flags[t]);
        for (let k = 0; k < 3; k++) { colors[(t * 3 + k) * 3] = c[0]; colors[(t * 3 + k) * 3 + 1] = c[1]; colors[(t * 3 + k) * 3 + 2] = c[2]; }
    }
    geom.setAttribute('color', new Float32BufferAttribute(colors, 3));
    return true;
}

/** exact: a real two-colour print — the colour as its swatch shows it, and a sharp change at z0 (see cutAtHeight) */
export interface Region { x0: number; y0: number; x1: number; y1: number; z0: number; color: string; exact?: boolean; part?: string }

/**
 * A stored design that is one body in two colours, changed at one height: a QR sign (the plate and the code), a sign
 * or beads whose two parts were given colours (the plate or the body, and the text raised on it). Everything above the
 * change in the second colour, the rest in the first. null for every other model.
 */
export function twoColorRegions(params: Record<string, unknown> | null | undefined): Region[] | null {
    const p = (params ?? {}) as { color_change_mm?: number; plate_color?: string; code_color?: string; plate_color_hex?: string; code_color_hex?: string; part_colors?: Record<string, { hex?: string } | undefined> };
    // the look stored with the design wins: a free colour is its own hex, and a page without the catalogue knows no spool by its code
    const below = p.plate_color_hex ?? p.plate_color ?? p.part_colors?.plate?.hex ?? p.part_colors?.body?.hex;
    const above = p.code_color_hex ?? p.code_color ?? p.part_colors?.text?.hex;
    if (!p.color_change_mm || !below || !above) return null;
    const everywhere = { x0: -1e6, y0: -1e6, x1: 1e6, y1: 1e6, exact: true };
    return [{ ...everywhere, z0: p.color_change_mm + 0.05, color: above }, { ...everywhere, z0: -1e6, color: below }];
}

/**
 * The same model with every triangle that crosses the height z cut along it (file coordinates, Z up), so each
 * triangle lies wholly below or wholly above: the foot of a stand comes out in the first colour, its body in the second.
 */
export function cutAtHeight(geom: BufferGeometry, z: number): BufferGeometry {
    const pos = geom.getAttribute('position');
    if (!pos || geom.index) return geom;
    const out: number[] = [];
    const v = (i: number): [number, number, number] => [pos.getX(i), pos.getY(i), pos.getZ(i)];
    const mix = (a: number[], b: number[]): number[] => { const t = (z - a[2]) / (b[2] - a[2]); return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, z]; };
    for (let t = 0; t < pos.count; t += 3) {
        const tri = [v(t), v(t + 1), v(t + 2)];
        const up = tri.map((p) => p[2] >= z);
        if (up[0] === up[1] && up[1] === up[2]) { out.push(...tri[0], ...tri[1], ...tri[2]); continue; }
        // the corner that is alone on its side comes first; the order round the triangle stays, so it keeps facing the same way
        const lone = up[0] !== up[1] && up[0] !== up[2] ? 0 : up[1] !== up[0] && up[1] !== up[2] ? 1 : 2;
        const a = tri[lone]; const b = tri[(lone + 1) % 3]; const c = tri[(lone + 2) % 3];
        const p = mix(a, b); const q = mix(a, c);
        out.push(...a, ...p, ...q, ...p, ...b, ...c, ...p, ...c, ...q);
    }
    const cut = new BufferGeometry();
    cut.setAttribute('position', new Float32BufferAttribute(out, 3));
    cut.computeVertexNormals();
    return cut;
}

/** Filament colours as they look printed (slightly muted), keyed by the colour names used across the app. */
export const FILAMENT: Record<string, [number, number, number]> = {
    white: [0.93, 0.9, 0.84], black: [0.09, 0.09, 0.1], grey: [0.55, 0.57, 0.6], brown: [0.76, 0.6, 0.42], red: [0.72, 0.13, 0.12], blue: [0.13, 0.24, 0.47],
    green: [0.16, 0.45, 0.27], yellow: [0.92, 0.74, 0.16], orange: [0.82, 0.32, 0.12],
};

/** A swatch colour (sRGB) as the linear value the renderer needs to show that very colour. */
export function deep(c: [number, number, number]): [number, number, number] {
    const lin = (x: number): number => (x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4);
    return [lin(c[0]), lin(c[1]), lin(c[2])];
}

/** Multi-part sets: each part gets the colour of the filament it will be printed from; the rest (a tray) stays neutral. */
function paintByRegion(geom: BufferGeometry, regions: Region[]): boolean {
    const pos = geom.getAttribute('position');
    if (!pos) return false;
    const colors = new Float32Array(pos.count * 3);
    const base = FILAMENT.white;
    for (let t = 0; t < pos.count; t += 3) {
        // a triangle belongs to one body: decide by its centre so neighbouring bins never bleed into each other
        const cx = (pos.getX(t) + pos.getX(t + 1) + pos.getX(t + 2)) / 3; const cy = (pos.getY(t) + pos.getY(t + 1) + pos.getY(t + 2)) / 3;
        const cz = (pos.getZ(t) + pos.getZ(t + 1) + pos.getZ(t + 2)) / 3;
        const r = regions.find((g) => cx >= g.x0 - 0.01 && cx <= g.x1 + 0.01 && cy >= g.y0 - 0.01 && cy <= g.y1 + 0.01 && cz >= g.z0);
        // vertex colours are taken as linear light and come out paler than the swatch (the look of the organizer bins);
        // a two-colour print is shown as the swatches are, black really black: the code has to stand out the way it will when printed
        const tone = r ? FILAMENT[r.color] ?? hexRgb(r.color) ?? base : base;     // a colour by its name or spool, or the colour itself ("#2a7fd5")
        const c = r?.exact ? deep(tone) : tone;
        for (let k = 0; k < 3; k++) { colors[(t + k) * 3] = c[0]; colors[(t + k) * 3 + 1] = c[1]; colors[(t + k) * 3 + 2] = c[2]; }
    }
    geom.setAttribute('color', new Float32BufferAttribute(colors, 3));
    return true;
}

/**
 * Thin plates get vertex colours by height along their thinnest axis. Returns false for everything else.
 * Normal plates: low = dark teal, high = near white (embossed text pops, a relief looks like its photo).
 * Lithophane: thin = bright, thick = dark — what you see with a light behind it.
 */
function paintByHeight(geom: BufferGeometry, backlit: boolean, darkOnLight = false): boolean {
    const pos = geom.getAttribute('position');
    if (!pos) return false;
    geom.computeBoundingBox();
    const bb = geom.boundingBox!;
    const size = [bb.max.x - bb.min.x, bb.max.y - bb.min.y, bb.max.z - bb.min.z];
    const longest = Math.max(...size) || 1;
    const axis = size.indexOf(Math.min(...size));
    if (size[axis] / longest >= 0.2 || size[axis] <= 0) { geom.deleteAttribute('color'); return false; }
    const min = [bb.min.x, bb.min.y, bb.min.z][axis];
    // the relief side is where heights vary; a standing lithophane has its flat back at max, relief towards min
    const towardsMin = backlit && axis === 1;
    // colours are multiplied by strong studio lights: keep the plate deep so the near-white top layer stands out
    // a QR sign is printed as a light plate with dark modules (filament swap): scanners expect dark on light
    const lo = backlit ? [0.13, 0.1, 0.07] : darkOnLight ? [0.97, 0.97, 0.95] : [0.02, 0.2, 0.19];
    const hi = backlit ? [1.0, 0.93, 0.78] : darkOnLight ? [0.04, 0.05, 0.08] : [0.96, 1.0, 0.99];
    const colors = new Float32Array(pos.count * 3);
    for (let i = 0; i < pos.count; i++) {
        let h = ((axis === 0 ? pos.getX(i) : axis === 1 ? pos.getY(i) : pos.getZ(i)) - min) / size[axis];
        if (towardsMin) h = 1 - h;
        const k = backlit ? 1 - h : darkOnLight ? (h > 0.85 ? 1 : 0) : h * h * h;   // cubic: the plate stays dark, only the top layer lights up
        colors[i * 3] = lo[0] + (hi[0] - lo[0]) * k;
        colors[i * 3 + 1] = lo[1] + (hi[1] - lo[1]) * k;
        colors[i * 3 + 2] = lo[2] + (hi[2] - lo[2]) * k;
    }
    geom.setAttribute('color', new Float32BufferAttribute(colors, 3));
    return true;
}
