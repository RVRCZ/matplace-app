#!/usr/bin/env python3
"""
Mesh utility for matplace engines (trimesh, optional pymeshfix, optional cadquery/OCP for CAD formats).

  mesh_tool.py probe                                  -> {"ok": true, "trimesh": "x.y.z", "pymeshfix": bool, "cad": bool}
  mesh_tool.py check <in> [fast_above]                -> geometry + topology report (mm); a binary STL of at least
                                                          fast_above triangles (400 000) is measured with numpy alone
  mesh_tool.py repair <in> <out.stl>                  -> repaired binary STL + report
  mesh_tool.py convert <in> <out.stl>                 -> any trimesh-readable mesh format to binary STL (scene merged)
  mesh_tool.py normalize <in> <out.stl> <max_mm> <yup 0|1> [clean,pedestal,solid] [extras-json]
                                                          extras: {"pedestal": classic|classic_round|classic_stem|socle|antique|cut|round|square|hexagon|column|plaque|none, "name": "…", "dedication": "…", "font": path,
                                                                   "front": auto|keep|left|right|back, "turn_deg": 0-360 (a pet or a figure: the turn about Z that brings its front to -Y), "cut": "bust", "tidy": true (cut off loose strands), "sink": 0-0.4, "source_out": path of the figure without a base,
                                                                   "strip_pedestal": true, "cut_shift": -0.2..0.2 (moves the bust cut, + keeps more), "pitch": -15..15 degrees (+ leans the head to the front, needs a fixed front),
                                                                   "full_out": path of the whole figure before the cut (kept for cut_shift/pitch later),
                                                                   "sex": "female" (a pet the owner calls a girl: what hangs under the belly is cut off, pet_kind.smooth_belly)}
                                                       -> millimetres (largest side = max_mm), Z-up, on the bed;
                                                          clean = drop dust fragments, pedestal = flat round base,
                                                          solid = close holes and union all parts into one watertight body
  mesh_tool.py cad <in.step|iges> <out.stl> [lin] [ang] -> CAD B-rep to STL via OpenCascade (cadquery); lin=mm, ang=rad

Always prints exactly one JSON object on stdout.
"""
import json
import sys


def out(obj):
    print(json.dumps(obj))
    sys.exit(0)


def fail(msg):
    out({"ok": False, "error": str(msg)})


FAST_CHECK_ABOVE = 400_000


def fast_report(path, above=FAST_CHECK_ABOVE):
    """
    A big binary STL measured with numpy alone (TODO #41 §7, docs/AL.md §11): trimesh's loading (it merges vertices
    by hashing) and the split into bodies took 85 s on a 1.8 M-triangle scan here, 23 s of a calculation's wait on
    the server; the same figures take a few seconds this way. The same keys as report(): the box, the surface, the
    volume (the signed sum of the triangles' tetrahedra; of an open mesh it is what it is, the farm checks and
    repairs before any print), closed = every edge lies in exactly two faces, once each way (bit-identical vertices,
    which is how exporters write a binary STL), bodies = connected pieces of the vertex graph. None for anything
    that is not a binary STL of at least `above` triangles, so the ordinary path runs.
    """
    import os
    import numpy as np
    with open(path, "rb") as fh:
        head = fh.read(84)
    if len(head) < 84 or above <= 0:
        return None
    n = int(np.frombuffer(head[80:84], dtype="<u4")[0])
    if n < above or os.path.getsize(path) != 84 + 50 * n:
        return None
    rec = np.dtype([("n", "<f4", (3,)), ("v", "<f4", (3, 3)), ("a", "<u2")])
    v32 = np.fromfile(path, dtype=rec, count=n, offset=84)["v"] + np.float32(0.0)   # + 0.0 folds -0.0 into 0.0
    tri = v32.astype(np.float64)   # (n, 3 corners, xyz)
    flat = tri.reshape(-1, 3)
    lo, hi = flat.min(axis=0), flat.max(axis=0)
    if float((hi - lo).max()) > 2000:   # the same unit guess as load(): inches
        tri *= 25.4
        lo, hi = lo * 25.4, hi * 25.4
    a, b, c = tri[:, 0], tri[:, 1], tri[:, 2]
    area = float(0.5 * np.linalg.norm(np.cross(b - a, c - a), axis=1).sum())
    volume = float(np.einsum("ij,ij->i", a, np.cross(b, c)).sum() / 6.0)
    # topology on the vertices as written (bit for bit, the way a binary STL repeats a corner): an index per distinct
    # corner by sorting packed bit patterns – a structured unique or a three-key lexsort of floats takes many times longer
    bits = v32.reshape(-1, 3).view(np.uint32)
    k1 = (bits[:, 0].astype(np.uint64) << np.uint64(32)) | bits[:, 1].astype(np.uint64)
    k2 = bits[:, 2]
    order = np.lexsort((k2, k1))
    s1, s2 = k1[order], k2[order]
    fresh = np.empty(len(s1), dtype=bool)
    fresh[0] = True
    fresh[1:] = (s1[1:] != s1[:-1]) | (s2[1:] != s2[:-1])
    inv = np.empty(len(s1), dtype=np.int64)
    inv[order] = np.cumsum(fresh) - 1
    faces = inv.reshape(-1, 3)
    nv = int(faces.max()) + 1 if len(faces) else 0
    e = np.concatenate([faces[:, [0, 1]], faces[:, [1, 2]], faces[:, [2, 0]]])
    # closed = every edge in exactly two faces; wound one way = no directed edge twice (run lengths of sorted keys)
    und = np.sort(np.minimum(e[:, 0], e[:, 1]) * nv + np.maximum(e[:, 0], e[:, 1]))
    starts = np.flatnonzero(np.concatenate(([True], und[1:] != und[:-1], [True])))
    closed = bool(len(und) and np.all(np.diff(starts) == 2))
    directed = np.sort(e[:, 0] * nv + e[:, 1])
    watertight = closed and not bool(np.any(directed[1:] == directed[:-1]))
    try:
        from scipy.sparse import coo_matrix
        from scipy.sparse.csgraph import connected_components
        shells = int(connected_components(coo_matrix((np.ones(len(e), dtype=np.int8), (e[:, 0], e[:, 1])), shape=(nv, nv)), directed=False)[0])
    except Exception:  # noqa: BLE001 - without scipy the bodies are not counted
        shells = 1
    issues = []
    if not watertight:
        issues.append("not_watertight")
    if shells > 1:
        issues.append("multiple_shells")
    if watertight and volume < 0:
        issues.append("flipped_normals")
    return {
        "ok": True, "fast": True,
        "watertight": watertight,
        "volume_mm3": abs(volume),
        "area_mm2": area,
        "bbox": {"x": float(hi[0] - lo[0]), "y": float(hi[1] - lo[1]), "z": float(hi[2] - lo[2])},
        "triangles": n,
        "shells": shells,
        "flipped_normals": "flipped_normals" in issues,
        "issues": sorted(set(issues)),
    }


def load(path):
    import trimesh
    # textures stay in the GLB for the colour preview; decoding them here ate the whole
    # memory (a textured parrot killed the worker with 6.8 GB, 22 Nov 2026) - geometry is all we cut
    kw = {"skip_materials": True} if str(path).lower().endswith((".glb", ".gltf")) else {}
    m = trimesh.load(path, force="mesh", **kw)
    if isinstance(m, trimesh.Scene):
        geoms = list(m.geometry.values())
        if not geoms:
            raise ValueError("empty scene")
        m = trimesh.util.concatenate(geoms)
    if kw:
        # a textured mesh splits its vertices along every UV seam: 365 open shards where the untextured
        # model was one body (parrot, 22 Nov 2026) - welded back, the repair gets a whole to close
        m.merge_vertices(merge_tex=True, merge_norm=True)
    if m.is_empty or len(m.faces) == 0:
        raise ValueError("mesh has no faces")
    # Unit guess: printing meshes are in mm; values above 2000 are likely inches.
    if float(max(m.extents)) > 2000:
        m.apply_scale(25.4)
    return m


def report(m, extra=None):
    bb = m.extents
    shells = 1
    try:
        shells = len(m.split(only_watertight=False))
    except Exception:
        pass
    issues = []
    if not m.is_watertight:
        issues.append("not_watertight")
    if shells > 1:
        issues.append("multiple_shells")
    if m.is_watertight and not m.is_winding_consistent:
        issues.append("flipped_normals")
    if float(m.volume) < 0:
        issues.append("flipped_normals")
    r = {
        "ok": True,
        "watertight": bool(m.is_watertight),
        "volume_mm3": abs(float(m.volume)) if m.is_watertight else abs(float(m.convex_hull.volume)) * 0.6,
        "area_mm2": float(m.area),
        "bbox": {"x": float(bb[0]), "y": float(bb[1]), "z": float(bb[2])},
        "triangles": int(len(m.faces)),
        "shells": int(shells),
        "flipped_normals": "flipped_normals" in issues,
        "issues": sorted(set(issues)),
    }
    if extra:
        r.update(extra)
    return r


def meshfix_arrays(mf):
    """pymeshfix 0.18 renamed the result from .v/.f to .points/.faces; read whichever this version has."""
    import numpy as np
    v = getattr(mf, "points", None)
    f = getattr(mf, "faces", None)
    if v is None or f is None:
        v, f = mf.v, mf.f
    return np.asarray(v, dtype=float), np.asarray(f).reshape(-1, 3)


def fix_winding_fast(m):
    """
    Generated meshes arrive closed but with some faces turned inside out, and exact solids refuse such a mesh.
    trimesh needs minutes for two million faces; this walks the face graph once (scipy BFS) and flips by parity.
    """
    import numpy as np
    import trimesh
    from scipy.sparse import coo_matrix
    from scipy.sparse.csgraph import breadth_first_order
    pairs, edges = m.face_adjacency, m.face_adjacency_edges
    f = m.faces

    def runs_forward(face_idx):
        tri = f[face_idx]
        a, b = edges[:, 0][:, None], edges[:, 1][:, None]
        return ((tri == a) & (np.roll(tri, -1, axis=1) == b)).any(axis=1)

    # neighbours agree when the shared edge runs in opposite directions in the two faces
    clash = runs_forward(pairs[:, 0]) == runs_forward(pairs[:, 1])
    n = len(f)
    # faces that agree with their neighbour form patches of one orientation; only the few patches need a parity walk
    # (a python loop over two million faces took six seconds, 23 Nov 2026)
    from scipy.sparse.csgraph import connected_components
    ok = ~clash
    agree = coo_matrix((np.ones(int(ok.sum()), dtype=np.int8), (pairs[ok, 0], pairs[ok, 1])), shape=(n, n)).tocsr()
    count, label = connected_components(agree, directed=False)
    flip = np.zeros(n, dtype=bool)
    if count > 1:
        la, lb = label[pairs[clash, 0]], label[pairs[clash, 1]]
        diff = la != lb
        la, lb = la[diff], lb[diff]
        quotient = coo_matrix((np.ones(len(la), dtype=np.int8), (la, lb)), shape=(count, count)).tocsr()
        quotient = quotient + quotient.T
        turn = np.zeros(count, dtype=bool)
        seen = np.zeros(count, dtype=bool)
        for start in range(count):
            if seen[start]:
                continue
            order, pred = breadth_first_order(quotient, start, directed=False, return_predecessors=True)
            seen[order] = True
            for node in order[1:].tolist():
                turn[node] = not turn[int(pred[node])]
        flip = turn[label]
    if flip.any():
        faces = f.copy()
        faces[flip] = faces[flip][:, ::-1]
        m = trimesh.Trimesh(vertices=m.vertices, faces=faces, process=False)
    if m.volume < 0:
        m.invert()
    return m


def solidify(m, target, extra=None):
    """
    Generated meshes have open edges and loose shells; slicers then guess. Close every real part (pymeshfix),
    drop dust, and union everything (manifold3d) into one watertight body. Every step falls back to the input.
    """
    import trimesh
    if m.is_watertight and not m.is_winding_consistent:
        try:
            m = fix_winding_fast(m)
        except Exception:
            pass
    limit = target * 0.02
    parts = [p for p in m.split(only_watertight=False) if float(max(p.extents)) >= limit and len(p.faces) >= 4]
    if not parts:
        parts = [m]
    fixed = []
    for p in parts:
        q = p
        if not p.is_watertight:
            try:
                import pymeshfix
                fx = pymeshfix.MeshFix(p.vertices, p.faces)
                fx.repair()
                vv = getattr(fx, "points", None)
                ff = getattr(fx, "faces", None)
                if vv is None or ff is None:
                    vv, ff = meshfix_arrays(fx)
                c = trimesh.Trimesh(vv, ff, process=True)
                # accept only a repair that kept the shape (pymeshfix may throw away a badly broken part)
                if len(c.faces) and c.is_watertight and abs(float(max(c.extents)) - float(max(p.extents))) <= 0.03 * float(max(p.extents)):
                    q = c
            except Exception:
                pass
        if q.is_watertight and q.volume < 0:
            q.invert()
        fixed.append(q)
    if extra is not None:
        fixed.append(extra)
    if len(fixed) > 1 and all(f.is_watertight for f in fixed):
        try:
            u = trimesh.boolean.union(fixed, engine="manifold")
            if len(u.faces) and u.is_watertight:
                return u
        except Exception:
            pass
    if len(fixed) == 1 and fixed[0].is_watertight:
        return fixed[0]
    # torn surfaces that cannot be closed exactly (hundreds of open pieces): rebuild the shape through a voxel grid
    try:
        # from the untouched parts: a patch that pymeshfix closed on its own has grown a back side, which shows as beads along the seams
        body = rebuild_solid(trimesh.util.concatenate(parts), target)
        if extra is None:
            return body
        u = trimesh.boolean.union([body, extra], engine="manifold")
        if len(u.faces) and u.is_watertight:
            return u
    except Exception:
        pass
    return fixed[0] if len(fixed) == 1 else trimesh.util.concatenate(fixed)


def rebuild_solid(m, target):
    """
    One closed body from any soup of surfaces. The voxel grid only decides what is inside (gaps closed, inside filled);
    the surface itself comes from the true distance to the original triangles in a narrow band around them, so the
    result follows the original to about a tenth of a millimetre instead of looking melted.
    """
    import numpy as np
    import trimesh
    from scipy import ndimage
    from scipy.spatial import cKDTree
    from skimage import measure

    pitch = max(0.25, float(max(m.extents)) / 260.0)
    close_it = max(2, int(round(1.0 / pitch)))                              # gaps up to about 2 mm are closed whatever the grid
    pad = close_it + 3
    vox = m.voxelized(pitch)
    grid = np.pad(vox.matrix, pad)
    origin = vox.transform[:3, 3] - pad * pitch
    closed = ndimage.binary_closing(grid, structure=ndimage.generate_binary_structure(3, 1), iterations=close_it)
    # inside = enclosed when looked at along at least two of the three axes; survives holes that a flood fill would leak through
    votes = np.zeros(closed.shape, dtype=np.uint8)
    for axis in range(3):
        moved = np.moveaxis(closed, axis, 0)
        votes += np.moveaxis(np.stack([ndimage.binary_fill_holes(layer) for layer in moved]), 0, axis)
    solid = (votes >= 2) | closed
    # torn models leak through that fill and stay hollow, and a thin hollow wall is pierced by every noisy seam.
    # A second, coarse look (3x3x3 blocks, gaps up to about 4 mm closed) finds the inside for sure; it is pulled
    # back two blocks from the surface so it never touches the detail.
    k = 3
    nx, ny, nz = (int(np.ceil(n / k)) * k for n in grid.shape)
    big = np.zeros((nx, ny, nz), dtype=bool)
    big[:grid.shape[0], :grid.shape[1], :grid.shape[2]] = grid
    coarse = big.reshape(nx // k, k, ny // k, k, nz // k, k).any(axis=(1, 3, 5))
    coarse = np.pad(coarse, 3)
    coarse = ndimage.binary_fill_holes(ndimage.binary_closing(coarse, iterations=2))
    core = ndimage.binary_erosion(coarse, iterations=2)[3:-3, 3:-3, 3:-3]
    core = np.repeat(np.repeat(np.repeat(core, k, 0), k, 1), k, 2)[:grid.shape[0], :grid.shape[1], :grid.shape[2]]
    solid |= core
    # a bust is cut open at the chest, so nothing encloses it from the side and the fills above leak. Horizontal slices
    # are rings; a tear crossing a slice opens the ring, so each slice is closed generously in 2D (tears up to ~7 mm),
    # filled, and the filling pulled back: bays narrower than that stay open and the detail near the surface is
    # left to the distance field.
    reach = max(3, int(round(3.6 / pitch)))
    edt = ndimage.distance_transform_edt
    for z in range(closed.shape[2]):
        ring = closed[:, :, z]
        if not ring.any():
            continue
        wide = edt(~ring) <= reach                                         # dilate
        full = ndimage.binary_fill_holes(wide)
        if full.sum() == wide.sum():
            continue                                                        # nothing enclosed in this slice
        inner = edt(full) > 2 * reach                                       # undo the dilation, then erode by the reach
        if inner.any():
            solid[:, :, z] |= (edt(~inner) <= reach - 3) & full            # grow back to about 1 mm under the outline
    solid = ndimage.binary_fill_holes(solid)

    # coarse field from the mask (positive inside, roughly in voxels); it rules wherever there is no surface nearby
    field = (ndimage.gaussian_filter(solid.astype(np.float32), 1.0) - 0.5) * 3.0
    band = ndimage.binary_dilation(grid, iterations=2)
    p = np.argwhere(band) * pitch + origin
    pts, fidx = trimesh.sample.sample_surface(m, 1_200_000)
    normals = m.face_normals
    near = 12
    kd, kn = cKDTree(pts).query(p, k=near, workers=-1)
    # which side are we on: a weighted vote of the nearest surface points, so a stray sliver at a seam between
    # two patches is outvoted by the skin around it (the nearest triangle alone leaves rows of pits and beads)
    vote = np.zeros(len(p))
    for j in range(near):
        side_j = np.einsum("ij,ij->i", p - pts[kn[:, j]], normals[fidx[kn[:, j]]]) / np.maximum(kd[:, j], 1e-9)
        vote += side_j / (kd[:, j] + 0.25 * pitch) ** 2
    tri = fidx[kn[:, 0]]
    dist = np.linalg.norm(p - trimesh.triangles.closest_point(m.triangles[tri], p), axis=1) / pitch
    outside = vote > 0
    sd = np.where(outside, -dist, dist)
    # deep inside the mask the normal of a stray inner patch must not open a bubble
    # (generated meshes often carry an inner skin about a millimetre under the outer one; it would carve the model hollow)
    sd = np.where(ndimage.binary_erosion(solid, iterations=3)[band], np.abs(sd), sd)
    w = np.clip(2.0 - dist, 0, 1)                                           # 1 closer than a voxel, 0 beyond two
    field[band] = w * sd + (1 - w) * field[band]

    # open borders of patches: the side of the nearest triangle means nothing next to them. Fill those voxels from
    # their trusted neighbours so a seam becomes a smooth join. Only seams lying on the body: thin free-standing
    # sheets (glasses, strands of hair) consist of borders and must stay.
    edges = m.edges_sorted
    _, first, count = np.unique(edges, axis=0, return_index=True, return_counts=True)
    border = edges[first[count == 1]]
    if len(border):
        a, b = m.vertices[border[:, 0]], m.vertices[border[:, 1]]
        steps = np.maximum(1, np.ceil(np.linalg.norm(b - a, axis=1) / (0.5 * pitch)).astype(int))
        rep = np.repeat(np.arange(len(border)), steps + 1)
        frac = np.concatenate([np.linspace(0, 1, n + 1) for n in steps])[:, None]
        cell = np.unique(np.round((a[rep] * (1 - frac) + b[rep] * frac - origin) / pitch).astype(int), axis=0)
        cell = cell[np.all((cell >= 0) & (cell < np.array(field.shape)), axis=1)]
        doubt = np.zeros(field.shape, dtype=bool)
        doubt[cell[:, 0], cell[:, 1], cell[:, 2]] = True
        doubt = ndimage.binary_dilation(doubt, iterations=2)
        doubt &= ndimage.binary_dilation(ndimage.binary_erosion(solid, iterations=3), iterations=5)
        trust = (~doubt).astype(np.float32)
        den = ndimage.gaussian_filter(trust, 1.2)
        fill = doubt & (den > 0.05)
        field[fill] = ndimage.gaussian_filter(field * trust, 1.2)[fill] / den[fill]

    verts, faces, _, _ = measure.marching_cubes(field, level=0.013)         # not exactly 0: values that ARE 0 give degenerate triangles
    out_mesh = trimesh.Trimesh(verts * pitch + origin, faces, process=True)
    if out_mesh.volume < 0:
        out_mesh.invert()
    bodies = [b for b in out_mesh.split(only_watertight=True) if b.volume > 0]
    if not bodies:
        raise ValueError("rebuild produced no closed body")
    biggest = max(b.volume for b in bodies)
    keep = [b for b in bodies if b.volume >= biggest * 0.02]
    body = keep[0] if len(keep) == 1 else trimesh.boolean.union(keep, engine="manifold")
    return simplified(body, 0.05)


def as_manifold(mesh):
    import numpy as np
    import manifold3d as M
    return M.Manifold(M.Mesh(vert_properties=np.asarray(mesh.vertices, dtype=np.float32), tri_verts=np.asarray(mesh.faces, dtype=np.uint32)))


def from_manifold(man):
    """
    Exact solids come back with vertices that may share a spot (a tunnel pinched shut, an edge collapsed). Every program
    that loads the STL welds such vertices and then calls the model "not watertight", so they are moved a few microns apart.
    """
    import numpy as np
    import trimesh
    res = man.to_mesh()
    faces = np.asarray(res.tri_verts)
    mesh = trimesh.Trimesh(vertices=np.asarray(res.vert_properties)[:, :3].astype(np.float64), faces=faces, process=False)
    for attempt in range(4):
        _, inv, cnt = np.unique(np.round(mesh.vertices.astype(np.float32), 4), axis=0, return_inverse=True, return_counts=True)
        twin = cnt[inv.ravel()] > 1
        if not twin.any():
            break
        vv = mesh.vertices.copy()
        vv[twin] += mesh.vertex_normals[twin] * -0.004 + np.random.default_rng(attempt).normal(0, 0.002, (int(twin.sum()), 3))
        mesh = trimesh.Trimesh(vertices=vv, faces=faces, process=False)
    return big_shells(trimesh.Trimesh(vertices=mesh.vertices, faces=mesh.faces, process=True))


def simplified(mesh, tolerance):
    """Marching cubes gives a million tiny triangles; merge the flat ones so the file stays small. Any failure hands back the input."""
    try:
        man = as_manifold(mesh)
        if man.is_empty():
            return mesh
        slim = from_manifold(man.simplify(tolerance))
        return slim if len(slim.faces) and slim.is_watertight else mesh
    except Exception:
        return mesh


def thin_early(m, note=None, keep=450_000):
    """
    A generated model arrives with about two million triangles and ends as ~400 000 anyway (simplified() below). Thinning it
    right after the vertices are welded lets split, pymeshfix and the unions work on a fifth of the mesh: a texture-less
    57 MB model needed 73 s, mostly pymeshfix, before this (23 Nov 2026).
    A closed mesh is merged exactly (manifold3d, 0.012 mm like the final pass); one with open edges (a 0.1 mm gap) cannot
    be handed to manifold3d, so it is decimated by quadric error, which keeps the surface within a few hundredths of a mm
    and leaves the holes for pymeshfix. Any failure hands back the mesh as it came.
    """
    import numpy as np
    import trimesh
    if len(m.faces) <= keep * 1.3:
        return m
    came = len(m.faces)
    try:
        if m.is_watertight:
            w = m if m.is_winding_consistent else fix_winding_fast(m)
            man = as_manifold(w)
            if not man.is_empty():
                slim = from_manifold(man.simplify(0.012))
                if len(slim.faces) and slim.is_watertight:
                    if note is not None:
                        note["thinned_early"] = came
                    return slim
    except Exception:  # noqa: BLE001 - fall through to the decimation
        pass
    try:
        import fast_simplification
        v, f = fast_simplification.simplify(np.asarray(m.vertices, dtype=np.float32), np.asarray(m.faces, dtype=np.int32), target_reduction=1.0 - keep / float(came), agg=5)
        d = trimesh.Trimesh(np.asarray(v, dtype=np.float64), np.asarray(f), process=False)
        if len(d.faces) and abs(float(max(d.extents)) - float(max(m.extents))) <= 0.01 * float(max(m.extents)):
            if note is not None:
                note["decimated_early"] = came
            return d
    except Exception:  # noqa: BLE001 - the full mesh is slower but right
        pass
    return m


def big_shells(mesh):
    """Keep the real bodies; crumbs and closed bubbles inside the model (shells with negative volume) go."""
    import trimesh
    parts = mesh.split(only_watertight=False)
    if len(parts) <= 1:
        return mesh
    biggest = max(float(p.volume) if p.is_watertight else 0.0 for p in parts)
    keep = [p for p in parts if p.is_watertight and float(p.volume) >= 0.01 * biggest]
    if not keep or biggest <= 0:
        return mesh
    return keep[0] if len(keep) == 1 else trimesh.util.concatenate(keep)


def bust_cut(m, shift=0.0):
    """
    The sculptor's cut of bust_cut_along, with a second look for a whole figure. The shoulder line is taken from the
    lowest 40 % of the model, which is the chest of a bust but the LEGS of a standing figure: a figure caught in a
    step is deeper there than wide, the widths were then measured front to back, no neck was found and the figure
    went out whole as a "bust" (two of three busts from a face-only photo, 18 Nov 2026). A model that stays uncut and
    is clearly a standing figure (more than twice as tall as wide) is measured across the other axis too.
    """
    import numpy as np
    cut = bust_cut_along(m, None, shift)
    h = float(m.extents[2])
    if float(cut.extents[2]) < h - 0.01 or h < 2.0 * float(max(m.extents[0], m.extents[1])):
        return cut
    v = m.vertices
    low = v[v[:, 2] < float(m.bounds[0][2]) + 0.4 * h]
    return bust_cut_along(m, 1 - int(np.argmax(np.ptp(low[:, :2], axis=0))), shift)


def bust_cut_along(m, axis=None, shift=0.0):
    """
    A generated bust often runs down to the elbows. A sculptor cuts it flat across the chest, about one head below
    the chin. Going down from the top the outline widens to the head, narrows to the neck and widens to the shoulders;
    the neck is the narrowest slice BELOW the widest slice of the head (the crown is narrow too, and long hair can
    hide the neck altogether). Without a clear head-neck-shoulders shape the mesh is handed back untouched.

    `shift` (the customer's "height of the cut", -0.2 .. 0.2 of the model's height) moves the finished line: positive
    leaves more of the figure, negative cuts higher. It never goes above the chin (a quarter of a head under the neck
    or the shoulder line) nor down to the very bottom of the model.
    """
    import numpy as np
    z0, z1 = float(m.bounds[0][2]), float(m.bounds[1][2])
    h = z1 - z0
    v = m.vertices
    levels = np.linspace(z0 + 0.25 * h, z0 + 0.97 * h, 73)
    step = levels[1] - levels[0]
    layer = np.clip(((v[:, 2] - levels[0]) / step).astype(int), -1, len(levels))
    # measured along the shoulder line only: front to back a head is deeper than its neck is wide
    low = v[v[:, 2] < z0 + 0.4 * h]
    if axis is None:
        axis = int(np.argmax(np.ptp(low[:, :2], axis=0)))
    width = np.zeros(len(levels))
    for i in range(len(levels)):
        pts = v[layer == i]
        if len(pts) > 20:
            width[i] = float(np.ptp(pts[:, axis]))
    if (width <= 0).any():
        return m
    width = np.convolve(np.pad(width, 1, mode="edge"), np.ones(3) / 3, mode="valid")
    # walk down from the crown: wider and wider to the temples, then narrower to the neck, then out to the shoulders
    head = neck = None
    widest = narrowest = len(levels) - 1
    for i in range(len(levels) - 1, -1, -1):
        if head is None:
            if width[i] > width[widest]:
                widest = i
            elif width[i] < 0.92 * width[widest]:
                head, narrowest = widest, i
        else:
            if width[i] < width[narrowest]:
                narrowest = i
            elif width[i] > 1.15 * width[narrowest]:
                neck = narrowest
                break
    # two measures of the same thing, so every bust ends at the same place on the chest:
    #  - one head below the neck (needs a visible neck; long hair or a scarf hide it)
    #  - a good third of the crown-to-shoulder height below the shoulder line (always there)
    cuts = []
    by_neck = None
    if head is not None and neck is not None:
        span = float(width[:neck + 1].max()) if neck > 0 else 0.0
        if width[neck] <= 0.9 * width[head] and span >= 1.5 * width[neck]:
            by_neck = float(levels[neck]) - 0.92 * (z1 - float(levels[neck]))
            cuts.append(by_neck)
    # a bust that is short already has its shoulders in the lowest quarter, under the slices measured here: then the
    # widest slice measured is the hair, the "shoulder line" lands in the head and the chest is cut away under the
    # chin (a Meshy bust, 14 Nov 2026). Such a bust is left as it is.
    below = v[v[:, 2] < levels[0]]
    short = len(below) > 20 and float(np.ptp(below[:, axis])) > 1.15 * float(width.max())
    if not short and width.max() >= 1.3 * width[-8:].max():                 # clearly broader than the top of the head
        # the shoulder line is the top of the broad run that holds the widest slice. Not the highest broad slice of
        # all: hair standing out as wide as four fifths of the shoulders put the line into the head, and the bust
        # was cut under the chin (a portrait with wild hair, 14 Nov 2026).
        top = int(np.argmax(width))
        while top + 1 < len(levels) and width[top + 1] >= 0.8 * width.max():
            top += 1
        line = float(levels[top])
        cuts.append(line - 0.43 * (z1 - line))
    if not cuts:
        return m
    cut = float(np.mean(cuts))
    if (z1 - cut) < 0.45 * h and by_neck is not None and (z1 - by_neck) >= 0.12 * h:
        # a whole standing figure where a bust was asked for (the generator drew a body down to the shoes under a
        # chest-up photo, 15 Nov 2026, and the figure went out uncut as a "bust"): most of the height lies below the
        # shoulders, the broadest slice is at the elbows and the mean lands low. The neck is still where it is, so
        # the first measure alone is the sculptor's cut: one head below the neck (it was 1.3 while a short chest was still
        # drawn down; the owner wants the bust to end right under the shoulders, 18 Nov 2026).
        cut = float(levels[neck]) - 1.0 * (z1 - float(levels[neck]))
    elif (z1 - cut) < 0.45 * h and by_neck is None and h >= 2.0 * float(max(m.extents[0], m.extents[1])):
        # the same whole figure with long hair over the neck (18 Nov 2026): no neck to measure from, only the shoulder
        # line. 0.7 of the crown-to-shoulder height below the line is the same place on the chest.
        cut = line - 0.7 * (z1 - line)
    elif (z1 - cut) < 0.45 * h:
        return m
    if cut < z0 + 0.04 * h:
        return m
    if shift:
        # the reference is the neck when it was found, else the shoulder line; the chin is above both
        ref = float(levels[neck]) if neck is not None else (line if "line" in locals() else None)
        highest = max(ref - 0.25 * (z1 - ref), cut) if ref is not None else cut
        # a higher z is a higher cut: more figure (+) means a lower z
        cut = max(min(cut - float(shift) * h, highest), z0 + 0.04 * h)
    try:
        out_mesh = from_manifold(as_manifold(m).trim_by_plane([0, 0, 1], cut))
        return out_mesh if len(out_mesh.faces) and out_mesh.is_watertight else m
    except Exception:
        return m


def surface_grid(m, pitch, pad, seed=None):
    """
    Occupied voxels of a closed mesh, in seconds even for a million faces: points sampled densely over the surface are
    binned, the inside is filled. Returns (grid, origin); grid[i, j, k] covers origin + (i, j, k) * pitch.
    With a `seed` the same mesh gives the same grid every time; without one a voxel here and there differs.
    """
    import numpy as np
    import trimesh
    from scipy import ndimage
    origin = m.bounds[0] - pad * pitch
    shape = np.ceil((m.bounds[1] - origin) / pitch).astype(int) + pad + 1
    n = int(min(6_000_000, max(300_000, 8 * float(m.area) / (pitch * pitch))))
    pts, _ = trimesh.sample.sample_surface(m, n, seed=seed)
    idx = np.clip(((pts - origin) / pitch).astype(int), 0, shape - 1)
    grid = np.zeros(shape, dtype=bool)
    grid[idx[:, 0], idx[:, 1], idx[:, 2]] = True
    # sampling leaves pinholes and the fill would leak: fill the dilated shell, then take the dilation back
    full = ndimage.generate_binary_structure(3, 3)
    return ndimage.binary_erosion(ndimage.binary_fill_holes(ndimage.binary_dilation(grid, structure=full)), structure=full) | grid, origin


def trim_loose(m, target):
    """
    Strands of hair, a scarf end or a loose sleeve that stand away from the body need supports and break off.
    The body is what survives an opening (everything thicker than about 2.5 mm); everything within a couple of
    millimetres of that body is kept in full (glasses, ears, hair lying on the head, the whole face), and only
    thin material further away is cut off, by intersecting the mesh with that keep volume. Returns (mesh, removed share).
    """
    import numpy as np
    import trimesh
    from scipy import ndimage
    from skimage import measure

    pitch = max(0.25, float(max(m.extents)) / 260.0)
    r = max(1.2, 0.015 * target) / pitch                                   # half the thickness that counts as body
    reach = r + max(1.0, 0.012 * target) / pitch                            # how far from the body thin things may stand
    pad = int(reach) + 3
    solid, origin = surface_grid(m, pitch, pad)
    core = ndimage.distance_transform_edt(solid) > r
    if not core.any():
        return m, 0.0
    keep = ndimage.distance_transform_edt(~core) <= reach
    loose = solid & ~keep
    # glasses stand off the face by more than the reach too. They differ from hair: a frame is a HORIZONTAL piece in
    # front of the head, a strand hangs down. Loose pieces are labelled and the horizontal ones in front of the head
    # (top half, sector towards -Y; busts are turned that way) are kept.
    labels, count = ndimage.label(loose, structure=np.ones((3, 3, 3), dtype=bool))
    if count:
        zs = np.nonzero(solid.any(axis=(0, 1)))[0]
        z_chin = zs[int(0.5 * (len(zs) - 1))]
        head = solid[:, :, zs[int(0.7 * (len(zs) - 1))]:]
        cx, cy = (float(np.nonzero(head)[i].mean()) for i in (0, 1))
        ijk = np.argwhere(loose)
        lab = labels[ijk[:, 0], ijk[:, 1], ijk[:, 2]]
        size = np.bincount(lab, minlength=count + 1)
        mean = np.stack([np.bincount(lab, weights=ijk[:, i], minlength=count + 1) for i in range(3)], 1) / np.maximum(size, 1)[:, None]
        d = ijk - mean[lab]
        cov = np.stack([np.bincount(lab, weights=d[:, i] * d[:, j], minlength=count + 1) for i in range(3) for j in range(3)], 1).reshape(-1, 3, 3) / np.maximum(size, 1)[:, None, None]
        axis = np.linalg.eigh(cov)[1][:, :, 2]                                 # main direction of each piece
        horizontal = np.abs(axis[:, 2]) < 0.5
        in_front = (mean[:, 2] >= z_chin) & (cy - mean[:, 1] > 0) & (np.abs(mean[:, 0] - cx) < (cy - mean[:, 1]) * np.tan(np.radians(70)))
        spared = np.nonzero(horizontal & in_front & (size >= 20))[0]
        spared = spared[spared > 0]
        if len(spared):
            keep |= np.isin(labels, spared)
            loose = solid & ~keep
    share = float(loose.sum()) / float(solid.sum())
    if share < 0.0005:
        return m, 0.0
    field = ndimage.gaussian_filter(keep.astype(np.float32), 1.0)
    verts, faces, _, _ = measure.marching_cubes(field, level=0.5)
    hull = trimesh.Trimesh(verts * pitch + origin, faces[:, ::-1], process=True)
    if hull.volume < 0:
        hull.invert()
    # the keep volume only has to be right where it cuts; a coarse hull makes the boolean ten times faster
    cut = from_manifold(as_manifold(m) ^ as_manifold(hull).simplify(0.5 * pitch))
    if not len(cut.faces) or not cut.is_watertight or cut.volume < 0.5 * m.volume:
        return m, 0.0
    return cut, share


def mirror_axis(m):
    """
    The axis a head looks along, by its symmetry: a head is the same left and right and not front and back, so the
    upper half of the model mirrors onto itself across the left-right axis only. Returns the depth axis (0 = X, 1 = Y)
    or None when the two mirrors are about as good (a ball of hair, a hood).
    """
    import numpy as np
    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    pts = m.vertices[m.vertices[:, 2] > z0 + 0.5 * h]
    if len(pts) < 200:
        return None
    pitch = h / 60.0
    grid = set(map(tuple, np.round(pts / pitch).astype(int)))
    scores = []
    for axis in (0, 1):
        q = pts.copy()
        q[:, axis] = float(q[:, axis].min() + q[:, axis].max()) - q[:, axis]
        mirrored = set(map(tuple, np.round(q / pitch).astype(int)))
        scores.append(len(grid & mirrored) / max(1, len(grid | mirrored)))
    if abs(scores[0] - scores[1]) < 0.03:
        return None
    return 1 - int(np.argmax(scores))        # the head mirrors across the left-right axis; it looks along the other


def face_front(m, prior=0):
    """
    Busts do not always arrive looking at -Y. Returns the quarter turns about Z (0-3) that bring the face to -Y; `prior`
    when the shape gives no clear answer: the turns that suit the way the generator hands its models over (Tripo: 3,
    the face at +X; the job says so), 0 without one. A second bust with a bun and a hood had neither a clear mirror
    nor clear shoulders, and its name went to the side again (17 Nov 2026).

    Which axis the head looks along: the one it does not mirror across (mirror_axis), else the old rule that the
    shoulders are the wide axis. Which way along it: the head sits in front of the chest, or the face shows by its
    relief. Where neither says so and the head looks along X, the face is taken to be at +X: that is how the generator
    hands its models over (seven busts of seven, 14-16 Nov 2026), and a girl with a bun and a hood, whose shoulders
    were no wider than deep, kept her name on her side because the old rule gave up there (17 Nov 2026).
    """
    import numpy as np
    c, a = m.triangles_center, m.area_faces
    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    low = (c[:, 2] < z0 + 0.45 * h)
    top = (c[:, 2] > z0 + 0.62 * h)
    if low.sum() < 10 or top.sum() < 10:
        return prior
    depth_axis = mirror_axis(m)
    if depth_axis is None:
        spread = c[low][:, :2].max(0) - c[low][:, :2].min(0)
        if max(spread) < 1.25 * min(spread):
            return prior                                                  # no clear shoulder line either
        depth_axis = 0 if spread[1] > spread[0] else 1
    chest = np.average(c[low][:, depth_axis], weights=a[low])
    head = np.average(c[top][:, depth_axis], weights=a[top])
    offset = (1 if head > chest else -1) if abs(head - chest) >= 0.05 * h else 0
    # an upright head stands right above the chest; then the face gives itself away by its relief:
    # brows, nose, lips and chin make surfaces that look up and down, the back of a head falls straight
    relief = face_side(c, a, m.face_normals, z0, h, depth_axis)
    if depth_axis == 0:
        # the generator's own front, unless both signs of the shape say the opposite
        forward = -1 if offset == -1 and relief == -1 else 1
    else:
        forward = offset or relief
        if forward == 0:
            return prior
    # quarter turns counter-clockwise: +X -> 3 (to -Y), +Y -> 2, -X -> 1, -Y -> 0
    return {(0, 1): 3, (1, 1): 2, (0, -1): 1, (1, -1): 0}[(depth_axis, forward)]


def face_side(c, a, n, z0, h, axis):
    """+1 / -1: the side of the depth axis the face is on, judged by the relief of the middle strip of the head; 0 = unclear."""
    import numpy as np
    other = 1 - axis
    z1 = z0 + h
    levels = np.linspace(z0 + 0.3 * h, z0 + 0.97 * h, 60)
    width = np.zeros(len(levels) - 1)
    for i, (lo, hi) in enumerate(zip(levels[:-1], levels[1:])):
        row = c[(c[:, 2] >= lo) & (c[:, 2] < hi)]
        width[i] = float(np.ptp(row[:, other])) if len(row) > 20 else 0.0
    if (width <= 0).any():
        return 0
    head = len(width) - 25 + int(np.argmax(width[-25:]))
    first = max(0, head - 30)
    if head <= first:
        return 0
    neck = float(levels[first + int(np.argmin(width[first:head]))])
    tall = z1 - neck
    mid = float(c[:, other].min() + c[:, other].max()) / 2
    strip = (c[:, 2] > neck + 0.15 * tall) & (c[:, 2] < neck + 0.7 * tall) & (np.abs(c[:, other] - mid) < 0.22 * width[head])
    relief = []
    for sign in (1, -1):
        side = strip & (n[:, axis] * sign > 0.3)
        if side.sum() < 50:
            return 0
        relief.append(float(np.average(np.abs(n[side][:, 2]), weights=a[side])))
    if abs(relief[0] - relief[1]) < 0.02:
        return 0
    return 1 if relief[0] > relief[1] else -1


def seat_of(m):
    """
    Where the base has to reach: the lowest level at which the figure is really there. A hanging hand or a strand
    of hair below the chest must not decide it, otherwise the body floats above the base.
    Returns (z_seat, cx, cy, r) from the slice of the body just above that level.
    """
    import numpy as np
    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    z_seat = z0
    try:
        import manifold3d as M
        man = M.Manifold(M.Mesh(vert_properties=np.asarray(m.vertices, dtype=np.float32), tri_verts=np.asarray(m.faces, dtype=np.uint32)))
        levels = np.linspace(z0 + 0.003 * h, z0 + 0.35 * h, 48)
        areas = np.array([man.slice(float(z)).area() for z in levels])
        if areas.max() > 0:
            z_seat = float(levels[int(np.argmax(areas >= 0.5 * areas.max()))])
    except Exception:
        pass
    v = m.vertices
    band = v[(v[:, 2] >= z_seat) & (v[:, 2] <= z_seat + 0.10 * h)]
    if len(band) < 10:
        band = v[v[:, 2] <= z0 + 0.10 * h]
    cx, cy = float((band[:, 0].min() + band[:, 0].max()) / 2), float((band[:, 1].min() + band[:, 1].max()) / 2)
    r = float(np.percentile(np.hypot(band[:, 0] - cx, band[:, 1] - cy), 92)) * 1.08
    return z_seat, cx, cy, r


def bottom_seat(m):
    """
    Where a whole statuette stands (extras "seat": "bottom"; the trophy page's ready-made figures, a model of the customer's own, a
    figure made from words: docs/AX.md §8): on its own lowest plane, nothing of it sunk into the base the way the torn end of a
    generated chest is (seat_of). The base is centred under the whole figure, not under one foot of a runner, and its radius is
    what the part on the ground needs. Returns (z_seat, cx, cy, r) like seat_of.
    """
    import numpy as np
    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    v = m.vertices
    cx, cy = float((m.bounds[0][0] + m.bounds[1][0]) / 2), float((m.bounds[0][1] + m.bounds[1][1]) / 2)
    band = v[v[:, 2] <= z0 + 0.10 * h]
    r = float(np.percentile(np.hypot(band[:, 0] - cx, band[:, 1] - cy), 92)) * 1.08 if len(band) >= 10 else 0.25 * float(max(m.extents[0], m.extents[1]))
    return z0, cx, cy, r


# How far the base reaches into a statuette that stands on its own bottom (extras "seat": "bottom"). The owner, 13 Dec 2026: "na
# trofeji se mi zdají nohy příliš zabořené do podstavce": 0.8 % of the size (1 mm at 120 mm) is a sixth of a shoe. A flat sole
# joins the base at any depth, so the base reaches in only BOTTOM_OVERLAP of the size (BOTTOM_MIN_OVERLAP mm at least); a rounded
# bottom (a customer's own model, a ball) goes deeper in steps of 0.1 mm until the joint is BOTTOM_CONTACT of what the old depth
# gave, never deeper than the old depth.
BOTTOM_OVERLAP = 0.0025
BOTTOM_MIN_OVERLAP = 0.3
BOTTOM_CONTACT = 0.6


def bottom_overlap(m, target):
    """The depth (mm) the base reaches into a statuette on its own bottom: see BOTTOM_OVERLAP."""
    deepest = max(0.6, target * 0.008)
    overlap = min(deepest, max(BOTTOM_MIN_OVERLAP, BOTTOM_OVERLAP * target))
    try:
        if not m.is_watertight:
            raise ValueError("open_body")
        man = as_manifold(m)
        z0 = float(m.bounds[0][2])
        least = BOTTOM_CONTACT * float(man.slice(z0 + deepest).area())
        while overlap < deepest - 1e-6 and float(man.slice(z0 + overlap).area()) < least:
            overlap = min(deepest, overlap + 0.1)
    except Exception:  # noqa: BLE001 - an open body cannot be sliced: the old depth
        overlap = deepest
    return overlap


# A whole figure made of a photo (extras "seat": "feet", GenerateModel and PedestalChanger for kind "figure"; 9 Dec 2026, a sitting
# puppy with only the white tips of its paws above the base): the base reaches into the figure only as far as the pet's base does
# (pet_kind.stand, `sink`), enough to join a rounded paw or a shoe, far less than the 3.5 % that hides the generated chest of a bust.
# Where the joint is thinner than FEET_MIN_CONTACT x size squared (a single toe), it goes deeper in quarter steps, never past the
# old 3.5 %.
FEET_OVERLAP = 0.015
FEET_MIN_OVERLAP = 1.0
FEET_MIN_CONTACT = 0.05
# the oval base of a figure (9 Dec 2026, like the pet's, oval_axes): the long half axis at least this many times the short one
OVAL_LONG = 1.2


def feet_seat(m, target):
    """
    Where a whole figure from a photo stands (extras "seat": "feet"): on its lowest feet or paws. The centre and the radius are
    the ones the figure always had (seat_of, from the body just above its seat), so the base sits under the weight as before;
    only its top comes down to the lowest point of the figure, and the radius reaches every foot that touches the ground.
    seat_of stays for busts: their torn chest must not decide the seat, while a figure's lowest point is its feet (a puppy's
    paws are a tenth of its rump's section, seat_of put the base top at the rump and swallowed them).
    Returns (z_seat, cx, cy, r, overlap, contact_mm2, reach): `reach` is the least radius that holds the feet on the ground.
    """
    import numpy as np
    _, cx, cy, r = seat_of(m)
    z0 = float(m.bounds[0][2])
    overlap = max(FEET_MIN_OVERLAP, FEET_OVERLAP * target)
    deepest = max(2.0, target * 0.035)
    least = (FEET_MIN_CONTACT * target) ** 2
    try:
        if not m.is_watertight:
            raise ValueError("open_body")
        man = as_manifold(m)
        contact = float(man.slice(z0 + overlap).area())
        while contact < least and overlap < deepest - 1e-6:
            overlap = min(deepest, overlap + 0.25)
            contact = float(man.slice(z0 + overlap).area())
    except Exception:  # noqa: BLE001 - an open body cannot be sliced: the pet's joint as it is
        contact = 0.0
    v = m.vertices
    ground = v[v[:, 2] <= z0 + overlap]
    # every foot on the ground stands on the base, with a rim (a foot outside the circle would hang beside it)
    reach = float(np.hypot(ground[:, 0] - cx, ground[:, 1] - cy).max()) + max(1.5, 0.02 * target) if len(ground) else 0.0
    return z0, cx, cy, r, overlap, contact, reach


def oval_axes(m, cx, cy, least, target):
    """
    The half axes (along X, along Y) of a figure's oval base (pedestal "oval", 9 Dec 2026). Like the pet's oval (pet_kind.stand)
    it follows what stands on the ground, not a circle round the figure: the oval holds every foot in the lowest 12 % of the
    figure, with the pet's rim (4 % of the size, 2.5 mm at least). Neither is shorter than `least`, the half side the
    stability rule asks of any base (the reach of the centre of mass plus its margin, and 0.195 x the height, see the plinth's
    `stab_side`), so the oval holds the figure as the round base does. The long axis lies along the wider footprint (X, across the
    front, when the two are within 10 %: then the wider side of the whole figure decides) and is 1.2 times the short one at least,
    so the base reads as an oval.
    """
    import numpy as np
    v = m.vertices
    low = v[v[:, 2] <= float(m.bounds[0][2]) + 0.12 * float(m.extents[2])]
    rim = max(2.5, 0.04 * target)
    if len(low):
        # the oval through the feet farthest out: an oval only as wide and as deep as the feet would cut the corners of their box
        # (four paws at the corners stood half outside it), so it grows by the factor that brings every foot inside, then the rim
        dx, dy = np.abs(low[:, 0] - cx), np.abs(low[:, 1] - cy)
        a0, b0 = max(float(dx.max()), 1.0), max(float(dy.max()), 1.0)
        grow = max(1.0, float(np.sqrt((dx / a0) ** 2 + (dy / b0) ** 2).max()))
        rx, ry = grow * a0 + rim, grow * b0 + rim
    else:
        rx = ry = 0.0
    if max(rx, ry) > 1.1 * max(min(rx, ry), 1e-6):
        along_y = ry > rx
    else:
        along_y = float(m.extents[1]) > 1.1 * float(m.extents[0])
    short = max(float(least), ry if not along_y else rx)
    long = max(float(least), rx if not along_y else ry, OVAL_LONG * short)
    return (short, long) if along_y else (long, short)


def perimeter(cs):
    """Length of all outlines of a cross-section."""
    import numpy as np
    total = 0.0
    for poly in cs.to_polygons():
        p = np.asarray(poly, dtype=np.float64)
        total += float(np.linalg.norm(np.roll(p, -1, axis=0) - p, axis=1).sum())
    return total


def clean_level(m, z_from, target):
    """
    Generated meshes end in a torn edge: the generator stops the skin at the elbows wherever it likes and the rebuild
    closes it, so the lowest millimetres of the body are full of notches and slivers. A cut through that zone leaves
    an edge like torn paper. Slice by slice from `z_from` up, the outline is compared with itself smoothed (notches
    narrower than 2 mm filled, spikes narrower than 2 mm shaved off); the mean depth of what changes is the roughness
    of the slice. The cut goes half a millimetre above the lowest slice from which two millimetres of slices are
    smooth. Sizes are for an 80 mm model and scale with it. Never more than 8 % of the height: a model that is rough
    all the way up is detailed, not torn, and keeps its bottom.
    """
    import numpy as np
    import manifold3d as M
    z0, h = float(z_from), float(m.bounds[1][2]) - float(z_from)
    k = target / 80.0
    step, window, cap = 0.25 * k, 2.0 * k, 0.08 * h
    limit_rough, limit_spike, radius = 0.06 * k, 0.03 * k, 1.0 * k
    man = as_manifold(m)
    levels = np.arange(z0 + 0.05 * k, z0 + cap + window + step, step)
    rough, spike = [], []
    for z in levels:
        cs = man.slice(float(z))
        a = cs.area()
        if a <= 0:
            rough.append(0.0)
            spike.append(0.0)
            continue
        opened = cs.offset(-radius, M.JoinType.Round).offset(radius, M.JoinType.Round)
        closed = cs.offset(radius, M.JoinType.Round).offset(-radius, M.JoinType.Round)
        p = max(perimeter(closed), 1e-9)
        rough.append((closed.area() - opened.area()) / p)
        spike.append((a - opened.area()) / p)
    n = max(1, int(round(window / step)))
    for i in range(len(levels) - n + 1):
        if levels[i] - z0 > cap:
            break
        if max(rough[i:i + n]) <= limit_rough and max(spike[i:i + n]) <= limit_spike:
            return z0 if i == 0 else float(levels[i]) + 0.5 * k
    return z0


def centroid_of(cs):
    """Centre of area of a cross-section (holes count against)."""
    import numpy as np
    area, sx, sy = 0.0, 0.0, 0.0
    for poly in cs.to_polygons():
        p = np.asarray(poly, dtype=np.float64)
        q = np.roll(p, -1, axis=0)
        cross = p[:, 0] * q[:, 1] - q[:, 0] * p[:, 1]
        area += cross.sum() / 2.0
        sx += ((p[:, 0] + q[:, 0]) * cross).sum() / 6.0
        sy += ((p[:, 1] + q[:, 1]) * cross).sum() / 6.0
    if abs(area) < 1e-9:
        b = cs.bounds()
        return float(b[0] + b[2]) / 2, float(b[1] + b[3]) / 2
    return float(sx / area), float(sy / area)


def nearest_inside(region, x, y):
    """The point of `region` nearest to (x, y): the point itself when it lies inside, else the nearest point of the outline. None when the region is empty."""
    import numpy as np
    import manifold3d as M
    if region is None or region.is_empty() or region.area() <= 0:
        return None
    probe = M.CrossSection.circle(0.05, 12).translate([float(x), float(y)])
    if (region ^ probe).area() > 0:
        return float(x), float(y)
    best, best_d = None, None
    for poly in region.to_polygons():
        p = np.asarray(poly, dtype=np.float64)
        e = np.roll(p, -1, axis=0) - p
        t = np.clip(((x - p[:, 0]) * e[:, 0] + (y - p[:, 1]) * e[:, 1]) / np.maximum((e ** 2).sum(axis=1), 1e-12), 0.0, 1.0)
        foot = p + e * t[:, None]
        d = np.hypot(foot[:, 0] - x, foot[:, 1] - y)
        i = int(np.argmin(d))
        if best_d is None or d[i] < best_d:
            best, best_d = foot[i], float(d[i])
    return float(best[0]), float(best[1])


def room_for(body, levels, reach):
    """
    Where the axis of a round part of radius `reach` (its margin included) can stand so that the part lies inside the
    body at every one of `levels`: the body's sections there, each shrunk by `reach`, intersected. Empty when it fits nowhere.
    """
    import manifold3d as M
    room = None
    for z in levels:
        sec = body.slice(float(z))
        if sec.area() <= 0:
            return M.CrossSection()
        inner = sec.offset(-float(reach), M.JoinType.Round)
        room = inner if room is None else (room ^ inner)
        if room.is_empty():
            break
    return room


def without_pedestal(m):
    """Older generated files carry their base as a separate closed part standing on the bed; take it away again."""
    import trimesh
    parts = m.split(only_watertight=False)
    rest = [p for p in parts if not (p.is_watertight and abs(float(p.bounds[0][2]) - float(m.bounds[0][2])) < 0.05 and float(p.extents[2]) < 0.4 * float(m.extents[2]) and len(p.faces) < 20000)]
    if len(rest) == len(parts) or not rest:
        raise ValueError("no_separate_pedestal")
    return trimesh.util.concatenate(rest)


# The raised names of the last base made (pedestal_mesh, classic_foot, pet_kind.stand): what face_parts() needs to find
# their triangles in the finished model. Each is the outline of the letters (polygons grown by 0.1 mm) in the text's
# own plane, the 4x4 matrix from the text's coordinates (x, y in the plane, z along the extrusion) into the model's,
# and the extrusion's range in z.
NAME_OUTLINES = []

# The steps of the last pet base (pet_kind.stand: a block under paws that stood higher in the photo): they are the base,
# so face_parts() gives them its colour. Each is the outline from above (grown by 0.1 mm) and the height of its top.
RISER_OUTLINES = []


def _name_lists(name="NAME_OUTLINES"):
    """NAME_OUTLINES (or another such list) of this script and of its copy imported as `mesh_tool` (pet_kind imports it: another module object)."""
    lists = [globals()[name]]
    other = sys.modules.get("mesh_tool")
    if other is not None and getattr(other, name, None) is not None and getattr(other, name) is not lists[0]:
        lists.append(getattr(other, name))
    return lists


def clear_names():
    for names in _name_lists() + _name_lists("RISER_OUTLINES"):
        names.clear()


def _mx(*steps):
    """A 4x4 matrix of steps applied right to left: ("t", [x, y, z]) a move, ("x" | "z", degrees) a turn about that axis."""
    import numpy as np
    out = np.eye(4)
    for kind, v in steps:
        m = np.eye(4)
        if kind == "t":
            m[:3, 3] = v
        else:
            a = np.radians(float(v))
            c, s_ = np.cos(a), np.sin(a)
            if kind == "x":
                m[1:3, 1:3] = [[c, -s_], [s_, c]]
            else:
                m[0:2, 0:2] = [[c, -s_], [s_, c]]
        out = out @ m
    return out


def name_outline(cs, A, z0, z1, wall=None):
    """
    Notes a raised name for face_parts(): `cs` its outline as it was extruded from z0 to z1, A its placement (see _mx); `wall`
    (when given) the z of the face the letters stand out of (a trophy's letters sit half sunk in it).
    """
    import numpy as np
    import manifold3d as M
    rings = [np.asarray(p, dtype=np.float64) for p in cs.offset(0.1, M.JoinType.Round).to_polygons() if len(p) >= 3]
    if rings:
        NAME_OUTLINES.append(dict({"rings": rings, "inv": np.linalg.inv(np.asarray(A, dtype=np.float64)), "z0": float(z0), "z1": float(z1)},
                                  **({"wall": float(wall)} if wall is not None else {})))


def inside_rings(pts, rings):
    """Even-odd test of 2D points against all the rings at once (holes of letters included)."""
    import numpy as np
    inside = np.zeros(len(pts), dtype=bool)
    x, y = pts[:, 0][:, None], pts[:, 1][:, None]
    for ring in rings:
        a, b = ring, np.roll(ring, -1, axis=0)
        ay, by, ax, bx = a[:, 1][None, :], b[:, 1][None, :], a[:, 0][None, :], b[:, 0][None, :]
        crosses = (ay > y) != (by > y)
        with np.errstate(divide="ignore", invalid="ignore"):
            xi = ax + (y - ay) * (bx - ax) / (by - ay)
        inside ^= (np.count_nonzero(crosses & (x < xi), axis=1) % 2).astype(bool)
    return inside


def riser_outline(cs, top):
    """Notes a step of a pet base for face_parts(): `cs` its outline from above, `top` the height of its top."""
    import numpy as np
    import manifold3d as M
    rings = [np.asarray(p, dtype=np.float64) for p in cs.offset(0.1, M.JoinType.Round).to_polygons() if len(p) >= 3]
    if rings:
        RISER_OUTLINES.append({"rings": rings, "top": float(top)})


def face_parts(m, top):
    """
    What every triangle of the finished model is, for printing it in colours without the colouring tool (Roman, 24 Nov
    2026: a dark base, a light figure, the name in a third colour): 0 the figure, 1 the base (at or under its top `top`),
    2 the raised name on it (NAME_OUTLINES). One byte per triangle, in the order of the faces.
    """
    import numpy as np
    c = m.triangles_center
    st = np.zeros(len(m.faces), dtype=np.uint8)
    st[c[:, 2] <= float(top) + 0.05] = 1
    for r in [r for risers in _name_lists("RISER_OUTLINES") for r in risers]:
        cand = np.where((st == 0) & (c[:, 2] <= r["top"] + 0.05))[0]
        if len(cand):
            st[cand[inside_rings(c[cand, :2], r["rings"])]] = 1
    for n in [n for names in _name_lists() for n in names]:
        if "bend" in n:
            # a name wrapped round a cylinder: unrolled, the arc from the front is x, the height y, the way out of the wall z
            bx, by, br, bz = n["bend"]
            turn = float(n.get("turn", 0.0))
            # the radius the arc was laid out at (the warp's x / radius): the wall's, not the letters' inner face; unrolled at the
            # inner face's radius instead the ends of a long line came out shifted towards its middle, a part of the end letters
            # black and a strip of the wall beside them gold (the owner's round plinth, 6 Dec 2026)
            ar = float(n.get("arc_r", br))

            def round_axis(px, py, turn=turn):
                # the angle from the middle of the name (the front, or `turn` round the axis from it), within -pi..pi
                return (np.arctan2(px, -py) - turn + np.pi) % (2 * np.pi) - np.pi

            dx, dy = c[:, 0] - bx, c[:, 1] - by
            local = np.stack([round_axis(dx, dy) * ar, c[:, 2] - bz, np.hypot(dx, dy) - br], 1)
        else:
            local = c @ n["inv"][:3, :3].T + n["inv"][:3, 3]
        cand = np.where((local[:, 2] >= n["z0"] - 0.05) & (local[:, 2] <= n["z1"] + 0.15))[0]
        if len(cand):
            hit = inside_rings(local[cand, :2], n["rings"])
            if "bend" in n and hit.any():
                # long slivers of the cylinder's wall beside a letter have their centre on the letter's edge (gold streaks on the
                # black wall, 3 Dec 2026): a triangle at the wall's own radius is a letter's only when it lies in the outline
                # towards its corners too (the sides and the faces of the letters stand further out and go by their centre).
                # "Near the wall" is under the middle between the wall (`wall`: the letters stand half sunk into it) and their face
                low = 0.5 * (float(n["wall"]) + n["z1"]) if "wall" in n else 0.5 * (n["z0"] + n["z1"])
                at = np.where(hit & (local[cand, 2] < low))[0]
                tri, mid = np.asarray(m.triangles)[cand[at]], c[cand[at]]
                for k in range(3):
                    q = 0.5 * (tri[:, k, :] + mid)
                    qx, qy = q[:, 0] - bx, q[:, 1] - by
                    hit[at[~inside_rings(np.stack([round_axis(qx, qy) * ar, q[:, 2] - bz], 1), n["rings"])]] = False
            if "wall" in n and hit.any():
                # what lies at the wall and faces out of it is the wall: inside a letter's outline the wall is gone (the letter
                # stands sunk into it), so such a triangle is only ever a crumb beside a letter's edge, within the outline's 0.1 mm.
                # The letter's own sides face along the wall and its face lies at z1: the colour changes exactly at the wall
                low = 0.5 * (float(n["wall"]) + n["z1"])
                at = np.where(hit & (local[cand, 2] < low))[0]
                nrm = np.asarray(m.face_normals)[cand[at]]
                if "bend" in n:
                    rad = c[cand[at], :2] - [bx, by]
                    out = np.abs((nrm[:, :2] * rad).sum(1)) / np.maximum(np.hypot(rad[:, 0], rad[:, 1]), 1e-9)
                else:
                    ax = n["inv"][2, :3]
                    out = np.abs(nrm @ ax) / max(float(np.linalg.norm(ax)), 1e-12)
                hit[at[out > 0.9]] = False
            st[cand[hit]] = 2
    return st


def safe_parts(m, top):
    """face_parts(), or None when it fails: the parts are an extra, the model itself must never be lost to them."""
    try:
        return face_parts(m, top)
    except Exception:  # noqa: BLE001
        return None


# the least a trophy's plinth is against the figure's whole footprint, each way
TROPHY_PLINTH_SHARE = 0.6
# a square plinth stays square while its two sides are within this of each other
TROPHY_SQUARE_WITHIN = 1.5
# the least side of a trophy's plinth against the height of its figure
TROPHY_MIN_SIDE = 0.25


# the bases that carry the two lines only under a trophy and are built by lettered_plinth() (docs/AX.md §12): a round plinth with a
# flat plate on its front, a hexagon with a flat face to the front, a column with the lines wrapped round its shaft
TROPHY_LETTERED = ("round_plate", "hexagon", "column")
# the widest face (mm) the lettering of each may ask for; TrophySeries::FACE_MAX in the app says the same
TROPHY_FACE_MAX = {"round_plate": 91.0, "hexagon": 65.0, "column": 130.0}
# the least height (mm) at which each has room for two lines of 3 mm capitals; TrophyMaker::MIN_HEIGHT in the app says the same
TROPHY_MIN_H = {"round_plate": 14.0, "hexagon": 14.0, "column": 22.0}
# the flat plate of the round plinth: its width against the diameter at the most (a chord), and how far its face stands
# out of the cylinder at its middle
ROUND_PLATE_CHORD = 0.7
ROUND_PLATE_PROUD = 1.8

# The lettering of a trophy's base (the owner, 6 Dec 2026: "vystouplé nápisy zapustit na polovinu proti dnešku"): a letter keeps
# its thickness (1.2 mm on the round, the plate, the hexagon and the column, 1 mm on the square one and the plaque under a trophy),
# but only this share of it stands out of its face; the rest sits in the base (with the small overlap that makes the union
# clean). The plate of round_plate and the names of other bases (a statue's plaque without a trophy, a pet's base) are not changed.
TROPHY_LETTER_OUT = 0.5


def trophy_plinth(kind, extras):
    """
    Whether this base is a plinth with room for two lines: the plaque always; under a trophy (docs/AX.md §8) the square one (a flat
    front face) and the round one too (the lines wrapped round the front of the cylinder).
    """
    return kind == "plaque" or (kind in ("square", "round") + TROPHY_LETTERED and bool((extras or {}).get("trophy")))


# the part of a round plinth's circumference that reads from the front: the lines of a trophy are wrapped over this arc
ROUND_ARC_DEG = 120.0

# the other sides of a trophy's base that may carry two lines of their own (extras "sides": {"back": [line, line], "left": …,
# "right": …}; the owner, 5 Dec 2026: the place on the front, the club on the back). Left and right are as the viewer of the
# front sees them (left = -X). A round base, the hexagon and the column have a back only; TrophyMaker::SIDES says the same.
TROPHY_SIDES = {"square": ("back", "left", "right"), "plaque": ("back", "left", "right"), "round": ("back",), "round_plate": ("back",),
                "hexagon": ("back",), "column": ("back",)}
SIDE_TURN_DEG = {"back": 180.0, "right": 90.0, "left": -90.0}


# the placing of a series piece on the front (extras "place"; the owner, 6 Dec 2026: "umístění by mělo být vpředu"): the big first
# line, the name and the second line under it. The three lines share the waist the lettering stands on (the zone between the
# foot and the cap: 0.66 of the height on the square and the round plinth, 0.70 on the plate, 0.68 on the hexagon's face, the
# straight part of the column's shaft) in these parts of it, the placing the largest. A capital is 0.72 of its band.
FRONT3_BANDS = (0.385, 0.335, 0.28)
# The least height (mm of the finished file) of a base whose front carries the three lines (the owner, 6 Dec 2026: the name stays
# big): a zone of FRONT3_ZONE_MM, which sets the placing at 8 mm capitals, the name at 7 and the second line at 5 to 5.8 (on the
# plate, the hexagon and the column a line is kept inside its band with its accents and tails: a second line with both,
# "kapitán", at 5; a narrow face narrows a long line, as it always did). TrophyMaker::MIN_HEIGHT_PLACED in the app says the same
# heights (a test keeps them equal); the app gives the whole series that height when any of its pieces carries the three lines
# (series_placed), the engine grows a base with three lines to it on the automatic height. The column's zone is its shaft: the
# height less the plinth and mouldings (0.28), the capital (at most 5 mm) and its slab (0.07): 0.65 of it less 5.8 mm.
# docs/AX.md §18.2.
FRONT3_ZONE_MM = 29.0
FRONT3_MIN_H = {"square": 44.0, "plaque": 44.0, "round": 44.0, "round_plate": 42.0, "hexagon": 43.0, "column": 54.0}


def front_lines(extras):
    """
    The lines of a base's front, top to bottom: the name and the second line as always; a trophy's placing (extras "place") goes
    before them as the big first line. Without a placing this is the list the front always had.
    """
    e = extras or {}
    place = str(e.get("place", "")).strip()[:24] if e.get("trophy") else ""
    return [t for t in (place, str(e.get("name", "")).strip()[:24], str(e.get("dedication", "")).strip()[:40]) if t]


def front3_bands(zone, least):
    """
    The heights of the three bands of a front with a placing: FRONT3_BANDS of the zone the lettering stands on, none under `least`
    (the band of a 3 mm capital), all three inside `zone`; the caller has made the base tall enough for them (FRONT3_MIN_H).
    """
    bands = [max(least, s * zone) for s in FRONT3_BANDS]
    over = sum(bands) - zone
    if over > 0:
        # every band gives up a share of what it has over the least, the big one the most: none goes under the least while the
        # zone holds three of them (it always does on a base of FRONT3_MIN_H), the order of the sizes stays
        spare = sum(b - least for b in bands)
        k = max(0.0, 1.0 - over / spare) if spare > 0 else 0.0
        bands = [least + (b - least) * k for b in bands]
        if sum(bands) > zone:
            bands = [b * zone / sum(bands) for b in bands]
    return bands


def side_lines(kind, extras):
    """The lines asked for on the other sides of this trophy base: {side: [line, …]} of the sides it has, without the empty ones."""
    sides = (extras or {}).get("sides")
    out = {}
    if not (isinstance(sides, dict) and (extras or {}).get("trophy")):
        return out
    for side in TROPHY_SIDES.get(kind, ()):
        raw = sides.get(side)
        raw = raw if isinstance(raw, (list, tuple)) else []
        lines = [t for t in (str(raw[0] if len(raw) > 0 else "").strip()[:24], str(raw[1] if len(raw) > 1 else "").strip()[:40]) if t]
        if lines:
            out[side] = lines
    return out


def letter_sides(M, S, solid, kind, extras, note, faces, ped_h, zone, cx, cy, zt, proud=1.2):
    """
    The lettering of the other sides of a trophy's base (side_lines), raised like the front's and of the same part (face_parts 2).
    `faces` says what each side is: ("flat", distance of the face from the axis, its width) or ("bent", radius of the wall, the
    arc a line may take); `zone` the heights (z_lo, z_hi) between the foot and the cap of the solid, which stands on z = 0;
    `zt` where that z = 0 is in the model. One line is set large, of two the first is the big one. A line is narrowed to its face;
    one whose capitals would then be under the least printable (pet_kind.MIN_CAP) is not set at all and its side is named in
    note["sides_refused"] with the width of the face: the caller refuses the trophy and says so. `proud` is how far (mm) the
    letters stand out of their face: what the front's do on the same base. Returns the solid.
    """
    import math
    import os
    import numpy as np
    import pet_kind

    asked = side_lines(kind, extras)
    font = extras.get("font")
    if not (asked and font and os.path.isfile(font)):
        return solid
    u = float(extras.get("unit") or 1.0)
    u = u if 0.2 <= u <= 5.0 else 1.0
    cap_least = pet_kind.MIN_CAP / u
    least = 1.58 * cap_least
    z_lo, z_hi = zone
    room = z_hi - z_lo
    raise_mm, sunk = float(proud) / u, 0.2 / u
    # the part of the letter's thickness that sits in the wall (TROPHY_LETTER_OUT): it stands raise_mm - deep out of its face
    deep = (1.0 - TROPHY_LETTER_OUT) * raise_mm
    for side, lines in asked.items():
        if side not in faces:
            continue
        shape, reach, width = faces[side]
        limit = 0.86 * width if shape == "flat" else width
        turn = SIDE_TURN_DEG[side]
        try:
            if len(lines) == 1:
                bands = [min(0.66 * ped_h, room)]
            else:
                small = max(least, min(0.24 * ped_h, 0.38 * room))
                bands = [max(least, min(0.42 * ped_h, room - small)), small]
            if sum(bands) > room:
                bands = [b * room / sum(bands) for b in bands]
            y_top = z_hi - max(0.0, room - sum(bands)) / 2
            made, caps, widths, small_line = [], [], [], False
            for line, band in zip(lines, bands):
                cap = band * 0.72
                cs, info = S.text(M, [line], font, cap)
                tw, th = S.size(cs)
                if tw > limit:
                    cap *= limit / tw
                    cs = S.fit(cs, width_mm=limit)
                    tw, th = S.size(cs)
                if th > 0.9 * band:
                    cap *= 0.9 * band / th
                    cs = S.fit(cs, height_mm=0.9 * band)
                    tw, th = S.size(cs)
                small_line = small_line or cap * u < pet_kind.MIN_CAP - 0.05
                x0, y0, _, _ = cs.bounds()
                y_top -= band
                made.append((cs.translate([-x0 - tw / 2, -y0]), y_top + (band - th) / 2))
                caps.append(round(float(cap * u), 1))
                widths.append(round(float(tw * u), 1))
                if info.get("missing_chars"):
                    note["missing_chars"] = sorted(set(note.get("missing_chars", [])) | set(info["missing_chars"]))
            face_mm = round(float((width if shape == "flat" else width / 0.86) * u), 1)
            if small_line:
                note.setdefault("sides_refused", {})[side] = face_mm
                continue
            for centred, y_at in made:
                if shape == "flat":
                    # as on the front: up stays up, the extrusion points out of the face, `deep` and 0.2 mm sit inside it; then the
                    # whole is turned round the axis to its side
                    solid = solid + centred.extrude(raise_mm + sunk).rotate([90, 0, 0]).translate([0, -reach + sunk + deep, y_at]).rotate([0, 0, turn])
                    name_outline(centred, _mx(("t", [cx, cy, zt]), ("z", turn), ("t", [0, -reach + sunk + deep, y_at]), ("x", 90)), 0.0, raise_mm + sunk,
                                 wall=sunk + deep)
                else:
                    phi = math.radians(turn)

                    def bend(v, y_at=y_at, phi=phi, reach=reach):
                        ang, rho = v[0] / reach + phi, reach - 2 * sunk - deep + v[2]
                        return [rho * np.sin(ang), -rho * np.cos(ang), v[1] + y_at]

                    solid = solid + centred.extrude(raise_mm + 2 * sunk).refine_to_length(1.0 / u).warp(bend)
                    bent_name_outline(centred, cx, cy, reach - 2 * sunk - deep, zt + y_at, 0.0, raise_mm + 2 * sunk, phi, arc_r=reach, wall=2 * sunk + deep)
            note.setdefault("sides", {})[side] = {"cap_mm": caps, "width_mm": widths, "face_mm": face_mm, "wrapped": shape == "bent"}
        except Exception as e:  # noqa: BLE001 - a side that cannot be set must never lose the customer their model
            note.setdefault("sides_error", {})[side] = str(e)[:120]
    return solid


def bent_name_outline(cs, cx, cy, r, z_base, z0, z1, turn=0.0, arc_r=None, wall=None):
    """
    Notes a name wrapped round a cylinder for face_parts(): `cs` its flat outline (x along the arc from the front, y up from
    `z_base`), the cylinder's axis at (cx, cy) and the radius `r` at which the outline's plane lies; raised from z0 to z1 outwards.
    `turn` (radians) is how far round the axis from the front the middle of the name is (pi = the back). `arc_r` is the radius
    the warp laid x out at (angle = x / arc_r; r when not given), `wall` how far out of `r` the wall the letters stand on is.
    """
    import numpy as np
    import manifold3d as M
    rings = [np.asarray(p, dtype=np.float64) for p in cs.offset(0.1, M.JoinType.Round).to_polygons() if len(p) >= 3]
    if rings:
        NAME_OUTLINES.append(dict({"rings": rings, "bend": [float(cx), float(cy), float(r), float(z_base)], "z0": float(z0), "z1": float(z1)},
                                  **({"turn": float(turn)} if turn else {}), **({"arc_r": float(arc_r)} if arc_r else {}),
                                  **({"wall": float(wall)} if wall is not None else {})))


def lettered_plinth(M, S, kind, cx, cy, r, ped_h, overlap, extras, z_top, note):
    """
    A trophy's base of TROPHY_LETTERED with the name and the second line on it (docs/AX.md §12); returns the solid standing on z = 0,
    its top `overlap` inside the figure. `z_top` is where that top is in the model (for the colour parts of the letters).

      round_plate  the turned round plinth with a flat plate on its front: a chord of the cylinder standing ROUND_PLATE_PROUD out of
                   it at its middle, from the bed up to under the cap (no overhang), the lines raised on it like on the square plinth
      hexagon      a plinth with a foot and a cap, a flat face to the front (-Y), the lines raised on that face
      column       a turned column (plinth, mouldings, a straight shaft, a capital) with the lines wrapped round the front of the
                   shaft over ROUND_ARC_DEG, like on the round plinth

    The size follows what stands on it and the stability like the round plinth (contact_r, figure_xy, plinth_min); the face grows
    for the lettering: for `plaque_w`, and by itself as far as every line needs at the least capital height (pet_kind.MIN_CAP),
    up to TROPHY_FACE_MAX.

    Every size here that is said in millimetres (the capitals, the faces, the plate, the raise of the letters) is a millimetre of the
    finished file: extras "unit" is how many of them one unit of the model is (a cup wider than it is tall is scaled up by a
    quarter after its base is made), and what the note says in `_mm` is in them too.
    """
    import math
    import os
    import numpy as np
    import pet_kind

    zt = float(z_top) - (ped_h + overlap)
    arc = math.radians(ROUND_ARC_DEG)
    u = float(extras.get("unit") or 1.0)
    u = u if 0.2 <= u <= 5.0 else 1.0
    cap_least = pet_kind.MIN_CAP / u
    R = float(extras["contact_r"]) if float(extras.get("contact_r") or 0) > 0 else r * 1.05
    fig = extras.get("figure_xy")
    if isinstance(fig, (list, tuple)) and len(fig) == 2:
        R = max(R, 0.5 * TROPHY_PLINTH_SHARE * max(float(fig[0]), float(fig[1])), 0.5 * float(extras.get("plinth_min") or 0))
    # the name and the second line; a piece's placing before them (front_lines)
    lines = front_lines(extras)
    font = extras.get("font")
    if not (lines and font and os.path.isfile(font)):
        lines = []
    need = 0.0
    try:
        # the face every line needs at the least capital height: the base grows for it without being asked
        for line in lines:
            need = max(need, float(S.size(S.text(M, [line], font, cap_least)[0])[0]) / 0.86)
        # and the lines of the back: its face (or arc) is the front's
        for line in (side_lines(kind, extras).get("back", []) if font and os.path.isfile(font) else []):
            need = max(need, float(S.size(S.text(M, [line], font, cap_least)[0])[0]) / 0.86)
    except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
        note["text_error"] = str(e)[:120]
        lines = []
    want = min(TROPHY_FACE_MAX[kind], max(float(extras.get("plaque_w") or 0), need * u)) / u

    front = None                # the flat face the lines stand on: its y
    if kind == "round_plate":
        R = max(R, want / (2 * ROUND_PLATE_CHORD))
        face = min(2 * ROUND_PLATE_CHORD * R, max(want, 0.6 * 2 * ROUND_PLATE_CHORD * R))
        note["plinth_xy"] = [2 * float(R), 2 * float(R)]
        solid, _, _ = pet_kind._profiled(M, M.CrossSection.circle(R, 128), ped_h, True)
        solid = solid + M.Manifold.cylinder(overlap + 0.01, R, R, 128).translate([0, 0, ped_h - 0.01])
        # the plate: a flat tablet from the bed (nothing hangs in the air) to under the cap, its upper corners rounded
        top = 0.87 * ped_h
        rad = min(2.0 / u, 0.12 * top)
        proud = ROUND_PLATE_PROUD / u
        deep = proud + R - math.sqrt(max(0.0, R * R - 0.25 * face * face)) + 1.0
        tablet = S.rounded_rect(M, face, top + 2 * rad, rad).translate([-face / 2, -2 * rad]) ^ M.CrossSection.square([face, top]).translate([-face / 2, 0])
        front = -(R + proud)
        solid = solid + tablet.extrude(deep).rotate([90, 0, 0]).translate([0, front + deep, 0])
        z_lo, z_hi = 0.12 * ped_h, 0.82 * ped_h
        note["plate_mm"] = [round(float(face * u), 1), round(float(top * u), 1), ROUND_PLATE_PROUD]
    elif kind == "hexagon":
        side = max(R / math.cos(math.pi / 6), want)         # the side of a regular hexagon is its circumradius; the face is one side
        apothem = side * math.cos(math.pi / 6)
        a = np.linspace(0, 2 * np.pi, 6, endpoint=False)    # corners to the left and the right: flat faces look to the front and the back
        outline = M.CrossSection([np.stack([side * np.cos(a), side * np.sin(a)], 1)]).offset(-1.5 / u, M.JoinType.Round).offset(1.5 / u, M.JoinType.Round, 2.0, 48)
        face = side
        note["plinth_xy"] = [2 * float(side), 2 * float(apothem)]
        solid, _, _ = pet_kind._profiled(M, outline, ped_h, True)
        solid = solid + outline.extrude(overlap + 0.01).translate([0, 0, ped_h - 0.01])
        front = -apothem
        z_lo, z_hi = 0.18 * ped_h, 0.86 * ped_h
    else:
        # a column as it is turned on a lathe (the figure page's own, a little sturdier): a plinth, a convex moulding, a cove into a
        # straight shaft (the lines are wrapped on it), a capital that flares at 45 degrees under a rounded slab as wide as what stands on it
        flare = min(0.15 * ped_h, 0.14 * R, 5.0 / u)
        rs = max(R - flare, 0.86 * want / arc)
        rtop = rs + flare
        Rf = rs + min(8.0 / u, max(3.0 / u, 0.2 * R))
        face = rs * arc / 0.86
        note["plinth_xy"] = [2 * float(Rf), 2 * float(Rf)]
        z1, z2, z3 = 0.12 * ped_h, 0.20 * ped_h, 0.28 * ped_h
        slab = max(1.5 / u, 0.07 * ped_h)
        edge = min(0.8 / u, 0.45 * slab)
        z5 = ped_h - slab
        z4 = z5 - flare
        cove = (Rf - rs) * 0.45
        ovolo = (Rf - rs) - cove
        pts = [(0.0, 0.0), (Rf - 0.4, 0.0), (Rf, 0.4), (Rf, z1)]
        pts += [(Rf - ovolo * (1 - math.cos(t)), z1 + (z2 - z1) * math.sin(t)) for t in np.linspace(0, math.pi / 2, 14)[1:]]
        pts += [(rs + cove * (1 - math.sin(t)), z2 + (z3 - z2) * (1 - math.cos(t))) for t in np.linspace(0, math.pi / 2, 14)[1:]]
        pts += [(rs, z4), (rtop, z5), (rtop, ped_h - edge)]
        pts += [(rtop - edge * (1 - math.cos(t)), ped_h - edge + edge * math.sin(t)) for t in np.linspace(0, math.pi / 2, 8)[1:]]
        pts += [(0.0, ped_h)]
        solid = M.Manifold.revolve(M.CrossSection([np.array(pts)]), 128) + M.Manifold.cylinder(overlap + 0.01, rs, rs, 96).translate([0, 0, ped_h - 0.01])
        z_lo, z_hi = z3 + 0.4 / u, z4 - 0.4 / u
        note["shaft_mm"] = [round(2 * float(rs * u), 1), round(float((z4 - z3) * u), 1)]
    note["face_width_mm"] = round(float(face * u), 1)
    # the back: the hexagon's other flat face, the wall of the round plinth behind the plate, the back of the column's shaft
    back = {"round_plate": ("bent", R, R * arc), "hexagon": ("flat", -(front or 0.0), face), "column": ("bent", locals().get("rs", R), 0.86 * face)}[kind]
    solid = letter_sides(M, S, solid, kind, extras, note, {"back": back}, ped_h, (z_lo, z_hi), cx, cy, zt)
    if not lines:
        return solid
    try:
        # the least band of a line: 3 mm capitals with their accents and descenders (about 1.45 of the capital) and a little air
        least = 1.58 * cap_least
        zone = z_hi - z_lo
        # a letter's thickness, the overlap that makes the union clean, and the part of the thickness that sits in the face (6 Dec
        # 2026: half of it, TROPHY_LETTER_OUT; it stood the whole 1.2 mm out before)
        raise_mm, sunk = 1.2 / u, 0.2 / u
        deep = (1.0 - TROPHY_LETTER_OUT) * raise_mm
        if len(lines) == 1:
            bands = [min(0.66 * ped_h, zone)]
        elif len(lines) == 3:
            # a placing over the name and the second line (front_lines): three bands, the placing the big one
            bands = front3_bands(zone, least)
        else:
            # the name is the big line, the second the small one; on a low base both keep a readable size
            small = max(least, min(0.24 * ped_h, 0.38 * zone))
            bands = [max(least, min(0.42 * ped_h, zone - small)), small]
        y_top = z_hi - max(0.0, zone - sum(bands)) / 2
        limit = 0.86 * face
        placed = len(lines) > len([t for t in (str(extras.get("name", "")).strip(), str(extras.get("dedication", "")).strip()) if t])
        note["text_cap_mm"] = []
        for line, band in zip(lines, bands):
            cap = band * 0.72
            cs, info = S.text(M, [line], font, cap)
            tw, th = S.size(cs)
            if tw > limit:
                cap *= limit / tw
                cs = S.fit(cs, width_mm=limit)
                tw, th = S.size(cs)
            if placed and min(cap, band / 1.58) * u < pet_kind.MIN_CAP - 0.05:
                # a front with a placing that cannot hold its lines at the least capital height (narrowed to its face, or a band under the
                # least): refused like a side (letter_sides). The fit of the accents below is the front's as always: the least band holds them
                note.setdefault("sides_refused", {})["front"] = round(float(face * u), 1)
            if th > 0.9 * band:
                # accents above and tails below: the line stays inside its band, the lines never touch
                cs = S.fit(cs, height_mm=0.9 * band)
                tw, th = S.size(cs)
            note["text_cap_mm"].append(round(float(th * u), 1))
            note.setdefault("text_width_mm", []).append(round(float(tw * u), 1))
            x0, y0, _, _ = cs.bounds()
            y_top -= band
            y_at = y_top + (band - th) / 2
            centred = cs.translate([-x0 - tw / 2, -y0])
            if front is not None:
                # up stays up, the extrusion points at the viewer (-Y); `deep` (half the letter, TROPHY_LETTER_OUT) and 0.2 mm sit
                # inside the face so the union is clean
                solid = solid + centred.extrude(raise_mm + sunk).rotate([90, 0, 0]).translate([0, front + sunk + deep, y_at])
                name_outline(centred, _mx(("t", [cx, cy + front + sunk + deep, zt + y_at]), ("x", 90)), 0.0, raise_mm + sunk, wall=sunk + deep)
            else:
                def bend(v, y_at=y_at):
                    # x runs round the shaft from the front (-Y), y is the height, the extrusion points out of the wall; `deep` and
                    # 0.4 mm sit inside
                    ang, rho = v[0] / rs, rs - 2 * sunk - deep + v[2]
                    return [rho * np.sin(ang), -rho * np.cos(ang), v[1] + y_at]

                solid = solid + centred.extrude(raise_mm + 2 * sunk).refine_to_length(1.0).warp(bend)
                bent_name_outline(centred, cx, cy, rs - 2 * sunk - deep, zt + y_at, 0.0, raise_mm + 2 * sunk, arc_r=rs, wall=2 * sunk + deep)
                note["text_wrapped"] = True
            if info.get("missing_chars"):
                note["missing_chars"] = info["missing_chars"]
        note["engraved_lines"] = len(lines)
    except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
        note["text_error"] = str(e)[:120]
    return solid


def pedestal_mesh(kind, cx, cy, r, ped_h, overlap, extras, z_top=None, sizes=None):
    """
    Base under a figure or bust, built as one exact solid (manifold3d) and handed back as a trimesh.
    "socle" and "antique" are the feet of a sculptor's bust (see BUST_STYLES, socle_mesh, antique_mesh).
    "plaque" is a taller plinth with a flat front that carries a name and an optional dedication, raised 1 mm.
    The front of a generated model looks towards -Y.
    """
    import os
    import numpy as np
    import trimesh
    import manifold3d as M
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import shape2d as S

    def rounded(w, d, rad):
        return S.rounded_rect(M, w, d, rad).translate([-w / 2, -d / 2])

    note = {"pedestal": kind}
    clear_names()
    if "stand" in BUST_STYLES.get(kind, {}):
        if not sizes:
            raise ValueError("classic_needs_its_chest")
        return classic_foot(M, S, extras, overlap if z_top is None else z_top - overlap, sizes, note)
    if kind in ("socle", "antique"):
        build = socle_mesh if kind == "socle" else antique_mesh
        return build(M, S, cx, cy, extras, overlap if z_top is None else z_top, overlap, sizes or socle_sizes(ped_h / 0.05, r, kind), note)
    import math
    import pet_kind

    # a trophy's square base (docs/AX.md §8) is a plinth like the plaque, only square: a foot, a cap and the lines on the front of its waist
    plinth = trophy_plinth(kind, extras)
    tall = "plaque" if plinth else kind
    # the height the base gets without a say (final height of the base, mm), and the customer's own (extras["ped_h"], clamped)
    auto_final = {"column": ped_h * 2.2, "plaque": max(ped_h * 2.6, 12.0)}.get(tall, ped_h)
    asked = float(extras.get("ped_h") or 0)
    if asked > 0:
        asked = min(60.0, max(8.0 if plinth else 2.0, asked))
        ped_h = {"column": asked / 2.2, "plaque": asked / 2.6}.get(tall, asked)
    note["pedestal_auto"] = round(float(auto_final), 1)

    def stepped(outline):
        """
        A low base as a turned piece, not a slab: a wider foot and the tier the figure stands on, each with a bevel
        at its lower edge and a rounded upper one (pet_kind._profiled); under 5 mm there is room for one tier only.
        The part that ends inside the figure is a plain core.
        """
        if ped_h < 5.0:
            body, top, _ = pet_kind._profiled(M, outline, ped_h, False)
        else:
            foot_h = 0.5 * ped_h
            out = min(4.0, max(1.5, 0.08 * r))
            foot, _, _ = pet_kind._profiled(M, outline.offset(out, M.JoinType.Round, 2.0, 96), foot_h, False)
            tier, top, _ = pet_kind._profiled(M, outline, ped_h - foot_h + 0.3, False)
            body = foot + tier.translate([0, 0, foot_h - 0.3])
        return body + outline.offset(-top, M.JoinType.Round, 2.0, 96).extrude(overlap + 0.01).translate([0, 0, ped_h - 0.01])

    if kind == "round" and plinth:
        # a trophy's round plinth: a turned cylinder with a foot and a cap, the name and the second line raised on its waist and
        # wrapped round the front (the arc that reads from the front, ROUND_ARC_DEG). It reaches a quarter beyond the figure like
        # the plaque, and grows for a longer line (plaque_w = the face the line needs: the arc is as long as that face's lettering)
        ped_h = ped_h * 2.6 if asked > 0 else max(ped_h * 2.6, 12.0)
        lines = front_lines(extras)
        u = float(extras.get("unit") or 1.0)
        u = u if 0.2 <= u <= 5.0 else 1.0
        if len(lines) == 3 and asked <= 0:
            # a placing over the name and the second line on the automatic height: the base is as tall as three lines need (an asked
            # height is the app's, already at least TrophyMaker::MIN_HEIGHT_PLACED: the unit is an estimate, the asked height is exact)
            ped_h = max(ped_h, FRONT3_MIN_H[kind] / u)
        arc = math.radians(ROUND_ARC_DEG)
        # a whole statuette: the reach of what stands on it from the base's centre, not a circle round the figure's middle
        R = float(extras["contact_r"]) if float(extras.get("contact_r") or 0) > 0 else r * 1.05
        fig = extras.get("figure_xy")
        if isinstance(fig, (list, tuple)) and len(fig) == 2:
            # (3 Dec 2026: no longer a quarter beyond the whole figure; what stands on it, the stability and this floor give the size)
            R = max(R, 0.5 * TROPHY_PLINTH_SHARE * max(float(fig[0]), float(fig[1])), 0.5 * float(extras.get("plinth_min") or 0))
        R = max(R, 0.86 * float(extras.get("plaque_w") or 0) / arc)
        note["plinth_xy"] = [2 * float(R), 2 * float(R)]
        solid, _, _ = pet_kind._profiled(M, M.CrossSection.circle(R, 96), ped_h, True)
        solid = solid + M.Manifold.cylinder(overlap + 0.01, R, R, 96).translate([0, 0, ped_h - 0.01])
        font = extras.get("font")
        placed = bool(lines) and bool(str(extras.get("place", "")).strip()) and bool(extras.get("trophy"))
        if lines and font and os.path.isfile(font):
            try:
                y_top = ped_h * 0.86
                if len(lines) == 3:
                    # the placing, the name, the second line (front_lines)
                    bands = front3_bands(0.66 * ped_h, pet_kind.MIN_CAP / 0.72 / u)
                else:
                    bands = [0.66] if len(lines) == 1 else [0.42, 0.24]
                    bands = [b * ped_h for b in bands]
                if len(bands) == 2 and bands[1] * 0.72 < pet_kind.MIN_CAP:
                    bands[1] = pet_kind.MIN_CAP / 0.72
                    bands[0] = max(pet_kind.MIN_CAP / 0.72, min(bands[0], ped_h * 0.86 - bands[1]))
                note["text_cap_mm"] = []
                zt = (overlap if z_top is None else z_top) - (ped_h + overlap)
                for i, line in enumerate(lines):
                    band = bands[i]
                    cap = band * 0.72
                    cs, info = S.text(M, [line], font, cap)
                    tw, th = S.size(cs)
                    if tw > R * arc:
                        cap *= R * arc / tw
                        cs = S.fit(cs, width_mm=R * arc)
                        tw, th = S.size(cs)
                    if placed and cap * u < pet_kind.MIN_CAP - 0.05:
                        # a front with a placing that cannot hold its lines at the least capital height: refused like a side (letter_sides)
                        note.setdefault("sides_refused", {})["front"] = round(float(R * arc / 0.86 * u), 1)
                    note["text_cap_mm"].append(round(float(th), 1))
                    note.setdefault("text_width_mm", []).append(round(float(tw), 1))
                    note["face_width_mm"] = round(float(R * arc / 0.86), 1)
                    x0, y0, _, _ = cs.bounds()
                    y_top -= band
                    y_at = y_top + (band - th) / 2
                    centred = cs.translate([-x0 - tw / 2, -y0])
                    flat = centred.extrude(1.6).refine_to_length(1.0)
                    deep = (1.0 - TROPHY_LETTER_OUT) * 1.2      # of the letter's 1.2, this sits in the wall (6 Dec 2026)

                    def bend(v, y_at=y_at, deep=deep):
                        # x runs round the cylinder from the front (-Y), y is the height, the extrusion points out of the wall; `deep`
                        # and 0.4 mm sit inside
                        ang, rho = v[0] / R, R - 0.4 - deep + v[2]
                        return [rho * np.sin(ang), -rho * np.cos(ang), v[1] + y_at]

                    solid = solid + flat.warp(bend)
                    bent_name_outline(centred, cx, cy, R - 0.4 - deep, zt + y_at, 0.0, 1.6, arc_r=R, wall=0.4 + deep)
                    if info.get("missing_chars"):
                        note["missing_chars"] = info["missing_chars"]
                note["engraved_lines"] = len(lines)
                note["text_wrapped"] = True
            except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
                note["text_error"] = str(e)[:120]
        solid = letter_sides(M, S, solid, kind, extras, note, {"back": ("bent", R, R * arc)}, ped_h, (0.2 * ped_h, 0.86 * ped_h), cx, cy,
                             (overlap if z_top is None else z_top) - (ped_h + overlap))
    elif plinth and kind in TROPHY_LETTERED:
        # under a trophy every base carries the lines (docs/AX.md §12); without `trophy` the hexagon and the column below are what they were
        unit = float(extras.get("unit") or 1.0)
        # a front with a placing over two lines needs room for three (FRONT3_MIN_H; an asked height is the app's, already that tall)
        least_h = FRONT3_MIN_H[kind] if len(front_lines(extras)) == 3 and asked <= 0 else TROPHY_MIN_H[kind]
        ped_h = max(least_h / (unit if 0.2 <= unit <= 5.0 else 1.0), ped_h * 2.6 if asked > 0 else max(ped_h * 2.6, 12.0))
        solid = lettered_plinth(M, S, kind, cx, cy, r, ped_h, overlap, extras, overlap if z_top is None else z_top, note)
    elif kind == "square" and not plinth:
        solid = stepped(rounded(2 * r, 2 * r, r * 0.12))
    elif kind == "hexagon":
        a = np.linspace(0, 2 * np.pi, 6, endpoint=False) + np.pi / 6
        solid = stepped(M.CrossSection([np.stack([r * 1.12 * np.cos(a), r * 1.12 * np.sin(a)], 1)]))
    elif kind == "oval":
        # an oval like the pet's (oval_axes: it follows the feet, the long axis along the wider footprint, the stability rule kept)
        hx, hy = extras.get("oval_axes") or (OVAL_LONG * r, r)
        solid = stepped(M.CrossSection.circle(1.0, 128).scale([float(hx), float(hy)]))
        note["oval_axes"] = [round(2 * float(hx), 1), round(2 * float(hy), 1)]
    elif kind == "column":
        # a column as it is turned on a lathe: a plinth, a convex moulding, a cove into the shaft, a shaft that
        # narrows a little, and a capital that flares at 45 degrees (prints without supports) under a rounded slab
        ped_h = ped_h * 2.2
        R, rs = r * 1.15, r * 0.92
        rt = rs * 0.96
        z1, z2, z3 = 0.14 * ped_h, 0.24 * ped_h, 0.34 * ped_h
        flare = min(0.07 * ped_h, r * 0.1)
        slab = max(1.2, 0.07 * ped_h)
        edge = min(0.8, 0.45 * slab)
        z5 = ped_h - slab
        z4 = z5 - flare
        ovolo, cove = R - (rs + (R - rs) * 0.45), (R - rs) * 0.45
        pts = [(0.0, 0.0), (R - 0.4, 0.0), (R, 0.4), (R, z1)]
        pts += [(R - ovolo * (1 - math.cos(t)), z1 + (z2 - z1) * math.sin(t)) for t in np.linspace(0, math.pi / 2, 14)[1:]]
        pts += [(rs + cove * (1 - math.sin(t)), z2 + (z3 - z2) * (1 - math.cos(t))) for t in np.linspace(0, math.pi / 2, 14)[1:]]
        pts += [(rt, z4), (rt + flare, z5), (rt + flare, ped_h - edge)]
        pts += [(rt + flare - edge * (1 - math.cos(t)), ped_h - edge + edge * math.sin(t)) for t in np.linspace(0, math.pi / 2, 8)[1:]]
        pts += [(0.0, ped_h)]
        solid = M.Manifold.revolve(M.CrossSection([np.array(pts)]), 128) + M.Manifold.cylinder(overlap + 0.01, rt, rt, 96).translate([0, 0, ped_h - 0.01])
    elif plinth:
        ped_h = ped_h * 2.6 if asked > 0 else max(ped_h * 2.6, 12.0)
        lines = front_lines(extras)
        u = float(extras.get("unit") or 1.0)
        u = u if 0.2 <= u <= 5.0 else 1.0
        if len(lines) == 3 and asked <= 0:
            # a placing over the name and the second line on the automatic height: the plinth is as tall as three lines need (an asked
            # height is the app's, already at least TrophyMaker::MIN_HEIGHT_PLACED: the unit is an estimate, the asked height is exact)
            ped_h = max(ped_h, FRONT3_MIN_H[kind] / u)
        w, d = 2 * r * 1.05, 2 * r * 0.9
        # a wider face for a longer name (the trophy series, docs/AX.md): the plinth only grows
        w = max(w, float(extras.get("plaque_w") or 0))
        # a trophy (docs/AX.md): the plinth reaches beyond the figure's whole footprint, not only its contact (a ball sat on a plaque
        # a third its width and hid it). It does not follow the arms and the bat though (the owner, 3 Dec 2026: "podstavec je na
        # trofej velký", 113 mm under a 120 mm player): what stands on it and the stability give the size, the footprint only a floor
        fig = extras.get("figure_xy")
        if isinstance(fig, (list, tuple)) and len(fig) == 2:
            w, d = max(w, TROPHY_PLINTH_SHARE * float(fig[0])), max(d, TROPHY_PLINTH_SHARE * float(fig[1]))
        contact = extras.get("contact_xy")
        if isinstance(contact, (list, tuple)) and len(contact) == 2 and isinstance(fig, (list, tuple)) and len(fig) == 2:
            # a whole statuette (seat "bottom"): the plinth follows what stands on it, not a circle round the figure's middle
            least = float(extras.get("plinth_min") or 0)
            w = max(float(contact[0]), least, TROPHY_PLINTH_SHARE * float(fig[0]), float(extras.get("plaque_w") or 0))
            d = max(float(contact[1]), least, TROPHY_PLINTH_SHARE * float(fig[1]))
            if kind == "square" and max(w, d) <= TROPHY_SQUARE_WITHIN * min(w, d):
                w = d = max(w, d)       # a wide stance or a bicycle keeps a rectangle: a square that wide was a table under the figure
        elif kind == "square":
            # the same side all round: the wider of the two, so the front face has the room the lines need
            w = d = max(w, d)
        note["plinth_xy"] = [float(w), float(d)]      # the waist of the plinth, in the file's millimetres once it is scaled (plinth_mm)
        # a plinth with a foot and a cap; the name stands on the waist between them, which is the box it always was
        solid, _, _ = pet_kind._profiled(M, rounded(w, d, 2.0), ped_h, True)
        solid = solid + rounded(w, d, 2.0).extrude(overlap + 0.01).translate([0, 0, ped_h - 0.01])
        font = extras.get("font")
        placed = bool(lines) and bool(str(extras.get("place", "")).strip()) and bool(extras.get("trophy"))
        if lines and font and os.path.isfile(font):
            try:
                y_top = ped_h * 0.86
                if len(lines) == 3:
                    # a placing over the name and the second line (front_lines): the placing is the big line, the other two under it
                    bands = front3_bands(0.66 * ped_h, pet_kind.MIN_CAP / 0.72 / u)
                else:
                    bands = [0.66] if len(lines) == 1 else [0.42, 0.24]
                    bands = [b * ped_h for b in bands]
                if len(bands) == 2 and bands[1] * 0.72 < pet_kind.MIN_CAP:
                    # a low plinth: the dedication keeps a readable size and the name takes what is left of the waist
                    bands[1] = pet_kind.MIN_CAP / 0.72
                    bands[0] = max(pet_kind.MIN_CAP / 0.72, min(bands[0], ped_h * 0.86 - bands[1]))
                note["text_cap_mm"] = []
                for i, line in enumerate(lines):
                    # the name is the big line, the dedication the small one; a name alone takes the whole waist
                    band = bands[i]
                    cap = band * 0.72
                    cs, info = S.text(M, [line], font, cap)
                    tw, th = S.size(cs)
                    if tw > w * 0.86:
                        cap *= w * 0.86 / tw
                        cs = S.fit(cs, width_mm=w * 0.86)
                        tw, th = S.size(cs)
                    if placed and cap * u < pet_kind.MIN_CAP - 0.05:
                        # a front with a placing that cannot hold its lines at the least capital height: refused like a side (letter_sides)
                        note.setdefault("sides_refused", {})["front"] = round(float(w * u), 1)
                    note["text_cap_mm"].append(round(float(th), 1))
                    note.setdefault("text_width_mm", []).append(round(float(tw), 1))
                    note["face_width_mm"] = round(float(w), 1)
                    x0, y0, _, _ = cs.bounds()
                    flat = cs.translate([-x0 - tw / 2, -y0]).extrude(1.2)
                    y_top -= band
                    # up stays up, the extrusion points at the viewer (-Y); 0.2 mm sits inside the plinth so the union is clean. Under a
                    # trophy half of the letter's 1 mm sits in the face too (TROPHY_LETTER_OUT, 6 Dec 2026); a statue's plaque keeps it whole
                    deep = (1.0 - TROPHY_LETTER_OUT) * 1.0 if extras.get("trophy") else 0.0
                    solid = solid + flat.rotate([90, 0, 0]).translate([0, -d / 2 + 0.2 + deep, y_top + (band - th) / 2])
                    zt = (overlap if z_top is None else z_top) - (ped_h + overlap)
                    name_outline(cs.translate([-x0 - tw / 2, -y0]), _mx(("t", [cx, cy - d / 2 + 0.2 + deep, zt + y_top + (band - th) / 2]), ("x", 90)), 0.0, 1.2,
                                 wall=(0.2 + deep) if extras.get("trophy") else None)
                    if info.get("missing_chars"):
                        note["missing_chars"] = info["missing_chars"]
                note["engraved_lines"] = len(lines)
            except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
                note["text_error"] = str(e)[:120]
        solid = letter_sides(M, S, solid, kind, extras, note, {"back": ("flat", d / 2, w), "left": ("flat", w / 2, d), "right": ("flat", w / 2, d)},
                             ped_h, (0.2 * ped_h, 0.86 * ped_h), cx, cy, (overlap if z_top is None else z_top) - (ped_h + overlap), proud=1.0)
    elif not (kind == "round" and plinth):
        kind = "round"
        solid = stepped(M.CrossSection.circle(r, 128))
    # the top of the base ends `overlap` inside the figure
    mesh = solid.translate([cx, cy, (overlap if z_top is None else z_top) - (ped_h + overlap)]).to_mesh()
    note["pedestal"] = kind
    note["pedestal_height"] = round(float(ped_h), 1)
    return trimesh.Trimesh(vertices=np.asarray(mesh.vert_properties)[:, :3], faces=np.asarray(mesh.tri_verts), process=True), note


# Three ways a sculptor finishes a bust. Sizes are shares of the height of the bust itself (crown to the end of
# the chest), measured on the reference pictures the owner chose:
#   socle   - modern studio bust: chest with a rounded underside on a turned foot, the name round its band
#   antique - Roman bust: deeply rounded chest, a small tablet with the name, a turned socle with a wide foot
#   cut     - sculptor's cut: no foot, the bust stands on its own flat cut, the shoulders are cut off at a slant
BUST_STYLES = {
    # the chest of the modern bust is cut in an arc from shoulder to shoulder, lowest in the middle, and the cut
    # climbs to the back; nothing is added, the bust lies on its foot ("arc" = how high the cut ends at the sides)
    "socle": {"arc": 0.30, "tilt": 8.0,
              "foot": 0.35, "band": 0.135, "r_foot": 0.216, "r_top": 0.128},
    "antique": {"chest": 0.95, "more": 0.26, "round": 0.24, "power": 1.7, "flat": 0.19,
                "foot": 0.25, "r_foot": 0.20, "r_drum": 0.15, "r_waist": 0.115,
                "tablet_h": 0.085, "tablet_w": 0.27, "tablet_d": 0.17},
    # nothing is added under the cut any more ("more": 0): the plain wall drawn down from a short chest was an ugly
    # band round the bust (the owner, 18 Nov 2026); the chest ends where it was cut and stands on its foot
    "cut": {"chest": 0.8, "more": 0.0, "lean": 24.0, "keep": 0.6},
}
# The classic bust (the owner's pictures of 17 Nov 2026): the arms are cut away by two flat faces just outside the
# shoulders that lean in towards the bottom, the chest ends flat and stands on a low foot. The chest and the foot are
# two things: the same chest stands on a rounded-square block ("classic") or on a low round disc ("classic_round").
#   keep  - where a side face passes at the shoulder line, as a share of the half width of the chest with its arms
#   lean  - degrees the faces lean in going down (an overhang far under what needs supports)
#   block / disc - the height of the foot as a share of the bust's own height (the block is a tenth of the whole)
#   grow  - how far the foot stands out of the chest's underside, as a share of the underside's width
#   corner - the radius of the block's corners, as a share of its shorter side
CLASSIC = {"chest": 0.8, "more": 0.0, "keep": 0.78, "lean": 13.0, "block": 0.11, "disc": 0.085, "grow": 0.035, "corner": 0.14}
BUST_STYLES["classic"] = dict(CLASSIC, stand="block", lean=18.0)
BUST_STYLES["classic_round"] = dict(CLASSIC, stand="disc", lean=24.0)
# the third: a chest rounded underneath that narrows to a short stem on a round foot (shares of the bust's height)
BUST_STYLES["classic_stem"] = dict(CLASSIC, stand="stem", keep=0.80, lean=24.0, round=0.0, power=1.7, stem=0.16, r_stem=0.085, r_foot=0.2)


def socle_sizes(bust_h, r, kind="socle"):
    """Sizes in millimetres for a bust `bust_h` tall whose chest has the radius `r` at the cut."""
    k = BUST_STYLES[kind]
    out = {"kind": kind, "bust_h": float(bust_h)}
    for key, share in k.items():
        out[key] = share if key in ("chest", "more", "power", "lean", "keep", "tilt") else share * bust_h
    if kind == "socle":
        out["r_foot"] = min(out["r_foot"], max(r * 0.9, out["r_top"] * 1.3))
        out["r_top"] = min(out["r_top"], out["r_foot"] * 0.62)
        out["band"] = max(5.0, out["band"])
        # the collar on top of the waist: a 45-degree flare and a short straight piece, both hidden in the chest
        out["collar_h"] = max(1.2, out["foot"] * 0.06)
        out["r_collar"] = out["r_top"] * 1.22
        out["flare"] = out["r_collar"] - out["r_top"]
    return out


def neck_level(m, z_from):
    """Height of the narrowest place between the shoulders and the head, or None when the shape shows no neck."""
    import numpy as np
    v = m.vertices
    z0, z1 = float(z_from), float(m.bounds[1][2])
    h = z1 - z0
    low = v[(v[:, 2] >= z0) & (v[:, 2] < z0 + 0.4 * h)]
    if len(low) < 50:
        return None
    axis = int(np.argmax(np.ptp(low[:, :2], axis=0)))
    levels = np.linspace(z0 + 0.15 * h, z0 + 0.97 * h, 70)
    width = np.zeros(len(levels) - 1)
    for i, (lo, hi) in enumerate(zip(levels[:-1], levels[1:])):
        row = v[(v[:, 2] >= lo) & (v[:, 2] < hi)]
        width[i] = float(np.ptp(row[:, axis])) if len(row) > 20 else 0.0
    if (width <= 0).any():
        return None
    head = len(width) - 28 + int(np.argmax(width[-28:]))
    first = max(0, head - 34)
    if head <= first:
        return None
    neck = first + int(np.argmin(width[first:head]))
    if width[neck] > 0.92 * width[head]:
        return None
    return float(levels[neck])


def polar_reach(M, outline, floor, count=180):
    """How far the (convex) outline reaches from the centre in `count` directions; never less than `floor`."""
    import numpy as np
    ang = np.linspace(0, 2 * np.pi, count, endpoint=False)
    dirs = np.stack([np.cos(ang), np.sin(ang)], 1)
    reach = np.full(count, float(floor))
    for poly in outline.to_polygons():
        pts = np.asarray(poly, dtype=np.float64)
        e = np.roll(pts, -1, axis=0) - pts
        den = dirs[:, None, 0] * e[None, :, 1] - dirs[:, None, 1] * e[None, :, 0]
        den = np.where(np.abs(den) < 1e-12, np.nan, den)
        t = (pts[None, :, 0] * e[None, :, 1] - pts[None, :, 1] * e[None, :, 0]) / den
        u = (pts[None, :, 0] * dirs[:, None, 1] - pts[None, :, 1] * dirs[:, None, 0]) / den
        hit = np.where((u >= 0) & (u <= 1) & (t > 0), t, np.nan)
        with np.errstate(all="ignore"):
            reach = np.fmax(reach, np.nan_to_num(np.nanmax(hit, axis=1), nan=0.0))
    return dirs, reach


def rings_solid(M, rings):
    """Closed solid from rings of points stacked bottom to top (the same count in every ring)."""
    import numpy as np
    n = len(rings[0])
    verts = np.vstack(list(rings) + [np.array([[0, 0, rings[0][0][2]], [0, 0, rings[-1][0][2]]])])
    faces = []
    for i in range(len(rings) - 1):
        for j in range(n):
            a0, a1, b0, b1 = i * n + j, i * n + (j + 1) % n, (i + 1) * n + j, (i + 1) * n + (j + 1) % n
            faces += [[a0, a1, b1], [a0, b1, b0]]
    low, high = len(rings) * n, len(rings) * n + 1
    for j in range(n):
        faces.append([low, (j + 1) % n, j])
        faces.append([high, (len(rings) - 1) * n + j, (len(rings) - 1) * n + (j + 1) % n])
    solid = M.Manifold(M.Mesh(vert_properties=verts.astype(np.float32), tri_verts=np.asarray(faces, dtype=np.uint32)))
    if solid.status() != M.Error.NoError or solid.volume() <= 0:
        raise ValueError("rings_solid")
    return solid


def longer_chest(body, m, z_cut, share, limit, least=0.0):
    """
    Generated busts mostly end at the shoulders; a sculptor's bust carries about as much chest below the neck as
    there is head above it. A chest that is long enough is left as it is. A short one is drawn straight down from
    the cut, the way the chest already falls there, by at least `least` of its height (room for the rounding).
    Returns (body, new bottom, height of the chest below the neck when it was long enough, else None).
    """
    neck = neck_level(m, z_cut)
    top = float(m.bounds[1][2])
    tall = top - z_cut
    if neck is not None and share * (top - neck) - (neck - z_cut) <= 0.03 * tall:
        return body, float(z_cut), float(neck - z_cut)
    more = 0.12 * tall if neck is None else share * (top - neck) - (neck - z_cut)
    more = min(max(least * tall, more), limit * tall)
    if more < 0.5:
        return body, float(z_cut), None
    section = body.slice(float(z_cut + 0.3))
    if section.area() <= 0:
        return body, float(z_cut), None
    return body + section.extrude(more + 0.6).translate([0, 0, z_cut - more]), float(z_cut - more), None


def round_under(body, cx, cy, z_bottom, high, flat, power):
    """
    Underside of the chest: flat over the foot (radius `flat`), then up to the chest in a rounded sweep `high` tall.
    Material is only taken away, so the chest above keeps every fold it has.
    """
    import numpy as np
    import manifold3d as M
    outline = body.slice(float(z_bottom + high)).translate([-cx, -cy]).hull()
    if outline.area() < 3.2 * flat ** 2:
        return body                                             # a chest hardly wider than the foot needs no shaping
    dirs, reach = polar_reach(M, outline, flat)
    reach = reach + 0.3
    inner = np.minimum(reach, flat)
    rings = []
    for k in np.linspace(0.0, 1.0, 33):
        grow = (1 - (1 - k) ** power) ** (1 / power)
        rho = inner + (reach - inner) * grow
        rings.append(np.column_stack([dirs * rho[:, None], np.full(len(rho), z_bottom - 0.5 + (high + 0.5) * k)]))
    # past the slab: two lids in one plane would leave a skin inside the body
    rings.append(np.column_stack([dirs * reach[:, None], np.full(len(reach), z_bottom + high + 1.0)]))
    bowl = rings_solid(M, rings).translate([cx, cy, 0])
    x0, y0, _, x1, y1, _ = body.bounding_box()
    slab = M.Manifold.cube([x1 - x0 + 4, y1 - y0 + 4, high + 1.0]).translate([x0 - 2, y0 - 2, z_bottom - 1.0])
    shaped = body - (slab - bowl)
    return shaped if shaped.volume() > 0.5 * body.volume() else body


def slant_cut(body, z_bottom, lean_deg, keep, planes=None):
    """Sculptor's cut: both shoulders are cut off by planes that lean outwards, the bust stands on its own flat cut.
    `planes` (a list) gets each plane as (normal, offset): what is kept has dot(normal, x) >= offset."""
    import numpy as np
    x0, _, _, x1, _, z1 = body.bounding_box()
    mid, half = (x0 + x1) / 2, (x1 - x0) / 2
    a = np.radians(lean_deg)
    # never cut into the neck: at the top of the chest the planes are still outside two thirds of the width
    foot = min(keep * half, half - np.tan(a) * 0.0)
    for side in (1, -1):
        normal = [-side * np.cos(a), 0.0, np.sin(a)]
        point = np.array([mid + side * foot, 0.0, z_bottom])
        body = body.trim_by_plane(normal, float(np.dot(normal, point)))
        if planes is not None:
            planes.append(([float(c) for c in normal], float(np.dot(normal, point))))
    return body


def arc_cut(body, m, cx, z_cut, rise, tilt_deg, flat_half=0.0, tilt_from=None):
    """
    The cut of a modern studio bust on a body already cut flat at `z_cut`. Seen from the front the chest ends in an
    arc: flat across the middle (`flat_half` to either side of `cx`, where the collar of the foot lies under it),
    then up to the shoulders by `rise`. Seen from the side the cut stays flat as far back as `tilt_from` (behind the
    collar) and climbs to the back by `tilt_deg` from there. Only material is taken away. Returns the body.
    """
    import numpy as np
    import manifold3d as M
    x0, y0, _, x1, y1, z1 = body.bounding_box()
    neck = neck_level(m, z_cut)
    if neck is not None:
        rise = min(rise, 0.62 * (neck - z_cut))                 # the arc ends below the shoulders, never at the neck
    # the width of the chest where the arc ends, not of a strand of hair or a hand further out
    row = body.slice(float(z_cut + rise)).hull()
    half = 0.0
    if row.area() > 0:
        rx0, _, rx1, _ = row.bounds()
        half = max(abs(rx1 - cx), abs(cx - rx0)) * 1.03
    deep = (z1 - z_cut) + 10.0
    long = (y1 - y0) + 40.0
    if rise >= 1.0 and half >= flat_half + 2.0:
        xs = np.linspace(flat_half, half, 61)
        arc = rise * (1 - np.sqrt(np.clip(1 - ((xs - flat_half) / (half - flat_half)) ** 2, 0, 1)))
        right = [(float(x), float(h)) for x, h in zip(xs, arc)]
        pts = [(-half - 60.0, rise), (-half - 60.0, -deep), (half + 60.0, -deep), (half + 60.0, rise)]
        pts += right[::-1] + [(-x, h) for x, h in right]
        # drawn in x and height, pushed through the depth of the bust
        tool = M.CrossSection([np.array(pts, dtype=np.float64)]).extrude(float(long)).rotate([90.0, 0.0, 0.0]).translate([cx, y0 + long - 20.0, z_cut])
        cut = body - tool
        if cut.volume() >= 0.5 * body.volume():
            body = cut
    if tilt_from is not None and tilt_deg > 0:
        # a block whose top face passes through (tilt_from, z_cut) and climbs to the back
        wedge = M.Manifold.cube([x1 - x0 + 20.0, long, deep]).translate([x0 - 10.0, 0.0, -deep])
        wedge = wedge.rotate([float(tilt_deg), 0.0, 0.0]).translate([0.0, float(tilt_from), float(z_cut)])
        cut = body - wedge
        if cut.volume() >= 0.5 * body.volume():
            body = cut
    return body


def bust_shape(kind, body, m, cx, cy, z_cut, r, overlap=2.8):
    """
    The chest of the bust the way the style wants it, on a body already cut flat at `z_cut`.
    Returns (body, level the foot's top is measured from, sizes of the foot). The sizes carry where the foot stands
    ("cx", "cy") and the plane of the flat cut ("cut_z"). Raises ValueError when no foot fits under this chest.
    """
    import numpy as np
    style = BUST_STYLES[kind]
    if "stand" in style:
        return classic_shape(style, body, m, z_cut)
    if kind == "socle":
        sizes = socle_sizes(float(m.bounds[1][2]) - float(z_cut), r, kind)
        sizes["added"], sizes["chest_enough"], sizes["cut_z"] = 0.0, True, float(z_cut)
        try:
            weight_y = float(m.center_mass[1])
        except Exception:  # noqa: BLE001
            weight_y = float(cy)
        # The collar (flare and straight piece) lies wholly inside the chest: the chest is flat under it and
        # 1.5 mm of chest surrounds it at every height it reaches, so nothing of it shows and no gap opens.
        # The foot stands under the middle of that flat, never so far forward that the bust tips. A chest too
        # narrow for the collar gets a straight foot (the waist runs into the chest without a flare); one too
        # narrow even for that keeps the plain round base.
        placed = None
        for r_collar, margin in ((sizes["r_collar"], 1.5), (sizes["r_top"], 1.5), (sizes["r_top"], 0.5)):
            hidden = 0.3 + (r_collar - sizes["r_top"]) + sizes["collar_h"]
            levels = (float(z_cut) + 0.3, float(z_cut) + 0.5 * (hidden + overlap), float(z_cut) + hidden + overlap)
            fx, fy = float(cx), float(cy)
            for _ in range(3):
                shaped = arc_cut(body, m, fx, float(z_cut), sizes["arc"], style["tilt"], r_collar + 2.0, fy + r_collar + 2.0)
                tx, ty = centroid_of(shaped.slice(float(z_cut) + 0.3))
                ty = max(ty, weight_y - 0.45 * sizes["r_foot"])
                at = nearest_inside(room_for(shaped, levels, r_collar + margin), tx, ty)
                if at is None:
                    break
                moved = abs(at[0] - fx) > 1.0 or abs(at[1] - fy) > 1.0
                fx, fy = at
                if not moved:
                    placed = (shaped, r_collar, hidden, fx, fy)
                    break
            if placed:
                break
        if placed is None:
            raise ValueError("collar_does_not_fit")
        body, r_collar, hidden, fx, fy = placed
        sizes["r_collar"], sizes["flare"], sizes["cx"], sizes["cy"] = r_collar, r_collar - sizes["r_top"], fx, fy
        return body, float(z_cut) + hidden, sizes
    before = float(m.bounds[1][2]) - float(z_cut)
    body, bottom, chest = longer_chest(body, m, float(z_cut), style["chest"], style["more"], style.get("round", 0.0) * 0.8)
    sizes = socle_sizes(float(m.bounds[1][2]) - bottom, r, kind)
    sizes["added"] = round((float(m.bounds[1][2]) - bottom) - before, 1)
    sizes["chest_enough"] = chest is not None
    sizes["cut_z"], sizes["cx"], sizes["cy"] = float(bottom), float(cx), float(cy)
    if kind == "cut":
        # the planes go to the browser: the coloured model is cut by them too (pack_matrices)
        sizes["planes"] = []
        return slant_cut(body, bottom, style["lean"], style["keep"], sizes["planes"]), bottom, sizes
    # the tablet goes `overlap` into the chest and must lie inside it with 1.5 mm to spare at every height it
    # reaches; else it moves under the middle of the chest, else it shrinks, else the plain round base stays
    half_diag = 0.5 * float(np.hypot(sizes["tablet_w"], sizes["tablet_d"]))
    levels = (float(bottom) + 0.3, float(bottom) + 0.5 * overlap, float(bottom) + overlap + 0.3)
    for scale in (1.0, 0.85, 0.7):
        at = nearest_inside(room_for(body, levels, half_diag * scale + 1.5), float(cx), float(cy))
        if at is not None:
            sizes["tablet_w"], sizes["tablet_d"] = sizes["tablet_w"] * scale, sizes["tablet_d"] * scale
            sizes["cx"], sizes["cy"] = at
            break
    else:
        raise ValueError("tablet_does_not_fit")
    # a long chest is rounded itself, its folds run down to the rounded edge, but never more than a third of it
    # (a deeper sweep turns the chest into a ring); on a short chest the sweep lives in the part that was added
    # and a little above, so it never eats the chest the model came with
    if chest is not None:
        high = min(sizes["round"], 0.35 * chest)
    else:
        high = min(sizes["round"], sizes["added"] + 0.05 * sizes["bust_h"])
    if high > 1.0:
        # the flat of the rounded underside is centred on the tablet and covers it
        body = round_under(body, sizes["cx"], sizes["cy"], bottom, high, max(sizes["flat"], half_diag * scale + 1.0), style["power"])
    return body, bottom, sizes


def main_piece(section):
    """The biggest outline of a cross-section: the chest, not an arm or a strand of hair cut through beside it."""
    pieces = [p for p in section.decompose() if p.area() > 0]
    return max(pieces, key=lambda p: p.area()) if pieces else None


def classic_sides(body, m, z_bottom, keep, lean_deg):
    """
    The two side faces of the classic bust, measured on the body itself so that a broad and a narrow person both
    keep the caps of the shoulders and lose the arms.

    Between the flat cut and the neck the chest is sliced; of every slice only the biggest outline counts (an arm
    that hangs free is its own outline). The middle is the neck's own, the half width of the chest with its arms is
    the median of the slices of the lower half, each side for itself (a raised arm must not move the other face),
    and the two are kept within a tenth of their mean so the bust stays even. The shoulder line is the highest slice
    that is still 85 % as wide: above it the outline runs in to the neck. Each face passes `keep` of the half width
    from the middle at the shoulder line, which is just outside the body there, so the cap stays whole and the flat
    face begins right under it, and leans in by `lean_deg` going down.

    Returns (middle x, the faces' distance from it at the flat cut [left, right], the shoulder line's height,
    the level above which nothing is cut or None). The last is set when hair, a hood or the head itself reach past
    a face above the neck: the faces then end at the neck instead of slicing the head.
    """
    import numpy as np
    top = float(m.bounds[1][2])
    tall = top - z_bottom
    neck = neck_level(m, z_bottom)
    upper = neck if neck is not None and neck - z_bottom > 0.08 * tall else z_bottom + 0.3 * tall
    levels = np.linspace(z_bottom + 0.02 * tall, upper, 25)
    rows = []
    for z in levels:
        piece = main_piece(body.slice(float(z)))
        if piece is not None:
            x0, _, x1, _ = piece.bounds()
            rows.append((float(z), float(x0), float(x1)))
    if len(rows) < 6:
        raise ValueError("no_chest_to_measure")
    rows = np.array(rows)
    mid = None
    if neck is not None:
        piece = main_piece(body.slice(float(neck)))
        if piece is not None:
            mid = centroid_of(piece)[0]
    if mid is None:
        mid = float(np.median((rows[:, 1] + rows[:, 2]) / 2))
    low = rows[rows[:, 0] <= z_bottom + 0.5 * (upper - z_bottom)]
    half = np.array([float(np.median(mid - low[:, 1])), float(np.median(low[:, 2] - mid))])
    if half.min() <= 0:
        raise ValueError("no_chest_to_measure")
    half = np.clip(half, 0.9 * half.mean(), 1.1 * half.mean())
    wide = (mid - rows[:, 1] >= 0.85 * half[0]) & (rows[:, 2] - mid >= 0.85 * half[1])
    line = float(rows[wide][:, 0].max()) if wide.any() else float(z_bottom + 0.5 * (upper - z_bottom))
    lean = float(np.tan(np.radians(lean_deg)))
    at_cut = keep * half - lean * (line - z_bottom)
    # never into the neck: at the flat cut the faces stay outside 0.55 of the half width (a very long chest)
    at_cut = np.maximum(at_cut, 0.55 * half)
    limit = None
    if neck is not None:
        for z in np.linspace(neck, top - 0.02 * tall, 14):
            section = body.slice(float(z))
            if section.area() <= 0:
                continue
            x0, _, x1, _ = section.bounds()
            reach = at_cut + lean * (float(z) - z_bottom)
            if mid - x0 > reach[0] + 0.5 or x1 - mid > reach[1] + 0.5:
                limit = float(neck)
                break
    return float(mid), at_cut, line, limit


def chest_yaw(body, z_from, z_to):
    """
    How far the chest is turned about the upright axis, in degrees (counter-clockwise, 0 = the shoulders run along X).
    The generator hands a bust over at any angle and face_front only knows quarter turns; a chest that stands 20
    degrees askew would lose one shoulder blade to a side face and keep the other arm. The outline of a chest with its
    arms is clearly longer along the shoulders than deep, so the long axis of its slices (second moments of area,
    five slices) is the shoulder line. 0 when the outline is too round to say (arms crossed in front), when the
    answer is under 3 degrees (nothing to mend) or over 60 (that is no askew chest, the measure is lost). A portrait
    taken half from the side comes with the chest some 45 degrees to the face: with the old limit of 40 the side faces
    then cut straight through such a chest, one shoulder in front and the other behind (Einstein, 18 Nov 2026).
    """
    import numpy as np
    cov = np.zeros((2, 2))
    for z in np.linspace(z_from, z_to, 5):
        piece = main_piece(body.slice(float(z)))
        if piece is None:
            continue
        area = sx = sy = ixx = iyy = ixy = 0.0
        for poly in piece.to_polygons():
            p = np.asarray(poly, dtype=np.float64)
            q = np.roll(p, -1, axis=0)
            cross = p[:, 0] * q[:, 1] - q[:, 0] * p[:, 1]
            area += cross.sum() / 2.0
            sx += ((p[:, 0] + q[:, 0]) * cross).sum() / 6.0
            sy += ((p[:, 1] + q[:, 1]) * cross).sum() / 6.0
            ixx += ((p[:, 1] ** 2 + p[:, 1] * q[:, 1] + q[:, 1] ** 2) * cross).sum() / 12.0
            iyy += ((p[:, 0] ** 2 + p[:, 0] * q[:, 0] + q[:, 0] ** 2) * cross).sum() / 12.0
            ixy += ((p[:, 0] * q[:, 1] + 2 * p[:, 0] * p[:, 1] + 2 * q[:, 0] * q[:, 1] + q[:, 0] * p[:, 1]) * cross).sum() / 24.0
        if area <= 1e-6:
            continue
        mx, my = sx / area, sy / area
        cov += np.array([[iyy / area - mx * mx, ixy / area - mx * my], [ixy / area - mx * my, ixx / area - my * my]])
    values, vectors = np.linalg.eigh(cov)
    if values[0] <= 0 or np.sqrt(values[1] / values[0]) < 1.25:
        return 0.0
    vx, vy = vectors[:, 1]
    angle = float(np.degrees(np.arctan2(vy, vx)))
    angle = (angle + 90.0) % 180.0 - 90.0
    return angle if 3.0 <= abs(angle) <= 60.0 else 0.0


def classic_shape(style, body, m, z_cut):
    """
    The chest of the classic bust on a body already cut flat at `z_cut`: a short chest is drawn down like the other
    styles do, the arms are cut away by the two leaning faces (classic_sides), and the foot is sized from what the
    chest then stands on. A millimetre of the chest reaches down into the foot so the two become one body.
    Returns (body, the level of the flat cut, sizes of the foot).
    """
    import numpy as np
    import manifold3d as M
    top = float(m.bounds[1][2])
    before = top - float(z_cut)
    body, bottom, chest = longer_chest(body, m, float(z_cut), style["chest"], style["more"])
    # the chest is set square first: the side faces, the foot and the name then follow the shoulders
    yaw = chest_yaw(body, bottom + 0.03 * (top - bottom), bottom + 0.16 * (top - bottom))
    if yaw:
        body = body.rotate([0.0, 0.0, -yaw])
    mid, at_cut, line, limit = classic_sides(body, m, bottom, style["keep"], style["lean"])
    a = np.radians(style["lean"])
    whole = body
    upper = None
    if limit is not None:
        upper = body.trim_by_plane([0.0, 0.0, 1.0], limit)
        body = body.trim_by_plane([0.0, 0.0, -1.0], -limit)
    planes = []
    for i, side in enumerate((-1, 1)):
        normal = [-side * float(np.cos(a)), 0.0, float(np.sin(a))]
        point = np.array([mid + side * float(at_cut[i]), 0.0, bottom])
        body = body.trim_by_plane(normal, float(np.dot(normal, point)))
        planes.append((normal, float(np.dot(normal, point))))
    if upper is not None:
        body = body + upper
    if body.volume() < 0.4 * whole.volume():
        raise ValueError("classic_cut_too_deep")
    under = main_piece(body.slice(float(bottom) + 0.3))
    if under is None:
        raise ValueError("no_underside")
    x0, y0, x1, y1 = under.bounds()
    bust_h = top - bottom
    sizes = {"kind": "classic", "foot_kind": style["stand"], "bust_h": float(bust_h), "added": round(bust_h - before, 1), "chest_enough": chest is not None,
             "cut_z": float(bottom), "cx": float((x0 + x1) / 2), "cy": float((y0 + y1) / 2), "chest_w": float(x1 - x0), "chest_d": float(y1 - y0),
             "side_left": float(mid - at_cut[0]), "side_right": float(mid + at_cut[1]), "lean": float(style["lean"]), "side_top": float(limit if limit is not None else top),
             # as wide as the bust is at its shoulder line after the cut: the foot never stands out past the shoulders
             "shoulders": float(at_cut.sum() + 2 * np.tan(a) * (line - bottom)),
             "grow": float(style["grow"]), "corner": float(style["corner"]),
             "height": max(3.0, style[style["stand"]] * bust_h)}
    sizes["yaw"] = float(yaw)
    # the planes go to the browser so the coloured model loses the arms too; not when they stop at the neck (a plane
    # in the browser cuts all the way up and would take the hair with it)
    sizes["planes"] = planes if limit is None else []
    sizes["under"] = under.translate([-sizes["cx"], -sizes["cy"]])
    # the shadow of the whole figure on the bed: the foot is a plate under all of it, so nothing hangs out past it (Dan,
    # 24 Nov 2026: arms held in front left the shirt standing out over the front of the block like a spike)
    try:
        shadow = body.project()
        sizes["shadow"] = shadow.translate([-sizes["cx"], -sizes["cy"]]) if shadow.area() > 0 else None
    except Exception:  # noqa: BLE001 - the foot then covers the underside as before
        sizes["shadow"] = None
    if style["stand"] == "stem":
        # the third bust of the owner's picture: the chest is rounded underneath and narrows to a short stem. The
        # sweep takes most of what is left of the side faces, so the shoulders run into the stem in one curve; it
        # never climbs past three quarters of the way to the shoulder line (the caps of the shoulders stay).
        stem = min(style["r_stem"] * bust_h, 0.3 * min(sizes["chest_w"], sizes["chest_d"]))
        high = min(style["round"] * bust_h, 0.75 * (line - bottom))
        if stem < 2.0:
            raise ValueError("no_room_for_a_stem")
        if high > 1.0:
            body = round_under(body, sizes["cx"], sizes["cy"], bottom, high, stem + 1.5, style["power"])
        sizes["r_stem"], sizes["r_foot"] = float(stem), float(max(style["r_foot"] * bust_h, 1.6 * stem))
        return body, float(bottom), sizes
    # the chest goes a millimetre into the foot (hidden there); the foot's top is the plane of the cut
    plug = under.offset(-0.6, M.JoinType.Round).extrude(1.3).translate([0.0, 0.0, bottom - 1.0])
    return body + plug, float(bottom), sizes


def classic_foot(M, S, extras, z_top, sizes, note):
    """
    The foot of the classic bust, its top face in the plane of the chest's flat cut.

    block: a low block, square with well rounded corners, a chamfer on its top edge and a small bevel at the bed. It
           stands out of the chest's underside by `grow` of the underside's width on every side (never less than the
           chamfer and a millimetre, so the underside lies wholly on the flat top; never wider than the shoulders
           unless the underside itself is). The name is raised on the flat of the front face, one line, as big as
           the face takes with a margin; a long name is set smaller, it never reaches the rounded corners.
    disc:  a low round disc with a rounded top edge that covers the underside; the name is bent round its front.
    """
    import numpy as np
    import trimesh
    h = float(sizes["height"])
    under = sizes["under"]
    bevel = min(0.4, 0.1 * h)
    if sizes["foot_kind"] in ("disc", "stem"):
        if sizes["foot_kind"] == "disc":
            rim = h
            edge = 0.38 * rim                                        # the rounded top edge
            cover = sizes.get("shadow") or under
            pts = np.vstack([np.asarray(p, dtype=np.float64) for p in (under + cover).to_polygons()])
            r = float(np.hypot(pts[:, 0], pts[:, 1]).max()) + edge * 0.3 + 1.0
            prof = [(0.0, 0.0), (r - bevel, 0.0), (r, bevel), (r, rim - edge)]
            prof += [(r - edge * (1 - np.cos(t)), rim - edge + edge * np.sin(t)) for t in np.linspace(0, np.pi / 2, 16)[1:]]
            prof += [(0.0, h)]
        else:
            # a round foot with a rounded edge, a hollow up to the stem, the stem; 2.5 mm of the stem end in the chest
            r, rs = float(sizes["r_foot"]), float(sizes["r_stem"])
            rim = 0.5 * h
            edge = 0.3 * rim
            cove = min(0.3 * h, r - edge - rs)
            prof = [(0.0, 0.0), (r - bevel, 0.0), (r, bevel), (r, rim - edge)]
            prof += [(r - edge * (1 - np.cos(t)), rim - edge + edge * np.sin(t)) for t in np.linspace(0, np.pi / 2, 16)[1:]]
            prof += [(rs + cove * (1 - np.sin(t)), rim + cove * (1 - np.cos(t))) for t in np.linspace(0, np.pi / 2, 16)]
            prof += [(rs, h + 2.5), (0.0, h + 2.5)]
        solid = M.CrossSection([np.array(prof, dtype=np.float64)]).revolve(160)
        note["foot_r"] = r
        try:
            band = rim - edge - bevel
            made = raised_name(M, S, extras, band * 0.66, r * np.radians(130), note)
            if made:
                cs, th = made
                raised = min(1.2, max(0.7, 0.08 * h))
                flat = cs.translate([0, bevel + (band - th) / 2]).extrude(raised + 0.4).refine_to_length(0.5)

                def bend(v):
                    # x runs round the disc, y is the height, the extrusion points out of it; 0.4 mm sits inside
                    ang, rho = v[0] / r, r - 0.4 + v[2]
                    return [rho * np.sin(ang), -rho * np.cos(ang), v[1]]

                solid = solid + flat.warp(bend)
                note["name_cap_mm"] = float(th)
        except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
            note["text_error"] = str(e)[:120]
    else:
        cham = min(3.0, 0.2 * h)
        grow = max(cham + 1.0, sizes["grow"] * sizes["chest_w"])
        grow = max(cham + 1.0, min(grow, 0.5 * (sizes["shoulders"] - sizes["chest_w"])))
        # the whole figure stands over the flat top: its shadow (classic_shape) as well as the underside; the block keeps
        # its old size round the chest where nothing hangs out, and reaches out (off centre if need be) where something does
        cover = under + sizes["shadow"] if sizes.get("shadow") is not None else under
        sx0, sy0, sx1, sy1 = cover.bounds()
        reach = cham + 1.0
        for _ in range(10):
            xl, xh = min(-sizes["chest_w"] / 2 - grow, sx0 - reach), max(sizes["chest_w"] / 2 + grow, sx1 + reach)
            yl, yh = min(-sizes["chest_d"] / 2 - grow, sy0 - reach), max(sizes["chest_d"] / 2 + grow, sy1 + reach)
            w, d, ox, oy = xh - xl, yh - yl, (xl + xh) / 2, (yl + yh) / 2
            rad = sizes["corner"] * min(w, d)
            outline = S.rounded_rect(M, w, d, rad).translate([-w / 2, -d / 2])
            # the whole underside and the figure's shadow lie on the flat top, inside the chamfer
            if (cover.translate([-ox, -oy]) - outline.offset(-cham - 0.3, M.JoinType.Round, 2.0, 48)).area() <= 0.01:
                break
            grow += 1.0
            reach += 1.0
        sizes = dict(sizes, cx=sizes["cx"] + ox, cy=sizes["cy"] + oy)
        layers = [outline.offset(-bevel, M.JoinType.Round, 2.0, 48).extrude(0.01),
                  outline.extrude(h - cham - bevel).translate([0, 0, bevel]),
                  outline.offset(-cham, M.JoinType.Round, 2.0, 48).extrude(0.01).translate([0, 0, h - 0.01])]
        solid = M.Manifold.batch_hull(layers)
        note["block_w_mm"], note["block_d_mm"] = float(w), float(d)
        try:
            face_h = h - cham
            made = raised_name(M, S, extras, face_h * 0.6, (w - 2 * rad) * 0.92, note)
            if made:
                cs, th = made
                raised = min(1.2, max(0.7, 0.08 * h))
                flat = cs.extrude(raised + 0.3)
                # up stays up, the extrusion points at the viewer (-Y); 0.3 mm sits inside the block
                solid = solid + flat.rotate([90, 0, 0]).translate([0, -d / 2 + 0.3, (face_h - th) / 2])
                name_outline(cs, _mx(("t", [sizes["cx"], sizes["cy"] - d / 2 + 0.3, z_top - h + (face_h - th) / 2]), ("x", 90)), 0.0, raised + 0.3)
                note["name_cap_mm"] = float(th)
        except Exception as e:  # noqa: BLE001
            note["text_error"] = str(e)[:120]
    mesh = solid.translate([sizes["cx"], sizes["cy"], z_top - h]).to_mesh()
    note["pedestal_height"] = round(h, 1)
    note["block_h_mm"] = h
    return trimesh.Trimesh(vertices=np.asarray(mesh.vert_properties)[:, :3], faces=np.asarray(mesh.tri_verts), process=True), note


def raised_name(M, S, extras, cap, width, note):
    """The name in capitals as a flat outline `cap` tall, no wider than `width`, centred on x, standing on y = 0."""
    import os
    name = str(extras.get("name", "")).strip()[:24]
    font = extras.get("font")
    if not name or not font or not os.path.isfile(font):
        return None
    cs, info = S.text(M, [name.upper()], font, cap)
    tw, th = S.size(cs)
    if tw > width:
        cs = S.fit(cs, width_mm=width)
        tw, th = S.size(cs)
    bx, by, _, _ = cs.bounds()
    note["engraved_lines"] = 1
    if th < 3.0:
        note["small_text_mm"] = round(float(th), 1)
    if info.get("missing_chars"):
        note["missing_chars"] = info["missing_chars"]
    return cs.translate([-bx - tw / 2, -by]), th


def socle_mesh(M, S, cx, cy, extras, z_top, overlap, sizes, note):
    """
    Turned foot of a modern bust, from the bed up: a round band that carries the name (capitals, bent round the
    band, facing the viewer at -Y), a bead, a hollow waist and a collar under the chest.
    """
    import numpy as np
    import trimesh

    height, band, r_foot, r_top = sizes["foot"], sizes["band"], sizes["r_foot"], sizes["r_top"]
    edge = min(1.2, band * 0.15)
    bead = max(0.8, band * 0.12)
    collar = sizes.get("collar_h", max(1.2, height * 0.06))
    r_collar = sizes.get("r_collar", r_top * 1.22)
    flare = r_collar - r_top                                  # 45 degrees, prints without supports
    x0, y0 = r_foot * 0.95, band + bead
    y1 = height - collar                                      # the waist is narrowest here and meets the chest; the flare and the collar above it lie inside the chest
    total = y1 + flare + collar + overlap
    prof = [(0.0, 0.0), (r_foot - edge, 0.0), (r_foot, edge), (r_foot, band), (x0, y0)]
    for t in np.linspace(0.0, 1.0, 28)[1:]:
        # a hollow: it leaves the band flat and arrives upright at the waist
        prof.append((r_top + (x0 - r_top) * (1 - np.sin(t * np.pi / 2)), y0 + (y1 - y0) * (1 - np.cos(t * np.pi / 2))))
    if flare > 1e-6:
        prof.append((r_collar, y1 + flare))
    prof += [(r_collar, total), (0.0, total)]
    solid = M.CrossSection([np.array(prof, dtype=np.float64)]).revolve(144)

    try:
        made = raised_name(M, S, extras, band * 0.46, r_foot * np.radians(140), note)
        if made:
            cs, th = made
            raised = max(0.7, band * 0.09)
            flat = cs.translate([0, edge + (band - edge - th) / 2]).extrude(raised + 0.4).refine_to_length(0.5)

            def bend(v):
                # x runs round the band, y is the height, the extrusion points out of the band; 0.4 mm sits inside it
                a, rho = v[0] / r_foot, r_foot - 0.4 + v[2]
                return [rho * np.sin(a), -rho * np.cos(a), v[1]]

            solid = solid + flat.warp(bend)
    except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
        note["text_error"] = str(e)[:120]

    mesh = solid.translate([cx, cy, z_top - total]).to_mesh()
    note["pedestal"] = "socle"
    note["pedestal_height"] = round(float(total - overlap), 1)
    return trimesh.Trimesh(vertices=np.asarray(mesh.vert_properties)[:, :3], faces=np.asarray(mesh.tri_verts), process=True), note


def antique_mesh(M, S, cx, cy, extras, z_top, overlap, sizes, note):
    """
    Socle of a Roman bust, from the bed up: a wide foot with a rounded edge, a deep hollow, a drum with a rounded
    shoulder, and on it the small tablet that carries the name and the bust.
    """
    import numpy as np
    import trimesh

    height, r_foot, r_drum, r_waist = sizes["foot"], sizes["r_foot"], sizes["r_drum"], sizes["r_waist"]
    tab_h, tab_w, tab_d = sizes["tablet_h"], sizes["tablet_w"], sizes["tablet_d"]
    turned = height - tab_h
    foot_h, drum_h = turned * 0.26, turned * 0.34
    hollow = turned - foot_h - drum_h

    def arc(xc, yc, rad, a0, a1, n=10):
        t = np.radians(np.linspace(a0, a1, n))
        return [(xc + rad * np.cos(k), yc + rad * np.sin(k)) for k in t]

    rf = foot_h / 2                                           # the edge of the foot is half a circle
    prof = [(0.0, 0.0), (r_foot - rf, 0.0)] + arc(r_foot - rf, rf, rf, -90, 90)
    x0, y0, y1 = r_foot - rf - 0.2, foot_h, foot_h + hollow
    for t in np.linspace(0.0, 1.0, 26)[1:-1]:
        # the hollow: in from the foot, narrowest a little above the middle, out again to the drum
        bulge = np.sin(t * np.pi) ** 0.8
        line = x0 + (r_drum - x0) * t
        prof.append((line - (line - r_waist) * bulge, y0 + (y1 - y0) * t))
    rd = drum_h * 0.3
    prof += [(r_drum, y1)] + arc(r_drum - rd, turned - rd, rd, 0, 90)[1:] + [(0.0, turned)]
    solid = M.CrossSection([np.array(prof, dtype=np.float64)]).revolve(144)

    tablet = S.rounded_rect(M, tab_w, tab_d, min(1.0, tab_h * 0.1)).translate([-tab_w / 2, -tab_d / 2]).extrude(tab_h + overlap + 0.3).translate([0, 0, turned - 0.3])
    solid = solid + tablet
    try:
        made = raised_name(M, S, extras, tab_h * 0.5, tab_w * 0.86, note)
        if made:
            cs, th = made
            raised = max(0.7, tab_h * 0.1)
            flat = cs.extrude(raised + 0.3)
            # up stays up, the extrusion points at the viewer (-Y); 0.3 mm sits inside the tablet
            solid = solid + flat.rotate([90, 0, 0]).translate([0, -tab_d / 2 + 0.3, turned + (tab_h - th) / 2])
    except Exception as e:  # noqa: BLE001
        note["text_error"] = str(e)[:120]

    mesh = solid.translate([cx, cy, z_top - overlap - height]).to_mesh()
    note["pedestal"] = "antique"
    note["pedestal_height"] = round(float(height), 1)
    return trimesh.Trimesh(vertices=np.asarray(mesh.vert_properties)[:, :3], faces=np.asarray(mesh.tri_verts), process=True), note


def cad_to_stl(src, dst, lin=0.05, ang=0.3):
    """STEP/IGES/BREP → STL through OpenCascade (same kernel FreeCAD uses)."""
    import cadquery as cq
    from cadquery import exporters
    ext = src.lower().rsplit(".", 1)[-1]
    if ext in ("step", "stp"):
        shape = cq.importers.importStep(src)
    elif ext in ("iges", "igs"):
        # cadquery has no IGES importer; use OCP directly
        from OCP.IGESControl import IGESControl_Reader
        from OCP.IFSelect import IFSelect_RetDone
        reader = IGESControl_Reader()
        if reader.ReadFile(src) != IFSelect_RetDone:
            raise ValueError("cannot read IGES")
        reader.TransferRoots()
        shape = cq.Workplane("XY").newObject([cq.Shape.cast(reader.OneShape())])
    elif ext == "brep":
        from OCP.BRepTools import BRepTools
        from OCP.TopoDS import TopoDS_Shape
        from OCP.BRep import BRep_Builder
        s = TopoDS_Shape()
        BRepTools.Read_s(s, src, BRep_Builder())
        shape = cq.Workplane("XY").newObject([cq.Shape.cast(s)])
    else:
        raise ValueError("unsupported CAD format " + ext)
    exporters.export(shape, dst, exportType="STL", tolerance=lin, angularTolerance=ang)


def moved(m, T, M):
    """Applies the 4x4 matrix M to the mesh and returns the transform from the input file to the mesh now (T, then M)."""
    import numpy as np
    m.apply_transform(M)
    return np.asarray(M) @ T


def pack_matrices(T, TF, TS, seat, T_seat, planes=None, risers=None):
    """
    What the browser needs to lay the coloured GLB exactly over the printed STL: 4x4 matrices (row-major, 16 numbers) from
    the coordinates of the input file into the output, the whole figure (full_out) and the source (source_out); and the
    height in the output where the figure stands on its base (0: no base, or a cut). `seat` is that height in the
    coordinates the mesh had when T_seat was valid.
    """
    import numpy as np
    pack = {"to_out": [round(float(x), 7) for x in np.asarray(T).reshape(-1)]}
    if TF is not None:
        pack["to_full"] = [round(float(x), 7) for x in np.asarray(TF).reshape(-1)]
    if TS is not None:
        pack["to_source"] = [round(float(x), 7) for x in np.asarray(TS).reshape(-1)]
    z = 0.0
    if seat:
        z = float((np.asarray(T) @ np.linalg.inv(T_seat) @ np.array([0.0, 0.0, float(seat), 1.0]))[2])
    pack["base_top_z"] = round(max(0.0, z), 3)
    if risers:
        # the steps of a pet base ([x0, y0, x1, y1, top] in the coordinates of T_seat) in the output: drawn as the base
        Mx = np.asarray(T) @ np.linalg.inv(T_seat)
        boxes = []
        for x0, y0, x1, y1, zt in risers:
            a = Mx @ np.array([x0, y0, zt, 1.0])
            b = Mx @ np.array([x1, y1, zt, 1.0])
            boxes.append([round(float(min(a[0], b[0])), 3), round(float(min(a[1], b[1])), 3),
                          round(float(max(a[0], b[0])), 3), round(float(max(a[1], b[1])), 3), round(float(a[2]), 3)])
        pack["risers"] = boxes
    if planes:
        # the planes that cut the body (in the coordinates of T_seat) in the output: [nx, ny, nz, d], kept where n.x >= d
        Mx = np.asarray(T) @ np.linalg.inv(T_seat)
        A = Mx[:3, :3]
        clip = []
        for normal, offset in planes:
            n = np.asarray(normal, dtype=float)
            n = n / np.linalg.norm(n)
            p = Mx @ np.append(n * float(offset), 1.0)
            n2 = np.linalg.inv(A).T @ n
            n2 = n2 / np.linalg.norm(n2)
            clip.append([round(float(c), 6) for c in n2] + [round(float(np.dot(n2, p[:3])), 4)])
        pack["clip"] = clip
    return pack


# how far a part of the figure may be from the faceted surface, as a share of the figure's largest size: facets stay under 1 %,
# a wheel cut to a chord, a stick or a dart that the collapse took away were 5-25 % (the owner, 4 Dec 2026: "seseknuté zadní kolo")
LOWPOLY_SHAPE_SHARE = 0.02


def shape_lost(m, thin):
    """
    The farthest a point of the figure lies from the faceted one, in the figure's units, when that is more than facets make
    (LOWPOLY_SHAPE_SHARE of the largest size); None when the shape is kept, or when it cannot be measured (no scipy).
    """
    try:
        import numpy as np
        import trimesh
        from scipy.spatial import cKDTree
        try:
            pts, _ = trimesh.sample.sample_surface(thin, 150000, seed=1)
        except TypeError:
            pts, _ = trimesh.sample.sample_surface(thin, 150000)
        v = np.asarray(m.vertices)
        far = float(cKDTree(np.asarray(pts)).query(v[:: max(1, len(v) // 40000)])[0].max())
    except Exception:  # noqa: BLE001 - the other checks still stand
        return None
    return far if far > LOWPOLY_SHAPE_SHARE * float(max(m.extents)) else None


def lowpoly(m, faces, note):
    """
    The closed figure as a faceted ("low-poly") model of about `faces` triangles: quadric edge collapse, then the same
    cleanup and mending as decimate_tool. A result is taken only when it is watertight, one body per body it came with and
    within 3 % of the volume and no part of the figure is lost or cut (shape_lost); tries at twice and four times the faces follow,
    else the figure stays smooth and note["lowpoly_error"]
    says why. Writes note["lowpoly_faces"] (the triangles of the figure) on success. Returns the mesh.
    """
    import os
    import trimesh
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    from decimate_tool import cleanup, mend
    faces = int(max(100, min(20000, faces)))
    came = len(m.faces)
    if came <= faces * 1.15:
        # already faceted (the figure kept beside a finished model): nothing more to collapse
        note["lowpoly_faces"] = came
        return m
    volume, bodies = float(m.volume), int(m.body_count)
    reason = "no_volume"
    if volume > 0:
        for goal in (faces, faces * 2, faces * 4):
            if goal >= came:
                break
            for aggression in (7, 5):
                try:
                    thin = m
                    for _ in range(4):
                        # a detailed figure does not reach a small goal in one pass (300 000 faces ended at 5 000): go on from the result
                        step = len(thin.faces)
                        thin, how = mend(cleanup(thin.simplify_quadric_decimation(face_count=goal, aggression=aggression)))
                        if len(thin.faces) <= goal * 1.1 or len(thin.faces) >= step * 0.95 or not thin.is_watertight:
                            break
                except Exception as e:  # noqa: BLE001 - the smooth figure is better than none
                    reason = "decimate_failed: " + str(e)[:80]
                    continue
                if not thin.is_watertight:
                    reason = "not_watertight"
                elif int(thin.body_count) > bodies:
                    reason = "split"
                elif abs(float(thin.volume) / volume - 1) > 0.03:
                    reason = "volume %.1f %%" % ((float(thin.volume) / volume - 1) * 100)
                elif (moved := shape_lost(m, thin)) is not None:
                    reason = "shape %.1f mm" % moved
                else:
                    note["lowpoly_faces"] = int(len(thin.faces))
                    note["lowpoly_volume_pct"] = round((float(thin.volume) / volume - 1) * 100, 2)
                    if goal != faces:
                        note["lowpoly_coarse_limit"] = True
                    return trimesh.Trimesh(thin.vertices, thin.faces, process=False)
    note["lowpoly_error"] = reason
    return m


def close_pits(box, note, again=False, verify=True):
    """
    The guard against small blind cavities in a figure (pit_tool.py, docs/AX.md §16): box[0] is the figure, replaced by the one
    with its pits closed. The first call writes note["pits"] (found), ["dimples"] (small relief, left alone), ["pits_filled"]
    and ["pits_left"]; a call with `again` (after the facets were made) only updates ["pits_left"] and adds what it closed.
    A failure is written to note["pit_error"] and the figure stays as it was.
    """
    import os
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    try:
        import pit_tool
        made, found = pit_tool.fill(box[0])
        filled = int(found.get("pits_filled", 0))
        if not again:
            note["pits"], note["dimples"], note["pits_filled"] = int(found["pits"]), int(found["dimples"]), filled
            if found["pits"]:
                note["pit_depth"] = round(float(found["pit_depth_mm"]), 2)
        else:
            note["pits_after_facets"] = int(found["pits"])
            note["pits_filled"] = int(note.get("pits_filled", 0)) + filled
        if "pit_fill_error" in found:
            note["pit_error"] = found["pit_fill_error"]
        left = int(found["pits"])
        if filled:
            box[0] = made
            # what a closing leaves is counted, not assumed (not here when the facets follow: the count after them is the one that stands)
            left = int(pit_tool.detect(made)["pits"]) if verify else 0
        note["pits_left"] = left
    except Exception as e:  # noqa: BLE001 - the figure as it came is better than none
        note["pit_error"] = str(e)[:120]


def main(argv):
    if len(argv) < 2:
        fail("usage")
    cmd = argv[1]
    try:
        if cmd == "probe":
            import trimesh
            try:
                import pymeshfix  # noqa: F401
                pf = True
            except Exception:
                pf = False
            try:
                import cadquery  # noqa: F401
                cad = True
            except Exception:
                cad = False
            out({"ok": True, "trimesh": trimesh.__version__, "pymeshfix": pf, "cad": cad})
        if cmd == "check":
            above = int(float(argv[3])) if len(argv) > 3 else FAST_CHECK_ABOVE
            out(fast_report(argv[2], above) or report(load(argv[2])))
        if cmd == "convert":
            m = load(argv[2])
            m.export(argv[3], file_type="stl")
            out(report(m, {"out": argv[3]}))
        if cmd == "normalize":
            import numpy as np
            import trimesh
            # like load(): never decode textures, the GLB keeps them for the colour preview (OOM 22 Nov 2026)
            m = trimesh.load(argv[2], force="mesh", **({"skip_materials": True} if str(argv[2]).lower().endswith((".glb", ".gltf")) else {}))
            if isinstance(m, trimesh.Scene):
                m = trimesh.util.concatenate(list(m.geometry.values()))
            if str(argv[2]).lower().endswith((".glb", ".gltf")):
                # UV seams split a textured mesh into hundreds of open shards; welded back before any repair (22 Nov 2026)
                m.merge_vertices(merge_tex=True, merge_norm=True)
            if m.is_empty or len(m.faces) == 0:
                raise ValueError("mesh has no faces")
            target = float(argv[4])
            RT, TM = trimesh.transformations.rotation_matrix, trimesh.transformations.translation_matrix
            T, TF, TS, seat, T_seat = np.eye(4), None, None, 0.0, np.eye(4)
            clip_planes = []
            parts = None
            if len(argv) > 5 and argv[5] == "1":
                # glTF is Y-up; printers are Z-up: rotate +90 degrees about X
                T = moved(m, T, RT(np.pi / 2, [1, 0, 0]))
            ext = float(max(m.extents))
            if ext <= 0:
                raise ValueError("degenerate mesh")
            opts = set((argv[6] if len(argv) > 6 else "").split(","))
            try:
                extras = json.loads(argv[7]) if len(argv) > 7 and argv[7] else {}
            except ValueError:
                extras = {}
            ped_note = {}
            ped_delta = 0.0     # how much higher the base is than it would be without the customer's say (docs/X.md): the figure keeps its size
            under = [0.0]       # extras "figure_height" (a trophy, docs/AX.md §9): all that the base adds below the figure; the size asked for is the figure's own height

            def fit(mm):
                # a bust's size is its height (Roman, 24 Nov 2026: "110 = the height of the bust"; on a wide plate the
                # longest side was the plate and the bust came out 93 mm tall); never wider than 1.8 times the size asked for
                e = mm.extents.copy()
                e[2] -= under[0] if under[0] > 0 else ped_delta      # the base the customer asked for is added to the figure, not taken from it
                return fit_ext(e)

            def fit_ext(e):
                if extras.get("height") and float(e[2]) > 0:
                    return min(target / float(e[2]), 1.8 * target / float(max(e)), max(target, 250.0) / float(max(e)))
                return target / float(max(e))

            T = moved(m, T, np.diag([target / ext] * 3 + [1.0]))
            if len(m.faces) > 2_500_000:
                # Meshy's 4k geometry of a head is eight million triangles (14 Nov 2026): the steps below ran over ten
                # minutes on it. Merged exactly, within a tolerance far under a layer, until the rest can work.
                try:
                    whole_man, came = as_manifold(m), len(m.faces)
                    if not whole_man.is_empty():
                        for share in (0.0003, 0.0005, 0.0008, 0.0012):
                            slim = whole_man.simplify(target * share)
                            if slim.num_tri() <= 2_500_000:
                                break
                        thin = from_manifold(slim)
                        if len(thin.faces):
                            m = thin
                            ped_note["thinned_from"] = came
                except Exception as e:  # noqa: BLE001 - the model as it came is better than none
                    ped_note["thin_error"] = str(e)[:120]
            m = thin_early(m, ped_note)
            removed = 0
            if "clean" in opts:
                # generated meshes carry tiny floating fragments; keep everything that is a real part (glasses, hair)
                parts = m.split(only_watertight=False)
                if len(parts) > 1:
                    limit = target * 0.02
                    keep = [p for p in parts if float(max(p.extents)) >= limit]
                    removed = len(parts) - len(keep)
                    if keep and removed:
                        m = trimesh.util.concatenate(keep)
            if extras.get("strip_pedestal"):
                m = without_pedestal(m)
            T = moved(m, T, TM(-m.bounds[0]))
            if "solid" in opts:
                m = solidify(m, target, None)
                if len(m.faces) > 400000 and m.is_watertight:
                    # a detailed generation arrives with millions of faces; 0.02 mm is far below what a nozzle shows
                    m = simplified(m, 0.012)
            front = str(extras.get("front", "keep"))
            pitch = max(-15.0, min(15.0, float(extras.get("pitch", 0) or 0)))
            shift = max(-0.2, min(0.2, float(extras.get("cut_shift", 0) or 0)))
            pre_turns = {"right": 3, "back": 2, "left": 1}.get(front, 0) if front != "auto" and (pitch or shift or extras.get("full_out")) else None
            if pre_turns is not None:
                # a fixed turn is made before the cut, so the tilt below is about the axis across the face
                if pre_turns:
                    T = moved(m, T, RT(pre_turns * np.pi / 2, [0, 0, 1]))
                    ped_note["turned"] = pre_turns * 90
                T = moved(m, T, TM(-m.bounds[0]))
            full = m.copy() if extras.get("full_out") and extras.get("cut") == "bust" and m.is_watertight else None
            TF = T.copy() if full is not None else None
            if pitch and pre_turns is not None and m.is_watertight:
                # the front looks to -Y: a positive pitch leans the head towards it, about X through the centre of mass
                try:
                    T = moved(m, T, RT(np.radians(pitch), [1, 0, 0], point=m.center_mass))
                    T = moved(m, T, TM([0, 0, -float(m.bounds[0][2])]))
                    T = moved(m, T, np.diag([fit(m)] * 3 + [1.0]))
                    ped_note["pitch"] = pitch
                except Exception as e:  # noqa: BLE001 - the model upright is better than none
                    ped_note["pitch_error"] = str(e)[:120]
            if extras.get("cut") == "bust" and m.is_watertight:
                before = float(m.extents[2])
                m = bust_cut(m, shift)
                if shift and float(m.extents[2]) != before:
                    ped_note["cut_shift"] = shift
                if float(m.extents[2]) < before - 0.01:
                    ped_note["bust_cut"] = True
                    T = moved(m, T, np.diag([fit(m)] * 3 + [1.0]))
            if pre_turns is not None:
                turns = 0
            else:
                turns = face_front(m, int(extras.get("front_prior") or 0) % 4) if front == "auto" else {"right": 3, "back": 2, "left": 1}.get(front, 0)      # where the face looks now, seen from the front
            if turns:
                T = moved(m, T, RT(turns * np.pi / 2, [0, 0, 1]))
                ped_note["turned"] = turns * 90
                if full is not None:
                    TF = moved(full, TF, RT(turns * np.pi / 2, [0, 0, 1]))
            # a pet or a whole figure made of a picture (docs/X.md §10): front_tool.py found the side the picture shows, and
            # that side comes to -Y by this turn (any angle; a bust keeps its own `front`)
            turn_deg = float(extras.get("turn_deg") or 0) % 360.0
            if turn_deg and not turns and pre_turns is None and front != "auto":
                T = moved(m, T, RT(np.radians(turn_deg), [0, 0, 1]))
                ped_note["turned"] = round(turn_deg, 1)
            if full is not None:
                # the whole figure before the cut and the tilt, facing the front: the cut can be moved down again later
                TF = moved(full, TF, TM(-full.bounds[0]))
                full.export(str(extras["full_out"]), file_type="stl")
            T = moved(m, T, TM(-m.bounds[0]))
            pet = bool(extras.get("pet"))
            if pet and m.is_watertight:
                # a pet figurine (pet_kind.py): the tabletop miniature is grown and smoothed here, once; the stored
                # figure below is the grown one, so another base later starts from it
                import os
                sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
                import pet_kind
                if str(extras.get("sex", "")) == "female":
                    # a girl (Roman, 14 Dec 2026): what the generator hangs under the belly goes, before anything is measured
                    # or grown and before the source is kept, so another base later keeps her as she is
                    try:
                        m, belly = pet_kind.smooth_belly(m, [str(p) for p in extras.get("glbs") or []], T)
                        ped_note.update(belly)
                        T = moved(m, T, TM(-m.bounds[0]))
                    except Exception as e:  # noqa: BLE001 - the figure as it came is better than none
                        ped_note["belly_error"] = str(e)[:120]
                try:
                    if extras.get("style") == "miniature":
                        m, grown = pet_kind.thicken(m, target, int(extras.get("roughness", 2) or 2))
                        ped_note.update(grown)
                        T = moved(m, T, TM(-m.bounds[0]))
                    else:
                        ped_note["thinnest_mm"] = pet_kind.thinnest(m)
                except Exception as e:  # noqa: BLE001 - the figure as it came is better than none
                    ped_note["pet_error"] = str(e)[:120]
                try:
                    # legs that end without a paw (the photo hid them: snow, grass, a blanket): the page says so
                    without = len(pet_kind.stumps(m))
                    if without:
                        ped_note["stumps"] = without
                except Exception:  # noqa: BLE001 - a measurement more, never a reason to lose the figure
                    pass
            guard_pits = extras.get("pits") == "fill" and m.is_watertight
            if guard_pits:
                # small blind cavities (the finger holes of a bowling ball, docs/AX.md §16) are closed before the facets are made
                # and before the source is kept: the faceted style turns each into a ragged notch that reads as a damaged print
                close_pits(m_box := [m], ped_note, verify=extras.get("style") != "lowpoly")
                m = m_box[0]
            if extras.get("style") == "lowpoly" and m.is_watertight:
                # the faceted look (docs/X.md, "Hranatý styl"): after the cut and the pet's thinning, before the source is kept, so a
                # base changed later stays faceted; the base and the name are built smooth below
                try:
                    smooth_faces = len(m.faces)
                    m = lowpoly(m, float(extras.get("faces") or 1200), ped_note)
                    T = moved(m, T, TM(-m.bounds[0]))
                    if pet and "lowpoly_faces" in ped_note:
                        ped_note["thinnest_mm"] = pet_kind.thinnest(m)
                    if guard_pits and len(m.faces) != smooth_faces:
                        # the guard on the finished figure: the collapse itself must not leave a pit (one more closing if it did)
                        close_pits(m_box := [m], ped_note, again=True)
                        m = m_box[0]
                except Exception as e:  # noqa: BLE001 - the smooth figure is better than none
                    ped_note["lowpoly_error"] = str(e)[:120]
            if extras.get("source_out"):
                # the figure alone, closed and facing the front: a different base later costs no new generation
                m.export(str(extras["source_out"]), file_type="stl")
                TS = T.copy()
            if extras.get("tidy") and m.is_watertight:
                # loose strands and flaps need supports and snap off; the stored source above keeps them
                try:
                    m, share = trim_loose(m, target)
                    if share > 0:
                        ped_note["trimmed_share"] = round(share, 4)
                except Exception as e:  # noqa: BLE001 - never lose the model over a cosmetic step
                    ped_note["trim_error"] = str(e)[:120]
            sink = min(0.4, max(0.0, float(extras.get("sink", 0) or 0)))
            if sink > 0 and m.is_watertight:
                # "lower into the base": more of the chest goes, the stored source above stays whole
                try:
                    lowered = from_manifold(as_manifold(m).trim_by_plane([0, 0, 1], float(m.bounds[0][2]) + sink * float(m.extents[2])))
                    if len(lowered.faces) and lowered.is_watertight:
                        m = lowered
                        T = moved(m, T, TM([0, 0, -float(m.bounds[0][2])]))
                        ped_note["sink"] = sink
                except Exception:
                    pass
            kind = str(extras.get("pedestal", "round"))
            if pet and "pedestal" in opts and m.is_watertight:
                try:
                    # the height asked for is the height in the finished file, the base is built before the figure is scaled to its size:
                    # a second round corrects the height by the scale the first one came out with
                    m_in, T_in, ask = m, T.copy(), dict(extras)
                    wanted = float(extras.get("ped_h") or 0)
                    for attempt in range(2):
                        clear_names()
                        m, T = m_in.copy(), T_in.copy()
                        m, stood = pet_kind.stand(m, kind, ask, target)
                        ped_note.update(stood)
                        parts = safe_parts(m, float(stood.get("seat_z", 0.0))) if "solid" in opts and extras.get("parts") else None
                        seat, T_seat = float(ped_note.pop("seat_z", 0.0)), T.copy()
                        risers = ped_note.pop("risers", None)
                        T = moved(m, T, TM(-m.bounds[0]))
                        ext = m.extents.copy()
                        ext[2] -= float(ped_note.get("pedestal_height", 0.0)) - float(ped_note.get("pedestal_auto", ped_note.get("pedestal_height", 0.0)))
                        factor = target / float(max(ext))
                        got = float(ped_note.get("pedestal_height", 0.0)) * factor
                        if attempt == 0 and wanted > 0 and got > 0 and abs(got - wanted) > 0.4 and 0.5 < wanted / got < 2.0:
                            ask["ped_h"] = float(ped_note["pedestal_height"]) * wanted / got
                            continue
                        break
                    T = moved(m, T, np.diag([factor] * 3 + [1.0]))
                    if "pedestal_height" in ped_note:
                        ped_note["pedestal_h_mm"] = round(float(ped_note["pedestal_height"]) * factor, 1)
                        ped_note["pedestal_auto_mm"] = round(float(ped_note.get("pedestal_auto", ped_note["pedestal_height"])) * factor, 1)
                    # the figure got a little smaller to make room for its base: its thinnest place with it
                    if "thinnest_mm" in ped_note:
                        ped_note["thinnest_mm"] = round(float(ped_note["thinnest_mm"]) * factor, 1)
                    ped_note["figure_scale"] = round(factor, 4)
                    m.export(argv[3], file_type="stl")
                    if parts is not None and len(parts) == len(m.faces) and (parts == 1).any() and (parts == 0).any():
                        parts.tofile(argv[3] + ".parts")
                        ped_note["parts"] = {"file": argv[3] + ".parts", "counts": [int((parts == k).sum()) for k in range(3)]}
                    ped_note.update(pack_matrices(T, TF, TS, seat, T_seat, risers=risers))
                    out(report(m, dict({"out": argv[3], "removed_fragments": removed}, **ped_note)))
                except SystemExit:
                    raise
                except Exception as e:  # noqa: BLE001 - fall back to the plain round base below
                    ped_note["stand_error"] = str(e)[:120]
                    kind = "round"
            if "pedestal" in opts and kind != "none":
                # base under the figure: flat first layer, no supports under a ragged cut, stands on a shelf
                on_bottom = str(extras.get("seat", "")) == "bottom"
                # a whole figure from a photo stands on its lowest feet (feet_seat; 9 Dec 2026); a bust's own styles keep the chest's seat
                on_feet = str(extras.get("seat", "")) == "feet" and kind not in tuple(BUST_STYLES)
                reach = 0.0
                if on_feet:
                    z_seat, cx, cy, r, feet_overlap, contact, reach = feet_seat(m, target)
                    ped_note["seat"] = "feet"
                    ped_note["contact_mm2"] = round(contact, 1)
                else:
                    z_seat, cx, cy, r = bottom_seat(m) if on_bottom else seat_of(m)
                # a trophy's statuette (the owner, 3 Dec 2026: "nejmenší strana může být i 25 %, hlavně aby stály a nepřevracely se"):
                # the least side is a quarter of the height, the base reaches an eighth of the height beyond the centre of mass
                trophy_seat = on_bottom and bool(extras.get("trophy"))
                r = max(r, target * (TROPHY_MIN_SIDE / 2 if trophy_seat else 0.18))
                r = min(r, float(max(m.extents[0], m.extents[1])) * 0.55)   # never much wider than the figure itself
                r = max(r, reach)                                            # but every foot on the ground stands on it
                ped_h = max(3.0, target * 0.05)
                # how far the base reaches into the figure: a statuette on its own flat bottom needs only what joins the two
                # (the owner, 3 Dec 2026: "boty zabořené do podstavce": 2 % of the height hid the soles of a player's shoes);
                # a whole figure from a photo as much as the pet's paws (feet_seat, 9 Dec 2026: 3.5 % hid a sitting puppy's paws)
                overlap = feet_overlap if on_feet else bottom_overlap(m, target) if on_bottom else max(2.0, target * 0.035)
                if on_feet:
                    ped_note["overlap_mm"] = round(overlap, 2)
                stab = {"base_grown_for_stability": False}
                stab_min_r = 0.0
                stab_side = 0.0
                if m.is_watertight and kind not in ("none", "cut"):
                    # stability (docs/X.md): the base holds the weight of the figure. Its half width is at least 17.5 % of the figure's
                    # height (the shorter side 35 %) and reaches 15 % of that height (12 mm at least) beyond the centre of mass; a
                    # figure that leans gets the base moved halfway towards its weight. The height of the model stays the figure's.
                    try:
                        fig_h = float(m.extents[2])
                        com = np.asarray(m.center_mass[:2], dtype=float)
                        keep = max(8.0, TROPHY_MIN_SIDE / 2 * fig_h) if trophy_seat else max(12.0, 0.15 * fig_h)
                        least_r = TROPHY_MIN_SIDE / 2 * fig_h if trophy_seat else 0.195 * 1.06 * fig_h
                        stab_min_r = least_r if trophy_seat else 0.175 * 1.06 * fig_h
                        if kind not in tuple(BUST_STYLES):
                            away = float(np.hypot(com[0] - cx, com[1] - cy))
                            sx, sy = (0.5 * (com[0] - cx), 0.5 * (com[1] - cy)) if away > 0.25 * r else (0.0, 0.0)
                            need = max(r + float(np.hypot(sx, sy)), least_r, float(np.hypot(com[0] - cx - sx, com[1] - cy - sy)) + keep)
                            if need > r + 0.5:
                                r, cx, cy = need, cx + sx, cy + sy
                                stab["base_grown_for_stability"] = True
                            # the least half side of a plinth that holds the weight, whatever stands on it (pedestal_mesh "contact_xy")
                            stab_side = 2 * max(least_r, float(np.hypot(com[0] - cx, com[1] - cy)) + keep)
                            stab["footprint_mm"] = [round(2 * r, 1), round(2 * r, 1)]
                    except Exception as e:  # noqa: BLE001 - the base as it was is better than none
                        stab["stability_error"] = str(e)[:80]
                if m.is_watertight and not (on_bottom or on_feet):
                    # a torn bottom (the generator's open edge, closed by the rebuild) is cut away: the cut goes
                    # just above the lowest smooth slice, so the chest ends in a clean edge, not in torn paper
                    try:
                        clean = clean_level(m, z_seat, target)
                    except Exception:  # noqa: BLE001
                        clean = z_seat
                    if clean > z_seat + 0.01:
                        ped_note["cut_raised"] = round(clean - z_seat, 2)
                        z_seat = clean
                whole = m
                shaped_kinds = tuple(BUST_STYLES)
                geometry = {}
                classic = "stand" in BUST_STYLES.get(kind, {})
                squared = 0.0
                for kind in ([kind, "round"] if kind in ("socle", "antique") or classic else [kind]):
                    m, ped, joined, geometry, squared = whole, None, None, {}, 0.0
                    ped_delta = 0.0
                    try:
                        sizes = None
                        z_base = float(z_seat)
                        if kind in shaped_kinds:
                            if not m.is_watertight:
                                raise ValueError("open_body")
                            # nothing of the figure may hang below the cut; then the chest gets the end the style asks for
                            body, z_base, sizes = bust_shape(kind, as_manifold(m).trim_by_plane([0, 0, 1], float(z_seat)), m, cx, cy, z_seat, r, overlap)
                            shaped = from_manifold(body)
                            if not (len(shaped.faces) and shaped.is_watertight):
                                raise ValueError("shape_failed")
                            m = shaped
                            squared = float(sizes.get("yaw", 0.0))      # the chest was set square: the whole body turned about Z by -yaw
                            ped_note["chest_added"] = sizes["added"]
                            ped_note["chest_enough"] = bool(sizes.get("chest_enough", False))
                        elif "cut_raised" in ped_note and m.is_watertight:
                            # the plain bases only overlap the figure; the torn millimetres would show above them
                            trimmed = from_manifold(as_manifold(m).trim_by_plane([0, 0, 1], float(z_seat)))
                            if len(trimmed.faces) and trimmed.is_watertight:
                                m = trimmed
                        if kind == "cut":
                            note = {"pedestal": "cut", "pedestal_height": 0.0}
                        else:
                            at = sizes or {}
                            if sizes:
                                self_h = "height" if sizes.get("kind") == "classic" else "foot"
                                auto_h = float(sizes[self_h])
                                note_h = {"pedestal_auto": round(auto_h, 1)}
                                if kind in ("socle", "antique", "classic_stem") and sizes.get("r_foot", 1e9) < stab_min_r:
                                    # a foot narrower than the rule: only its radius grows, the proportions of the rest are the style's
                                    sizes["r_foot"] = float(stab_min_r)
                                    stab["base_grown_for_stability"] = True
                                    stab["footprint_mm"] = [round(2 * stab_min_r, 1)] * 2
                                want = float(extras.get("ped_h") or 0)
                                if want > 0:
                                    e = m.extents.copy()
                                    e[2] += auto_h
                                    want = want / fit_ext(e)
                                if want > 0 and kind != "cut":
                                    # a base of the bust keeps its proportions (the widths follow the figure), only its height is the customer's:
                                    # within 60 to 160 % of what it would be, else the band or the tablet would not fit
                                    sizes[self_h] = float(min(1.6 * auto_h, max(0.6 * auto_h, want)))
                                    if kind == "socle":
                                        sizes["collar_h"] = max(1.2, sizes[self_h] * 0.06)
                            own = extras
                            if not sizes and float(extras.get("ped_h") or 0) > 0:
                                # the height asked for is the height in the finished file: the figure is scaled with its base, by about this
                                auto_final = {"column": ped_h * 2.2, "plaque": max(ped_h * 2.6, 12.0)}.get("plaque" if trophy_plinth(kind, extras) else kind, ped_h)
                                e = m.extents.copy()
                                if not extras.get("figure_height"):
                                    e[2] += auto_final
                                own = dict(extras, ped_h=float(extras["ped_h"]) / fit_ext(e))
                            if extras.get("trophy"):
                                # the figure's footprint, for a plinth that holds the whole of it (pedestal_mesh "plaque")
                                own = dict(own, figure_xy=[float(m.extents[0]), float(m.extents[1])])
                                if kind in TROPHY_LETTERED or side_lines(kind, extras) or str(extras.get("place", "")).strip():
                                    # how many millimetres of the finished file one unit of the model is here: the lettered bases
                                    # say their capitals, faces and least heights in real millimetres (lettered_plinth)
                                    e = m.extents.copy()
                                    if not extras.get("figure_height"):
                                        e[2] += float(own.get("ped_h") or 0) or max(ped_h * 2.6, 12.0)
                                    own = dict(own, unit=float(fit_ext(e)))
                                if on_bottom:
                                    # what stands on the plinth, each way from its centre, with a rim around it: a player in a wide stance
                                    # gets a plinth as wide as the stance and only as deep as the feet and the weight need
                                    low = m.vertices[m.vertices[:, 2] <= float(m.bounds[0][2]) + 0.10 * float(m.extents[2])]
                                    if len(low) >= 10:
                                        px, py = float(at.get("cx", cx)), float(at.get("cy", cy))
                                        rim = max(2.5, 0.03 * float(m.extents[2]))
                                        own = dict(own, contact_xy=[2 * (float(np.abs(low[:, 0] - px).max()) + rim), 2 * (float(np.abs(low[:, 1] - py).max()) + rim)], plinth_min=float(stab_side),
                                                   contact_r=float(np.hypot(low[:, 0] - px, low[:, 1] - py).max()) + rim)
                            if kind == "oval":
                                # it follows the feet on the ground, the long axis along the wider footprint; no half axis under the stability rule
                                hx, hy = oval_axes(m, cx, cy, stab_side / 2 if stab_side > 0 else r, target)
                                own = dict(own, oval_axes=[hx, hy])
                                stab["footprint_mm"] = [round(2 * hx, 1), round(2 * hy, 1)]
                            ped, note = pedestal_mesh(kind, float(at.get("cx", cx)), float(at.get("cy", cy)), r, ped_h, overlap, own, z_base + overlap, sizes)
                            if sizes and kind != "cut":
                                note.update(note_h)
                                ped_delta = float(sizes[self_h]) - float(auto_h)
                            if at.get("kind") == "classic":
                                # for the record and the tests: where the side faces and the foot are in the file
                                geometry = {"cut_z": float(at["cut_z"]), "side_left_x": float(at["side_left"]), "side_right_x": float(at["side_right"]),
                                            "side_top_z": float(at["side_top"]), "foot_x": float(at["cx"]), "foot_y": float(at["cy"]),
                                            "chest_w_mm": float(at["chest_w"]), "chest_d_mm": float(at["chest_d"])}
                                for key in ("block_w_mm", "block_d_mm", "block_h_mm", "name_cap_mm", "foot_r"):
                                    if key in note:
                                        geometry[key] = note.pop(key)
                                note["side_lean"] = float(at["lean"])
                                if at["yaw"]:
                                    note["chest_squared"] = round(float(at["yaw"]), 1)
                            if kind in ("socle", "antique"):
                                # for the record and the tests: the foot outside the body must be the foot below the cut
                                P, B = as_manifold(ped), as_manifold(m)
                                geometry = {"cut_z": float(at["cut_z"]), "foot_x": float(at["cx"]), "foot_y": float(at["cy"]),
                                            "foot_r": float(at["r_foot"]), "collar_r": float(at.get("r_collar", 0.5 * max(at.get("tablet_w", 0.0), at.get("tablet_d", 0.0)))),
                                            "collar_top_z": float(z_base + overlap),
                                            "foot_outside_mm3": (P - B).volume(), "foot_below_cut_mm3": P.trim_by_plane([0, 0, -1], -float(at["cut_z"])).volume()}
                    except Exception as e:  # noqa: BLE001 - fall back to the plain round base
                        sizes = None                     # its cut planes belong to a body that is not used
                        if kind == "cut":
                            m, ped, note = whole, None, {"pedestal": "none", "pedestal_error": str(e)[:120]}
                        elif kind in shaped_kinds:
                            ped_note = {k: v for k, v in ped_note.items() if k not in ("engraved_lines", "small_text_mm", "chest_added", "chest_enough")}
                            ped_note["socle_fallback"] = str(e)[:120]
                            continue
                        else:
                            ped = trimesh.creation.cylinder(radius=r, height=ped_h + overlap, sections=96)
                            ped.apply_translation([cx, cy, z_seat + overlap - (ped_h + overlap) / 2.0])
                            note = {"pedestal": "round", "pedestal_error": str(e)[:120]}
                    ped_note.update(note)
                    ped_note.update(stab)
                    if kind not in shaped_kinds and "pedestal_auto" in note and "pedestal_height" in note:
                        ped_delta = float(note["pedestal_height"]) - float(note["pedestal_auto"])
                        if extras.get("figure_height") and ped is not None:
                            under[0] = max(0.0, float(m.bounds[0][2]) - float(ped.bounds[0][2]))
                    if ped is None:
                        joined = m
                        break
                    floor = float(ped.bounds[0][2])
                    if float(m.bounds[0][2]) < floor - 0.01:
                        # whatever hangs below the base (a hand, a strand of hair) would lift the print off the bed
                        try:
                            cut = from_manifold(as_manifold(m).trim_by_plane([0, 0, 1], floor))
                            m = cut if len(cut.faces) and cut.is_watertight else m
                        except Exception:
                            pass
                    if "solid" in opts and m.is_watertight:
                        try:
                            import os
                            sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
                            import pet_kind
                            # slivers of the union (a foot on the rounded edge of the base) collapsed, as a pet's base has them (pet_kind._without_dust)
                            u = pet_kind._without_dust(from_manifold(as_manifold(m) + as_manifold(ped)))
                            joined = u if len(u.faces) and u.is_watertight else None
                        except Exception:
                            joined = None
                    if joined is not None or kind not in shaped_kinds:
                        break
                    # a foot narrower than the chest must be one body with it, otherwise the bust floats over it
                    ped_note = {k: v for k, v in ped_note.items() if k not in ("engraved_lines", "small_text_mm", "chest_added", "chest_enough")}
                    ped_note["socle_fallback"] = "not_joined"
                m = joined if joined is not None else trimesh.util.concatenate([m, ped])
                clip_planes = list((sizes or {}).get("planes") or [])
                if ped is not None and kind != "cut" and "solid" in opts and extras.get("parts"):
                    # the figure, its base and the name, triangle by triangle: the order prints them in colours (face_parts)
                    parts = safe_parts(m, float(ped.bounds[1][2]))
                shift = m.bounds[0].copy()
                seat = float(ped.bounds[1][2]) if (ped is not None and kind != "cut") else 0.0     # the highest point of the base: above it only the figure is coloured
                if squared:
                    T = RT(np.radians(-squared), [0, 0, 1]) @ T
                T_seat = T.copy()
                T = moved(m, T, TM(-m.bounds[0]))
                factor = fit(m)
                T = moved(m, T, np.diag([factor] * 3 + [1.0]))
                if "overlap_mm" in ped_note:
                    # in the file's millimetres: how deep the feet stand in the base, and the section they join it by
                    ped_note["overlap_mm"] = round(float(ped_note["overlap_mm"]) * factor, 2)
                    ped_note["contact_mm2"] = round(float(ped_note.get("contact_mm2", 0.0)) * factor * factor, 1)
                if "oval_axes" in ped_note:
                    # the oval's width and depth in the file's millimetres
                    ped_note["oval_mm"] = [round(float(v) * factor, 1) for v in ped_note.pop("oval_axes")]
                if "pedestal_auto" in ped_note:
                    ped_note["pedestal_auto_mm"] = round(float(ped_note["pedestal_auto"]) * factor, 1)
                    ped_note["pedestal_h_mm"] = round((float(ped_note["pedestal_auto"]) + ped_delta) * factor, 1)
                    if "plinth_xy" in ped_note:
                        ped_note["plinth_mm"] = [round(float(v) * factor, 1) for v in ped_note.pop("plinth_xy")]
                for key, value in geometry.items():
                    # into the coordinates of the file that is written
                    axis = {"x": 0, "y": 1, "z": 2}.get(key.rsplit("_", 1)[-1])
                    if axis is not None:
                        value = (value - float(shift[axis])) * factor
                    elif key.endswith("_r") or key.endswith("_mm"):
                        value = value * factor
                    elif key.endswith("_mm3"):
                        value = value * factor ** 3
                    ped_note[key] = round(float(value), 3)
            m.export(argv[3], file_type="stl")
            if parts is not None and len(parts) == len(m.faces) and (parts == 1).any() and (parts == 0).any():
                parts.tofile(argv[3] + ".parts")
                ped_note["parts"] = {"file": argv[3] + ".parts", "counts": [int((parts == k).sum()) for k in range(3)]}
            ped_note.update(pack_matrices(T, TF, TS, seat, T_seat, clip_planes))
            out(report(m, dict({"out": argv[3], "removed_fragments": removed}, **ped_note)))
        if cmd == "cad":
            lin = float(argv[4]) if len(argv) > 4 else 0.05
            ang = float(argv[5]) if len(argv) > 5 else 0.3
            cad_to_stl(argv[2], argv[3], lin, ang)
            m = load(argv[3])
            m.export(argv[3], file_type="stl")  # normalise to binary STL
            out(report(m, {"out": argv[3]}))
        if cmd == "repair":
            m = load(argv[2])
            import trimesh
            trimesh.repair.fix_normals(m)
            trimesh.repair.fix_winding(m)
            trimesh.repair.fill_holes(m)
            if hasattr(m, "remove_degenerate_faces"):
                m.remove_degenerate_faces()
            if not m.is_watertight:
                try:
                    import pymeshfix
                    fx = pymeshfix.MeshFix(m.vertices, m.faces)
                    fx.repair()
                    m = trimesh.Trimesh(*meshfix_arrays(fx))
                except Exception:
                    pass
            m.export(argv[3], file_type="stl")
            out(report(m, {"out": argv[3]}))
        fail("unknown command " + cmd)
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        fail(e)


if __name__ == "__main__":
    main(sys.argv)
