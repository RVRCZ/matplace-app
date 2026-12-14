"""
The feet of the trophy gallery: the bottom the build cut away is given back (the owner, 13 Dec 2026: "na trofeji se mi zdají nohy
příliš zabořené do podstavce"; docs/AX.md).

`trophy_gallery.build` cut the lowest 2 % of every figure flat so that it stands. The generator's shoes already stand on flat
soles: at 120 mm the cut took 2.4 mm of a shoe that is 6-7 mm high, and the base took another millimetre. This script leaves
every figure of `resources/trophy` as it is (the sleeves, the growing, the joined balls, the thinning are all kept) and puts
back under it the slab of the raw model that the cut took away, down to the lowest level at which the figure still stands on
SHARE of the face it stood on before, and never nearer than LEAST mm to the raw model's lowest point (a flat face stays).

    python scripts/trophy_feet.py plan  [names] [--out FILE]     what would be done to each figure (one JSON line each)
    python scripts/trophy_feet.py build [names] [--out DIR]      writes <name>.stl (and the tile picture) into DIR
                                                                (default: resources/trophy itself)

`names`: "all" (default) or names divided by commas. The raw models are the `*.normalized.stl` files that `trophy_gallery.build`
keeps beside the raw GLBs in storage/app/trophy_gallery (--raw DIR for another place; not in git).

How a figure finds its place on the raw model: the build turned it by quarter turns about Z, cut the bottom and set it 100 mm
high. The best quarter turn is taken and the scale and the shift are settled on the surfaces themselves (place). The fit is
checked where the two meet: the section of the figure just above its bottom against the raw model's at the same height. A
figure that was grown all over, tilted in the build or made of another raw model does not lie on it (OFF, OUTSIDE, INSIDE):
those are left as they are and reported.
"""
import json
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ENGINE = os.path.join(ROOT, "engines", "python")
GALLERY = os.path.join(ROOT, "resources", "trophy")
WORK = os.path.join(ROOT, "storage", "app", "trophy_gallery")
HEIGHT = 100.0
# the least of the old standing face the figure must still stand on
SHARE = 0.6
# the cut stays this far (mm at 100 mm) above the raw model's lowest point: the bottom is a face, not a point
LEAST = 0.3
# less than this (mm) to give back is not worth another file
WORTH = 0.3
# the part of the figure's section that the raw model may reach outside of it where the two meet; more is not the same model
OUTSIDE = 0.06
# ... and the part of it the raw model may fall short of: a sleeve round a stick that stands on the ground is not in the raw
# model (the stick alone goes on under it), half of the face missing is no longer a sleeve
INSIDE = 0.5
# the median distance (mm) of the figure's surface from the placed raw model's (0.1 is the measure's own grain); more is a
# figure grown all over (the slab would stand back behind a step all round the shoes), a tilted one or another model
OFF = 0.2


def _engine():
    if ENGINE not in sys.path:
        sys.path.insert(0, ENGINE)
    import mesh_tool
    return mesh_tool


def raws(name, work):
    """The raw models a figure may have been built of: its own variant first, the first of its sport for the key itself."""
    c = ["v_%s" % name]
    if not name.rsplit("_", 1)[-1].isdigit():
        c += ["v_%s_1" % name, "%s_1" % name, "%s_2" % name, "pilot_tt_text" if name == "table_tennis" else ""]
    return [p for p in (os.path.join(work, n + ".normalized.stl") for n in c if n) if os.path.isfile(p)]


def area(section):
    return float(section.area())


def place(F, raw, mesh_tool):
    """
    The raw model set where the figure is: the best of the four quarter turns, then the scale and the shift that bring the
    figure's surface onto the raw model's (the closest 70 % of the points decide: a sleeve, a joined ball and the cut bottom
    are no part of the raw model). Returns (manifold of the placed raw model, note). `outside` and `inside` are the parts of
    the figure's section (0.05 mm above its bottom) that the raw model's section lies outside of and falls short of;
    `off_mm` is the median distance of the figure's surface from the raw model's.
    """
    import numpy as np
    import trimesh
    from scipy.spatial import cKDTree
    fp = F.sample(8000)
    fp = fp[fp[:, 2] > 5.0]
    fc = (F.bounds[0] + F.bounds[1]) / 2

    def settle(pts, tree, s, t, rounds):
        off = np.inf
        for _ in range(rounds):
            d, i = tree.query((fp - t) / s)
            keep = d <= np.quantile(d, 0.7)
            r, p = pts[i[keep]], fp[keep]
            rc, pc = r.mean(0), p.mean(0)
            s = float(((r - rc) * (p - pc)).sum() / ((r - rc) ** 2).sum())
            t = pc - s * rc
            off = float(np.median(d) * s)
        return s, t, off

    tries = []
    for k in range(4):
        R = raw.copy()
        if k:
            R.apply_transform(trimesh.transformations.rotation_matrix(np.pi / 2 * k, [0, 0, 1]))
        pts = R.sample(250000)
        tree = cKDTree(pts)
        s = HEIGHT / (0.98 * float(R.extents[2]))
        rc = (R.bounds[0] + R.bounds[1]) / 2
        t = np.array([fc[0] - s * rc[0], fc[1] - s * rc[1], F.bounds[1][2] - s * R.bounds[1][2]])
        s, t, off = settle(pts, tree, s, t, 6)
        tries.append((off, k, R, pts, tree, s, t))
    off, k, R, pts, tree, s, t = min(tries, key=lambda x: x[0])
    s, t, off = settle(pts, tree, s, t, 30)
    R.apply_scale(s)
    R.apply_translation(t)
    rm = mesh_tool.as_manifold(R)
    fs, rs = mesh_tool.as_manifold(F).slice(0.05), rm.slice(0.05)
    fa = max(area(fs), 1e-9)
    return rm, {"turns": k, "scale": round(s, 5), "off_mm": round(off, 3), "below": round(float(-R.bounds[0][2]), 3),
                "outside": round(area(rs - fs) / fa, 4), "inside": round(area(fs - rs) / fa, 4), "stood_mm2": round(fa, 1)}


def plan_of(name, gallery, work, mesh_tool):
    """What the figure gets back: (figure mesh, placed raw manifold, note). note["cut"] is the new bottom (mm under the old one)."""
    import numpy as np
    import trimesh
    F = trimesh.load(os.path.join(gallery, name + ".stl"), force="mesh")
    note = {"name": name}
    found = None
    for p in raws(name, work):
        rm, n = place(F, trimesh.load(p, force="mesh"), mesh_tool)
        if rm is not None and (found is None or n["outside"] + n["inside"] < found[1]["outside"] + found[1]["inside"]):
            found = (rm, dict(n, raw=os.path.basename(p)))
    if found is None:
        return F, None, dict(note, refused="no raw model fits")
    rm, n = found
    note.update(n)
    if n["off_mm"] > OFF or n["outside"] > OUTSIDE:
        return F, None, dict(note, refused="the raw model does not lie under the figure")
    if n["inside"] > INSIDE:
        return F, None, dict(note, refused="half of the standing face is not in the raw model")
    below = n["below"]
    if below - LEAST < WORTH:
        return F, None, dict(note, refused="nothing worth giving back")
    need = SHARE * n["stood_mm2"]
    cut = 0.0
    for z in np.arange(below - LEAST, WORTH - 1e-9, -0.1):
        if area(rm.slice(float(-z))) >= need:
            cut = float(z)
            break
    if cut < WORTH:
        return F, None, dict(note, refused="the figure needs its whole face to stand")
    note.update(cut=round(cut, 2), stands_mm2=round(area(rm.slice(-cut)), 1))
    return F, rm, note


def give_back(F, rm, cut, mesh_tool):
    """The figure with the slab of the raw model under it, 100 mm high on z = 0 again; None when it is not one closed body."""
    fm = mesh_tool.as_manifold(F)
    # the slab reaches a hair into the figure so that the two are one body
    slab = rm.trim_by_plane([0, 0, 1], -cut).trim_by_plane([0, 0, -1], -0.05)
    m = mesh_tool.from_manifold(fm + slab)
    parts = m.split(only_watertight=False)
    if len(parts) > 1:
        # a crumb of the raw model beside the feet (the build dropped it too)
        m = max(parts, key=lambda p: abs(float(p.volume)))
    if not (len(m.faces) and m.is_watertight and len(m.split(only_watertight=False)) == 1):
        return None
    if m.volume < 0:
        m.invert()
    m.apply_scale(HEIGHT / float(m.extents[2]))
    lo, hi = m.bounds
    m.apply_translation([-(lo[0] + hi[0]) / 2, -(lo[1] + hi[1]) / 2, -lo[2]])
    return m


def names_of(arg, gallery):
    have = sorted(f[:-4] for f in os.listdir(gallery) if f.endswith(".stl"))
    return have if arg in ("", "all") else [n for n in arg.split(",") if n in have]


def main(argv):
    def opt(name, default=None):
        return argv[argv.index(name) + 1] if name in argv else default

    if not argv or argv[0] not in ("plan", "build"):
        print(__doc__)
        return 1
    mesh_tool = _engine()
    work, gallery = opt("--raw", WORK), opt("--from", GALLERY)
    names = names_of(argv[1] if len(argv) > 1 and not argv[1].startswith("--") else "all", gallery)
    out = opt("--out", gallery if argv[0] == "build" else None)
    rows = []
    for name in names:
        F, rm, note = plan_of(name, gallery, work, mesh_tool)
        if argv[0] == "build" and rm is not None:
            m = give_back(F, rm, note["cut"], mesh_tool)
            if m is None:
                note["refused"] = "not one closed body with the slab"
            elif len(m.faces) > 150000:
                note["refused"] = "more than 150 000 triangles"
            else:
                os.makedirs(out, exist_ok=True)
                m.export(os.path.join(out, name + ".stl"))
                note["faces"] = len(m.faces)
                sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
                import trophy_variants
                trophy_variants.thumb(m, os.path.join(out, name + ".png"))
        rows.append(note)
        print(json.dumps(note), flush=True)
    if argv[0] == "plan" and out:
        with open(out, "w", encoding="utf-8") as fh:
            json.dump(rows, fh)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
