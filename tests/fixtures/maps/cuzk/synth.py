"""A made-up piece of the survey for tests of a map made of tiles (tests/Feature/MapVillageTest.php).

The heights are a function of the place itself (metres east and north of one fixed point), so any two windows asked
for agree where they overlap, as the real survey's do. A few houses with gabled roofs (two of them across the line
where the two tiles of the test meet, one longer than a tile's rim), a few trees (one on the line), one road.

    synth.py dmp|dmr x0,y0,x1,y1 w,h out.tif     heights as a float32 TIFF (Web Mercator window, pixels)
    synth.py orto    x0,y0,x1,y1 w,h out.jpg     the "aerial photograph"
    synth.py layer   ruian|road_80|… out.json    outlines as GeoJSON (longitude, latitude); other layers are empty
"""
import json
import math
import sys

import numpy as np
from PIL import Image

LAT, LON = 49.678195, 13.390385
R = 6378137.0
K = 1 / math.cos(math.radians(LAT))
X0 = R * math.radians(LON)
Y0 = R * math.log(math.tan(math.pi / 4 + math.radians(LAT) / 2))

# x0, y0, x1, y1 (metres east / north of the point), eave and rise of the roof in metres
HOUSES = [
    (-52, 20, -40, 30, 4.5, 2.5),
    (-7, 12, 9, 22, 5.0, 3.0),          # across the line between the tiles
    (-32, -48, 27, -34, 6.0, 2.0),      # a barn across the line, longer than a tile's rim (20 m)
    (30, 25, 42, 37, 4.0, 3.0),
    (40, -20, 50, -8, 4.0, 2.0),
    (-60, -25, -48, -13, 4.5, 2.5),
    (55, 45, 66, 55, 4.0, 2.5),
    (-66, 48, -55, 60, 4.0, 2.5),
]
# x, y, radius, height
TREES = [(-20, 45, 4.0, 9.0), (15, 50, 3.5, 8.0), (0.5, -10, 4.0, 10.0), (-45, -55, 5.0, 11.0), (60, -50, 4.5, 9.0), (25, 5, 3.0, 7.0)]
ROAD = [(-200, -3), (-40, 2), (40, -2), (200, 3)]


def ground(x, y):
    return 320 + 0.03 * x + 0.015 * y + 1.2 * np.sin(x / 37.0) * np.cos(y / 51.0)


def surface(x, y):
    s = ground(x, y)
    for x0, y0, x1, y1, eave, rise in HOUSES:
        inside = (x >= x0) & (x <= x1) & (y >= y0) & (y <= y1)
        base = float(ground(np.float64((x0 + x1) / 2), np.float64((y0 + y1) / 2)))
        if x1 - x0 >= y1 - y0:              # the ridge along the longer side
            across, half = np.abs(y - (y0 + y1) / 2), (y1 - y0) / 2
        else:
            across, half = np.abs(x - (x0 + x1) / 2), (x1 - x0) / 2
        roof = base + eave + rise * np.clip(1 - across / half, 0, 1)
        s = np.where(inside, np.maximum(s, roof), s)
    for tx, ty, r, h in TREES:
        d = np.hypot(x - tx, y - ty) / r
        s = np.maximum(s, ground(x, y) + h * np.clip(1 - d * d, 0, 1) * (d < 1))
    return s


def window(box, w, h):
    x0, y0, x1, y1 = box
    xs = x0 + (np.arange(w) + 0.5) * (x1 - x0) / w
    ys = y1 - (np.arange(h) + 0.5) * (y1 - y0) / h
    gx, gy = np.meshgrid((xs - X0) / K, (ys - Y0) / K)
    return gx, gy


def lonlat(x, y):
    mx, my = X0 + x * K, Y0 + y * K
    return [round(math.degrees(mx / R), 7), round(math.degrees(2 * math.atan(math.exp(my / R)) - math.pi / 2), 7)]


def main():
    what = sys.argv[1]
    if what == "layer":
        name, out = sys.argv[2], sys.argv[3]
        feats = []
        if name == "ruian":
            for i, (x0, y0, x1, y1, _, _) in enumerate(HOUSES):
                ring = [lonlat(x0, y0), lonlat(x1, y0), lonlat(x1, y1), lonlat(x0, y1), lonlat(x0, y0)]
                feats.append({"type": "Feature", "properties": {"objectid": i + 1}, "geometry": {"type": "Polygon", "coordinates": [ring]}})
        elif name == "road_80":
            feats.append({"type": "Feature", "properties": {"objectid": 1}, "geometry": {"type": "LineString", "coordinates": [lonlat(x, y) for x, y in ROAD]}})
        with open(out, "w", encoding="utf-8") as fh:
            json.dump({"type": "FeatureCollection", "features": feats}, fh)
        return
    box = [float(v) for v in sys.argv[2].split(",")]
    w, h = (int(v) for v in sys.argv[3].split(","))
    out = sys.argv[4]
    x, y = window(box, w, h)
    if what == "orto":
        rgb = np.zeros((h, w, 3), np.uint8)
        rgb[:] = (104, 138, 88)
        for x0, y0, x1, y1, _, _ in HOUSES:
            rgb[(x >= x0) & (x <= x1) & (y >= y0) & (y <= y1)] = (176, 96, 80)
        Image.fromarray(rgb).save(out, format="JPEG", quality=85)
        return
    a = surface(x, y) if what == "dmp" else ground(x, y)
    Image.fromarray(a.astype(np.float32)).save(out, format="TIFF")


if __name__ == "__main__":
    main()
