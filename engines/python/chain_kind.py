"""
A chain printed in one go, already linked (docs/P.md §15): the links lie flat on the bed, one through the next, and come off
it as a chain. Called by param_tool.py like the other families.

A link is the saddle of a curb chain: its wire climbs over the neighbour in two of its quarters and lies on the bed, under
the neighbour, in the other two. Every link is the same one moved along, so the whole chain keeps one gap. The ramps between
the quarters stand at RAMP degrees, what is raised is a short bridge over the neighbour's wire: nothing needs a support.

The chain is laid on the bed as a straight row, a closed rounded ring, or a square spiral with rounded corners: two links can
turn against each other by a certain angle in the plane (measured here from the model, not guessed), that gives the radius.

A lock is one more link of two halves: two flat rings with a gap, put on from both sides with their gaps apart and pressed
together on pegs.
"""
import math

# per shape: the wire's width over the link's, the link's length over its width, the wire's height over its width, the
# chamfer over the height, how far into the ramp the thicker wire goes (over the link's width)
SHAPES = {"cuban": (0.28, 1.43, 0.8, 0.28, 0.02), "round": (0.22, 1.35, 0.95, 0.30, 0.045), "flat": (0.24, 1.40, 0.5, 0.12, 0.03)}
RAMP = 50.0                                             # degrees from the bed
LAYER = 0.2
SOFT = 0.035                                            # over the link's width
BED, BIG_BED = 240.0, 405.0                             # usable on a 250 mm and on a 420 mm bed
GAP = 0.4                                               # between two links, two layers; `gap` overrides (the farm's test print says)
PEG_FIT = 0.12                                          # on the diameter of the lock's holes


def _num(p, key, default, lo, hi):
    try:
        v = float(p.get(key, default))
    except (TypeError, ValueError):
        v = default
    return min(hi, max(lo, v)) if v == v else default


def _path(a, b, n):
    """A stadium's centre line by equal arc lengths from its right tip round, with the outer normals."""
    import numpy as np
    st, q = a - b, math.pi * b / 2
    total = 4 * q + 4 * st
    s = np.arange(n) / n * total
    pts, nor = np.zeros((n, 2)), np.zeros((n, 2))
    for i, v in enumerate(s):
        if v <= q or v > 3 * q + 4 * st:
            t = v / b if v <= q else (v - total) / b
            pts[i], nor[i] = (st + b * math.cos(t), b * math.sin(t)), (math.cos(t), math.sin(t))
        elif v <= q + 2 * st:
            pts[i], nor[i] = (st - (v - q), b), (0, 1)
        elif v <= 3 * q + 2 * st:
            t = math.pi / 2 + (v - q - 2 * st) / b
            pts[i], nor[i] = (-st + b * math.cos(t), b * math.sin(t)), (math.cos(t), math.sin(t))
        else:
            pts[i], nor[i] = (-st + (v - 3 * q - 2 * st), -b), (0, -1)
    return pts, nor, s, total


def _grid(x):
    return max(LAYER, round(x / LAYER) * LAYER)


def link(M, shape, width, gap, n=144):
    """One link on the bed, round the origin, along x; and its measures."""
    import numpy as np
    wf, ar, hz, cf, dl = SHAPES[shape]
    w = width * wf
    wz = _grid(w * hz)
    b, a = (width - w) / 2, (width * ar - w) / 2
    high = wz + gap
    pts, nor, s, total = _path(a, b, n)
    st, q, tan = a - b, math.pi * b / 2, math.tan(math.radians(RAMP))
    ramps = [0, q + st, 2 * q + 2 * st, 3 * q + 3 * st, total]
    into = np.zeros(n)                                  # how far inside a raised quarter (+) or a lying one (-)
    for i, v in enumerate(s):
        k = min(3, int(np.searchsorted(ramps, v, side="right")) - 1)
        d = min(v - ramps[k], ramps[k + 1] - v)
        into[i] = d if k in (0, 2) else -d
    # the wire is a bit thicker in the ramps: its underside climbs later and its top earlier
    low = np.clip(high / 2 + (into - dl * width) * tan, 0, high)
    top = np.clip(high / 2 + (into + dl * width) * tan, 0, high) + wz
    # the breaks of the ramps rounded: the ends of a raised and of a lying quarter run into them
    k = max(1, int(round(SOFT * width / (total / n))))
    low, top = (np.mean([np.roll(v, j) for j in range(-k, k + 1)], axis=0) for v in (low, top))
    c = cf * wz
    ring = [(-w / 2 + c, 0, 0), (w / 2 - c, 0, 0), (w / 2, 0, c), (w / 2, 1, -c), (w / 2 - c, 1, 0), (-w / 2 + c, 1, 0), (-w / 2, 1, -c), (-w / 2, 0, c)]
    m = len(ring)
    verts = np.zeros((n * m, 3))
    for j, (u, t, h) in enumerate(ring):
        verts[j::m, 0] = pts[:, 0] + nor[:, 0] * u
        verts[j::m, 1] = pts[:, 1] + nor[:, 1] * u
        verts[j::m, 2] = (top if t else low) + h
    ia = np.arange(n)[:, None] * m + np.arange(m)[None]
    ib = np.roll(ia, -1, axis=0)
    ic, id_ = np.roll(ib, -1, axis=1), np.roll(ia, -1, axis=1)
    faces = np.concatenate([np.stack([ia, ib, ic], -1).reshape(-1, 3), np.stack([ia, ic, id_], -1).reshape(-1, 3)])
    solid = M.Manifold(M.Mesh(vert_properties=verts.astype(np.float32), tri_verts=faces.astype(np.uint32)))
    return solid, {"a": a, "b": b, "w": w, "wz": wz, "high": high}


def _posed(solid, d, turn):
    h = math.radians(turn / 2)
    return solid.rotate([0, 0, turn]).translate([d * math.cos(h), d * math.sin(h), 0])


def reach(M, solid, dims, gap):
    """What the links allow: the shortest and the longest pitch with the gap kept, and the turn in the plane at the pitch between."""
    def ok(d, t):
        return solid.min_gap(_posed(solid, d, t), gap + 1) >= gap - 0.03
    long = 2 * dims["a"] - dims["w"]
    step = long / 60
    start = long - 1.6 * dims["w"]
    good = [d for d in (start + k * step for k in range(int(1.6 * dims["w"] / step) + 2)) if ok(d, 0)]
    if not good:
        return None
    lo, hi = good[0], good[-1]
    mid = (lo + hi) / 2
    turn = 0
    while turn < 44 and ok(mid, turn + 2) and ok(mid, -turn - 2):
        turn += 2
    return {"min": lo, "max": hi, "pitch": mid, "turn": turn}


# ── the line the links lie on ───────────────────────────────────────────────────────────────────────────────────────


def _rounded(corners, r):
    """A polyline with its corners rounded by r, as dense points; the ends stay."""
    out = [corners[0]]
    for k in range(1, len(corners) - 1):
        (x0, y0), (x1, y1), (x2, y2) = corners[k - 1], corners[k], corners[k + 1]
        ux, uy, vx, vy = x0 - x1, y0 - y1, x2 - x1, y2 - y1
        lu, lv = math.hypot(ux, uy), math.hypot(vx, vy)
        ux, uy, vx, vy = ux / lu, uy / lu, vx / lv, vy / lv
        cx, cy = x1 + (ux + vx) * r, y1 + (uy + vy) * r
        a0 = math.atan2(y1 + uy * r - cy, x1 + ux * r - cx)
        a1 = math.atan2(y1 + vy * r - cy, x1 + vx * r - cx)
        da = (a1 - a0 + math.pi) % (2 * math.pi) - math.pi
        out += [(cx + r * math.cos(a0 + da * i / 16), cy + r * math.sin(a0 + da * i / 16)) for i in range(17)]
    out.append(corners[-1])
    return out


def _square(side, r):
    """A closed rounded square, its points all round (the last one is the first)."""
    r = min(r, side / 2)
    out = []
    for cx, cy, a0 in ((side - r, r, -90), (side - r, side - r, 0), (r, side - r, 90), (r, r, 180)):
        out += [(cx + r * math.cos(math.radians(a0 + i * 5)), cy + r * math.sin(math.radians(a0 + i * 5))) for i in range(19)]
    return out + [out[0]]


def _spiral(side, r, row, start):
    """The corners of a square spiral whose turns are `row` apart, from the outside in, as long as a corner fits."""
    pts = [(start, 0.0)]
    for k in range(24):
        turn, edge = divmod(k, 4)
        near, far = turn * row, side - turn * row
        nxt = [(far, near), (far, far), (near, far), (near, near + row)][edge]
        if math.dist(pts[-1], nxt) < (r if k == 0 else 2 * r) + 0.01:
            break
        pts.append(nxt)
    return pts


def _length(line):
    return sum(math.dist(line[i], line[i + 1]) for i in range(len(line) - 1))


def _ring(line, n):
    """n points round a closed line by equal lengths."""
    total, out, i, run = _length(line), [], 0, 0.0
    for k in range(n):
        at = total * k / n
        while i < len(line) - 2 and run + math.dist(line[i], line[i + 1]) < at:
            run += math.dist(line[i], line[i + 1])
            i += 1
        t = (at - run) / max(1e-9, math.dist(line[i], line[i + 1]))
        out.append((line[i][0] + (line[i + 1][0] - line[i][0]) * t, line[i][1] + (line[i + 1][1] - line[i][1]) * t))
    return out


def _walk(line, d, n):
    """n points along the line, each d from the last by the straight distance, as two links have it; None when it is too short."""
    out, i, t = [line[0]], 0, 0.0
    while len(out) < n:
        px, py = out[-1]
        while True:
            if i >= len(line) - 1:
                return None
            (x0, y0), (x1, y1) = line[i], line[i + 1]
            dx, dy = x1 - x0, y1 - y0
            # the far crossing of the circle round the last point with this segment
            qa, qb, qc = dx * dx + dy * dy, 2 * (dx * (x0 - px) + dy * (y0 - py)), (x0 - px) ** 2 + (y0 - py) ** 2 - d * d
            disc = qb * qb - 4 * qa * qc
            u = (-qb + math.sqrt(disc)) / (2 * qa) if qa > 0 and disc >= 0 else -1
            if t - 1e-9 <= u <= 1:
                t = u
                break
            i, t = i + 1, 0.0
        out.append((line[i][0] + (line[i + 1][0] - line[i][0]) * t, line[i][1] + (line[i + 1][1] - line[i][1]) * t))
    return out


def _turned(points, closed):
    """Every point with the angle of its link: half way between the way to it and the way on."""
    n = len(points)

    def way(i, j):
        return math.degrees(math.atan2(points[j][1] - points[i][1], points[j][0] - points[i][0]))
    out = []
    for i, (x, y) in enumerate(points):
        if closed or 0 < i < n - 1:
            a, b = way(i - 1, i), way(i, (i + 1) % n)
            out.append((x, y, a + ((b - a + 180) % 360 - 180) / 2))
        else:
            out.append((x, y, way(0, 1) if i == 0 else way(n - 2, n - 1)))
    return out


def lay(n, r, width, whole, closed, share):
    """Where the links lie: [(x, y, angle)], a corner taking `share` of the turn two links allow. None: they lie on no bed."""
    d = r["pitch"]
    radius = d / (2 * math.sin(math.radians(max(2, r["turn"] * share) / 2)))
    if closed:
        if n * r["turn"] * 0.85 < 360:
            return None
        perimeter = n * d
        pts = []
        for _ in range(3):                              # the chords of the corners are a hair shorter than their arcs
            rr = min(radius, perimeter / (2 * math.pi))
            side = (perimeter + (8 - 2 * math.pi) * rr) / 4
            pts = _ring(_square(side, rr), n)
            perimeter += n * d - sum(math.dist(pts[k], pts[(k + 1) % n]) for k in range(n))
        return _turned(pts, True) if side + width <= BIG_BED else None
    if (n - 1) * d + whole <= BED:
        return [(k * d, 0.0, 0.0) for k in range(n)]
    # a link is straight: round a corner its ends stand out of the line
    row = width + 2 + whole * whole / (8 * radius)
    side = 2 * radius
    while side <= BIG_BED - width:
        corners = _spiral(side, radius, row, (whole - width) / 2)
        pts = _walk(_rounded(corners, radius), d, n) if len(corners) > 2 else None
        if pts:
            return _turned(pts, False)
        side += 5
    return None


def _apart(solid, places, pairs, gap, whole):
    """The links laid and how close two neighbours came; None when they came too close or a link touches another row."""
    laid = [solid.rotate([0, 0, t]).translate([x, y, 0]) for x, y, t in places]
    tight = min(laid[i].min_gap(laid[j], 3) for i, j in pairs)
    near = {frozenset(q) for q in pairs}
    far = ((i, j) for i in range(len(laid)) for j in range(i + 1, len(laid)) if frozenset((i, j)) not in near and math.dist(places[i][:2], places[j][:2]) < whole + 2)
    if tight < gap - 0.05 or any(laid[i].min_gap(laid[j], 2) < gap for i, j in far):
        return None
    return laid, tight


def arrange(solid, n, r, width, whole, closed, gap):
    """The tightest lie in which every gap is kept (measured on what was laid), one for the common bed first."""
    pairs = [(i, (i + 1) % n) for i in range(n if closed else n - 1)]
    kept = None
    straight = not closed and (n - 1) * r["pitch"] + whole <= BED
    for share in (0.75, 0.65, 0.55, 0.45, 0.35):
        # an open chain is a straight row, a ring with one place free, or a spiral
        ways = [lay(n, r, width, whole, closed, share)] + ([] if closed or straight else [(lay(n + 1, r, width, whole, True, share) or [])[:n]])
        for places in ways:
            out = _apart(solid, places, pairs, gap, whole) if places else None
            if out is None:
                continue
            boxes = [m.bounding_box() for m in out[0]]
            side = max(max(b[k + 3] for b in boxes) - min(b[k] for b in boxes) for k in (0, 1))
            if kept is None or side < kept[2]:
                kept = (*out, side)
        if kept and kept[2] <= BED:
            break
    return kept[:2] if kept else None


# ── the lock ────────────────────────────────────────────────────────────────────────────────────────────────────────


def lock_half(M, dims, width):
    """Half of the lock: a flat ring with a gap in one long side and pegs and holes; its twin is turned over along x."""
    w = max(dims["w"] * 0.95, 4.2)
    t = _grid(max(2.0, w * 0.42))
    b, a = (width - w) / 2, (dims["a"] * 2 + dims["w"] - w) / 2
    st = a - b
    pts, nor, _, _ = _path(a, b, 96)
    c = min(0.6, t * 0.25)

    def ring(off):
        return M.CrossSection([(pts + nor * (w / 2 - off)).tolist()]) - M.CrossSection([(pts - nor * (w / 2 - off)).tolist()])
    # the edges are taken off on the bed's side: that is the outside of the lock
    layers = [ring(c * (1 - k / 3)).extrude(c / 3 + 0.001).translate([0, 0, c * k / 3]) for k in range(3)]
    layers.append(ring(0).extrude(t - c).translate([0, 0, c]))
    out = M.Manifold.batch_boolean(layers, M.OpType.Add)
    opening = dims["wz"] + 0.8
    out -= M.Manifold.cube([opening, w * 3, t * 3], True).translate([0, b, 0])
    peg = min(5.0, max(1.8, w * 0.42))
    side = peg / 2 + max(1.1, w * 0.12)
    hold = _grid(t - 0.6)
    # at both tips a peg and a hole one beside the other across x: turned over along x the peg meets the hole
    for tip in (1, -1):
        for sign in (1, -1):
            x, y = tip * (st + b * math.cos(side / b)), sign * b * math.sin(side / b)
            if sign == tip:
                out += M.Manifold.cylinder(hold - 0.1, peg / 2, peg / 2 - 0.2, 32).translate([x, y, t - 0.1])
            else:
                out -= M.Manifold.cylinder(hold + 1, (peg + PEG_FIT) / 2, (peg + PEG_FIT) / 2, 32).translate([x, y, t - hold])
    return out, {"thick": t, "opening": opening, "peg": peg, "fit": PEG_FIT}


def _room(M, body, sx, sy, w, h):
    """A free w × h place inside the chain's own rectangle, 2 mm from it; None when there is none."""
    plan = body.project().offset(2, M.JoinType.Miter)
    for j in range(int(max(0, sy - h) / 6) + 1):
        for i in range(int(max(0, sx - w) / 6) + 1):
            if w <= sx and h <= sy and (plan ^ M.CrossSection.square([w, h]).translate([i * 6, j * 6])).is_empty():
                return i * 6.0, j * 6.0
    return None


# ── the builder ─────────────────────────────────────────────────────────────────────────────────────────────────────


def chain(M, Invalid, p):
    shape = p.get("link") if p.get("link") in SHAPES else "cuban"
    width = _num(p, "width", 35, 18, 50)
    length = _num(p, "length", 70, 8, 120) * 10
    gap = _num(p, "gap", GAP, 0.3, 0.8)
    closure = p.get("closure") if p.get("closure") in ("closed", "lock", "open") else "closed"
    solid, dims = link(M, shape, width, gap)
    r = reach(M, solid, dims, gap)
    if r is None or r["turn"] < 4:
        raise Invalid("chain_gap")
    whole, inner = 2 * dims["a"] + dims["w"], 2 * dims["a"] - dims["w"]
    warnings, out = [], None
    # the length is the stretched one, what the neck or the wrist gets; the lock is a link of it
    if closure == "closed":
        n = max(3, round(length / r["max"]))
        out = arrange(solid, n, r, width, whole, True, gap)
        if out is None:
            closure = "lock"                            # a short ring cannot lie flat closed (a bracelet), a long one fits no bed: a lock
            warnings.append("chain_locked")
    if out is None:
        n = max(2, round(length / r["max"]) - 1) if closure == "lock" else max(2, round((length - inner) / r["max"]) + 1)
        out = arrange(solid, n, r, width, whole, False, gap)
    if out is None:
        raise Invalid("chain_long")
    laid, tight = out
    body = M.Manifold.compose(laid)
    x0, y0, _, x1, y1, _ = body.bounding_box()
    body = body.translate([-x0, -y0, 0])
    sx, sy = x1 - x0, y1 - y0
    worn = {"closed": n * r["max"], "lock": (n + 1) * r["max"], "open": (n - 1) * r["max"] + inner}[closure]
    notes = {"links": n, "pitch": round(r["max"], 2), "length": round(worn, 1), "gap": round(tight, 2), "turn": r["turn"], "wire": round(dims["w"], 1),
             "link": [round(whole, 1), round(width, 1), round(dims["high"] + dims["wz"], 1)], "closure": closure}
    parts = {"all": body}
    if closure == "lock":
        half, notes["lock"] = lock_half(M, dims, width)
        hx0, hy0, _, hx1, hy1, _ = half.bounding_box()
        half, hw, hh = half.translate([-hx0, -hy0, 0]), hx1 - hx0, hy1 - hy0
        # the halves inside the spiral when there is room for them, beside the chain otherwise
        row, pile = _room(M, body, sx, sy, 2 * hw + 3, hh), _room(M, body, sx, sy, hw, 2 * hh + 3)
        x, y, across = (*row, True) if row else (*pile, False) if pile else (0.0, sy + 3, sy + 2 * hh + 6 > BED or sx >= 2 * hw + 3)
        parts["all"] = body + half.translate([x, y, 0]) + half.translate([x + hw + 3, y, 0] if across else [x, y + hh + 3, 0])
    ax0, ay0, _, ax1, ay1, _ = parts["all"].bounding_box()
    if max(ax1 - ax0, ay1 - ay0) > BED:
        warnings.append("chain_big")
    notes["warnings"] = warnings
    parts["_pieces"] = {"all": [("body", parts["all"])]}      # the links are one thing, not pieces to spread out
    return parts, notes


BUILDERS = {"chain": chain}
