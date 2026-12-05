#!/usr/bin/env python3
"""
A faithful model of a place in Czechia from the state survey's open measurements (ČÚZK, CC BY 4.0), for /tools/map
(type "place", docs/W.md section 10). The PHP side (App\\Domain\\Tools\\MapCuzk) has fetched everything and put it on
disk; nothing here touches the network.

  map_measured.py build <params.json> <out.stl>    {ok, bbox, volume_mm3, area_mm2, triangles, notes}

params.json:
  {"center": [lat, lon], "side_m": 250, "raster_px": 500,
   "dmp": [{"path", "x", "y", "w", "h"}],        surface heights with roofs and trees, 0.5 m a pixel, float TIFF tiles
   "dmr": [...],                                  bare ground, the same grid
   "orto": {"px": 1000, "tiles": [...]},          the aerial photograph (JPEG tiles)
   "layers": {"ruian": path, "buildings": path, "sheds": path, "roads": {"79": path, "80": .., "84": .., "83": ..},
              "streams": path, "water": path},    GeoJSON features (WGS 84) of the window, as ArcGIS answers
   "monuments": [{"id", "name", "lat", "lon", "stl", "kind": "building"|"point", "size_m", "height_m"}],
   "font": "<ttf>", "params": {"size": 180, "exaggeration": 1.5, "trees": true, "name": "", "cell": null}}

What is built (the method of the research script place2.py, kept whole):
  houses   footprint from the cadastre (and the topographic map for barns and sheds), roof from the measured heights:
           flat with steps when mostly level, a saddle roof on a plain rectangle with the ridge the way the heights say
           (the aerial photograph's brightness jump decides when the heights are unclear), a hipped rule otherwise
  ground   the bare ground enlarged by `exaggeration` (houses and trees keep their own height); roads and water are
           beds sunk 0.4 mm
  trees    one cone-dome per measured crown, woods filled on a jittered grid
  grid     for a 0.4 mm nozzle: nothing narrower than two cells; grid corners on the edge of a house, a road or water
           are moved onto the true outline (straight edges, no stairs)
  monuments a ready model laid on the real footprint (base rectangle onto footprint rectangle, the way round chosen by
           the match with the measured heights)

What is written:
  <out.stl>              ONE closed solid in one colour (ground + houses + trees, roads and water as beds), binary; its
                         triangles are sorted by what they show and notes.groups says where each run starts and ends,
                         so the page paints the very solid that is printed (ground, roads, water, houses, trees)
  <out.stl>.design.3mf   the five colour parts as closed bodies, colours the Bambu/Orca way (for a multi-colour printer)
  <out.stl>.top.png      the coloured design from above with the relief (1200 px)

Light files without moving an edge: flat or evenly sloping ground and roofs are drawn in squares of 2 to 16 cells where
every grid height stays within 0.02 mm of the square (QUAD_TOL), and never on a corner that lies on an outline; the
squares meet their neighbours corner to corner (a fan through every corner a neighbour uses), so the body stays closed.
Only the trees are thinned (Manifold.simplify, every surface within TREE_TOL).

Progress goes to <out.stl>.stage: reading, roofs, monuments, roads, trees, grid, solid, writing, done.
"""
import io
import json
import math
import os
import sys
import time
import zipfile

import numpy as np

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

EARTH = 6378137.0
PX = 0.5                 # metres a pixel of the measured heights
BASE = 3.0               # mm of plate under the lowest ground
DEPTH = 0.4              # mm: roads and water lie this much under the ground (two layers)
STRIP = 12.0             # mm: the strip with the name in front of the map
NAME_CAP, NAME_LIFT = 5.0, 0.6
MARK_CAP, MARK_DEPTH, MARK_AT = 7.0, 0.4, 16.0          # mm: a tile's mark underneath: capital height, depth, centre from the corner
QUAD_TOL = 0.02          # mm: a square of cells replaces them when every height in it is this close to the square
HIDDEN_TOL = 0.2         # mm: the same for ground that lies inside a house or a tree (never seen, never printed as a surface)
TREE_TOL = 0.05          # mm: how far a tree's surface may move when the trees are thinned
MONUMENT_TOL = 0.03
PARTS = ("ground", "roads", "water", "houses", "trees")
COLOURS = {"ground": "#8DB870", "roads": "#5F5F64", "water": "#3F7FD0", "houses": "#EDEAE0", "trees": "#2E6E37"}
ATTRIBUTION = "© ČÚZK (DMP 1G, DMR 5G, Ortofoto, RÚIAN, ZABAGED®), CC BY 4.0"


class Invalid(Exception):
    def __init__(self, code, detail=""):
        super().__init__(detail or code)
        self.code = code


def out(obj):
    print(json.dumps(obj))
    sys.exit(0)


def stage(dst, name):
    if not dst:
        return
    try:
        with open(dst + ".stage", "w", encoding="utf-8") as fh:
            fh.write(name)
    except OSError:
        pass


def merc(la, lo):
    return EARTH * math.radians(lo), EARTH * math.log(math.tan(math.pi / 4 + math.radians(la) / 2))


# ── the data on disk ──────────────────────────────────────────────────────────────────────────────────────────

def mosaic(tiles, n, colour=False):
    """The tiles of one picture put together: heights as float32 (n × n), the photograph as RGB."""
    from PIL import Image
    Image.MAX_IMAGE_PIXELS = None
    a = np.zeros((n, n, 3), np.uint8) if colour else np.full((n, n), np.nan, np.float32)
    for t in tiles:
        im = Image.open(t["path"])
        b = np.asarray(im.convert("RGB")) if colour else np.asarray(im, dtype=np.float32)
        x, y = int(t["x"]), int(t["y"])
        if b.shape[0] != int(t["h"]) or b.shape[1] != int(t["w"]):
            raise Invalid("source_unreadable", "tile %s is %s" % (os.path.basename(t["path"]), b.shape))
        a[y:y + b.shape[0], x:x + b.shape[1]] = b
    return a


def heights(tiles, n, what):
    a = mosaic(tiles, n)
    bad = ~np.isfinite(a) | (a < -1000) | (a > 9000)
    if bad.mean() > 0.3:
        raise Invalid("no_measurements", "%s: %d %% of the window has no height" % (what, round(100 * bad.mean())))
    if bad.any():
        a[bad] = np.median(a[~bad])
    return a


def features(path):
    """Features of one layer: (kind, rings or lines of (lat, lon))."""
    if not path or not os.path.exists(path):
        return []
    with open(path, encoding="utf-8") as fh:
        doc = json.load(fh)
    res = []
    sw = lambda line: [(pt[1], pt[0]) for pt in line]
    for ft in doc.get("features", []):
        gm = ft.get("geometry") or {}
        t, c = gm.get("type"), gm.get("coordinates", [])
        if t == "Polygon":
            res.append(("poly", [sw(r) for r in c]))
        elif t == "MultiPolygon":
            res += [("poly", [sw(r) for r in poly]) for poly in c]
        elif t == "LineString":
            res.append(("line", [sw(c)]))
        elif t == "MultiLineString":
            res.append(("line", [sw(l) for l in c]))
    return res


# ── small geometry ────────────────────────────────────────────────────────────────────────────────────────────

def minrect(points):
    """The smallest rectangle round the points: (area, angle, width, height, centre x, centre y) in the turned frame."""
    from scipy.spatial import ConvexHull
    h = points[ConvexHull(points).vertices].astype(float)
    best = None
    for a, b in zip(h, np.roll(h, -1, 0)):
        t = math.atan2(b[1] - a[1], b[0] - a[0])
        c_, s_ = math.cos(-t), math.sin(-t)
        r = np.column_stack((h[:, 0] * c_ - h[:, 1] * s_, h[:, 0] * s_ + h[:, 1] * c_))
        (x0, y0), (x1, y1) = r.min(0), r.max(0)
        if best is None or (x1 - x0) * (y1 - y0) < best[0]:
            best = ((x1 - x0) * (y1 - y0), t, x1 - x0, y1 - y0, (x0 + x1) / 2, (y0 + y1) / 2)
    return best


def rect4(points):
    area, t, w1, w2, mx, my = minrect(points)
    c_, s_ = math.cos(t), math.sin(t)
    cs = np.array([[mx - w1 / 2, my - w2 / 2], [mx + w1 / 2, my - w2 / 2], [mx + w1 / 2, my + w2 / 2], [mx - w1 / 2, my + w2 / 2]])
    return np.column_stack((cs[:, 0] * c_ - cs[:, 1] * s_, cs[:, 0] * s_ + cs[:, 1] * c_))


def homography(a, b):
    A = []
    for (x, y), (u, v) in zip(a, b):
        A += [[x, y, 1, 0, 0, 0, -u * x, -u * y], [0, 0, 0, x, y, 1, -v * x, -v * y]]
    return np.append(np.linalg.solve(np.array(A), np.array(b).ravel()), 1).reshape(3, 3)


def warp(Hm, xy):
    q = np.column_stack((xy, np.ones(len(xy)))) @ Hm.T
    return q[:, :2] / q[:, 2:3]


def no_pinch(cells):
    """No two cells of a set may touch by a corner only: the edge standing in that corner would belong to four walls."""
    cells = cells.copy()
    for _ in range(12):
        a, b, c, d = cells[:-1, :-1], cells[:-1, 1:], cells[1:, :-1], cells[1:, 1:]
        one = a & d & ~b & ~c
        two = b & c & ~a & ~d
        if not one.any() and not two.any():
            break
        r, c_ = np.nonzero(one)
        cells[r + 1, c_ + 1] = False
        r, c_ = np.nonzero(two)
        cells[r + 1, c_] = False
    return cells


# ── light surfaces: squares of cells where the surface allows, met corner to corner ───────────────────────────

def sheet(cells, fields, tol, fixed, lmax=4):
    """
    Triangles (corner numbers r·(m+1)+c, facing up) that cover `cells`: two a cell, and where every height field in
    `fields` is within `tol` of the square through its four corners, a square of 2, 4, 8 or 16 cells drawn as a fan
    from its middle through every corner on its rim that a neighbour uses. A square never touches the rim of the set
    and never holds a corner that was moved onto an outline (`fixed`). Returns (triangles, cells saved).
    """
    from scipy import ndimage
    m = cells.shape[0]
    W = m + 1
    inner = ndimage.binary_erosion(cells, np.ones((3, 3), bool))
    taken = np.zeros((m, m), bool)
    blocks = []
    for L in range(lmax, 0, -1):
        s = 1 << L
        nb = m // s
        if nb < 1:
            continue
        e = s * nb
        ok = inner[:e, :e].reshape(nb, s, nb, s).all(axis=(1, 3)) & ~taken[:e, :e].reshape(nb, s, nb, s).any(axis=(1, 3))
        if not ok.any():
            continue
        for i in range(s + 1):
            for j in range(s + 1):
                ok &= ~fixed[i:i + e:s, j:j + e:s]
        for Z in fields:
            z00, z01, z10, z11 = Z[0:e:s, 0:e:s], Z[0:e:s, s:s + e:s], Z[s:s + e:s, 0:e:s], Z[s:s + e:s, s:s + e:s]
            ok &= np.abs(z00 + z11 - z01 - z10) <= 2 * tol          # no twist: the fan's flat triangles follow the square
            for i in range(s + 1):
                u = i / s
                for j in range(s + 1):
                    v = j / s
                    ok &= np.abs(Z[i:i + e:s, j:j + e:s] - ((1 - u) * ((1 - v) * z00 + v * z01) + u * ((1 - v) * z10 + v * z11))) <= tol
        if not ok.any():
            continue
        br, bc = np.nonzero(ok)
        taken[:e, :e] |= np.repeat(np.repeat(ok, s, 0), s, 1)
        blocks.append((s, br * s, bc * s))
    active = np.zeros((W, W), bool)
    r, c = np.nonzero(cells & ~taken)
    for dr_, dc_ in ((0, 0), (0, 1), (1, 0), (1, 1)):
        active[r + dr_, c + dc_] = True
    for s, r0, c0 in blocks:
        for dr_, dc_ in ((0, 0), (0, s), (s, 0), (s, s)):
            active[r0 + dr_, c0 + dc_] = True
    v00, v01, v10, v11 = r * W + c, r * W + c + 1, (r + 1) * W + c, (r + 1) * W + c + 1
    F = [np.column_stack((v00, v10, v01)), np.column_stack((v01, v10, v11))]
    saved = 0
    for s, r0, c0 in blocks:
        ar = np.arange(s)
        # the rim, anticlockwise seen from above: down the left side, along the bottom, up the right side, back along the top
        pr = np.concatenate((ar, np.full(s, s), s - ar, np.zeros(s, int)))
        pc = np.concatenate((np.zeros(s, int), ar, np.full(s, s), s - ar))
        R, C = r0[:, None] + pr[None, :], c0[:, None] + pc[None, :]
        bi, pi = np.nonzero(active[R, C])
        a = (R * W + C)[bi, pi]
        nxt = np.roll(a, -1)
        starts = np.flatnonzero(np.r_[True, bi[1:] != bi[:-1]])
        nxt[np.r_[starts[1:] - 1, len(bi) - 1]] = a[starts]
        cen = ((r0 + s // 2) * W + c0 + s // 2)[bi]
        F.append(np.column_stack((cen, a, nxt)))
        saved += len(r0) * 2 * s * s - len(a)
    return np.vstack(F).astype(np.int64), saved


def compact(V, F):
    """Only the corners the triangles use, renumbered."""
    used = np.unique(F)
    idx = np.zeros(len(V), np.int64)
    idx[used] = np.arange(len(used))
    return V[used], idx[F]


# ── the build ─────────────────────────────────────────────────────────────────────────────────────────────────

def build(params, dst):
    import manifold3d as MF
    from PIL import Image, ImageDraw
    from scipy import ndimage

    t0 = time.time()
    clock = {}

    def lap(name, since):
        clock[name] = round(time.time() - since, 2)
        return time.time()

    p = params.get("params") or {}
    lat, lon = (float(v) for v in params["center"])
    WIN = float(params["side_m"])
    PLATE = float(p.get("size") or 180.0)
    EX = float(p.get("exaggeration") or 1.0)
    name = str(p.get("name") or "").strip()[:40]
    font = params.get("font") or ""
    # one tile of a composition (docs/W.md section 11): the window comes with a rim of `halo_px` measured points on
    # every side, the model is built over all of it on a grid that is the same for every tile of the composition
    # (whole cells a tile, the points taken by their place in the whole area) and then cut to the tile itself, so
    # two neighbours are the same surface along their common edge
    tile = params.get("tile") or None
    strip = STRIP if (name and font and os.path.exists(font) and not tile) else 0.0
    n = int(params.get("raster_px") or round(WIN / PX))
    halo = int(tile["halo_px"]) if tile else 0
    SIDE = (PLATE - strip) * n / (n - 2 * halo)          # the map itself, a square (a tile: with its rim)
    scale = SIDE / WIN                                   # mm a metre
    S = 2 if PX * scale > 0.25 else 1                    # the pictures are worked on twice as fine where the plate shows it
    M = PX / S
    N = n * S
    NN = N if tile else N - 1                            # a tile counts its points by their edges, so tiles agree
    q = 0.25 / M                                         # the method's pixel sizes were found at 0.25 m a pixel

    def qp(v, least=1):
        return max(least, int(round(v * q)))

    k = 1 / math.cos(math.radians(lat))
    cx, cy = merc(lat, lon)
    if params.get("box"):                                # the window as it was asked of the survey, exactly
        bx0, by0, bx1, by1 = (float(v) for v in params["box"])
        cx, cy, k = (bx0 + bx1) / 2, (by0 + by1) / 2, (bx1 - bx0) / WIN

    def px(a_, b_):
        x, y = merc(a_, b_)
        u, v = ((x - cx) / k + WIN / 2) / M, ((cy - y) / k + WIN / 2) / M
        if tile:
            # a tile: every outline's corner on a whole point of the fine raster, the same point in the neighbouring tile
            # (the drawing cuts the fractions off, and it cuts them the other way left of the window than inside it)
            return (math.floor(u + 0.5), math.floor(v + 0.5))
        return (u, v)

    stage(dst, "reading")
    t = time.time()
    dmp, dmr = heights(params["dmp"], n, "dmp"), heights(params["dmr"], n, "dmr5g")
    zk = {"grid_mode": True, "mode": "nearest"} if tile else {}     # a tile: finer points that do not depend on the window
    surf = ndimage.zoom(dmp, S, order=1, **zk) if S > 1 else dmp
    ground = ndimage.gaussian_filter(ndimage.zoom(dmr, S, order=3, **zk) if S > 1 else dmr, 6 * q)
    opx = int(params["orto"]["px"])
    orto = mosaic(params["orto"]["tiles"], opx, colour=True)
    above = surf - ground
    layers = params.get("layers") or {}
    t = lap("read", t)

    # ---- buildings: the cadastre, then what only the topographic map holds (barns, sheds)
    stage(dst, "roofs")
    # a tile: the outlines are drawn on a wider sheet (150 m more on every side), so that what is decided about a house
    # that reaches out of the window is decided on the whole house, the same in the neighbouring tile
    P = int(round(150 / M)) if tile else 0
    img = Image.new("I", (N + 2 * P, N + 2 * P), 0)
    dr = ImageDraw.Draw(img)
    nb = 0
    for kind, rings in features(layers.get("ruian")):
        if kind != "poly":
            continue
        nb += 1
        for r, ring in enumerate(rings):
            pts = [(x_ + P, y_ + P) for x_, y_ in (px(a_, b_) for a_, b_ in ring)]
            if len(pts) >= 3:
                dr.polygon(pts, fill=nb if r == 0 else 0)
    lab = np.array(img)
    for layer in ("buildings", "sheds"):
        for kind, rings in features(layers.get(layer)):
            if kind != "poly" or not rings:
                continue
            pts = np.array([px(a_, b_) for a_, b_ in rings[0]]) + P
            if len(pts) < 3:
                continue
            c0, r0 = np.floor(pts.min(0)).astype(int) - 1
            c1, r1 = np.ceil(pts.max(0)).astype(int) + 2
            c0, r0, c1, r1 = max(c0, 0), max(r0, 0), min(c1, N + 2 * P), min(r1, N + 2 * P)
            if c1 - c0 < 2 or r1 - r0 < 2:
                continue
            one = Image.new("L", (c1 - c0, r1 - r0), 0)
            ImageDraw.Draw(one).polygon([(x - c0, y - r0) for x, y in pts], fill=1)
            one = np.array(one, bool)
            here = lab[r0:r1, c0:c1]
            if one.sum() >= 16 * q * q and (one & (here == 0)).sum() > 0.8 * one.sum():
                nb += 1
                here[one] = nb
    if P:
        lab = np.ascontiguousarray(lab[P:P + N, P:P + N])
    if tile and os.environ.get("MAP_TILE_UNCUT"):
        np.save(dst + ".lab.npy", lab.astype(np.int32))
    grey = ndimage.gaussian_filter(np.asarray(Image.fromarray(orto).convert("L").resize((N, N), Image.BILINEAR), dtype=np.float32), 1.5 * q)
    roof = np.full(surf.shape, np.nan, np.float32)
    gbm = np.zeros(surf.shape, np.float32)
    count = {"flat": 0, "saddle": 0, "hipped": 0, "nothing": 0}
    sm = ndimage.gaussian_filter(surf, 3 * q)
    gy_, gx_ = np.gradient(sm, M)
    slope_m = np.hypot(gx_, gy_)
    steps = np.round(ndimage.median_filter(surf, qp(13, 3) | 1))
    dist = ndimage.distance_transform_cdt(lab > 0, metric="chessboard").astype(np.float32) * M
    least = max(3, int(12 * q * q))
    seam_roof = None
    for i, sl in enumerate(ndimage.find_objects(lab)):
        if sl is None:
            continue
        b = lab[sl] == i + 1
        if b.sum() < least:
            continue
        if tile and any(a_.start < L_ < a_.stop for a_ in sl for L_ in (halo * S, N - halo * S)):
            # a house that stands across a cut between two tiles: each tile sees another piece of it, so no roof is
            # fitted to it; it is built as it was measured, point by point, and both tiles build the same
            if seam_roof is None:
                seam_roof = ndimage.median_filter(surf, qp(5, 3) | 1)
            up = b & (surf[sl] - ground[sl] > 2.0)
            roof[sl][up] = np.maximum(seam_roof[sl][up], ground[sl][up] + 2.2)
            gbm[sl][up] = ground[sl][up]
            count["as_measured"] = count.get("as_measured", 0) + 1
            continue
        h = surf[sl][b]
        g = float(np.median(ground[sl][b]))
        real = h[h - g > 2.0]
        gbm[sl][b] = g
        if len(real) < max(8 * q * q, 0.2 * b.sum()):
            count["nothing"] += 1
            continue
        o = roof[sl]
        if (slope_m[sl][b][h - g > 2.0] < 0.25).mean() > 0.55:
            o[b] = np.maximum(steps[sl][b], g + 2.2)
            count["flat"] += 1
            continue
        eave, ridge = float(np.percentile(real, 15)), float(np.percentile(real, 97))
        rise = max(ridge - eave, 0)
        eave = max(eave, g + 2.2)
        rr, cc_ = np.nonzero(b)
        pts = np.column_stack((cc_ * M, rr * M))
        try:
            area, ang, w1, w2, mx, my = minrect(pts)
        except Exception:  # noqa: BLE001 - a sliver the hull cannot be made of: the hipped rule
            area = float("inf")
        if b.sum() * M * M > 0.78 * area and rise >= 0.8:
            # a plain rectangle: a saddle roof. Both ways of the ridge are drawn and the one closer to the measured heights
            # wins (the longer side when they are as good as each other); where the heights do not tell them apart clearly
            # (under 0.25 m), the aerial photograph decides: the two sides of a roof lie differently to the sun, so across
            # the true ridge the brightness jumps
            c_, s_ = math.cos(-ang), math.sin(-ang)
            u = pts[:, 0] * c_ - pts[:, 1] * s_ - mx
            v = pts[:, 0] * s_ + pts[:, 1] * c_ - my
            hm_, gm_ = sm[sl][b], grey[sl][b]
            cand = []
            for across, half, longer in ((v, w2 / 2, w1 >= w2), (u, w1 / 2, w1 < w2)):
                mod = eave + rise * np.clip(1 - np.abs(across) / max(half, M), 0, 1)
                inner = np.abs(across) > 0.15 * half
                pos, neg = (across > 0) & inner, (across < 0) & inner
                jump = abs(float(gm_[pos].mean()) - float(gm_[neg].mean())) if pos.any() and neg.any() else 0.0
                cand.append((float(np.sqrt(np.mean((mod - hm_) ** 2))) - (0.08 if longer else 0.0), mod, longer, jump))
            cand.sort(key=lambda c: c[0])
            pick = cand[0]
            photo = max(cand, key=lambda c: c[3])
            clear = abs(cand[0][3] - cand[1][3]) > 12
            if clear and photo is not cand[0] and cand[1][0] - cand[0][0] < 0.25:
                pick = photo
                count["by_photo"] = count.get("by_photo", 0) + 1
            o[b] = pick[1]
            count["saddle"] += 1
        else:
            dd = dist[sl][b]
            slope = 0 if rise < 0.8 else float(np.clip(rise / max(float(np.percentile(dd, 98)), M), 0.25, 1.4))
            o[b] = eave + np.minimum(slope * dd, rise)
            count["hipped"] += 1
    t = lap("roofs", t)

    # ---- monuments: a model of its own laid on the real footprint; its house is not built
    stage(dst, "monuments")
    g0 = float(ground.min())
    if tile and tile.get("zero_m") is not None:           # the composition's common zero: every tile stands on it
        g0 = min(g0, float(tile["zero_m"]))
    mm = lambda a: (a - g0) * scale * EX + BASE
    to_x = SIDE / NN / M                            # metres across the picture → mm on the plate
    monuments, placed = [], []
    for mo in params.get("monuments") or []:
        try:
            got = lay_monument(MF, mo, px, N, M, q, lab, above, ground, to_x, SIDE, scale, mm)
        except Exception as e:  # noqa: BLE001 - a model that cannot be laid: the measured roof stays
            got = (None, {"id": mo.get("id"), "name": mo.get("name"), "skipped": str(e)[:80]})
        solid, said = got
        if isinstance(mo.get("credit"), dict):
            said["credit"] = mo["credit"]                 # whose photograph the model was made after: shown with the map
        placed.append(said)
        if solid is None:
            continue
        monuments.append(solid)
        if said.get("label"):
            mk = lab == said.pop("label")
            roof[mk] = np.nan
            lab[mk] = 0
    B = np.isfinite(roof)
    own_houses = 0
    if tile:
        # the tile's own houses: those whose middle lies in it (a house across a cut is counted once, in one of the two)
        for i, sl in enumerate(ndimage.find_objects(lab)):
            if sl is not None and all(halo * S <= (a_.start + a_.stop) / 2 < N - halo * S for a_ in sl) and B[sl][lab[sl] == i + 1].any():
                own_houses += 1
    t = lap("monuments", t)

    # ---- roads, paths, water from the topographic map
    stage(dst, "roads")

    def lines(path, width_m):
        w = max(width_m, 0.75 / scale)
        im = Image.new("L", (N, N), 0)
        d2 = ImageDraw.Draw(im)
        c = 0
        for kind, ls in features(path):
            if kind != "line":
                continue
            for l in ls:
                pts = [px(a_, b_) for a_, b_ in l]
                if len(pts) >= 2:
                    d2.line(pts, fill=255, width=max(1, int(round(w / M))))
                    c += 1
                    for pt in pts:
                        box = (pt[0] - w / M / 2, pt[1] - w / M / 2, pt[0] + w / M / 2, pt[1] + w / M / 2)
                        d2.ellipse(tuple(math.floor(v + 0.5) for v in box) if tile else box, fill=255)
        return np.array(im) > 0, c

    roads = np.zeros((N, N), bool)
    info = {}
    for layer, wdt, nm in (("79", 7.0, "roads"), ("80", 5.0, "roads_other"), ("84", 5.5, "streets"), ("83", 3.0, "tracks")):
        mk, c = lines((layers.get("roads") or {}).get(layer), wdt)
        roads |= mk
        info[nm] = c
    im = Image.new("L", (N, N), 0)
    d2 = ImageDraw.Draw(im)
    wc = 0
    for kind, rings in features(layers.get("water")):
        if kind != "poly":
            continue
        for r, ring in enumerate(rings):
            pts = [px(a_, b_) for a_, b_ in ring]
            if len(pts) >= 3:
                d2.polygon(pts, fill=255 if r == 0 else 0)
                wc += 1
    water = np.array(im) > 0
    mk, c = lines(layers.get("streams"), 2.0)
    water |= mk
    info["water_areas"], info["streams"] = wc, c
    roads &= ~B
    water &= ~B & ~roads
    t = lap("roads", t)

    # ---- trees: every measured crown as its own little tree
    stage(dst, "trees")
    trees = np.zeros((N, N), np.float32)
    ntrees = 0
    own_trees = 0
    if p.get("trees", True):
        can = np.where(ndimage.binary_dilation(B, iterations=qp(5)) | roads | water, 0, above)
        can = np.where(can > 3.0, can, 0)
        can = ndimage.gaussian_filter(can, 3 * q)
        peak = (can == ndimage.maximum_filter(can, size=max(3, int(4.0 / M)))) & (can > 3.0)
        # a wood has no single crowns in the data: there the trees stand every 3.5 m (shifted a little, each as high as measured)
        rng = np.random.default_rng(7)
        stp = max(2, int(3.5 / M))
        if tile:
            # the trees of a wood stand where the whole area puts them, not where this window does: the same tree in both
            # tiles it reaches into
            oc, orow = (int(v) * S for v in tile.get("origin_px", (0, 0)))
            fr, fc = (stp // 2 - orow) % stp, (stp // 2 - oc) % stp
            gr_, gc_ = np.mgrid[fr:N:stp, fc:N:stp]
            ar, ac = (gr_ + orow).astype(np.int64), (gc_ + oc).astype(np.int64)
            span = 2 * (stp // 3) + 1
            gr_ = np.clip(gr_ + ((ar * 73856093) ^ (ac * 19349663)) % span - stp // 3, 0, N - 1).ravel()
            gc_ = np.clip(gc_ + ((ar * 83492791) ^ (ac * 2971215073)) % span - stp // 3, 0, N - 1).ravel()
        else:
            gr_, gc_ = np.mgrid[stp // 2:N:stp, stp // 2:N:stp]
            gr_ = np.clip(gr_ + rng.integers(-(stp // 3), stp // 3 + 1, gr_.shape), 0, N - 1).ravel()
            gc_ = np.clip(gc_ + rng.integers(-(stp // 3), stp // 3 + 1, gc_.shape), 0, N - 1).ravel()
        near = ndimage.binary_dilation(peak, iterations=max(1, int(2.5 / M)))
        okg = (can[gr_, gc_] > 3.0) & ~near[gr_, gc_]
        tr, tc = np.nonzero(peak)
        tr, tc = np.concatenate((tr, gr_[okg])), np.concatenate((tc, gc_[okg]))
        K = int(round(6.0 / M))
        yy, xx = np.mgrid[-K:K + 1, -K:K + 1]
        dd0 = np.hypot(yy, xx) * M
        for r_, c_ in zip(tr, tc):
            h = float(can[r_, c_])
            rad = float(np.clip(0.22 * h + 1.2, 1.6, 5.0))
            st = h * np.clip(1 - dd0 / rad, 0, 1) ** 0.75
            r0, r1, c0, c1 = max(r_ - K, 0), min(r_ + K + 1, N), max(c_ - K, 0), min(c_ + K + 1, N)
            trees[r0:r1, c0:c1] = np.maximum(trees[r0:r1, c0:c1], st[r0 - r_ + K:r1 - r_ + K, c0 - c_ + K:c1 - c_ + K])
        trees[B | roads | water] = 0
        ntrees = int(len(tr))
        if tile:
            # the tile's own trees (the rim's belong to the neighbours)
            own_trees = int(((tr >= halo * S) & (tr < N - halo * S) & (tc >= halo * S) & (tc < N - halo * S)).sum())
    t = lap("trees", t)

    # ---- the print grid: heights on corners, colours on cells
    stage(dst, "grid")
    CELL = float(p.get("cell") or cell_for(SIDE))
    m = int(SIDE / CELL)
    hc = 0
    if tile:
        hc = int(tile["halo_cells"])
        m = int(tile["cells"]) + 2 * hc
        CELL = SIDE / m
    vi = np.clip((np.arange(m + 1) * NN / m).round().astype(int), 0, N - 1)
    ci = np.clip(((np.arange(m) + 0.5) * N / m).astype(int), 0, N - 1)
    idx = ndimage.distance_transform_edt(~B, return_distances=False, return_indices=True) if B.any() else None
    roof_all = roof[idx[0], idx[1]] if idx is not None else np.zeros_like(roof)
    gb_all = gbm[idx[0], idx[1]] if idx is not None else gbm
    Zg = mm(ground[np.ix_(vi, vi)]).astype(np.float64)
    Zr = mm(gb_all[np.ix_(vi, vi)]).astype(np.float64) + ((roof_all - gb_all) * scale)[np.ix_(vi, vi)]
    Zt = Zg + ndimage.maximum_filter(trees, size=qp(3, 2))[np.ix_(vi, vi)] * scale
    cB = B[np.ix_(ci, ci)]
    cR = roads[np.ix_(ci, ci)] & ~cB
    cW = water[np.ix_(ci, ci)] & ~cB & ~cR
    cT = (trees[np.ix_(ci, ci)] * scale > 0.35) & ~cB & ~cR & ~cW
    two = np.ones((2, 2), bool)                          # nothing narrower than two cells
    cB = no_pinch(ndimage.binary_opening(cB, two))
    cR = no_pinch(ndimage.binary_closing(cR, two) & ~cB)
    cW = no_pinch(cW & ~cB & ~cR)
    # trees keep one cell away from houses, roads and water: a tree's wall never stands in a house's wall or on a bank
    # (two walls in one place leave edges with four faces once the file's corners are welded: the farm reads it as open)
    cT = ndimage.binary_opening(cT, two) & ~ndimage.binary_dilation(cB | cR | cW, np.ones((3, 3), bool))
    cT = no_pinch(ndimage.binary_opening(cT, two))

    # straight edges: a corner of the grid on the edge of a house, a road or water moves onto the true outline (read
    # between the picture's points), so the edge is a line and not stairs of cells
    W_ = m + 1
    pos = np.arange(W_) * NN / m
    rr, cc = np.meshgrid(pos, pos, indexing="ij")
    dr_ = np.zeros((W_, W_))
    dc_ = np.zeros((W_, W_))
    moved = np.zeros((W_, W_), bool)
    for cells, mask in ((cB, B), (cR, roads), (cW, water)):
        pd = np.pad(cells, 1)
        k4 = pd[:-1, :-1].astype(int) + pd[:-1, 1:] + pd[1:, :-1] + pd[1:, 1:]
        edge = (k4 > 0) & (k4 < 4) & ~moved
        if not edge.any():
            continue
        f = ndimage.gaussian_filter(mask.astype(np.float32), max(1.0, 1.2 * q))
        gy, gx = np.gradient(f)
        fv = ndimage.map_coordinates(f, [rr[edge], cc[edge]], order=1)
        gyv = ndimage.map_coordinates(gy, [rr[edge], cc[edge]], order=1)
        gxv = ndimage.map_coordinates(gx, [rr[edge], cc[edge]], order=1)
        g2 = np.maximum(gyv ** 2 + gxv ** 2, 1e-4)
        sy, sx = (0.5 - fv) * gyv / g2, (0.5 - fv) * gxv / g2
        lim = 0.42 * N / m
        kk = np.minimum(1.0, lim / np.maximum(np.hypot(sy, sx), 1e-9))
        dr_[edge], dc_[edge] = sy * kk, sx * kk
        moved |= edge
    dr_[0, :] = dr_[-1, :] = 0
    dc_[:, 0] = dc_[:, -1] = 0                           # the plate's rim stays a square
    GX = ((cc + dc_) * (SIDE / NN)).ravel()
    GY = (SIDE - (rr + dr_) * (SIDE / NN)).ravel()
    t = lap("grid", t)

    # ---- the bodies
    stage(dst, "solid")
    sunk = cR | cW
    pd = np.pad(sunk, 1, constant_values=True)
    bed = pd[:-1, :-1] & pd[:-1, 1:] & pd[1:, :-1] & pd[1:, 1:]          # corners that touch only sunk cells: sharp banks
    Zs = np.where(bed, Zg - DEPTH, Zg)
    Ztop_house = np.maximum(Zr, Zg + 0.6)
    Ztop_tree = np.maximum(Zt, Zg + 0.3)
    saved = {}
    LMAX = 4 if p.get("squares", True) else 0             # squares off: the grid cell by cell (for measuring what the squares cost)

    def body(cells, ztop, zbot, tol=QUAD_TOL, what=None):
        """A closed body over the cells: top and bottom on the corner heights, walls where the cells end. (V, F) or None."""
        if not cells.any():
            return None
        F, sv = sheet(cells, (ztop, zbot), tol, moved, lmax=LMAX)
        if what:
            saved[what] = int(sv) * 2
        off = W_ * W_
        r, c = np.nonzero(cells)
        v00, v01, v10, v11 = r * W_ + c, r * W_ + c + 1, (r + 1) * W_ + c, (r + 1) * W_ + c + 1
        Fs = [F, F[:, ::-1] + off]
        pad = np.pad(cells, 1)
        for d_r, d_c, a, b in ((-1, 0, v00, v01), (1, 0, v11, v10), (0, -1, v10, v00), (0, 1, v01, v11)):
            e = ~pad[r + 1 + d_r, c + 1 + d_c]
            a_, b_ = a[e], b[e]
            Fs += [np.column_stack((a_, b_, off + a_)), np.column_stack((b_, off + b_, off + a_))]
        V = np.vstack((np.column_stack((GX, GY, ztop.ravel())), np.column_stack((GX, GY, zbot.ravel()))))
        return compact(V, np.vstack(Fs))

    # the ground: one surface over the whole plate (beds cut in), drawn class by class so each run of triangles is one colour
    hidden = ndimage.binary_erosion(cB | cT, np.ones((3, 3), bool))       # ground no one sees: inside a house or under a tree
    runs, at = [], 0
    Ft = []
    for what, cells, tol in (("ground", ~(sunk | hidden), QUAD_TOL), ("hidden", hidden, HIDDEN_TOL), ("roads", cR, QUAD_TOL), ("water", cW, QUAD_TOL)):
        F, sv = sheet(cells, (Zs,), tol, moved, lmax=LMAX)
        saved[what] = int(sv)
        Ft.append(F)
        runs.append((what, at, at + len(F)))
        at += len(F)
    ring = np.concatenate((np.arange(W_), np.arange(1, W_) * W_ + W_ - 1, (W_ - 1) * W_ + np.arange(W_ - 2, -1, -1), np.arange(W_ - 2, 0, -1) * W_))
    L = len(ring)
    j = np.arange(L)
    jn = (j + 1) % L
    o2 = W_ * W_
    Vt = np.vstack((np.column_stack((GX, GY, Zs.ravel())), np.column_stack((GX[ring], GY[ring], np.zeros(L))), [[SIDE / 2, SIDE / 2, 0.0]]))
    rim = np.vstack((np.column_stack((ring[j], ring[jn], o2 + j)), np.column_stack((ring[jn], o2 + jn, o2 + j)), np.column_stack((o2 + j, o2 + jn, np.full(L, o2 + L)))))
    Ft.append(rim)
    runs.append(("rim", at, at + len(rim)))
    Vt, Ftall = compact(Vt, np.vstack(Ft))

    first = MF.Manifold.reserve_ids(8)
    ID = {"ground": first, "hidden": first, "rim": first, "roads": first + 1, "water": first + 2, "houses": first + 3, "trees": first + 4}
    CLASS = {first: 0, first + 1: 1, first + 2: 2, first + 3: 3, first + 4: 4}

    def manifold(V, F, ids=None, what=""):
        """A body of the solid. `ids`: [(original id, first triangle, one past the last)] in the order of F."""
        kw = {}
        if ids:
            kw = {"run_index": np.array([a * 3 for _, a, _ in ids] + [len(F) * 3], np.uint32), "run_original_id": np.array([i for i, _, _ in ids], np.uint32)}
        mf = MF.Manifold(MF.Mesh(vert_properties=np.ascontiguousarray(V, np.float32), tri_verts=np.ascontiguousarray(F, np.uint32), **kw))
        if mf.status() != MF.Error.NoError or mf.is_empty():
            raise Invalid("not_closed", "%s: %s" % (what, mf.status()))
        return mf

    terrain = manifold(Vt, Ftall, [(ID[w], a, b) for w, a, b in runs], "ground")
    bodies = [terrain]
    part = {"ground": (Vt, Ftall)}
    hb = body(cB, Ztop_house, Zg - 0.3, what="houses")
    houses = None
    if hb is not None:
        houses = manifold(hb[0], hb[1], [(ID["houses"], 0, len(hb[1]))], "houses")
        bodies.append(houses)
    bodies += monuments
    tb = body(cT, Ztop_tree, Zg - 0.3, tol=QUAD_TOL)
    tree_m = None
    if tb is not None:
        tree_m = manifold(tb[0], tb[1], [(ID["trees"], 0, len(tb[1]))], "trees")
        before = tree_m.num_tri()
        thin = tree_m.simplify(float(p.get("tree_tol", TREE_TOL))) if float(p.get("tree_tol", TREE_TOL)) > 0 else tree_m
        if thin.status() == MF.Error.NoError and 0 < thin.num_tri() < before:
            tree_m = thin
        saved["trees"] = before - tree_m.num_tri()
        bodies.append(tree_m)
    title = None
    if strip:
        title = name_strip(MF, name, font, SIDE, strip)
        if title is not None:
            bodies.append(title)
    t = lap("bodies", t)

    solid = MF.Manifold.batch_boolean(bodies, MF.OpType.Add)
    if solid.status() != MF.Error.NoError or solid.is_empty() or solid.volume() <= 0:
        raise Invalid("empty_result")
    # hair-thin hollows where two walls stand against each other (a thinned tree at a house) are filled: one shell
    pieces = solid.decompose()
    if len(pieces) > 1:
        keep = [c for c in pieces if c.volume() > 1e-2]
        if keep and len(keep) < len(pieces):
            solid = keep[0] if len(keep) == 1 else MF.Manifold.compose(keep)
            pieces = keep
    box = None
    if tile:
        # the tile itself: the rim is cut away along the lines of the grid, houses, roads and trees with it; underneath
        # its place in the composition ("B3") is sunk two layers deep, mirrored, so it reads when the tile is turned over
        lo, hi = hc * CELL, (m - hc) * CELL
        box = MF.Manifold.cube([hi - lo, hi - lo, 4000.0]).translate([lo, lo, -1.0])
        if os.environ.get("MAP_TILE_UNCUT"):              # for measuring how two neighbours agree: the tile with its rim
            um = solid.to_mesh()
            write_stl(dst + ".uncut.stl", np.asarray(um.vert_properties, np.float64)[:, :3], np.asarray(um.tri_verts, np.int64))
        solid = solid ^ box
        mark = tile_mark(MF, str(tile.get("label") or ""), font, hi - lo)
        if mark is not None:
            solid = solid - mark.translate([lo, lo, 0])
        if solid.status() != MF.Error.NoError or solid.is_empty():
            raise Invalid("empty_result")
        pieces = [c for c in solid.decompose() if c.volume() > 1e-2]
        solid = pieces[0] if len(pieces) == 1 else MF.Manifold.compose(pieces)
    shells = len(pieces)
    x0, y0, z0, x1, y1, z1 = solid.bounding_box()
    z0 = 0.0 if tile else z0                               # a tile keeps the composition's zero under it
    solid = solid.translate([-x0, -y0, -z0])
    t = lap("union", t)

    # ---- the one-colour solid, its triangles sorted by what they show
    stage(dst, "writing")
    mesh = solid.to_mesh()
    V = np.asarray(mesh.vert_properties, np.float64)[:, :3]
    F = np.asarray(mesh.tri_verts, np.int64)
    ri, ro = np.asarray(mesh.run_index, np.int64) // 3, np.asarray(mesh.run_original_id, np.int64)
    monument_ids = {mf_.original_id() for mf_ in monuments}
    cls = np.zeros(len(F), np.int8)
    for a, b, oid in zip(ri[:-1], ri[1:], ro):
        cls[a:b] = CLASS.get(int(oid), 3 if int(oid) in monument_ids else 0)
    # the file keeps single precision: corners that fall together there are joined here, and the slivers between
    # them go (a reader that welds the file would otherwise find edges with four faces)
    V32 = V.astype(np.float32)
    for _ in range(4):
        W, back = np.unique(V32, axis=0, return_inverse=True)
        Fw = back.reshape(-1)[F]
        whole = (Fw[:, 0] != Fw[:, 1]) & (Fw[:, 1] != Fw[:, 2]) & (Fw[:, 0] != Fw[:, 2])
        e = np.sort(np.vstack((Fw[whole][:, [0, 1]], Fw[whole][:, [1, 2]], Fw[whole][:, [2, 0]])), axis=1)
        uq, cnt = np.unique(e[:, 0] * len(W) + e[:, 1], return_counts=True)
        pinched = np.unique(np.concatenate((uq[cnt != 2] // len(W), uq[cnt != 2] % len(W))))
        if not len(pinched):
            break
        # two sheets that only meet in single precision (a monument's thin wall): their corners stay apart by a hair
        for w in pinched:
            for k, i in enumerate(np.flatnonzero(back.reshape(-1) == w)[1:], 1):
                for _n in range(k):
                    V32[i, 0] = np.nextafter(V32[i, 0], np.float32(np.inf))
    V, F, cls = W.astype(np.float64), Fw[whole], cls[whole]
    order = np.argsort(cls, kind="stable")
    F, cls = F[order], cls[order]
    groups, at = [], 0
    for i, what in enumerate(PARTS):
        c = int((cls == i).sum())
        if c:
            groups.append({"part": what, "from": at, "to": at + c, "hex": COLOURS[what].lower()})
            at += c
    write_stl(dst, V, F)
    closed = closed_report(F)

    # ---- the colour parts for a printer with several filaments: closed bodies in the same place
    def placed_part(body_):
        """A colour part where the solid is: a tile's part cut to the tile; None when nothing of it is left."""
        if not isinstance(body_, MF.Manifold):
            if box is None:
                return (body_[0] - [x0, y0, z0], body_[1])
            body_ = manifold(body_[0], body_[1], None, "part")
        if box is not None:
            body_ = body_ ^ box
            if body_.is_empty():
                return None
        return body_.translate([-x0, -y0, -z0])

    named = [("ground", placed_part(terrain))]
    for what, cells, ztop, zbot in (("roads", cR, Zg, Zg - DEPTH - 0.2), ("water", cW, Zg - 0.15, Zg - DEPTH - 0.2)):
        bd = body(cells, ztop, zbot)
        if bd is not None:
            named.append((what, placed_part(bd)))
    if houses is not None or monuments:
        hs = [h_ for h_ in [houses] + monuments if h_ is not None]
        named.append(("houses", placed_part(hs[0] if len(hs) == 1 else MF.Manifold.compose(hs))))
    if tree_m is not None:
        named.append(("trees", placed_part(tree_m)))
    named = [(w_, b_) for w_, b_ in named if b_ is not None]
    design = dst + ".design.3mf"
    design_tris = write_3mf(design, named, name or "map")

    # ---- the picture from above: the colours with the relief
    Zc = np.where(cB, ndimage.zoom(Ztop_house, m / (m + 1), order=1), np.where(cT, ndimage.zoom(Ztop_tree, m / (m + 1), order=1), ndimage.zoom(Zg, m / (m + 1), order=1) - np.where(sunk, DEPTH, 0)))
    mono_cells = np.zeros((m, m), bool)
    for mono in monuments:                                # a monument in the picture: its highest point over every cell
        mv = np.asarray(mono.to_mesh().vert_properties)[:, :3]
        mc, mr = np.clip((mv[:, 0] / SIDE * m).astype(int), 0, m - 1), np.clip(((SIDE - mv[:, 1]) / SIDE * m).astype(int), 0, m - 1)
        top = np.zeros((m, m))
        np.maximum.at(top, (mr, mc), mv[:, 2])
        top = ndimage.grey_closing(top, size=5)             # a thinned model has few corners: the cells between them are filled
        whole_m = ndimage.binary_fill_holes(ndimage.binary_closing(top > 0, iterations=2))
        top = np.where(whole_m & (top <= 0), ndimage.maximum_filter(top, size=7), top)
        Zc = np.where(whole_m & (top > 0), np.maximum(Zc, top), Zc)
        mono_cells |= whole_m
    gy, gx = np.gradient(Zc)
    sh = np.clip(0.78 + (-gx + gy) * 1.6 * (CELL / 0.3) ** -1, 0.35, 1.15)
    col = np.zeros((m, m, 3))
    col[:] = (150, 190, 110)
    col[cR] = (95, 95, 100)
    col[cW] = (70, 130, 210)
    col[cB] = (235, 232, 225)
    col[cT] = (40, 110, 55)
    col[mono_cells] = (235, 232, 225)
    pic = np.clip(col * sh[:, :, None], 0, 255).astype("uint8")
    if tile:
        pic = pic[hc:m - hc, hc:m - hc]
    Image.fromarray(pic).resize((1200, 1200) if not tile else (600, 600), Image.LANCZOS).save(dst + ".top.png")
    t = lap("write", t)
    stage(dst, "done")

    full = 2 * m * m + 4 * (int(cB.sum()) + int(cT.sum()))             # what the same grid costs cell by cell (walls aside)
    warnings = []
    if not closed["closed"] or shells != 1:
        warnings.append("open_mesh")
    if count["flat"] + count["saddle"] + count["hipped"] == 0:
        warnings.append("no_buildings")
    step = 10 ** max(0, int(math.floor(math.log10(1000 / scale))) - 1)
    notes = {
        "type": "place", "method": "measured", "scale": "1 : %s" % format(int(round(1000 / scale / step) * step), ",").replace(",", " "),
        "buildings": count["flat"] + count["saddle"] + count["hipped"] + count.get("as_measured", 0), "roofs": count, "trees": ntrees, "lines": info,
        "relief_m": round(float(ground.max() - ground.min()), 1), "exaggeration": EX, "cell_mm": round(CELL, 3), "grid": m, "raster_m": M,
        "monuments": placed, "groups": groups, "parts": [g["part"] for g in groups], "colors": {k_: v.lower() for k_, v in COLOURS.items()},
        "light": {"cell_by_cell": int(full), "saved": saved}, "design": {"triangles": int(design_tris), "bytes": os.path.getsize(design)},
        "mesh": dict(closed, shells=shells), "name": name if title is not None else "", "attribution": ATTRIBUTION,
        "regions": [], "color_changes": [], "warnings": warnings, "clock": clock, "seconds": round(time.time() - t0, 2),
    }
    if tile:
        notes["tile"] = {"label": str(tile.get("label") or ""), "cells": int(tile["cells"]), "halo_px": halo, "zero_m": round(g0, 3), "buildings": own_houses, "trees": own_trees, "side_mm": round((m - 2 * hc) * CELL, 3)}
    return {"ok": True, "bbox": {"x": round(x1 - x0, 2), "y": round(y1 - y0, 2), "z": round(z1 - z0, 2)}, "volume_mm3": round(solid.volume(), 1),
            "area_mm2": round(solid.surface_area(), 1), "triangles": int(len(F)), "notes": notes}


def cell_for(side_mm):
    """
    The grid's cell for a plate: 0.3 mm (the reference, a 0.4 mm nozzle draws nothing finer) up to 200 mm, growing with
    the plate above it so the grid never has more than about 670 cells a side: the file of a 350 mm plate stays as
    light as that of a 180 mm one. Edges stay on the true outlines whatever the cell.
    """
    return max(0.3, round(side_mm / 670.0, 3))


def lay_monument(MF, mo, px, N, M, q, lab, above, ground, to_x, SIDE, scale, mm):
    """
    A ready model (STL, standing on z = 0) laid on the place: (Manifold in plate millimetres or None, what to say).
    A building: the model's base rectangle onto the footprint's rectangle, the way round (and the mirror image, in
    case the model came mirrored) that agrees best with the measured heights. A column: a square of size_m on its point.
    """
    import trimesh
    from scipy import ndimage
    said = {"id": mo.get("id"), "name": mo.get("name")}
    pc, pr = px(float(mo["lat"]), float(mo["lon"]))
    if not (5 < pc < N - 5 and 5 < pr < N - 5):
        return None, dict(said, skipped="outside")
    g = trimesh.load(mo["stl"], force="mesh")
    g.apply_translation([0, 0, -g.bounds[0, 2]])
    V0, F0 = np.asarray(g.vertices, float), np.asarray(g.faces, np.int64)
    # points all over the model: a generated one has hundreds of thousands of corners, a plain one is sampled
    pts = V0[:: max(1, len(V0) // 200000)] if len(V0) >= 20000 else np.asarray(trimesh.sample.sample_surface(g, 60000, seed=7)[0], float)
    qm = rect4(pts[pts[:, 2] <= np.percentile(pts[:, 2], 35)][:, :2])
    if mo.get("kind") == "building":
        w_ = int(round(12 * q))
        near = lab[max(int(pr) - w_, 0):int(pr) + w_ + 1, max(int(pc) - w_, 0):int(pc) + w_ + 1]
        ids = near[near > 0]
        if not len(ids) and not mo.get("size_m"):
            return None, dict(said, skipped="no_footprint")
    if mo.get("kind") == "building" and len(ids):
        label = int(np.bincount(ids).argmax())
        mk = lab == label
        rows, cols = np.nonzero(mk)
        qr = rect4(np.column_stack((cols * M, rows * M)))
        pad_ = int(round(40 * q))
        r0, c0 = rows.min() - pad_, cols.min() - pad_
        G = (int(np.ptp(rows)) + 2 * pad_, int(np.ptp(cols)) + 2 * pad_)
        real = np.zeros(G)
        rs, cs_ = slice(max(r0, 0), min(r0 + G[0], N)), slice(max(c0, 0), min(c0 + G[1], N))
        real[rs.start - r0:rs.stop - r0, cs_.start - c0:cs_.stop - c0] = (above * ndimage.binary_dilation(mk, iterations=max(1, int(round(6 * q)))))[rs, cs_]
        best = None
        for mirrored in (False, True):
            for sft in range(4):
                # the picture's rows run down, the model's y up: the true (not mirrored) way round reverses the rectangle
                Hm = homography(qm, np.roll(qr if mirrored else qr[::-1], sft, 0))
                w = warp(Hm, pts[:, :2])
                ci_, ri_ = (w[:, 0] / M - c0).astype(int), (w[:, 1] / M - r0).astype(int)
                ok = (ci_ >= 0) & (ci_ < G[1]) & (ri_ >= 0) & (ri_ < G[0])
                Hh = np.zeros(G)
                np.maximum.at(Hh, (ri_[ok], ci_[ok]), pts[ok, 2])
                sco = float(np.corrcoef(ndimage.gaussian_filter(Hh, 2 * q).ravel(), ndimage.gaussian_filter(real, 2 * q).ravel())[0, 1])
                # the mirror image only when it fits clearly better: a generator rarely mirrors, a symmetric church fits both ways
                if best is None or sco - (0.05 if mirrored else 0.0) > best[0] - (0.05 if best[4] else 0.0):
                    best = (sco, sft, Hm, Hh, mirrored)
        sco, sft, Hm, Hh, mirrored = best
        inm = (real > 3) & (Hh > 0.1 * Hh.max())
        if inm.sum() < 10:
            return None, dict(said, skipped="no_heights")
        zf = float(np.percentile(real[inm], 60) / np.percentile(Hh[inm], 60))
        gm = float(np.median(ground[mk]))
        said.update(fit=round(sco, 2), way=sft, mirrored=mirrored, label=label)
    else:
        h = float(mo.get("size_m") or 8.0) / 2
        cx_m, cy_m = pc * M, pr * M
        qr = np.array([[cx_m - h, cy_m - h], [cx_m + h, cy_m - h], [cx_m + h, cy_m + h], [cx_m - h, cy_m + h]])
        Hm = homography(qm, qr[::-1])
        zf = float(np.sqrt(abs(np.linalg.det(Hm[:2, :2]))))
        if mo.get("height_m"):
            zf = float(mo["height_m"]) / float(g.bounds[1, 2])
        gm = float(ground[int(pr), int(pc)])
        mirrored = False
    w = warp(Hm, V0[:, :2])
    Vm = np.column_stack((w[:, 0] * to_x, SIDE - w[:, 1] * to_x, V0[:, 2] * zf * scale + mm(gm) - 0.4))
    # the true way round turns the model as a whole (faces keep their side); the mirror image turns every face inside out
    Fm = F0[:, ::-1] if mirrored else F0
    mf = MF.Manifold(MF.Mesh(vert_properties=np.ascontiguousarray(Vm, np.float32), tri_verts=np.ascontiguousarray(Fm, np.uint32)))
    if mf.status() != MF.Error.NoError or mf.is_empty():
        return None, dict(said, skipped="model_not_closed")
    if mf.volume() < 0:
        mf = MF.Manifold(MF.Mesh(vert_properties=np.ascontiguousarray(Vm, np.float32), tri_verts=np.ascontiguousarray(Fm[:, ::-1], np.uint32)))
    light = mf.simplify(MONUMENT_TOL)
    if light.status() == MF.Error.NoError and not light.is_empty():
        mf = light
    mf = mf.as_original()
    said.update(top_m=round(float(V0[:, 2].max() * zf), 1), triangles=int(mf.num_tri()),
                size_mm=[round(float(np.ptp(Vm[:, 0])), 1), round(float(np.ptp(Vm[:, 1])), 1), round(float(np.ptp(Vm[:, 2])), 1)])
    return mf, said


def name_strip(MF, name, font, side, strip):
    """The strip in front of the map with the place's name raised on it; None when the font cannot draw it."""
    import shape2d as S2
    try:
        cs, _ = S2.text(MF, [name], font, NAME_CAP)
    except Exception:  # noqa: BLE001
        return None
    x0, y0, x1, y1 = cs.bounds()
    room = side - 12.0
    if x1 - x0 > room:
        f = room / (x1 - x0)
        cs = cs.scale([f, f])
        x0, y0, x1, y1 = cs.bounds()
    cs = cs.simplify(0.002).translate([side / 2 - (x0 + x1) / 2, -strip / 2 - (y0 + y1) / 2])
    plate = MF.Manifold.cube([side, strip + 0.05, BASE]).translate([0, -strip, 0])
    return plate + cs.extrude(NAME_LIFT + 0.05).translate([0, 0, BASE - 0.05])


def tile_mark(MF, label, font, side):
    """A tile's place in its composition ("B3") as a body to take out of its underside; None without a font or a label."""
    if not label or not font or not os.path.exists(font):
        return None
    import shape2d as S2
    try:
        cs, _ = S2.text(MF, [label], font, MARK_CAP)
    except Exception:  # noqa: BLE001
        return None
    x0, y0, x1, y1 = cs.bounds()
    cs = cs.simplify(0.002).translate([-(x0 + x1) / 2, -(y0 + y1) / 2]).mirror([1, 0])
    return cs.extrude(MARK_DEPTH + 0.5).translate([MARK_AT, MARK_AT, -0.5]) if side > 2 * MARK_AT else None


def read_stl(path):
    raw = np.fromfile(path, dtype=np.dtype([("n", "<f4", 3), ("v", "<f4", (3, 3)), ("a", "<u2")]), offset=84)
    return raw["v"].astype(np.float64)


def zero(spec):
    """The lowest measured ground of a composition (metres above the sea): the zero every tile of it stands on."""
    low = None
    for one in spec.get("windows") or []:
        a = heights(one["dmr"], int(one["raster_px"]), "dmr5g")
        low = float(a.min()) if low is None else min(low, float(a.min()))
    if low is None:
        raise Invalid("no_measurements")
    return {"ok": True, "zero_m": round(low - 0.05, 3)}


def compose(spec, dst):
    """
    The picture of a whole composition for the page: the light builds of the tiles side by side (each `gap` mm from
    the next, so the cuts show), their triangles sorted by what they show like a single map's.
    """
    per = [[] for _ in PARTS]
    for one in spec.get("tiles") or []:
        tri = read_stl(one["stl"])
        tri[:, :, 0] += float(one["dx"])
        tri[:, :, 1] += float(one["dy"])
        for g in one.get("groups") or []:
            if g.get("part") in PARTS:
                per[PARTS.index(g["part"])].append(tri[int(g["from"]):int(g["to"])])
    groups, at, blocks = [], 0, []
    for i, what in enumerate(PARTS):
        c = sum(len(b) for b in per[i])
        if c:
            groups.append({"part": what, "from": at, "to": at + c, "hex": COLOURS[what].lower()})
            blocks += per[i]
            at += c
    if not at:
        raise Invalid("empty_result")
    tri = np.concatenate(blocks)
    lo = tri.reshape(-1, 3).min(0)
    tri -= [lo[0], lo[1], 0.0]
    hi = tri.reshape(-1, 3).max(0)
    V = tri.reshape(-1, 3)
    write_stl(dst, V, np.arange(len(V)).reshape(-1, 3))
    return {"ok": True, "triangles": int(len(tri)), "bbox": {"x": round(float(hi[0]), 2), "y": round(float(hi[1]), 2), "z": round(float(hi[2]), 2)}, "groups": groups}


def write_stl(path, V, F):
    tri = V[F]
    normals = np.cross(tri[:, 1] - tri[:, 0], tri[:, 2] - tri[:, 0])
    lens = np.linalg.norm(normals, axis=1, keepdims=True)
    normals = np.divide(normals, lens, out=np.zeros_like(normals), where=lens > 0)
    rec = np.zeros(len(F), dtype=[("n", "<f4", 3), ("v", "<f4", (3, 3)), ("a", "<u2")])
    rec["n"], rec["v"] = normals, tri
    with open(path, "wb") as fh:
        fh.write(b"matplace map; data (c) CUZK, CC BY 4.0".ljust(80, b" "))
        fh.write(np.uint32(len(F)).tobytes())
        fh.write(rec.tobytes())


def closed_report(F):
    """Every edge between exactly two triangles, once each way: what the farm will find."""
    e = np.vstack((F[:, [0, 1]], F[:, [1, 2]], F[:, [2, 0]]))
    key = e[:, 0] * (int(F.max()) + 1) + e[:, 1]
    back = e[:, 1] * (int(F.max()) + 1) + e[:, 0]
    uq, cnt = np.unique(key, return_counts=True)
    bad = int((cnt != 1).sum()) + int((~np.isin(back, uq)).sum())
    return {"closed": bad == 0, "bad_edges": bad}


def write_3mf(path, named, title):
    """
    One object made of the parts (each keeps its place on the ground). The colours the way Bambu Studio and Orca keep
    them: a filament per part in Metadata/model_settings.config, the filaments' colours in project_settings.config.
    `named`: [(part, Manifold | (V, F))]. Returns the number of triangles written.
    """
    NL = "\n"
    total = 0
    doc = ['<?xml version="1.0" encoding="UTF-8"?>' + NL + '<model unit="millimeter" xml:lang="en-US" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02" xmlns:BambuStudio="http://schemas.bambulab.com/package/2021">' + NL
           + '<metadata name="Application">BambuStudio-01.09.00.00</metadata>' + NL + '<metadata name="BambuStudio:3mfVersion">1</metadata>' + NL
           + '<metadata name="Copyright">Data ' + ATTRIBUTION + '</metadata>' + NL + '<resources>' + NL]
    for i, (nm, t) in enumerate(named, start=1):
        if isinstance(t, tuple):
            V, F = t
        else:
            me = t.to_mesh()
            V, F = np.asarray(me.vert_properties)[:, :3], np.asarray(me.tri_verts)
        total += len(F)
        v = io.StringIO()
        np.savetxt(v, V, fmt='<vertex x="%.3f" y="%.3f" z="%.3f"/>')
        f_ = io.StringIO()
        np.savetxt(f_, F, fmt='<triangle v1="%d" v2="%d" v3="%d"/>')
        doc.append('<object id="%d" type="model" name="%s"><mesh><vertices>' % (i, nm) + NL + v.getvalue() + '</vertices><triangles>' + NL + f_.getvalue() + '</triangles></mesh></object>' + NL)
    top = len(named) + 1
    safe = "".join(ch for ch in title if ch.isalnum() or ch in " -_")[:40] or "map"
    doc.append('<object id="%d" type="model" name="%s"><components>%s</components></object>' % (top, safe, "".join('<component objectid="%d"/>' % i for i in range(1, top))) + NL
               + '</resources>' + NL + '<build><item objectid="%d"/></build>' % top + NL + '</model>' + NL)
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as z_:
        z_.writestr("[Content_Types].xml", '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/></Types>')
        z_.writestr("_rels/.rels", '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Target="/3D/3dmodel.model" Id="rel0" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/></Relationships>')
        z_.writestr("3D/3dmodel.model", "".join(doc))
        z_.writestr("Metadata/model_settings.config", '<?xml version="1.0" encoding="UTF-8"?>' + NL + '<config>' + NL + '<object id="%d"><metadata key="name" value="%s"/><metadata key="extruder" value="1"/>' % (top, safe) + NL
                    + "".join('<part id="%d" subtype="normal_part"><metadata key="name" value="%s"/><metadata key="extruder" value="%d"/></part>' % (i, nm, i) + NL for i, (nm, _) in enumerate(named, start=1)) + '</object>' + NL + '</config>' + NL)
        z_.writestr("Metadata/project_settings.config", json.dumps({"filament_colour": [COLOURS[nm] for nm, _ in named]}))
    return total


def main(argv):
    if len(argv) < 3 or argv[1] not in ("build", "zero", "compose") or (argv[1] != "zero" and len(argv) < 4):
        out({"ok": False, "code": "usage", "error": "map_measured.py build <params.json> <out.stl> | zero <spec.json> | compose <spec.json> <out.stl>"})
    try:
        with open(argv[2], encoding="utf-8") as fh:
            params = json.load(fh)
        out(zero(params) if argv[1] == "zero" else compose(params, argv[3]) if argv[1] == "compose" else build(params, argv[3]))
    except Invalid as e:
        out({"ok": False, "code": e.code, "error": str(e)})
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        out({"ok": False, "code": "failed", "error": str(e)[:300]})


if __name__ == "__main__":
    main(sys.argv)
