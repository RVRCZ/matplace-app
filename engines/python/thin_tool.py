"""The thinnest place of a figure that carries the rest of it (docs/AL.md 10.16).

    python thin_tool.py thin <model.stl|glb> <base_h_mm>
        -> {"ok": true, "thin_mm": 2.3, "z_mm": 21.4, "carried": 0.62, "longest_mm": 100.0, "pitch_mm": 0.31, "seconds": 1.9}

A statue breaks between its layers where it is thinnest and still holds something up: a horse's legs of 2 to 4 mm
snapped when the supports were broken off (F26-000280, 20 Dec 2026), although they were printed solid. The page
therefore offers a figure only in sizes where that place is thick enough (config farm.figure_min_section_mm).

How it is measured. The mesh is filled with voxels (the longest side in GRID steps, by parity along Z) and read layer by layer from the
top of its base (`base_h_mm` above its lowest point; 0 = it has none, the plate is the ground). Every layer falls into
islands; an island is as thick as the largest circle that fits into it. Islands of neighbouring layers that overlap
are joined. An island counts when
  - it is reached from the ground by going up through islands (a hanging tail or a lifted paw is not), and
  - what stands on it is at least CARRIED of the whole figure (the tip of an ear or of a tail carries nothing; a leg
    carries the body, a neck the head). What rests on several islands of one layer is shared among them by their area.
`thin_mm` is the thinnest such island, the median of the RUN thinnest layers of one limb being taken so that a single
ragged layer does not decide. Nothing counted (a bust, a lying cat: one island from the ground up) gives the thinnest
island of the trunk itself. A mesh that cannot be filled answers ok false and nothing is limited.
"""
import json
import sys
import os
import time

DEBUG = bool(os.environ.get('THIN_DEBUG'))
GRID = 320          # voxels along the longest side
CARRIED = 0.03      # an island counts when at least this share of the figure stands above it
RUN = 3             # the thinnest island is the median of this many thinnest counted layers
LIMB = 0.05         # an island under this share of its layer's standing section is a strand, not a limb
FOOT = 0.015        # without a base: this share of the longest side above the plate is not read (rounded soles)


def out(d):
    sys.stdout.write(json.dumps(d))
    sys.stdout.flush()
    sys.exit(0)


def load(path):
    import trimesh

    low = path.lower()
    m = trimesh.load(path, force='mesh', **({'skip_materials': True} if low.endswith(('.glb', '.gltf')) else {}))
    if isinstance(m, trimesh.Scene):
        m = trimesh.util.concatenate(list(m.geometry.values()))
    if low.endswith(('.glb', '.gltf')):
        # glTF stands on Y: the printed model stands on Z
        m.apply_transform([[1, 0, 0, 0], [0, 0, -1, 0], [0, 1, 0, 0], [0, 0, 0, 1]])
    return m


def fill(tri, lo, pitch, shape):
    """Voxels inside the mesh, by parity along Z: every triangle marks the cells of the columns whose centre it covers, from its height
    upwards; an odd number of marks is inside. Small triangles (nearly all of a generated mesh) are marked together, large ones one by one."""
    import numpy as np

    nx, ny, nz = shape
    toggles = np.zeros((nx, ny, nz + 1), dtype=np.int32)
    # column centres sit a hair off the grid so that no centre lies exactly on an edge shared by two triangles
    ox, oy = lo[0] + 0.5 * pitch + 1.7e-5 * pitch, lo[1] + 0.5 * pitch + 3.1e-5 * pitch
    a, b, c = tri[:, 0], tri[:, 1], tri[:, 2]
    det = (b[:, 0] - a[:, 0]) * (c[:, 1] - a[:, 1]) - (c[:, 0] - a[:, 0]) * (b[:, 1] - a[:, 1])
    keep = np.abs(det) > 1e-12
    a, b, c, det = a[keep], b[keep], c[keep], det[keep]
    x0 = np.ceil((np.minimum(np.minimum(a[:, 0], b[:, 0]), c[:, 0]) - ox) / pitch).astype(np.int64)
    x1 = np.floor((np.maximum(np.maximum(a[:, 0], b[:, 0]), c[:, 0]) - ox) / pitch).astype(np.int64)
    y0 = np.ceil((np.minimum(np.minimum(a[:, 1], b[:, 1]), c[:, 1]) - oy) / pitch).astype(np.int64)
    y1 = np.floor((np.maximum(np.maximum(a[:, 1], b[:, 1]), c[:, 1]) - oy) / pitch).astype(np.int64)
    some = (x1 >= x0) & (y1 >= y0)
    a, b, c, det, x0, x1, y0, y1 = a[some], b[some], c[some], det[some], x0[some], x1[some], y0[some], y1[some]

    def mark(sel, ix, iy):
        px, py = ox + ix * pitch, oy + iy * pitch
        A, B, C, D = a[sel], b[sel], c[sel], det[sel]
        u = ((px - A[:, 0]) * (C[:, 1] - A[:, 1]) - (C[:, 0] - A[:, 0]) * (py - A[:, 1])) / D
        v = ((B[:, 0] - A[:, 0]) * (py - A[:, 1]) - (px - A[:, 0]) * (B[:, 1] - A[:, 1])) / D
        hit = (u >= 0) & (v >= 0) & (u + v <= 1) & (ix >= 0) & (ix < nx) & (iy >= 0) & (iy < ny)
        if not hit.any():
            return
        z = A[hit, 2] + u[hit] * (B[hit, 2] - A[hit, 2]) + v[hit] * (C[hit, 2] - A[hit, 2])
        kz = np.clip(np.ceil((z - (lo[2] + 0.5 * pitch)) / pitch).astype(np.int64), 0, nz)
        np.add.at(toggles, (ix[hit], iy[hit], kz), 1)

    w, h = x1 - x0 + 1, y1 - y0 + 1
    small = (w <= 6) & (h <= 6)
    ids = np.nonzero(small)[0]
    for dx in range(6):
        for dy in range(6):
            sel = ids[(w[ids] > dx) & (h[ids] > dy)]
            if len(sel):
                mark(sel, x0[sel] + dx, y0[sel] + dy)
    for t in np.nonzero(~small)[0]:
        gx, gy = np.meshgrid(np.arange(x0[t], x1[t] + 1), np.arange(y0[t], y1[t] + 1), indexing='ij')
        mark(np.full(gx.size, t), gx.ravel(), gy.ravel())
    return (np.cumsum(toggles[:, :, :nz], axis=2) % 2).astype(bool)


def measure(path, base_h):
    import numpy as np
    from scipy import ndimage

    m = load(path)
    if m is None or len(m.faces) == 0:
        return {'ok': False, 'error': 'empty'}
    lo, hi = m.bounds
    size = hi - lo
    longest = float(size.max())
    if longest <= 0:
        return {'ok': False, 'error': 'flat'}
    pitch = longest / GRID
    shape = tuple(int(np.ceil(s / pitch)) + 1 for s in size)
    grid = fill(np.asarray(m.triangles, dtype=np.float64), lo, pitch, shape)     # x, y, z
    if grid.sum() < 100:
        return {'ok': False, 'error': 'unfilled'}
    z0 = 0.5 * pitch                                   # height of the first voxel layer's centre above the model's lowest point
    first = 0
    if base_h > 0:
        first = int(np.ceil((base_h - z0) / pitch + 0.5))   # the first layer wholly above the base's top
    first = max(0, min(first, grid.shape[2] - 1))
    layers = grid.shape[2]
    structure = np.ones((3, 3), dtype=bool)

    labels = []       # per layer: label image
    area = []         # per layer: voxels of each island
    width = []        # per layer: thickness of each island in mm
    for k in range(first, layers):
        # a sliver one voxel wide is a seam of the filling or a hair, never a limb
        grid[:, :, k] = ndimage.binary_opening(grid[:, :, k], structure=np.ones((2, 2), dtype=bool))
        lab, n = ndimage.label(grid[:, :, k], structure=structure)
        labels.append(lab)
        if n == 0:
            area.append(np.zeros(0))
            width.append(np.zeros(0))
            continue
        idx = np.arange(1, n + 1)
        area.append(ndimage.sum(grid[:, :, k], lab, idx))
        # the largest circle inside: twice the largest distance to the island's edge (the layer is padded so an island at the rim has an edge)
        dist = ndimage.distance_transform_edt(np.pad(grid[:, :, k], 1))[1:-1, 1:-1]
        width.append(2.0 * ndimage.maximum(dist, lab, idx) * pitch)
    count = len(labels)
    total = float(sum(a.sum() for a in area))
    if total <= 0:
        return {'ok': False, 'error': 'nothing above the base'}

    # which islands of layer k touch which of layer k + 1
    links = []
    for k in range(count - 1):
        a, b = labels[k], labels[k + 1]
        both = (a > 0) & (b > 0)
        links.append(set(zip(a[both].tolist(), b[both].tolist())) if both.any() else set())

    # from the ground upwards: reached
    reached = [np.zeros(len(x), dtype=bool) for x in area]
    skip = int(np.ceil(FOOT * longest / pitch))       # the rounded underside of a paw standing on the plate is no thin place
    for k in range(min(count, 2 if first else max(2, skip))):
        reached[k][:] = True                          # whatever starts this low stands on the ground (the plate, or the base's top)
    for k in range(count - 1):
        for i, j in links[k]:
            if reached[k][i - 1]:
                reached[k + 1][j - 1] = True
    # from the top downwards: how much stands on each island. What is above layer k hangs together in pieces (islands joined through the
    # layers above); a piece that rests on several islands of layer k is shared among them by their area: four legs share the body, while
    # a jaw beside the neck, meeting the head again, carries next to nothing of it
    offset = np.concatenate([[0], np.cumsum([len(x) for x in area])]).astype(int)
    parent = np.arange(offset[-1])
    volume = np.concatenate([x.astype(float) for x in area]) if offset[-1] else np.zeros(0)

    def find(n):
        root = n
        while parent[root] != root:
            root = parent[root]
        while parent[n] != root:
            parent[n], n = root, parent[n]
        return root

    carried = [np.zeros(len(x)) for x in area]
    for k in range(count - 2, -1, -1):
        if k + 2 < count:
            for i, j in links[k + 1]:               # layer k+1 joins what is above it
                ra, rb = find(offset[k + 1] + i - 1), find(offset[k + 2] + j - 1)
                if ra != rb:
                    parent[ra] = rb
                    volume[rb] += volume[ra]
        rests = {}
        for i, j in links[k]:
            rests.setdefault(find(offset[k + 1] + j - 1), set()).add(i)
        for root, below in rests.items():
            section = sum(area[k][i - 1] for i in below)
            for i in below:
                carried[k][i - 1] += volume[root] * area[k][i - 1] / section

    counted = []      # (width, layer, carried share)
    trunk = []
    for k in range(skip if first == 0 else 1, count):
        standing = float(area[k][reached[k]].sum()) if len(area[k]) else 0.0
        for i in range(len(area[k])):
            # a strand beside a limb (a lock of the mane that meets the head again) holds nothing: under LIMB of the layer's standing section
            if not reached[k][i] or area[k][i] < LIMB * standing:
                continue
            share = min(1.0, carried[k][i] / total)
            trunk.append((float(width[k][i]), k, share))
            if share >= CARRIED:
                counted.append((float(width[k][i]), k, share))
    pool = counted or trunk
    if not pool:
        return {'ok': False, 'error': 'no island on the ground'}
    pool.sort(key=lambda t: t[0])
    run = pool[:RUN]
    w, k, share = run[len(run) // 2]
    if DEBUG:
        for t in pool[:12]:
            sys.stderr.write('%.2f mm at z %.1f carries %.3f\n' % (t[0], z0 + (first + t[1]) * pitch, t[2]))
    return {'ok': True, 'thin_mm': round(w, 2), 'z_mm': round(z0 + (first + k) * pitch, 1), 'carried': round(share, 3),
            'limbs': bool(counted), 'longest_mm': round(longest, 1), 'pitch_mm': round(pitch, 3)}


def main():
    if len(sys.argv) < 4 or sys.argv[1] != 'thin':
        out({'ok': False, 'error': 'usage: thin_tool.py thin <model> <base_h_mm>'})
    began = time.time()
    try:
        r = measure(sys.argv[2], max(0.0, float(sys.argv[3])))
    except Exception as e:  # a mesh nobody could fill limits nothing
        r = {'ok': False, 'error': str(e)[:200]}
    r['seconds'] = round(time.time() - began, 2)
    out(r)


if __name__ == '__main__':
    main()
