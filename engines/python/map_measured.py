#!/usr/bin/env python3
"""
A faithful model of a place in Czechia from the state survey's open measurements (ČÚZK, CC BY 4.0), for /tools/map
(type "place", docs/W.md section 10). The PHP side (App\\Domain\\Tools\\MapCuzk) has fetched everything and put it on
disk; nothing here touches the network.

  map_measured.py build <params.json> <out.stl>    {ok, bbox, volume_mm3, area_mm2, triangles, notes}
  map_measured.py check <map.stl> [z_from]         {ok, empty, floating, top}: what a slicer would refuse in a finished solid

params.json:
  {"center": [lat, lon], "side_m": 250, "raster_px": 500,
   "dmp": [{"path", "x", "y", "w", "h"}],        surface heights with roofs and trees, 0.5 m a pixel, float TIFF tiles
   "dmr": [...],                                  bare ground, the same grid
   "orto": {"px": 1000, "tiles": [...]},          the aerial photograph (JPEG tiles)
   "layers": {"ruian": path, "buildings": path, "sheds": path, "roads": {"79": path, "80": .., "84": .., "83": ..},
              "streams": path, "water": path},    GeoJSON features (WGS 84) of the window, as ArcGIS answers
   "monuments": [{"id", "name", "lat", "lon", "stl", "kind": "building"|"point", "size_m", "height_m"}],
   "font": "<ttf>", "params": {"size": 180, "exaggeration": 1.5, "trees": true, "name": "", "cell": null},
   "detail": {"lines": true,                      the topographic map in detail (docs/W.md section 15): streams, roads by
                                                  class and railways at widths a nozzle prints, tracks and footpaths a part
                                                  of their own; reads layers.paths, layers.rail {"75", "76"} and attributes
              "land": {"step": 0.2, "levels": {"field": 0, "meadow": 1, "orchard": 1, "garden": 1}, "fence": 0.6, "furrow": 0.2},   kinds of land as steps of height
                                                  (layers.landuse {kind: [paths]}), all in the ground's colour
              "spans": true,                      pipelines, the map's bridges, footbridges found by their height (layers.pipes, layers.bridges)
              "open_spans": true,                 which way goes over by the measured surface, an open passage under the deck,
                                                  piers and fins under a long opening (docs/W.md "Otevřené mosty"); needs spans
              "tools": 8}}                        parts of the colour file share the filaments of such a printer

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
MIN_W = 0.9              # mm: the narrowest wall a 0.4 mm nozzle prints with two sides; thinner parts are thickened or cut flat
SLAB = 0.2               # mm: a layer; the finished solid is looked through every half of it for layers a slicer would find empty
PRINT_OPEN = 0.45        # mm: what is narrower than this is nothing to the slicer (it leaves the layer empty and refuses the print)
PRINT_THIN = 0.36        # mm: what the slicer may still lay as one thin line (a 0.44 mm finial was printed, a 0.38 mm neck was not)
# what the design shows, each in one colour of a small fixed palette (docs/W.md section 12); "ground" is grass
PARTS = ("ground", "field", "paved", "roads", "paths", "rail", "water", "roof_red", "roof_brown", "roof_dark", "roof_light", "monuments", "trees")
COLOURS = {"ground": "#70A554", "field": "#CDB978", "paved": "#A8A8A2", "roads": "#5F5F64", "paths": "#E6D9B4", "rail": "#35353A", "water": "#3F7FD0", "roof_red": "#B2543A",
           "roof_brown": "#765244", "roof_dark": "#545860", "roof_light": "#C4C4C0", "monuments": "#D9CFB8", "trees": "#2E6E37"}
# the lines of the topographic map in detail (params.detail.lines, docs/W.md section 15): no line of the model is narrower than
# a 0.4 mm nozzle draws surely, whatever the scale. A road, a railway or a stream is at least MIN_LINE wide (three lines of the
# nozzle) and at least four cells of the grid, a field track or a footpath MIN_PATH (two lines) and three cells
MIN_LINE, MIN_PATH = 1.2, 0.9
PATH_DEPTH = 0.2         # mm: a track or a footpath lies one layer under the ground (a road two: DEPTH)
RAIL_RISE = 0.4          # mm: a railway's bed stands two layers above the ground
RAIL_DASH = 1.8          # mm: a railway is drawn in pieces this long with gaps as long (the map sign of a railway): the gaps are
                         # paved ground, so a railway is told from a road by its shape, in one colour and in the roads' filament
FENCE_WIDE = 0.8         # mm: a garden's fence at its foot, at least three cells (params.detail.land.fence is its height)
HOUSE_LEAST = 16.0       # m2: a building this large is a house (a cottage too): a garden lot with none goes to the garden next to it
FURROW = 1.8             # mm: from one furrow of a field to the next (params.detail.land.furrow is its height)
SHED_H = (2.1, 6.0)      # m over the ground: a shed or a cottage found by its measured height (params.detail.sheds)
SHED_AREA = (6.0, 80.0)  # m2 of such a find
SHED_LONG = 3.5          # it is no longer than this many times its width (a hedge or a wall is)
SHED_ROUGH = 0.35        # m: its top lies this close to a plane (a tree's crown does not)
FOOTBRIDGE_UP = 1.0      # m over the water: a footbridge found by its measured height (params.detail.spans)
FOOTBRIDGE_LONG = 8.0    # m: the shortest such find
PIPE_RISE = 0.6          # mm: a pipeline stands this much over the ground and over the level top of its span
SPAN_MOST = 12.0         # mm: no span is lifted more than this over the measured ground
DECK_UP = 2.0            # m over the ground: a way that runs this high on a smooth measured surface is carried on a deck (params.detail.open_spans)
DECK_LONG = 4.0          # m: the shortest such run
DECK_JOIN = 1.4          # m: the measured surface on the deck and on the ground before it differ by no more (plus 8 cm a metre): the way
                         # that runs on to the deck goes over, the way whose surface jumps up to it goes under
DECK_SIDE = 12.0         # m: how far from a way's own strip the measured deck may reach to the side (a wide bridge with pavements)
DECK_SLAB = 0.8          # mm: the deck's slab over an open passage (four layers: one bridged, three sound)
DECK_CLEAR = 0.8         # mm: the least height of an open passage (four layers); lower and the span stays solid
RAISE_MOST = 1.6         # mm: a long deck of a generalised map is lifted this much at most over what was measured (cartographic exaggeration)
RAISE_RAMP = 8.0         # mm: the lift dies away to nothing over this length (or 45 % of the deck) toward both ends
SPAN_FREE = 10.0         # mm: the longest opening the slab bridges alone (the farm's bridges: supports_tool.py, max_bridge_length 10)
FIN_WIDE = 0.45          # mm: a fin under a long deck (one line of a 0.4 mm nozzle, snapped off after the print) …
FIN_GAP = 0.2            # mm: … ends one layer under the slab
FIN_TALL = 5.5           # mm: a fin taller than this is two lines thick (one line that tall sways under the nozzle)
PIER_WIDE = 0.9          # mm: a pier under a long deck where it can stand on dry land (two lines, it stays)
FOOTBRIDGE_OVER = 4.0    # m over a road or a railway: a footbridge found by its measured height
UNDER_CROWN = 0.6        # a house with more of its footprint than this under tree crowns in the photograph was not measured
UNDER_HOUSE = 4.0        # m: the height such a house is given (a cottage: nothing better is known)
LAND_LEAST = 30.0        # mm2: a piece of land smaller than this gets no step of its own (params.detail.land)
# parts that take another part's filament when the printer has fewer tools than the design has colours, in this order
# (the first pair whose both parts are there is joined, until the count fits): [part, the part whose filament it takes]
# the owner, 6 Dec 2026: "budovy se nesmí spojovat s cestami, cesty musí mít samostatnou barvu, zpevněné plochy a pěšiny také":
# the roads, the paved ground and the paths each keep a filament of their own and a house never takes theirs. Parts join only
# their own kind: the railway the roads, a field the ground, a monument and the roofs the roofs, the trees the ground last
SHARE = (("rail", "roads"), ("field", "ground"), ("monuments", "roof_light"), ("monuments", "roof_dark"), ("monuments", "roof_red"),
         ("roof_brown", "roof_red"), ("roof_light", "roof_dark"), ("roof_dark", "roof_red"), ("trees", "ground"))
# never joined, whatever the count: a filament of its own for each (the rest joins the ground only on a printer with too few tools)
OWN = ("roads", "paved", "paths")
ROOF0 = PARTS.index("roof_red")
# towers (the owner, 6 Dec 2026: "věže jsou dominanty, musí být vždy"): a fitted roof reaches the 97th percentile of a house's
# measured heights, and a tower is a few per cent of a church's footprint, so it was cut off at the nave's roof. What stands
# clearly over the rest of the house is a tower and is built as it was measured (docs/W.md section 10)
TOWER_BODY = 85          # percentile of a house's measured heights that is its body (the roofs a tower stands over)
TOWER_RISE = 5.0         # m: a tower's points stand this much over the body …
TOWER_PEAK = 8.0         # m: … its top at least this much …
TOWER_LEAST = 12.0       # m: … and this high over the ground (a chimney, a dormer, a lift's housing are none)
TOWER_AREA = 6.0         # m2: what is smaller where it leaves the body is a chimney or a lamp
TOWER_WIDE = 2.0         # m: as wide at least (a sliver along an outline is the wall of a taller neighbour)
TOWER_LEAF = 0.5         # share of a tower's points green as leaves: more is a tree's crown over the roof
TOWER_SPILL = 0.35       # share of the ground round it (2 m, outside any outline) as high as its half: more is a crown
SKIN = 0.8               # mm: how thick a monument's roof is as a body of its own in the colour file
UNDER, UNDER_TOL = 0.9, 0.25   # mm: how deep under the ground a house, a tree or a colour patch reaches, and how roughly its underside is drawn
# generalisation by the scale of the print (params.detail.generalise; the owner, 13 Dec 2026: "u mapy nad 500 m se detaily
# tisknou docela špatně"): what decides is how many metres one millimetre of the print stands for, not the window alone
# (1 km on a 360 mm plate is fine detail again). The two limits come from the nozzle: MIN_W (0.9 mm, two lines) is the
# narrowest thing that prints as itself.
GEN_DETAILED = 3.0       # m a mm: up to here the smallest thing the detailed map draws (a shed 2.7 m wide, a fence) is still MIN_W wide
GEN_MEDIUM = 9.0         # m a mm: up to here a family house (8 m) is still MIN_W wide; above it a house is no body of its own
# what a level does, lengths in mm of the print (so they follow the nozzle at any scale), heights of houses in metres
GEN = {
    1: {"name": "medium",
        "houses": {"gap": 0.9, "least": 1.2, "drop": 1.0, "up": 1.5, "up_most": 12.0, "roof_smooth": 0.2, "rise": 0.8},
        "trees": {"wide": 1.2, "wood": 4.0, "single": 1.5, "single_m": 10.0},
        "stub": {"other": 8.0, "street": 8.0, "track": 12.0, "field": 25.0, "foot": 25.0}, "net": {"field": 40.0, "foot": 60.0}, "drop": (),
        "raise_long": 10.0, "stream": 15.0, "pond": 2.0, "clear": 1.2, "paved": 4.0, "land": 60.0, "pipes": True, "furrow": True},
    2: {"name": "coarse",
        "houses": {"gap": 1.2, "least": 1.2, "drop": 0.5, "up": 2.0, "up_most": 12.0, "roof_smooth": 0.6, "rise": 0.8},
        "trees": {"wide": 1.5, "wood": 6.0, "single": 0.0, "single_m": 0.0},
        "stub": {"other": 20.0, "street": 20.0, "track": 40.0}, "net": {}, "drop": ("field", "foot"),
        "raise_long": 10.0, "stream": 40.0, "pond": 3.0, "clear": 0.0, "paved": 12.0, "land": 120.0, "pipes": False, "furrow": True},
}
DECK_PARTS = ("paved", "roads", "paths", "rail")      # what a deck's cells are painted as (the deck beside its ways is paved)
DESIGN_MOST = 1500000    # triangles: the colour file stays under this (the site reads the colours of a 3MF up to 2 000 000)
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


def heights(tiles, n, what, span=None):
    """
    Heights of the window and where they are missing. A window over the state border (or over a hole in the survey) is
    still built when at least 40 % of it is measured: the rest takes the height of the nearest measured point, so
    there is no cliff, and nothing stands on it (the caller keeps houses and trees off `bad`).
    """
    from scipy import ndimage
    a = mosaic(tiles, n)
    lo, hi = (float(span[0]), float(span[1])) if span else (-1000.0, 9000.0)
    bad = ~np.isfinite(a) | (a < lo) | (a > hi)
    if bad.any() and not bad.all():
        # the survey's server blends its "nothing here" into the last measured points (at Český Těšín the band holds zeros,
        # 45 m and 1e32 m beside the true 271 m): three points next to a hole are not believed either
        bad = ndimage.binary_dilation(bad, iterations=3)
    if bad.mean() > 0.6:
        raise Invalid("no_measurements", "%s: %d %% of the window has no height" % (what, round(100 * bad.mean())))
    if bad.any():
        idx = ndimage.distance_transform_edt(bad, return_distances=False, return_indices=True)
        a = a[idx[0], idx[1]]
    return a, bad


def features(path, keep=None):
    """
    Features of one layer: (kind, rings or lines of (lat, lon)). `keep`: a rule over a feature's attributes (the
    provider stores them for the layers whose kind matters; {} when it stored none), false = the feature is left out.
    """
    if not path or not os.path.exists(path):
        return []
    with open(path, encoding="utf-8") as fh:
        doc = json.load(fh)
    res = []
    sw = lambda line: [(pt[1], pt[0]) for pt in line]
    for ft in doc.get("features", []):
        if keep is not None and not keep(ft.get("properties") or {}):
            continue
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


def share_tools(parts, most):
    """
    The filaments of a printer with `most` tools for a design of `parts`: [[part, …]] a tool, the first part of each
    names its colour. Parts are joined by SHARE (the closest colours first) until they fit; what still does not fit
    joins the ground.
    """
    tools = [[w] for w in parts]
    at = lambda w: next((t for t in tools if w in t), None)
    for a, b in SHARE:
        if most <= 0 or len(tools) <= most:
            break
        ta, tb = at(a), at(b)
        # a part that already took another's filament stays there ("monuments" → "paved" is only for a map without light roofs)
        if ta is not None and tb is not None and ta is not tb and ta[0] == a:
            tb += ta
            tools.remove(ta)
    while most > 0 and len(tools) > most:
        # the last tool that is not a road, the paved ground or a path joins the ground (the first tool)
        last = next((t for t in reversed(tools[1:]) if t[0] not in OWN), None)
        if last is None:
            break
        tools.remove(last)
        tools[0] += last
    return tools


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


# ── colours by what is really there (docs/W.md section 12): a small fixed palette, the photograph and the land-use map ──

def hsv(rgb):
    """Hue (0..1), saturation, value of colours 0..1, any shape (..., 3)."""
    r, g, b = rgb[..., 0], rgb[..., 1], rgb[..., 2]
    v = rgb.max(-1)
    d = v - rgb.min(-1)
    dd = np.maximum(d, 1e-6)
    h = np.where(v == r, ((g - b) / dd) % 6, np.where(v == g, (b - r) / dd + 2, (r - g) / dd + 4)) / 6.0
    return np.where(d < 1e-6, 0.0, h), d / np.maximum(v, 1e-6), v


def polygons_mask(paths, px, N, keep=None):
    """The polygons of some layers drawn into one picture of the window (holes cut out); None when there are no layers."""
    from PIL import Image, ImageDraw
    paths = [p_ for p_ in (paths or []) if p_ and os.path.exists(p_)]
    if not paths:
        return None
    im = Image.new("L", (N, N), 0)
    d = ImageDraw.Draw(im)
    for path in paths:
        for kind, rings in features(path, keep):
            if kind != "poly":
                continue
            for r, ring in enumerate(rings):
                pts = [px(a_, b_) for a_, b_ in ring]
                if len(pts) >= 3:
                    d.polygon(pts, fill=255 if r == 0 else 0)
    return np.array(im) > 0


def drop_small(cls, k, least, into=255):
    """Patches of class k smaller than `least` pixels are given to `into` (255 = undecided)."""
    from scipy import ndimage
    lab_, n_ = ndimage.label(cls == k)
    if n_:
        size = np.bincount(lab_.ravel())
        small = size < least
        small[0] = False
        cls[small[lab_]] = into
    return cls


def ground_classes(rgb, land, M, skip, tall=None):
    """
    What the bare ground is, pixel by pixel: 0 grass, 1 field, 2 paved. `rgb` is the aerial photograph (N × N × 3,
    0..255), `land` the land-use map as masks {field, grass, paved, built} (any may be None), `skip` what is not
    ground at all (houses with a margin, roads, water): it neither votes nor lends its colour to its neighbours.

    The photograph says: green by its colour (an index like the one made with infra-red, here from red, green and blue:
    2g − r − b over the sum) is grass whatever its brightness; grey (hardly any colour, and not green) is paved; the
    colour of dry soil or sand is a field. A shadow is none of them: it is left undecided and takes the class of the
    nearest ground that is lit, so the shadow of a house is not paving and the shadow of a wood is not a road.
    The land-use map is believed first where it speaks: arable land is a field (green in June, brown in March: the
    same field), a garden, a meadow, kept greenery and a wood are grass unless a large paved patch shows in them,
    a car park is paved, and only ground the map says nothing about is left to the photograph alone. Small patches
    go to what surrounds them: paving under 40 m² (150 m² inside a garden), a field under 300 m².
    """
    from scipy import ndimage
    G, F, P, U = 0, 1, 2, 255
    w = (~skip).astype(np.float32)
    sig = max(1.0, 1.5 / M)
    den = np.maximum(ndimage.gaussian_filter(w, sig), 1e-3)
    sm = np.stack([ndimage.gaussian_filter(rgb[:, :, k_].astype(np.float32) * w, sig) / den for k_ in range(3)], axis=2) / 255.0
    r, g, b = sm[..., 0], sm[..., 1], sm[..., 2]
    tot = r + g + b + 1e-6
    v = sm.max(2)
    s = (v - sm.min(2)) / np.maximum(v, 1e-6)
    exg = (2 * g - r - b) / tot
    wide = ndimage.gaussian_filter(v, 12.0 / M)
    shadow = (v < 0.2) | (v < 0.55 * wide)
    veg = (v > 0.07) & ((exg > 0.035) | ((g >= r) & (g > b) & (s > 0.10)))
    grey = ~veg & ~shadow & (s < 0.17) & (exg < 0.03) & (v > 0.3)
    soil = ~veg & ~shadow & ~grey & (r > g) & (g >= b) & (s >= 0.17)
    cls = np.full(rgb.shape[:2], U, np.uint8)
    cls[veg] = G
    cls[grey] = P
    cls[soil] = F
    none = np.zeros(cls.shape, bool)
    pf, pg, pp, pb = (land.get(k_) if land.get(k_) is not None else none for k_ in ("field", "grass", "paved", "built"))
    spoken = pf | pg | pp | pb
    cls[pg & (cls == F)] = G                                 # dry grass in a meadow or a garden is still grass
    cls[pb & (cls == F)] = P                                 # sand and gravel inside a settlement: a yard
    cls[pp & (cls != G)] = P                                 # a car park, but for the green in it
    # paving must be a patch of some size, a larger one where the map says garden or meadow
    lab_, n_ = ndimage.label(cls == P)
    if n_:
        size = np.bincount(lab_.ravel(), minlength=n_ + 1).astype(np.float64)
        in_green = np.bincount(lab_.ravel(), weights=pg.ravel().astype(np.float64), minlength=n_ + 1)
        least = np.where(in_green > 0.5 * size, 150.0, 40.0) / (M * M)
        small = size < least
        small[0] = False
        cls[small[lab_] & ~pp] = U
    # arable land is a field whatever grows on it. The map's layer also holds "other ground not named": a piece of it
    # counts as arable when it is large and nothing stands on it (no trees, no sheds: `tall`)
    lab_, n_ = ndimage.label(pf)
    for i in range(1, n_ + 1):
        piece = lab_ == i
        open_ = piece & ~skip
        if open_.sum() * M * M >= 3000 and (tall is None or float(tall[open_].mean()) < 0.05):
            cls[piece & (cls != P)] = F
    cls = drop_small(cls, F, int(300 / (M * M)))             # a field outside arable land: only a large one
    cls[skip] = U
    if (cls != U).any():
        idx = ndimage.distance_transform_edt(cls == U, return_distances=False, return_indices=True)
        cls = cls[idx[0], idx[1]]
    else:
        cls[:] = G
    # no speckle: the commonest class around wins, then what is still too small to print as a patch goes to its surroundings
    size = int(3.0 / M) | 1
    votes = np.stack([ndimage.uniform_filter((cls == k_).astype(np.float32), size) for k_ in (G, F, P)], axis=0)
    cls = votes.argmax(0).astype(np.uint8)
    for k_, least in ((P, 25), (F, 150), (G, 25)):
        cls = drop_small(cls, k_, int(least / (M * M)))
    if (cls == U).any() and (cls != U).any():
        idx = ndimage.distance_transform_edt(cls == U, return_distances=False, return_indices=True)
        cls = cls[idx[0], idx[1]]
    cls[cls == U] = G
    return cls


def roof_class(pix):
    """
    One of four roof colours for the pixels of one roof (n × 3, 0..255): 0 red tile, 1 brown, 2 dark, 3 light.
    The pixels vote one by one by their hue and saturation, not by their brightness: a sunlit red roof is pale and a
    shaded one dark, both are red. Pixels in shadow do not vote (unless hardly anything else is left), nor do the few
    brightest ones (skylights, sheet metal, glare).
    """
    c = pix.astype(np.float32) / 255.0
    h, s, v = hsv(c)
    top = float(np.percentile(v, 90))
    lit = (v > 0.16) & (v > 0.4 * top)
    if lit.sum() < max(4, 0.25 * len(v)):
        lit = v > 0.08                                       # a roof all in shadow: the whole of it
    if lit.sum() < 3:
        return 2
    h, s, v, c = h[lit], s[lit], v[lit], c[lit]
    warm = ((h < 0.105) | (h > 0.93)) & (c[:, 0] - c[:, 2] > 0.07)       # red to orange-brown
    red = warm & (s > 0.24)
    if red.mean() > 0.3 or (warm.mean() > 0.5 and float(np.median(s[warm])) > 0.2):
        m_ = red if red.sum() >= 3 else warm
        vv, ss = float(np.median(v[m_])), float(np.median(s[m_]))
        return 0 if (vv > 0.42 and ss > 0.3) or ss > 0.42 else 1
    if warm.mean() > 0.45 and float(np.median(v)) < 0.55:
        return 1
    return 3 if float(np.median(v)) > 0.56 else 2


def roof_classes(rgb, lab, M):
    """The roof colour of every outline of `lab` (1..n): an array of classes by label (index 0 unused)."""
    from scipy import ndimage
    n_ = int(lab.max())
    out = np.full(n_ + 1, 3, np.int8)
    inner = ndimage.binary_erosion(lab > 0, iterations=max(1, int(round(0.75 / M))))      # the photograph leans a little: keep off the edges
    for i, sl in enumerate(ndimage.find_objects(lab)):
        if sl is None:
            continue
        b = lab[sl] == i + 1
        bi = b & inner[sl]
        pick = bi if bi.sum() >= max(6, 0.3 * b.sum()) else b
        if pick.sum() >= 1:
            out[i + 1] = roof_class(rgb[sl][pick])
    return out


def class_no_pinch(k, inside):
    """
    Roof classes on cells (`inside` = the cells of houses): no two cells of one class may touch by a corner only while
    the other two cells of that corner are of other classes (each class is a closed body of its own in the colour file).
    The cell between them takes their class.
    """
    k = k.copy()
    for _ in range(12):
        a, b, c, d = k[:-1, :-1], k[:-1, 1:], k[1:, :-1], k[1:, 1:]
        ia, ib, ic, id_ = inside[:-1, :-1], inside[:-1, 1:], inside[1:, :-1], inside[1:, 1:]
        one = ia & id_ & (a == d) & ~(ib & (b == a)) & ~(ic & (c == a))
        two = ib & ic & (b == c) & ~(ia & (a == b)) & ~(id_ & (d == b))
        if not one.any() and not two.any():
            break
        r, c_ = np.nonzero(one & ib)
        k[r, c_ + 1] = k[r, c_]
        r, c_ = np.nonzero(one & ~ib & ic)
        k[r + 1, c_] = k[r, c_]
        r, c_ = np.nonzero(two & ia)
        k[r, c_] = k[r, c_ + 1]
        r, c_ = np.nonzero(two & ~ia & id_)
        k[r + 1, c_ + 1] = k[r, c_ + 1]
    return k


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


# ── which way goes over: decks found by the measured surface ───────────────────────────────────────────────────

def chains_of(tracks):
    """The drawn lines joined end to end where exactly two of one kind meet: [(kind, points, width)]."""
    key = lambda kind, pt: (kind, round(float(pt[0]), 1), round(float(pt[1]), 1))
    ends = {}
    for i, (kind, pts, _w) in enumerate(tracks):
        for e in (0, -1):
            ends.setdefault(key(kind, pts[e]), []).append(i)
    used, res = set(), []
    for i, (kind, pts, w) in enumerate(tracks):
        if i in used:
            continue
        used.add(i)
        for tail in (True, False):
            while True:
                end = pts[-1] if tail else pts[0]
                at = ends[key(kind, end)]
                nxt = [j for j in at if j not in used]
                if len(at) != 2 or len(nxt) != 1:
                    break
                used.add(nxt[0])
                q = tracks[nxt[0]][1]
                if np.abs(q[0] - end).sum() > np.abs(q[-1] - end).sum():
                    q = q[::-1]
                pts = np.vstack((pts, q[1:])) if tail else np.vstack((q[::-1][:-1], pts))
                w = max(w, tracks[nxt[0]][2])
        res.append((kind, pts, w))
    return res


def find_decks(tracks, M, above, surf, ground, block, bridge):
    """
    Where a road, a path or a railway is carried over on a deck, by the measured surface alone: (runs, rests).

    Under a deck the bare ground lies metres below the measured surface, for the way on the deck and for the way under
    it alike. They are told apart at the deck's ends: the way that goes over runs on to the deck (its measured surface
    is the same before the deck and on it, the ground comes up to it: an abutment), the way that goes under meets a
    step as high as the passage. So a run of a line DECK_UP m and more over the ground, DECK_LONG m long at least, with
    a smooth top, is a deck when beyond both its ends the ground is reached within 12 m and the surface there is within
    DECK_JOIN m (and 8 cm a metre of slope) of the deck's. A run that leaves the picture has one such end. A bridge of
    the topographic map along the run (`bridge`, its lines 5 m wide) is believed even where an end is unclear.

    `tracks` [(kind, points (x, y) of the picture, width)], `above`/`surf` the height over the ground and the surface
    (lightly cleaned), `block` where houses stand. runs: [{"kind", "w", "pts" (a point a picture's point, from ground
    to ground), "z" the deck's height at them (m above the sea), "ends" [(x, y)] on the ground, "edge", "map"}]; rests: the lines without their decks [(kind, points, w)].
    """
    from scipy import ndimage
    N = above.shape[0]
    out_n = int(round(12.0 / M))
    runs, rests = [], []
    for kind, pts, w in chains_of(tracks):
        seg = np.hypot(*np.diff(pts, axis=0).T)
        pts = pts[np.r_[True, seg > 1e-6]]
        if len(pts) < 2:
            continue
        seg = np.hypot(*np.diff(pts, axis=0).T)
        along = np.r_[0.0, np.cumsum(seg)]
        L = float(along[-1])
        t = np.arange(-out_n, int(L) + out_n + 1, dtype=float)
        x, y = np.interp(t, along, pts[:, 0]), np.interp(t, along, pts[:, 1])
        # beyond its ends the line is led straight on (the next piece of the way begins there)
        d0, d1 = (pts[1] - pts[0]) / seg[0], (pts[-1] - pts[-2]) / seg[-1]
        lo, hi = t < 0, t > L
        x[lo], y[lo] = pts[0, 0] + t[lo] * d0[0], pts[0, 1] + t[lo] * d0[1]
        x[hi], y[hi] = pts[-1, 0] + (t[hi] - L) * d1[0], pts[-1, 1] + (t[hi] - L) * d1[1]
        inside = (x >= 0) & (x <= N - 1) & (y >= 0) & (y <= N - 1)
        xi, yi = np.clip(np.rint(x), 0, N - 1).astype(int), np.clip(np.rint(y), 0, N - 1).astype(int)
        a = np.where(inside, above[yi, xi], 0.0)
        z = surf[yi, xi].astype(np.float64)
        blocked = block[yi, xi]
        el = inside & ~lo & ~hi & (a >= DECK_UP) & ~blocked
        gap = max(1, int(round(2.0 / M)))
        el = ndimage.binary_closing(np.pad(el, gap), np.ones(2 * gap + 1, bool))[gap:-gap] & inside & ~blocked
        lab_, n_ = ndimage.label(el)
        got = []
        for r_ in range(1, n_ + 1):
            ii = np.flatnonzero(lab_ == r_)
            i0, i1 = int(ii[0]), int(ii[-1])
            if (i1 - i0) * M < DECK_LONG:
                continue
            zr = z[i0:i1 + 1]
            if float(np.median(np.abs(zr - ndimage.gaussian_filter1d(zr, 5.0 / M, mode="nearest")))) > 0.3:
                continue                                  # a rough top: the crowns of trees over the way
            on_map = float(bridge[yi[i0:i1 + 1], xi[i0:i1 + 1]].mean()) >= 0.6
            near = max(1, int(round(3.0 / M)))
            ends, idx, edge, ok, off = [], [], False, True, {}
            for i_, step in ((i0, -1), (i1, 1)):
                j, hit, out = i_, None, False
                for _ in range(out_n):
                    j += step
                    if j < 0 or j >= len(t):
                        break
                    if not inside[j]:
                        out = True
                        break
                    if a[j] < 0.5 and not blocked[j]:
                        hit = j
                        break
                zin = float(np.median(z[max(i0, i_ - near):i_ + 1] if step > 0 else z[i_:min(i1, i_ + near) + 1]))
                if out:
                    edge = True
                    idx.append(j - step)
                    continue
                if hit is not None and abs(z[hit] - zin) > DECK_JOIN + 0.08 * abs(hit - i_) * M:
                    hit = None                            # a step up to the deck: this way goes under it
                if hit is None:
                    if not on_map:
                        ok = False
                        break
                    hit = int(np.clip(i_ + step * near, 0, len(t) - 1))
                else:
                    off[hit] = float(z[hit] - ground[yi[hit], xi[hit]])      # on the ground the deck's height is the ground's
                ends.append((float(x[hit]), float(y[hit])))
                idx.append(hit)
            if not ok or not ends:
                continue
            j0, j1 = min(idx), max(idx)
            # the deck's height along the run: the measured surface, smoothed over 4 m and laid on the ground at its ends
            zs = ndimage.gaussian_filter1d(z[j0:j1 + 1], 4.0 / M, mode="nearest")
            zs -= np.interp(np.arange(j0, j1 + 1), [j0, j1], [off.get(j0, 0.0), off.get(j1, 0.0)])
            runs.append({"kind": kind, "w": w, "pts": np.column_stack((x[j0:j1 + 1], y[j0:j1 + 1])), "z": zs, "ends": ends, "edge": edge, "map": on_map})
            got.append((float(t[j0]), float(t[j1])))
        at = 0.0
        for u0, u1 in sorted(got) + [(L, L)]:
            u0 = min(max(u0, 0.0), L)
            if u0 - at > 0.5:
                tt = np.r_[at, along[(along > at) & (along < u0)], u0]
                rests.append((kind, np.column_stack((np.interp(tt, along, pts[:, 0]), np.interp(tt, along, pts[:, 1]))), w))
            at = max(at, min(max(u1, 0.0), L))
    return runs, rests


# ── the build ─────────────────────────────────────────────────────────────────────────────────────────────────

# ── generalisation by the scale of the print (params.detail.generalise, docs/W.md "Zjednodušení podle měřítka") ────────

def general_level(m_per_mm, want=True):
    """The level a map is drawn at: 0 detailed (as ever), 1 medium, 2 coarse; `want` may name one ("medium", "coarse")."""
    if want in ("detailed", "medium", "coarse"):
        return ("detailed", "medium", "coarse").index(want)
    return 0 if m_per_mm <= GEN_DETAILED else 1 if m_per_mm <= GEN_MEDIUM else 2


def grow(mask, r):
    """`mask` grown by `r` points (a round brush, by distances: quick for any radius)."""
    from scipy import ndimage
    return mask if r <= 0 or not mask.any() else ndimage.distance_transform_edt(~mask) <= r


def shrink(mask, r):
    """`mask` shrunk by `r` points; the picture's rim does not eat into it."""
    from scipy import ndimage
    return mask if r <= 0 or mask.all() else ndimage.distance_transform_edt(mask) > r


def way_net(items, N, M, anchor=None):
    """
    How the lines of a map hang together: for every line its length in metres, for both its ends the other lines that
    reach them (by their end or by their run, within 2.5 m) and whether the end leaves the window (or lies on `anchor`,
    a pond a stream runs into): such an end is no dead end.
    """
    from PIL import Image, ImageDraw
    im = Image.new("I", (N, N), 0)
    d = ImageDraw.Draw(im)
    for i, it in enumerate(items):
        d.line([tuple(v) for v in it["pts"].tolist()], fill=i + 1, width=max(1, int(round(1.5 / M))))
    ids = np.array(im)
    R = max(2, int(round(2.5 / M)))
    rim = 3.0 / M
    near, edge, length = [], [], []
    for i, it in enumerate(items):
        pts = it["pts"]
        mid = (pts[1:] + pts[:-1]) / 2                     # a line is told whole by the survey: only what lies in the window counts
        length.append(float((np.hypot(*np.diff(pts, axis=0).T) * ((mid >= 0) & (mid <= N - 1)).all(1)).sum()) * M)
        nb, eg = [], []
        for e in (0, -1):
            c, r = int(round(pts[e][0])), int(round(pts[e][1]))
            out_ = not (rim <= pts[e][0] <= N - 1 - rim and rim <= pts[e][1] <= N - 1 - rim)
            if not out_ and anchor is not None and anchor[min(max(r, 0), N - 1), min(max(c, 0), N - 1)]:
                out_ = True
            eg.append(out_)
            got = set(np.unique(ids[max(r - R, 0):r + R + 1, max(c - R, 0):c + R + 1]).tolist()) - {0, i + 1}
            nb.append({j - 1 for j in got})
        near.append(nb)
        edge.append(eg)
    # a line that reaches another's end is reached by it too (the later of two drawn over a place hides the earlier one)
    for i, nb in enumerate(near):
        for e in (0, 1):
            for j in nb[e]:
                pj = items[j]["pts"]
                for e2, at in ((0, 0), (1, -1)):
                    if np.hypot(*(pj[at] - items[i]["pts"][-e])) <= R + 1:
                        near[j][e2].add(i)
    return near, edge, length


def prune_ways(items, N, M, stub, net, drop=(), anchor=None):
    """
    The lines a generalised map keeps (a list of booleans in the order of `items`, each {"cls", "pts"}): a whole class in
    `drop` goes; a dead-end branch (lines joined end to end up to the next junction) shorter than `stub[cls]` metres goes
    (a yard's stub, a drive), again and again until none is left; then the lines of the classes in `net` that hang
    together and are shorter than `net[cls]` metres in all go (a scrap of a path, a ditch). What leaves the window is
    never short: nobody knows how long it is.
    """
    near, edge, length = way_net(items, N, M, anchor)
    alive = [it["cls"] not in drop for it in items]
    for _round in range(12):
        changed = False
        for i, it in enumerate(items):
            if not alive[i] or stub.get(it["cls"]) is None:
                continue
            free = [not edge[i][e] and not any(alive[j] for j in near[i][e]) for e in (0, 1)]
            if not any(free):
                continue
            branch, total, least = [i], length[i], stub[it["cls"]]
            if not all(free):
                cur, e = i, free.index(False)
                while total < least:
                    if edge[cur][e]:
                        total = float("inf")
                        break
                    nx = [j for j in near[cur][e] if alive[j]]
                    if len(nx) != 1 or nx[0] in branch or stub.get(items[nx[0]]["cls"]) is None:
                        break
                    j = nx[0]
                    ej = [e2 for e2 in (0, 1) if cur in near[j][e2]]
                    if len(ej) != 1 or [x for x in near[j][ej[0]] if alive[x]] != [cur]:
                        break                              # it runs into the other's side, or more of them meet there
                    branch.append(j)
                    total += length[j]
                    cur, e = j, 1 - ej[0]
            if total < least:
                for j in branch:
                    alive[j] = False
                changed = True
        if not changed:
            break
    seen = set()
    for i, it in enumerate(items):
        if not alive[i] or i in seen or net.get(it["cls"]) is None:
            continue
        group, todo, total, held = [], [i], 0.0, False
        seen.add(i)
        while todo:
            a = todo.pop()
            group.append(a)
            total += length[a]
            held = held or any(edge[a])
            for e in (0, 1):
                for j in near[a][e]:
                    if not alive[j]:
                        continue
                    if net.get(items[j]["cls"]) is None:
                        continue
                    if j not in seen:
                        seen.add(j)
                        todo.append(j)
        if not held and total < min(net[items[a]["cls"]] for a in group):
            for a in group:
                alive[a] = False
    said = {}
    for i, it in enumerate(items):
        s = said.setdefault(it["cls"], {"lines": 0, "kept": 0, "m": 0.0, "kept_m": 0.0})
        s["lines"] += 1
        s["m"] += length[i]
        if alive[i]:
            s["kept"] += 1
            s["kept_m"] += length[i]
    for s in said.values():
        s["m"], s["kept_m"] = int(round(s["m"])), int(round(s["kept_m"]))
    return alive, said


def general_houses(B, roof, gbm, lab, roof_k, keep_out, tower_at, M, m_per_mm, g):
    """
    The houses of a generalised map, in place (`roof`, `gbm`, `lab`): what stands closer than a printable gap is one
    block (the gap is closed; a road, a railway and water are walls no block grows across), a block smaller than `drop` mm2 of print goes (a shed, a garage on its own), one
    narrower than `least` mm becomes its rectangle that wide, every block has the roof colour most of it has, low
    houses are raised (`up` times up to `up_most` m, less and less above it, not at all from twice that: a block of flats
    is tall enough as it is) and the roofs are smoothed.
    Returns (the class of the roof a point, what was done).
    """
    from PIL import Image, ImageDraw
    from scipy import ndimage
    N = B.shape[0]
    eight = np.ones((3, 3), int)
    before = int(ndimage.label(B, eight)[1])
    r = g["gap"] / 2 * m_per_mm / M
    # the gap is never wider than the narrowest drawn line (MIN_PATH, MIN_LINE), so closing the houses alone joins none
    # across a road; what the closing lays on a road, a railway or water is taken back
    add = shrink(grow(B, r), r) & ~B & ~keep_out
    la, na = ndimage.label(add)
    if na:
        hit = np.zeros(na + 1, bool)
        hit[np.unique(la[ndimage.binary_dilation(B, eight) & add])] = True
        hit[0] = False
        add = hit[la]
    B2 = B | add
    L, n = ndimage.label(B2, eight)
    said = {"houses": before, "dropped": 0, "enlarged": 0}
    if n:
        idx = np.arange(1, n + 1)
        area = ndimage.sum(B2, L, idx) * M * M / (m_per_mm * m_per_mm)                 # mm2 of print
        wide = 2 * ndimage.maximum(ndimage.distance_transform_edt(B2), L, idx) * M / m_per_mm        # mm: the widest circle in it
        tall = ndimage.maximum(np.where(tower_at, 1, 0), L, idx) > 0                    # a block with a tower is a dominant: it stays
        gone = (area < g["drop"]) & ~tall
        thin = ~gone & (wide < g["least"])
        said["dropped"] = int(gone.sum())
        B2 &= ~np.concatenate(([False], gone))[L]
        im = Image.new("L", (N, N), 0)
        dr = ImageDraw.Draw(im)
        side = g["least"] * m_per_mm / M
        objs = ndimage.find_objects(L)
        for i, sl in ((i_, objs[i_ - 1]) for i_ in idx[thin]):
            rr, cc = np.nonzero(L[sl] == i)
            pts = np.column_stack((cc + sl[1].start, rr + sl[0].start)).astype(float)
            try:
                _a, t, w1, w2, mx, my = minrect(pts)
            except Exception:  # noqa: BLE001 - a sliver the hull cannot be made of: a square on its middle
                t, w1, w2 = 0.0, 0.0, 0.0
                mx, my = pts.mean(0)
            w1, w2 = max(w1 + 1, side), max(w2 + 1, side)
            c_, s_ = math.cos(t), math.sin(t)
            cs = np.array([[mx - w1 / 2, my - w2 / 2], [mx + w1 / 2, my - w2 / 2], [mx + w1 / 2, my + w2 / 2], [mx - w1 / 2, my + w2 / 2]])
            dr.polygon([(float(x * c_ - y * s_), float(x * s_ + y * c_)) for x, y in cs], fill=1)
            said["enlarged"] += 1
        B2 |= (np.array(im) > 0) & ~keep_out
    said["blocks"] = int(ndimage.label(B2, eight)[1])
    if B.any():
        near = ndimage.distance_transform_edt(~B, return_distances=False, return_indices=True)
        new = B2 & ~B
        for a in (roof, gbm, lab):
            a[new] = a[near[0], near[1]][new]
    roof[~B2] = np.nan
    # the height over the ground: low houses raised, the roof smoothed inside its block (a tower keeps its measured top)
    h = np.where(B2, roof - gbm, 0.0)
    h = h + (g["up"] - 1.0) * np.minimum(h, g["up_most"]) * np.clip(2.0 - h / g["up_most"], 0.0, 1.0)
    sig = g["roof_smooth"] * m_per_mm / M
    if sig > 0.3 and B2.any():
        w = B2.astype(np.float32)
        hs = ndimage.gaussian_filter(h.astype(np.float32) * w, sig) / np.maximum(ndimage.gaussian_filter(w, sig), 1e-3)
        h = np.where(tower_at, np.maximum(h, hs), hs)
    roof[B2] = (gbm + h)[B2]
    # the roof's colour: what most of the block has
    L, n = ndimage.label(B2, eight)
    kpx = np.full(B.shape, -1, np.int8)
    if n:
        k = roof_k[lab]
        votes = np.bincount((L * 4 + np.clip(k, 0, 3))[B2].ravel(), minlength=(n + 1) * 4).reshape(-1, 4)
        kpx[B2] = votes.argmax(1).astype(np.int8)[L][B2]
        said["roof_colours"] = {PARTS[ROOF0 + k_]: int((votes[1:].argmax(1) == k_).sum()) for k_ in range(4)}
    return kpx, said


def general_trees(can, M, m_per_mm, g):
    """
    The trees of a generalised map as heights over the ground (m): a wood is one smooth canopy (what is at least `wide`
    mm wide of the measured crowns, gaps under a printable one closed, at least `wood` mm2 of print), its rim a step
    lower; a tree on its own stays only when its crown is `single` mm across and `single_m` m high, as a low dome that
    wide. No cones: a tip costs a retraction in every layer and leaves a string to the next one.
    Returns (heights, woods, single trees).
    """
    from scipy import ndimage
    px_mm = M / m_per_mm                                  # mm of print a point
    T0 = can > 3.0
    ro = g["wide"] / 2 / px_mm
    wood = grow(shrink(T0, ro), ro + 1) & T0
    rc = 0.45 / px_mm
    wood = shrink(grow(wood, rc), rc) | wood
    L, n = ndimage.label(wood)
    if n:
        big = np.bincount(L.ravel()) * px_mm * px_mm >= g["wood"]
        big[0] = False
        wood = big[L]
    woods = int(ndimage.label(wood)[1])
    w = T0.astype(np.float32)
    sig = max(1.0, 0.5 / px_mm)
    hs = ndimage.gaussian_filter(can.astype(np.float32) * w, sig) / np.maximum(ndimage.gaussian_filter(w, sig), 1e-3)
    least = 0.8 * m_per_mm                                # a canopy stands four layers over its ground at least
    trees = np.zeros(can.shape, np.float32)
    if wood.any():
        inside = np.clip(ndimage.distance_transform_edt(wood) * px_mm / 0.8, 0, 1)
        trees = np.where(wood, np.maximum(hs, least) * (0.6 + 0.4 * inside), 0).astype(np.float32)
    singles = 0
    if g.get("single"):
        rest = T0 & ~grow(wood, 1.0 / px_mm)
        L, n = ndimage.label(rest)
        if n:
            idx = np.arange(1, n + 1)
            area = ndimage.sum(rest, L, idx) * px_mm * px_mm
            top = ndimage.maximum(can, L, idx)
            ok = (area >= math.pi / 4 * g["single"] ** 2 * 0.6) & (top >= g["single_m"])
            cen = ndimage.center_of_mass(rest, L, idx[ok])
            N = can.shape[0]
            for (r_, c_), a_, h_ in zip(cen, area[ok], top[ok]):
                rad = min(max(g["single"] / 2, math.sqrt(a_ / math.pi)), 1.5) / px_mm
                K = int(math.ceil(rad))
                r0, c0 = int(round(r_)), int(round(c_))
                yy, xx = np.mgrid[-K:K + 1, -K:K + 1]
                dome = max(float(h_), least) * np.sqrt(np.clip(1 - (np.hypot(yy, xx) / (rad + 0.5)) ** 2, 0, 1)) * (np.hypot(yy, xx) <= rad)
                a0, a1, b0, b1 = max(r0 - K, 0), min(r0 + K + 1, N), max(c0 - K, 0), min(c0 + K + 1, N)
                trees[a0:a1, b0:b1] = np.maximum(trees[a0:a1, b0:b1], dome[a0 - r0 + K:a1 - r0 + K, b0 - c0 + K:b1 - c0 + K])
                singles += 1
    return trees, woods, singles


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
    PXM = float(params.get("px_m") or PX)                # metres a measured point: the provider says (0.5 m in Czechia)
    credit = str(params.get("attribution") or ATTRIBUTION)
    n = int(params.get("raster_px") or round(WIN / PXM))
    halo = int(tile["halo_px"]) if tile else 0
    SIDE = (PLATE - strip) * n / (n - 2 * halo)          # the map itself, a square (a tile: with its rim)
    scale = SIDE / WIN                                   # mm a metre
    S = 2 if PXM * scale > 0.25 else 1                   # the pictures are worked on twice as fine where the plate shows it
    M = PXM / S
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
    span = params.get("height_range")                    # the heights the country can have at all: the provider says
    (dmp, bad_s), (dmr, bad_g) = heights(params["dmp"], n, "dmp", span), heights(params["dmr"], n, "dmr5g", span)
    if bad_g.any():                                      # a surface without ground under it says nothing: the nearest measured ground
        dmr = dmr[tuple(ndimage.distance_transform_edt(bad_g, return_distances=False, return_indices=True))]
    dmp[bad_s | bad_g] = dmr[bad_s | bad_g]              # no surface measured: the bare ground, nothing on it
    nodata = float((bad_s | bad_g).mean())
    zk = {"grid_mode": True, "mode": "nearest"} if tile else {}     # a tile: finer points that do not depend on the window
    surf = ndimage.zoom(dmp, S, order=1, **zk) if S > 1 else dmp
    ground = ndimage.gaussian_filter(ndimage.zoom(dmr, S, order=3, **zk) if S > 1 else dmr, 6 * q)
    opx = int(params["orto"]["px"])
    orto = mosaic(params["orto"]["tiles"], opx, colour=True)
    ortN = np.asarray(Image.fromarray(orto).resize((N, N), Image.BILINEAR), dtype=np.float32)
    above = surf - ground
    # beyond the edge of the survey (the state border): where no height was measured, and where the photograph is blank
    # (a large white piece reaching the window's rim; heights sometimes go on a little further than the photograph and the
    # outlines do, and houses without outlines would come out as clumps of trees). Nothing stands there, the ground is grass.
    outside = ndimage.zoom((bad_s | bad_g).astype(np.uint8), S, order=0, **zk).astype(bool) if S > 1 else (bad_s | bad_g)
    blank, nblank = ndimage.label(ortN.min(2) >= 250)
    if nblank:
        size = np.bincount(blank.ravel())
        rim = np.zeros(nblank + 1, bool)
        for edge in (blank[0], blank[-1], blank[:, 0], blank[:, -1]):
            rim[edge] = True
        keep = rim & (size * M * M >= 2000)
        keep[0] = False
        outside = outside | ndimage.binary_dilation(keep[blank], iterations=qp(8))
    nodata = float(outside.mean())
    above[outside] = 0
    layers = params.get("layers") or {}
    # the detail of the topographic map (docs/W.md section 15); without it the build is the one of rounds 1 to 4
    detail = params.get("detail") or {}
    fine = bool(detail.get("lines"))
    land_opt = detail.get("land") or {}
    land_step = float(land_opt.get("step") or 0.0)
    cell0 = SIDE / (int(tile["cells"]) + 2 * int(tile["halo_cells"])) if tile else float(p.get("cell") or cell_for(SIDE))
    LINE, THIN = max(MIN_LINE, 4 * cell0), max(MIN_PATH, 3 * cell0)       # mm on the model: the least width of a line by its kind
    # the level the map is drawn at (params.detail.generalise): by the metres a millimetre of the print stands for. A tile
    # of a composition stays detailed: its side is 500 m at most, and every tile of a composition must decide the same
    MPM = 1.0 / scale
    gen = general_level(MPM, detail.get("generalise")) if fine and detail.get("generalise") and not tile else 0
    G_ = GEN.get(gen) or {}
    gen_said = {"level": G_["name"], "m_per_mm": round(MPM, 2), "limits_m_per_mm": [GEN_DETAILED, GEN_MEDIUM]} if gen else {}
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
    # the crowns of trees in the photograph (green by its colour, as ground_classes reads it): a house under a tree was
    # measured as the tree, so its roof is not fitted to those points (the owner, 11 Dec 2026: "pár budov z katastru je
    # na snímku zakryto stromy a budovy dostaly výšku stromů")
    o3 = ndimage.gaussian_filter(np.asarray(Image.fromarray(orto).convert("RGB").resize((N, N), Image.BILINEAR), dtype=np.float32), (1.0 * q, 1.0 * q, 0)) / 255.0
    crown = ((2 * o3[..., 1] - o3[..., 0] - o3[..., 2]) / (o3.sum(2) + 1e-6) > 0.035) & (o3.max(2) > 0.07)
    # sheds and cottages no register knows (params.detail.sheds; the owner, 11 Dec 2026: "doplň ty kůlny a chatky z měřených
    # výšek"): what stands SHED_H metres over the ground, is not green in the photograph, lies clear of the known houses
    # and of the roads (a lorry is no shed), is a compact rectangle of SHED_AREA m2 no longer than SHED_LONG times its
    # width, has a smooth top (a plane fits it within SHED_ROUGH m: a tree does not) and does not lie in a hole of a wood.
    # It becomes a house like the others: a roof is fitted to it and coloured by the photograph
    found = np.zeros(lab.shape, bool)
    if detail.get("sheds") and not gen:
        hgt = ndimage.median_filter(surf, 3) - ground
        off = Image.new("L", (N, N), 0)
        od = ImageDraw.Draw(off)
        for path in (layers.get("roads") or {}).values():
            for kind, lines_ in features(path):
                for ln in lines_ if kind == "line" else []:
                    if len(ln) >= 2:
                        od.line([px(a_, b_) for a_, b_ in ln], fill=255, width=max(2, int(round(7.0 / M))))
        off = (np.array(off) > 0) | ndimage.binary_dilation(lab > 0, iterations=max(1, int(round(1.0 / M))))
        k_ = max(2, int(round(1.5 / M)))
        cand = ndimage.binary_opening((hgt >= SHED_H[0]) & (hgt <= SHED_H[1]) & ~crown & ~off, np.ones((k_, k_), bool))
        ls_, _n = ndimage.label(cand)
        nb = int(lab.max())
        ring_ = max(2, int(round(2.0 / M)))
        for i, sl in enumerate(ndimage.find_objects(ls_), 1):
            b = ls_[sl] == i
            area = float(b.sum()) * M * M
            if not SHED_AREA[0] <= area <= SHED_AREA[1]:
                continue
            rr, cc_ = np.nonzero(b)
            pts = np.column_stack((cc_ * M, rr * M))
            try:
                _a, _ang, w1, w2, _mx, _my = minrect(pts)
            except Exception:  # noqa: BLE001 - a sliver: no shed
                continue
            w1, w2 = w1 + M, w2 + M
            if area < 0.7 * w1 * w2 or max(w1, w2) > SHED_LONG * min(w1, w2):
                continue
            z = surf[sl][b].astype(np.float64)
            A_ = np.column_stack((pts, np.ones(len(pts))))
            if float(np.std(z - A_ @ np.linalg.lstsq(A_, z, rcond=None)[0])) > SHED_ROUGH:
                continue
            big = tuple(slice(max(0, a_.start - ring_), min(N, a_.stop + ring_)) for a_ in sl)
            bb = ls_[big] == i
            round_ = ndimage.binary_dilation(bb, iterations=ring_) & ~bb
            if round_.any() and (hgt[big][round_] > float(np.median(hgt[sl][b])) + 1.0).mean() > 0.5:
                continue
            nb += 1
            lab[sl][b] = nb
            found[sl][b] = True
    count = {"flat": 0, "saddle": 0, "hipped": 0, "nothing": 0}
    if detail.get("sheds") and not gen:
        count["found"] = int(ndimage.label(found)[1])
    sm = ndimage.gaussian_filter(surf, 3 * q)
    gy_, gx_ = np.gradient(sm, M)
    slope_m = np.hypot(gx_, gy_)
    steps = np.round(ndimage.median_filter(surf, qp(13, 3) | 1))
    dist = ndimage.distance_transform_cdt(lab > 0, metric="chessboard").astype(np.float32) * M
    least = max(3, int(12 * q * q))
    seam_roof = None

    def fit(sl, b, g, skip=None):
        """
        The roof fitted to a house's measured heights: (heights over the footprint's points, kind, decided by the photograph).
        `skip` (over the footprint's points): left out of what the roof is fitted to (a tower; else the nave's roof rose
        towards the tower's height).
        """
        h = surf[sl][b]
        use = h - g > 2.0
        if skip is not None and (use & ~skip).sum() >= max(8 * q * q, 0.1 * b.sum()):
            use = use & ~skip
        else:
            skip = None
        real = h[use]
        if (slope_m[sl][b][use] < 0.25).mean() > 0.55:
            return np.maximum(steps[sl][b], g + 2.2), "flat", False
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
            on = slice(None) if skip is None else ~skip
            cand = []
            for across, half, longer in ((v, w2 / 2, w1 >= w2), (u, w1 / 2, w1 < w2)):
                mod = eave + rise * np.clip(1 - np.abs(across) / max(half, M), 0, 1)
                inner = np.abs(across) > 0.15 * half
                pos, neg = (across > 0) & inner, (across < 0) & inner
                jump = abs(float(gm_[pos].mean()) - float(gm_[neg].mean())) if pos.any() and neg.any() else 0.0
                cand.append((float(np.sqrt(np.mean(((mod - hm_) ** 2)[on]))) - (0.08 if longer else 0.0), mod, longer, jump))
            cand.sort(key=lambda c: c[0])
            pick = cand[0]
            photo = max(cand, key=lambda c: c[3])
            clear = abs(cand[0][3] - cand[1][3]) > 12
            if clear and photo is not cand[0] and cand[1][0] - cand[0][0] < 0.25:
                return photo[1], "saddle", True
            return pick[1], "saddle", False
        dd = dist[sl][b]
        slope = 0 if rise < 0.8 else float(np.clip(rise / max(float(np.percentile(dd, 98)), M), 0.25, 1.4))
        return eave + np.minimum(slope * dd, rise), "hipped", False

    # towers: the measured heights lightly cleaned (a median of about 1.5 m; a spire's tip two points wide stays), and
    # what tells a tree's crown hanging over a roof from a tower: leaves are green with little blue (a copper roof is as
    # blue as it is green), and a crown goes on beyond the outline as high as it is
    tall_src = None
    leaf = (ortN[..., 1] > ortN[..., 0] + 8) & (ortN[..., 1] > ortN[..., 2] + 15)
    tower_at = np.zeros(surf.shape, bool)
    towers = []
    crowns = {"leaves": 0, "spill": 0}                    # what looked like a tower and was a tree's crown (notes.towers_passed_over)
    pad_t = qp(8) + 2

    def tower_cores(sl, b, g, real):
        """The tower cores of a house (a mask over its slice), each tested; None when there is none."""
        body = float(np.percentile(real, TOWER_BODY))
        tw = tall_src[sl]
        cand = b & (tw > body + TOWER_RISE)
        if not cand.any():
            return None, body
        cand = ndimage.binary_opening(cand, disc(max(2, int(round(TOWER_WIDE / M)))))
        lb_, n_ = ndimage.label(cand)
        core = np.zeros_like(b)
        for j_, tsl in enumerate(ndimage.find_objects(lb_)):
            mk = lb_[tsl] == j_ + 1
            top = float(tw[tsl][mk].max())
            if mk.sum() * M * M < TOWER_AREA or top - body < TOWER_PEAK or top - g < TOWER_LEAST:
                continue
            if float(leaf[sl][tsl][mk].mean()) > TOWER_LEAF:
                crowns["leaves"] += 1
                continue
            # the ground round it, outside every outline (a window a little wider than the house's)
            r0, c0 = sl[0].start + tsl[0].start, sl[1].start + tsl[1].start
            wr = slice(max(r0 - pad_t, 0), min(r0 + mk.shape[0] + pad_t, N))
            wc = slice(max(c0 - pad_t, 0), min(c0 + mk.shape[1] + pad_t, N))
            big = np.zeros((wr.stop - wr.start, wc.stop - wc.start), bool)
            big[r0 - wr.start:r0 - wr.start + mk.shape[0], c0 - wc.start:c0 - wc.start + mk.shape[1]] = mk
            ring = ndimage.binary_dilation(big, iterations=qp(8)) & ~big & (lab[wr, wc] == 0) & ~outside[wr, wc]
            if ring.any() and float((above[wr, wc][ring] > 0.5 * (top - g)).mean()) > TOWER_SPILL:
                crowns["spill"] += 1
                continue
            core[tsl] |= mk
        return (core if core.any() else None), body

    for i, sl in enumerate(ndimage.find_objects(lab)):
        if sl is None:
            continue
        b = lab[sl] == i + 1
        if b.sum() < least:
            continue
        if tile and any(a_.start < L_ < a_.stop for a_ in sl for L_ in (halo * S, N - halo * S)):
            # a house that stands across a cut between two tiles: each tile sees another piece of it, so no roof is
            # fitted to it; it is built as it was measured, point by point, and both tiles build the same (a tower too)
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
        green = crown[sl][b]
        if green.mean() > UNDER_CROWN:
            # hidden under the trees: nothing of it was measured. A plain house UNDER_HOUSE high, and no tree through it
            roof[sl][b] = g + UNDER_HOUSE
            count["under_trees"] = count.get("under_trees", 0) + 1
            continue
        if tall_src is None:
            seam_roof = ndimage.median_filter(surf, qp(5, 3) | 1) if seam_roof is None else seam_roof
            tall_src = np.maximum(seam_roof, ndimage.grey_opening(surf, size=(2, 2)))
        shaded = green.mean() > 0.15 and (~green & (h - g > 2.0)).sum() >= max(8 * q * q, 0.2 * b.sum())
        core, body = tower_cores(sl, b, g, real)
        o = roof[sl]
        skip = green if shaded else None
        if shaded:
            count["part_under_trees"] = count.get("part_under_trees", 0) + 1
        if core is not None:
            # the roof is fitted to the house without its towers and their feet (2 m round them)
            skip = (ndimage.binary_dilation(core, iterations=qp(8)) & b)[b] | (green if shaded else False)
        vals, kind, by_photo = fit(sl, b, g, skip)
        o[b] = vals
        count[kind] += 1
        if by_photo:
            count["by_photo"] = count.get("by_photo", 0) + 1
        if core is None:
            continue
        # a tower is all that stands over the fitted roof (2 m and more) and touches a core, as far as 4 m from it: the
        # tower down to its foot on the roof, not only what stands over the nave
        tw = tall_src[sl]
        up = ndimage.binary_dilation(core, iterations=qp(16)) & b & (tw > o + 2.0)
        lb_, _n = ndimage.label(up | core)
        part = np.isin(lb_, np.unique(lb_[core])) & (lb_ > 0)
        o[part] = np.maximum(o[part], tw[part])
        tower_at[sl] |= part
        lt_, nt_ = ndimage.label(part)
        for j_ in range(1, nt_ + 1):
            mk = lt_ == j_
            rr_, cc2_ = np.nonzero(mk)
            towers.append({"top_m": round(float(tw[mk].max()) - g, 1), "body_m": round(body - g, 1), "area_m2": round(float(mk.sum()) * M * M, 1),
                           "px": [int(sl[0].start + rr_.mean()), int(sl[1].start + cc2_.mean())]})
    # a tower's tip that is narrower than a nozzle draws (a spire, a lantern) stands MIN_W wide at its full height, the way
    # a monument's does (stand_thin); a small tip is cut flat where it gets thinner. Only the tower and its own house change
    if tower_at.any():
        wide_t = max(3, int(round(MIN_W / (M * scale))))
        lt_, _n = ndimage.label(ndimage.binary_dilation(tower_at, iterations=2 * wide_t))
        for j_, tsl in enumerate(ndimage.find_objects(lt_)):
            mine = (lt_[tsl] == j_ + 1) & np.isfinite(roof[tsl])
            Ht = np.where(mine, (roof[tsl] - gbm[tsl]) * scale, 0.0)
            done = stand_thin(Ht, wide_t)
            if done["thickened"] or done["cut"]:
                put = mine & ndimage.binary_dilation(tower_at[tsl], iterations=wide_t)
                roof[tsl][put] = gbm[tsl][put] + Ht[put] / scale
                for tw_ in towers:
                    if tsl[0].start <= tw_["px"][0] < tsl[0].stop and tsl[1].start <= tw_["px"][1] < tsl[1].stop:
                        tw_["tip"] = done
    t = lap("roofs", t)

    # the colour of every roof (one of four) by what the photograph shows, and where any building stands at all
    roof_k = roof_classes(ortN, lab, M)
    foot = lab > 0
    mono_foot = np.zeros((N, N), bool)
    mono_roof = {}                                         # a laid monument's id → the part its roof is painted as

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
            label = said.pop("label")
            mk = lab == label
            roof[mk] = np.nan
            lab[mk] = 0
            mono_foot |= mk
            mono_roof[solid.original_id()] = ROOF0 + int(roof_k[label])      # walls of stone, the roof as the photograph shows it
            said["roof"] = PARTS[ROOF0 + int(roof_k[label])]
        else:
            # a column or a statue on its point: all of stone; its square is nobody else's ground
            pc_, pr_ = px(float(mo["lat"]), float(mo["lon"]))
            rad = int(round((float(mo.get("size_m") or 8.0) / 2 + 1.0) / M))
            yy_, xx_ = np.ogrid[:N, :N]
            mono_foot |= (yy_ - pr_) ** 2 + (xx_ - pc_) ** 2 <= rad * rad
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

    drawn = []                                           # every drawn line with its kind: (kind, points of the picture, width in points)

    gen_skip = set()                                     # the lines a generalised map leaves out: (first point, last point, points)

    def lines(path, width_m, least=0.75, keep=None, dash=0.0, way=None):
        # with the detail a line at its least width is drawn a cell wider: the grid takes a cell's middle, so the line that
        # comes out is never under the least
        w = max(width_m, (least + cell0) / scale) if fine else max(width_m, least / scale)
        im = Image.new("L", (N, N), 0)
        d2 = ImageDraw.Draw(im)
        c = 0
        for kind, ls in features(path, keep):
            if kind != "line":
                continue
            for l in ls:
                pts = [px(a_, b_) for a_, b_ in l]
                if gen_skip and len(l) >= 2 and (l[0], l[-1], len(l)) in gen_skip:
                    continue
                if len(pts) >= 2:
                    d2.line(pts, fill=255, width=max(1, int(round(w / M))))
                    c += 1
                    if way:
                        drawn.append((way, np.array(pts, float), max(1, int(round(w / M)))))
                    for pt in pts:
                        box = (pt[0] - w / M / 2, pt[1] - w / M / 2, pt[0] + w / M / 2, pt[1] + w / M / 2)
                        d2.ellipse(tuple(math.floor(v + 0.5) for v in box) if tile else box, fill=255)
        if dash:
            # every other piece of `dash` mm along each line, as a picture of its own (the gaps of a dashed line)
            gaps = Image.new("L", (N, N), 0)
            d3 = ImageDraw.Draw(gaps)
            piece = dash / scale / M                      # in points of the picture
            for kind, ls in features(path, keep):
                if kind != "line":
                    continue
                for l in ls:
                    pts = np.array([px(a_, b_) for a_, b_ in l], float)
                    if len(pts) < 2 or (gen_skip and (l[0], l[-1], len(l)) in gen_skip):
                        continue
                    seg = np.hypot(*np.diff(pts, axis=0).T)
                    along = np.concatenate(([0.0], np.cumsum(seg)))
                    for i_ in range(1, int(along[-1] // piece) + 1, 2):
                        ends = np.clip([i_ * piece, (i_ + 1) * piece], 0, along[-1])
                        cut = np.concatenate(([ends[0]], along[(along > ends[0]) & (along < ends[1])], [ends[1]]))
                        d3.line([(float(np.interp(v_, along, pts[:, 0])), float(np.interp(v_, along, pts[:, 1]))) for v_ in cut], fill=255, width=max(1, int(round(w / M))) + 2)
            return np.array(im) > 0, c, np.array(gaps) > 0
        return np.array(im) > 0, c

    roads = np.zeros((N, N), bool)
    paths = np.zeros((N, N), bool)
    rail = np.zeros((N, N), bool)
    rail_gap = np.zeros((N, N), bool)
    info = {}
    widths = {}
    road_files = layers.get("roads") or {}
    if fine:
        # roads by their class, each at least as wide as a nozzle draws surely; a kept track ("cesta udržovaná") is a narrow
        # road, a track nobody keeps and every footpath are the thinner part of their own; a railway by its tracks
        kept = lambda a: str(a.get("typcesty_k") or "026") != "025"

        def gather(path, cls, keep=None):
            """The lines of a layer for the thinning of a generalised map: [{"cls", "key", "pts"}]."""
            return [{"cls": cls, "key": (l[0], l[-1], len(l)), "pts": np.array([px(a_, b_) for a_, b_ in l], float)}
                    for kind, ls in features(path, keep) if kind == "line" for l in ls if len(l) >= 2]

        if gen:
            # roads thinned by their class (GEN): a through road stays, a dead end shorter than a few millimetres of the
            # print goes (a yard's stub), tracks and footpaths stay only where they are long or go altogether
            ways_ = (gather(road_files.get("79"), "main") + gather(road_files.get("80"), "other") + gather(road_files.get("84"), "street") + gather(road_files.get("83"), "track", kept)
                     + gather(road_files.get("83"), "field", lambda a: not kept(a)) + gather(layers.get("paths"), "foot"))
            alive_, gen_said["ways"] = prune_ways(ways_, N, M, {k_: v_ * MPM for k_, v_ in G_["stub"].items()}, {k_: v_ * MPM for k_, v_ in G_["net"].items()}, G_["drop"])
            gen_skip |= {it["key"] for it, on in zip(ways_, alive_) if not on}
        for layer, wdt, least, nm, keep in (("79", 7.0, 1.25 * LINE, "roads", None), ("80", 5.0, LINE, "roads_other", None), ("84", 5.5, LINE, "streets", None), ("83", 3.5, LINE, "tracks", kept)):
            mk, c = lines(road_files.get(layer), wdt, least, keep, way="roads")
            roads |= mk
            info[nm] = c
            widths[nm] = round(max(wdt * scale, least), 2)
        for path_, wdt, nm, keep in ((road_files.get("83"), 2.5, "field_tracks", lambda a: not kept(a)), (layers.get("paths"), 1.5, "footpaths", None)):
            mk, c = lines(path_, wdt, THIN, keep, way="paths")
            paths |= mk
            info[nm] = c
            widths[nm] = round(max(wdt * scale, THIN), 2)
        info["railways"] = 0
        for layer, per_track in (("75", 5.0), ("76", 4.0)):
            for tracks in (1, 2):                         # a line of more tracks is drawn as two (a station's yard is not a bed)
                many = lambda a, n_=tracks: min(2, max(1, int(a.get("pocetkolej") or 1))) == n_
                mk, c, gp = lines((layers.get("rail") or {}).get(layer), per_track + 4.5 * (tracks - 1), 1.25 * LINE, many, dash=max(RAIL_DASH, 6 * cell0), way="rail")
                rail |= mk
                rail_gap |= gp
                info["railways"] += c
        widths["railways"] = round(max(5.0 * scale, 1.25 * LINE), 2)
    else:
        for layer, wdt, nm in (("79", 7.0, "roads"), ("80", 5.0, "roads_other"), ("84", 5.5, "streets"), ("83", 3.0, "tracks")):
            mk, c = lines(road_files.get(layer), wdt)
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
    if gen and water.any():
        # a pond smaller than a few mm2 of the print is a blue dot: it goes (what reaches the window's rim may be larger)
        lw_, nw_ = ndimage.label(water)
        small = np.bincount(lw_.ravel()) * (M / MPM) ** 2 < G_["pond"]
        small[0] = False
        small[np.unique(np.concatenate((lw_[0], lw_[-1], lw_[:, 0], lw_[:, -1])))] = False
        gen_said["ponds_dropped"] = int(small.sum())
        water &= ~small[lw_]
    pond = water.copy()                                  # the water areas alone (rivers and ponds), without the streams
    if fine:
        # a stream is a line of the map without a width: 2.5 m, and never thinner than a road of the model; a stream led
        # under the ground in a pipe is not drawn
        if gen:
            # streams that hang together and are short in all go (a ditch); one that runs into a pond or out of the window stays
            str_ = gather(layers.get("streams"), "stream", lambda a: str(a.get("typtoku_k") or "") != "004")
            alive_, said_ = prune_ways(str_, N, M, {}, {"stream": G_["stream"] * MPM}, (), ndimage.binary_dilation(pond, iterations=max(1, int(round(2.0 / M)))) if pond.any() else None)
            gen_said["ways"].update(said_)
            gen_skip |= {it["key"] for it, on in zip(str_, alive_) if not on}
        mk, c = lines(layers.get("streams"), 2.5, LINE, lambda a: str(a.get("typtoku_k") or "") != "004")
        widths["streams"] = round(max(2.5 * scale, LINE), 2)
    else:
        mk, c = lines(layers.get("streams"), 2.0)
    water |= mk
    info["water_areas"], info["streams"] = wc, c
    roof_px = None
    if gen:
        # houses closer than a printable gap are one block, small ones go or grow to what prints (general_houses)
        roof_px, gen_said["houses"] = general_houses(B, roof, gbm, lab, roof_k, roads | paths | rail | water | mono_foot | outside, tower_at, M, MPM, G_["houses"])
        B = np.isfinite(roof)
        foot = foot | B
    # pipelines above the ground and bridges of the topographic map, footbridges found by their measured height
    # (params.detail.spans; the owner, 11 Dec 2026: "co lávky, plynovody a mosty"): a pipeline is a grey line of its own
    # (paved ground's colour) a little over the ground, a bridge is where the map draws one or where a line crosses water
    pipe = np.zeros((N, N), bool)
    over = np.zeros((N, N), bool)
    # which way goes over and the open passage under it (params.detail.open_spans; the owner, 13 Dec 2026: "otevřený
    # průjezd, bylo by to dobré i u mostů nad řekami"): the decks found by the measured surface (find_decks), each a
    # region of the picture with the strips of the ways it carries; what runs under it stays on the ground. A tile of a
    # composition keeps the solid spans: two neighbours must not decide differently about a deck on their common edge
    opens = bool(fine and detail.get("spans") and detail.get("open_spans") and not tile)
    clear_least = max(DECK_CLEAR, G_["clear"]) if gen else DECK_CLEAR      # a generalised map opens only a passage worth its layers
    deck_all = np.zeros((N, N), bool)                    # the decks: everything that stands on one
    deck_post = np.zeros((N, N), bool)                   # where a footbridge with stairs stands on the ground (its ends)
    deck_strip = {k_: np.zeros((N, N), bool) for k_ in ("roads", "paths", "rail")}
    deck_id = np.zeros((N, N), np.int32)
    decks = {}                                           # a deck by its number: axis, level, kinds
    if fine and detail.get("spans"):
        pipe, info["pipelines"] = lines(layers.get("pipes"), 1.0, LINE) if not gen or G_["pipes"] else (pipe, 0)
        over, info["bridges"] = lines(layers.get("bridges"), 9.0, LINE)
        runs, rests = [], []
        if opens:
            k_ = max(3, int(round(1.5 / M)) | 1)
            ab_m, sf_m = ndimage.median_filter(above, k_), ndimage.median_filter(surf, k_)
            runs, rests = find_decks(drawn, M, ab_m, sf_m, ground, B, lines(layers.get("bridges"), 5.0)[0])
        # a footbridge no path leads over: over a water area (a stream is too narrow to tell), FOOTBRIDGE_UP m and more
        # above the water, not green, a straight strip at least FOOTBRIDGE_LONG m long, three times longer than wide and
        # no wider than 6 m, with a smooth top, that reaches land at both ends. It is drawn as a footpath from end to end.
        # With open spans the same is looked for over roads and railways, FOOTBRIDGE_OVER m and more above them: the strip
        # crosses the way (both its ends lie off it, most of it does not lie along it: a lorry or a wagon is none) and
        # the ground is reached within 12 m beyond both ends
        known = ndimage.binary_dilation(roads | paths | rail | pipe | over, iterations=max(1, int(round(2.0 / M))))
        fim = Image.new("L", (N, N), 0)
        fd = ImageDraw.Draw(fim)
        info["footbridges_found"] = 0
        reach_ = max(2, int(round(3.0 / M)))
        fwide = max(1, int(round(max(1.5, (THIN + cell0) / scale) / M)))
        searches = [(pond & (above >= FOOTBRIDGE_UP) & ~crown & ~known & ~B, pond, False)]
        if opens:
            lane = roads | rail
            taken = np.zeros((N, N), bool)
            for run in runs:                              # what a known way's deck is, is no footbridge
                im_ = Image.new("L", (N, N), 0)
                ImageDraw.Draw(im_).line([tuple(v_) for v_ in run["pts"].tolist()], fill=255, width=run["w"] + 2 * int(round(DECK_SIDE / M)))
                taken |= np.array(im_) > 0
            high = ndimage.binary_opening((ab_m >= FOOTBRIDGE_OVER) & ~crown & ~B & ~taken & ~ndimage.binary_dilation(paths, iterations=max(1, int(round(2.0 / M)))), disc(max(3, int(round(1.5 / M)))))
            searches.append((high, lane, True))
            info["footbridges_over_ways"] = 0
        for cand_, under_, over_way in searches:
            fl_, _n = ndimage.label(cand_, np.ones((3, 3), int))
            for i, sl in enumerate(ndimage.find_objects(fl_), 1):
                big = tuple(slice(max(0, a_.start - reach_), min(N, a_.stop + reach_)) for a_ in sl)
                b = fl_[big] == i
                rr, cc_ = np.nonzero(b)
                if len(rr) < 8:
                    continue
                pts = np.column_stack((cc_ * M, rr * M))
                try:
                    _a, _ang, w1, w2, _mx, _my = minrect(pts)
                except Exception:  # noqa: BLE001 - a sliver
                    continue
                long_, wide_ = max(w1, w2) + M, min(w1, w2) + M
                if long_ < FOOTBRIDGE_LONG or wide_ > 6.0 or long_ < 3 * wide_:
                    continue
                z = surf[big][b].astype(np.float64)
                A_ = np.column_stack((pts, np.ones(len(pts))))
                if float(np.std(z - A_ @ np.linalg.lstsq(A_, z, rcond=None)[0])) > 0.4:
                    continue
                c0_ = pts.mean(0)
                ax = np.linalg.svd(pts - c0_, full_matrices=False)[2][0]
                t_ = (pts - c0_) @ ax
                org = np.array([big[1].start, big[0].start], float)
                if not over_way:
                    lr, lc = np.nonzero(ndimage.binary_dilation(b, iterations=reach_) & ~under_[big])
                    tl = (np.column_stack((lc * M, lr * M)) - c0_) @ ax
                    if not ((tl < t_.min() + 1.0).any() and (tl > t_.max() - 1.0).any()):
                        continue                              # it does not lead from bank to bank
                    e0, e1 = (c0_ + ax * (t_.min() - 2.0)) / M + org, (c0_ + ax * (t_.max() + 2.0)) / M + org
                    if opens:
                        zz_ = [float(ground[int(np.clip(round(e_[1]), 0, N - 1)), int(np.clip(round(e_[0]), 0, N - 1))]) for e_ in (e0, e1)]
                        runs.append({"kind": "paths", "w": fwide, "pts": np.array([e0, e1]), "z": np.array(zz_), "ends": [tuple(e0), tuple(e1)], "edge": False, "map": False})
                    else:
                        fd.line([tuple(e0), tuple(e1)], fill=255, width=fwide)
                    info["footbridges_found"] += 1
                    continue
                if float(under_[big][b].mean()) > 0.7 or not under_[big][b].any():
                    continue                                  # it lies along the way, or crosses none
                ends_, posts, ok = [], [], True
                for sign, far in ((-1.0, t_.min()), (1.0, t_.max())):
                    tip = (c0_ + ax * far) / M + org
                    hit = None
                    for d_ in np.arange(0.0, 12.0, M):
                        x_, y_ = (int(round(v_)) for v_ in tip + sign * ax * d_ / M)
                        if not (0 <= x_ < N and 0 <= y_ < N) or B[y_, x_]:
                            break
                        if d_ < 1.0 and under_[y_, x_]:
                            break                             # the strip ends on the way itself
                        if ab_m[y_, x_] < 0.5 and not under_[y_, x_]:
                            hit = (float(x_), float(y_), d_)
                            break
                    if hit is None:
                        ok = False
                        break
                    if abs(float(sf_m[int(hit[1]), int(hit[0])]) - float(np.median(z))) <= DECK_JOIN + 0.08 * hit[2]:
                        ends_.append(hit[:2])                 # it runs on to the ground: an embankment
                    else:
                        posts.append(tuple(tip))              # stairs or a ramp: it stands on a post there
                if not ok:
                    continue
                tips = [tuple((c0_ + ax * far) / M + org) for far in (t_.min(), t_.max())]
                line_ = [ends_[0] if len(ends_) == 2 else tips[0], ends_[1] if len(ends_) == 2 else tips[1]] if not posts else tips
                zz_ = [float(np.median(z))] * 2 if posts else [float(ground[int(e_[1]), int(e_[0])]) for e_ in ends_]
                runs.append({"kind": "paths", "w": fwide, "pts": np.array(line_), "z": np.array(zz_), "ends": [] if posts else ends_, "edge": False, "map": False, "posts": tips if posts else []})
                info["footbridges_over_ways"] += 1
        paths |= np.array(fim) > 0
        if runs:
            side_ = int(round(DECK_SIDE / M))
            for run in runs:
                im_ = Image.new("L", (N, N), 0)
                ImageDraw.Draw(im_).line([tuple(v_) for v_ in run["pts"].tolist()], fill=255, width=run["w"])
                mk = (np.array(im_) > 0) & ~B
                rr, cc_ = np.nonzero(mk)
                if not len(rr):
                    continue
                sl = (slice(max(0, rr.min() - side_), min(N, rr.max() + side_ + 1)), slice(max(0, cc_.min() - side_), min(N, cc_.max() + side_ + 1)))
                s_ = mk[sl]
                reg = s_
                hi = s_ & (ab_m[sl] >= DECK_UP)
                if hi.sum() >= 6 and not run.get("posts"):
                    # the whole deck (a wide bridge with pavements beside the road): what continues the strip's measured
                    # surface level with it (within 1 m), stands over the ground and is no house, DECK_SIDE m to the side at most
                    yy_, xx_ = np.nonzero(hi)
                    co = np.linalg.lstsq(np.column_stack((xx_, yy_, np.ones(len(xx_)))), sf_m[sl][hi].astype(np.float64), rcond=None)[0]
                    gy_, gx_ = np.indices(s_.shape)
                    cand = (np.abs(sf_m[sl] - (co[0] * gx_ + co[1] * gy_ + co[2])) <= 1.0) & (ab_m[sl] >= 1.5) & ~B[sl] & (ndimage.distance_transform_edt(~s_) <= side_)
                    cand = ndimage.binary_opening(cand, disc(max(3, int(round(1.5 / M)))))
                    lb_, _n = ndimage.label(cand | s_)
                    reg = np.isin(lb_, np.unique(lb_[s_])) & (lb_ > 0)
                deck_all[sl] |= reg
                deck_strip[run["kind"]][sl] |= s_
                run["at"] = (sl, s_)
                for tip in run.get("posts") or []:
                    yy_, xx_ = np.ogrid[:N, :N]
                    deck_post |= (yy_ - tip[1]) ** 2 + (xx_ - tip[0]) ** 2 <= (max(2.0, 1.0 / scale / M)) ** 2
            # the way that runs over is no way of the ground there: its line is kept only outside its decks
            for kind_, mask_ in (("roads", roads), ("paths", paths), ("rail", rail)):
                im_ = Image.new("L", (N, N), 0)
                d3 = ImageDraw.Draw(im_)
                for kd, pts_, w_ in rests:
                    if kd == kind_:
                        d3.line([tuple(v_) for v_ in pts_.tolist()], fill=255, width=w_)
                        for pt in pts_[1:-1]:
                            d3.ellipse((pt[0] - w_ / 2, pt[1] - w_ / 2, pt[0] + w_ / 2, pt[1] + w_ / 2), fill=255)
                mask_ &= (np.array(im_) > 0) | ~deck_all
            deck_id, dn_ = ndimage.label(deck_all, np.ones((3, 3), int))
            for i, sl in enumerate(ndimage.find_objects(deck_id), 1):
                mine = [run for run in runs if "at" in run and (deck_id[run["at"][0]][run["at"][1]] == i).any()]
                if not mine:
                    continue
                allp = np.vstack([run["pts"] for run in mine])
                c0_ = allp.mean(0)
                ax = np.linalg.svd(allp - c0_, full_matrices=False)[2][0]
                # its height along its axis: what its runs say, a value every 2 m
                tt = (allp - c0_) @ ax
                zz_ = np.concatenate([run["z"] for run in mine])
                ub, inv = np.unique(np.round(tt * M / 2.0).astype(int), return_inverse=True)
                co = (ub * 2.0 / M, np.bincount(inv, zz_) / np.bincount(inv))
                edge = any(run["edge"] for run in mine) or any(a_.start == 0 or a_.stop == N for a_ in sl)
                decks[i] = {"c0": c0_, "ax": ax, "co": co, "edge": bool(edge), "kinds": sorted({run["kind"] for run in mine}), "by_map": any(run["map"] for run in mine)}
            deck_all &= np.isin(deck_id, list(decks)) & ~B
            over &= ndimage.distance_transform_edt(~deck_all) > 6.0 / M if deck_all.any() else True
    wet = water.copy()
    # where two cross: a railway runs on, a road is a bridge over water, a footpath a footbridge
    rail &= ~B
    roads &= ~B & ~rail
    paths &= ~B & ~roads & ~rail
    pipe &= ~B & ~roads & ~rail & ~paths
    water &= ~B & ~roads & ~rail & ~paths & ~pipe
    carried = ((roads | paths | rail) & (wet | over)) | (pipe & wet)        # what is carried over: its top runs level from bank to bank
    ways = roads | paths | rail | pipe | deck_all        # everything a tree or a colour of the ground keeps off
    # the ground's colour: grass, field or paved, from the land-use map and the photograph (ground_classes)
    land = {k_: polygons_mask(v_, px, N) for k_, v_ in (layers.get("land") or {}).items()}
    built = foot | mono_foot
    ground_k = ground_classes(ortN, land, M, ndimage.binary_dilation(built, iterations=qp(4)) | ways | water | outside, above > 2.0)
    ground_k[outside] = 0
    t = lap("roads", t)

    # ---- trees: every measured crown as its own little tree
    stage(dst, "trees")
    trees = np.zeros((N, N), np.float32)
    ntrees = 0
    own_trees = 0
    if p.get("trees", True):
        # no tree on a house or a monument: every outline of the cadastre counts, built or not, and every monument's footprint
        # (a cathedral taken out of the houses used to come back as a clump of tall trees)
        can = np.where(ndimage.binary_dilation(B | built, iterations=qp(5)) | ways | water, 0, above)
        can = np.where(can > 3.0, can, 0)
        can = ndimage.gaussian_filter(can, 3 * q)
    if p.get("trees", True) and gen:
        # a generalised map: woods as one smooth canopy, a tree on its own only when it is large (general_trees)
        trees, woods_, singles_ = general_trees(can, M, MPM, G_["trees"])
        trees[B | built | ways | water] = 0
        gen_said["trees"] = {"crowns": int((((can == ndimage.maximum_filter(can, size=max(3, int(4.0 / M)))) & (can > 3.0)).sum())), "woods": woods_, "single": singles_}
        ntrees = woods_ + singles_
    elif p.get("trees", True):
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
        trees[B | built | ways | water] = 0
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
    if (tower_at & B).any():
        # a tower's corners take the highest point a cell round them: a tip as wide as a nozzle draws is not missed by
        # the corners of the grid (they take every second or third measured point)
        tw_c = ndimage.maximum_filter(np.where(tower_at & B, roof - gbm, -np.inf), size=max(2, int(math.ceil(N / m)) + 1))[np.ix_(vi, vi)]
        Zr = np.where(np.isfinite(tw_c), np.maximum(Zr, mm(gb_all[np.ix_(vi, vi)]) + tw_c * scale), Zr)
    # a tree's tip is cut flat where it gets narrower than a printer can draw (about 0.85 mm): the top of a cone a few
    # tenths of a millimetre wide prints as a blob and a string, and costs a move and a retraction in every layer
    tip = max(2, int(round(0.85 / CELL))) + 1
    Zt = Zg + ndimage.grey_opening(ndimage.maximum_filter(trees, size=qp(3, 2))[np.ix_(vi, vi)] * scale, size=(tip, tip))
    cB = B[np.ix_(ci, ci)]
    two = np.ones((2, 2), bool)                          # nothing narrower than two cells
    # the decks on cells: a deck is a body of its own over the ground (a slab where the passage under it is open), so the
    # ground under it keeps what runs there. Where the deck's level is not 0.3 mm over the ground (its ends on the
    # abutments) there is no deck: the way lies on the ground as everywhere else
    cDk = np.zeros((m, m), bool)
    cDid = np.zeros((m, m), np.int32)
    kD = np.full((m, m), -1, np.int8)
    back = {}

    def deck_level(ids, col_, row_):
        """The level of the decks `ids` (0 = none) at points of the picture, in mm."""
        res = np.zeros(ids.shape)
        for i_ in np.unique(ids[ids > 0]):
            dk, at_ = decks[int(i_)], ids == i_
            t_ = (col_[at_] - dk["c0"][0]) * dk["ax"][0] + (row_[at_] - dk["c0"][1]) * dk["ax"][1]
            res[at_] = mm(np.interp(t_, dk["co"][0], dk["co"][1]))
            if dk.get("raise_mm"):
                # a long deck of a generalised map is lifted so that its passage can open: most in the middle, nothing at the ends
                t0_, t1_ = float(dk["co"][0].min()), float(dk["co"][0].max())
                ramp_ = max(1e-6, min(0.45 * (t1_ - t0_), RAISE_RAMP * (M / MPM) ** -1))
                u_ = np.clip(np.minimum(t_ - t0_, t1_ - t_) / ramp_, 0.0, 1.0)
                res[at_] += dk["raise_mm"] * u_ * u_ * (3 - 2 * u_)
        return res

    if deck_all.any():
        c0_ = ndimage.binary_closing(deck_all[np.ix_(ci, ci)], two) & ~ndimage.binary_dilation(cB | mono_foot[np.ix_(ci, ci)], np.ones((3, 3), bool))
        near_i = ndimage.distance_transform_edt(~deck_all, return_distances=False, return_indices=True)
        cDid = deck_id[near_i[0], near_i[1]][np.ix_(ci, ci)]
        whole = ndimage.binary_closing(deck_strip["rail"][np.ix_(ci, ci)], two) & c0_
        k0 = np.where(c0_, 0, -1).astype(np.int8)
        k0[ndimage.binary_closing(deck_strip["paths"][np.ix_(ci, ci)], two) & c0_] = 2
        k0[ndimage.binary_closing(deck_strip["roads"][np.ix_(ci, ci)], two) & c0_] = 1
        k0[whole] = 3
        cgc, cgr = np.meshgrid(ci.astype(float), ci.astype(float))
        zc_ = (Zg[:-1, :-1] + Zg[:-1, 1:] + Zg[1:, :-1] + Zg[1:, 1:]) / 4
        rise_ = deck_level(np.where(c0_, cDid, 0), cgc, cgr) - zc_
        up_ = c0_ & (rise_ >= 0.3)
        for i_ in np.unique(cDid[up_]):                   # a deck of a few cells or hardly over the ground is none
            one_ = up_ & (cDid == i_)
            if one_.sum() < 12 or float(rise_[one_].max()) < 0.6:
                up_ &= ~one_
        cDk = no_pinch(ndimage.binary_opening(up_, two))
        back = {w_: c0_ & ~cDk & (k0 == k_) for k_, w_ in enumerate(DECK_PARTS) if k_}
        cDid = np.where(cDk, cDid, 0)
        k0[whole & ndimage.binary_opening(rail_gap[np.ix_(ci, ci)] & whole, two)] = 0       # the gaps of the railway's dashes
        kD = class_no_pinch(np.where(cDk, k0, -1).astype(np.int8), cDk)
    cR = (roads[np.ix_(ci, ci)] | back.get("roads", False)) & ~cB
    cW = water[np.ix_(ci, ci)] & ~cB & ~cR
    cPt = (paths[np.ix_(ci, ci)] | back.get("paths", False)) & ~cB & ~cR                # tracks and footpaths, a railway's bed: empty without the detail
    cRl = (rail[np.ix_(ci, ci)] | back.get("rail", False)) & ~cB
    cT = (trees[np.ix_(ci, ci)] * scale > 0.35) & ~cB & ~cR & ~cW & ~cPt & ~cRl
    cB = no_pinch(ndimage.binary_opening(cB, two))
    cGap = np.zeros_like(cRl)
    if fine:
        cRl = no_pinch(ndimage.binary_closing(cRl, two) & ~cB)
        # the gaps of the railway's dashes are paved ground between the pieces of its bed
        whole = cRl
        cRl = no_pinch(whole & ~ndimage.binary_opening(rail_gap[np.ix_(ci, ci)] & whole, two))
        cGap = whole & ~cRl
        cR = no_pinch(ndimage.binary_closing(cR, two) & ~cB & ~cRl)
        # a sliver of a path left beside a road it runs along is no path
        cPt = no_pinch(ndimage.binary_opening(ndimage.binary_closing(cPt, two) & ~cB & ~cR & ~cRl, two))
        # a stream stays one line: the gaps a cell wide that the grid leaves in it are closed
        cW = no_pinch(ndimage.binary_closing(cW, two) & ~cB & ~cR & ~cRl & ~cPt)
    else:
        cR = no_pinch(ndimage.binary_closing(cR, two) & ~cB)
        cW = no_pinch(cW & ~cB & ~cR)
    # a pipeline's cells: paved ground's colour, never water, a tree or a step of the land
    cPipe = no_pinch(ndimage.binary_opening(ndimage.binary_closing(pipe[np.ix_(ci, ci)], two) & ~cB & ~cR & ~cRl & ~cPt, two))
    if cPipe.any():
        cW = no_pinch(cW & ~cPipe)
    cL = cR | cPt | cRl                                   # the cells of every line that is not water
    # trees keep one cell away from houses, roads and water: a tree's wall never stands in a house's wall or on a bank
    # (two walls in one place leave edges with four faces once the file's corners are welded: the farm reads it as open)
    cM = mono_foot[np.ix_(ci, ci)]
    cT = ndimage.binary_opening(cT, two) & ~ndimage.binary_dilation(cB | cL | cW | cM | cPipe | cDk, np.ones((3, 3), bool))
    cT = no_pinch(ndimage.binary_opening(cT, two))
    cGap = cGap | cPipe
    # what is carried over water or where the map draws a bridge: the measured ground dips to the water there (a bridge is
    # no ground), so the top is laid level, on a line from the bank at one end to the bank at the other; a pipeline
    # stands PIPE_RISE over that. On corners the lowest of the four cells, so the sides fall inside the span's own cells
    lift = np.zeros((m, m))
    cSpan = carried[np.ix_(ci, ci)] & (cL | cPipe)
    spans_said = 0
    if cSpan.any():
        zc = (Zg[:-1, :-1] + Zg[:-1, 1:] + Zg[1:, :-1] + Zg[1:, 1:]) / 4
        ls_, _n = ndimage.label(cSpan, np.ones((3, 3), int))
        reach_ = max(4, int(round(3.0 / CELL)))
        for k_, sl in enumerate(ndimage.find_objects(ls_), 1):
            big = tuple(slice(max(0, a_.start - reach_), min(m, a_.stop + reach_)) for a_ in sl)
            comp = ls_[big] == k_
            bank = ndimage.binary_dilation(comp, iterations=reach_) & (cL | cPipe)[big] & ~cSpan[big]
            if bank.sum() < 4:
                continue
            rr, cc_ = np.nonzero(comp | bank)
            c0_ = np.array([cc_.mean(), rr.mean()])
            ax = np.linalg.svd(np.column_stack((cc_, rr)) - c0_, full_matrices=False)[2][0]
            tc = (np.column_stack(np.nonzero(comp)[::-1]) - c0_) @ ax
            tb = (np.column_stack(np.nonzero(bank)[::-1]) - c0_) @ ax
            zb = zc[big][bank]
            if (tb < tc.min()).sum() >= 2 and (tb > tc.max()).sum() >= 2:
                deck = np.polyval(np.polyfit(tb, zb, 1), tc)
            else:
                deck = np.full(len(tc), float(np.median(zb)))       # one bank on the plate: level with it
            lift[big][comp] = np.clip(deck - zc[big][comp], 0.0, SPAN_MOST)
            spans_said += 1
    lift[cPipe] += PIPE_RISE
    if lift.any():
        lp_ = np.pad(lift, 1, mode="edge")
        Zg = Zg + np.minimum(np.minimum(lp_[:-1, :-1], lp_[:-1, 1:]), np.minimum(lp_[1:, :-1], lp_[1:, 1:]))
    # the ground's classes on cells: a field and paving are patches at least two cells wide, the rest is grass
    gC = ground_k[np.ix_(ci, ci)]
    free = ~(cB | cL | cW | cT)
    # the kinds of land told apart by height (params.detail.land, docs/W.md section 15): every kind lies `step` mm times its
    # level above the plain ground, all in the ground's colour (a field is then no colour of its own). A level is a
    # patch at least three cells wide and LAND_LEAST mm2 large; a tree stands on it, a house, a road, a path and water
    # keep the ground as it was measured (the land falls to them within one cell)
    lvl = np.zeros((m, m), np.int8)
    land_said = {}
    fence, fence_rise = np.zeros((m, m), bool), 0.0
    furrow, furrow_rise = np.zeros((m, m), bool), 0.0
    if land_step > 0:
        gC = np.where(gC == 1, 0, gC)
        garden = lambda a: str(a.get("typ_pudy_k") or "") == "ZA"
        want = {str(k_): int(v_) for k_, v_ in (land_opt.get("levels") or {"field": 0, "meadow": 1, "orchard": 2}).items()}
        raw = np.zeros((N, N), np.int8)
        kind_c = {}
        # the cadastre's lots (layers.lots, kept with their kind): a lot of the kind "garden" (5) is a garden too, the map
        # alone leaves the gardens of newer houses unnamed and they would lie as low as the field behind them
        lots = [p_ for p_ in [layers.get("lots")] if p_ and os.path.exists(p_)]
        lot = lambda a: str(a.get("druhpozemkukod") or "") in ("5", "5.0")
        yard = lambda a: str(a.get("druhpozemkukod") or "") in ("13", "13.0")
        for kind in sorted(want, key=lambda k_: want[k_]):
            mk = polygons_mask((layers.get("landuse") or {}).get(kind), px, N, (lambda a: not garden(a)) if kind == "orchard" else garden if kind == "garden" else None)
            if kind == "garden" and lots:
                mk2 = polygons_mask(lots, px, N, lot)
                mk = mk2 if mk is None else mk | mk2
            if mk is not None:
                kind_c[kind] = mk[np.ix_(ci, ci)]
                if want[kind] > 0:
                    raw[mk] = want[kind]
        rawc = raw[np.ix_(ci, ci)]
        least_cells = max(9, int((G_["land"] if gen else LAND_LEAST) / (CELL * CELL)))
        for L_ in range(1, int(rawc.max()) + 1):
            reg = ndimage.binary_opening(rawc >= L_, np.ones((3, 3), bool))
            lb_, n_ = ndimage.label(reg)
            if n_:
                big = np.bincount(lb_.ravel()) >= least_cells
                big[0] = False
                lvl += big[lb_]
        lvl[cB | cL | cW | cM | cGap | cDk] = 0
        land_said = {"step_mm": land_step, "levels": want, "share": {k_: round(float((kind_c[k_] & (lvl == v_) & free).sum()) / max(1, int(free.sum())), 3) if k_ in kind_c else 0 for k_, v_ in want.items() if v_ > 0}}
        # a garden is told from a meadow by its fence (the owner, 10 Dec 2026: "louka má trávu jako zahrada, ale zahrady mají
        # ploty"): a low ridge in the ground's colour round every garden, FENCE_WIDE wide at its foot (at least three
        # cells), open where a road, a path or water runs through it (a gate) and clear of houses. A garden is a lot of
        # the cadastre, and lots that are one garden are joined (the owner, 11 Dec: "některé zahrady mají spojené pozemky,
        # takže plot není s hranicí pozemku"): the cadastre does not say who owns a lot, so a garden lot with no house on
        # it or at it (a building of HOUSE_LEAST m2) goes to the garden lot it shares the longest border with, one with
        # a house first. Where the cadastre did not answer the fence runs round the map's gardens
        fence_rise = 0.0 if gen else float(land_opt.get("fence") or 0.0)      # a generalised map: no fences (a garden is a few mm)
        src = [(p_, lot) for p_ in lots] or [(p_, garden) for p_ in ((layers.get("landuse") or {}).get("garden") or []) if p_ and os.path.exists(p_)]
        if fence_rise > 0 and src:
            from PIL import Image, ImageDraw
            wide = max(3, int(np.ceil(FENCE_WIDE / CELL - 0.2)))
            im = Image.new("I", (m, m), 0)
            dr = ImageDraw.Draw(im)
            n_lots = 0
            # the garden lots first, then (cadastre only) the built lots: a house's lot "zastavěná plocha a nádvoří" (13)
            # is the yard of the garden it lies in
            for path, keep in src + [(p_, yard) for p_ in lots]:
                if keep is yard:
                    n_gardens = n_lots
                for kind, rings in features(path, keep):
                    pts = [(u_ * m / N, v_ * m / N) for u_, v_ in (px(a_, b_) for a_, b_ in rings[0])] if kind == "poly" and rings else []
                    if len(pts) >= 3:
                        n_lots += 1
                        dr.polygon(pts, fill=n_lots)
            if not lots:
                n_gardens = n_lots
            gid = np.array(im).astype(np.int32)
            joined = 0
            if lots and n_lots > 1:
                cell_m = CELL / to_x
                # a house belongs to the one lot most of it stands on
                has = np.zeros(n_lots + 1, bool)
                hl, hn = ndimage.label(cB)
                found_c = found[np.ix_(ci, ci)]
                for h_, sl in enumerate(ndimage.find_objects(hl), 1):
                    on = gid[sl][hl[sl] == h_]
                    if found_c[sl][hl[sl] == h_].mean() > 0.5:
                        continue                                  # a shed found by its height is nobody's house
                    if on.size * cell_m * cell_m >= HOUSE_LEAST and (on > 0).any():
                        has[np.bincount(on[on > 0]).argmax()] = True
                # the borders two lots share, counted in cells (lots a cell apart still share it: the grid may split them)
                share = {}
                for a_, b_ in ((gid[:, :-1], gid[:, 1:]), (gid[:-1, :], gid[1:, :]), (gid[:, :-2], gid[:, 2:]), (gid[:-2, :], gid[2:, :])):
                    ok = (a_ > 0) & (b_ > 0) & (a_ != b_)
                    for x_, y_ in zip(a_[ok].tolist(), b_[ok].tolist()):
                        share[(x_, y_)] = share[(y_, x_)] = share.get((x_, y_), 0) + 1
                top = list(range(n_lots + 1))

                def root(k_):
                    while top[k_] != k_:
                        k_ = top[k_]
                    return k_
                # a built lot goes to the garden it shares the longest border with and brings its house; one with no
                # garden at it is no garden (no fence round it)
                for k_ in range(n_gardens + 1, n_lots + 1):
                    near = sorted(((c_, o_) for (a_, o_), c_ in share.items() if a_ == k_ and o_ <= n_gardens), reverse=True)
                    top[k_] = near[0][1] if near else 0
                    if near and has[k_]:
                        has[near[0][1]] = True
                for k_ in range(1, n_gardens + 1):
                    if has[k_]:
                        continue
                    near = sorted(((has[o_], c_, o_) for (a_, o_), c_ in share.items() if a_ == k_ and o_ <= n_gardens and c_ >= 2 * wide), reverse=True)
                    if near and root(near[0][2]) != k_:
                        top[k_] = root(near[0][2])
                        joined += 1
                gid = np.array([root(k_) for k_ in range(n_lots + 1)], np.int32)[gid]
            sz = wide + 1
            ring = ndimage.maximum_filter(gid, size=sz) != ndimage.minimum_filter(gid, size=sz)
            ring &= ~ndimage.binary_dilation(cB | cL | cW | cM | cGap | cDk, np.ones((3, 3), bool))
            ring = ndimage.binary_opening(ring, np.ones((3, 3), bool))
            lb_, n_ = ndimage.label(ring, np.ones((3, 3), int))
            if n_:
                big = np.bincount(lb_.ravel()) >= 3 * wide * wide            # a piece shorter than three widths is no fence
                big[0] = False
                fence = big[lb_]
            land_said["fence"] = {"rise_mm": fence_rise, "wide_mm": round(wide * CELL, 2), "by": "cadastre" if lots else "map", "lots": n_gardens, "joined": joined,
                                  "share": round(float(fence.sum()) / max(1, int(free.sum())), 3)}
        # a field is told by its furrows (the owner, 11 Dec 2026): ridges one FURROW apart, three cells wide at the foot,
        # along the longer side of the field, on the plain ground of the field only and two cells short of its edge
        # the furrows are a hatch in millimetres of the print (the sign of a field, not a detail of the place): they stay
        furrow_rise = 0.0 if gen and not G_["furrow"] else float(land_opt.get("furrow") or 0.0)
        if furrow_rise > 0 and kind_c.get("field") is not None:
            fc = ndimage.binary_erosion(kind_c["field"] & (lvl == 0) & free & ~cM & ~cGap & ~cDk & ~ndimage.binary_dilation(fence), iterations=2)
            lb_, n_ = ndimage.label(fc)
            step = max(6, int(round(FURROW / CELL)))
            rows_, cols_ = np.indices((m, m))
            for k_, sl in enumerate(ndimage.find_objects(lb_), 1):
                along = (sl[1].stop - sl[1].start) >= (sl[0].stop - sl[0].start)        # wider than tall: furrows run east to west
                furrow[sl] |= (lb_[sl] == k_) & (((rows_ if along else cols_)[sl] % step) < 3)
            furrow = ndimage.binary_opening(furrow, np.ones((3, 3), bool))
            land_said["furrow"] = {"rise_mm": furrow_rise, "apart_mm": round(step * CELL, 2), "share": round(float(furrow.sum()) / max(1, int(free.sum())), 3)}
    lp = np.pad(lvl, 1, mode="edge")
    Zl = land_step * np.minimum(np.minimum(lp[:-1, :-1], lp[:-1, 1:]), np.minimum(lp[1:, :-1], lp[1:, 1:]))      # on corners: the lowest of the four cells
    for cells_, rise_ in ((fence, fence_rise), (furrow, furrow_rise)):
        fp = np.pad(cells_, 1, mode="edge")
        Zl = Zl + rise_ * (fp[:-1, :-1] & fp[:-1, 1:] & fp[1:, :-1] & fp[1:, 1:])
    ZG = Zg + Zl                                          # the ground as it is drawn: measured, stepped by the kind of land, fenced
    cF = no_pinch(ndimage.binary_opening((gC == 1) & free, two))
    cP = no_pinch(ndimage.binary_opening(((gC == 2) | cGap) & free & ~cF, two))
    if gen:
        # paved ground and a field in their colour only as patches of some mm2, three cells wide at least
        for nm_, cells_ in (("paved", cP), ("field", cF)):
            keep_ = ndimage.binary_opening(ndimage.binary_closing(cells_, np.ones((3, 3), bool)) & free & ~(cF if nm_ == "paved" else cP), np.ones((3, 3), bool))
            lb_, n_ = ndimage.label(keep_)
            if n_:
                big = np.bincount(lb_.ravel()) * CELL * CELL >= G_["paved"]
                big[0] = False
                keep_ = big[lb_]
            cells_[:] = no_pinch(keep_ | (cGap & cells_ if nm_ == "paved" else False))
    # the roofs' classes on cells, and the corners where two colours meet (no square of a roof may run across them)
    kC = class_no_pinch(np.where(cB, roof_k[lab[np.ix_(ci, ci)]] if roof_px is None else np.maximum(roof_px[np.ix_(ci, ci)], 0), -1).astype(np.int8), cB)
    kp = np.pad(kC, 1, constant_values=-1)
    q4 = np.stack((kp[:-1, :-1], kp[:-1, 1:], kp[1:, :-1], kp[1:, 1:]))
    k_edge = (q4.max(0) >= 0) & (np.where(q4 < 0, 99, q4).min(0) != q4.max(0))

    # straight edges: a corner of the grid on the edge of a house, a road or water moves onto the true outline (read
    # between the picture's points), so the edge is a line and not stairs of cells
    W_ = m + 1
    pos = np.arange(W_) * NN / m
    rr, cc = np.meshgrid(pos, pos, indexing="ij")
    dr_ = np.zeros((W_, W_))
    dc_ = np.zeros((W_, W_))
    moved = np.zeros((W_, W_), bool)
    for cells, mask in ((cDk, deck_all), (cB, B), (cR, roads), (cRl, rail), (cPt, paths), (cW, water)):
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
    sunk = cL | cW
    # how deep a cell lies under the ground: a road and water two layers, a path one, a railway's bed stands above it
    dep = DEPTH * (cR | cW) + PATH_DEPTH * cPt - RAIL_RISE * cRl
    pd = np.pad(dep, 1, mode="edge")
    q4d = np.stack((pd[:-1, :-1], pd[:-1, 1:], pd[1:, :-1], pd[1:, 1:]))
    # corners that touch only sunk cells go down (sharp banks), by the shallowest of them; only a railway's cells: up
    Zs = ZG - np.where(q4d.min(0) > 0, q4d.min(0), np.where(q4d.max(0) < 0, q4d.max(0), 0.0))
    Ztop_house = np.maximum(Zr, Zg + (G_["houses"]["rise"] if gen else 0.6))
    Ztop_tree = np.maximum(Zt, ZG + 0.3)
    # the decks: a level top from abutment to abutment, under it a slab DECK_SLAB thick where the passage is at least
    # DECK_CLEAR high (the ground, the lower way or the water runs through), a solid block down into the ground
    # elsewhere (the abutments, a low span, a deck cut by the plate's edge, the posts of a footbridge with stairs).
    # A corner between an open and a solid cell is solid: the passage ends in a steep chamfer one cell long
    over_plate = {"ground": free & ~cF & ~cP, "field": cF, "paved": cP}
    plate = max(over_plate, key=lambda w_: int(over_plate[w_].sum()))      # the commonest ground: the plate of the colour file
    cOpen = np.zeros((m, m), bool)
    Ztop_deck = Ztop_deck_d = Zbot_deck = None
    k_edge_d = np.zeros((W_, W_), bool)
    props, spans_said = [], []
    if cDk.any():
        ip = np.pad(cDid, 1)
        ids4 = np.maximum(np.maximum(ip[:-1, :-1], ip[:-1, 1:]), np.maximum(ip[1:, :-1], ip[1:, 1:]))
        floor = np.maximum(ZG, Zs)
        decks_raised = 0
        if gen and G_.get("raise_long"):
            # a long deck whose passage is lower than a layered print can open: lifted (like the raised low houses) so that
            # the passage under its middle is the least openable height; short decks and decks cut by the plate stay solid
            Pc0 = deck_level(ids4, cc, rr)
            c4_ = lambda Z: (Z[:-1, :-1] + Z[:-1, 1:] + Z[1:, :-1] + Z[1:, 1:]) / 4
            clr0 = c4_(Pc0) - DECK_SLAB - c4_(floor)
            for i_, dk in decks.items():
                dk["raise_mm"] = 0.0
                mine_ = cDk & (cDid == i_)
                len_mm = float(np.ptp(dk["co"][0])) * M / MPM
                if dk["edge"] or not mine_.any() or len_mm < G_["raise_long"]:
                    continue
                need_ = max(clear_least, 0.0) + 0.1 - float(np.percentile(clr0[mine_], 90))
                if need_ > 0.05:
                    dk["raise_mm"] = round(min(need_, RAISE_MOST), 2)
                    decks_raised += 1
        Pc = deck_level(ids4, cc, rr)
        und = Pc - DECK_SLAB
        ca4 = lambda Z: (Z[:-1, :-1] + Z[:-1, 1:] + Z[1:, :-1] + Z[1:, 1:]) / 4
        mn4 = lambda Z: np.minimum(np.minimum(Z[:-1, :-1], Z[:-1, 1:]), np.minimum(Z[1:, :-1], Z[1:, 1:]))
        cOpen = cDk & (mn4(und - floor) >= clear_least) & ~np.isin(cDid, [i_ for i_, dk in decks.items() if dk["edge"]]) & ~deck_post[np.ix_(ci, ci)]
        cOpen = ndimage.binary_opening(cOpen, two)
        lo_, _n = ndimage.label(cOpen)
        through = np.unique(lo_[ndimage.binary_dilation(~cDk, np.ones((3, 3), bool)) & cOpen])      # an opening reaches the deck's side
        through = through[(through > 0) & (np.bincount(lo_.ravel())[through] * CELL * CELL >= 2.0)]      # and is no pinhole (2 mm2)
        cOpen &= np.isin(lo_, through)
        sp_ = np.pad(cDk & ~cOpen, 1)
        Zbot_deck = np.where(sp_[:-1, :-1] | sp_[:-1, 1:] | sp_[1:, :-1] | sp_[1:, 1:], np.minimum(Zg, und) - UNDER, und)

        def deck_top(dep_):
            """The deck's top on corners: `dep_` mm under its level on cells (a corner goes down or up only among cells that all do)."""
            pdn = np.pad(np.where(cDk, dep_, np.nan), 1, constant_values=np.nan)
            q4n = np.stack((pdn[:-1, :-1], pdn[:-1, 1:], pdn[1:, :-1], pdn[1:, 1:]))
            lo4, hi4 = np.where(np.isnan(q4n), np.inf, q4n).min(0), np.where(np.isnan(q4n), -np.inf, q4n).max(0)
            dc = np.where(np.isfinite(lo4), np.where(lo4 > 0, lo4, np.where(hi4 < 0, hi4, 0.0)), 0.0)
            return np.maximum(Pc - dc, floor + 0.1)

        # a deck is level: its roads and paths lie flush in it, told by their colour (a bed 0.4 mm deep would take half the
        # slab); only a railway's dashes stand above it as they do above the ground
        Ztop_deck = Ztop_deck_d = deck_top(-RAIL_RISE * (kD == 3.0))
        kpd = np.pad(kD, 1, constant_values=-1)
        q4k = np.stack((kpd[:-1, :-1], kpd[:-1, 1:], kpd[1:, :-1], kpd[1:, 1:]))
        k_edge_d = (q4k.max(0) >= 0) & (np.where(q4k < 0, 99, q4k).min(0) != q4k.max(0))
        # an opening longer than a printer bridges (SPAN_FREE) is held from below every SPAN_FREE at most: where the
        # place is dry land and no way (a third of the step to either side is searched) by a pier PIER_WIDE thick that
        # stays, grown into the slab; over water or a way by a fin FIN_WIDE thick that ends FIN_GAP under the slab and is
        # snapped off after the print. Both stand across the deck, in the plate's colour (it is in every layer there:
        # no tool is changed for them)
        fl_c, und_c, top_c_ = ca4(floor), ca4(und), ca4(Ztop_deck)
        wetway = cW | cL
        for i_, dk in decks.items():
            mine = cDk & (cDid == i_)
            if not mine.any():
                continue
            op = cOpen & mine
            r_, c_ = np.nonzero(mine)
            said = {"at_mm": [round(float((c_.mean() + 0.5) * CELL), 1), round(float(SIDE - (r_.mean() + 0.5) * CELL), 1)], "carries": dk["kinds"], "by_map": dk["by_map"], "open": bool(op.any()),
                    "rise_mm": round(float((top_c_ - fl_c)[mine].max()), 2), "raised_mm": float(dk.get("raise_mm", 0.0)), "edge": dk["edge"], "fins": 0, "piers": 0,
                    "axis": [round(float(dk["ax"][0]), 3), round(float(-dk["ax"][1]), 3)], "long_mm": round(float(np.ptp(np.column_stack((c_, -r_)) @ np.array([dk["ax"][0], -dk["ax"][1]])) * CELL), 1)}
            spans_said.append(said)
            if not op.any():
                continue
            axp = np.array([dk["ax"][0], -dk["ax"][1]])
            nrm = np.array([-axp[1], axp[0]])
            r_, c_ = np.nonzero(op)
            xy = np.column_stack(((c_ + 0.5) * CELL, SIDE - (r_ + 0.5) * CELL))
            s_, n_ = xy @ axp, xy @ nrm
            b_ = np.floor((s_ - s_.min()) / CELL + 0.5).astype(int)
            lb1, n1 = ndimage.label(ndimage.binary_closing(np.pad(np.bincount(b_) >= 2, 1), np.ones(3, bool))[1:-1])
            said["clear_mm"] = round(float((und_c - fl_c)[op].max()), 2)
            said["open_mm"] = 0.0
            for j_ in range(1, n1 + 1):
                st = np.flatnonzero(lb1 == j_)
                long_ = len(st) * CELL
                said["open_mm"] = round(max(said["open_mm"], long_), 1)
                if long_ <= SPAN_FREE:
                    continue
                many = int(math.ceil(long_ / SPAN_FREE)) - 1
                gap_ = long_ / (many + 1)
                seek = int(0.33 * gap_ / CELL)
                for q_ in range(1, many + 1):
                    b0 = int(st[0]) + int(round(q_ * gap_ / CELL))
                    best = None
                    for sh in sorted(range(-seek, seek + 1), key=abs):
                        sel = np.abs(b_ - (b0 + sh)) <= 1
                        if sel.sum() < 2:
                            continue
                        dry = float(wetway[r_[sel], c_[sel]].mean()) < 0.2
                        if best is None or dry:
                            best = (sh, sel, dry)
                        if dry:
                            break
                    if best is None:
                        continue
                    sh, sel, pier = best
                    n0, n1_ = float(n_[sel].min()) - CELL / 2, float(n_[sel].max()) + CELL / 2
                    wide_ = (n1_ - n0) - (0.3 if n1_ - n0 > 1.5 else 0.0)
                    zf = float(fl_c[r_[sel], c_[sel]].min()) - 0.5
                    zt = float(und_c[r_[sel], c_[sel]].min()) + (DECK_SLAB / 2 if pier else -FIN_GAP)
                    if zt - zf < 0.6:
                        continue
                    mid = axp * (float(s_.min()) + (b0 + sh + 0.5) * CELL) + nrm * (n0 + n1_) / 2
                    box_ = MF.Manifold.cube([wide_, PIER_WIDE if pier or zt - zf > FIN_TALL else FIN_WIDE, zt - zf], True).rotate([0.0, 0.0, math.degrees(math.atan2(nrm[1], nrm[0]))]).translate([float(mid[0]), float(mid[1]), (zt + zf) / 2])
                    props.append(box_.as_original())
                    said["piers" if pier else "fins"] += 1
        info["decks"] = len(spans_said)
        if gen:
            info["decks_raised"] = decks_raised
            gen_said["decks_raised"] = decks_raised
        info["open_spans"] = sum(1 for s_ in spans_said if s_["open"])
        info["span_supports"] = sum(s_["fins"] for s_ in spans_said)
        info["span_piers"] = sum(s_["piers"] for s_ in spans_said)
    saved = {}
    LMAX = 4 if p.get("squares", True) else 0             # squares off: the grid cell by cell (for measuring what the squares cost)

    def body(cells, ztop, zbot, tol=QUAD_TOL, what=None, fixed=None, classes=None, deep=None):
        """
        A closed body over the cells: top and bottom on the corner heights, walls where the cells end. (V, F) or None.
        With `classes` (a class a cell): (V, F, runs), the triangles sorted by the class of the cell they belong to and
        `runs` = [(class, first, one past the last)], so each class keeps a colour of its own through the union.
        With `deep` (a tolerance in mm) the underside is a surface of its own, drawn in squares of up to 64 cells that
        stay within `deep` of `zbot`: an underside lies inside the ground, nobody sees it and no printer draws it, so it
        need not cost as many triangles as the top (the caller keeps `zbot` deeper than the ground above it by more than `deep`).
        """
        if not cells.any():
            return None
        fx = moved if fixed is None else fixed
        F, sv = sheet(cells, (ztop, zbot) if deep is None else (ztop,), tol, fx, lmax=LMAX)
        Fb, svb = (F, sv) if deep is None else sheet(cells, (zbot,), deep, fx, lmax=6 if LMAX else 0)
        if what:
            saved[what] = int(sv) + int(svb)
        off = W_ * W_
        r, c = np.nonzero(cells)
        v00, v01, v10, v11 = r * W_ + c, r * W_ + c + 1, (r + 1) * W_ + c, (r + 1) * W_ + c + 1
        Fs = [F, Fb[:, ::-1] + off]
        ks = []
        if classes is not None:
            # a triangle of the top belongs to the cell its middle lies in (a square never runs across two classes)
            of = lambda F_: classes[np.minimum((F_ // W_).sum(1) // 3, m - 1), np.minimum((F_ % W_).sum(1) // 3, m - 1)]
            ks = [of(F), of(Fb)]
        pad = np.pad(cells, 1)
        for d_r, d_c, a, b in ((-1, 0, v00, v01), (1, 0, v11, v10), (0, -1, v10, v00), (0, 1, v01, v11)):
            e = ~pad[r + 1 + d_r, c + 1 + d_c]
            a_, b_ = a[e], b[e]
            Fs += [np.column_stack((a_, b_, off + a_)), np.column_stack((b_, off + b_, off + a_))]
            if classes is not None:
                ks += [classes[r[e], c[e]]] * 2
        V = np.vstack((np.column_stack((GX, GY, ztop.ravel())), np.column_stack((GX, GY, zbot.ravel()))))
        if classes is None:
            return compact(V, np.vstack(Fs))
        Fa, ka = np.vstack(Fs), np.concatenate(ks)
        order_ = np.argsort(ka, kind="stable")
        Fa, ka = Fa[order_], ka[order_]
        cut = np.flatnonzero(np.r_[True, ka[1:] != ka[:-1], True])
        Vc, Fc = compact(V, Fa)
        return Vc, Fc, [(int(ka[a_]), int(a_), int(b_)) for a_, b_ in zip(cut[:-1], cut[1:])]

    # the ground: one surface over the whole plate (beds cut in), drawn class by class so each run of triangles is one colour
    hidden = ndimage.binary_erosion(cB | cT, np.ones((3, 3), bool))       # ground no one sees: inside a house or under a tree
    runs, at = [], 0
    Ft = []
    for what, cells, tol in (("ground", ~(sunk | hidden | cF | cP), QUAD_TOL), ("field", cF, QUAD_TOL), ("paved", cP, QUAD_TOL), ("hidden", hidden, HIDDEN_TOL), ("roads", cR, QUAD_TOL), ("paths", cPt, QUAD_TOL), ("rail", cRl, QUAD_TOL),
                             ("water", cW, QUAD_TOL)):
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

    first = MF.Manifold.reserve_ids(len(PARTS) + 1)
    ID = {what: first + i for i, what in enumerate(PARTS)}
    ID["hidden"] = ID["rim"] = ID["ground"]
    CLASS = {first + i: i for i in range(len(PARTS))}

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
    # the houses: one body, every roof (and its walls) a run of triangles in its roof's colour
    hb = body(cB, Ztop_house, Zg - UNDER, what="houses", fixed=moved | k_edge, classes=kC, deep=UNDER_TOL)
    houses = None
    if hb is not None:
        houses = manifold(hb[0], hb[1], [(first + ROOF0 + k_, a_, b_) for k_, a_, b_ in hb[2]], "houses")
        bodies.append(houses)
    bodies += monuments
    if cDk.any():
        db = body(cDk, Ztop_deck, Zbot_deck, what="decks", fixed=moved | k_edge_d, classes=kD)
        bodies.append(manifold(db[0], db[1], [(ID[DECK_PARTS[k_]], a_, b_) for k_, a_, b_ in db[2]], "decks"))
        for box_ in props:
            CLASS[box_.original_id()] = PARTS.index(plate)
        bodies += props
    tb = body(cT, Ztop_tree, Zg - UNDER, tol=QUAD_TOL, deep=UNDER_TOL)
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
    # the print must not be refused after it was paid for: every layer above the ground holds something a nozzle can
    # draw, and nothing begins in the air. Houses and trees only get narrower upwards, so only a monument can break
    # this; one that still does after it was mended is left out (build_printable), anything else stops the build
    fit = printable(MF, solid, max(float(Zs.max()), float(Ztop_deck[np.pad(cDk, ((0, 1), (0, 1)))].max()) if cDk.any() else 0.0) - z0, [(b_[0] - x0, b_[1] - y0, b_[3] - x0, b_[4] - y0) for b_ in (mo_.bounding_box() for mo_ in monuments)])
    if fit["empty"] or (fit["floating"] and monuments):
        raise Invalid("not_printable", "empty layers %s, floating parts %d" % (fit["empty"][:3], fit["floating"]))
    t = lap("printable", t)

    # ---- the one-colour solid, its triangles sorted by what they show
    stage(dst, "writing")
    mesh = solid.to_mesh()
    V = np.asarray(mesh.vert_properties, np.float64)[:, :3]
    F = np.asarray(mesh.tri_verts, np.int64)
    ri, ro = np.asarray(mesh.run_index, np.int64) // 3, np.asarray(mesh.run_original_id, np.int64)
    monument_ids = {mf_.original_id() for mf_ in monuments}
    cls = np.zeros(len(F), np.int8)
    STONE = PARTS.index("monuments")
    for a, b, oid in zip(ri[:-1], ri[1:], ro):
        oid = int(oid)
        if oid in monument_ids:
            # a monument: what faces up is its roof (the colour the photograph shows), the rest is stone
            cls[a:b] = STONE
            if oid in mono_roof:
                tri_ = V[F[a:b]]
                nrm = np.cross(tri_[:, 1] - tri_[:, 0], tri_[:, 2] - tri_[:, 0])
                up = nrm[:, 2] > 0.42 * np.maximum(np.linalg.norm(nrm, axis=1), 1e-12)
                cls[a:b][up] = mono_roof[oid]
        else:
            cls[a:b] = CLASS.get(oid, 0)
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

    # the ground is the whole plate in the colour of its commonest class; the other classes, the roads and the water lie
    # in it as bodies of their own (a later part takes the place where two overlap), every roof colour is a body.
    # The file is kept under DESIGN_MOST triangles (the site reads the colours of a 3MF up to 2 000 000, a big town had
    # 2.2 to 2.5 million): what nobody sees is drawn roughly (the plate under a patch of another colour lies 0.45 mm
    # lower and rough, every underside is deep and rough), and only if that is not enough (a town: its ground is cut into
    # so many small patches that hardly any squares fit) every part is thinned within a few hundredths of a millimetre
    # (level 1: 0.03 mm, level 2: 0.06 mm; Manifold.simplify, as the trees always were). The printed solid is never thinned so
    cG = no_pinch(free & ~cF & ~cP)
    over = {"ground": cG, "field": cF, "paved": cP}
    plate = max(over, key=lambda w_: int(over[w_].sum()))  # the commonest ground is the plate itself: the least is drawn twice
    covered = cL | cW
    for what in over:
        if what != plate:
            covered = covered | over[what]
    pdc = np.pad(covered, 1, constant_values=False)
    Zd = ZG - 0.45 * (pdc[:-1, :-1] & pdc[:-1, 1:] & pdc[1:, :-1] & pdc[1:, 1:])      # corners that touch only covered cells

    def design_parts(level):
        tol = 0.04                                         # the flat pieces one sees
        eps = (0.0, 0.03, 0.06)[level]
        named = []
        Fd, at_ = [], 0
        for cells, t_ in ((~(covered | hidden), tol), (covered | hidden, HIDDEN_TOL)):
            Fd.append(sheet(cells, (Zd,), t_, moved, lmax=LMAX)[0])
        Vd = np.vstack((np.column_stack((GX, GY, Zd.ravel())), np.column_stack((GX[ring], GY[ring], np.zeros(L))), [[SIDE / 2, SIDE / 2, 0.0]]))
        Vd, Fd = compact(Vd, np.vstack(Fd + [rim]))
        named.append((plate, placed_part(manifold(Vd, Fd, None, "plate"))))
        for what in ("ground", "field", "paved"):
            bd = body(over[what], ZG, Zg - UNDER, tol=tol, deep=UNDER_TOL) if what != plate else None
            if bd is not None:
                named.append((what, placed_part(bd)))
        # a road and a path lie flush in their colour, a railway's bed stands above the ground, water a little under it
        for what, cells, ztop in (("roads", cR, Zg), ("paths", cPt, Zg), ("rail", cRl, np.maximum(Zs, Zg)), ("water", cW, Zg - 0.15)):
            bd = body(cells, ztop, Zg - UNDER, tol=tol, deep=UNDER_TOL)
            if bd is not None:
                named.append((what, placed_part(bd)))
        by_roof = {k_: [] for k_ in range(4)}
        stone = []
        try:
            for k_ in range(4):
                bd = body(cB & (kC == k_), Ztop_house, Zg - UNDER, deep=UNDER_TOL)
                if bd is not None:
                    by_roof[k_].append(manifold(bd[0], bd[1], None, "roof"))
        except Invalid:
            by_roof = {0: [], 1: [], 2: [], 3: [houses]}   # the colours cannot be parted cleanly here: the houses in one
        for mono in monuments:
            part = mono_roof.get(mono.original_id())
            lean = mono.simplify(0.05)
            if lean.status() == MF.Error.NoError and not lean.is_empty():
                mono = lean
            skin = core = None
            if part is not None:
                try:
                    low = mono.translate([0, 0, -SKIN])
                    skin, core = mono - low, mono ^ low
                    if skin.status() != MF.Error.NoError or core.status() != MF.Error.NoError or skin.is_empty() or core.is_empty():
                        skin = core = None
                except Exception:  # noqa: BLE001 - the monument stays one body of stone
                    skin = core = None
            if skin is None:
                stone.append(mono)
            else:
                by_roof[part - ROOF0].append(skin)
                stone.append(core)
        for k_ in range(4):
            if by_roof[k_]:
                named.append((PARTS[ROOF0 + k_], placed_part(by_roof[k_][0] if len(by_roof[k_]) == 1 else MF.Manifold.compose(by_roof[k_]))))
        if stone:
            named.append(("monuments", placed_part(stone[0] if len(stone) == 1 else MF.Manifold.compose(stone))))
        if tree_m is not None:
            named.append(("trees", placed_part(tree_m)))
        named = [(w_, b_) for w_, b_ in named if b_ is not None]
        if cDk.any():
            # the decks: each colour of a deck joins the part of that colour (one body with it), the fins and piers the plate
            more = {}
            for k_, w_ in enumerate(DECK_PARTS):
                bd = body(cDk & (kD == k_), Ztop_deck_d, Zbot_deck, tol=tol)
                if bd is not None:
                    more.setdefault(w_, []).append(manifold(bd[0], bd[1], None, "deck"))
            if props:
                more.setdefault(plate, []).extend(props)
            for w_, add in more.items():
                add = placed_part(add[0] if len(add) == 1 else MF.Manifold.batch_boolean(add, MF.OpType.Add))
                at_ = next((i_ for i_, (n_, _b) in enumerate(named) if n_ == w_), None)
                if at_ is None:
                    named.append((w_, add))
                else:
                    b_ = named[at_][1]
                    named[at_] = (w_, (b_ if isinstance(b_, MF.Manifold) else manifold(b_[0], b_[1], None, w_)) + add)
            named = [named[0]] + sorted(named[1:], key=lambda e_: PARTS.index(e_[0]))
        if eps:
            for i_, (w_, b_) in enumerate(named):
                try:
                    lean = (b_ if isinstance(b_, MF.Manifold) else manifold(b_[0], b_[1], None, w_)).simplify(eps)
                except Invalid:
                    continue
                if lean.status() == MF.Error.NoError and not lean.is_empty():
                    named[i_] = (w_, lean)
        return named

    design = dst + ".design.3mf"
    design_tris, design_parts_n, level = 0, {}, 0
    if not params.get("no_design"):                      # the light copy of a tile for the picture of a composition needs neither
        for level in range(3):
            named = design_parts(level)
            if sum(len(b_[1]) if isinstance(b_, tuple) else b_.num_tri() for _, b_ in named) <= DESIGN_MOST:
                break
        tools = share_tools([w_ for w_, _ in named], int(detail.get("tools") or 0))
        design_tris, design_parts_n = write_3mf(design, named, name or "map", credit, tools if detail.get("tools") else None)

    # ---- the picture from above: the colours with the relief
    Zc = np.where(cB, ndimage.zoom(Ztop_house, m / (m + 1), order=1), np.where(cT, ndimage.zoom(Ztop_tree, m / (m + 1), order=1), ndimage.zoom(ZG, m / (m + 1), order=1) - dep))
    if cDk.any():
        Zc = np.where(cDk, ndimage.zoom(Ztop_deck, m / (m + 1), order=1), Zc)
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
    rgb_of = lambda what: tuple(int(COLOURS[what][i:i + 2], 16) for i in (1, 3, 5))
    col = np.zeros((m, m, 3))
    col[:] = rgb_of("ground")
    col[cF] = rgb_of("field")
    col[cP] = rgb_of("paved")
    col[cR] = rgb_of("roads")
    col[cPt] = rgb_of("paths")
    col[cRl] = rgb_of("rail")
    col[cW] = rgb_of("water")
    for k_, w_ in enumerate(DECK_PARTS):
        col[cDk & (kD == k_)] = rgb_of(w_)
    for k_ in range(4):
        col[cB & (kC == k_)] = rgb_of(PARTS[ROOF0 + k_])
    col[cT] = rgb_of("trees")
    col[mono_cells] = rgb_of("monuments")
    for part in set(mono_roof.values()):                  # from above a monument is its roof
        col[mono_cells & cM] = rgb_of(PARTS[part])
    pic = np.clip(col * sh[:, :, None], 0, 255).astype("uint8")
    if tile:
        pic = pic[hc:m - hc, hc:m - hc]
    if not params.get("no_design"):
        Image.fromarray(pic).resize((1200, 1200) if not tile else (600, 600), Image.LANCZOS).save(dst + ".top.png")
    t = lap("write", t)
    stage(dst, "done")

    full = 2 * m * m + 4 * (int(cB.sum()) + int(cT.sum()))             # what the same grid costs cell by cell (walls aside)
    # what the print's time is made of besides its grams (the farm's estimate before the slice, PreSliceQuote): in every
    # layer the separate pieces the nozzle must travel between (houses, trees: a retraction and a move each) and the
    # length of the outlines it draws. Counted on the cells at every other layer of 0.2 mm, monuments aside
    ca = lambda Z: (Z[:-1, :-1] + Z[:-1, 1:] + Z[1:, :-1] + Z[1:, 1:]) / 4
    top_c = np.where(cB, ca(Ztop_house), np.where(cT, ca(Ztop_tree), ca(Zs)))
    if tile:
        top_c = top_c[hc:m - hc, hc:m - hc]
    islands, wall_mm, levels = 0, 0.0, 0
    for zl in np.arange(BASE + 0.1, float(top_c.max()), 0.4):
        on = top_c >= zl
        islands += 2 * int(ndimage.label(on)[1])
        wall_mm += 2 * CELL * float((on[:, 1:] != on[:, :-1]).sum() + (on[1:, :] != on[:-1, :]).sum())
        levels += 2
    print_stats = {"islands": int(islands), "wall_m": round(wall_mm / 1000, 1), "layers": int(levels), "side_mm": round(top_c.shape[0] * CELL, 1)}
    warnings = []
    if not closed["closed"] or shells != 1:
        warnings.append("open_mesh")
    if count["flat"] + count["saddle"] + count["hipped"] == 0:
        warnings.append("no_buildings")
    if nodata > 0.02:
        warnings.append("partly_outside")                 # the window reaches over the edge of the survey (the state border)
    shown = free & ~cM
    ground_share = {what: round(float((cells & shown).sum()) / max(1, int(shown.sum())), 3) for what, cells in (("field", cF), ("paved", cP))}
    ground_share["ground"] = round(1 - sum(ground_share.values()), 3)
    roof_count = {PARTS[ROOF0 + k_]: int((roof_k[np.unique(lab[B])] == k_).sum()) for k_ in range(4)} if B.any() else {}
    step = 10 ** max(0, int(math.floor(math.log10(1000 / scale))) - 1)
    notes = {
        "type": "place", "method": "measured", "scale": "1 : %s" % format(int(round(1000 / scale / step) * step), ",").replace(",", " "),
        "buildings": count["flat"] + count["saddle"] + count["hipped"] + count.get("as_measured", 0) + count.get("under_trees", 0), "roofs": count, "trees": ntrees, "lines": info,
        "relief_m": round(float(ground.max() - ground.min()), 1), "exaggeration": EX, "cell_mm": round(CELL, 3), "grid": m, "raster_m": M,
        "monuments": placed, "groups": groups, "parts": [g["part"] for g in groups], "colors": {k_: v.lower() for k_, v in COLOURS.items()},
        "light": {"cell_by_cell": int(full), "saved": saved}, "design": {"triangles": int(design_tris), "bytes": os.path.getsize(design) if design_tris else 0, "parts": design_parts_n, "level": level},
        "mesh": dict(closed, shells=shells), "name": name if title is not None else "", "attribution": credit, "provider": str(params.get("provider") or "cuzk"),
        "ground_share": ground_share, "roof_colours": roof_count, "no_data": round(nodata, 3), "printable": dict(fit, min_wall_mm=MIN_W), "print": print_stats,
        "regions": [], "color_changes": [], "warnings": warnings, "clock": clock, "seconds": round(time.time() - t0, 2),
    }
    # the towers built as measured: their top over the ground (m), the house's body they stand over, where (mm on the plate)
    notes["towers_passed_over"] = crowns
    notes["towers"] = [{"top_m": tw_["top_m"], "body_m": tw_["body_m"], "area_m2": tw_["area_m2"], "at_mm": [round(tw_["px"][1] * SIDE / NN - x0, 1), round(SIDE - tw_["px"][0] * SIDE / NN - y0, 1)]}
                       | ({"tip": tw_["tip"]} if "tip" in tw_ else {}) for tw_ in towers if B[tw_["px"][0], tw_["px"][1]]]   # a monument laid on the house took its place
    if fine or land_step > 0:
        # what the detail made: the least widths in mm on the model by the kind of line, the land's steps, and which parts
        # share a filament on a printer with eight tools
        notes["detail"] = {"lines": fine, "widths_mm": widths, "least_mm": {"line": round(LINE, 2), "path": round(THIN, 2)}, "land": land_said,
                           "tools": share_tools([w_ for w_ in PARTS if w_ in design_parts_n], int(detail.get("tools") or 8)) if design_parts_n else []}
    if gen:
        notes["generalise"] = gen_said
    if spans_said:
        # the decks: where (mm on the plate), what they carry, whether the passage under them is open, its height and
        # length, the fins to snap off after the print and the piers that stay
        for s_ in spans_said:
            s_["at_mm"] = [round(s_["at_mm"][0] - x0, 1), round(s_["at_mm"][1] - y0, 1)]
        notes["spans"] = {"slab_mm": DECK_SLAB, "least_clear_mm": clear_least, "free_mm": SPAN_FREE, "fin_mm": [FIN_WIDE, FIN_GAP], "pier_mm": PIER_WIDE, "decks": spans_said}
    if tile:
        notes["tile"] = {"label": str(tile.get("label") or ""), "cells": int(tile["cells"]), "halo_px": halo, "zero_m": round(g0, 3), "buildings": own_houses, "trees": own_trees, "side_mm": round((m - 2 * hc) * CELL, 3)}
    return {"ok": True, "bbox": {"x": round(x1 - x0, 2), "y": round(y1 - y0, 2), "z": round(z1 - z0, 2)}, "volume_mm3": round(solid.volume(), 1),
            "area_mm2": round(solid.surface_area(), 1), "triangles": int(len(F)), "notes": notes}


def build_printable(params, dst):
    """
    The build, and when a monument makes the solid unprintable even after it was mended, the same place once more
    without monuments (the measured roof stands there instead): the map is made, notes.monuments_dropped says why.
    """
    try:
        return build(params, dst)
    except Invalid as e:
        if e.code != "not_printable" or not params.get("monuments"):
            raise
        res = build(dict(params, monuments=[]), dst)
        res["notes"]["monuments_dropped"] = str(e)[:200]
        return res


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
        # a generated model often has its tower too short against its nave. The body keeps the factor above; what stands
        # over the model's roofs (above the 90th percentile of its heights) is stretched so that the top reaches the
        # known height of the building, or else the highest point measured on the footprint (a spire is thinner than
        # the survey's points, 0.5 m apart: Plzeň's cathedral is measured 72.6 m high and is 102.3 m)
        knee, peak = float(np.percentile(Hh[inm], 90)), float(V0[:, 2].max())
        real_top = float(np.max(above[mk])) if mk.any() else 0.0
        said.update(measured_top_m=round(real_top, 1))
        if mo.get("top_m"):                                # the height is known (the map's tag, the library's record): believed first
            real_top = float(mo["top_m"])
        if peak > knee * 1.05 and real_top > zf * peak * 1.03 and real_top < zf * peak * 1.6:
            stretch = (real_top - zf * knee) / (zf * (peak - knee))
            V0 = V0.copy()
            hi_ = V0[:, 2] > knee
            V0[hi_, 2] = knee + (V0[hi_, 2] - knee) * stretch
            said.update(stretched=round(stretch, 2))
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
    # the model is laid as a relief: what a printer makes of it at this scale without supports (monument_relief). A spire's
    # tip, a cross, a column's shaft are thickened, nothing hangs in the air, and it stands in the ground all round its base
    low = float(ground[ndimage.binary_dilation(mk, iterations=max(1, int(round(3 / M))))].min()) if mo.get("kind") == "building" and len(ids) else float(ground[max(int(pr) - int(h / M) - 2, 0):int(pr) + int(h / M) + 3, max(int(pc) - int(h / M) - 2, 0):int(pc) + int(h / M) + 3].min())
    mf, mended = monument_relief(MF, Vm, F0, mm(low) - 0.3)
    if mf is None:
        return None, dict(said, skipped="model_empty")
    said.update(mended=mended)
    mf = mf.as_original()
    said.update(top_m=round(float(V0[:, 2].max() * zf), 1), triangles=int(mf.num_tri()),
                size_mm=[round(float(np.ptp(Vm[:, 0])), 1), round(float(np.ptp(Vm[:, 1])), 1), round(float(np.ptp(Vm[:, 2])), 1)])
    return mf, said


def disc(d):
    """A round structuring element `d` cells across."""
    r = (d - 1) / 2.0
    yy, xx = np.mgrid[:d, :d]
    return (yy - r) ** 2 + (xx - r) ** 2 <= (d / 2.0) ** 2


def stand_thin(H, wide):
    """
    What stands free and is narrower than a printer draws (`wide` cells, MIN_W), in a height field H (mm over its floor,
    changed in place): level by level, the pieces at that height that are thinner than `wide` all through (a spire's tip, a
    column's shaft, a cross, the top of a pinnacle; a thin rib on a thick wall is part of the wall and stays). A tall one
    (1.5 mm and more) is thickened to `wide` at every level, as high as it was; a small one (a finial) is cut flat where it
    gets thinner. Returns {"thickened": n, "cut": n}. Used for a monument's relief and for a measured tower.
    """
    from scipy import ndimage
    done = {"thickened": 0, "cut": 0}
    low = H.copy()  # the height from which a point is such a piece
    top = float(H.max())
    levels = np.arange(top - SLAB / 2, 0.3, -SLAB)
    for z in levels:
        at = H >= z
        lab_, n_ = ndimage.label(at)
        if not n_:
            continue
        r_in = ndimage.maximum(ndimage.distance_transform_edt(at), lab_, np.arange(1, n_ + 1))
        thin = np.concatenate(([False], 2 * r_in - 1 < wide))[lab_]
        low[thin] = z - SLAB / 2
    lab_, n_ = ndimage.label(H - low > 0)
    tall = ndimage.maximum(H - low, lab_, np.arange(1, n_ + 1)) if n_ else []
    for i, sl in enumerate(ndimage.find_objects(lab_)):
        sl = tuple(slice(max(a_.start - wide, 0), a_.stop + wide) for a_ in sl)
        part = lab_[sl] == i + 1
        if tall[i] < 1.5:
            # a small one (a finial, the tip of a pinnacle): cut flat where it gets thinner; a roof's ridge loses a hair
            H[sl][part] = low[sl][part]
            done["cut"] += 1
            continue
        # a tall one: MIN_W wide at every level, as high as it was
        done["thickened"] += 1
        Hs = np.where(part, H[sl], 0.0)
        for z in levels:
            at = Hs >= z
            if not at.any():
                continue
            if z < float(low[sl][part].min()):
                break
            d = int(math.ceil((wide - (2 * float(ndimage.distance_transform_edt(at).max()) - 1)) / 2))
            if d > 0:
                fat = ndimage.binary_dilation(at, disc(2 * d + 1))
                H[sl][fat] = np.maximum(H[sl][fat], min(z + SLAB / 2, float(Hs.max())))
    return done


def monument_relief(MF, V, F, floor):
    """
    A monument's model (corners in plate millimetres, any triangles) as a relief the printer can make without supports:
    the highest point of the model over every cell of a fine grid (0.1 mm, coarser for a model over 40 mm), a closed
    body from `floor` (under the lowest ground of its footprint, so it is one body with the ground on a slope too) up
    to that surface. (Manifold or None, what was done.)
      hanging  a relief has nothing in the air: what stood out (a gargoyle, an arch, a statue's arm) is filled under
      thin     what is narrower than MIN_W and stands high over its surroundings (a spire's tip, a cross, a pinnacle)
               is thickened to MIN_W at its full height; a slicer leaves layers of a thinner tip empty and refuses the
               whole print ("empty layer between 50.2 and 53", Plzeň's cathedral at 1 : 2 400). Roof ridges stay.
    """
    from scipy import ndimage
    tri = V[F]
    lo, hi = V.min(0), V.max(0)
    cell = max(0.1, float(max(hi[0] - lo[0], hi[1] - lo[1])) / 400.0)
    # points all over the surface, closer than half a cell
    nrm = np.linalg.norm(np.cross(tri[:, 1] - tri[:, 0], tri[:, 2] - tri[:, 0]), axis=1) / 2
    cnt = np.minimum(np.ceil(nrm / (cell / 2) ** 2).astype(np.int64) + 1, 200000)
    idx = np.repeat(np.arange(len(tri)), cnt)
    rng = np.random.default_rng(7)
    u, v = rng.random(len(idx)), rng.random(len(idx))
    flip = u + v > 1
    u[flip], v[flip] = 1 - u[flip], 1 - v[flip]
    pts = np.vstack((tri[idx, 0] + u[:, None] * (tri[idx, 1] - tri[idx, 0]) + v[:, None] * (tri[idx, 2] - tri[idx, 0]), V))
    pad = int(math.ceil(MIN_W / cell)) + 2
    nx, ny = int(math.ceil((hi[0] - lo[0]) / cell)) + 2 * pad, int(math.ceil((hi[1] - lo[1]) / cell)) + 2 * pad
    ox, oy = lo[0] - pad * cell, lo[1] - pad * cell
    H = np.zeros((ny, nx))
    np.maximum.at(H, (np.clip(((pts[:, 1] - oy) / cell).astype(int), 0, ny - 1), np.clip(((pts[:, 0] - ox) / cell).astype(int), 0, nx - 1)), pts[:, 2] - floor)
    H = ndimage.grey_closing(H, size=(3, 3))               # a cell no point fell into
    inside = ndimage.binary_fill_holes(H > 0)
    H = np.where(inside & (H <= 0), ndimage.maximum_filter(H, size=5), H)
    # the highest of the points in a cell wavers by a few hundredths of a millimetre on a slope: a smooth surface is
    # smoothed, an edge or a wall (where smoothing would move it by more) is left as it is
    soft = ndimage.gaussian_filter(H, 1.0)
    H = np.where(inside & (np.abs(soft - H) < 0.08), soft, H)
    wide = max(3, int(round(MIN_W / cell)))
    done = dict(stand_thin(H, wide), cell_mm=round(cell, 3))
    cells = no_pinch(ndimage.binary_opening(H > 0, np.ones((2, 2), bool)))
    if not cells.any():
        return None, done
    Hp = np.pad(np.where(cells, H, 0.0), 1)
    Z = np.maximum(np.maximum(Hp[:-1, :-1], Hp[:-1, 1:]), np.maximum(Hp[1:, :-1], Hp[1:, 1:])) + floor      # corners: the highest cell around
    W = nx + 1
    r, c = np.nonzero(cells)
    v00, v01, v10, v11 = r * W + c, r * W + c + 1, (r + 1) * W + c, (r + 1) * W + c + 1
    off = (ny + 1) * W
    Fs = [np.column_stack((v00, v01, v10)), np.column_stack((v01, v11, v10))]
    Fs += [f_[:, ::-1] + off for f_ in Fs[:2]]
    cp = np.pad(cells, 1)
    for d_r, d_c, a, b in ((-1, 0, v01, v00), (1, 0, v10, v11), (0, -1, v00, v10), (0, 1, v11, v01)):
        e = ~cp[r + 1 + d_r, c + 1 + d_c]
        a_, b_ = a[e], b[e]
        Fs += [np.column_stack((a_, b_, off + a_)), np.column_stack((b_, off + b_, off + a_))]
    gx, gy = np.meshgrid(ox + np.arange(W) * cell, oy + np.arange(ny + 1) * cell)
    Vr = np.vstack((np.column_stack((gx.ravel(), gy.ravel(), Z.ravel())), np.column_stack((gx.ravel(), gy.ravel(), np.full(off, floor)))))
    Vr, Fr = compact(Vr, np.vstack(Fs))
    mf = MF.Manifold(MF.Mesh(vert_properties=np.ascontiguousarray(Vr, np.float32), tri_verts=np.ascontiguousarray(Fr, np.uint32)))
    if mf.status() != MF.Error.NoError or mf.is_empty():
        return None, done
    if mf.volume() < 0:
        mf = MF.Manifold(MF.Mesh(vert_properties=np.ascontiguousarray(Vr, np.float32), tri_verts=np.ascontiguousarray(Fr[:, ::-1], np.uint32)))
    lean = mf.simplify(MONUMENT_TOL)
    return (lean if lean.status() == MF.Error.NoError and not lean.is_empty() else mf), done


def printable(MF, solid, z_from, boxes=()):
    """
    What a slicer would refuse or warn about in the finished solid above `z_from` (below it the ground fills every layer):
    {"empty": [[from, to], ...], "floating": n}. `empty` are heights where nothing as wide as a nozzle is left although
    something printable stands higher (the print would be refused); `floating` counts parts that begin in the air, looked
    for only inside `boxes` (x0, y0, x1, y1: where the monuments stand; houses and trees only narrow upwards).
    """
    x0, y0, z0, x1, y1, z1 = solid.bounding_box()
    if z1 - z_from < 0.05:
        return {"empty": [], "floating": 0}
    up = solid ^ MF.Manifold.cube([x1 - x0 + 2, y1 - y0 + 2, z1 - z_from + 1]).translate([x0 - 1, y0 - 1, z_from])
    step = SLAB / 2
    # two widths: the slicer surely prints the wider one and surely drops what is under the narrower one; a part that only
    # narrows upwards is trimmed without harm, a refusal comes when a layer is lost and something wider stands above it
    zs, wide, thin = [], [], []
    z = z_from + step / 2
    while z < z1:
        cs = up.slice(z)
        zs.append(z)
        # a layer of tens of mm² is houses and trees at least two cells wide: only a small one is measured
        big = not cs.is_empty() and cs.area() > 20.0
        wide.append(big or (not cs.is_empty() and not cs.offset(-PRINT_OPEN / 2, MF.JoinType.Miter).is_empty()))
        thin.append(wide[-1] or (not cs.is_empty() and not cs.offset(-PRINT_THIN / 2, MF.JoinType.Miter).is_empty()))
        z += step
    lost = [False] * len(zs)
    for have in (wide, thin):
        tops = [i for i, f in enumerate(have) if f]
        for i in range(tops[-1] if tops else 0):
            lost[i] = lost[i] or not have[i]
    empty = []
    i = 0
    while i < len(zs):
        if lost[i]:
            j = i
            while j < len(zs) and lost[j]:
                j += 1
            empty.append([round(zs[i] - step / 2, 2), round(zs[j - 1] + step / 2, 2)])
            i = j
        i += 1
    floating = 0
    for bx0, by0, bx1, by1 in boxes:
        part = up ^ MF.Manifold.cube([bx1 - bx0 + 1, by1 - by0 + 1, z1 - z_from + 2]).translate([bx0 - 0.5, by0 - 0.5, z_from - 1])
        prev = None
        for z in zs:
            cs = part.slice(z)
            if prev is not None and not cs.is_empty():
                op = cs.offset(-PRINT_OPEN / 2, MF.JoinType.Miter).offset(PRINT_OPEN / 2, MF.JoinType.Miter)
                if not op.is_empty() and not (op - prev.offset(0.3, MF.JoinType.Miter)).is_empty():
                    floating += sum(1 for c in op.decompose() if c.area() > 0.3 and (c ^ prev).area() <= 1e-4)
            prev = cs
    return {"empty": empty, "floating": floating}


def check(path, z_from=None):
    """
    The same look at any closed STL (a finished map, a tile): {ok, empty, floating, top}. `z_from` = the height the look
    starts at (default: 0.3 mm over the bottom).
    """
    import manifold3d as MF
    tri = read_stl(path)
    V, inv = np.unique(tri.reshape(-1, 3).astype(np.float32), axis=0, return_inverse=True)
    solid = MF.Manifold(MF.Mesh(vert_properties=V, tri_verts=np.ascontiguousarray(inv.reshape(-1, 3), np.uint32)))
    if solid.status() != MF.Error.NoError or solid.is_empty():
        raise Invalid("not_closed", str(solid.status()))
    box = solid.bounding_box()
    x0, y0, x1, y1 = box[0], box[1], box[3], box[4]
    fit = printable(MF, solid, box[2] + 0.3 if z_from is None else float(z_from), [(x0, y0, x1, y1)])
    return dict(fit, ok=not fit["empty"], top=round(float(box[5]), 2))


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
        a, bad = heights(one["dmr"], int(one["raster_px"]), "dmr5g", spec.get("height_range"))
        if bad.all():
            continue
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


def write_3mf(path, named, title, credit=ATTRIBUTION, tools=None):
    """
    One object made of the parts (each keeps its place on the ground). The colours the way Bambu Studio and Orca keep
    them: a filament per part in Metadata/model_settings.config, the filaments' colours in project_settings.config.
    `named`: [(part, Manifold | (V, F))]. Returns the number of triangles written. `tools` (share_tools): parts that share
    a filament, for a printer with fewer tools than the design has colours; without it every part has its own.
    """
    tool_of = {nm: i for i, (nm, _) in enumerate(named, start=1)}
    colours = [COLOURS[nm] for nm, _ in named]
    if tools:
        tool_of = {nm: i for i, group in enumerate(tools, start=1) for nm in group}
        colours = [COLOURS[group[0]] for group in tools]
    NL = "\n"
    total, counts = 0, {}
    doc = ['<?xml version="1.0" encoding="UTF-8"?>' + NL + '<model unit="millimeter" xml:lang="en-US" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02" xmlns:BambuStudio="http://schemas.bambulab.com/package/2021">' + NL
           + '<metadata name="Application">BambuStudio-01.09.00.00</metadata>' + NL + '<metadata name="BambuStudio:3mfVersion">1</metadata>' + NL
           + '<metadata name="Copyright">Data ' + credit.replace("&", "&amp;").replace("<", "&lt;") + '</metadata>' + NL + '<resources>' + NL]
    for i, (nm, t) in enumerate(named, start=1):
        if isinstance(t, tuple):
            V, F = t
        else:
            me = t.to_mesh()
            V, F = np.asarray(me.vert_properties)[:, :3], np.asarray(me.tri_verts)
        total += len(F)
        counts[nm] = int(len(F))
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
                    + "".join('<part id="%d" subtype="normal_part"><metadata key="name" value="%s"/><metadata key="extruder" value="%d"/></part>' % (i, nm, tool_of[nm]) + NL for i, (nm, _) in enumerate(named, start=1)) + '</object>' + NL + '</config>' + NL)
        z_.writestr("Metadata/project_settings.config", json.dumps({"filament_colour": colours}))
    return total, counts


def main(argv):
    if len(argv) < 3 or argv[1] not in ("build", "zero", "compose", "check") or (argv[1] in ("build", "compose") and len(argv) < 4):
        out({"ok": False, "code": "usage", "error": "map_measured.py build <params.json> <out.stl> | zero <spec.json> | compose <spec.json> <out.stl> | check <map.stl> [z_from]"})
    try:
        if argv[1] == "check":
            out(check(argv[2], argv[3] if len(argv) > 3 else None))
        with open(argv[2], encoding="utf-8") as fh:
            params = json.load(fh)
        out(zero(params) if argv[1] == "zero" else compose(params, argv[3]) if argv[1] == "compose" else build_printable(params, argv[3]))
    except Invalid as e:
        out({"ok": False, "code": e.code, "error": str(e)})
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        out({"ok": False, "code": "failed", "error": str(e)[:300]})


if __name__ == "__main__":
    main(sys.argv)
