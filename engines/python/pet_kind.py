"""
A pet figurine (the tool /tools/pet-figurine): what is done to the generated animal before it is printed.

    thinnest(m)                  the thinnest carrying place of the figure (a leg, the tail), in millimetres
    thicken(m, target, level)    the "tabletop miniature" look: everything a little fatter and smoother, like modelled clay
    stand(m, kind, extras, target)   the base under the paws, with the pet's name on it (or none: the sole cut flat)
    smooth_belly(m)              a girl: what the generator hung under her belly is cut off

All sizes are millimetres of the print. The animal comes from the generator standing on its feet. Its front (-Y) is
the side the photo was taken from, which is not always where the head points: a dog photographed from the side shows
its flank there, a cat looking into the camera its face. So the side the name stands on can be chosen (`name_side`).

Why this is its own module: an animal stands on four thin legs. The bases of a bust (mesh_tool.pedestal_mesh) are sized
by a circle round the chest and would be a slab as wide as the dog is long; and the legs and the tail are exactly what
breaks off a print, so their thickness is measured and, for the miniature, made up.
"""
import math
import os
import sys

import numpy as np

# under this a leg or a tail snaps when the print is taken off the bed or handled
SAFE_MM = 2.5

# the miniature: how much is added all round (mm), by the three steps of the slider "roughness"
GROW_MM = {1: 0.8, 2: 1.0, 3: 1.2}
GROW_MOST = 1.6

# where the name can stand, and by how many degrees the text set at the front (-Y) is turned to get there
SIDES = {"front": 0, "right": 90, "back": 180, "left": 270}


def _grid(m, pitch, pad, seed=None):
    """Occupied voxels of a closed mesh (see mesh_tool.surface_grid): (grid, origin)."""
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    from mesh_tool import surface_grid
    return surface_grid(m, pitch, pad, seed)


def thinnest(m, limit=6.0):
    """
    The thinnest place that carries something: the diameter of the thinnest leg or of the thin end of the tail.

    Tips do not count (an ear, the last millimetres of a tail and every toe taper to nothing), and neither does a thin
    ridge on a thick leg. What counts is a rod: the figure is "opened" with balls of growing size, and the first size
    at which a long piece of full section goes missing (a tenth of the figure long, at least 6 mm) is the answer.
    Returns that diameter in millimetres, or `limit` when nothing thinner than `limit` is found.
    """
    from scipy import ndimage
    size = float(max(m.extents))
    pitch = max(0.3, size / 230.0)
    solid, _ = _grid(m, pitch, 3)
    inside = ndimage.distance_transform_edt(solid) * pitch          # how deep inside the body every voxel lies
    full = np.ones((3, 3, 3), dtype=bool)
    long_enough = max(6.0, 0.1 * size)
    step = max(0.25, pitch * 0.6)
    radius = max(0.5, pitch)
    while 2 * radius <= limit:
        core = inside > radius
        if not core.any():
            return round(2 * radius, 1)
        # what a ball of this radius cannot reach: everything further than the radius from the core
        lost = solid & (ndimage.distance_transform_edt(~core) * pitch > radius + 0.6 * pitch)
        if lost.any():
            labels, count = ndimage.label(lost, structure=full)
            for k, box in enumerate(ndimage.find_objects(labels), start=1):
                if max((s.stop - s.start) for s in box) * pitch < long_enough:
                    continue
                pts = np.argwhere(labels[box] == k) * pitch
                # the piece along its own axes: a rod is long one way and about as thick as the ball both other ways
                spans = np.sqrt(np.maximum(np.linalg.eigvalsh(np.cov((pts - pts.mean(0)).T)), 0.0)) * 3.46
                if spans[2] >= long_enough and spans[0] >= radius and spans[1] <= 4.4 * radius:      # an ear is a plate, not a rod
                    return round(2 * radius, 1)
        radius += step
    return float(limit)


def thicken(m, target, level=2, grow=None):
    """
    The tabletop miniature: the figure grown by `grow` millimetres all round and smoothed, as if modelled in clay.
    Legs, tail and ears get thicker by twice that; whiskers, a collar's buckle and the fur's noise melt away.
    Returns (mesh, note). The mesh is closed; note says how much was added and the thinnest place before and after.
    """
    import trimesh
    from scipy import ndimage
    from skimage import measure
    grow = float(grow if grow is not None else GROW_MM.get(int(level), GROW_MM[2]))
    before = thinnest(m)
    note = {"thinnest_before_mm": before}
    size = float(max(m.extents))
    made = None
    for _ in range(4):
        pitch = max(0.35, size / 240.0)
        pad = int(np.ceil((grow + 2.0) / pitch)) + 3
        solid, origin = _grid(m, pitch, pad)
        # signed distance to the surface (negative inside), then the surface `grow` outside it
        field = (ndimage.distance_transform_edt(~solid) - ndimage.distance_transform_edt(solid)) * pitch
        field = ndimage.gaussian_filter(field.astype(np.float32), 0.9)
        verts, faces, _, _ = measure.marching_cubes(field, level=grow)
        made = trimesh.Trimesh(verts * pitch + origin, faces, process=True)
        if made.volume < 0:
            made.invert()
        # only the animal itself: the smoothing may leave a crumb beside it
        parts = made.split(only_watertight=False)
        if len(parts) > 1:
            made = max(parts, key=lambda p: abs(float(p.volume)) if p.is_watertight else 0.0)
        trimesh.smoothing.filter_taubin(made, lamb=0.5, nu=-0.53, iterations=12)
        after = thinnest(made)
        if after >= SAFE_MM or grow >= GROW_MOST - 1e-6:
            break
        grow = min(GROW_MOST, grow + 0.2)                            # still too thin: a little more clay
    if len(made.faces) > 150000:
        try:
            made = made.simplify_quadric_decimation(face_count=150000)
            trimesh.repair.fix_normals(made)
        except Exception:  # noqa: BLE001 - a finer mesh is no fault
            pass
    if not made.is_watertight:
        raise ValueError("miniature_open")
    # the size the customer asked for is the size of the figure, grown or not
    made.apply_scale(float(max(m.extents)) / float(max(made.extents)))
    made.apply_translation(m.bounds[0] - made.bounds[0])
    note.update({"miniature": True, "grown_mm": round(grow, 2), "thinnest_mm": thinnest(made)})
    return made, note


# the smallest capital height a plinth's line is set in (a 3 mm letter still prints with a 0.4 mm nozzle)
MIN_CAP = 3.0


def _without_dust(m):
    """
    The union of the figure and its base may leave slivers: triangles a few hundredths of a millimetre across where a foot
    meets the rounded edge of a plinth. In memory they still hang on the body; once the model is scaled and written as STL
    (float32) their corners come apart and the file counts extra shells and is not watertight (a person and a dog on a
    plaque stretched for stability, 2 Dec 2026). Vertices within 0.005 mm are merged and the faces that collapse go, when
    that leaves the body closed; else the mesh stays as it was.
    """
    import trimesh
    out = m
    for _ in range(3):
        bad = ~out.nondegenerate_faces(height=1e-5)
        if not bad.any():
            break
        # every sliver has its shortest edge collapsed (the two corners become one); the faces that vanish with it go
        faces = out.faces.copy()
        v = out.vertices
        remap = np.arange(len(v))
        for a, b, c in faces[bad]:
            edges = [(a, b), (b, c), (c, a)]
            i, j = edges[int(np.argmin([np.linalg.norm(v[p] - v[q]) for p, q in edges]))]
            ri, rj = remap[i], remap[j]
            if ri != rj:
                remap[remap == max(ri, rj)] = min(ri, rj)
        faces = remap[faces]
        keep = (faces[:, 0] != faces[:, 1]) & (faces[:, 1] != faces[:, 2]) & (faces[:, 2] != faces[:, 0])
        tidy = trimesh.Trimesh(v, faces[keep], process=False)
        tidy.remove_unreferenced_vertices()
        if not len(tidy.faces) or not tidy.is_watertight:
            return out
        out = tidy
    return out


def _text(M, S, extras, cap, width):
    """The pet's name as a flat outline `cap` tall and at most `width` wide, its lower-left corner at the origin; or None."""
    name = str(extras.get("name", "")).strip()[:24]
    font = extras.get("font")
    if not name or not font or not os.path.isfile(font):
        return None, {}
    cs, info = S.text(M, [name], font, cap)
    tw, th = S.size(cs)
    if tw > width:
        cs = S.fit(cs, width_mm=width)
    x0, y0, _, _ = cs.bounds()
    return cs.translate([-x0, -y0]), ({"missing_chars": info["missing_chars"]} if info.get("missing_chars") else {})


def _profiled(M, outline, ped_h, tall):
    """
    The base as a turned piece instead of a slab: (body, top inset, how far the foot stands out of the outline).

    A low base (oval, round) has a small bevel at the bed and a quarter-round top edge. The plinth has a foot that
    stands out and runs into the waist through a cove, a cap that flares out at 45 degrees (prints without supports)
    and a rounded top edge; the waist between them is the outline itself, so the name is set on it as before.
    Curves are cut into slices 0.1 mm high: finer than a layer, so the print shows a curve and not steps.
    """
    foot = min(1.6, 0.1 * ped_h) if tall else 0.0
    r = min(1.0, 0.08 * ped_h) if tall else min(1.6, 0.4 * ped_h)
    bevel = 0.4
    # (from, to, offset at the height z): straight parts are one slice, curved ones many
    parts = [(0.0, bevel, lambda z: foot - (bevel - z), True)]
    if tall:
        foot_h, cap_h = 0.16 * ped_h, 0.11 * ped_h
        cove0 = 0.55 * foot_h
        flare = min(0.9, 0.35 * cap_h)
        c0 = ped_h - cap_h
        parts += [
            (bevel, cove0, lambda z: foot, False),
            (cove0, foot_h, lambda z: foot * (1.0 - math.sin(0.5 * math.pi * (z - cove0) / (foot_h - cove0))), True),
            (foot_h, c0, lambda z: 0.0, False),
            (c0, c0 + flare, lambda z: z - c0, True),
            (c0 + flare, ped_h - r, lambda z: flare, False),
            (ped_h - r, ped_h, lambda z: flare - (r - math.sqrt(max(0.0, r * r - (z - (ped_h - r)) ** 2))), True),
        ]
    else:
        parts += [
            (bevel, ped_h - r, lambda z: 0.0, False),
            (ped_h - r, ped_h, lambda z: -(r - math.sqrt(max(0.0, r * r - (z - (ped_h - r)) ** 2))), True),
        ]
    slices = []
    for z0, z1, off, curved in parts:
        if z1 - z0 < 1e-6:
            continue
        n = max(1, int(math.ceil((z1 - z0) / 0.1))) if curved else 1
        for i in range(n):
            a, b = z0 + (z1 - z0) * i / n, z0 + (z1 - z0) * (i + 1) / n
            d = min(off(a), off(b))                       # never wider than the curve: a slice is a step inside it
            cs = outline if abs(d) < 1e-6 else outline.offset(d, M.JoinType.Round, 2.0, 48)
            slices.append(cs.extrude(b - a + 0.01).translate([0, 0, a - (0.01 if a > 0 else 0.0)]))
    body = slices[0]
    for piece in slices[1:]:
        body = body + piece
    return body, r, foot


def _centre(m):
    """Where the weight of the figure lies, seen from above (x, y)."""
    try:
        if m.is_watertight and abs(float(m.volume)) > 1e-6:
            return np.asarray(m.center_mass[:2], dtype=float)
    except Exception:  # noqa: BLE001 - the middle of the surface is close enough
        pass
    return np.asarray(m.vertices[:, :2].mean(0), dtype=float)


def _inside(pts, p, inset=0.0):
    """Is the point `p` inside the convex hull of `pts` (2D), at least `inset` mm from its edge?"""
    from scipy.spatial import ConvexHull
    try:
        hull = ConvexHull(pts)
    except Exception:  # noqa: BLE001 - a line of points holds nothing
        return False
    return bool((hull.equations[:, :2] @ p + hull.equations[:, 2] <= -inset).all())


def raised_feet(m, z0, h, above):
    """
    The paws that stand higher than the others: the animal on the photo had them on a step, a box, a stone (Roman, 26 Nov
    2026: a dog with its front paws on a white cube came out with them in the air, the base under the hind paws only, and
    it tipped over). The generator keeps the pose and leaves the box out.

    A paw is the bottom of a leg: seen from above, the lowest place of the figure within a tenth of its size round it.
    Only bottoms in the lower third of the figure count (a belly, a hanging tail lie higher), and only those over `above`
    (the ones lower down already stand on the base). Returns [(level, points xy)] from the lowest up.
    """
    from scipy import ndimage
    import trimesh
    size = float(max(m.extents))
    pitch = max(1.0, size / 120.0)
    # the vertices and points spread over the surface: a coarse mesh (a box for a leg) has its corners only
    try:
        spread, _ = trimesh.sample.sample_surface_even(m, 40000, radius=0.5 * pitch, seed=1)
    except Exception:  # noqa: BLE001 - the vertices alone are enough for a generated (dense) mesh
        spread = np.zeros((0, 3))
    v = np.vstack([m.vertices, spread])
    xy0 = v[:, :2].min(0)
    ij = np.floor((v[:, :2] - xy0) / pitch).astype(int)
    n = ij.max(0) + 1
    minz = np.full(n, np.inf)
    np.minimum.at(minz, (ij[:, 0], ij[:, 1]), v[:, 2])
    filled = np.where(np.isfinite(minz), minz, 1e9)
    R = max(3, int(round(0.08 * size / pitch)))
    yy, xx = np.mgrid[-R:R + 1, -R:R + 1]
    lowest = ndimage.minimum_filter(filled, footprint=(xx ** 2 + yy ** 2) <= R * R, mode="constant", cval=1e9)
    top = z0 + 0.35 * h
    bottom = np.isfinite(minz) & (minz <= lowest + max(0.8, 0.01 * size)) & (minz <= top)
    labels, count = ndimage.label(ndimage.binary_dilation(bottom) & (filled <= top))
    cell = labels[ij[:, 0], ij[:, 1]]
    feet = []
    for k in range(1, count + 1):
        mine = (labels == k) & bottom
        if not mine.any():
            continue
        level = float(minz[mine].min())
        if level <= above:
            continue
        pts = v[(cell == k) & (v[:, 2] <= level + 0.12 * h)][:, :2]
        if len(pts) >= 3:
            feet.append((level, pts))
    return sorted(feet, key=lambda f: f[0])


def stumps(m):
    """
    The legs that end without a paw (Roman, 12 Dec 2026: a dog photographed in snow, its hind paws not on the photo; the
    generator ended those legs where the snow began, two thin stumps beside two front paws, and the page said nothing).

    A leg is a small island of the figure's cross-section a tenth of its height up (a body that sits or lies is one big
    island, and then nothing is judged; so with fewer than three legs or more than four). A paw is wider than the leg above it; a stump is not: its
    widest section near its own bottom is well under the leg's. A leg that ends high (a raised paw) is left alone, and so
    is a figure none of whose legs has a paw (a bird on thin legs). Returns [[x, y]] of the stumps.
    """
    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    if h <= 0:
        return []

    def islands(z):
        try:
            sec = m.section(plane_origin=[0, 0, z], plane_normal=[0, 0, 1])
        except Exception:  # noqa: BLE001 - a section that cannot be cut says nothing
            sec = None
        out = []
        for ring in (sec.discrete if sec is not None else []):
            ring = np.asarray(ring)
            x, y = ring[:, 0], ring[:, 1]
            area = 0.5 * abs(float(np.dot(x, np.roll(y, 1)) - np.dot(y, np.roll(x, 1))))
            if area > 0.0002 * h * h:
                out.append((float(x.mean()), float(y.mean()), area))
        return out

    up = islands(z0 + 0.11 * h)
    legs = [i for i in up if i[2] < 0.012 * h * h]
    # an animal standing on three or four legs and nothing else: a body on the ground (it sits, it lies) is not judged
    if len(legs) not in (3, 4) or len(legs) != len(up):
        return []
    v = m.vertices
    reach = 0.09 * h
    seen = []
    for x, y, shaft in legs:
        near = v[(np.hypot(v[:, 0] - x, v[:, 1] - y) <= reach) & (v[:, 2] <= z0 + 0.11 * h)]
        if not len(near):
            continue
        bottom = float(near[:, 2].min())
        if bottom > z0 + 0.04 * h:
            continue                                                   # a raised paw: not judged
        # the widest the leg gets in its lowest part: a paw points forward, so its island lies a little off the leg's
        foot = 0.0
        for up in (0.012, 0.02, 0.03, 0.045):
            at = sorted((float(np.hypot(fx - x, fy - y)), a) for fx, fy, a in islands(bottom + up * h))
            if at and at[0][0] <= 0.14 * h:
                foot = max(foot, at[0][1])
        seen.append((x, y, foot / shaft))
    if not any(r >= 1.0 for _, _, r in seen):
        return []
    return [[round(x, 1), round(y, 1)] for x, y, r in seen if r < 0.6]


def smooth_belly(m, glbs=(), to_mesh=None):
    """
    A pet the owner calls a girl (extras "sex": "female"; Roman, 14 Dec 2026): what hangs under the belly and between the
    hind legs is taken off where it meets the body. The generator gives a standing dog male parts whatever the picture
    shows (the female Meggy, request 579, and four trial statues drawn as females the same evening, docs/X.md §10.2), so
    the picture cannot help and the model is mended.

    The body is "opened" with a ball a twentieth of its length in radius: what the ball cannot reach is a leg, an ear, a
    tail or a part standing out of the belly. Of those pieces only the ones are taken that touch no ground, lie low, are
    short and lie inside the outline of the paws; the belly left is the ball's own smooth surface. (Until 26 Dec 2026 a
    rising level looked for pieces that hang free: a part lying along the belly was never free, requests 730 and 732.)
    A figure that sits is mended too (Roman, 26 Dec 2026, request 734), by the rule of _sitting_parts; one that lies is
    left as it is.

    `glbs`: the coloured copies the page shows (paths, rewritten in place) and `to_mesh`, the 4x4 matrix from their
    coordinates to those of `m`: their points in the removed part are laid on the new belly, or the page would go on
    showing what is not printed.
    Returns (mesh, note).
    """
    from scipy import ndimage

    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    length = float(max(m.extents[0], m.extents[1]))
    if h <= 0 or length <= 0 or not m.is_watertight:
        return m, {"belly": "skipped"}
    pitch = length / 200.0
    ball = 0.05 * length / pitch
    cut, opened, pose = None, None, {}
    # three grids of the same body: in one of them a voxel can join the part with a leg, and the leg is kept whole (the
    # female of request 611 kept her male part in one run of four until 26 Dec 2026)
    for seed in (1, 2, 3):
        grid, origin = _grid(m, pitch, 3, seed)
        core = ndimage.distance_transform_edt(grid) > ball
        if not core.any():
            return m, {"belly": "skipped"}
        # how deep inside the opened body a voxel lies (below zero: outside it)
        inside = ball + 0.5 - ndimage.distance_transform_edt(~core)
        size = ((z0 - origin[2]) / pitch, h / pitch, length / pitch)
        found = _sitting_parts(grid, inside, *size) if seed == 1 or pose else None
        if seed == 1:
            opened = inside
            pose = {"belly_pose": "sitting"} if found is not None else {}
        if found is None and not pose:
            found = _standing_parts(grid, inside, *size)
        if found is not None:
            cut = found if cut is None else cut | found
    if cut is None:
        return m, {"belly": "not_standing"}
    if not cut.any():
        return m, {"belly": "smooth", **pose}
    opened = ndimage.gaussian_filter(opened, 1.0)
    near = 2.5 - ndimage.distance_transform_edt(~cut)
    remove = np.minimum(-opened, near)
    # the centre of voxel (i, j, k) is at (i, j, k); grid[i, j, k] covers origin + (i, j, k) * pitch
    block = _level(remove)
    block.apply_scale(pitch)
    block.apply_translation(origin + 0.5 * pitch)
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    from mesh_tool import as_manifold, from_manifold
    out = from_manifold(as_manifold(m) - as_manifold(block))
    if not len(out.faces) or not out.is_watertight or out.volume < 0.97 * m.volume:
        return m, {"belly": "failed"}
    note = {"belly": "cut", "belly_cut_share": round(1.0 - float(out.volume) / float(m.volume), 4), **pose}
    if glbs and to_mesh is not None:
        try:
            for path in glbs:
                _lay_glb(path, np.asarray(to_mesh, dtype=float), opened, near, origin + 0.5 * pitch, pitch)
        except Exception as e:  # noqa: BLE001 - the print is right, only the coloured look is not
            note["belly_error"] = ("glb: " + str(e))[:120]
    return out, note


def _standing_parts(grid, opened, floor, h, length):
    """
    The voxels of what hangs under the belly of an animal on three or four legs; None when it does not stand so.
    All lengths in voxels: `floor` is the height of the ground, `h` and `length` the figure's.
    """
    from scipy import ndimage
    from scipy.spatial import Delaunay

    nx, ny, _ = grid.shape
    k_ground = max(1, int(np.ceil(floor + 0.05 * h)))
    paws = grid[:, :, :k_ground].any(axis=2)
    lab, n = ndimage.label(ndimage.binary_closing(paws, iterations=2))
    sizes = ndimage.sum(np.ones_like(lab), lab, range(1, n + 1)) if n else []
    legs = [k + 1 for k, s in enumerate(sizes) if s >= 6]
    if len(legs) not in (3, 4):
        return None
    feet = np.argwhere(np.isin(lab, legs))
    hull = Delaunay(feet).find_simplex(np.argwhere(np.ones((nx, ny), bool))).reshape(nx, ny) >= 0
    hull = ndimage.binary_dilation(hull, iterations=max(1, int(round(0.03 * length))))
    pieces, _ = ndimage.label(grid & (opened < 0), structure=np.ones((3, 3, 3), dtype=bool))
    cut = np.zeros(grid.shape, dtype=bool)
    for k, sl in enumerate(ndimage.find_objects(pieces), start=1):
        dx, dy, dz = (s.stop - s.start for s in sl)
        if sl[2].start < k_ground + 1 or sl[2].stop > floor + 0.6 * h or max(dx, dy) > 0.25 * length:
            continue                                       # a leg; an ear, the head, a tail; a long edge of the body
        piece = pieces[sl] == k
        if piece.sum() < 30:
            continue
        at = np.argwhere(piece).mean(axis=0) + [s.start for s in sl]
        if hull[int(at[0]), int(at[1])]:
            cut[sl] |= piece
    return cut


def _sitting_parts(grid, opened, floor, h, length):
    """
    The same for an animal that sits: its rump on the ground, its chest up, its head ahead of the rump; None for any other.
    What is taken lies on the middle line, low, ahead of the rump and behind the front paws; it may touch the ground
    (request 734), but only when a tail is seen behind the body: without one it may be the end of a tail drawn forward
    under the body (requests 634, 635, 663 and 685).
    """
    from scipy import ndimage

    body = opened >= 0
    level = lambda share: int(floor + share * h)   # noqa: E731
    low, top = np.argwhere(body[:, :, :level(0.35)]), np.argwhere(grid[:, :, level(0.85):])
    if not len(low) or not len(top) or low[:, 2].min() - floor > 0.05 * h:
        return None
    # a rump on the ground is one wide body; the thick legs of a standing poodle (request 639) are four small ones
    seat, n = ndimage.label(body[:, :, level(0.1)])
    if not n or np.bincount(seat.ravel())[1:].max() < 0.04 * length * length:
        return None
    rump = low[:, :2].mean(axis=0)
    ahead = top[:, :2].mean(axis=0) - rump
    lean = float(np.linalg.norm(ahead))
    if lean < 0.35 * length:
        return None
    ahead = ahead / lean
    aside = np.array([-ahead[1], ahead[0]])
    column = body.any(axis=2)
    at = np.argwhere(column)
    along, off = (at - rump) @ ahead, np.abs((at - rump) @ aside)
    middle = off < 0.04 * length
    if not middle.any():
        return None
    front = at[middle & (along > 0.6 * along[middle].max())]
    if not len(front) or np.median(body.argmax(axis=2)[front[:, 0], front[:, 1]]) - floor < 0.4 * h:
        return None                                        # the chest is down: it lies
    pieces, _ = ndimage.label(grid & (opened < 0), structure=np.ones((3, 3, 3), dtype=bool))
    found, tail_behind, back = [], False, along[middle].min() / length
    for k, sl in enumerate(ndimage.find_objects(pieces), start=1):
        q = np.argwhere(pieces[sl] == k) + [s.start for s in sl]
        if len(q) < 30:
            continue
        x, y = (q[:, :2] - rump) @ ahead / length, (q[:, :2] - rump) @ aside / length
        tail_behind |= bool(x.min() < back - 0.05)
        if abs(y.mean()) > 0.07 or x.min() < -0.1:
            continue                                       # a leg, a paw, a fold of the thigh; a tail
        if x.max() > 0.25 or np.abs(y).max() > 0.1 or q[:, 2].max() - floor > 0.35 * h:
            continue
        found.append(q)
    cut = np.zeros(grid.shape, dtype=bool)
    for q in found:
        if tail_behind or q[:, 2].min() - floor >= 0.03 * h:
            cut[tuple(q.T)] = True
    return cut


def _level(field):
    """The closed surface where a voxel field crosses zero (inside above it), in voxel units, its normals outwards."""
    import trimesh
    from skimage import measure
    padded = np.pad(field, 1, constant_values=-1.0)
    v, f, _, _ = measure.marching_cubes(padded, 0.0)
    out = trimesh.Trimesh(v - 1.0, f, process=True)
    if out.volume < 0:
        out.invert()
    return out


def _lay_glb(path, M, opened, near, first, pitch):
    """
    Rewrites a plain GLB in place: its points where `near` > 0 and outside the opened body go to the opened body's surface
    (first = the centre of voxel 0), with the normals of that surface. Texture, triangles and everything else stay.
    """
    import json
    import struct
    from scipy import ndimage

    data = bytearray(open(path, "rb").read())
    size = struct.unpack_from("<I", data, 12)[0]
    doc = json.loads(bytes(data[20:20 + size]))
    body = 20 + size + 8
    if doc.get("extensionsRequired") or any(k in node for node in doc.get("nodes", []) for k in ("matrix", "rotation", "scale", "translation")):
        raise ValueError("not a plain GLB")

    def values(index):
        a = doc["accessors"][index]
        view = doc["bufferViews"][a["bufferView"]]
        if a["componentType"] != 5126 or a["type"] != "VEC3" or view.get("buffer", 0) != 0:
            raise ValueError("unknown layout")
        step = view.get("byteStride") or 12
        return np.ndarray((a["count"], 3), dtype="<f4", buffer=data, offset=body + view.get("byteOffset", 0) + a.get("byteOffset", 0), strides=(step, 4))

    slope = np.stack(np.gradient(opened))
    done = set()
    for mesh in doc["meshes"]:
        for part in mesh["primitives"]:
            index = part["attributes"]["POSITION"]
            if index in done:
                continue
            done.add(index)
            pos = values(index)
            q = ((pos.astype(float) @ M[:3, :3].T + M[:3, 3]) - first) / pitch
            read = lambda f, at: ndimage.map_coordinates(f, at.T, order=1, mode="nearest")   # noqa: E731
            move = np.flatnonzero((read(near, q) > 0) & (read(opened, q) < 0))
            if not len(move):
                continue
            at = q[move]
            for _ in range(8):
                g = np.stack([read(s, at) for s in slope], axis=1)
                g /= np.maximum(np.linalg.norm(g, axis=1, keepdims=True), 1e-6)
                at = at - g * read(opened, at)[:, None]
            back = np.linalg.inv(M)
            pos[move] = ((at * pitch + first) @ back[:3, :3].T + back[:3, 3]).astype("<f4")
            if "NORMAL" in part["attributes"]:
                out = -g @ M[:3, :3]                        # M turns and scales evenly: its transpose turns back
                out /= np.maximum(np.linalg.norm(out, axis=1, keepdims=True), 1e-9)
                values(part["attributes"]["NORMAL"])[move] = out.astype("<f4")
    with open(path, "wb") as f:
        f.write(data)


def stand(m, kind, extras, target):
    """
    The base under the paws: one body with the figure. Returns (mesh, note).

    kind: "oval" follows the footprint of the paws (the least material), "round" is a disc (the tabletop miniature),
    "plaque" a taller plinth with the name on one of its sides. The low bases are 4 mm high with a chamfered top edge
    and carry the name raised on their top, on a strip the base is widened by. extras["name_side"] says where the name
    stands: "front" (-Y), "right" (+X), "back" (+Y) or "left" (-X); without it a long footprint gets it along the +X
    flank and a compact one in front. The paws sink a millimetre into the base, so an uneven sole never shows.
    "none" is no base at all (Roman, 17 Oct 2026): the figure stands on its own paws, their soles cut flat by at most
    1 mm so they sit on the bed. It prints with supports and tips over more easily; the page says so.
    When the paws on the ground do not hold the figure (its weight lies outside them) and other paws stand higher (on a
    step in the photo), the base reaches under those too and carries a step for them, as high as they stand: the step is
    part of the base (note["risers"], [x0, y0, x1, y1, top] each). Without such paws the base reaches under the weight.
    """
    import manifold3d as M
    import trimesh
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import shape2d as S
    from mesh_tool import as_manifold, from_manifold

    kind = kind if kind in ("oval", "round", "plaque", "none") else "oval"
    note = {"pedestal": kind}
    if extras.get("person"):
        # an animal and a person (the choice "with its owner"): the footprint below is taken from everything that touches the
        # ground in the lowest 12 % of the figure, so the soles of the person and the paws of the animal are both in it,
        # and the hull between them is the base. The bust cut never runs for a pet (mesh_tool.normalize).
        note["with_person"] = True
    z0, h = float(m.bounds[0][2]), float(m.extents[2])
    if kind == "none":
        cut = min(1.0, max(0.3, 0.012 * target))
        flat = from_manifold(as_manifold(m).trim_by_plane([0, 0, 1], z0 + cut))
        if not len(flat.faces) or not flat.is_watertight:
            raise ValueError("stand_not_joined")
        sole = flat.vertices[flat.vertices[:, 2] <= float(flat.bounds[0][2]) + 0.01]
        note.update({"pedestal_height": 0.0, "flat_cut_mm": round(cut, 2),
                     "base_mm": [round(float(np.ptp(sole[:, 0])), 1), round(float(np.ptp(sole[:, 1])), 1)]})
        return flat, note
    v = m.vertices
    low = v[v[:, 2] <= z0 + 0.12 * h]                                    # the paws, or whatever the animal sits on
    margin = max(2.5, 0.04 * target)
    sink = max(1.0, 0.015 * target)
    paws = low[:, :2]
    steps = []                      # (top, points xy) of each step for paws that stand higher
    centre = _centre(m)
    if not _inside(paws, centre, 0.5 * margin):
        # the figure would tip over on the paws that touch the ground: the higher paws get a step, and the base reaches
        # under the weight in any case
        group = []
        for level, pts in raised_feet(m, z0, h, z0 + 0.12 * h) + [(None, None)]:
            if group and (level is None or level - group[0][0] > max(2.0, 0.03 * h)):
                steps.append((group[0][0] + sink, np.vstack([p for _, p in group])))
                group = []
            if level is not None:
                group.append((level, pts))
        paws = np.vstack([paws] + [p for _, p in steps] + [centre[None, :]])
        note["tipping"] = True
        if steps:
            note["steps"] = len(steps)
    x0, y0 = float(paws[:, 0].min()), float(paws[:, 1].min())
    x1, y1 = float(paws[:, 0].max()), float(paws[:, 1].max())
    tall = kind == "plaque"
    ped_auto = max(12.0, 0.13 * target) if tall else max(4.0, 0.05 * target)
    # the customer's own height (extras["ped_h"], the slider): the base is added to the figure, so the model grows by the difference
    asked = float(extras.get("ped_h") or 0)
    ped_h = min(60.0, max(8.0 if tall else 2.0, asked)) if asked > 0 else ped_auto
    chamfer = min(1.0, 0.08 * ped_h) if tall else min(1.6, 0.4 * ped_h)     # the rounded top edge (see _profiled)

    # the name: where it was asked for, else beside a long animal along its flank (+X) and under a compact one in front (-Y)
    side = str(extras.get("name_side") or "")
    if side not in SIDES:
        side = "right" if (y1 - y0) >= 1.25 * (x1 - x0) else "front"
    along = side in ("right", "left")                                  # the name runs along Y
    cap = min(8.0, max(4.0, 0.075 * target))
    room = ((y1 - y0) if along else (x1 - x0)) + 2 * margin - 2 * chamfer - 2.0
    label, said = (None, {}) if tall else _text(M, S, extras, cap, max(10.0, room))
    note.update(said)
    strip = 0.0
    if label is not None:
        tw, th = S.size(label)
        strip = th + 2.0
        if side == "right":
            x1 += strip
        elif side == "left":
            x0 -= strip
        elif side == "back":
            y1 += strip
        else:
            y0 -= strip
    # stability (docs/X.md): the base must hold the weight of the figure, not only its paws. Its footprint covers the centre of
    # mass with 15 % of the figure's height on every side (12 mm at least), and its shorter side is 35 % of that height; a leaning
    # figure gets the base stretched towards its weight. The model does not grow in height: the height is the figure's.
    figure_h = float(m.extents[2])
    bounds_before = (x0, y0, x1, y1)
    keep = max(12.0, 0.15 * figure_h)
    shorter = 0.35 * figure_h * 1.06      # the figure is scaled down a little with its base: 35 % of the finished height
    lo_x, hi_x = min(x0 - margin, float(centre[0]) - keep), max(x1 + margin, float(centre[0]) + keep)
    lo_y, hi_y = min(y0 - margin, float(centre[1]) - keep), max(y1 + margin, float(centre[1]) + keep)
    for _ in range(2):
        # a side that is still too short grows to both sides, towards the weight first when the weight is near one end
        if hi_x - lo_x < shorter:
            need = shorter - (hi_x - lo_x)
            toward = float(np.clip((float(centre[0]) - lo_x) / max(hi_x - lo_x, 1e-6), 0.25, 0.75))
            lo_x, hi_x = lo_x - need * (1 - toward), hi_x + need * toward
        if hi_y - lo_y < shorter:
            need = shorter - (hi_y - lo_y)
            toward = float(np.clip((float(centre[1]) - lo_y) / max(hi_y - lo_y, 1e-6), 0.25, 0.75))
            lo_y, hi_y = lo_y - need * (1 - toward), hi_y + need * toward
    grown = (x0 - margin - lo_x > 0.5) or (hi_x - x1 - margin > 0.5) or (y0 - margin - lo_y > 0.5) or (hi_y - y1 - margin > 0.5)
    note["base_grown_for_stability"] = bool(grown)
    if grown:
        x0, x1, y0, y1 = lo_x + margin, hi_x - margin, lo_y + margin, hi_y - margin
        # the footprint's corners join the paws, so the oval follows the stretched box
        paws = np.vstack([paws, [[x0, y0], [x0, y1], [x1, y0], [x1, y1]]])
        note["stability_shift_mm"] = [round(float((x0 + x1) / 2 - (bounds_before[0] + bounds_before[2]) / 2), 1), round(float((y0 + y1) / 2 - (bounds_before[1] + bounds_before[3]) / 2), 1)]
    cx, cy = (x0 + x1) / 2, (y0 + y1) / 2
    w, d = (x1 - x0) + 2 * margin, (y1 - y0) + 2 * margin
    if kind == "round":
        # a disc that holds the footprint; never a coin under a big figure
        r = max(0.5 * float(np.hypot(x1 - x0, y1 - y0)) + 0.5 * margin, min(20.0, 0.5 * target))
        outline = M.CrossSection.circle(r, 128)
        w = d = 2 * r
    elif kind == "plaque":
        outline = S.rounded_rect(M, w, d, 2.0).translate([-w / 2, -d / 2])
    else:
        # round the paws themselves, not round their box: a stadium cuts the corners of the box, and a paw of an
        # animal standing wide is exactly there (seen 14 Nov 2026: a hind paw over the edge). The side with the name
        # keeps its full width.
        pts = paws - np.array([cx, cy])
        hx, hy = (x1 - x0) / 2, (y1 - y0) / 2
        if strip:
            edge = {"right": [[hx, -hy], [hx, hy]], "left": [[-hx, -hy], [-hx, hy]],
                    "back": [[-hx, hy], [hx, hy]], "front": [[-hx, -hy], [hx, -hy]]}[side]
            pts = np.vstack([pts, np.array(edge)])
        try:
            from scipy.spatial import ConvexHull
            ring = pts[ConvexHull(pts).vertices]
            outline = M.CrossSection([ring.tolist()]).offset(margin, M.JoinType.Round, 2.0, 96)
            if outline.area() <= 0:
                raise ValueError("empty footprint")
        except Exception:  # noqa: BLE001 - the stadium is still a base
            outline = S.rounded_rect(M, w, d, min(w, d) / 2 - 0.02).translate([-w / 2, -d / 2])

    body, _, foot = _profiled(M, outline, ped_h, tall)
    names = []          # the raised names with their placement on the base, for mesh_tool.face_parts
    w, d = w + 2 * foot, d + 2 * foot
    note["footprint_mm"] = [round(float(w), 1), round(float(d), 1)]
    face_w, face_d = w - 2 * foot, d - 2 * foot                          # the waist of the plinth, where the name stands
    if label is not None:
        tw, th = S.size(label)
        # set at the front edge (the feet of the letters outwards, read from that side), then turned to its side
        reach = (w if along else d) / 2 - margin
        raised = label.extrude(0.6 + 0.2).translate([-tw / 2, -reach, ped_h - 0.2]).rotate([0, 0, SIDES[side]])
        body = body + raised
        names.append((label, [("z", SIDES[side]), ("t", [-tw / 2, -reach, ped_h - 0.2])], 0.0, 0.8))
        note["engraved_lines"] = 1
        if th < 3.0:
            note["small_text_mm"] = round(float(th), 1)
    if tall:
        # the plinth carries the name (and a dedication) on the chosen side, raised 1.2 mm
        lines = [t for t in (str(extras.get("name", "")).strip()[:24], str(extras.get("dedication", "")).strip()[:40]) if t]
        font = extras.get("font")
        if lines and font and os.path.isfile(font):
            try:
                face, y_top = (face_d if along else face_w), ped_h * 0.87
                bands = [0.70] if len(lines) == 1 else [0.44, 0.26]
                bands = [b * ped_h for b in bands]
                if len(bands) == 2 and bands[1] * 0.72 < MIN_CAP:
                    # a low plinth: the dedication keeps a readable size and the name takes what is left of the waist
                    bands[1] = MIN_CAP / 0.72
                    bands[0] = max(MIN_CAP / 0.72, min(bands[0], ped_h * 0.87 - bands[1]))
                note["text_cap_mm"] = []
                for i, line in enumerate(lines):
                    # a name alone takes the whole waist of the plinth (Roman, 14 Nov 2026: the lettering was small);
                    # with a second line the name is the big one
                    band = bands[i]
                    cs, info = S.text(M, [line], font, band * 0.72)
                    tw, th = S.size(cs)
                    if tw > face * 0.86:
                        cs = S.fit(cs, width_mm=face * 0.86)
                        tw, th = S.size(cs)
                    bx, by, _, _ = cs.bounds()
                    note["text_cap_mm"].append(round(float(th), 1))
                    note.setdefault("text_width_mm", []).append(round(float(tw), 1))
                    y_top -= band
                    flat = cs.translate([-bx - tw / 2, -by]).extrude(1.2).rotate([90, 0, 0]).translate([0, 0.2, y_top + (band - th) / 2])
                    # built on the front (-Y) face, then turned to its side
                    body = body + flat.translate([0, -(face_w if along else face_d) / 2, 0]).rotate([0, 0, SIDES[side]])
                    names.append((cs.translate([-bx - tw / 2, -by]), [("z", SIDES[side]), ("t", [0, -(face_w if along else face_d) / 2 + 0.2, y_top + (band - th) / 2]), ("x", 90)], 0.0, 1.2))
                    if info.get("missing_chars"):
                        note["missing_chars"] = info["missing_chars"]
                note["engraved_lines"] = len(lines)
            except Exception as e:  # noqa: BLE001 - a name that cannot be set must never lose the customer their model
                note["text_error"] = str(e)[:120]

    # the top of the base lies `sink` above the lowest point of the paws
    z_top = z0 + sink
    base = body.translate([cx, cy, z_top - ped_h])
    risers = []
    for top, pts in steps:
        # a low block round the higher paws, standing 0.3 mm deep in the base; the paws sink into it like into the base
        try:
            from scipy.spatial import ConvexHull
            ring = pts[ConvexHull(pts).vertices]
            outline = M.CrossSection([ring.tolist()]).offset(max(2.0, 0.6 * margin), M.JoinType.Round, 2.0, 64)
            rise = top - (z_top - 0.3)
            if outline.area() <= 0 or rise < 1.0:
                continue
            block, _, _ = _profiled(M, outline, rise, False)
            base = base + block.translate([0, 0, z_top - 0.3])
            bx0, by0, bx1, by1 = outline.bounds()
            risers.append([round(float(bx0), 3), round(float(by0), 3), round(float(bx1), 3), round(float(by1), 3), round(float(top), 3)])
            try:
                from mesh_tool import riser_outline
                riser_outline(outline, top)
            except Exception:  # noqa: BLE001 - the colours of the step are an extra
                pass
        except Exception as e:  # noqa: BLE001 - a base without the step is still a base
            note["step_error"] = str(e)[:120]
    if risers:
        note["risers"] = risers
    try:
        from mesh_tool import name_outline, _mx
        for cs_, steps, z_a, z_b in names:
            name_outline(cs_, _mx(("t", [cx, cy, z_top - ped_h]), *steps), z_a, z_b)
    except Exception:  # noqa: BLE001 - the colours of the name are an extra, never a reason to lose the base
        pass
    figure = as_manifold(m).trim_by_plane([0, 0, 1], z_top - ped_h + 0.05)   # nothing may hang below the base
    joined = _without_dust(from_manifold(figure + base))
    if not len(joined.faces) or not joined.is_watertight:
        raise ValueError("stand_not_joined")
    note["face_width_mm"] = round(float(face_d if along else face_w), 1)
    note.update({"pedestal_height": round(float(ped_h), 1), "pedestal_auto": round(float(ped_auto), 1), "base_mm": [round(float(w), 1), round(float(d), 1)], "name_side": side, "seat_z": float(z_top)})
    return joined, note
