"""
SUPERSEDED (3 Dec 2026, docs/AX.md §8.2): the figures in resources/trophy/ are now detailed models made by the 3D generator and
scripts/trophy_gallery.py. This file is kept for its preview renderer (preview(), which that script uses) and as the record of round 1;
running it would overwrite six of the new figures with the old ones built of primitives.

The ready-made figures of the trophy tool (/tools/trophy, docs/AX.md): a ball, a cup, a star, a medal, a bicycle and a runner.
Made here from primitives (trimesh + manifold3d) because the PC that builds the repo has no OpenSCAD; the STL and the preview
PNG are committed to resources/trophy/ and the app only reads them. Run once after a change:

    python engines/python/trophy_figures.py [out_dir]

Every figure is ~100 mm high, one watertight body that stands on a flat bottom at z = 0, and nothing in it is thinner than
2.5 mm at that height (no wires: the bicycle and the runner are built of round limbs and tubes, the wheels are solid discs).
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
    from shapely.geometry.polygon import orient
    # counter-clockwise, or the extrusion comes out inside out and the union leaves torn faces (the medal's star, 2 Dec 2026)
    poly = orient(poly.buffer(0.2, join_style=1).buffer(-0.2, join_style=1).simplify(0.08), 1.0)
    m = trimesh.creation.extrude_polygon(poly, thickness, engine="manifold")       # extrudes along +z, shape in x/y
    m.apply_translation([0, 0, -thickness / 2])
    # shape y -> world z, extrusion z -> world y
    m.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
    return m


def _stroke(points, width):
    return LineString(points).buffer(width / 2, cap_style=1, join_style=1, resolution=12)


def ball():
    r = 53.5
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
    return _scaled_to_height(_union([m] + ears))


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
    # raised 1.2 mm over the sunk field on each side and a hair under the rim: no face of it lies in a face of the disc
    st = _extrude(Polygon(pts), 6.4)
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


def _rod(a, b, r, sections=24):
    """A round bar (a capsule) from point a to point b, radius r: the limbs of the runner, the tubes of the bicycle. Nothing in it is thinner than 2 r."""
    a, b = np.asarray(a, dtype=float), np.asarray(b, dtype=float)
    d = b - a
    length = float(np.linalg.norm(d))
    m = trimesh.creation.capsule(height=max(length, 1e-3), radius=r, count=[sections // 2, sections])
    m.apply_translation([0, 0, length / 2])                  # from z = 0 to z = length (the caps stick out by r each side)
    m.apply_transform(trimesh.geometry.align_vectors([0, 0, 1], d / max(length, 1e-9)))
    m.apply_translation(a)
    return m


def _ball(c, r):
    m = trimesh.creation.icosphere(subdivisions=3, radius=r)
    m.apply_translation(c)
    return m


def bicycle():
    """A solid little bicycle: tyres of 7 mm on solid wheel discs of 4.5 mm (no spokes: at 80 mm they would be under 2 mm), round tubes of 5-6 mm, a saddle and handlebars with volume (x, z in the plane, y the width)."""
    wr, tyre = 30.0, 3.6
    rear, front = (-42.0, 0.0, wr), (42.0, 0.0, wr)
    bb = (-4.0, 0.0, wr - 2.0)
    seat = (-16.0, 0.0, wr + 50.0)
    head = (30.0, 0.0, wr + 48.0)
    parts = []
    for cx, _, cz in (rear, front):
        ring = trimesh.creation.torus(wr, tyre, major_sections=64, minor_sections=14)
        ring.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
        ring.apply_translation([cx, 0, cz])
        # a solid disc fills the wheel (a disc of 4.5 mm is 3 mm at the smallest trophy; spokes would be wires)
        disc = trimesh.creation.cylinder(radius=wr - 1.0, height=4.5, sections=96)
        disc.apply_transform(trimesh.transformations.rotation_matrix(math.pi / 2, [1, 0, 0]))
        disc.apply_translation([cx, 0, cz])
        parts += [ring, disc, _ball([cx, 0, cz], 6.5)]
    for a_, b_, r in ((rear, bb, 2.8), (bb, front, 2.6), (rear, seat, 2.8), (seat, bb, 3.0), (seat, head, 2.8), (bb, head, 3.0), (head, front, 2.6)):
        parts.append(_rod(a_, b_, r))
    parts.append(_rod(seat, (seat[0] - 5, 0, seat[2] + 6), 2.8))                                   # the saddle post
    saddle = trimesh.creation.icosphere(subdivisions=3, radius=1.0)
    saddle.apply_scale([13.0, 5.5, 3.6])
    saddle.apply_translation([seat[0] - 5, 0, seat[2] + 9])
    parts.append(saddle)
    parts.append(_rod(head, (head[0] - 4, 0, head[2] + 9), 2.6))                                   # the stem
    parts.append(_rod((head[0] - 4, -15, head[2] + 9), (head[0] - 4, 15, head[2] + 9), 2.6))       # the handlebars
    parts.append(_rod((bb[0] - 9, -8, bb[2] - 5), (bb[0] + 9, 8, bb[2] + 5), 2.4))                  # the crank and the pedals
    parts.append(_rod((bb[0] - 9, -8, bb[2] - 5), (bb[0] - 9, -16, bb[2] - 5), 2.8))
    parts.append(_rod((bb[0] + 9, 8, bb[2] + 5), (bb[0] + 9, 16, bb[2] + 5), 2.8))
    body = _union(parts)
    # the flat it stands on: the tyres are cut 3.5 mm up from their lowest point
    lo = body.bounds[0][2]
    body = _boolean("intersection", body, _slab(lo + 3.5, 400.0))
    return _scaled_to_height(_grounded(body))


def runner():
    """A running figure with round limbs: a chest, a head, arms and legs of 8-11 mm, one foot planted flat and the other kicked back."""
    hip, chest, neck = (-4, 0, 52), (0, 0, 78), (2, 0, 88)
    parts = [_rod(hip, chest, 8.5), _ball((2, 0, 94), 8.5), _rod(chest, neck, 4.5)]
    shoulder_f, shoulder_b = (1, 7, 79), (1, -7, 79)
    parts += [_rod(shoulder_f, (15, 8, 66), 4.6), _rod((15, 8, 66), (29, 7, 76), 4.2), _ball((30, 7, 77), 4.8)]        # the front arm, bent up
    parts += [_rod(shoulder_b, (-13, -8, 68), 4.6), _rod((-13, -8, 68), (-26, -7, 56), 4.2), _ball((-27, -7, 55), 4.8)]  # the back arm
    parts += [_rod((-3, 5, 52), (14, 5, 36), 6.0), _rod((14, 5, 36), (14, 5, 12), 5.2)]                                # the front leg, planted
    parts += [_rod((-5, -5, 52), (-20, -5, 36), 6.0), _rod((-20, -5, 36), (-38, -5, 42), 5.2), _ball((-39, -5, 43), 5.6)]   # the back leg, kicked up
    foot = trimesh.creation.box([24.0, 12.0, 8.0])
    foot.apply_translation([19.0, 5.0, 8.0])
    parts.append(foot)
    body = _union(parts)
    # the planted foot is flat on the bed: the sole is cut at its lowest point
    lo = float(body.bounds[0][2])
    body = _boolean("intersection", body, _slab(lo + 0.0, 400.0))
    return _scaled_to_height(_grounded(body))


FIGURES = {"ball": ball, "cup": cup, "star": star, "medal": medal, "bicycle": bicycle, "runner": runner}


def _finish(m):
    m.merge_vertices()
    m.update_faces(m.nondegenerate_faces())
    m.remove_unreferenced_vertices()
    trimesh.repair.fill_holes(m)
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
    # matplotlib sorts whole triangles by depth: a long sliver of a flat field drawn over a small raised star tears the picture
    # (the medal, 2 Dec 2026); short edges keep the sort honest. The model itself is untouched (the app's viewer has a depth buffer)
    try:
        v, f = trimesh.remesh.subdivide_to_size(big.vertices, big.faces, max_edge=5.0)
        big = trimesh.Trimesh(v, f, process=False)
    except Exception:  # noqa: BLE001 - the picture only
        pass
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
        # every face looks outwards (a boolean may leave a flipped patch, which draws as a torn field)
        m.merge_vertices()
        trimesh.repair.fix_normals(m)
        m.export(os.path.join(out, key + ".stl"))
        preview(m, os.path.join(out, key + ".png"))
        print(key, "watertight=%s" % m.is_watertight, "bodies=%d" % len(m.split(only_watertight=False)), "faces=%d" % len(m.faces), "extents=%s" % np.round(m.extents, 1), "z0=%.3f" % m.bounds[0][2])


if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), "..", "..", "resources", "trophy"))
