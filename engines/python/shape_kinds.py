"""
Things cut out of a picture or a name for param_tool.py: pendant, keychain, earrings, Christmas ornament, fridge magnet,
coaster.
One builder; the product says what is added to the shape (an eyelet, a pocket for a magnet, grooves underneath…).

The picture comes in the colours of the farm's filaments (shape2d.colors). Two ways to print them:

  raised (default)  every colour lies one step higher than the one under it. Each layer of the print is one single
                    filament, so the colours are changed by height: any printer does it with a filament swap, the farm
                    with a tool change at a layer. notes.color_changes says where.
  flush             the colours are inlaid level with the top. Several filaments share a layer: only a printer that
                    changes filament by itself prints that (notes.multi_material).

Parts: `body` (the plate, with the eyelet), `color_<n>` (n = the colour's number in the list shown to the visitor),
`rim` (a raised border in its own colour). Everything lies flat on the bed, face up.

The gingerbread is the same thing the other way round: the shape is ours (a man, a heart, a star, a tree), icing is
piped on it and the visitor's name goes across it. Dough and icing: two colours one on another, one filament change.

The cookie takes a picture or a silhouette as its dough and the strokes the visitor draws on it in the preview as
icing: one part `icing_<n>` for every filament drawn with, stacked like the colours of a picture.

The badge is a topper for a retractable badge reel: the picture, the wearer's name under it in one of the picture's
colours, and a shallow pocket in the back for the reel's sticky dot.

The straw topper carries a clip for a drinking straw on its outline, the opener a tongue that lifts the tab of a can;
both sit where the visitor drags them, like the eyelet. Neither is in the catalogue until one of each was printed.
A straw topper may also lie along the straw (`text_dir` "along"): its name is turned to run up the straw, a clip of
15 mm sits in the middle of the side that touches it, and a strip of the plate runs that whole side (docs/P.md,
"Brčko"). Nothing of the plate or the letters reaches into the straw's way through the clip.

The bag_charm is glued on a bag with holes: a pocket in its back takes the pin that comes through the hole from inside.

The qr_keychain is a key ring with a QR code on its back: the code is flush in the first layers, flat on the bed, in the
plate's own colour and one more (`qr`: the light ground of a dark plate, the dark modules of a light one); the logo stands
on the front, its colours one on another. Only the first layers hold two filaments, above them one a layer.

The medallion is a round or star plate with an eyelet and, next to it on the bed, the open links of its chain; or, instead of
both (`hang` = ribbon), a flat loop on top of it with a slot for a ribbon.

The photo_organizer is the same dish grown tall: walls along the outline of the picture, and inside them a grid of
dividers, a block with round holes, or one open pocket.

The tray is a little dish in the shape of the picture: a floor, a wall round it, and the picture cut into the floor
(one colour), inlaid in it in colours (a multi-material print) or left out.
"""
import math

import decor
import shape2d as S

PRODUCTS = ("charm", "keychain", "earrings", "ornament", "magnet", "coaster", "gingerbread", "name_letter", "cookie", "topper", "tray", "badge", "medallion", "photo_organizer", "bag_charm", "straw", "opener", "qr_keychain")

# the widest range any product allows; each product's own limits are ParametricGenerator::FIELDS
LIMITS = {
    "width": (10, 250), "height": (6, 250), "wall": (1.2, 3), "thickness": (1.2, 15), "frame": (0, 10), "relief": (0.2, 2), "colors_n": (1, 8), "bg_strength": (0, 100), "smooth": (0, 1),
    "contrast": (50, 150), "brightness": (50, 150), "saturation": (0, 200), "eye_pos": (0, 100), "eye_hole": (1.5, 8), "eye_wall": (1.2, 4),
    "mag_d": (4, 30), "mag_h": (0.4, 6), "mag_gap": (0, 0.4), "text_size": (30, 150), "text_y": (-60, 60), "spike": (30, 100), "spikes": (1, 2), "links": (0, 80), "ribbon_w": (10, 40), "depth": (0.4, 1.0), "motif_size": (20, 95), "cell": (20, 80), "hole_d": (8, 40), "bag_hole": (6, 20), "bag_wall": (1, 10), "straw_d": (5, 14),
}
BODIES = {"charm": ("image", "circle", "oval", "rect", "heart", "hex", "star"), "keychain": ("rect", "image", "circle"), "earrings": ("image", "circle"), "ornament": ("image", "circle", "star"),
          "magnet": ("image", "circle", "rect"), "coaster": ("circle", "square", "hex"), "gingerbread": ("image",), "name_letter": ("image",), "cookie": ("image", "circle"), "topper": ("image",), "tray": ("image", "circle"), "badge": ("image", "circle", "rect"), "medallion": ("circle", "star", "hex", "shield", "octagon", "rosette", "heart"), "photo_organizer": ("image", "circle"), "bag_charm": ("image", "circle", "rect"), "straw": ("image", "circle"), "opener": ("image", "circle", "rect"), "qr_keychain": ("tag", "square")}
MOUNTS = ("glue", "press", "through", "none")
TEXT_DIRS = ("across", "along")    # a straw topper: its name across the clip, or along the straw with the clip along it
CLIP_MIN = 14.0              # the clip of a straw topper at one point of its outline
CLIP_ARM = 12.0              # how far the plate may reach out to the clip: longer is ugly and weak
CLIP_ALONG = 15.0            # along the straw: the same clip, as long whatever the name, in the middle of its side
OVAL = 0.7                  # an oval's height to its width: a fixed proportion, the name or picture is sized to it
FLUSH_DOWN = ("charm", "keychain", "earrings", "ornament", "magnet", "coaster", "badge", "bag_charm")     # flat plates whose flush colours print face down (ParametricGenerator::FLUSH_DOWN)
EYE_AT = ("top", "free")    # where the eyelet goes: on top above the plate's centre of mass, or `eye_pos` round the outline (absent = free, as every design made before)
EYE_SUNK = 1.0              # how far the hole of an eyelet reaches into the plate: its whole wall lies inside the outline
POCKET_CLOSE = 0.1          # slits in the pocket of a face-down picture narrower than twice this are not left standing
INLAY = 0.6                 # how deep inlaid colours go: three layers, nothing of the plate shows through
EYE_RING = 0.85             # the width of the coloured ring round the eyelet of a qr_keychain: two lines of a 0.4 nozzle
QR_EDGE = 1.6               # the plate left round the ground of the code on the back of a qr_keychain (ParametricGenerator::QR_EDGE)
GAP = 6.0                   # between the two earrings on the bed
DECORATED = ("medallion", "keychain", "ornament", "coaster", "charm")     # products whose faces take decorations (decor.py, ParametricGenerator::DECOR)
PLAIN_RECT = 0.45           # a bare rectangular plate (no name, no picture, only decorations): its height to its width


def _num(Invalid, p, key, default):
    lo, hi = LIMITS[key]
    try:
        v = float(p.get(key, default))
    except (TypeError, ValueError):
        raise Invalid("not_a_number", key)
    if math.isnan(v) or v < lo or v > hi:
        raise Invalid("out_of_range", "%s %s-%s" % (key, lo, hi))
    return v


def _code(p, part):
    """The visitor's own filament for a part: (code, hex) or None."""
    c = (p.get("part_colors") or {}).get(part)
    if isinstance(c, dict) and c.get("code"):
        return str(c["code"]), str(c.get("hex") or "")
    return None


def _light(hx):
    lab = S.hex_lab(hx)
    return float(lab[0]) if lab is not None else 50.0


def _star(M, R, r):
    pts = []
    for i in range(10):
        a = math.pi / 2 + i * math.pi / 5
        rad = R if i % 2 == 0 else r
        pts.append((rad * math.cos(a), rad * math.sin(a)))
    star = M.CrossSection([pts]).offset(-1.2, M.JoinType.Round, 2.0, 24).offset(1.2, M.JoinType.Round, 2.0, 24)      # tips a finger does not mind
    x0, _, x1, _ = star.bounds()
    return star.scale([2 * R / (x1 - x0)] * 2)               # as wide as asked, rounding included


def _shape(M, body, D):
    """A geometric body centred on the origin and the radius of the circle that fits inside it."""
    C, J = M.CrossSection, M.JoinType.Round
    if body == "circle":
        return C.circle(D / 2, 160), D / 2
    if body == "oval":
        return C.circle(1.0, 160).scale([D / 2, OVAL * D / 2]), OVAL * D / 2
    if body == "hex":
        return C.circle(D / 2, 6).rotate(30), D / 2 * math.cos(math.pi / 6)
    if body == "octagon":
        return C.circle(D / 2 / math.cos(math.pi / 8), 8).rotate(22.5), D / 2       # flat on top, as wide as asked across the flats
    if body == "star":
        R, r = D / 2, 0.55 * D / 2
        return _star(M, R, r), R * r * math.sin(math.pi / 5) / math.sqrt(R * R + r * r - 2 * R * r * math.cos(math.pi / 5)) - 0.6
    if body == "rosette":
        # a disc with a scalloped edge: eighteen little bumps round it, the picture inside the plain disc
        s = 0.07 * D
        base = D / 2 - s
        bumps = [C.circle(s, 32).translate([base * math.cos(2 * math.pi * i / 18), base * math.sin(2 * math.pi * i / 18)]) for i in range(18)]
        return C.compose([C.circle(base, 160)] + bumps).offset(0.01, J, 2.0, 16), base - 0.3 * s
    if body in ("heart", "shield"):
        if body == "heart":
            # two lobes and a point, as wide as asked
            a = 1.0
            lobe = C.circle(a, 96)
            tip = C.square([0.02, 0.02]).translate([-0.01, -2.35 * a])
            shape = (lobe.translate([-0.85 * a, 0]) + tip).hull() + (lobe.translate([0.85 * a, 0]) + tip).hull()
        else:
            # flat on top with rounded corners, straight sides to the middle, then curving in to a point
            pts = [(-1.0, 0.0), (-1.0, 1.0), (1.0, 1.0), (1.0, 0.0)]
            pts += [(math.cos(0.5 * math.pi * i / 24), -1.3 * math.sin(0.5 * math.pi * i / 24)) for i in range(1, 25)]
            pts += [(-math.cos(0.5 * math.pi * i / 24), -1.3 * math.sin(0.5 * math.pi * i / 24)) for i in range(24, 0, -1)]
            shape = C([pts[::-1]]).offset(-0.08, J, 2.0, 24).offset(0.08, J, 2.0, 24)      # counter-clockwise: the points run clockwise
        x0, y0, x1, y1 = shape.bounds()
        shape = shape.scale([D / (x1 - x0)] * 2)
        x0, y0, x1, y1 = shape.bounds()
        shape = shape.translate([-(x0 + x1) / 2, -(y0 + y1) / 2])
        # the picture goes where the biggest disc fits: the shape is moved so that its centre is the origin
        cx, cy, room = _roomiest(M, shape, 1e9)         # asks for more room than there is: the biggest disc, not the middle
        return shape.translate([-cx, -cy]), room
    if body == "tag":
        return S.rounded_rect(M, D, D, 0.17 * D).translate([-D / 2, -D / 2]), D / 2     # a key ring tag: a square with round corners
    return S.rounded_rect(M, D, D, min(8.0, D / 10)).translate([-D / 2, -D / 2]), D / 2     # square


def _qr_color(p, body, hexes):
    """
    The second colour of the code on the back, beside the plate's: the visitor's own, else the one of the logo's colours that
    stands out enough (it costs no filament), else the spool that stands out most. Returns ((code, hex), contrast).
    """
    from creative_kinds import _hex_rgb, _lightness
    lum = lambda hx: _lightness(_hex_rgb(hx) or (0.5, 0.5, 0.5))       # noqa: E731
    ratio = lambda hx: (max(lum(hx), lum(body[1])) + 0.05) / (min(lum(hx), lum(body[1])) + 0.05)      # noqa: E731
    own = _code(p, "qr")
    if own:
        return own, ratio(own[1])
    best = max(hexes, key=lambda c: ratio(c[1]), default=None)
    if best is None or ratio(best[1]) < 4.5:
        best = max([(c, h) for c, h in (p.get("palette") or [])] + [("#ffffff", "#ffffff"), ("#111111", "#111111")], key=lambda c: ratio(c[1]))
    return best, ratio(best[1])


def _filled(M, cs, smallest):
    """The outline without its small holes: a hole a nozzle cannot go round only weakens the plate."""
    import numpy as np
    keep = []
    for poly in cs.to_polygons():
        pts = np.asarray(poly, dtype=np.float64)
        area = 0.5 * float(np.sum(pts[:, 0] * np.roll(pts[:, 1], -1) - np.roll(pts[:, 0], -1) * pts[:, 1]))
        if area > 0 or -area >= smallest:
            keep.append(pts)
    return M.CrossSection(keep, M.FillRule.EvenOdd) if keep else cs


def _roomiest(M, cs, need):
    """Where a disc of the given radius has the most room inside an outline: (x, y, the room there)."""
    import numpy as np
    from PIL import Image, ImageDraw
    from scipy import ndimage
    x0, y0, x1, y1 = cs.bounds()
    cell = max(0.25, max(x1 - x0, y1 - y0) / 400)
    size = (int((x1 - x0) / cell) + 3, int((y1 - y0) / cell) + 3)
    img = Image.new("1", size, 0)
    draw = ImageDraw.Draw(img)
    for poly in cs.to_polygons():
        pts = [((float(x) - x0) / cell + 1, (float(y) - y0) / cell + 1) for x, y in poly]
        area = sum(pts[i][0] * pts[(i + 1) % len(pts)][1] - pts[(i + 1) % len(pts)][0] * pts[i][1] for i in range(len(pts)))
        draw.polygon(pts, fill=1 if area > 0 else 0)
    inside = ndimage.distance_transform_edt(np.asarray(img, dtype=bool)) * cell
    # the middle of the shape when it has the room: a magnet off-centre makes the picture hang askew
    cy, cx = [int(round(v)) for v in ndimage.center_of_mass(inside > 0)]
    if 0 <= cy < inside.shape[0] and 0 <= cx < inside.shape[1] and inside[cy, cx] >= need:
        iy, ix = cy, cx
    else:
        iy, ix = np.unravel_index(int(np.argmax(inside)), inside.shape)
    return x0 + (ix - 1) * cell, y0 + (iy - 1) * cell, float(inside[iy, ix])


def _caption(M, p, layers, info, text, body_kind, fit_d, warn, plate=None):
    """
    A name under the picture (badge). The letters join one of the picture's own colours, the one that reads best on the
    plate, so the name costs no filament and no change of its own. Returns the layers and the info with the name in them.
    """
    C, J = M.CrossSection, M.JoinType.Round
    aw, ah = info["size"]
    art, tinfo = S.text(M, [text], p.get("font"), 10)
    w0, h0 = S.size(art)
    k = min(aw / w0, 0.16 * ah / 10, 0.7)                      # as wide as the picture at most, and never the main thing: capitals of 7 mm or less
    if 10 * k < 3.0:
        warn.append("name_small")
    art = S.fit(art, width_mm=w0 * k)
    tx0, ty0, tx1, ty1 = art.bounds()
    tw, th, m = tx1 - tx0, ty1 - ty0, 1.2
    left = aw / 2 - tw / 2
    # the lowest point of the picture above the name: the name hangs there, not under the whole picture's box
    sil = info["silhouette"]
    over = sil ^ C.square([tw + 2 * m, ah + 2]).translate([left - m, -1])
    foot = 0.0 if over.is_empty() else over.bounds()[1]
    top = foot - 1.0
    art = art.translate([left - tx0, top - ty1])
    pad = S.rounded_rect(M, tw + 2 * m, th + m + 1.5, min(2.0, (th + 2 * m) / 3)).translate([left - m, top - th - m])
    # the name takes the colour furthest in lightness from the plate (the plate is the picture's lowest colour unless
    # the picture is a motif on a round or square plate, which gets a filament of its own: there the darkest reads best)
    # `plate`: the colour of the plate when the visitor chose it
    if plate:
        at = max(range(len(layers)), key=lambda i: abs(_light(layers[i]["hex"]) - _light(plate)))
    elif (body_kind == "image" or info["background"] == "kept") and len(layers) > 1:
        base = _light(layers[0]["hex"])
        at = max(range(1, len(layers)), key=lambda i: abs(_light(layers[i]["hex"]) - base))
    else:
        at = min(range(len(layers)), key=lambda i: _light(layers[i]["hex"]))
    for i, layer in enumerate(layers):
        if i <= at:
            layer["stack"] = layer["stack"] + art               # the colours under the name carry it
    layers[at]["own"] = layers[at]["own"] + art
    sil = sil + pad
    dx, dy = max(0.0, m - left), max(0.0, -(top - th - m))
    width, height = max(aw, left + tw + m) + dx, ah + dy
    scale = min(1.0, fit_d / math.hypot(width, height)) if fit_d else 1.0      # in a round body the two together must fit
    move = lambda cs: cs.translate([dx, dy]).scale([scale, scale])            # noqa: E731
    for layer in layers:
        layer["own"], layer["stack"] = move(layer["own"]), move(layer["stack"])
    info = dict(info, silhouette=move(sil), size=[width * scale, height * scale], missing_chars=tinfo.get("missing_chars", []),
                caption={"index": layers[at]["index"], "height": round(10 * k * scale, 1)})
    return layers, info


# a chain link: long, wide, the bar, and how far apart the round tips of its gap are. The neighbour's bar (4 mm) goes
# through 0.4 mm only when the link opens 3.6 mm in its plane: about 28 N by hand and 1.8 % strain at the far side, under
# what PLA takes (docs/P.md §8d). With 3.6 mm between flat ends (round 3) the chain came apart by itself, with 1.6 mm
# between round ends (round 4) still too easily.
LINK = (30.0, 18.0, 4.0, 0.4)
CHAIN_BED = 220.0                # the medal and its chain are one plate of the smallest bed of the farm's printers
LINK_HEIGHT = 4.0                # 20 layers of 0.2, 10 under the bar's axis and 10 over it; the flats come out 1.66 mm
LINK_OVERHANG = 45.0             # the steepest the underside of a link leans out, from the vertical: prints without supports
LINK_SLICES = 16                 # points up each side of the round bar's profile
MEDAL_ROUND = 1.0                # a medal's outline is rounded by this much at its top and its bottom
# the loop of a medal on a ribbon: the slot as wide as the ribbon and a little more, high enough for a ribbon of 1 mm folded in
# half; the bar over it and the sides beside it; how far the slot stands off the outline; the shoulders into the medal
RIBBON_SLACK, RIBBON_SLOT, RIBBON_BAR, RIBBON_SIDE, RIBBON_CORNER, RIBBON_OFF = 1.0, 3.0, 3.0, 4.0, 2.0, 1.5
RIBBON_ARM, RIBBON_INTO = 3.0, 12.0
MEDAL_STEPS = 10                 # slabs of each rounded edge: a tenth of a millimetre, finer than a layer


def _link_profile(bar):
    """
    The bar of a link seen across, the same above its axis as under it: a circle of `bar` whose underside runs in two
    straight slopes LINK_OVERHANG from the vertical down to a flat on the bed (a round bar would start in mid-air), and
    whose top runs up the same way to a flat as wide (a full round ends in thin strips of the last layers that do not
    hold, Roman's print of 22 Oct 2026). LINK_HEIGHT tall. Returns (height, the half-width at a height, the height of
    the circle's centre, how high the slopes reach from the bed and down from the top).
    """
    r, a = bar / 2, math.radians(LINK_OVERHANG)
    height = LINK_HEIGHT
    centre = height / 2
    drop = centre - r * math.sin(a)                          # where the slope leaves the circle, from the bed
    flat = r * math.cos(a) - drop * math.tan(a)              # half the flat

    def half(z):
        z = min(z, height - z)                               # the top mirrors the bottom
        if z <= drop:
            return flat + z * math.tan(a)
        dz = z - centre
        return math.sqrt(max(r * r - dz * dz, 0.0))

    return height, half, centre, drop


def _link(M):
    """
    One open link: an oval ring with a gap in the middle of one long side, where a chain under load does not pull. The
    bar is round (_link_profile): soft in the hand, and it prints lying on the bed without supports. Both ends of the
    gap are round, the bar's profile turned round its end (a half ball on the same slopes underneath), `tips` apart:
    much less than the bar, so the neighbour clicks in and stays.
    """
    import numpy as np
    C = M.CrossSection
    long, wide, bar, tips = LINK
    gap = tips + bar                                         # the cut; each round end reaches half a bar back into it
    height, half, _, drop = _link_profile(bar)
    mid = wide / 2 - bar / 2                                 # the radius of the line the bar runs along, at the round ends
    zs = [0.0] + [drop + (height - 2 * drop) * i / LINK_SLICES for i in range(LINK_SLICES + 1)] + [height]
    right = [(half(z), z) for z in zs]
    profile = [(x, z) for x, z in right] + [(-x, z) for x, z in reversed(right)]
    # the round ends: the profile turned half a circle round the end's centre
    ring = C([[(mid + x, z) for x, z in profile]])
    end = M.Manifold.revolve(ring, 24, 180.0)
    ends = end.rotate([0, 0, -90]).translate([long - wide / 2, wide / 2, 0]) + end.rotate([0, 0, 90]).translate([wide / 2, wide / 2, 0])
    # the straight sides: the profile drawn out along x
    side = C([profile]).extrude(long - wide + 0.02)
    to_x = np.array([[0.0, 0.0, 1.0, 0.0], [1.0, 0.0, 0.0, 0.0], [0.0, 1.0, 0.0, 0.0]])
    sides = [side.transform(to_x).translate([wide / 2 - 0.01, wide / 2 + s * mid, 0]) for s in (-1, 1)]
    link = _fused(M, [ends] + sides)
    cut = M.Manifold.cube([gap, bar + 2, height + 2]).translate([long / 2 - gap / 2, wide - bar - 1, -1])
    cap = M.Manifold.revolve(C([[(0.0, 0.0)] + right + [(0.0, height)]]), 24, 360.0)      # its back half lies in the bar
    return link - cut + cap.translate([long / 2 - gap / 2, wide - bar / 2, 0]) + cap.translate([long / 2 + gap / 2, wide - bar / 2, 0])


def _soft_plate(M, outline, t, r):
    """
    A medal's plate with its outline rounded by r: at the top a quarter round, at the bottom as a link stands on the bed
    (_link_profile): round down to where it leans out LINK_OVERHANG, then straight at that slope to the bed, so it
    prints without supports. In slabs of a tenth of a millimetre; the hole of the eyelet is rounded the same way.
    """
    J = M.JoinType.Round
    a = math.radians(LINK_OVERHANG)
    z45 = r * (1 - math.sin(a))                              # where the round leans out as far as a print allows

    def inset(z):
        if z < z45:
            return r * (1 - math.cos(a)) + (z45 - z) * math.tan(a)
        if z < r:
            return r - math.sqrt(max(r * r - (r - z) ** 2, 0.0))
        if z > t - r:
            return r - math.sqrt(max(r * r - (z - t + r) ** 2, 0.0))
        return 0.0

    dz = r / MEDAL_STEPS
    solid = outline.extrude(t - 2 * r + 0.02).translate([0, 0, r - 0.01])
    for i in range(MEDAL_STEPS):
        for z0 in (i * dz, t - r + i * dz):
            ring = outline.offset(-inset(z0 + dz / 2), J, 2.0, 32)
            if not ring.is_empty():
                solid = solid + ring.extrude(dz + 0.01).translate([0, 0, z0 - (0.01 if z0 > 0 else 0.0)])
    return solid


def _fused(M, solids):
    """Overlapping solids as one (compose only lays disjoint ones side by side)."""
    out = solids[0]
    for s in solids[1:]:
        out = out + s
    return out


def _ribbon_loop(C, outline, ribbon_w):
    """
    The loop of a medal on a ribbon, straight above its middle: returns the tab with its shoulders, the slot, and its note.
    The slot stands over the highest point under the tab, so a heart's lobes beside its cleft keep their motif and rim. The
    shoulders run from under the slot to a band inside the outline, wider than the tab where the medal is wide enough (a
    hull, no sharp corner where a pull on the ribbon would crack it), and below the outline on the axis (a heart's cleft
    stays no window). A star's tip is narrower than the tab at any depth: the shoulders narrow into it.
    """
    x0, y0, x1, y1 = outline.bounds()
    mid = (x0 + x1) / 2
    slot_w = ribbon_w + RIBBON_SLACK
    tab_w = slot_w + 2 * RIBBON_SIDE
    across = lambda x, w: C.square([w, y1 - y0 + 2]).translate([x - w / 2, y0 - 1])     # noqa: E731
    top = (outline ^ across(mid, tab_w)).bounds()[3]
    axis = (outline ^ across(mid, 0.4)).bounds()[3]
    slot_y = top + RIBBON_OFF
    up = slot_y + RIBBON_SLOT + RIBBON_BAR

    def half_at(y):
        cx0, _, cx1, _ = (outline ^ C.square([x1 - x0 + 2, 0.2]).translate([x0 - 1, y])).bounds()
        return min(mid - cx0, cx1 - mid)

    want = tab_w / 2 + RIBBON_ARM
    level = top - RIBBON_INTO
    for i in range(1, int(RIBBON_INTO / 0.5) + 1):
        if half_at(top - i * 0.5) >= want + 0.5:
            level = top - i * 0.5
            break
    level = min(level, axis - 1.0)
    half = max(min(half_at(level) - 0.5, want), 0.5)         # the band's ends inside the outline: no sliver along it
    edge = C.square([tab_w, 0.05]).translate([mid - tab_w / 2, slot_y])
    r = RIBBON_CORNER
    tab = (edge + C.circle(r, 32).translate([mid - tab_w / 2 + r, up - r]) + C.circle(r, 32).translate([mid + tab_w / 2 - r, up - r])).hull()
    shoulders = (edge + C.square([2 * half, 0.05]).translate([mid - half, level])).hull()
    c = 0.8                                                  # the slot's corners: round, nothing for a crack to start from
    corners = [C.circle(c, 16).translate([mid + sx * (slot_w / 2 - c), slot_y + sy]) for sx in (-1, 1) for sy in (c, RIBBON_SLOT - c)]
    slot = (corners[0] + corners[1] + corners[2] + corners[3]).hull()
    return tab + shoulders, slot, {"w": round(ribbon_w, 1), "slot": [round(slot_w, 1), RIBBON_SLOT], "bar": RIBBON_BAR, "tab": round(tab_w, 1), "x": round(mid, 2), "y": round(slot_y + RIBBON_SLOT / 2, 2)}


def _chain(M, count, medal_w, medal_h):
    """
    The links laid round a medal whose corner is at the origin: first beside it, as high as it reaches, then in rows
    above it, all inside a bed of CHAIN_BED. Links that do not fit are left out (the tool says how many fit).
    Returns (solid, width and depth of the plate with the medal, how many links are on it) or None.
    """
    long, wide, _, _ = LINK
    if count < 1:
        return None
    one = _link(M)
    step_x, step_y = long + 3.0, wide + 3.0
    row = int((CHAIN_BED + 3.0) // step_x)
    beside = (max(0, int((CHAIN_BED - medal_w - 4.0 + 3.0) // step_x)), max(0, int((medal_h + 3.0) // step_y)))      # columns, rows next to the medal
    spots = [(medal_w + 4.0 + c * step_x, r * step_y) for r in range(beside[1]) for c in range(beside[0])]
    above = max(0, int((CHAIN_BED - medal_h - 4.0 - wide) // step_y) + 1)
    spots += [((i % row) * step_x, medal_h + 4.0 + (i // row) * step_y) for i in range(above * row)]
    spots = spots[:count]
    if not spots:
        return None
    return (M.Manifold.compose([one.translate([x, y, 0]) for x, y in spots]),
            max([medal_w] + [x + long for x, _ in spots]), max([medal_h] + [y + wide for _, y in spots]), len(spots))


INSIDES = ("grid", "holes", "open")


def _inside(M, Invalid, p, inner, wall, floor, rise, cell, hole_d):
    """
    What divides a tall dish into an organizer: walls in a grid with cells of about `cell` (pencils, make-up), or a
    solid block with round holes of `hole_d` in a honeycomb (toothbrushes), or nothing (one pocket).
    Returns (the solid to add, or None; what it makes: {"kind", "count"}).
    """
    C, J = M.CrossSection, M.JoinType.Round
    kind = p.get("inside", INSIDES[0])
    if kind not in INSIDES:
        raise Invalid("bad_choice", "inside")
    if kind == "open":
        return None, {"kind": kind, "count": 1}
    x0, y0, x1, y1 = inner.bounds()
    if kind == "grid":
        bars = C()
        for lo, hi, across in ((x0, x1, False), (y0, y1, True)):
            cells = max(1, int(round((hi - lo) / cell)))
            for i in range(1, cells):
                at = lo + i * (hi - lo) / cells - wall / 2
                bars = bars + (C.square([x1 - x0 + 2, wall]).translate([x0 - 1, at]) if across else C.square([wall, y1 - y0 + 2]).translate([at, y0 - 1]))
        count = len([c for c in (inner - bars).decompose() if c.area() > 60.0])      # a sliver in a corner is no compartment
        if bars.is_empty():
            return None, {"kind": kind, "count": 1}
        # the dividers reach a little into the wall, so they are one body with it
        return (bars ^ inner.offset(0.3, J, 2.0, 16)).extrude(rise - floor).translate([0, 0, floor]), {"kind": kind, "count": count}
    pitch = hole_d + max(wall, 1.6)
    zone = inner.offset(-(hole_d / 2 + 0.4), J, 2.0, 16)
    cx, cy = (x0 + x1) / 2, (y0 + y1) / 2
    spots = []
    rows = int((y1 - y0) / (pitch * 0.866)) + 2
    cols = int((x1 - x0) / pitch) + 2
    for r in range(-rows, rows + 1):
        for c in range(-cols, cols + 1):
            x, y = cx + (c + (0.5 if r % 2 else 0.0)) * pitch, cy + r * pitch * 0.866
            if not zone.is_empty() and not (C.square([0.2, 0.2]).translate([x - 0.1, y - 0.1]) ^ zone).is_empty():
                spots.append((x, y))
    if not spots:
        raise Invalid("shape_too_small")
    drill = M.Manifold.cylinder(rise - floor + 1, hole_d / 2, hole_d / 2, 64)
    block = inner.offset(0.3, J, 2.0, 16).extrude(rise - floor).translate([0, 0, floor])
    return block - M.Manifold.compose([drill.translate([x, y, floor]) for x, y in spots]), {"kind": kind, "count": len(spots)}


def _placed(M, solid, px, py, nx, ny, box):
    """
    A solid built in its own frame (u away from the shape, v up from the bed, w along the outline) set on the outline at
    (px, py) where the way out is (nx, ny). `box` is its footprint there as (u0, u1, w0, w1). Returns (solid, footprint).
    """
    import numpy as np
    tx, ty = ny, -nx
    placed = solid.transform(np.array([[nx, 0.0, tx, px], [ny, 0.0, ty, py], [0.0, 1.0, 0.0, 0.0]]))
    u0, u1, w0, w1 = box
    corners = [(px + nx * u + tx * w, py + ny * u + ty * w) for u, w in ((u0, w0), (u1, w0), (u1, w1), (u0, w1))]
    return placed, M.CrossSection([corners], M.FillRule.NonZero)


def _clip(M, px, py, nx, ny, d, length=14.0, arm=0.0):
    """
    A clip for a drinking straw: a tube open on top for a little over half the straw's width, lying on the bed beside
    the shape. The straw snaps in from the face and runs past the shape, so the top of the straw stays free to drink from.
    `length` along the straw: 14 mm at one point of the outline, 15 mm in the middle of the side along it. `arm`: how far
    the shape lies back from (px, py) at this height; the tab reaches that far in.
    Returns (the clip as a solid round bar, its footprint, the tab of the plate it stands on, what is cut out of it all: the
    straw's room and the opening on top). One cut makes the inside of the tube: cutting a ready tube again along its own
    wall left a zero-thin sliver on each of its 72 facets, and the slicer refused the model for them.
    """
    C = M.CrossSection
    r_in, wall = d / 2 + 0.2, 1.6
    r_out = r_in + wall
    axis = [r_out - 0.8, r_out - 0.5]
    # sunk half a millimetre into the bed and cut flat there, so it lies on a strip and not on a line; it bites into the edge of the shape
    bar = C.circle(r_out, 72).translate(axis) ^ C.square([4 * r_out, 4 * r_out]).translate([-2 * r_out, 0])
    solid, foot = _placed(M, bar.extrude(length).translate([0, 0, -length / 2]), px, py, nx, ny, (-0.8, 2 * r_out - 0.8, -length / 2, length / 2))
    # a tab of the plate under the clip and a little way into the shape: the clip holds along its whole length, whatever the outline does there
    # (a tenth shorter at each end: ending in the plane the bar ends in, it left flaps without thickness there)
    tab = _placed(M, M.Manifold.cube([1, 1, 1]), px, py, nx, ny, (-4.0 - arm, r_out, -length / 2 + 0.1, length / 2 - 0.1))[1]
    # the straw's room through the clip and a millimetre past each end: the tab and the letters never reach into it
    room = (C.circle(r_in, 72) + C.square([0.6 * d, r_out + 1]).translate([-0.3 * d, 0])).translate(axis).extrude(length + 2).translate([0, 0, -length / 2 - 1])
    return solid, foot + tab, tab, _placed(M, room, px, py, nx, ny, (0.0, 1.0, 0.0, 1.0))[0]


def _tongue(M, px, py, nx, ny, t):
    """
    The tongue of a can opener: a wedge as thick as the plate at its root and 1.2 mm at its tip, 14 mm long. It slides
    under the tab of a can and lifts it, so a fingernail does not have to.
    """
    root_slab = M.Manifold.cube([0.4, t, 13.0]).translate([-1.0, 0, -6.5])
    tip_slab = M.Manifold.cube([0.4, 1.2, 8.0]).translate([13.6, 0, -4.0])
    return _placed(M, (root_slab + tip_slab).hull(), px, py, nx, ny, (-1.0, 14.0, -6.5, 6.5))


def _top_above_centre(M, body2d):
    """
    Where an eyelet hangs the piece straight: the highest point of the plate on the vertical through its centre of mass
    (the centroid of its area, holes counted out). A plate with a gap right there (the cleft of a heart is a dip, the
    space between two letters nothing) takes the nearest vertical that holds material. Returns (x, y of the outline).
    """
    import numpy as np
    C = M.CrossSection
    area, mx = 0.0, 0.0
    for poly in body2d.to_polygons():
        pts = np.asarray(poly, dtype=np.float64)
        if len(pts) < 3:
            continue
        nxt = np.roll(pts, -1, axis=0)
        cross = pts[:, 0] * nxt[:, 1] - nxt[:, 0] * pts[:, 1]
        a = 0.5 * float(cross.sum())              # signed: a hole turns the other way and counts out
        area += a
        mx += float(((pts[:, 0] + nxt[:, 0]) * cross).sum()) / 6.0
    x0, y0, x1, y1 = body2d.bounds()
    cx = mx / area if abs(area) > 1e-9 else (x0 + x1) / 2
    for k in range(0, 400):
        for sign in ((1,) if k == 0 else (1, -1)):
            x = cx + sign * k * 0.25
            if x < x0 or x > x1:
                continue
            strip = body2d ^ C.square([0.3, y1 - y0 + 2]).translate([x - 0.15, y0 - 1])
            if not strip.is_empty() and strip.area() > 0.05:
                return x, strip.bounds()[3]
    return (x0 + x1) / 2, y1


def build(M, Invalid, p, product):
    C, J = M.CrossSection, M.JoinType.Round
    n = lambda key, d: _num(Invalid, p, key, d)       # noqa: E731
    width, t, frame, step = n("width", 50), n("thickness", 3), n("frame", 1.2), n("relief", 0.6)
    body_kind = p.get("body", BODIES[product][0])
    if body_kind not in BODIES[product]:
        raise Invalid("bad_choice", "body")
    flush, rim, bevel = (bool(p.get(f, False)) for f in ("flush", "rim", "bevel"))
    dish = product in ("tray", "photo_organizer")             # the shape is a little dish, the picture is in its floor
    if product == "photo_organizer":
        floor_mode, frame = "plain", 0.0                      # a tall dish: nobody sees its floor, the picture only gives the outline
    else:
        floor_mode = p.get("floor", "engraved") if dish else None
    if dish:
        if floor_mode not in ("engraved", "colors", "plain"):
            raise Invalid("bad_choice", "floor")
        flush, rim, bevel = floor_mode == "colors", False, False       # colours of a floor can only be inlaid: the walls stand in the same layers
    # a medal, its eyelet always on top of it, its rim (`border`) in the motif's first colour. `motif`:
    #   flush   face down: the motif is the bottom layers, level with the plate and smooth from the bed, in its own colour
    #           beside the plate's. Two filaments in the same layers: one plate on a printer that changes spools
    #           (notes.one_plate_required, never a part on its own plate; docs/P.md §8b)
    #   raised  face up: the motif stands one step out of the plate and the colour changes by height
    medal = product == "medallion"
    coded = product == "qr_keychain"
    # nothing said about the mode: a medal with no number and no motif of its own, only decorations, prints face up, so
    # that a raised text and a relief come out raised (docs/AR.md §9); any other medal face down as always
    bare = medal and not p.get("artwork_path") and not any(str(x).strip() for x in (p.get("lines") or [])) and decor.wanted(p)
    motif = p.get("motif", "raised" if bare else "flush") if medal else None
    if medal and motif not in ("flush", "raised"):
        raise Invalid("bad_choice", "motif")
    # how it hangs: an eyelet with a chain beside it on the bed, or a loop with a slot for a ribbon and no chain (docs/P.md §8e)
    ribbon = medal and p.get("hang", "chain") == "ribbon"
    if medal and p.get("hang", "chain") not in ("chain", "ribbon"):
        raise Invalid("bad_choice", "hang")
    # a flat plate with its colours flush prints the same way: the first layers are the face, smooth, its colours sharply
    # apart and nothing to iron (docs/P.md §11). A cookie's round top, a letter's stand, a straw's clip stay face up
    face_down = (medal and (motif == "flush" or bool(p.get("inlay", False)))) or (flush and product in FLUSH_DOWN)
    turned_up = False
    if face_down and product in DECORATED and decor.needs_front_up(p):
        # a relief from a photo on the front needs the front up: flush colours stay inlaid in the top, a medal's motif
        # stands raised (decor.py)
        face_down, turned_up = False, True
        if medal:
            motif = "raised"
    if face_down:
        bevel = False                                         # the edge on the bed cannot be chamfered; a saved design may ask for both
    border = medal and bool(p.get("border", True))
    if medal:
        flush, rim, bevel = False, False, False
    eyelet = (bool(p.get("eyelet", False)) and product in ("charm", "keychain", "earrings", "ornament", "gingerbread")) or (bool(p.get("hang", False)) and product in ("cookie", "name_letter")) or (medal and not ribbon) or coded
    biscuit = product == "cookie"                             # a picture or a silhouette as dough, icing piped on it by hand
    cookie = product in ("gingerbread", "name_letter", "topper")      # the shape is ours, the visitor brings the name
    warn = []
    lines = [str(x).strip() for x in (p.get("lines") or []) if str(x).strip()]
    art_path = p.get("artwork_path")
    # no motif of the tool's own, only decorations: a bare plate in one of the tool's plain shapes
    plain = not cookie and not art_path and not lines and product in DECORATED and decor.wanted(p)
    if not cookie and not art_path and not lines and not plain:
        raise Invalid("no_text")
    if plain and body_kind == "image":
        raise Invalid("decor_needs_body")
    is_text = not art_path and not cookie
    if product == "straw" and p.get("text_dir", "across") not in TEXT_DIRS:
        raise Invalid("bad_choice", "text_dir")
    along = product == "straw" and p.get("text_dir", "across") == "along"
    edge = max(frame, 1.0) if (rim or (is_text and body_kind == "image")) else frame      # a rim needs a body to stand on, letters a body to hold them
    geometric = body_kind not in ("image", "rect")
    if dish:
        edge = frame + n("wall", 1.6)                         # the picture keeps off the wall by the frame
    if is_text and body_kind == "rect":
        edge += 2.0                                           # letters on a plate want air round them, a picture brings its own

    # ── the picture: its colours bottom to top, in the place they will have on the body ─────────────────────────
    shape2d, inner_r = (None, 0.0)
    loose = False
    if geometric:
        shape2d, inner_r = _shape(M, body_kind, width)
        inner_r -= edge
        if inner_r < 4:
            raise Invalid("shape_too_small")
    options = {
        "n": int(n("colors_n", 4)), "background": "auto" if p.get("remove_bg", True) else "keep", "background_strength": n("bg_strength", 30), "smooth": n("smooth", 0.3),
        "contrast": n("contrast", 100) / 100, "brightness": n("brightness", 100) / 100, "saturation": n("saturation", 100) / 100,
        "palette": p.get("palette") or [], "merge": p.get("merge") or [], "order": p.get("order") or [], "free": bool(p.get("free_colors")),
        "assign": {part[6:]: c["code"] for part, c in (p.get("part_colors") or {}).items() if part.startswith("color_") and isinstance(c, dict) and c.get("code")},
    }
    art_w = width - 2 * edge
    if art_w < 6:
        raise Invalid("shape_too_small")
    try:
        if cookie:
            layers, info = {"gingerbread": _gingerbread, "name_letter": _name_letter, "topper": _topper}[product](M, Invalid, p, width, lines, warn)
        elif plain:
            layers = []
            info = {"source": "plain", "silhouette": C(), "size": [0.0, 0.0] if geometric else [art_w, round(art_w * PLAIN_RECT, 2)], "found": 0, "wanted": 0, "background": "alpha"}
        elif is_text:
            art, tinfo = S.text(M, lines[:2], p.get("font"), 10, scales=[1.0, 0.7])
            w0, h0 = S.size(art)
            reach = min(2 * (inner_r - 1.0), width * n("motif_size", 55) / 100.0) if medal else 2 * (inner_r - 1.0)      # a medal's number: a share of its width
            k = (reach / math.hypot(w0, h0)) if geometric else art_w / w0
            if body_kind == "oval":                       # a name fills the oval's width, not the circle inside it
                k = 1.0 / math.hypot(w0 / (width - 2 * edge - 2), h0 / reach)
            if coded:                                     # a square plate: the name fills its width
                k = min(art_w / w0, art_w / h0)
            art = S.fit(art, width_mm=w0 * k)
            if along:
                # a quarter turn to the left: the name reads up the straw, from the glass to the mouth, and its baseline,
                # the straightest edge a word has, lies against the straw on the right
                art = art.rotate(90)
                art = S.fit(art, width_mm=S.size(art)[0])
            pal = options["palette"]
            first = options["assign"].get("1")
            # letters dark on a light plate; a medal the other way round, its number shines on a dark plate
            code = first or ((max if medal else min)(pal, key=lambda f: _light(f[1]))[0] if pal else "")
            hx = dict((c, h) for c, h in pal).get(code, "#222222")
            layers = [{"index": 1, "rgb": hx, "code": code, "hex": hx, "share": 1.0, "own": art, "stack": art}]
            info = {"source": "text", "silhouette": art, "size": list(S.size(art)), "found": 1, "wanted": 1, "background": "alpha", "missing_chars": tinfo.get("missing_chars", [])}
        else:
            if geometric:
                probe = dict(options, fit=("circle", 100.0), n=1)
                kept = S.colors(M, art_path, 100.0, probe)[1]["background"] == "kept"
                # a whole photo fills the body to its edge, a cut-out motif sits inside it
                options["fit"] = ("cover", 2 * inner_r, 2 * inner_r) if kept else ("circle", min(2 * (inner_r - 1.0), width * n("motif_size", 55) / 100.0) if medal else 2 * (inner_r - 1.0))
                if coded:
                    options["fit"] = ("cover" if kept else "box", art_w, art_w)
                if body_kind == "oval":
                    options["fit"] = ("cover", width - 2 * edge, 2 * inner_r) if kept else ("ellipse", width - 2 * edge - 2, 2 * (inner_r - 1.0))
            layers, info = S.colors(M, art_path, art_w, options)
            if (product == "badge" or coded or p.get("sign_caption")) and lines:
                if geometric and info["background"] == "kept":
                    warn.append("caption_photo")              # a whole photo fills the circle: no room under it
                else:
                    layers, info = _caption(M, p, layers, info, lines[0], body_kind, 2 * (inner_r - 1.0) if geometric and not coded else 0.0, warn, (_code(p, "body") or ("", None))[1] if coded else None)
                    if coded:
                        k = min(1.0, art_w / info["size"][0], art_w / info["size"][1])      # the picture and the name together fill the square
                        for layer in layers:
                            layer["own"], layer["stack"] = layer["own"].scale([k, k]), layer["stack"].scale([k, k])
                        info = dict(info, silhouette=info["silhouette"].scale([k, k]), size=[v * k for v in info["size"]], caption=dict(info["caption"], height=round(info["caption"]["height"] * k, 1)))
    except S.ArtworkError as e:
        raise Invalid(e.code, str(e).split(": ", 1)[1] if ": " in str(e) else "")
    aw, ah = info["size"]
    if max(aw, ah) > 400:
        raise Invalid("artwork_too_tall")
    sil = info["silhouette"]
    if geometric:
        # the body is centred on the picture; what reaches over its inner edge is cut off
        shape2d = shape2d.translate([aw / 2, ah / 2])
        clip = shape2d.offset(-edge, J, 2.0, 48) if edge > 0 else shape2d
        for layer in layers:
            layer["own"], layer["stack"] = layer["own"] ^ clip, layer["stack"] ^ clip
        layers = [layer for layer in layers if layer["own"].area() >= S.MIN_ISLAND_MM2]
        if not layers and not plain:
            raise Invalid("empty_result")
        body2d = shape2d
    elif body_kind == "rect":
        r = min(4.0, (min(aw, ah) + 2 * edge) / 6)
        body2d = S.rounded_rect(M, aw + 2 * edge, ah + 2 * edge, r).translate([-edge, -edge])
        if info["background"] == "kept" and edge < r:          # the corners of a whole photo follow the corners of the plate
            clip = S.rounded_rect(M, aw, ah, max(0.5, r - edge))
            for layer in layers:
                layer["own"], layer["stack"] = layer["own"] ^ clip, layer["stack"] ^ clip
    elif cookie:
        body2d = info["body"]
    else:
        grown = sil.offset(edge, J, 2.0, 24) if edge > 0 else sil
        body2d = _filled(M, grown.simplify(0.02), 4.0)
        # along the straw the strip by the clip ties the letters on their baseline: what it leaves loose is joined after it
        loose = along
        if not loose:
            body2d, links = S.joined(M, body2d, max(edge, 0.6), max(2.0, min(aw, ah) * 0.06))
            if links:
                warn.append("pieces_tied")
    if (is_text or cookie or info.get("caption")) and info.get("missing_chars"):
        warn.append("missing_chars")
    if info.get("ignored_outlines"):
        warn.append("outlines_ignored")
    carved, dish_color = None, None
    if dish and floor_mode != "colors":
        # one colour: the picture is cut two layers deep into the floor (everything but its ground colour), or left out
        # a picture in colours gives the dish its ground colour; the black of a silhouette is no wish for a black dish
        dish_color = (layers[0]["code"], layers[0]["hex"]) if layers and not is_text and info["found"] > 1 else None
        if floor_mode == "engraved":
            for layer in (layers if is_text else layers[1:]):
                carved = layer["own"] if carved is None else carved + layer["own"]
        layers = []
    dough = None
    if biscuit:
        spools = p.get("palette") or []
        dough = min(spools, key=lambda f: float(((S.hex_lab(f[1]) - S.hex_lab(DOUGH)) ** 2).sum())) if spools else ("", DOUGH)
        # a silhouette is only the shape of the biscuit; of a picture in colours the part that is dough anyway is left out
        if not is_text and (info["found"] == 1 or (layers and layers[0].get("near", layers[0]["code"]) == dough[0])):
            layers = layers[1:]
        clip = body2d.offset(-(ROUND + 0.3), J, 2.0, 24)       # icing stays off the rounded edge
        for layer in layers:
            layer["own"], layer["stack"] = layer["own"] ^ clip, layer["stack"] ^ clip
        layers = [layer for layer in layers if not layer["stack"].is_empty()]
        piped = _icing(M, p, aw, clip)
        if piped:
            # what is piped lies on everything: under each stroke the layers below are filled up to it, so every layer of
            # the print still holds one filament (see the picture's colours in shape2d.colors)
            above = None
            for layer in reversed(piped):
                layer["stack"] = layer["own"] if above is None else layer["own"] + above
                above = layer["stack"]
            for i, layer in enumerate(piped[:-1]):
                layer["own"] = layer["own"] - piped[i + 1]["stack"]
            for layer in layers:
                layer["own"], layer["stack"] = layer["own"] - above, layer["stack"] + above
            layers = layers + piped
    count = len(layers)

    # ── eyelet: a ring on the outline, wherever the visitor put it ───────────────────────────────────────────────
    notes = {}
    hole2d = None
    ring_out = None
    medal2d = body2d                                         # the medal without its eyelet: its rim follows this
    face2d = body2d                                          # the face decorations are measured on: the plate without its eyelet
    eye_at = p.get("eye_at", "free")
    if eye_at not in EYE_AT:
        raise Invalid("bad_choice", "eye_at")
    if eyelet:
        hole_d, wall = n("eye_hole", 3), n("eye_wall", 2)
        travel = S.dense(S.outer_ring(body2d))
        if cookie and info.get("top"):
            travel = S.started(travel, info["top"])
        if coded:
            # straight above the middle of the square, its hole clear of the code and of the logo
            bx0, _, bx1, py = body2d.bounds()
            px, nx, ny = (bx0 + bx1) / 2, 0.0, 1.0
        elif medal:
            # straight above the middle, where the outline is highest there: a medal hangs straight
            bx0, by0, bx1, by1 = body2d.bounds()
            mid = (bx0 + bx1) / 2
            px, py, nx, ny = mid, (body2d ^ C.square([0.4, by1 - by0 + 2]).translate([mid - 0.2, by0 - 1])).bounds()[3], 0.0, 1.0
        elif eye_at == "top" and not cookie:
            # on top, straight above the plate's centre of mass: the piece hangs level whatever the picture's outline is
            (px, py), (nx, ny) = _top_above_centre(M, body2d), (0.0, 1.0)
        else:
            px, py, nx, ny = S.along(travel, n("eye_pos", 0) / 100.0)
        # sunk into the plate, so the ring is held along its width and not by half its wall (Roman, 1 Nov 2026). A medal keeps
        # its hole outside: it hangs by its own rule
        reach = hole_d / 2 + wall / 2 if medal else hole_d / 2 + 0.2 if coded else max(0.0, hole_d / 2 - EYE_SUNK)
        cx, cy = px + nx * reach, py + ny * reach
        ring_out = C.circle(hole_d / 2 + wall, 64).translate([cx, cy])
        hole2d = C.circle(hole_d / 2, 48).translate([cx, cy])
        # a neck from the ring into the body: on a thin or hollow spot of the outline the ring would hang by a thread. Where the
        # plate holds the ring anyway there is none: it would only stick out
        into = wall if medal else 2 * wall + EYE_SUNK
        neck = (C.circle(max(1.0, wall * 0.6), 24).translate([cx - nx * hole_d / 2, cy - ny * hole_d / 2]) + C.circle(max(1.0, wall * 0.6), 24).translate([px - nx * into, py - ny * into])).hull()
        held = medal or (ring_out ^ body2d).area() < ring_out.area() / 3
        body2d = body2d + ring_out + (neck - hole2d) if held else body2d + ring_out
        if coded:
            # the corners between the ring and the plate filled round: shoulders on a tag, a small fillet on a square
            r = 0.17 * width if body_kind == "tag" else 1.5
            body2d = body2d.offset(r, J, 2.0, 64).offset(-r, J, 2.0, 64)
            circled = str(p.get("eye_ring") or "none")
            if circled != "none" and layers:
                # a ring round the hole in a colour of the logo: it goes with that colour's layer and lies on every lower
                # one, as the logo does, so it costs no filament and no change of its own. A colour that is not there
                # (joined into another, or fewer were found) leaves it to the biggest one
                at = next((i for i, layer in enumerate(layers) if str(layer["index"]) == circled), max(range(len(layers)), key=lambda i: layers[i]["share"]))
                gap = min(0.55, (wall - EYE_RING) / 2)
                ring2d = (C.circle(hole_d / 2 + gap + EYE_RING, 96) - C.circle(hole_d / 2 + gap, 96)).translate([cx, cy])
                layers[at]["own"] = layers[at]["own"] + ring2d
                for layer in layers[:at + 1]:
                    layer["stack"] = layer["stack"] + ring2d
        notes["eyelet"] = {"x": round(cx, 2), "y": round(cy, 2), "hole": hole_d}
    if ribbon:
        tab2d, hole2d, notes["ribbon"] = _ribbon_loop(C, body2d, n("ribbon_w", 20))
        body2d = body2d + tab2d
    foot = None
    if product == "name_letter" and bool(p.get("stand", False)):
        # a letter that would not stand by itself gets a foot under its lowest part and a base with a slot for it. The base
        # is as high as the letter is thick, so the one change of filament (the name) finds nothing of the base to colour.
        t = max(t, 8.0)
        fx0, fy0, fx1, fy1 = body2d.bounds()
        reach = min(8.0, max(3.0, (fy1 - fy0) * 0.18))
        low = body2d ^ C.square([fx1 - fx0, reach]).translate([fx0, fy0])
        a, b = (fx0, fx1) if low.is_empty() else (low.bounds()[0], low.bounds()[2])
        if b - a < 0.45 * (fx1 - fx0):
            mid = (a + b) / 2
            a, b = max(fx0, mid - 0.225 * (fx1 - fx0)), min(fx1, mid + 0.225 * (fx1 - fx0))
        body2d = body2d + C.square([b - a, 7.5 + reach]).translate([a, fy0 - 7.5])
        foot = b - a
    grip, reach2d, bore = None, None, None
    if product in ("straw", "opener"):
        # not a ring but a clip or a tongue sits on the outline, where the visitor drags it
        travel = S.dense(S.outer_ring(body2d))
        px, py, nx, ny = S.along(travel, n("eye_pos", 0) / 100.0)
        if product == "straw" and along:
            # along the straw: on the right, 15 mm in the middle of the side that comes within 4 mm of the straw (a
            # name: its baseline). A strip as wide as the tab runs that whole side and ties every letter to the clip
            bx0, by0, bx1, by1 = body2d.bounds()
            touch = body2d ^ C.square([4.0, by1 - by0 + 2]).translate([bx1 - 4.0, by0 - 1])
            ty0, ty1 = touch.bounds()[1], touch.bounds()[3]
            length = CLIP_ALONG
            grip, reach2d, tab, bore = _clip(M, bx1, (ty0 + ty1) / 2, 1.0, 0.0, n("straw_d", 8), length)
            body2d = body2d + tab + C.square([4.0, ty1 - ty0]).translate([bx1 - 4.0, ty0])
            if loose:
                body2d, links = S.joined(M, body2d, max(edge, 0.6), max(2.0, min(aw, ah) * 0.06))
                if links:
                    warn.append("pieces_tied")
            px, py = bx1, (ty0 + ty1) / 2
            notes["clip"] = {"length": round(length, 1), "along": True}
        elif product == "straw":
            # the point of the outline says on which side and how high. The straw is long and runs past the whole picture, so
            # its axis lies beyond the picture's outermost point on that side; an arm of the plate reaches out to the clip
            bx0, _, bx1, _ = body2d.bounds()
            right = px >= (bx0 + bx1) / 2
            beyond = bx1 if right else bx0
            if abs(beyond - px) > CLIP_ARM:
                # too far from the straw: the nearest point round the outline from where the arm holds, and the page says why
                asked = n("eye_pos", 0) / 100.0
                near = [i / 240.0 for i in range(240) if abs(beyond - S.along(travel, i / 240.0)[0]) <= CLIP_ARM]
                px, py = S.along(travel, min(near, key=lambda s: min(abs(s - asked), 1 - abs(s - asked))))[:2]
                warn.append("clip_far")
            arm = abs(beyond - px)
            grip, reach2d, tab, bore = _clip(M, beyond, py, 1.0 if right else -1.0, 0.0, n("straw_d", 8), arm=arm)
            body2d = body2d + tab
            notes["clip"] = {"length": CLIP_MIN, "along": False, "arm": round(arm, 1)}
        else:
            grip, reach2d = _tongue(M, px, py, nx, ny, t)
        notes["eyelet"] = {"x": round(px, 2), "y": round(py, 2), "hole": 0}
    plate2d = body2d - hole2d if hole2d is not None else body2d
    if hole2d is not None:
        for layer in layers:
            layer["own"], layer["stack"] = layer["own"] - hole2d, layer["stack"] - hole2d
    if face_down:
        # the motif is seen from below once the medal is turned over: mirrored left to right, a number reads right
        mx0, _, mx1, _ = body2d.bounds()
        turned = lambda cs: cs.scale([-1.0, 1.0]).translate([mx0 + mx1, 0])       # noqa: E731
        for layer in layers:
            layer["own"] = turned(layer["own"])
            layer["stack"] = turned(layer["stack"])
        if not medal:
            # a medal's outline is the same both ways; any other outline turns with its picture. `travel` and the notes of
            # the eyelet stay as the piece is seen: the preview shows it turned over, within the same bounds
            body2d, plate2d = turned(body2d), turned(plate2d)
            if ring_out is not None:
                ring_out = turned(ring_out)

    # ── heights ─────────────────────────────────────────────────────────────────────────────────────────────────
    pocketed = product in ("magnet", "badge")                # a pocket in the back: for a magnet, or for the sticky dot of a badge reel
    if pocketed and p.get("mount", "glue") not in MOUNTS:
        raise Invalid("bad_choice", "mount")
    mount = p.get("mount", "glue") if pocketed else "none"
    mag_d, mag_h, mag_gap = (n("mag_d", 10), n("mag_h", 2), n("mag_gap", 0.2)) if mount != "none" else (0, 0, 0)
    if product == "bag_charm":
        # the pocket takes the pin that comes through the hole of the bag: a little thinner than the hole, glued in 3 mm deep
        mount, mag_d, mag_h, mag_gap = "glue", n("bag_hole", 12) - 0.6, 3.0, 0.15
    if mount in ("glue", "press") and t < mag_h + 0.8:
        t = round(mag_h + 0.8, 2)                             # a floor of four layers over the magnet
        notes["thickened"] = t
    depth = n("depth", 0.6) if medal else INLAY
    if medal and not ribbon and not face_down and int(n("links", 40)) > 0 and count:
        tall = math.ceil(_link_profile(LINK[2])[0] / 0.2 - 1e-6) * 0.2
        if t < tall - 1e-6:
            # a change of filament by height colours everything above it on the bed, links too: they stay under the plate's top
            t = round(tall, 2)
            notes["thickened"] = t
    soft = MEDAL_ROUND if medal else 0.0
    if medal and not face_down:
        # raised: what stands on the plate stands on the flat of its top, inside the rounded edge
        flat = plate2d.offset(-soft, J, 2.0, 32)
        for layer in layers:
            layer["own"], layer["stack"] = layer["own"] ^ flat, layer["stack"] ^ flat
        medal2d = medal2d.offset(-soft, J, 2.0, 32)
    if border and layers:
        # the rim round the medal goes with the motif's first colour: raised, one step high (every band of layers keeps
        # one filament); flush, in the same bottom layers as the motif, smooth on the face, its outer edge rounded with
        # the plate's
        lem2d = medal2d - medal2d.offset(-2.0, J, 2.0, 32)
        if ring_out is not None:
            lem2d = lem2d - ring_out.offset(0.01, J, 2.0, 24)
        if ribbon:
            lem2d = lem2d - hole2d
        if not lem2d.is_empty():
            layers[0]["own"] = layers[0]["own"] + lem2d
            layers[0]["stack"] = layers[0]["stack"] + lem2d
    band2d, band_cut = None, None
    if rim and face_down:
        # nothing can stand on a face that lies on the bed: the rim is a band in its own colour beside the picture, level with it.
        # Its place in the plate is cut from beyond the outline: a cut along the plate's own wall leaves a sliver on every facet
        band2d = plate2d - plate2d.offset(-edge, J, 2.0, 24)
        band_cut = plate2d.offset(1.0, J, 2.0, 24) - plate2d.offset(-edge, J, 2.0, 24)
        if ring_out is not None:
            band2d = band2d - ring_out.offset(0.01, J, 2.0, 24)
            band_cut = band_cut - ring_out.offset(0.01, J, 2.0, 24)
        for layer in layers:
            layer["own"], layer["stack"] = layer["own"] - band2d, layer["stack"] - band2d
    if face_down:
        top = t
        solids = [(layer, layer["own"].extrude(depth)) for layer in layers]
    elif flush:
        top = t
        solids = [(layer, layer["own"].extrude(INLAY).translate([0, 0, t - INLAY])) for layer in layers]
    else:
        top = t + count * step
        solids = [(layer, layer["stack"].extrude(step).translate([0, 0, t + i * step])) for i, layer in enumerate(layers)]
    if medal:
        body = _soft_plate(M, plate2d, t, soft) if soft > 0 else plate2d.extrude(t)
        if face_down:
            solids = [(layer, s ^ body) for layer, s in solids]      # the motif and the rim take the rounded edge of the face
    else:
        body = _rounded_top(M, plate2d, t, ROUND) if biscuit else plate2d.extrude(t)
    if bevel and not rim and edge >= 0.4 and not biscuit:
        c = min(0.8, edge, t * 0.3)
        body = plate2d.extrude(t - c)
        for i in range(4):
            body = body + plate2d.offset(-c * (i + 1) / 4, J, 2.0, 16).extrude(c / 4 + 0.01).translate([0, 0, t - c + c * i / 4 - 0.01])
    whole = body
    qr2d, qr_dark = None, None
    if coded:
        # drawn as it is read, from below: mirrored left to right in the plate
        from creative_kinds import qr_modules
        side = width - 2 * QR_EDGE
        modules, cells, module = qr_modules(M, Invalid, p, side)
        x0, y0, _, _ = shape2d.bounds()
        at = lambda cs: cs.scale([-1.0, 1.0]).translate([x0 + width - QR_EDGE, y0 + QR_EDGE])      # noqa: E731
        # modules that touch by a corner alone overlap by a hair: a wall of no thickness is nothing to print
        qr_dark = at(modules.offset(0.02, M.JoinType.Miter, 2.0))
        qr_ground = at(S.rounded_rect(M, side, side, min(3 * module, 0.12 * width)))
        notes["qr"] = {"module_mm": round(module, 2), "modules": int(cells), "quiet_zone_mm": round(4 * module, 1)}
    if flush or face_down:
        pocket = None
        for layer, _ in solids:
            pocket = layer["own"] if pocket is None else pocket + layer["own"]
        if band_cut is not None:
            pocket = band_cut if pocket is None else pocket + band_cut
        if pocket is not None and face_down and not medal:
            # a hairline left between two colours, or between a colour and the rim, would stay in the plate as a wall of no
            # thickness: nothing a nozzle prints, and the farm refuses the body (91 bodies on the logo with a rim)
            pocket = pocket.offset(POCKET_CLOSE, J, 2.0, 16).offset(-POCKET_CLOSE, J, 2.0, 16)
        if pocket is not None:
            body = body - (pocket.extrude(depth + 1).translate([0, 0, -1]) if face_down else pocket.extrude(INLAY + 1).translate([0, 0, t - INLAY]))
    if dish:
        rise = n("height", 15)
        if rise < t + 3:
            raise Invalid("dish_low")
        inner = body2d.offset(-n("wall", 1.6), J, 2.0, 24)
        if carved is not None:
            body = body - (carved ^ inner).extrude(0.6 + 1).translate([0, 0, t - 0.6])
            whole = body
        walls = (plate2d - inner).extrude(rise)
        body, whole, top = body + walls, whole + walls, rise
        if product == "photo_organizer":
            filling, made = _inside(M, Invalid, p, inner, n("wall", 1.6), t, rise, n("cell", 40), n("hole_d", 20))
            if filling is not None:
                body, whole = body + filling, whole + filling
            notes["pockets"] = dict(made, depth=round(rise - t, 1))
    rim_solid = None
    if band2d is not None:
        if not band2d.is_empty():
            rim_solid = band2d.extrude(INLAY)
    elif rim:
        rim_top = (t + INLAY) if flush else top
        rim2d = plate2d - plate2d.offset(-edge, J, 2.0, 24)
        if ring_out is not None:
            rim2d = rim2d - ring_out.offset(0.01, J, 2.0, 24)
        if not rim2d.is_empty():
            rim_solid = rim2d.extrude(rim_top - t).translate([0, 0, t])
            top = max(top, rim_top)

    # ── what the product adds ──────────────────────────────────────────────────────────────────────────────────
    if mount != "none":
        fit = mag_gap if mount == "glue" else 0.05            # glued: room for the glue; pressed: the plastic gives
        need = mag_d / 2 + fit
        mx, my, room = _roomiest(M, plate2d if ring_out is None else body2d - ring_out, need + 1.2)
        if room < need + 1.0:
            warn.append("magnet_no_room")
        if mount == "through":
            cut = M.Manifold.cylinder(top + 2, mag_d / 2 + 0.05, mag_d / 2 + 0.05, 64).translate([mx, my, -1])
            body, whole = body - cut, whole - cut
            solids = [(layer, s - cut) for layer, s in solids]
        else:
            deep = mag_h + (0.2 if product == "magnet" else 0.0)      # a magnet must not stand proud; a sticky dot is as deep as asked
            # in the back: on top when the face lies on the bed (the pocket needs no bridge then)
            cut = M.Manifold.cylinder(deep + 1, need, need, 64).translate([mx, my, t - deep if face_down else -1])
            body, whole = body - cut, whole - cut
        notes["magnet"] = {"x": round(mx, 2), "y": round(my, 2), "d": mag_d, "h": mag_h, "mount": mount}
    if product == "coaster" and p.get("grooves", False):
        # rings cut two layers deep into the underside: the coaster does not slide on a wet table. Printed face down its
        # underside is on top
        cut2d = None
        for i in range(3):
            a = plate2d.offset(-(6.0 + 9.0 * i), J, 2.0, 32)
            b = plate2d.offset(-(7.6 + 9.0 * i), J, 2.0, 32)
            if a.is_empty() or b.is_empty() or b.area() < 60:
                break
            cut2d = (a - b) if cut2d is None else cut2d + (a - b)
        if cut2d is not None:
            cut = cut2d.extrude(0.4 + 1).translate([0, 0, t - 0.4 if face_down else -1])
            body, whole = body - cut, whole - cut

    chain = None
    if product == "medallion":
        # the links lie round the medal on the bed and belong to its plate: one part, one filament
        bx0, by0, bx1, by1 = body2d.bounds()
        asked = 0 if ribbon else int(n("links", 40))
        chain = _chain(M, asked, bx1 - bx0, by1 - by0)
        if chain is not None:
            links = chain[0].translate([bx0, by0, 0])
            body, whole = body + links, whole + links
            h, half, _, _ = _link_profile(LINK[2])
            notes["chain"] = {"links": chain[3], "length": round(chain[3] * (LINK[0] - 2 * LINK[2]) / 10.0) * 10,
                              "profile": {"height": round(h, 2), "flat": round(2 * half(0.0), 2), "overhang": LINK_OVERHANG}, "tips": LINK[3]}
            if chain[3] < asked:
                notes["chain"]["asked"] = asked
                warn.append("links_cut")

    if grip is not None:
        body, whole = body + grip, whole + grip
        solids = [(layer, s - grip) for layer, s in solids]      # where the clip stands, the colours give way to it
    if bore is not None:
        # the plate under the clip is as thick as the plate and rose into the tube: the straw's way stays empty
        body, whole = body - bore, whole - bore
        solids = [(layer, s - bore) for layer, s in solids]
        grip = grip - bore                                   # the clip as it is printed: open on top, and that lower
    pin, pinless = None, None
    beside = None                                            # what lies on the bed next to the product: the plate's width, depth, and its own height
    if chain is not None:
        beside = (chain[1], chain[2], _link_profile(LINK[2])[0])
    if biscuit and bool(p.get("tray", False)):
        # a little tray to show the biscuit on: its outline with a millimetre of air, a rim 2 mm wide, a floor of 1.6 mm.
        # Lower than the biscuit is thick, so no change of filament for the icing reaches it.
        room = body2d.offset(1.0, J, 2.0, 24)
        rim = room.offset(2.0, J, 2.0, 24)
        tray = rim.extrude(min(4.6, t - 0.4)) - room.extrude(t).translate([0, 0, 1.6])
        bx0, by0, bx1, by1 = body2d.bounds()
        rx0, ry0, rx1, ry1 = rim.bounds()
        tray = tray.translate([bx1 + 6.0 - rx0, by0 - ry0, 0])
        body, whole = body + tray, whole + tray
        notes["tray"] = [round(rx1 - rx0, 1), round(ry1 - ry0, 1)]
        beside = (bx1 - bx0 + 6.0 + rx1 - rx0, max(by1 - by0, ry1 - ry0), 0.0)
    if foot is not None:
        base_w, base_d = max(40.0, foot + 24.0), max(32.0, t + 26.0)
        base = S.rounded_rect(M, base_w, base_d, 4).extrude(t) - M.Manifold.cube([foot + 0.5, t + 0.5, 7.0]).translate([(base_w - foot) / 2 - 0.25, (base_d - t) / 2 - 0.25, t - 6.0])
        bx0, by0, bx1, by1 = body2d.bounds()
        base = base.translate([bx1 + 6.0, by0, 0])
        body, whole = body + base, whole + base
        notes["stand"] = [round(base_w, 1), round(base_d, 1), round(t, 1)]
        beside = (bx1 - bx0 + 6.0 + base_w, max(by1 - by0, base_d), 0.0)
    if product == "bag_charm":
        # the pin: a head that stays inside the bag, a stem through its wall into the pocket. It is printed head down next
        # to the charm, in the charm's part; taller than the charm, so its top comes out in the last colour (nobody sees it)
        bx0, by0, bx1, by1 = body2d.bounds()
        head_r, stem_h = mag_d / 2 + 4.0, 2.0 + n("bag_wall", 4) + mag_h - 0.3
        pin = M.Manifold.cylinder(2.0, head_r, head_r, 64) + M.Manifold.cylinder(stem_h, mag_d / 2, mag_d / 2, 64)
        pin = pin.translate([bx1 + 4.0 + head_r, by0 + head_r, 0])
        pinless = (body, whole)
        body, whole = body + pin, whole + pin
        notes["pin"] = {"d": round(mag_d, 1), "head": round(2 * head_r, 1), "height": round(stem_h, 1)}
        beside = (bx1 - bx0 + 4.0 + 2 * head_r, max(by1 - by0, 2 * head_r), stem_h)

    # ── colours of the parts ───────────────────────────────────────────────────────────────────────────────────
    own = _code(p, "body")
    if cookie:
        body_color = own or info["dough"]
    elif biscuit:
        body_color = own or (dough[0], dough[1])
    elif dish and not layers:
        spools = sorted(p.get("palette") or [], key=lambda f: -_light(f[1]))
        body_color = own or dish_color or ((spools[0][0], spools[0][1]) if spools else ("", "#ede6d6"))
    elif is_text:
        pal = sorted(p.get("palette") or [], key=lambda f: _light(f[1]) if medal else -_light(f[1]))
        body_color = own or ((pal[0][0], pal[0][1]) if pal else ("", "#2b2b2e" if medal else "#ede6d6"))       # letters dark, the plate light; a medal the other way round
    else:
        # the plate is the picture's lowest colour unless the visitor gives it its own: no filament is changed for it,
        # so a picture of two colours is one change, which is what the farm prints today
        body_color = own or (layers[0]["code"], layers[0]["hex"])
        spools = p.get("palette") or []
        if not own and body_kind != "image" and info["background"] != "kept" and spools:
            # a cut-out motif on a round or square plate must not vanish into it: the plate gets the filament that is
            # furthest from every colour of the motif (a snowman with a black hat ends up on blue, not on black or white)
            motif = [S.hex_lab(layer["hex"]) for layer in layers]
            pick = max(spools, key=lambda f: min(float(((S.hex_lab(f[1]) - m) ** 2).sum()) for m in motif))
            body_color = (pick[0], pick[1])
    rim_color = _code(p, "rim") or body_color
    qr_color, qr_solid = None, None
    if coded:
        qr_color, contrast = _qr_color(p, body_color, [(layer["code"], layer["hex"]) for layer in layers])
        # a code is dark on light: beside a darker plate the second colour is the ground, beside a lighter one the modules
        lighter = _light(qr_color[1]) > _light(body_color[1])
        qr2d = qr_ground - qr_dark if lighter else qr_dark
        qr_solid = qr2d.extrude(INLAY)
        body = body - qr2d.extrude(INLAY + 1).translate([0, 0, -1])
        notes["qr"].update({"code": qr_color[0], "hex": qr_color[1], "ground": bool(lighter), "contrast": round(contrast, 1)})
        if contrast < 3:
            warn.append("qr_low_contrast")

    # ── one earring becomes a pair ─────────────────────────────────────────────────────────────────────────────
    x0, y0, x1, y1 = (body2d if reach2d is None else body2d + reach2d).bounds()
    span = x1 - x0

    def laid(solid):
        one = solid.translate([-x0, -y0, 0])
        if product != "earrings":
            return one
        two = one.mirror([1, 0, 0]).translate([span, 0, 0]) if p.get("mirror", False) else one
        if face_down:
            one, two = two, one                              # turning the pair over swaps it: left is still the one that reads right
        return one + two.translate([span + GAP, 0, 0])

    parts = {"body": laid(body)}
    pieces = [("body", parts["body"])]
    paint = {"body": body_color[1]}
    listed = []
    for layer, solid in solids:
        if solid.is_empty():
            continue
        name = layer.get("part") or "color_%d" % layer["index"]
        parts[name] = laid(solid)
        pieces.append((name, parts[name]))
        paint[name] = layer["hex"]
        listed.append({"part": name, "index": layer["index"], "rgb": layer["rgb"], "code": layer["code"], "hex": layer["hex"], "share": layer["share"]})
    if qr_solid is not None:
        parts["qr"] = laid(qr_solid)
        pieces.append(("qr", parts["qr"]))
        paint["qr"] = qr_color[1]
    has_rim = rim_solid is not None
    if has_rim:
        parts["rim"] = laid(rim_solid)
        pieces.append(("rim", parts["rim"]))
        paint["rim"] = rim_color[1]
    # the one solid the price and a one-colour print are made from: everything fused, a hair of overlap between the layers
    fused = whole
    if not flush and not face_down:
        for i, (layer, solid) in enumerate(solids):
            fused = fused + layer["stack"].extrude(step + 0.01).translate([0, 0, t + i * step - 0.01])
    if has_rim and not face_down:
        fused = fused + rim_solid.translate([0, 0, -0.01])
    parts["all"] = laid(fused)
    parts["_pieces"] = {"all": pieces}
    if coded:
        parts["_shared"] = True                              # one plate, as below: the code lies in the plate's first layers
    if face_down:
        parts["_shared"] = True                              # one plate: every part where the medal has it
        # the preview shows the medal as it is worn: turned over, its face up and the number reading right
        parts["use"] = parts["all"].rotate([0, 180, 0])
        parts["_pieces"]["use"] = [(name, solid.rotate([0, 180, 0])) for name, solid in pieces]
        if pin is not None:
            # the pin of a bag charm is no part of the face: it stays as it lies, to the right of the charm and on the same floor
            beside_it = laid(pin).translate([-span, 0, -t])
            parts["use"] = laid(pinless[1]).rotate([0, 180, 0]) + beside_it
            parts["_pieces"]["use"] = [(name, laid(pinless[0]).rotate([0, 180, 0]) + beside_it if name == "body" else solid) for name, solid in parts["_pieces"]["use"]]

    # ── what the print needs ───────────────────────────────────────────────────────────────────────────────────
    # the print from the bed up, band by band: which filaments each band of layers holds. One filament in every band =
    # the colours can be changed by height; two in one band = only a printer that changes filament by itself
    bands = [(0.0, "body", [body_color] + ([(c["code"], c["hex"]) for c in listed] if flush or face_down else []) + ([rim_color] if face_down and has_rim else []) + ([qr_color] if qr_color else []))]
    if flush or face_down:
        if has_rim and not face_down:
            bands.append((t, "rim", [rim_color]))
    else:
        for i, c in enumerate(listed):
            bands.append((round(t + i * step, 2), c["part"], [(c["code"], c["hex"])] + ([rim_color] if has_rim else [])))
    filaments = []
    for _, _, held in bands:
        for code, _ in held:
            if code not in filaments:
                filaments.append(code)
    multi = any(len({code for code, _ in held}) > 1 for _, _, held in bands)
    changes = []
    if not multi:
        last = body_color[0]
        for z, part, held in bands[1:]:
            if held[0][0] != last:
                changes.append({"z": z, "part": part, "code": held[0][0], "hex": held[0][1]})
                last = held[0][0]
    thin = max((S.printability(M, layer["own"], 0.45)["thin_pct"] for layer in layers if not layer["own"].is_empty()), default=0)
    if thin > 35:
        warn.append("thin_lines")
    if mount == "through" and count:
        warn.append("magnet_shows")
    w_all, h_all = (2 * span + GAP if product == "earrings" else span), y1 - y0
    each_h = h_all
    if beside is not None:
        w_all, h_all = beside[0], beside[1]
    notes.update({
        "outer": [round(w_all, 1), round(h_all, 1), round(max(top, beside[2] if beside else 0.0, grip.bounding_box()[5] if grip is not None else 0.0), 1)], "each": [round(span, 1), round(each_h, 1), round(max(top, grip.bounding_box()[5] if grip is not None else 0.0), 1)], "copies": 2 if product == "earrings" else 1,
        "colors": listed, "body_color": {"code": body_color[0], "hex": body_color[1]}, "paint": paint, "parts": [name for name, _ in pieces],
        "filaments": len(filaments), "multi_material": bool(multi), "one_plate_required": bool((face_down or coded) and multi), "color_changes": changes, "found": info["found"], "wanted": info["wanted"],
        "background": info["background"], "source": info["source"], "warnings": warn, "thin_pct": thin, "missing_chars": info.get("missing_chars", []),
    })
    if has_rim:
        notes["rim_color"] = {"code": rim_color[0], "hex": rim_color[1]}
    if info.get("caption"):
        notes["caption"] = info["caption"]
    if biscuit:
        # where the picture's own corner lies in the model and how wide it is: strokes are stored in shares of that width
        notes["frame"] = [round(-x0, 2), round(-y0, 2), round(aw, 2)]
        notes["draw_z"] = round(top, 2)
        notes["strokes"] = len([c for c in listed if c["part"].startswith("icing_")])
    if len(changes) == 1:
        notes["color_change_mm"] = changes[0]["z"]          # one change is what the farm and the slicer projects already know
    if eyelet or grip is not None:
        # the outline the eyelet travels on, for dragging it in the preview: 120 points evenly spread along it, the
        # first one where eye_pos is 0, so a point's place in the list is the share of the way round. A medal's eyelet
        # sits on its axis and is not dragged: without the outline the page shows no grip (in the preview of a medal
        # turned face up the grip stood where the eyelet is printed, a red dot among the links)
        if not medal and not along and not coded:
            notes["outline"] = [[round(c - o, 1) for c, o in zip(S.along(travel, i / 120.0)[:2], (x0, y0))] for i in range(120)]
        notes["eyelet"]["x"], notes["eyelet"]["y"] = round(notes["eyelet"]["x"] - x0, 2), round(notes["eyelet"]["y"] - y0, 2)
        notes["eyelet"]["z"] = round(t, 2)
    if "ribbon" in notes:
        notes["ribbon"]["x"], notes["ribbon"]["y"] = round(notes["ribbon"]["x"] - x0, 2), round(notes["ribbon"]["y"] - y0, 2)
    if "magnet" in notes:
        notes["magnet"]["x"], notes["magnet"]["y"] = round(notes["magnet"]["x"] - x0, 2), round(notes["magnet"]["y"] - y0, 2)
    if product in DECORATED:
        # what a decoration is laid on (decor.py): the plate as it is printed, the middle and the width of the face
        # without its eyelet, and whether the front lies on the bed
        fx0, fy0, fx1, fy1 = face2d.bounds()
        fcx = (fx0 + fx1) / 2
        if face_down and not medal:
            fcx = mx0 + mx1 - fcx                            # the plate was turned over with its picture
        parts["_face"] = {"plate": plate2d.translate([-x0, -y0]), "t": t, "part": "body", "centre": [fcx - x0, (fy0 + fy1) / 2 - y0], "width": fx1 - fx0,
                          "face_down": face_down, "inset": (soft + 0.5) if medal else decor.MARGIN, "code": body_color[0], "hex": body_color[1]}
        if turned_up:
            notes["turned_up"] = True
    return parts, notes


# ── gingerbread with a name ──────────────────────────────────────────────────

COOKIES = ("man", "heart", "star", "tree")
ICINGS = ("wavy", "plain", "none")
DOUGH = "#b0703c"           # baked gingerbread: the plate gets the filament nearest to it


def _piped(M, cs, inset, amp, wave, width):
    """A line of icing piped along the inside of an outline: wavy (amp > 0) or plain, `width` thick."""
    import numpy as np
    J = M.JoinType.Round
    ring = S.outer_ring(cs.offset(-inset, J, 2.0, 32))
    if ring is None:
        return M.CrossSection()
    pts = S.dense(ring, 0.8)
    step = np.linalg.norm(np.roll(pts, -1, axis=0) - pts, axis=1)
    run = np.concatenate([[0.0], np.cumsum(step)[:-1]])
    total = float(step.sum())
    waves = max(6, int(round(total / wave)))
    way = np.roll(pts, -3, axis=0) - np.roll(pts, 3, axis=0)
    way /= np.maximum(np.linalg.norm(way, axis=1, keepdims=True), 1e-9)
    out = np.stack([way[:, 1], -way[:, 0]], 1)               # the ring runs counter-clockwise: out of it is to the right
    line = M.CrossSection([pts + out * (amp * np.sin(2 * np.pi * waves * run / total))[:, None]])
    return (line.offset(width / 2, J, 2.0, 8) - line.offset(-width / 2, J, 2.0, 8)).simplify(0.4)       # in drawing units: a hundredth of a millimetre on the biscuit


def _garland(M, x0, x1, y, amp, width, humps):
    """A wavy (or straight) band from x0 to x1: icing across a branch or an ankle."""
    top, bottom = [], []
    for i in range(49):
        x = x0 + (x1 - x0) * i / 48
        dy = amp * math.sin(2 * math.pi * humps * i / 48)
        top.append((x, y + dy + width / 2))
        bottom.append((x, y + dy - width / 2))
    return M.CrossSection([bottom + top[::-1]])


def _gingerbread(M, Invalid, p, width, lines, warn):
    """
    The biscuit, what is piped on it and where its name goes. Drawn in units of a thousandth of the drawing and scaled
    to the width asked for. Returns (body, icing with the name, info).
    """
    C, J = M.CrossSection, M.JoinType.Round
    kind = p.get("cookie", COOKIES[0])
    icing = p.get("icing", ICINGS[0])
    if kind not in COOKIES:
        raise Invalid("bad_choice", "cookie")
    if icing not in ICINGS:
        raise Invalid("bad_choice", "icing")
    amp = 1.0 if icing == "wavy" else 0.0
    rr = lambda x, y, w, h, r, turn=0: S.rounded_rect(M, w, h, r).translate([-w / 2, -h / 2]).rotate(turn).translate([x + w / 2, y + h / 2])      # noqa: E731
    dot = lambda x, y, r: C.circle(r, 32).translate([x, y])       # noqa: E731
    extras, top = [], None
    if kind == "man":
        body = dot(500, 770, 190) + rr(330, 260, 340, 380, 90) + rr(110, 470, 780, 130, 65) + rr(330, 50, 140, 330, 70, -12) + rr(530, 50, 140, 330, 70, 12)
        body = body.offset(25, J, 2.0, 32).offset(-25, J, 2.0, 32)
        name = (500.0, 535.0, 640.0, 92.0)                   # centre, the widest it may be, the tallest its capitals may be
        arc = [(500 + 105 * math.cos(math.radians(a)), 770 + 105 * math.sin(math.radians(a))) for a in range(205, 336, 5)]
        arc += [(500 + 79 * math.cos(math.radians(a)), 770 + 79 * math.sin(math.radians(a))) for a in range(335, 204, -5)]
        extras = [dot(430, 800, 28), dot(570, 800, 28), C([arc]), dot(500, 400, 32), dot(500, 310, 32)]
        if icing != "none":
            extras += [_garland(M, 310, 480, 160, 16 * amp, 26, 1), _garland(M, 520, 690, 160, 16 * amp, 26, 1)]
    elif kind == "heart":
        pts = []
        for i in range(160):
            t = 2 * math.pi * i / 160
            pts.append((500 + 16 * math.sin(t) ** 3 * 30, 520 + (13 * math.cos(t) - 5 * math.cos(2 * t) - 2 * math.cos(3 * t) - math.cos(4 * t)) * 30))
        body = C([pts[::-1]])
        name = (500.0, 470.0, 560.0, 130.0)
        top = (500.0, 670.0)                                 # hung by the dip between the lobes, not by one of them
    elif kind == "star":
        R, r = 520.0, 290.0
        pts = [((R if i % 2 == 0 else r) * math.cos(math.pi / 2 + i * math.pi / 5) + 500, (R if i % 2 == 0 else r) * math.sin(math.pi / 2 + i * math.pi / 5) + 480) for i in range(10)]
        body = C([pts]).offset(-30, J, 2.0, 32).offset(30, J, 2.0, 32)
        name = (500.0, 470.0, 430.0, 120.0)
    else:
        body = C([[(500, 900), (240, 580), (760, 580)]]) + C([[(500, 720), (160, 360), (840, 360)]]) + C([[(500, 530), (80, 140), (920, 140)]]) + rr(430, 30, 140, 150, 12)
        body = body.offset(-14, J, 2.0, 32).offset(28, J, 2.0, 32).offset(-14, J, 2.0, 32)
        name = (500.0, 225.0, 560.0, 90.0)
        if icing != "none":
            extras = [_garland(M, 330, 670, 455, 18 * amp, 26, 2), _garland(M, 400, 600, 650, 16 * amp, 26, 1)]
    if kind in ("heart", "star") and icing != "none":
        extras.append(_piped(M, body, 62, 16 * amp, 110, 26))
    x0, y0, x1, _ = body.bounds()
    k = width / (x1 - x0)                                    # as wide as asked, rounded corners included
    place = lambda cs: cs.translate([-x0, -y0]).scale([k, k])       # noqa: E731
    body = place(body).simplify(0.02)
    piped = None
    for extra in extras:
        piped = extra if piped is None else piped + extra
    art = place(piped) if piped is not None else C()
    missing = []
    if lines:
        try:
            text, tinfo = S.text(M, lines[:1], p.get("font"), 10)
        except S.ArtworkError as e:
            raise Invalid(e.code)
        missing = tinfo.get("missing_chars", [])
        w0, h0 = S.size(text)
        fit = min(name[2] * k / w0, name[3] * k / 10.0)
        text = S.fit(text, width_mm=w0 * fit)
        tw, th = S.size(text)
        if fit * 10.0 < 3.0:
            warn.append("name_small")                        # capitals under 3 mm: a shorter name or a wider biscuit
        art = art + text.translate([(name[0] - x0) * k - tw / 2, (name[1] - y0) * k - th / 2])
    art = art ^ body.offset(-0.8, J, 2.0, 16)
    if art.is_empty():
        raise Invalid("no_text")
    pal = p.get("palette") or []
    own = ((p.get("part_colors") or {}).get("color_1") or {}).get("code") if isinstance((p.get("part_colors") or {}).get("color_1"), dict) else None
    by_code = dict((c, h) for c, h in pal)
    white = max(pal, key=lambda f: _light(f[1])) if pal else ("", "#f4f4f2")
    code = own if own in by_code else white[0]
    hx = by_code.get(code, white[1])
    dough = min(pal, key=lambda f: float(((S.hex_lab(f[1]) - S.hex_lab(DOUGH)) ** 2).sum())) if pal else ("", DOUGH)
    bx0, by0, bx1, by1 = body.bounds()
    layers = [{"index": 1, "rgb": hx, "code": code, "hex": hx, "share": round(art.area() / max(body.area(), 1e-9), 4), "own": art, "stack": art}]
    info = {"source": "cookie", "silhouette": body, "size": [bx1 - bx0, by1 - by0], "found": 1, "wanted": 1, "background": "alpha", "missing_chars": missing,
            "body": body, "dough": (dough[0], dough[1]), "top": ((top[0] - x0) * k, (top[1] - y0) * k) if top else None}
    return layers, info


# ── a big letter with the name on it ─────────────────────────────────────────

def _room(M, cs, aspect, margin):
    """
    The biggest rectangle of the given aspect (width / height) that lies inside an outline, `margin` away from its
    edge, lying flat or turned a quarter (up a stem): (cx, cy, width, height, turned), or None when there is no room.
    """
    import numpy as np
    from PIL import Image, ImageDraw
    from scipy import ndimage
    x0, y0, x1, y1 = cs.bounds()
    cell = max(0.3, max(x1 - x0, y1 - y0) / 260)
    size = (int((x1 - x0) / cell) + 3, int((y1 - y0) / cell) + 3)
    img = Image.new("1", size, 0)
    draw = ImageDraw.Draw(img)
    rings = []
    for poly in cs.to_polygons():
        pts = [((float(x) - x0) / cell + 1, (float(y) - y0) / cell + 1) for x, y in poly]
        rings.append((sum(pts[i][0] * pts[(i + 1) % len(pts)][1] - pts[(i + 1) % len(pts)][0] * pts[i][1] for i in range(len(pts))), pts))
    for area, pts in sorted(rings, key=lambda ring: -ring[0]):      # the outer rings first, then their holes
        draw.polygon(pts, fill=1 if area > 0 else 0)
    inside = ndimage.distance_transform_edt(np.asarray(img, dtype=bool)) * cell >= margin
    best = None
    for turned, mask in ((False, inside), (True, inside.T)):
        rows = mask.shape[0]
        # heights to try, tallest first; for each one the rows that are inside for the whole height and their longest run
        for h in sorted({int(round(v)) for v in np.geomspace(3, rows, 28)}, reverse=True):
            if best is not None and h * cell <= best[0]:
                break
            band = ndimage.minimum_filter1d(mask.astype(np.uint8), h, axis=0, mode="constant") > 0
            if not band.any():
                continue
            edge = np.zeros((rows, 1), dtype=np.int8)
            d = np.diff(np.concatenate([edge, band.astype(np.int8), edge], axis=1), axis=1)
            for r in np.flatnonzero(band.any(axis=1)):
                starts, ends = np.flatnonzero(d[r] == 1), np.flatnonzero(d[r] == -1)
                i = int(np.argmax(ends - starts))
                tall = min(h * cell, (ends[i] - starts[i]) * cell / aspect)       # its height limits the text, or its width
                if best is None or tall > best[0]:
                    best = (tall, (starts[i] + ends[i]) / 2, float(r), turned)
    if best is None:
        return None
    tall, cx, cy, turned = best
    if turned:
        cx, cy = cy, cx
    return x0 + (cx - 1) * cell, y0 + (cy - 1) * cell, tall * aspect, tall, turned


def _name_letter(M, Invalid, p, width, lines, warn):
    """
    The first letter of a name, big and thick, with the whole name written on it where the letter has the most room:
    across a bar or up a stem. Returns (layers, info) like _gingerbread.
    """
    C, J = M.CrossSection, M.JoinType.Round
    name = lines[0] if lines else ""
    initial = (str(p.get("initial") or "").strip() or name)[:1].upper()
    if not initial:
        raise Invalid("no_text")
    height = _num(Invalid, p, "height", 120)
    try:
        letter, linfo = S.text(M, [initial], p.get("letter_font") or p.get("font"), 100)
        letter = S.fit(letter, height_mm=height).simplify(0.02)
        missing = list(linfo.get("missing_chars", []))
        art = C()
        if name:
            text, tinfo = S.text(M, [name], p.get("font"), 10)
            missing += [c for c in tinfo.get("missing_chars", []) if c not in missing]
            tw, th = S.size(text)
            place = _room(M, letter, tw / th, 1.5)
            if place is None or place[3] < 2.0:
                warn.append("name_no_room")
            else:
                cx, cy, w, h, turned = place
                if h < 4.0:
                    warn.append("name_small")
                text = S.fit(text, width_mm=w).translate([-w / 2, -h / 2])
                art = (text.rotate(90) if turned else text).translate([cx, cy]) ^ letter.offset(-0.6, J, 2.0, 16)
    except S.ArtworkError as e:
        raise Invalid(e.code)
    if missing and letter.is_empty():
        raise Invalid("no_text")
    pal = p.get("palette") or []
    by_code = dict((c, h) for c, h in pal)
    chosen = (p.get("part_colors") or {}).get("color_1")
    own = chosen.get("code") if isinstance(chosen, dict) else None
    light = max(pal, key=lambda f: _light(f[1])) if pal else ("", "#f4f4f2")
    dark = min(pal, key=lambda f: _light(f[1])) if pal else ("", "#1b1b1d")
    code = own if own in by_code else light[0]
    hx = by_code.get(code, light[1])
    x0, y0, x1, y1 = letter.bounds()
    layers = [] if art.is_empty() else [{"index": 1, "rgb": hx, "code": code, "hex": hx, "share": round(art.area() / max(letter.area(), 1e-9), 4), "own": art, "stack": art}]
    info = {"source": "letter", "silhouette": letter, "size": [x1 - x0, y1 - y0], "found": 1, "wanted": 1, "background": "alpha", "missing_chars": missing,
            "body": letter, "dough": (dark[0], dark[1]), "top": None}
    return layers, info


# ── a biscuit with icing piped by hand ───────────────────────────────────────

ROUND = 1.5                 # the top edge of a biscuit is rounded by this much
MAX_STROKES, MAX_ICINGS = 60, 6


def _rounded_top(M, outline, t, r):
    """A plate whose top edge is a quarter round, in steps a layer high: a biscuit, not a slab."""
    steps = max(3, int(round(r / 0.25)))
    solid = outline.extrude(t - r)
    for i in range(steps):
        inset = r * (1 - math.sqrt(1 - ((i + 0.5) / steps) ** 2))
        ring = outline.offset(-inset, M.JoinType.Round, 2.0, 16) if inset > 0.01 else outline
        solid = solid + ring.extrude(r / steps + 0.01).translate([0, 0, t - r + r * i / steps - 0.01])
    return solid


def _stroke(M, pts, w, tip):
    """
    One stroke of the piping bag as an outline: a ribbon `w` wide along the points, round or flat at its ends, a row of
    dots, a row of sweets (round, nearly three times as wide as the line) or a scatter of sprinkles (little rods lying
    every which way along the stroke, always the same way for the same stroke).
    """
    import numpy as np
    C = M.CrossSection
    kept = []
    for x, y in pts:                                         # a hand gives a point every pixel: one every 0.3 mm draws the same line
        if not kept or math.hypot(x - kept[-1][0], y - kept[-1][1]) >= 0.3:
            kept.append((x, y))
    if not kept:
        return None
    def rod(x, y, k):
        """A sprinkle: a little rod at (x, y), turned and nudged by its number so that no two lie alike."""
        turn = (k * 97) % 180
        dx, dy = ((k * 53) % 17 / 8.0 - 1.0) * 0.8 * w, ((k * 31) % 13 / 6.0 - 1.0) * 0.8 * w
        long, wide = 2.2 * w, max(0.9, 0.45 * w)
        return (C.circle(wide / 2, 12).translate([-long / 2 + wide / 2, 0]) + C.circle(wide / 2, 12).translate([long / 2 - wide / 2, 0])).hull().rotate(turn).translate([x + dx, y + dy])

    if len(kept) == 1:
        if tip == "sprinkles":
            return C.batch_boolean([rod(kept[0][0], kept[0][1], k) for k in range(5)], M.OpType.Add)
        return C.circle({"dots": 0.6 * w, "candy": 1.4 * w}.get(tip, w / 2), 32).translate(list(kept[0]))
    a = np.array(kept, dtype=np.float64)
    if tip in ("dots", "candy", "sprinkles"):
        seg = np.linalg.norm(np.diff(a, axis=0), axis=1)
        run = np.concatenate([[0.0], np.cumsum(seg)])
        out = None
        for k, s in enumerate(np.arange(0.0, run[-1] + 1e-6, {"candy": 3.4 * w, "sprinkles": 1.2 * w}.get(tip, max(1.7 * w, 1.0)))):
            i = int(min(np.searchsorted(run, s, side="right") - 1, len(seg) - 1))
            p = a[i] + (a[i + 1] - a[i]) * ((s - run[i]) / max(seg[i], 1e-9))
            dot = rod(float(p[0]), float(p[1]), k) if tip == "sprinkles" else C.circle(1.4 * w if tip == "candy" else w / 2, 32 if tip == "candy" else 20).translate([float(p[0]), float(p[1])])
            out = dot if out is None else out + dot
        return out
    way = np.gradient(a, axis=0)
    way /= np.maximum(np.linalg.norm(way, axis=1, keepdims=True), 1e-9)
    side = np.stack([-way[:, 1], way[:, 0]], 1) * (w / 2)
    left, right = a + side, a - side
    ring = [tuple(p) for p in left]
    if tip == "round":                                       # half a circle round the end, from the left edge to the right one
        base = math.atan2(side[-1][1], side[-1][0])
        ring += [(a[-1][0] + w / 2 * math.cos(base - math.pi * k / 8), a[-1][1] + w / 2 * math.sin(base - math.pi * k / 8)) for k in range(1, 8)]
    ring += [tuple(p) for p in right[::-1]]
    if tip == "round":
        base = math.atan2(-side[0][1], -side[0][0])
        ring += [(a[0][0] + w / 2 * math.cos(base - math.pi * k / 8), a[0][1] + w / 2 * math.sin(base - math.pi * k / 8)) for k in range(1, 8)]
    return C([np.array(ring, dtype=np.float64)], M.FillRule.NonZero)


def _icing(M, p, unit, clip):
    """
    The strokes the visitor drew, one layer for each filament they were drawn in, in the order the filaments first
    appear (a colour used later lies higher). Points are in shares of the picture's width: the drawing keeps its place
    when the biscuit is made bigger.
    """
    groups = []
    for s in (p.get("strokes") or [])[:MAX_STROKES]:
        if not isinstance(s, dict):
            continue
        try:
            pts = [(float(x) * unit, float(y) * unit) for x, y in (s.get("p") or [])[:300]]
            w = min(4.0, max(1.5, float(s.get("w", 2.5))))
        except (TypeError, ValueError):
            continue
        shape = _stroke(M, pts, w, str(s.get("t", "round")))
        if shape is None or shape.is_empty():
            continue
        code = str(s.get("c") or "")
        for group in groups:
            if group[0] == code:
                group[2] = group[2] + shape
                break
        else:
            if len(groups) < MAX_ICINGS:
                groups.append([code, str(s.get("h") or "#f4f4f2"), shape])
    layers = []
    whole = max(clip.area(), 1e-9)
    for n, (code, hx, cs) in enumerate(groups):
        cs = (cs ^ clip).simplify(0.02)
        if cs.is_empty():
            continue
        layers.append({"index": 10 + n + 1, "part": "icing_%d" % (n + 1), "rgb": hx, "code": code, "hex": hx, "share": round(cs.area() / whole, 4), "own": cs, "stack": cs})
    return layers


# ── cake topper ──────────────────────────────────────────────────────────────

TEMPLATES = ("number", "heart", "star", "circle", "none")
STICK = 4.0                 # how wide a stick of the topper is: printed flat, it must not snap when pushed into a cake


def _topper(M, Invalid, p, width, lines, warn):
    """
    A number or a shape with a name written across it and one or two sticks under it: everything one flat piece, the
    name raised in a second colour. Returns (layers, info) like _gingerbread.
    """
    C, J = M.CrossSection, M.JoinType.Round
    template = p.get("template", TEMPLATES[0])
    if template not in TEMPLATES:
        raise Invalid("bad_choice", "template")
    name = lines[0] if lines else ""
    number = str(p.get("number") or "").strip()[:3]
    missing, back = [], None
    try:
        if template == "number" and number:
            back, binfo = S.text(M, [number], p.get("letter_font") or p.get("font"), 100)
            missing += binfo.get("missing_chars", [])
        elif template == "heart":
            back = C([[(16 * math.sin(t) ** 3, 13 * math.cos(t) - 5 * math.cos(2 * t) - 2 * math.cos(3 * t) - math.cos(4 * t)) for t in (2 * math.pi * (160 - i) / 160 for i in range(160))]])
        elif template == "star":
            back = C([[((10 if i % 2 == 0 else 5.2) * math.cos(math.pi / 2 + i * math.pi / 5), (10 if i % 2 == 0 else 5.2) * math.sin(math.pi / 2 + i * math.pi / 5)) for i in range(10)]])
        elif template == "circle":
            back = C.circle(10, 128)
        text = None
        if name:
            text, tinfo = S.text(M, [name], p.get("font"), 10)
            missing += [c for c in tinfo.get("missing_chars", []) if c not in missing]
    except S.ArtworkError as e:
        raise Invalid(e.code)
    if back is None and text is None:
        raise Invalid("no_text")
    art = C()
    if back is not None:
        back = S.fit(back, width_mm=width)
        if template == "star":
            back = back.offset(-1.5, J, 2.0, 24).offset(1.5, J, 2.0, 24)
        bw, bh = S.size(back)
        body = back
    if text is not None:
        tw0, th0 = S.size(text)
        tw = width * (_num(Invalid, p, "text_size", 90) / 100.0 if back is not None else 1.0)
        text = S.fit(text, width_mm=tw)
        th = th0 * tw / tw0
        if th < 5.0:
            warn.append("name_small")
        cx, cy = (bw / 2, bh / 2 + bh * _num(Invalid, p, "text_y", -10) / 100.0) if back is not None else (tw / 2, th / 2)
        text = text.translate([cx - tw / 2, cy - th / 2])
        # under the name lies a fattened copy of it: letters that reach beyond the shape still have something to stand on
        fat = text.offset(max(1.2, th * 0.06), J, 2.0, 16)
        body = (back + fat) if back is not None else fat
        art = text
    body, links = S.joined(M, body.simplify(0.02), 1.0, 2.4)
    if links:
        warn.append("pieces_tied")
    # sticks: from inside the piece down to a common tip line, where the piece has material above them
    x0, y0, x1, y1 = body.bounds()
    length, count = _num(Invalid, p, "spike", 60), int(_num(Invalid, p, "spikes", 2))
    bottom = y0 - length
    for share in ((0.5,) if count == 1 else (0.3, 0.7)):
        x = x0 + (x1 - x0) * share
        for _ in range(12):                                  # a place with nothing above it (the gap of a heart, a space in a name): move towards the middle
            above = body ^ C.square([STICK, y1 - y0 + 2]).translate([x - STICK / 2, y0 - 1])
            if above.area() > STICK * 2:
                break
            x += (x0 + x1 - 2 * x) * 0.15
        top = above.bounds()[1] + 3.0 if not above.is_empty() else y0 + 3.0
        body = body + C([[(x - STICK / 2, top), (x - STICK / 2, bottom + 6), (x, bottom), (x + STICK / 2, bottom + 6), (x + STICK / 2, top)]])
    pal = p.get("palette") or []
    by_code = dict((c, h) for c, h in pal)
    chosen = (p.get("part_colors") or {}).get("color_1")
    own = chosen.get("code") if isinstance(chosen, dict) else None
    light = max(pal, key=lambda f: _light(f[1])) if pal else ("", "#f4f4f2")
    dark = min(pal, key=lambda f: _light(f[1])) if pal else ("", "#1b1b1d")
    code = own if own in by_code else light[0]
    hx = by_code.get(code, light[1])
    bx0, by0, bx1, by1 = body.bounds()
    move = [-bx0, -by0]
    body, art = body.translate(move), (art.translate(move) if not art.is_empty() else art)
    layers = [] if art.is_empty() or back is None else [{"index": 1, "rgb": hx, "code": code, "hex": hx, "share": round(art.area() / max(body.area(), 1e-9), 4), "own": art, "stack": art}]
    info = {"source": "topper", "silhouette": body, "size": [bx1 - bx0, by1 - by0], "found": 1, "wanted": 1, "background": "alpha", "missing_chars": missing,
            "body": body, "dough": (dark[0], dark[1]), "top": None}
    return layers, info


BUILDERS = {product: (lambda M, Invalid, p, product=product: build(M, Invalid, p, product)) for product in PRODUCTS}
