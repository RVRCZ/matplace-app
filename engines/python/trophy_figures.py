"""
The ready-made figures of the trophy tool (/tools/trophy, docs/AX.md): a ball, a cup, a star, a medal, a bicycle and a runner.
Made here from primitives (trimesh + manifold3d) because the PC that builds the repo has no OpenSCAD; the STL and the preview
PNG are committed to resources/trophy/ and the app only reads them. Run once after a change:

    python engines/python/trophy_figures.py [out_dir]

Every figure is ~100 mm high, one watertight body that stands on a flat bottom at z = 0, and nothing in it is thinner than
2.5 mm at that height (no wires: the bicycle and the runner are thick silhouettes extruded 6-8 mm, wheels with solid spokes).
"""
import math
import os
import sys

import numpy as np
import trimesh
from shapely.geometry import LineString, Point, Polygon, box
from shapely.ops import unary_union

MIN_MM = 2.5
HEIGHT = 100.0


def _boolean(op, a, b):
    return trimesh.boolean.boolean_manifold([a, b], op)


def _union(parts):
    out = parts[0]
    for p in parts[1:]:
        out = _boolean("union", out, p)
    return out


def _grounded(m):
    """On z = 0, centred on x and y."""
    lo, hi = m.bounds
    m.apply_translation([-(lo[0] + hi[0]) / 2, -(lo[1] + hi[1]) / 2, -lo[2]])
    return m


def _scaled_to_height(m):
    lo, hi = m.bounds
    m.apply_scale(HEIGHT / (hi[2] - lo[2]))
    return m


def _extrude(poly, thickness):
    """A 2D shape in the x/z plane, thickness along y (centred): returned standing, x right, z up."""
    poly = poly.buffer(0.2, join_style=1).buffer(-0.2, join_style=1).simplify(0.08)
    m = trimesh.creation.extrude_polygon(poly, thickness, engine="manifold")       # extrudes along +z, shape in x/y
    m.apply_translation([0, 0, -thickness / 2])
    # shape y -> world z, extrusion z -> world y
    m.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
    return m


def _stroke(points, width):
    return LineString(points).buffer(width / 2, cap_style=1, join_style=1, resolution=12)


def ball():
    r = 50.0
    s = trimesh.creation.icosphere(subdivisions=4, radius=r)
    s.apply_translation([0, 0, r])
    flat = trimesh.creation.box([2 * r, 2 * r, 2 * r])
    flat.apply_translation([0, 0, 7 + r])
    m = _boolean("intersection", s, flat)                      # a flat of ~ 31 mm across at z = 7
    # the seams: shallow grooves where three great circles meet the surface
    for axis, ang in (([1, 0, 0], 0.0), ([0, 1, 0], 0.0), ([1, 1, 0], math.pi / 2)):
        ring = trimesh.creation.torus(r, 1.1, major_sections=72, minor_sections=10) if hasattr(trimesh.creation, "torus") else None
        if ring is None:
            break
        ring.apply_transform(trimesh.transformations.rotation_matrix(ang if ang else math.pi / 2, axis))
        ring.apply_translation([0, 0, r])
        m = _boolean("difference", m, ring)
    return m


def cup():
    # the profile (radius, z) of a solid trophy cup: foot, stem with a knop, the bowl
    prof = [(0, 0), (22, 0), (22, 4), (14, 8), (6, 14), (6, 26), (10, 30), (6, 34), (6, 40), (22, 52), (30, 62), (32, 74), (32, 90), (0, 90)]
    m = trimesh.creation.revolve(np.array(prof, dtype=float), sections=72)
    ears = []
    for side in (-1, 1):
        ring = trimesh.creation.torus(13.0, 3.2, major_sections=48, minor_sections=12)
        ring.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))   # ring in the x/z plane
        ring.apply_translation([side * 33.0, 0, 70.0])
        keep = trimesh.creation.box([40, 40, 60])
        keep.apply_translation([side * 48.0, 0, 70])                                                 # the outer part only: from x = 28 outwards, inside the wall
        ears.append(_boolean("intersection", ring, keep))
    return _union([m] + ears)


def star():
    pts = []
    for i in range(10):
        a = math.pi / 2 + i * math.pi / 5
        rad = 50.0 if i % 2 == 0 else 22.0
        pts.append((rad * math.cos(a), rad * math.sin(a)))
    poly = Polygon(pts)
    body = _extrude(poly, 12.0)
    # chamfer: a smaller star on both faces makes the edges sloped
    inner = Polygon([(x * 0.7, y * 0.7) for x, y in pts])
    top = _extrude(inner, 12.0 + 4.0)
    body = _union([body, top])
    lo = body.bounds[0][2]
    body.apply_translation([0, 0, -lo])
    # a plinth under the two lower points so that it stands on a flat bottom
    plinth = trimesh.creation.box([46, 16, 8])
    plinth.apply_translation([0, 0, 3.0])
    body = _union([body, plinth])
    return _scaled_to_height(body)


def medal():
    r = 40.0
    disc = trimesh.creation.cylinder(radius=r, height=7.0, sections=96)
    disc.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
    disc.apply_translation([0, 0, r + 8.0])
    # the field is sunk 1.5 mm inside the rim on both faces
    pocket = trimesh.creation.cylinder(radius=r - 5.0, height=7.0 + 0.1, sections=96)
    pocket.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
    pocket.apply_translation([0, 0, r + 8.0])
    rimless = trimesh.creation.cylinder(radius=r - 5.0, height=7.0 - 3.0, sections=96)
    rimless.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
    rimless.apply_translation([0, 0, r + 8.0])
    body = _boolean("difference", disc, pocket)
    body = _boolean("union", body, rimless)
    # a star on the field
    pts = []
    for i in range(10):
        a = math.pi / 2 + i * math.pi / 5
        rad = 24.0 if i % 2 == 0 else 11.0
        pts.append((rad * math.cos(a), rad * math.sin(a)))
    st = _extrude(Polygon(pts), 6.5)
    st.apply_translation([0, 0, r + 8.0])
    # the ribbon eye on top
    eye = trimesh.creation.torus(7.0, 3.0, major_sections=40, minor_sections=12)
    eye.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
    eye.apply_translation([0, 0, 2 * r + 8.0 + 5.0])
    body = _union([body, st, eye])
    # the flat it stands on: the disc is cut 8 mm up from its lowest point, leaving a chord ~ 26 mm across
    body = _boolean("intersection", body, _slab(8.0, 400.0))
    return _scaled_to_height(_grounded(body))


def _slab(z0, z1):
    b = trimesh.creation.box([400, 400, z1 - z0])
    b.apply_translation([0, 0, (z0 + z1) / 2])
    return b


def _ground(poly, width_mm, slab=5.0):
    """The silhouette joined to a slab it stands on: the slab spans `width_mm` and reaches 1 mm into the silhouette."""
    lo = poly.bounds[1]
    cx = (poly.bounds[0] + poly.bounds[2]) / 2
    floor = box(cx - width_mm / 2, lo - slab + 1.0, cx + width_mm / 2, lo + 1.0)
    return unary_union([poly, floor])


def bicycle():
    wr, rim = 30.0, 5.0
    rear, front = (-42.0, wr), (42.0, wr)
    bb = (-4.0, wr - 2.0)              # bottom bracket
    seat = (-16.0, wr + 52.0)          # top of the seat tube
    head = (30.0, wr + 50.0)           # top of the head tube
    shapes = []
    for cx, cz in (rear, front):
        ring = Point(cx, cz).buffer(wr, resolution=48).difference(Point(cx, cz).buffer(wr - rim, resolution=48))
        spokes = [LineString([(cx, cz), (cx + (wr - rim / 2) * math.cos(a), cz + (wr - rim / 2) * math.sin(a))]).buffer(1.8) for a in (i * math.pi / 3 for i in range(6))]
        shapes += [ring] + spokes + [Point(cx, cz).buffer(6.0)]
    w = 5.0
    for a, b in ((rear, bb), (bb, front), (rear, seat), (seat, bb), (seat, head), (bb, head), (head, front)):
        shapes.append(_stroke([a, b], w))
    shapes.append(_stroke([seat, (seat[0] - 6, seat[1] + 5)], 6.0))                      # the saddle post
    shapes.append(_stroke([(seat[0] - 14, seat[1] + 6), (seat[0] + 6, seat[1] + 6)], 6.5))      # the saddle
    shapes.append(_stroke([head, (head[0] - 4, head[1] + 8), (head[0] - 14, head[1] + 8)], 5.0))   # the handlebar
    shapes.append(_stroke([(bb[0] - 9, bb[1] - 5), (bb[0] + 9, bb[1] + 5)], 5.0))               # the crank
    poly = unary_union(shapes)
    poly = _ground(poly, 70.0)
    m = _extrude(poly, 6.0)
    return _scaled_to_height(_grounded(m))


def runner():
    head = Point(2, 92).buffer(8.5, resolution=24)
    limbs = [
        _stroke([(0, 80), (-4, 52)], 13.0),                              # torso
        _stroke([(-1, 76), (14, 66), (26, 74)], 8.0),                    # front arm
        _stroke([(-1, 76), (-14, 68), (-24, 56)], 8.0),                  # back arm
        _stroke([(-4, 52), (14, 38), (14, 14)], 10.0),                   # front leg, planted
        _stroke([(-4, 52), (-20, 36), (-36, 40)], 10.0),                 # back leg, kicked up
    ]
    foot = _stroke([(10, 8), (26, 8)], 9.0)
    poly = unary_union([head] + limbs + [foot])
    poly = _ground(poly, 60.0)
    m = _extrude(poly, 8.0)
    return _scaled_to_height(_grounded(m))


FIGURES = {"ball": ball, "cup": cup, "star": star, "medal": medal, "bicycle": bicycle, "runner": runner}


def _finish(m):
    m.merge_vertices()
    m.update_faces(m.nondegenerate_faces())
    m.remove_unreferenced_vertices()
    trimesh.repair.fix_normals(m)
    lo, hi = m.bounds
    m.apply_translation([-(lo[0] + hi[0]) / 2, -(lo[1] + hi[1]) / 2, -lo[2]])
    return m


def preview(m, path):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    from mpl_toolkits.mplot3d.art3d import Poly3DCollection

    big = m
    if len(big.faces) > 12000:
        big = big.simplify_quadric_decimation(face_count=12000)
    tri = big.vertices[big.faces]
    light = np.array([0.4, -0.7, 0.6])
    light /= np.linalg.norm(light)
    shade = np.clip(big.face_normals @ light, 0, 1) * 0.65 + 0.35
    gold = np.array([0.89, 0.72, 0.22])
    colors = np.clip(shade[:, None] * gold[None, :], 0, 1)
    fig = plt.figure(figsize=(3, 3), dpi=100)
    ax = fig.add_axes([0, 0, 1, 1], projection="3d")
    ax.add_collection3d(Poly3DCollection(tri, facecolors=colors, edgecolors="none"))
    span = float(np.max(big.extents)) / 2 * 1.05
    c = big.bounds.mean(axis=0)
    ax.set_xlim(c[0] - span, c[0] + span)
    ax.set_ylim(c[1] - span, c[1] + span)
    ax.set_zlim(c[2] - span, c[2] + span)
    ax.set_box_aspect((1, 1, 1))
    ax.view_init(elev=14, azim=-62)
    ax.set_axis_off()
    fig.savefig(path, transparent=True)
    plt.close(fig)


def main(out):
    os.makedirs(out, exist_ok=True)
    for key, fn in FIGURES.items():
        m = _finish(fn())
        m.export(os.path.join(out, key + ".stl"))
        preview(m, os.path.join(out, key + ".png"))
        print(key, "watertight=%s" % m.is_watertight, "bodies=%d" % len(m.split(only_watertight=False)), "faces=%d" % len(m.faces), "extents=%s" % np.round(m.extents, 1), "z0=%.3f" % m.bounds[0][2])


if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), "..", "..", "resources", "trophy"))
