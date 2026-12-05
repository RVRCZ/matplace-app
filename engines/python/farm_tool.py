#!/usr/bin/env python3
"""
Print farm: make an uploaded STL ready for the plate (trimesh, numpy, optional pymeshfix).

  farm_tool.py prepare <in.stl> <out.stl> <unit_scale> <bed_x> <bed_y> <bed_z> [overhang_deg]

    1. load as it is (no unit guessing here: the customer confirmed the units, unit_scale turns them into mm)
    2. not closed -> repair: merge vertices, fix normals, fill holes, then pymeshfix (only with holes, at most
       REPAIR_SECONDS); the repair is only accepted when the result is closed and still the same object (size within
       2 %), else the mesh goes on as it is and `unrepaired` says why
    3. orient: try the big faces of the convex hull and the six axis directions as "down" and keep the one with
       the least overhang area, a real flat base and a low height; a model that already lies well stays as it is
    4. spin about Z when only the other way round fits the plate, put on Z = 0, centre in XY, write binary STL

Always prints exactly one JSON object on stdout.
"""
import json
import math
import sys


def out(obj):
    print(json.dumps(obj))
    sys.exit(0)


def fail(msg):
    out({"ok": False, "error": str(msg)})


def stage(dst, name):
    """Tell the order page what is going on: one word in <dst>.stage, read while the customer waits."""
    try:
        with open(dst + ".stage", "w", encoding="utf-8") as f:
            f.write(name)
    except OSError:
        pass


def open_edges(m):
    """Edges that belong to one face only (hole rims) and edges shared by more than two faces."""
    import numpy as np
    edges = np.sort(m.edges, axis=1)
    _, counts = np.unique(edges, axis=0, return_counts=True)
    return int((counts == 1).sum()), int((counts > 2).sum())


def meshfix_arrays(mf):
    """pymeshfix 0.18 renamed the result from .v/.f to .points/.faces; read whichever this version has."""
    import numpy as np
    v = getattr(mf, "points", None)
    f = getattr(mf, "faces", None)
    if v is None or f is None:
        v, f = mf.v, mf.f
    return np.asarray(v, dtype=float), np.asarray(f).reshape(-1, 3)


def repair(m, meshfix=True):
    """
    Body by body, the same way as the repair tool; one pass over the whole mesh glued separate parts together.
    Returns (mesh or None, method, whether pymeshfix ran out of REPAIR_SECONDS).
    """
    import numpy as np
    import os
    import sys
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    from repair_tool import mend
    before = m.extents.copy()
    welded = m.copy()
    welded.merge_vertices()
    fixed, actions = mend(welded, meshfix, REPAIR_SECONDS)
    method = "pymeshfix" if actions.get("rebuilt_bodies") else "trimesh"
    stopped = bool(actions.get("meshfix_stopped"))
    same_object = bool(np.all(np.abs(fixed.extents - before) <= np.maximum(before * 0.02, 0.05)))
    if fixed.is_watertight and same_object:
        if fixed.volume < 0:
            fixed.invert()
        return fixed, method, stopped
    return None, method, stopped


def candidates(m, limit=24):
    """Directions that may point down: the largest convex-hull facets (a body rests on its hull) and the axes."""
    import numpy as np
    dirs = [np.array(v, dtype=float) for v in ([0, 0, -1], [0, 0, 1], [0, -1, 0], [0, 1, 0], [-1, 0, 0], [1, 0, 0])]
    try:
        hull = m.convex_hull
        order = np.argsort(hull.facets_area)[::-1][:limit]
        for i in order:
            dirs.append(np.asarray(hull.facets_normal[i], dtype=float))
    except Exception:  # noqa: BLE001 - degenerate hull (flat sheet): the axes are enough
        pass
    uniq = []
    for d in dirs:
        n = np.linalg.norm(d)
        if n < 1e-9:
            continue
        d = d / n
        if not any(float(np.dot(d, u)) > 0.9995 for u in uniq):
            uniq.append(d)
    return uniq


def shadow_points(m):
    """Points that decide the model's shadow: the corners of its convex hull (the shadow of the hull is the shadow of
    the model). A scan has half a million vertices, its hull a few thousand; trimesh caches the hull."""
    try:
        return m.convex_hull.vertices
    except Exception:  # noqa: BLE001 - degenerate hull (flat sheet)
        return m.vertices


def footprint(vertices, down):
    """Area of the convex hull of the model's shadow on the plate (monotone chain, no scipy needed)."""
    import numpy as np
    a = np.cross(down, [1.0, 0.0, 0.0]) if abs(down[0]) < 0.9 else np.cross(down, [0.0, 1.0, 0.0])
    a /= np.linalg.norm(a)
    b = np.cross(down, a)
    p = np.unique(np.round(vertices @ np.stack([a, b], 1), 3), axis=0)
    if len(p) < 3:
        return 0.0
    def half(pts):
        h = []
        for q in pts:
            while len(h) >= 2 and (h[-1][0] - h[-2][0]) * (q[1] - h[-2][1]) - (h[-1][1] - h[-2][1]) * (q[0] - h[-2][0]) <= 0:
                h.pop()
            h.append(q)
        return h
    order = np.lexsort((p[:, 1], p[:, 0]))
    pts = [tuple(x) for x in p[order]]
    hull = half(pts)[:-1] + half(pts[::-1])[:-1]
    x, y = np.array(hull).T
    return float(abs(np.dot(x, np.roll(y, -1)) - np.dot(y, np.roll(x, -1))) / 2)


def plate_shadow(vertices, limit=64):
    """The piece's shadow on the plate as it prints: convex hull of the vertices seen from above, counter-clockwise,
    at most `limit` corners (a rounder hull becomes the polygon of `limit` directions around it, never smaller),
    rounded to 0.1 mm. PlateLayout lays the copies by it (app/Domain/Farm/Footprint.php)."""
    import numpy as np
    p = np.round(np.asarray(vertices)[:, :2], 3)
    if len(p) > 2000:
        # most corners lie well inside the shape and can never be on its hull: those inside the octagon of the outermost
        # points in eight directions are dropped at once (a map of 400 000 triangles has its corners all over the plate:
        # the hull below, written in plain Python, took 7 s over them and the calculator's request ran out of time)
        d8 = np.array([[1, 0], [1, 1], [0, 1], [-1, 1], [-1, 0], [-1, -1], [0, -1], [1, -1]], float)
        o = p[(p @ d8.T).argmax(axis=0)]
        nxt = np.roll(o, -1, axis=0)
        e = nxt - o
        inside = np.ones(len(p), bool)
        for a_, e_ in zip(o, e):
            if e_[0] or e_[1]:
                inside &= e_[0] * (p[:, 1] - a_[1]) - e_[1] * (p[:, 0] - a_[0]) > 1e-6 * max(1.0, float(np.hypot(*e_)))
        p = p[~inside]
    p = np.unique(p, axis=0)
    if len(p) < 3:
        return None

    def hull(pts):
        pts = sorted(map(tuple, pts))

        def half(seq):
            h = []
            for q in seq:
                while len(h) >= 2 and (h[-1][0] - h[-2][0]) * (q[1] - h[-2][1]) - (h[-1][1] - h[-2][1]) * (q[0] - h[-2][0]) <= 0:
                    h.pop()
                h.append(q)
            return h
        return half(pts)[:-1] + half(pts[::-1])[:-1]

    h = np.array(hull(p))
    if len(h) > limit:
        a = 2 * np.pi * np.arange(limit) / limit
        n = np.stack([np.cos(a), np.sin(a)], 1)
        d = (h @ n.T).max(axis=0)
        n2, d2 = np.roll(n, -1, 0), np.roll(d, -1)
        det = n[:, 0] * n2[:, 1] - n[:, 1] * n2[:, 0]
        h = np.stack([(d * n2[:, 1] - n[:, 1] * d2) / det, (n[:, 0] * d2 - d * n2[:, 0]) / det], 1)
    h = hull(np.round(h, 1))
    return [[round(float(x), 1), round(float(y), 1)] for x, y in h] if len(h) >= 3 else None


BED_GAP_MM = 0.3                                             # how far above the lowest point a face still counts as on the plate
BED_COS = math.cos(math.radians(3.0))                        # and how far from level
REPAIR_SECONDS = 60                                          # pymeshfix's time per model; then it prints unrepaired (docs/AL.md §18)


def rate(m, down, cos_limit, bed):
    """Lower is better. Areas are relative to the whole surface so small and large models score alike."""
    import numpy as np
    normals, areas = m.face_normals, m.area_faces
    total = float(areas.sum()) or 1.0
    facing = normals @ down                                  # 1 = looks straight down
    height_v = m.vertices @ (-down)
    z0, z1 = float(height_v.min()), float(height_v.max())
    height = z1 - z0
    face_z = height_v[m.faces].min(axis=1)
    # a flat face a hair above the lowest point still lies on the plate: a scraper's blade 0.06 mm below its back left
    # 46 mm2 of base and the whole back as overhang, so it stood on its edge with supports (1 Nov 2026, docs/AL.md §17)
    on_bed = (facing > BED_COS) & (face_z - z0 < BED_GAP_MM)
    base = float(areas[on_bed].sum())
    overhang = float(areas[(facing > cos_limit) & ~on_bed].sum())
    diag = float(np.linalg.norm(m.extents)) or 1.0
    # how much of the footprint really touches the plate: a part standing on a small foot with supports beneath the
    # rest prints badly and may topple (a cartridge clip, 23 Sep 2026, stood on 69 mm2 of a 1600 mm2 footprint)
    contact = base / (footprint(shadow_points(m), down) or 1.0)
    score = overhang / total - 0.5 * min(base / total, 0.3) + 0.15 * height / diag - 0.3 * min(contact, 0.5)
    if base / total < 0.002:
        score += 0.2                                         # nothing flat to stand on
    if height > bed[2]:
        score += 10.0
    return score, overhang, base, height


def prepare(src, dst, unit_scale, bed, overhang_deg, keep_pose=False):
    import numpy as np
    import trimesh
    stage(dst, "loading")
    m = trimesh.load(src, force="mesh", process=False)
    if isinstance(m, trimesh.Scene):
        geoms = list(m.geometry.values())
        if not geoms:
            raise ValueError("empty scene")
        m = trimesh.util.concatenate(geoms)
    if m.is_empty or len(m.faces) == 0:
        raise ValueError("mesh has no faces")
    if not np.isfinite(m.vertices).all():
        raise ValueError("mesh has invalid coordinates")
    m.merge_vertices()
    if unit_scale != 1.0:
        m.apply_scale(unit_scale)

    was_watertight = bool(m.is_watertight)
    holes, joints = open_edges(m)
    repaired, method, unrepaired = False, None, None
    if not was_watertight:
        stage(dst, "repairing")
        # nothing open, only edges shared by three or more faces: the slicer cuts that as it is, and pymeshfix took four
        # minutes over two such edges (order 277, docs/AL.md §18); doubled faces and dust still go
        fixed, method, stopped = repair(m, meshfix=holes > 0)
        if fixed is not None:
            m, repaired = fixed, True
        else:
            unrepaired = {"reason": "no_holes" if holes == 0 else ("timeout" if stopped else "failed"),
                          "holes": holes, "non_manifold_edges": joints}
            if holes == 0 and m.volume < 0:
                m.invert()
    elif m.volume < 0:
        m.invert()

    # orientation
    stage(dst, "placing" if keep_pose else "orienting")
    cos_limit = math.cos(math.radians(overhang_deg))
    start = np.array([0.0, 0.0, -1.0])
    s0, over0, base0, _ = rate(m, start, cos_limit, bed)
    best, best_score, best_stats = start, s0 - 0.02, (over0, base0)   # the uploaded pose wins ties
    total = float(m.area) or 1.0
    stands = base0 / total >= 0.02 and s0 < 5.0              # a real flat foot on the plate, and it fits in height
    # a model from our own tools is built in the pose it prints best in; the score below knows nothing about walls
    # hanging over a cavity and would lay a wall holder on its back plate
    for d in ([] if keep_pose else candidates(m)):
        s, over, base, _ = rate(m, d, cos_limit, bed)
        if stands and over > over0 + 0.01 * total:
            continue                                         # never trade a pose that stands well for more supports
        if s < best_score - 1e-9:
            best, best_score, best_stats = d, s, (over, base)
    rot = np.eye(4)
    if float(np.dot(best, start)) < 0.9999:
        rot = trimesh.geometry.align_vectors(best, start)
        m.apply_transform(rot)
    # only the other way round fits the plate
    spun = False
    ex = m.extents
    if (ex[0] > bed[0] or ex[1] > bed[1]) and ex[1] <= bed[0] and ex[0] <= bed[1]:
        spin = trimesh.transformations.rotation_matrix(math.pi / 2, [0, 0, 1])
        m.apply_transform(spin)
        rot = spin @ rot
        spun = True
    stage(dst, "placing")
    lo, hi = m.bounds
    m.apply_translation([-(lo[0] + hi[0]) / 2, -(lo[1] + hi[1]) / 2, -lo[2]])
    m.export(dst, file_type="stl")

    shells = 1
    try:
        shells = len(m.split(only_watertight=False))
    except Exception:  # noqa: BLE001
        pass
    holes_after, joints_after = open_edges(m)
    ex = m.extents
    volume = abs(float(m.volume))
    if not m.is_watertight:
        hull = abs(float(m.convex_hull.volume))
        # a surface without an opening still encloses its volume; one with holes gets the old rough guess
        volume = volume if holes_after == 0 and 0 < volume <= hull * 1.001 else hull * 0.6
    out({
        "ok": True,
        "was_watertight": was_watertight,
        "watertight": bool(m.is_watertight),
        "repaired": repaired,
        "repair_method": method,
        "unrepaired": unrepaired,
        "open_edges_before": holes + joints,
        "open_edges": holes_after + joints_after,
        "holes": holes_after,
        "non_manifold_edges": joints_after,
        "bbox": {"x": float(ex[0]), "y": float(ex[1]), "z": float(ex[2])},
        "volume_mm3": volume,
        "area_mm2": float(m.area),
        "triangles": int(len(m.faces)),
        "shells": int(shells),
        "footprint": plate_shadow(m.vertices),
        "orientation": {
            "method": "as-built" if keep_pose else "hull-facets",
            "matrix": [[round(float(v), 6) for v in row[:3]] for row in rot[:3]],
            "changed": bool(float(np.dot(best, start)) < 0.9999),
            "spun_to_fit": spun,
            "overhang_deg": overhang_deg,
            "overhang_mm2_before": round(over0, 1),
            "overhang_mm2": round(best_stats[0], 1),
            "base_mm2": round(best_stats[1], 1),
        },
    })


def main(argv):
    if len(argv) < 2:
        fail("usage")
    try:
        if argv[1] == "prepare":
            bed = (float(argv[5]), float(argv[6]), float(argv[7]))
            prepare(argv[2], argv[3], float(argv[4]), bed, float(argv[8]) if len(argv) > 8 else 40.0,
                    keep_pose=len(argv) > 9 and argv[9] == "keep")
        fail("unknown command " + argv[1])
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001 - the caller needs one JSON object whatever happened
        fail(e)


if __name__ == "__main__":
    main(sys.argv)
