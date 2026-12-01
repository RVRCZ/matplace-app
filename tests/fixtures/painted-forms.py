"""
Makes painted-forms.3mf: the ways a 3MF can write its colours in one file (ThreeMfColorsTest, docs/AL.md §14.10). Four
objects: painted triangles with split strings and a part's transform; materials per triangle (pid, p1); Prusa's
segmentation on top of volumes; a mesh beside a comment, which the fast reader leaves to the XML parser. Numbers with exponents, many digits and signs; a triangle of a corner that is not there.
painted-golden.json holds what colors_tool.py answered before it read the plain form with numpy (commit 4d7d9ee4).
"""
import os
import random
import zipfile

random.seed(7)
NS = ('xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02" xmlns:m="http://schemas.microsoft.com/3dmanufacturing/material/2015/02" '
      'xmlns:p="http://schemas.microsoft.com/3dmanufacturing/production/2015/06" xmlns:slic3rpe="http://schemas.slic3r.org/3mf/2017/06"')
TEXT = ["%.9g", "%.4f", "%.17g", "%+.6e", "%.0f"]


def grid(n=6, size=9.0):
    """A closed box of n x n cells a side, as vertices and triangles."""
    index, V, T = {}, [], []

    def at(p):
        if p not in index:
            index[p] = len(V)
            V.append(tuple(c * size / n + random.uniform(-0.02, 0.02) for c in p))
        return index[p]

    for axis in range(3):
        for side in (0, n):
            for i in range(n):
                for j in range(n):
                    q = []
                    for a, b in ((i, j), (i + 1, j), (i + 1, j + 1), (i, j + 1)):
                        p = [0, 0, 0]
                        p[axis], p[(axis + 1) % 3], p[(axis + 2) % 3] = side, a, b
                        q.append(at(tuple(p)))
                    if side == 0:
                        q.reverse()
                    T += [(q[0], q[1], q[2]), (q[0], q[2], q[3])]
    return V, T


def vertices(V, order="xyz"):
    def one(v):
        d = dict(zip("xyz", v))
        return "<vertex " + " ".join('%s="%s"' % (k, random.choice(TEXT[:4]) % d[k]) for k in order) + "/>"
    return "<vertices>\n" + "\n ".join(one(v) for v in V) + "\n</vertices>"


def triangles(T, attr):
    return "<triangles>" + "\n".join('<triangle v1="%d" v2="%d" v3="%d"%s/>' % (*t, attr(i)) for i, t in enumerate(T)) + "</triangles>"


V, T = grid()
paint = lambda i: ' paint_color="%s"' % ("8" if i % 12 == 3 else "0C" if i < 40 else "88C2" if i % 50 == 1 else "1C0C8880C0C88C2") if i % 3 == 0 or i < 40 else ""
obj1 = '<object id="1" type="model"><mesh>' + vertices(V) + triangles(T + [(0, 1, 99999)], paint) + "</mesh></object>"
V, T = grid(4)
obj2 = ('<basematerials id="20"><base name="red" displaycolor="#C01818FF"/><base name="blue" displaycolor="#1830C0"/><base name="odd" displaycolor="none"/></basematerials>'
        '<object id="2" type="model" pid="20" pindex="1"><mesh>' + vertices(V) + triangles(T, lambda i: ' pid="20" p1="0"' if i % 5 == 0 else ' p1="2"' if i % 7 == 0 else ' pid="20" p1="9"' if i == 3 else "") + "</mesh></object>")
V, T = grid(5)
obj3 = '<object id="3" type="model"><mesh>' + vertices(V) + triangles(T, lambda i: ' slic3rpe:mmu_segmentation="4"' if i % 11 == 0 else ' paint_supports="4"' if i % 13 == 0 else "") + "</mesh></object>"
V, T = grid(3)
obj4 = '<object id="4" type="model"><!-- another program --><mesh>' + vertices(V) + triangles(T, lambda i: ' paint_color="8"' if i % 2 else "") + "</mesh></object>"

with zipfile.ZipFile(os.path.join(os.path.dirname(os.path.abspath(__file__)), "painted-forms.3mf"), "w", zipfile.ZIP_DEFLATED) as z:
    def put(name, text):
        z.writestr(zipfile.ZipInfo(name, (2026, 12, 1, 0, 0, 0)), text, zipfile.ZIP_DEFLATED)
    put("3D/Objects/a.model", '<model unit="millimeter" %s><resources>%s</resources></model>' % (NS, obj1))
    put("3D/Objects/b.model", '<model unit="millimeter" %s><resources>%s%s</resources></model>' % (NS, obj2, obj3))
    put("3D/Objects/c.model", '<model unit="millimeter" %s><resources>%s</resources></model>' % (NS, obj4))
    put("3D/3dmodel.model", ('<?xml version="1.0" encoding="UTF-8"?><model unit="millimeter" %s><resources>'
        '<object id="11"><components><component p:path="/3D/Objects/a.model" objectid="1" transform="0 1 0 -1 0 0 0 0 1 12.5 0.125 0"/></components></object>'
        '<object id="12"><components><component p:path="/3D/Objects/b.model" objectid="2"/><component p:path="/3D/Objects/b.model" objectid="3" transform="1 0 0 0 1 0 0 0 1 0 20 0"/></components></object>'
        '<object id="13"><components><component p:path="/3D/Objects/c.model" objectid="4"/></components></object>'
        '</resources><build><item objectid="11" transform="1 0 0 0 1 0 0 0 1 100 100 0"/><item objectid="12" transform="1 0 0 0 1 0 0 0 1 130 100 0"/><item objectid="13" transform="1.5 0 0 0 1.5 0 0 0 1.5 100 130 0"/></build></model>') % NS)
    put("Metadata/project_settings.config", '{"filament_colour": ["#FFFFFF", "#101010", "#E0D000", "#18A018", "#00ACC1"]}')
    put("Metadata/model_settings.config", '<config><object id="11"><metadata key="extruder" value="2"/></object><object id="13"><metadata key="extruder" value="4"/></object></config>')
    put("Metadata/Slic3r_PE_model.config", '<config><object id="3"><metadata type="object" key="extruder" value="3"/><volume firstid="0" lastid="59"><metadata type="volume" key="extruder" value="5"/></volume>'
        '<volume firstid="40" lastid="99"><metadata type="volume" key="extruder" value="1"/></volume></object></config>')
