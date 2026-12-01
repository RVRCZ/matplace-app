"""
A light copy of a big mesh, only to be looked at in the browser (docs/AL.md §14.11).

    python preview_tool.py <in.stl> <out.stl> <target_faces> [ranges-json]

A painted key ring of 1.4 M triangles is 68 MB (31 MB over the wire) to download and parse before it shows. The slice, the
price and the print keep the original; the browser gets about `target` triangles of it. decimate_tool.py is no use here: it
guards what is printed (watertight bodies, sampled deviation) and takes a minute, and it forgets which triangle had which colour.

Edges are collapsed by their quadrics (fast_simplification, the library decimate_tool.py uses), the collapses followed back
to the triangles: one that is left keeps its place and its colour, so the ranges by colour (`ranges`: [[from, to], …] over
the input) stay ranges of the result. Without the library the corners are joined by the cells of a grid (Rossignac and
Borrel), every cell's one corner where the planes of its triangles meet best (Lindstrom); rougher where two colours meet.
The model's outermost corners stay on its box, so the size on show is the model's own.

Prints one JSON object: {ok, before, after, ranges, way, seconds} or {ok: false, reason}.
"""
import json
import sys
import time


def answer(**data):
    print(json.dumps(data))
    sys.exit(0)


REC = [("n", "<f4", 3), ("v", "<f4", (3, 3)), ("a", "<u2")]


def cells(corners, lo, step):
    """The cell of every corner as a running index, and how many cells there are."""
    import numpy as np
    q = np.floor((corners - lo) / step).astype(np.int64)
    dims = q.max(axis=0) + 1
    key = (q[:, 0] * dims[1] + q[:, 1]) * dims[2] + q[:, 2]
    _, inv = np.unique(key, return_inverse=True)
    inv = inv.reshape(-1)
    return inv, int(inv.max()) + 1


def kept(faces):
    import numpy as np
    a, b, c = faces[:, 0], faces[:, 1], faces[:, 2]
    return np.flatnonzero((a != b) & (b != c) & (a != c))


def place(tri, inv, n, lo, hi, step, keep):
    """Where every cell's corner stands: the least-squares meeting point of its triangles' planes, held in the cell's reach."""
    import numpy as np
    corners = tri.reshape(-1, 3)
    count = np.bincount(inv, minlength=n).astype(np.float64)
    mean = np.stack([np.bincount(inv, weights=corners[:, k], minlength=n) for k in range(3)], axis=1) / count[:, None]
    normal = np.cross(tri[:, 1] - tri[:, 0], tri[:, 2] - tri[:, 0])
    length = np.linalg.norm(normal, axis=1)
    good = length > 0
    normal[good] /= length[good, None]
    # about each cell's own mean, so a small cell far from the origin loses no digits
    weight = np.repeat(length, 3)
    N = np.repeat(normal, 3, axis=0)
    d = np.einsum("ij,ij->i", N, corners - mean[inv])
    A = np.empty((n, 3, 3))
    b = np.empty((n, 3))
    for i in range(3):
        b[:, i] = np.bincount(inv, weights=weight * N[:, i] * d, minlength=n)
        for j in range(i, 3):
            A[:, i, j] = A[:, j, i] = np.bincount(inv, weights=weight * N[:, i] * N[:, j], minlength=n)
    trace = np.trace(A, axis1=1, axis2=2)
    safe = trace > 0
    A[~safe] = np.eye(3)
    b[~safe] = 0
    trace[~safe] = 3.0
    # a flat or a round patch says nothing along its own surface: a little pull to the mean there
    A += np.eye(3)[None] * (trace * 3e-2)[:, None, None]
    move = np.linalg.solve(A, b[:, :, None])[:, :, 0]
    far = np.linalg.norm(move, axis=1)
    limit = 0.5 * step
    long = far > limit
    move[long] *= (limit / far[long])[:, None]
    at = np.clip(mean + move, lo, hi)
    # a triangle that came out folded over: its corners go back to the mean, where neighbours rarely cross
    faces = inv.reshape(-1, 3)[keep]
    for _ in range(3):
        new = np.cross(at[faces[:, 1]] - at[faces[:, 0]], at[faces[:, 2]] - at[faces[:, 0]])
        folded = np.einsum("ij,ij->i", new, normal[keep]) < 0
        back = np.unique(faces[folded])
        back = back[(at[back] != mean[back]).any(axis=1)]
        if not len(back):
            break
        at[back] = mean[back]
    return at


def cluster(tri, target, lo, hi, size):
    """Corners, triangles (by corner) and which triangles are left, joined by the cells of a grid."""
    import numpy as np
    n, corners = len(tri), tri.reshape(-1, 3)
    area = 0.5 * float(np.linalg.norm(np.cross(tri[:, 1] - tri[:, 0], tri[:, 2] - tri[:, 0]), axis=1).sum())
    # two triangles a cell of the surface; then corrected by what came out (the count goes with the square of the step)
    step = max((2.6 * area / target) ** 0.5, size / 1e5)
    best = None
    for _ in range(5):
        inv, m = cells(corners, lo, step)
        faces = inv.reshape(-1, 3)
        keep = kept(faces)
        if len(keep) and (best is None or len(keep) <= target * 1.1):
            best = (step, inv, m, faces, keep)
        if target * 0.8 <= len(keep) <= target * 1.1:
            break
        ratio = max(0.04, len(keep) / target)
        step = min(size / 4, step * ratio ** 0.5)
        if len(keep) >= n * 0.98 and ratio < 1:
            break
    step, inv, m, faces, keep = best
    return place(tri, inv, m, lo, hi, step, keep), faces, keep


def collapse(tri, target):
    """The same by edge collapses: the corners joined bit by bit first, the collapses followed to what is left of every triangle."""
    import fast_simplification
    import numpy as np
    flat = tri.astype(np.float32).reshape(-1, 3) + np.float32(0.0)   # + 0.0 folds -0.0 into 0.0
    bits = flat.view(np.uint32)
    k1 = (bits[:, 0].astype(np.uint64) << np.uint64(32)) | bits[:, 1].astype(np.uint64)
    k2 = bits[:, 2]
    order = np.lexsort((k2, k1))
    s1, s2 = k1[order], k2[order]
    fresh = np.ones(len(order), dtype=bool)
    fresh[1:] = (s1[1:] != s1[:-1]) | (s2[1:] != s2[:-1])
    inv = np.empty(len(order), dtype=np.int64)
    inv[order] = np.cumsum(fresh) - 1
    points = flat[order[fresh]]
    corners = inv.reshape(-1, 3)
    at, left, steps = fast_simplification.simplify(points, corners.astype(np.int32), target_count=target, agg=7, return_collapses=True)
    parent = np.arange(len(points))
    if len(steps):
        parent[steps[:, 1]] = steps[:, 0]
    while True:
        up = parent[parent]
        if np.array_equal(up, parent):
            break
        parent = up
    joined = parent[corners]
    keep = kept(joined)
    rank = np.zeros(len(points), dtype=np.int64)
    rank[np.unique(joined[keep])] = np.arange(len(np.unique(joined[keep])))
    faces = np.zeros_like(corners)
    faces[keep] = rank[joined[keep]]
    # the library drops a collapsed triangle by itself: what it kept and what the collapses say have to be the same triangles
    if len(left) != len(keep) or not np.array_equal(faces[keep], left):
        raise ImportError("collapses")
    return np.asarray(at, dtype=np.float64), faces, keep


def main(argv):
    if len(argv) < 4:
        answer(ok=False, reason="usage")
    import numpy as np
    t0 = time.time()
    src, dst, target = argv[1], argv[2], max(500, int(argv[3]))
    ranges = json.loads(argv[4]) if len(argv) > 4 else None
    with open(src, "rb") as fh:
        head = fh.read(84)
    n = int(np.frombuffer(head[80:84], dtype="<u4")[0]) if len(head) == 84 else 0
    tri = np.fromfile(src, dtype=REC, count=n, offset=84)["v"].astype(np.float64)
    if n == 0 or len(tri) != n or not np.isfinite(tri).all():
        answer(ok=False, reason="not_stl")
    if n <= target:
        answer(ok=False, reason="small_enough", before=n)
    corners = tri.reshape(-1, 3)
    lo, hi = corners.min(axis=0), corners.max(axis=0)
    size = float((hi - lo).max())
    if size <= 0:
        answer(ok=False, reason="flat")
    way = "edges"
    try:
        import fast_simplification  # noqa: F401
        at, faces, keep = collapse(tri, target)
    except ImportError:
        way = "cells"
        at, faces, keep = cluster(tri, target, lo, hi, size)
    if len(keep) > n * 0.8 or not len(keep):
        answer(ok=False, reason="no_gain", before=n, after=int(len(keep)))
    # the outermost corners stay on the box of the model
    for k in range(3):
        used = np.unique(faces[keep])
        at[used[at[used, k] == at[used, k].min()], k] = lo[k]
        at[used[at[used, k] == at[used, k].max()], k] = hi[k]
    out = at[faces[keep]].astype(np.float32)
    normal = np.cross(out[:, 1] - out[:, 0], out[:, 2] - out[:, 0])
    length = np.linalg.norm(normal, axis=1, keepdims=True)
    rec = np.zeros(len(out), dtype=REC)
    rec["n"] = np.divide(normal, length, out=np.zeros_like(normal), where=length > 0)
    rec["v"] = out
    with open(dst, "wb") as fh:
        fh.write(b"matplace preview".ljust(80, b" "))
        fh.write(np.uint32(len(rec)).tobytes())
        fh.write(rec.tobytes())
    moved = [[int(v) for v in np.searchsorted(keep, r)] for r in ranges] if ranges else None
    answer(ok=True, before=n, after=int(len(rec)), ranges=moved, way=way, seconds=round(time.time() - t0, 2))


if __name__ == "__main__":
    try:
        main(sys.argv)
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        answer(ok=False, reason="failed", error=str(e))
