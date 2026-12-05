"""Small pits in the surface of a finished figure: found, counted and closed.

    python pit_tool.py detect <in.stl>
    python pit_tool.py fill <in.stl> <out.stl>
    python pit_tool.py sample <out.stl>      (for the tests: a ball with blind holes, a hole through, a ball that touches it)

A pit is a small blind cavity under the surface: narrower than PIT_WIDTH, deep (PIT_DEPTH), drilled into one surface, not
a hole through the shape. The finger holes of a bowling ball are such pits (the trophy F26-000240,
5 Dec 2026: the generator drilled ten of them into the ball and joined them inside it; the faceted style turned every round
mouth into a ragged square notch where facets meet and the print read as damaged). At the size of a statuette they are
below what a facet shows as a shape. Every measure is a share of the figure's largest size, so a figure has the same pits
at 80 mm and at 200 mm.

How they are found: the body as voxels (solid_grid: exact, 200 along the largest size) is "closed" with a ball of half the
width (grown by it, then shrunk by it) and what the closing sealed off is filled. What that adds is every place a ball of
that size does not reach: pits, grooves, the creases where two parts meet, gaps narrower than the width.

In what the closing added, a voxel is "in a hole" when the body stands in at least PIT_ENCLOSED of the directions round it
(42 ways are followed from every voxel under the closed surface). The voxels in a hole are split into cores and each is
measured:

  alone   the share the core has of the piece the closing added there. A hole drilled into one surface is a piece of its
          own (0.5-0.95); the blind corner between three balls, behind a strap or between an arm and the body is the deep
          end of a web of creases (under 0.25): not a hole. One exception: a chamber under the surface, wide and nearly
          closed all round (CHAMBER_*), is a pit even when its mouth opens into the gap beside another part (two finger
          holes of the bowling ball look at the pin beside it).
  fat     the largest ball that fits into the air of the core
  depth   how far its deepest voxel lies under the closed surface
  length  the longest side of its box
  mouths  its openings to the air, and where each looks. Two mouths that look in opposite ways are the two ends of a hole
          THROUGH a shape (a ring, a tube): it stays, always. The finger holes of one ball, joined inside it, have several
          mouths that look much the same way: one pit.

Kinds:
  pit      blind, alone, deep and of some volume: finger holes. Counted, and closed by fill().
  dimple   the same but small (the bolt holes of a dartboard, the holes of a floorball): relief. Counted for the record,
           never touched.
  open     a hole through; long; sealed (a bubble inside the body): not counted, not touched.

fill() closes the pits. A hole of its own is filled whole, then the surface round each mouth is carried across it (a membrane:
the ball's own curve, not a flat lid). A chamber whose mouth opens into the crease beside another part is filled as far as it
is closed in and then straight out to the plane of its rim, never sideways, so the two parts are not joined. Each filling is a
plug whose skin lies a hair under the new surface, joined to the figure by an exact union (manifold3d). The result is taken
only when it is closed, the same bodies and grew by no more than the plugs; otherwise the figure stays as it came and the note
says why. Dimples, holes through and creases are never touched.

Answers one JSON line.
"""
import json
import sys

# every measure is a share of the figure's largest size
PIT_WIDTH = 0.04       # the widest pocket that is looked at (4.8 mm on a 120 mm figure): the closing ball is half of it
PIT_DEPTH = 0.022      # a pit is at least this deep (2.6 mm on 120 mm); the finger holes are 0.035-0.085
PIT_MAX_LEN = 0.25     # ... and no longer than this (holes joined inside a ball were 0.17)
DIMPLE_DEPTH = 0.008   # under it: relief (an eye socket, the line of a mouth), not counted at all
PIT_ENCLOSED = 0.9     # the share of the directions in which no way leads out: from it a voxel is "in a hole"
PIT_SIGHT = 0.15       # how far a way is followed: a hole deeper than this reads as open at its far end
PIT_OPEN_DEG = 120.0   # two mouths that look this far apart are the two ends of a hole through the shape: not a pit
PIT_VOLUME = 1e-5      # the least volume of a pit's core, as a share of the size cubed (17 mm3 on 120 mm); smaller: a dimple
PIT_FAT = 0.02         # the least width of a pit (the largest ball that fits into it)
DIMPLE_FAT = 0.008     # ... and of a dimple
PIT_ALONE = 0.38       # the least share the hole has of the piece the closing added there (finger holes 0.5-0.9, the deep end of a crease under 0.25)
CHAMBER_ENCLOSED = 0.955  # a chamber under the surface is a pit even at the end of a crease: this closed in (others there: under 0.95),
CHAMBER_FAT = 0.035       # ... this wide (the corners between balls or behind a strap: under 0.032)
CHAMBER_VOLUME = 2e-5     # ... and of this volume
NECK_ENCLOSED = 0.8    # how closed in the way from a hole to the surface still is
PIT_MIN_VOXELS = 6     # dust of the voxel grid
PIT_GRID = 200.0       # voxels along the largest size
SLEEVE = 7             # voxels from a hole's core to its mouth, at most
CAP_UP = 6             # voxels of air above a mouth in which the surface is made anew
CAP_SIDE = 2           # voxels of the body round and under a mouth in which it is made anew
FIELD = 4              # voxels: how far from the surface the distance field is kept
PLUG_UNDER = 0.1       # voxels the skin of a plug lies under the new surface


def solid_grid(m, pitch, pad):
    """
    The inside of a closed mesh as voxels, exact at the voxel centres: every triangle is crossed by the vertical lines through
    the centres under it, each crossing counts +1 going in and -1 going out, the running sum along Z is the inside. No
    sampling, so a hole two voxels wide stays open (mesh_tool.surface_grid seals it). Returns (grid, origin); grid[i, j, k]
    covers origin + (i, j, k) * pitch.
    """
    import numpy as np
    origin = np.asarray(m.bounds[0], dtype=float) - pad * pitch
    shape = np.ceil((np.asarray(m.bounds[1], dtype=float) - origin) / pitch).astype(int) + pad + 1
    tri = (np.asarray(m.triangles, dtype=float) - origin) / pitch - 0.5       # in voxel-centre coordinates
    # centres a hair off the lattice: no centre lies exactly on an edge or a vertex of the projection
    tri[:, :, 0] += 1.2345e-4
    tri[:, :, 1] += 2.3456e-4
    x, y, z = tri[:, :, 0], tri[:, :, 1], tri[:, :, 2]
    den = (y[:, 1] - y[:, 2]) * (x[:, 0] - x[:, 2]) + (x[:, 2] - x[:, 1]) * (y[:, 0] - y[:, 2])
    ok = np.abs(den) > 1e-12
    x, y, z, den = x[ok], y[ok], z[ok], den[ok]
    x0, y0 = np.ceil(x.min(axis=1)).astype(int), np.ceil(y.min(axis=1)).astype(int)
    nx, ny = np.floor(x.max(axis=1)).astype(int) - x0 + 1, np.floor(y.max(axis=1)).astype(int) - y0 + 1
    counts = np.zeros(shape, dtype=np.int16)
    sign = np.where(den > 0, -1, 1).astype(np.int16)      # den > 0: the normal looks up, the line leaves the body there
    side = np.maximum(nx, ny)
    # triangles go by the size of their box, in a few classes (1, 2, 4, 8 ... centres a side): a handful of numpy passes
    # for a fine mesh; the centres of the class's box that lie outside a triangle fail its test like any other
    k = 1
    while True:
        group = np.where((side > k // 2 if k > 1 else side > 0) & (side <= k))[0]
        if len(group):
            gx, gy = np.meshgrid(np.arange(k), np.arange(k), indexing="ij")
            for part in np.array_split(group, max(1, len(group) * k * k // 2_000_000)):
                px = (x0[part][:, None] + gx.reshape(1, -1)).astype(float)
                py = (y0[part][:, None] + gy.reshape(1, -1)).astype(float)
                X, Y, Z, D = x[part], y[part], z[part], den[part][:, None]
                w0 = ((Y[:, 1] - Y[:, 2])[:, None] * (px - X[:, 2][:, None]) + (X[:, 2] - X[:, 1])[:, None] * (py - Y[:, 2][:, None])) / D
                w1 = ((Y[:, 2] - Y[:, 0])[:, None] * (px - X[:, 2][:, None]) + (X[:, 0] - X[:, 2])[:, None] * (py - Y[:, 2][:, None])) / D
                w2 = 1.0 - w0 - w1
                hit = (w0 >= 0) & (w1 >= 0) & (w2 >= 0)
                if not hit.any():
                    continue
                zz = (w0 * Z[:, 0][:, None] + w1 * Z[:, 1][:, None] + w2 * Z[:, 2][:, None])[hit]
                kk = np.clip(np.ceil(zz).astype(int), 0, shape[2] - 1)          # the first centre above the crossing
                i = np.clip(px[hit].astype(int), 0, shape[0] - 1)
                j = np.clip(py[hit].astype(int), 0, shape[1] - 1)
                np.add.at(counts, (i, j, kk), np.broadcast_to(sign[part][:, None], hit.shape)[hit])
        if k >= int(side.max(initial=0)):
            break
        k *= 2
    return np.cumsum(counts, axis=2, dtype=np.int16) > 0, origin


def _round_steps(n):
    """The neighbourhoods of n growing steps that together make a ball of n voxels (faces, then faces and edges, in turn)."""
    from scipy import ndimage
    return [ndimage.generate_binary_structure(3, 1 if k % 2 == 0 else 2) for k in range(n)]


def _sight(solid, closed, at, dirs, reach):
    """
    For every voxel of `at` (N x 3 indices) and every direction: True where the way is open, that is where it comes out into
    the air above the closed surface, or meets no body within `reach` voxels.
    """
    import numpy as np
    free = np.zeros((len(at), len(dirs)), dtype=bool)
    shape = np.array(solid.shape)
    vi, di = np.divmod(np.arange(len(at) * len(dirs)), len(dirs))       # the rays still on their way
    start = at.astype(np.float32)
    for t in range(1, reach + 1):
        pos = np.rint(start[vi] + dirs[di] * t).astype(np.int32)
        inside = ((pos >= 0) & (pos < shape)).all(axis=1)
        free[vi[~inside], di[~inside]] = True                           # left the grid: open air
        vi, di, pos = vi[inside], di[inside], pos[inside]
        out = ~closed[pos[:, 0], pos[:, 1], pos[:, 2]]
        free[vi[out], di[out]] = True
        on = ~out & ~solid[pos[:, 0], pos[:, 1], pos[:, 2]]
        vi, di = vi[on], di[on]
        if not len(vi):
            break
    free[vi, di] = True
    return free


def pockets(m, width=None, grid=PIT_GRID):
    """
    Every hole-like pocket of the figure, measured. `width` in the figure's units (None: PIT_WIDTH of its largest size).
    Returns (list of dicts, context); the context (grids, labels) is what fill() needs. Each dict: kind (pit, dimple, long,
    open, sealed), at [x, y, z] (its mouth), depth_mm, length_mm, volume_mm3 (in the figure's units), mouths, spread (degrees
    between the two mouths that look farthest apart), enclosed, alone.
    """
    import numpy as np
    import trimesh
    from scipy import ndimage
    size = float(max(m.extents))
    pitch = size / float(grid)
    width = float(width) if width else PIT_WIDTH * size
    steps = max(2, int(round(width / 2.0 / pitch)))
    solid, origin = solid_grid(m, pitch, steps + 3)
    grown = solid
    for st in _round_steps(steps):
        grown = ndimage.binary_dilation(grown, structure=st)
    closed = grown
    for st in _round_steps(steps):
        closed = ndimage.binary_erosion(closed, structure=st)
    # a cavity whose mouth the closing sealed (finger holes wider inside than at the surface) belongs to the pocket
    closed = ndimage.binary_fill_holes(closed | solid)
    added = closed & ~solid
    full = np.ones((3, 3, 3), dtype=bool)
    ctx = {"solid": solid, "closed": closed, "added": added, "labels": np.zeros(solid.shape, dtype=np.int32), "origin": origin, "pitch": pitch, "size": size}
    found = []
    # only what lies under the closed surface can be in a hole: the thin skin the closing lays into every crease is left out
    under = added & ndimage.binary_erosion(closed, structure=full)
    at = np.argwhere(under)
    if not len(at):
        return found, ctx
    dirs = np.asarray(trimesh.creation.icosphere(subdivisions=1).vertices, dtype=np.float32)
    dirs /= np.linalg.norm(dirs, axis=1)[:, None]
    free = _sight(solid, closed, at, dirs, max(4, int(round(PIT_SIGHT * size / pitch))))
    shut = 1.0 - free.mean(axis=1)
    # the way from a hole to the surface: what the closing added there and is still closed in (NECK_ENCLOSED), and the skin
    # of it at the closed surface. A hole whose mouth opens into the gap between two parts is not followed out into the gap.
    neck = np.zeros(solid.shape, dtype=bool)
    near = at[shut >= NECK_ENCLOSED]
    neck[near[:, 0], near[:, 1], near[:, 2]] = True
    neck |= added & ~under & ndimage.binary_dilation(neck, structure=full, iterations=2)
    ctx["neck"] = neck
    held = shut >= PIT_ENCLOSED
    at, free = at[held], free[held]
    core = np.zeros(solid.shape, dtype=bool)
    core[at[:, 0], at[:, 1], at[:, 2]] = True
    labels, count = ndimage.label(core, structure=full)
    ctx["labels"] = labels
    if not count:
        return found, ctx
    of = labels[at[:, 0], at[:, 1], at[:, 2]]
    # what the closing added, piece by piece: a hole drilled into one surface is a piece of its own, the blind corner between
    # three balls or behind a strap is the deep end of a web of creases
    webs, _ = ndimage.label(added, structure=full)
    web_size = np.bincount(webs.ravel())
    web_of = webs[at[:, 0], at[:, 1], at[:, 2]]
    reach = int(np.ceil(PIT_DEPTH * size / pitch)) + 8          # depths are measured this far (voxels); deeper reads as "at least"
    air_near = None
    counts = np.bincount(of, minlength=count + 1)
    # the piece each core lies in (cores are connected, so one voxel says it)
    first = np.zeros(count + 1, dtype=np.int64)
    first[of[::-1]] = np.arange(len(of))[::-1]
    for k, box in enumerate(ndimage.find_objects(labels), start=1):
        n = int(counts[k])
        if box is None or n < PIT_MIN_VOXELS:
            continue
        alone = n / float(max(1, web_size[web_of[first[k]]]))
        length = float(max(s.stop - s.start for s in box)) * pitch
        lo = [max(0, s.start - reach) for s in box]
        sl = tuple(slice(lo[a], box[a].stop + reach) for a in range(3))
        mine = labels[sl] == k
        deep_field = ndimage.distance_transform_edt(np.pad(closed[sl], 1, constant_values=True))[1:-1, 1:-1, 1:-1]
        deep = float(deep_field[mine].max()) * pitch
        # how fat the hole is: the largest ball that fits into the air there (a crease or the gap between two parts is a thin sheet)
        fat = 2.0 * float(ndimage.distance_transform_edt(~solid[sl])[mine].max()) * pitch
        if deep < DIMPLE_DEPTH * size or fat < DIMPLE_FAT * size:
            continue
        # its mouths: where the hole and its way to the surface (what the closing added, a few voxels from the core) meet the
        # air above the closed surface, and where each mouth looks (away from the closed body)
        pocket = ndimage.binary_dilation(mine, structure=full, iterations=SLEEVE + 2, mask=neck[sl])
        tags, mouths = ndimage.label(pocket & ndimage.binary_dilation(~closed[sl], structure=full), structure=full)
        looks = []
        if mouths > 1:
            slope = np.stack(np.gradient(ndimage.gaussian_filter(closed[sl].astype(np.float32), 1.5)), axis=-1)
            for t in range(1, mouths + 1):
                v = -slope[tags == t].sum(axis=0)
                if float(np.linalg.norm(v)) > 1e-9:
                    looks.append(v / np.linalg.norm(v))
        spread = max([float(np.degrees(np.arccos(np.clip(np.dot(a, b), -1.0, 1.0)))) for i, a in enumerate(looks) for b in looks[i + 1:]], default=0.0)
        mine_at = of == k
        shut_in = 1.0 - float(free[mine_at].mean())
        # where it is: its voxels nearest the surface
        idx = np.argwhere(mine)
        top = idx[deep_field[mine] <= deep_field[mine].min() + 1.0]
        where = origin + (top.mean(axis=0) + np.array(lo) + 0.5) * pitch
        if not mouths and not free[mine_at].any():
            kind = "sealed"                  # a bubble inside the body: nothing of it shows
        elif spread > PIT_OPEN_DEG:
            kind = "open"
        elif length > PIT_MAX_LEN * size:
            kind = "long"
        elif deep >= PIT_DEPTH * size and alone >= PIT_ALONE and n * pitch ** 3 >= PIT_VOLUME * size ** 3 and fat >= PIT_FAT * size:
            kind = "pit"                     # a hole drilled into one surface
        elif deep >= PIT_DEPTH * size and shut_in >= CHAMBER_ENCLOSED and fat >= CHAMBER_FAT * size and n * pitch ** 3 >= CHAMBER_VOLUME * size ** 3:
            kind = "pit"                     # a chamber under the surface whose mouth opens into a crease
        elif alone >= PIT_ALONE:
            kind = "dimple"
        else:
            continue                         # the deep end of a crease or of a gap between two parts: not a hole
        found.append({"kind": kind, "label": k, "at": [round(float(c), 2) for c in where], "depth_mm": round(deep, 2), "length_mm": round(length, 2),
                      "volume_mm3": round(n * pitch ** 3, 2), "mouths": int(mouths), "spread": round(spread), "enclosed": round(shut_in, 3), "alone": round(alone, 2), "fat_mm": round(fat, 2)})
    return found, ctx


def summary(found):
    """The numbers for a report or a log: how many pits and dimples, the deepest pit, where the worst lie."""
    pits = [p for p in found if p["kind"] == "pit"]
    worst = sorted(pits, key=lambda p: -p["depth_mm"])[:12]
    return {"pits": len(pits), "dimples": sum(1 for p in found if p["kind"] == "dimple"),
            "pit_depth_mm": max([p["depth_mm"] for p in pits], default=0.0), "pit_volume_mm3": round(sum(p["volume_mm3"] for p in pits), 1),
            "pits_at": [{k: p[k] for k in ("at", "depth_mm", "length_mm")} for p in worst]}


def detect(m, width=None):
    found, _ = pockets(m, width)
    return summary(found)


def _manifold(t):
    import manifold3d
    import numpy as np
    return manifold3d.Manifold(manifold3d.Mesh(vert_properties=np.asarray(t.vertices, dtype=np.float32), tri_verts=np.asarray(t.faces, dtype=np.uint32)))


def _membrane(field, inside):
    """
    The field with its values `inside` replaced by a membrane stretched from the values round it (the mean of the six
    neighbours everywhere: Laplace's equation, solved by conjugate gradients). Over a hole in a ball the zero of the new
    field is the ball's own surface carried across the mouth, curvature and all; a closing with a ball would sink into it.
    """
    import numpy as np
    from scipy.sparse import coo_matrix
    from scipy.sparse.linalg import cg
    inside = inside.copy()
    inside[[0, -1], :, :] = inside[:, [0, -1], :] = inside[:, :, [0, -1]] = False
    n = int(inside.sum())
    if not n:
        return field
    number = np.full(field.shape, -1, dtype=np.int64)
    number[inside] = np.arange(n)
    at = np.argwhere(inside)
    rows, cols, rhs = [], [], np.zeros(n)
    for axis in range(3):
        for step in (-1, 1):
            q = at.copy()
            q[:, axis] += step
            other = number[q[:, 0], q[:, 1], q[:, 2]]
            known = other < 0
            rhs[known] += field[q[known, 0], q[known, 1], q[known, 2]]
            rows.append(np.flatnonzero(~known))
            cols.append(other[~known])
    rows, cols = np.concatenate(rows), np.concatenate(cols)
    A = coo_matrix((np.concatenate([np.full(n, 6.0), np.full(len(rows), -1.0)]), (np.concatenate([np.arange(n), rows]), np.concatenate([np.arange(n), cols]))), shape=(n, n)).tocsr()
    x, _ = cg(A, rhs, x0=field[inside].astype(float), rtol=1e-4, maxiter=600)
    out = field.astype(float).copy()
    out[inside] = x
    return out


def _to_rim(solid, mouth, out, wide):
    """
    The air before one mouth of a filled chamber, up to the rim of its hole: the hole's cross-section at the mouth, carried
    straight out (`out`, a unit vector) and cut by the plane through the rim. The rim is read from the hole's wall in twelve
    directions round the axis (where the wall ends going out); directions in which the wall goes on (another part stands
    there) or is missing fall out against the median. Nothing is filled sideways of the hole, so the other part is not joined.
    """
    import numpy as np
    from scipy import ndimage
    full = np.ones((3, 3, 3), dtype=bool)
    centre = np.argwhere(mouth).mean(axis=0)
    grid = np.stack(np.meshgrid(*[np.arange(n, dtype=np.float32) for n in solid.shape], indexing="ij"), axis=-1) - centre
    high = grid @ out
    side = np.cross(out, [1.0, 0.0, 0.0] if abs(out[0]) < 0.9 else [0.0, 1.0, 0.0])
    side /= np.linalg.norm(side)
    across = np.cross(out, side)
    u, v = grid @ side, grid @ across
    cross = ndimage.binary_dilation(mouth, structure=full, iterations=int(np.ceil(wide)), mask=~solid & (np.abs(high) <= 1.0))
    at, top = np.argwhere(cross), np.array(solid.shape) - 1
    reach = 1.4 * wide + 3.0        # the core ends where the hole is still PIT_ENCLOSED closed in: about 1.3 of its half width under the rim
    column = np.zeros(solid.shape, dtype=bool)
    for step in np.arange(0.0, reach + 0.01, 0.5):
        q = np.clip(np.rint(at + out * step).astype(int), 0, top)
        column[q[:, 0], q[:, 1], q[:, 2]] = True
    column = ndimage.binary_closing(column, structure=full) & ~solid
    wall = solid & ndimage.binary_dilation(column, structure=full, iterations=2)
    hw, uw, vw = high[wall], u[wall], v[wall]
    sector = np.floor((np.arctan2(vw, uw) + np.pi) / (2 * np.pi) * 12).astype(int) % 12
    rims = []
    for k in range(12):
        steps = np.unique(np.floor(hw[sector == k]).astype(int))
        steps = steps[steps >= -1]
        if not len(steps) or steps[0] > 1:
            continue                         # no wall at the mouth this way
        last = steps[0]
        for h in steps[1:]:
            if h - last > 1:
                break
            last = h
        if last >= reach - 1.0:
            continue                         # the wall goes on: another part
        here = (sector == k) & (np.floor(hw) == last)
        rims.append((float(uw[here].mean()), float(vw[here].mean()), float(hw[here].mean()) + 0.5))
    if len(rims) < 3:
        return np.zeros(solid.shape, dtype=bool)
    rims = np.array(rims)
    level = float(np.median(rims[:, 2]))
    good = rims[np.abs(rims[:, 2] - level) <= 2.0]
    tilt = np.zeros(2)
    if len(good) >= 5:
        fit = np.linalg.lstsq(np.c_[np.ones(len(good)), good[:, :2]], good[:, 2], rcond=None)[0]
        level, tilt = float(fit[0]), np.clip(fit[1:], -0.5, 0.5)
    return column & (high <= level + tilt[0] * u + tilt[1] * v - 0.5)


def fill(m, width=None):
    """
    The figure with its pits closed. Returns (mesh, note): note["pits"] and ["dimples"] as they were found, ["pits_filled"]
    how many plugs went in, ["pit_fill_error"] when the figure stays as it came.
    """
    import numpy as np
    import trimesh
    from scipy import ndimage
    from skimage import measure
    found, ctx = pockets(m, width)
    note = summary(found)
    chosen = [p for p in found if p["kind"] == "pit"]
    if not chosen:
        return m, note
    if not m.is_watertight:
        note["pit_fill_error"] = "open_figure"
        return m, note
    pitch, origin, labels, solid = ctx["pitch"], ctx["origin"], ctx["labels"], ctx["solid"]
    full = np.ones((3, 3, 3), dtype=bool)
    try:
        work = solid.copy()                  # the body as it fills up: a pit sees the plugs of its neighbours
        boxes = ndimage.find_objects(labels)
        plug, filled = [], 0.0
        for p in chosen:
            box = boxes[p["label"] - 1]
            reach = SLEEVE + 2 + CAP_UP + FIELD + 3
            sl = tuple(slice(max(0, s.start - reach), s.stop + reach) for s in box)
            core = labels[sl] == p["label"]
            body = work[sl]
            was = body.copy()
            if p["alone"] >= PIT_ALONE:
                # the pocket: the hole's core and the way from it to the surface (what the closing added, a few voxels from
                # the core). It is filled whole. That leaves a dish at every mouth, as deep as the closing ball sank into it.
                pocket = ndimage.binary_dilation(core, structure=full, iterations=SLEEVE + 2, mask=ctx["neck"][sl])
                mouth = pocket & ndimage.binary_dilation(~ctx["closed"][sl], structure=full)
                body |= pocket
                # the cap: over each dish the surface round it is carried across (a membrane, _membrane). Made anew are the
                # air above the dish and a thin lens of the body under it; everything else keeps its distance to the surface.
                lens = ndimage.binary_dilation(mouth, structure=full, iterations=CAP_UP) & (~body | ndimage.binary_dilation(mouth, structure=full, iterations=CAP_SIDE))
                field = np.where(body, 0.5 - ndimage.distance_transform_edt(body), ndimage.distance_transform_edt(~body) - 0.5)
                field = _membrane(np.clip(field, -FIELD, FIELD), lens)
                body |= lens & (field < 0)
            else:
                # a chamber whose mouth opens into the crease beside another part (two finger holes of the bowling ball look
                # at the pin that stands against it). A surface carried across such a mouth would join the two parts over
                # the whole crease. So the chamber is filled as far as it is closed in, each mouth is filled on straight
                # out, as wide as the hole is, up to the plane of its rim (_to_rim), and the face of the filling is rounded.
                pocket = core.copy()
                slope = np.stack(np.gradient(ndimage.gaussian_filter((body | core).astype(np.float32), 1.5)), axis=-1)
                tags, mouths = ndimage.label(core & ndimage.binary_dilation(~(body | core), structure=full), structure=full)
                wide = float(ndimage.distance_transform_edt(~body)[core].max())
                for t in range(1, mouths + 1):
                    out = -slope[tags == t].sum(axis=0)
                    if int((tags == t).sum()) >= 4 and float(np.linalg.norm(out)) > 1e-9:
                        pocket |= _to_rim(was, tags == t, out / np.linalg.norm(out), wide)
                lens = np.zeros(core.shape, dtype=bool)
                body |= pocket
                field = np.clip((0.5 - ndimage.gaussian_filter(body.astype(np.float32), 1.0)) * 2.0 * FIELD, -FIELD, FIELD)
            # what was sealed off (the far end of a chamber the pocket did not reach) is filled too: no bubble stays inside
            sealed = ndimage.binary_fill_holes(body) & ~body
            body |= sealed
            field[sealed] = -1.0
            filled += float((body & ~was).sum())
            # the plug: the pocket, the cap, and two voxels of the body round the pocket so the union has something to bite;
            # its skin lies a hair under the new surface, so nothing of it stands proud of the figure
            part_of = ndimage.binary_dilation(pocket | sealed, structure=full, iterations=2) | lens
            field[~part_of] = FIELD
            if float(field.min()) >= -PLUG_UNDER:
                continue
            verts, faces, _, _ = measure.marching_cubes(np.pad(field, 1, constant_values=FIELD), level=-PLUG_UNDER)
            start = np.array([s.start for s in sl], dtype=float) - 1.0
            part = trimesh.Trimesh((verts + start + 0.5) * pitch + origin, faces, process=True)
            if part.volume < 0:
                part.invert()
            # crumbs of the grid (a few voxels cut off by the edge of the plug) would stay in the figure as bodies of their own
            plug.extend(piece for piece in part.split(only_watertight=True) if float(piece.volume) > 8 * pitch ** 3)
        if not plug:
            note["pit_fill_error"] = "no_plug"
            return m, note
        joined, used = _manifold(m), 0
        for part in plug:
            # a plug at a time: one that is not a clean solid is left out, the others still close their pits, and the
            # count after the closing says what is left
            one = _manifold(part)
            if one.is_empty() or one.volume() <= 0:
                continue
            joined = joined + one
            used += 1
        if not used:
            note["pit_fill_error"] = "no_plug"
            return m, note
        out_mesh = joined.to_mesh()
        made = trimesh.Trimesh(np.asarray(out_mesh.vert_properties)[:, :3], np.asarray(out_mesh.tri_verts), process=False)
        if int(made.body_count) > int(m.body_count):
            # a bubble of a voxel or two shut in between a plug and the body: nothing of it shows, and it would count as a body
            kept = [piece for piece in made.split(only_watertight=False) if not (float(piece.volume) < 0 and -float(piece.volume) < 64 * pitch ** 3)]
            if kept:
                made = trimesh.util.concatenate(kept)
                made = trimesh.Trimesh(made.vertices, made.faces, process=False)
        grew = float(made.volume) - float(m.volume)
        most = filled * pitch ** 3 * 1.3 + float(pitch) ** 3 * 50
        if not (len(made.faces) and made.is_watertight):
            note["pit_fill_error"] = "open"
        elif int(made.body_count) > int(m.body_count):
            note["pit_fill_error"] = "split"
        elif grew < -1e-3 * abs(float(m.volume)) or grew > most:
            note["pit_fill_error"] = "volume %+.1f mm3" % grew
        else:
            note["pits_filled"] = len(chosen)
            note["pit_fill_mm3"] = round(grew, 1)
            return made, note
    except Exception as e:  # noqa: BLE001 - the figure as it came is better than none
        note["pit_fill_error"] = str(e)[:120]
    return m, note


def sample():
    """
    The figure the tests are made on, 120 mm high: a ball of 48 mm on a stem, with three blind holes (4 mm wide, 9 mm deep: finger
    holes), one hole of 4 mm right through it, a shallow dish (an eye socket), and a second ball that touches the first (the gap
    between two parts that meet).
    """
    import numpy as np
    import trimesh
    T = trimesh.transformations

    def rod(a, b, r):
        a, b = np.asarray(a, dtype=float), np.asarray(b, dtype=float)
        c = trimesh.creation.cylinder(radius=r, height=float(np.linalg.norm(b - a)), sections=32)
        c.apply_transform(trimesh.geometry.align_vectors([0, 0, 1], (b - a) / np.linalg.norm(b - a)))
        c.apply_translation((a + b) / 2)
        return _manifold(c)

    def ball(c, r):
        s = trimesh.creation.icosphere(subdivisions=4, radius=r)
        s.apply_translation(c)
        return _manifold(s)

    c = np.array([0.0, 0.0, 96.0])
    body = ball(c, 24.0) + rod([0, 0, 0], [0, 0, 76], 9.0) + ball([42.0, 0.0, 96.0], 19.0)
    for d in ([-1.0, 0.0, 0.3], [-0.5, -0.8, 0.5], [-0.3, 0.9, 0.2]):
        d = np.asarray(d) / np.linalg.norm(d)
        body = body - rod(c + d * 15.0, c + d * 30.0, 2.0)                    # blind: 9 mm into the ball
    body = body - rod(c + [0, -30, 8], c + [0, 30, 8], 2.0)                   # through
    body = body - ball(c + np.array([0.0, 0.0, 1.0]) * 27.0, 4.0)             # a dish 1 mm deep on the top
    out = body.simplify(0.01).to_mesh()       # no sliver triangles: an STL written from it reads back closed
    return trimesh.Trimesh(np.asarray(out.vert_properties)[:, :3], np.asarray(out.tri_verts), process=False)


def main(argv):
    import trimesh
    if len(argv) < 3 or argv[1] not in ("detect", "fill", "sample"):
        print(json.dumps({"ok": False, "error": "usage"}))
        sys.exit(1)
    try:
        if argv[1] == "sample":
            made = sample()
            made.export(argv[2], file_type="stl")
            print(json.dumps({"ok": True, "out": argv[2], "watertight": bool(made.is_watertight), "volume_mm3": round(float(made.volume), 1)}))
            return
        m = trimesh.load(argv[2], force="mesh")
        if not m.is_watertight:
            # triangles that fell to a line when the file's vertices were merged
            m.update_faces(m.nondegenerate_faces())
            m.remove_unreferenced_vertices()
        if argv[1] == "detect":
            print(json.dumps(dict({"ok": True}, **detect(m))))
            return
        made, note = fill(m)
        made.export(argv[3], file_type="stl")
        print(json.dumps(dict({"ok": True, "out": argv[3], "triangles": int(len(made.faces))}, **note)))
    except Exception as e:  # noqa: BLE001
        print(json.dumps({"ok": False, "error": str(e)[:200]}))
        sys.exit(1)


if __name__ == "__main__":
    main(sys.argv)
