#!/usr/bin/env python3
"""
Colour Splitter: a coloured 3MF → one part per colour (the `colors` command of edit_tool.py lands here).

  colors_tool.py analyse <in.3mf>                                  what colours the file holds (edit_tool.py analyse hands over)
  colors_tool.py repaint <in.3mf> <out.3mf> <json|@file>           the painted 3MF mapped onto the order's filaments for Orca (AL.md 14)
  colors_tool.py upload <in.3mf> <model.stl> [json]                 an upload's colours, its STL ordered by colour + groups (AL.md 14)
  colors_tool.py pack <out.3mf> <in.stl> <json|@file>               parts of one STL as a 3MF with a colour each (cards, tests);
                                                                    json: {"parts": [{"name", "tris": [from, to], "hex"}]}

Colours come from the 3MF core and material extensions (basematerials, m:colorgroup; on an object as pid/pindex, on a
triangle as pid/p1), from the slicers' extruder per object or volume (Bambu / Orca Metadata/model_settings.config,
Prusa Metadata/Slic3r_PE_model.config) and from painted triangles (Bambu / Orca paint_color, Prusa
slic3rpe:mmu_segmentation): a painted triangle the slicer subdivided takes the colour of most of its pieces. The
filaments' colours come from the project (filament_colour / extruder_colour) or from a fixed palette.

A colour that is a closed body of its own (an assembly) becomes a part as it is. A colour painted on a body becomes an
inlay: the painted faces pushed `depth` mm inward (1.2 by default) and closed with walls; the body loses that much (a
recess), so the parts print separately and fit together, or print in place as one multi-material job. The colour with
the largest area on a body is the body's own colour and stays its base. Parts are named color_1… by area; the answer
says which colour each one is.
"""
import json
import os
import re
import sys
import uuid
import zipfile
import xml.etree.ElementTree as ET

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

CORE = "{http://schemas.microsoft.com/3dmanufacturing/core/2015/02}"
MAT = "{http://schemas.microsoft.com/3dmanufacturing/material/2015/02}"
PROD = "{http://schemas.microsoft.com/3dmanufacturing/production/2015/06}"
SLIC3R = "{http://schemas.slic3r.org/3mf/2017/06}"
# filaments 1… when the project names no colours (Bambu's default spools first)
PALETTE = ["#00AE42", "#FFFFFF", "#000000", "#F75403", "#1E88E5", "#FDD835", "#8E24AA", "#00ACC1", "#6D4C41", "#EC407A", "#7CB342", "#3949AB", "#FFB300", "#00897B", "#5E35B1", "#546E7A"]
BASE_HEX = "#BDBDBD"
PROUD = 0.05          # mm an inlay stands above the surface, so the recess boolean never meets a coincident face
MAX_COLORS = 16
MAX_TRIANGLES = 2_000_000


class Invalid(Exception):
    def __init__(self, code, detail=""):
        super().__init__(code + (": " + detail if detail else ""))
        self.code = code
        self.detail = detail


def out(obj):
    print(json.dumps(obj))
    sys.exit(0)


def _hex(s):
    """'#RRGGBBAA' / '#RRGGBB' → '#RRGGBB'; None when it is not a colour."""
    if not s:
        return None
    m = re.match(r"^#?([0-9a-fA-F]{6})([0-9a-fA-F]{2})?$", s.strip())
    return ("#" + m.group(1).upper()) if m else None


def _transform(s):
    if not s:
        return None
    p = s.split()
    try:
        return [float(v) for v in p[:12]] if len(p) >= 12 else None
    except ValueError:
        return None


def _mul(a, b):
    """Two 3 × 4 transforms (first a, then b), as the PHP converter composes them."""
    if not a:
        return b
    if not b:
        return a
    r = [0.0] * 12
    for i in range(3):
        for j in range(3):
            r[i * 3 + j] = sum(a[i * 3 + k] * b[k * 3 + j] for k in range(3))
    for j in range(3):
        r[9 + j] = sum(a[9 + k] * b[k * 3 + j] for k in range(3)) + b[9 + j]
    return r


def _apply(tf, V):
    import numpy as np
    if tf is None:
        return V
    R = np.array([[tf[0], tf[1], tf[2]], [tf[3], tf[4], tf[5]], [tf[6], tf[7], tf[8]]], dtype=np.float64)
    return V @ R + np.array(tf[9:12], dtype=np.float64)


def _paint_state(s):
    """
    The majority state of a painted triangle (the slicers' TriangleSelector: hex nibbles, the first one last in the
    string, bits low first; 2 bits of split sides, a leaf has 2 bits of state, 3 = 3 + 4 more bits; a split node has
    2 bits of its special side and then its children). 0 = the body's own colour. Also says whether it was split.
    """
    bits = []
    for ch in reversed(s.strip()):
        try:
            n = int(ch, 16)
        except ValueError:
            return 0, False
        bits.extend(((n >> i) & 1) for i in range(4))
    pos = [0]

    def read(k):
        v = 0
        for i in range(k):
            if pos[0] < len(bits):
                v |= bits[pos[0]] << i
            pos[0] += 1
        return v

    counts = {}
    split = [False]

    def node(weight, depth):
        if depth > 12 or pos[0] >= len(bits):
            return
        sides = read(2)
        if sides == 0:
            st = read(2)
            if st == 3:
                st = 3 + read(4)
            counts[st] = counts.get(st, 0.0) + weight
            return
        split[0] = True
        read(2)
        kids = sides + 1
        for _ in range(kids):
            node(weight / kids, depth + 1)

    node(1.0, 0)
    if not counts:
        return 0, split[0]
    return max(counts.items(), key=lambda kv: kv[1])[0], split[0]


def _paint_tree(s):
    """A painted triangle's string as its tree: ('leaf', state) or ('split', sides, special, [children]); None when unreadable."""
    bits = []
    for ch in reversed(s.strip()):
        try:
            n = int(ch, 16)
        except ValueError:
            return None
        bits.extend(((n >> i) & 1) for i in range(4))
    pos = [0]

    def read(k):
        v = 0
        for i in range(k):
            if pos[0] < len(bits):
                v |= bits[pos[0]] << i
            pos[0] += 1
        return v

    def node(depth):
        if depth > 12:
            raise ValueError("deep")
        sides = read(2)
        if sides == 0:
            st = read(2)
            if st == 3:
                st = 3 + read(4)
            return ("leaf", st)
        special = read(2)
        return ("split", sides, special, [node(depth + 1) for _ in range(sides + 1)])

    try:
        return node(0)
    except ValueError:
        return None


def _paint_string(tree):
    """The tree back as the slicers write it (the inverse of _paint_tree)."""
    bits = []

    def write(k, v):
        bits.extend(((v >> i) & 1) for i in range(k))

    def node(t):
        if t[0] == "leaf":
            write(2, 0)
            if t[1] < 3:
                write(2, t[1])
            else:
                write(2, 3)
                write(4, t[1] - 3)
            return
        write(2, t[1])
        write(2, t[2])
        for c in t[3]:
            node(c)

    node(tree)
    while len(bits) % 4:
        bits.append(0)
    nibbles = [sum(bits[i + k] << k for k in range(4)) for i in range(0, len(bits), 4)]
    return "".join("%X" % n for n in reversed(nibbles))


def _remap_tree(t, f):
    if t[0] == "leaf":
        return ("leaf", f(t[1]))
    kids = [_remap_tree(c, f) for c in t[3]]
    if all(k[0] == "leaf" for k in kids) and len({k[1] for k in kids}) == 1:
        return ("leaf", kids[0][1])   # every piece the same colour now: one leaf, as the slicer would write it
    return ("split", t[1], t[2], kids)


DROP_KEYS = set((os.environ.get("REPAINT_DROP") or "flush_volumes_matrix,filament_self_index,filament_extruder_variant").split(","))


def repaint(src, dst, p):
    """
    The painted 3MF as the farm slices it (docs/AL.md 14): every filament the file names mapped to the order's filament
    (`map`: old extruder -> new, 1-based; a merged colour onto its body's), the object and part extruders too, the
    build placed by `scale` and `move` (mm) on our plate, and the project's own settings left out (its printer, its
    flush volumes, its layer heights and G-code): the farm's profiles decide. Orca then paints the layers itself.
    `copies`: offsets [dx, dy, dz] (mm, after `move`) of every piece on the plate; each build item is written once per
    offset, the same object placed again (Orca slices an object once and prints its instances).
    `part_settings`: {part name: {process key: value}} written to the parts of that name in the slicer's settings of
    the model (Orca keeps a part's own print settings there: ironing only on a map's roads); a part that already has
    the key keeps the new value.
    """
    mapping = {int(k): int(v) for k, v in (p.get("map") or {}).items()}
    scale = float(p.get("scale", 1.0) or 1.0)
    move = [float(v) for v in (p.get("move") or [0, 0, 0])]
    copies = [[float(v) for v in (list(c) + [0, 0, 0])[:3]] for c in (p.get("copies") or [[0, 0, 0]])]
    unknown = mapping.get(0)
    keep_project = bool(p.get("keep_project"))
    part_settings = {str(k): {str(a): str(b) for a, b in (v or {}).items()} for k, v in (p.get("part_settings") or {}).items()}
    key_ok = re.compile(r"^[a-z0-9_]+$")

    def f(st):
        if st == 0:
            return 0                      # the body's own colour: its object or part extruder says which
        return mapping.get(st, unknown or 1)

    zin = zipfile.ZipFile(src)
    changed = [0, 0]
    drop = re.compile(r"^metadata/(project_settings\.config|filament_settings_\d+\.config|slice_info\.config|layer_heights_profile\.txt|custom_gcode_per_layer\.xml|plate_\d+\.(gcode|json)|.*\.gcode.*)$", re.I)
    with zipfile.ZipFile(dst, "w", zipfile.ZIP_DEFLATED) as zout:
        for info in zin.infolist():
            name = info.filename
            if drop.match(name) and not (keep_project and name.lower() == "metadata/project_settings.config"):
                continue
            data = zin.read(name)
            low = name.lower()
            if low.endswith(".model"):
                text = data.decode("utf-8", "replace")

                painted = {}   # one string sits on thousands of triangles (the flexi horse: 677 strings on a million)

                def paint(m):
                    changed[1] += 1
                    new = painted.get(m.group(2))
                    if new is None:
                        t = _paint_tree(m.group(2))
                        t = None if t is None else _remap_tree(t, f)
                        new = painted[m.group(2)] = "" if t is None or (t[0] == "leaf" and t[1] == 0) else _paint_string(t)
                    if new == "":
                        return ""
                    changed[0] += 1
                    return m.group(1) + '="' + new + '"'

                text = re.sub(r'(paint_color|slic3rpe:mmu_segmentation)="([^"]*)"', paint, text)
                if low == "3d/3dmodel.model":
                    def item(m):
                        tag = m.group(0)
                        tf = _transform(re.search(r'transform="([^"]*)"', tag).group(1)) if 'transform="' in tag else [1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0, 0]
                        tf = [v * scale for v in tf]
                        for k in range(3):
                            tf[9 + k] += move[k]
                        bare = re.sub(r'\stransform="[^"]*"', "", tag)
                        tags = []
                        for i, c in enumerate(copies):
                            t = list(tf)
                            for k in range(3):
                                t[9 + k] += c[k]
                            one = bare if i == 0 else re.sub(r'(p:UUID=")[^"]*(")', lambda u: u.group(1) + str(uuid.uuid4()) + u.group(2), bare)
                            tags.append(one.replace("<item", '<item transform="%s"' % " ".join("%.9g" % v for v in t), 1))
                        return "\n  ".join(tags)
                    text = re.sub(r"<item\b[^>]*>", item, text)
                data = text.encode("utf-8")
            elif low == "metadata/project_settings.config":
                # Orca 2.4 does not open a Bambu project without its settings (it crashes): kept, but cut to our filaments
                # (every per-filament list takes the entry of the old filament mapped first onto each new one) and without
                # what the farm's profiles decide (the purge matrix, the printer, the process, the plate's G-code)
                try:
                    cfg = json.loads(data.decode("utf-8", "replace"))
                except ValueError:
                    cfg = {}
                n_old = len(cfg.get("filament_colour") or []) or max(mapping or {1: 1})
                n_new = max(mapping.values()) if mapping else 1
                pick = [next((e for e in sorted(mapping) if mapping[e] == k), k) for k in range(1, n_new + 1)]
                keep = {}
                for key, val in cfg.items():
                    if key in DROP_KEYS:
                        continue
                    if isinstance(val, list) and n_old > 1 and len(val) == n_old:
                        val = [val[min(len(val), e) - 1] for e in pick]
                    keep[key] = val
                data = json.dumps(keep).encode("utf-8")
            elif low == "metadata/model_settings.config":
                text = data.decode("utf-8", "replace")
                text = re.sub(r'(<metadata key="extruder" value=")(\d+)(")', lambda m: m.group(1) + str(mapping.get(int(m.group(2)), unknown or int(m.group(2)))) + m.group(3), text)
                # the plate's own record of what was sliced on it: Orca slices again on our plate
                text = re.sub(r"<plate>.*?</plate>", "", text, flags=re.S)
                if part_settings:
                    def part(m):
                        body = m.group(2)
                        nm = re.search(r'<metadata key="name" value="([^"]*)"', body)
                        for key, val in ((part_settings.get(nm.group(1)) if nm else None) or {}).items():
                            if not key_ok.match(key) or '"' in val or "<" in val or "&" in val:
                                continue
                            body = re.sub(r'<metadata key="%s" value="[^"]*"\s*/>' % key, "", body) + '<metadata key="%s" value="%s"/>' % (key, val)
                            changed.append(key)
                        return m.group(1) + body + m.group(3)
                    text = re.sub(r"(<part\b[^>]*>)(.*?)(</part>)", part, text, flags=re.S)
                data = text.encode("utf-8")
            zout.writestr(info, data)
    out({"ok": True, "out": dst, "painted": changed[0], "read": changed[1], "part_settings": len(changed) - 2})


class Model:
    def __init__(self):
        self.materials = {}     # (file, pid) -> [(name, hex)]
        self.objects = {}       # (file, id) -> {"mesh": (V, T, P), "components": [...], "pid", "pindex"}
        self.extruders = {}     # object id -> extruder from the slicer's settings
        self.volumes = {}       # object id -> [(first, last, extruder)]
        self.filaments = []     # hex per extruder (1-based)
        self.split = 0          # painted triangles the slicer subdivided
        self.verts = None       # the build's corners in world space and the triangles between them (gather)
        self.faces = None
        self.build = []         # (file, object id, transform)


def _settings(z, names, model):
    # Bambu / Orca: the filaments' colours, the extruder of every object or part
    ps = names.get("metadata/project_settings.config")
    if ps:
        try:
            cfg = json.loads(z.read(ps).decode("utf-8", "replace"))
            model.filaments = [_hex(c) for c in (cfg.get("filament_colour") or [])]
        except ValueError:
            pass
    ms = names.get("metadata/model_settings.config")
    if ms:
        try:
            for el in ET.fromstring(z.read(ms)).iter():
                if el.tag in ("object", "part") and el.get("id"):
                    for md in el.findall("metadata"):
                        if md.get("key") == "extruder":
                            try:
                                model.extruders[el.get("id")] = int(md.get("value") or 0)
                            except ValueError:
                                pass
        except ET.ParseError:
            pass
    # Prusa: the extruders' colours in the ini, the extruder per object or volume in the model config
    ini = names.get("metadata/slic3r_pe.config")
    if ini and not any(model.filaments):
        for line in z.read(ini).decode("utf-8", "replace").splitlines():
            m = re.match(r"^;?\s*(extruder_colour|filament_colour)\s*=\s*(.+)$", line)
            if m:
                hexes = [_hex(c) for c in m.group(2).split(";")]
                if any(hexes):
                    model.filaments = hexes
    mc = names.get("metadata/slic3r_pe_model.config")
    if mc:
        try:
            for o in ET.fromstring(z.read(mc)).findall("object"):
                oid = o.get("id")
                for md in o.findall("metadata"):
                    if md.get("key") == "extruder":
                        try:
                            model.extruders[oid] = int(md.get("value") or 0)
                        except ValueError:
                            pass
                for v in o.findall("volume"):
                    e = 0
                    for md in v.findall("metadata"):
                        if md.get("key") == "extruder":
                            try:
                                e = int(md.get("value") or 0)
                            except ValueError:
                                pass
                    if e and v.get("firstid") is not None and v.get("lastid") is not None:
                        model.volumes.setdefault(oid, []).append((int(v.get("firstid")), int(v.get("lastid")), e))
        except ET.ParseError:
            pass


# A mesh the way the slicers write it: <vertex x y z/> and <triangle v1 v2 v3/> with a paint string or a material. Such text
# is read with numpy alone (1.4 M triangles: about 2 s instead of 12 s of an XML tree, docs/AL.md §14.10); anything written
# otherwise (an attribute unknown here, prefixes, comments) goes through the XML parser as before.
_SPACE = b" \t\r\n"
_VERTEX = ("x", "y", "z")
_NO_COLOUR = ("p2", "p3", "paint_supports", "paint_seam", "paint_fuzzy_skin", "face_property", "slic3rpe:custom_supports", "slic3rpe:custom_seam", "slic3rpe:fuzzy_skin")
_TRIANGLE = ("v1", "v2", "v3", "pid", "p1", "p2", "p3", "paint_color", "slic3rpe:mmu_segmentation") + _NO_COLOUR[2:]


class Paint:
    """What colours every triangle of a mesh: an index per triangle (`codes`) into its distinct (pid, p1, paint string)."""

    def __init__(self, codes, kinds):
        self.codes = codes
        self.kinds = kinds

    @staticmethod
    def of(listed):
        import numpy as np
        index = {}
        codes = np.fromiter((index.setdefault(k, len(index)) for k in listed), dtype=np.int64, count=len(listed))
        return Paint(codes, list(index))


def _attributes(body, tag, names):
    """
    The attributes of a block that holds nothing but <tag …/> elements: (elements, {name: (owner, start, length)}) with
    the element every one belongs to and where its value lies. None when the block holds anything else.
    """
    import numpy as np
    raw = np.frombuffer(body, dtype=np.uint8)
    opens = np.flatnonzero(raw == ord("<"))
    n = len(opens)
    if n == 0 or body.count(b"<" + tag + b" ") != n or body.count(b"/>") != n or body.count(b">") != n:
        return None
    quotes = np.flatnonzero(raw == ord('"'))
    start, end = quotes[::2] + 1, quotes[1::2]
    if len(start) != len(end) or len(start) == 0 or start[0] < 4 or (raw[start - 2] != ord("=")).any():
        return None
    # a name is known by its last two letters; that they really are that name's says the count of the whole name
    code = raw[start - 4].astype(np.uint16) * 256 + raw[start - 3]
    seen = np.bincount(code, minlength=65536)
    found, known, letters = {}, 0, n * (len(tag) + 3)
    for name in names:
        pair = (" " + name)[-2:]
        pair = ord(pair[0]) * 256 + ord(pair[1])
        whole = body.count(b" " + name.encode() + b'="') if seen[pair] else 0
        if not whole:
            continue
        known += whole
        letters += whole * (len(name) + 3)
        if name in _NO_COLOUR:
            continue
        at = np.flatnonzero(code == pair)
        if len(at) != whole:
            return None
        owner = np.arange(n) if whole == n else np.searchsorted(opens, start[at]) - 1
        if whole == n and not ((start[at] > opens).all() and (start[at][:-1] < opens[1:]).all()):
            return None
        if owner[0] < 0 or (whole != n and (np.diff(owner) == 0).any()):
            return None
        found[name] = (owner, start[at], end[at] - start[at])
    # nothing else in the block: every attribute is a known one and every other character is accounted for
    if known != len(start) or len(body.translate(None, _SPACE)) - int((end - start).sum()) != letters:
        return None
    return n, found


def _parse(body, start, length, whole):
    """
    The numbers at `start` (`length` characters each) as float64, or int64 when `whole`; exactly what float() and int() make
    of them: up to 15 digits and no exponent are an integer divided by a power of ten (both exact), the rest goes one by one
    through float(). None for an integer that is not plain digits.
    """
    import numpy as np
    if len(length) and (int(length.min()) < 1 or int(length.max()) > 40):
        return None
    raw = np.frombuffer(body + b" " * 48, dtype=np.uint8)
    result = np.empty(len(start), dtype=np.int64 if whole else np.float64)
    for at in range(0, len(start), 200_000):
        st, ln = start[at:at + 200_000], length[at:at + 200_000]
        m = np.zeros(len(st), dtype=np.int64)
        if whole:
            if int(ln.max()) > 15:
                return None
            for k in range(int(ln.max())):
                live = k < ln
                d = raw[st + k] - ord("0")         # uint8: anything below "0" wraps far above 9
                if (live & (d > 9)).any():
                    return None
                m = np.where(live, m * 10 + d, m)
            result[at:at + len(st)] = m
            continue
        digits = np.zeros(len(st), dtype=np.int64)
        frac = np.zeros(len(st), dtype=np.int64)
        dot = np.zeros(len(st), dtype=bool)
        odd = np.zeros(len(st), dtype=bool)
        neg = raw[st] == ord("-")
        for k in range(int(ln.max())):
            live = k < ln
            c = raw[st + k]
            d = c - ord("0")
            is_d = live & (d < 10) & (digits < 16)
            m = np.where(is_d, m * 10 + d, m)
            digits += is_d
            frac += is_d & dot
            is_dot = live & (c == ord("."))
            odd |= (is_dot & dot) | (live & ~is_d & ~is_dot & ~((k == 0) & neg))
            dot |= is_dot
        odd |= (digits > 15) | (digits == 0)
        v = m / np.power(10.0, frac)
        v = np.where(neg, -v, v)
        try:
            for i in np.flatnonzero(odd):
                v[i] = float(body[int(st[i]):int(st[i] + ln[i])])
        except ValueError:
            return None
        result[at:at + len(st)] = v
    return result


def _strings(body, start, length):
    """The distinct strings among those at `start` and which one each is."""
    import numpy as np
    raw = np.frombuffer(body + b" " * 8, dtype=np.uint8)
    short = length <= 8
    key = np.zeros(len(start), dtype=np.uint64)
    for k in range(8):
        key |= np.where(k < length, raw[start + k], 0).astype(np.uint64) << np.uint64(8 * k)
    kinds, codes = [], np.zeros(len(start), dtype=np.int64)
    if short.any():
        values, inv = np.unique(key[short], return_inverse=True)
        codes[short] = inv.reshape(-1)
        kinds = [int(v).to_bytes(8, "little").rstrip(b"\0") for v in values]
    index = {}
    for i in np.flatnonzero(~short):
        codes[i] = len(kinds) + index.setdefault(body[int(start[i]):int(start[i] + length[i])], len(index))
    return kinds + list(index), codes


def _plain_mesh(vb, tb):
    """Vertices, triangles and paint of one mesh from the text of its two blocks; None when it is not in the plain form."""
    import numpy as np
    vs, ts = _attributes(vb, b"vertex", _VERTEX), _attributes(tb, b"triangle", _TRIANGLE)
    if vs is None or ts is None:
        return None
    columns = []
    for (n, found), body, names, whole in ((vs, vb, _VERTEX, False), (ts, tb, _TRIANGLE[:3], True)):
        if any(x not in found or len(found[x][0]) != n for x in names):
            return None
        cols = [_parse(body, found[x][1], found[x][2], whole) for x in names]
        if any(c is None for c in cols):
            return None
        columns.append(np.stack(cols, axis=1))
    n, found = ts
    codes, kinds = np.zeros(n, dtype=np.int64), [(None, None, None)]
    if "paint_color" in found and "slic3rpe:mmu_segmentation" in found:
        return None
    for slot, name in ((0, "pid"), (1, "p1"), (2, "paint_color"), (2, "slic3rpe:mmu_segmentation")):
        if name not in found:
            continue
        owner, start, length = found[name]
        values, which = _strings(tb, start, length)
        mine = np.zeros(n, dtype=np.int64)
        mine[owner] = which + 1
        both, inv = np.unique(codes * (len(values) + 1) + mine, return_inverse=True)
        merged = []
        for b in both:
            old, v = divmod(int(b), len(values) + 1)
            kind = list(kinds[old])
            if v:
                kind[slot] = values[v - 1].decode("utf-8", "replace")
            merged.append(tuple(kind))
        kinds, codes = merged, inv.reshape(-1)
    return columns[0], columns[1], Paint(codes, kinds)


def _take_meshes(raw):
    """
    The plain meshes of a model file's text, and the text without them: each is replaced by <vertices mp-fast="its
    number"/> for the XML parser. A mesh that is not plain stays in the text.
    """
    if any(x in raw for x in (b"<!--", b"<![CDATA[", b"<!DOCTYPE", b"<!ENTITY")):
        return raw, []
    meshes, parts, at = [], [], 0
    while True:
        a = raw.find(b"<vertices>", at)
        b = raw.find(b"</vertices>", a) if a >= 0 else -1
        c = raw.find(b"<triangles>", b) if b >= 0 else -1
        d = raw.find(b"</triangles>", c) if c >= 0 else -1
        if d < 0:
            break
        mesh = _plain_mesh(raw[a + 10:b], raw[c + 11:d]) if not raw[b + 11:c].strip(_SPACE) else None
        if mesh is None:
            parts.append(raw[at:b + 11])
            at = b + 11
            continue
        parts.append(raw[at:a])
        parts.append(b'<vertices mp-fast="%d"/>' % len(meshes))
        meshes.append(mesh)
        at = d + 12
    parts.append(raw[at:])
    return b"".join(parts), meshes


def _load_file(z, names, file, model, loaded):
    key = file.lstrip("/").lower()
    if key in loaded:
        return
    loaded.add(key)
    real = names.get(key)
    if not real:
        return
    text, plain = _take_meshes(z.read(real))
    root = ET.fromstring(text)
    del text
    res = root.find(CORE + "resources")
    if res is not None:
        for bm in res.findall(CORE + "basematerials"):
            model.materials[(key, bm.get("id"))] = [(b.get("name") or "", _hex(b.get("displaycolor"))) for b in bm.findall(CORE + "base")]
        for cg in res.findall(MAT + "colorgroup"):
            model.materials[(key, cg.get("id"))] = [("", _hex(c.get("color"))) for c in cg.findall(MAT + "color")]
        for o in res.findall(CORE + "object"):
            entry = {"pid": o.get("pid"), "pindex": o.get("pindex")}
            mesh = o.find(CORE + "mesh")
            if mesh is not None:
                vs = mesh.find(CORE + "vertices")
                ts = mesh.find(CORE + "triangles")
                if vs is not None and vs.get("mp-fast") is not None:
                    entry["mesh"] = plain[int(vs.get("mp-fast"))]
                else:
                    V = [(float(v.get("x")), float(v.get("y")), float(v.get("z"))) for v in vs] if vs is not None else []
                    T, P = [], []
                    for t in (ts if ts is not None else []):
                        T.append((int(t.get("v1")), int(t.get("v2")), int(t.get("v3"))))
                        P.append((t.get("pid"), t.get("p1"), t.get("paint_color") or t.get(SLIC3R + "mmu_segmentation")))
                    entry["mesh"] = (V, T, Paint.of(P))
            comps = o.find(CORE + "components")
            if comps is not None:
                entry["components"] = [((c.get(PROD + "path") or key).lstrip("/").lower(), c.get("objectid"), _transform(c.get("transform"))) for c in comps.findall(CORE + "component")]
                for pth, _, _ in entry["components"]:
                    _load_file(z, names, pth, model, loaded)
            model.objects[(key, o.get("id"))] = entry
    build = root.find(CORE + "build")
    if build is not None and key == "3d/3dmodel.model":
        for it in build.findall(CORE + "item"):
            pth = (it.get(PROD + "path") or key).lstrip("/").lower()
            model.build.append((pth, it.get("objectid"), _transform(it.get("transform"))))
            _load_file(z, names, pth, model, loaded)


def read_3mf(path):
    try:
        z = zipfile.ZipFile(path)
    except (zipfile.BadZipFile, OSError):
        raise Invalid("not_3mf")
    names = {n.lower(): n for n in z.namelist()}
    if "3d/3dmodel.model" not in names:
        raise Invalid("not_3mf")
    model = Model()
    _settings(z, names, model)
    try:
        _load_file(z, names, "3d/3dmodel.model", model, set())
    except ET.ParseError as e:
        raise Invalid("not_3mf", str(e))
    return model


def gather(model):
    """Every triangle of the build in world space with the index of its colour; the colours as (name, hex, extruder, sources)."""
    import numpy as np
    tris, keys = [], []
    verts, faces, base_at = [], [], 0
    colors, index, sources = [], {}, []

    def key_id(k, name, hexv, extruder, source):
        if k not in index:
            index[k] = len(colors)
            colors.append((name, hexv, extruder))
            sources.append(set())
        sources[index[k]].add(source)
        return index[k]

    def filament(n, source):
        hexv = (model.filaments[n - 1] if 0 < n <= len(model.filaments) else None) or PALETTE[(n - 1) % len(PALETTE)]
        return key_id(("extruder", n), "", hexv, n, source)

    def material(file, pid, idx, source):
        lst = model.materials.get((file, pid))
        try:
            idx = int(idx)
        except (TypeError, ValueError):
            return None
        if not lst or idx < 0 or idx >= len(lst):
            return None
        name, hexv = lst[idx]
        return key_id(("mat", file, pid, idx), name, hexv or BASE_HEX, None, "materials")

    def walk(file, oid, tf, depth, above=0):
        # `above`: the extruder of the object this one is a part of. Bambu and Orca keep the body's filament on the object and
        # give a part its own only when it differs; without it the body counted as "no colour" (order 602, 1 Dec 2026)
        o = model.objects.get((file, oid))
        if o is None or depth > 8:
            return
        e = model.extruders.get(oid, 0) or above
        for pth, cid, ctf in o.get("components", []):
            walk(pth, cid, _mul(ctf, tf), depth + 1, e)
        if "mesh" not in o:
            return
        V, T, P = o["mesh"]
        if not len(T) or not len(V):
            return
        Va = _apply(tf, np.asarray(V, dtype=np.float64))
        F = np.asarray(T, dtype=np.int64)
        ok = (F >= 0).all(axis=1) & (F < len(Va)).all(axis=1)
        obj_key = filament(e, "objects") if e > 0 else (material(file, o["pid"], o.get("pindex") or 0, "materials") if o.get("pid") is not None else None)
        vols = model.volumes.get(oid, [])
        # a triangle's colour depends on its (pid, p1, paint) and on the volume it lies in: one answer for each pair that
        # occurs, in the order they first occur (the colours are numbered in that order)
        vol = np.zeros(len(F), dtype=np.int64)
        for i in range(len(vols), 0, -1):          # the first volume that holds a triangle wins
            vol[max(0, vols[i - 1][0]):max(0, vols[i - 1][1] + 1)] = i
        pair = P.codes * (len(vols) + 1) + vol
        present, first, inv, count = np.unique(pair, return_index=True, return_inverse=True, return_counts=True)
        answer = np.zeros(len(present), dtype=np.int64)
        for j in np.argsort(first):
            kind, v = divmod(int(present[j]), len(vols) + 1)
            pid, p1, paint = P.kinds[kind]
            k = None
            if paint:
                st, was_split = _paint_state(paint)
                if was_split:
                    model.split += int(count[j])
                if st > 0:
                    k = filament(st, "paint")
            if k is None and p1 is not None:
                k = material(file, pid if pid is not None else o.get("pid"), p1, "materials")
            if k is None and v > 0:
                k = filament(vols[v - 1][2], "objects")
            if k is None:
                k = obj_key if obj_key is not None else key_id(("base",), "", BASE_HEX, None, "none")
            answer[j] = k
        ks = answer[inv.reshape(-1)]
        tris.append(Va[F[ok]])
        keys.append(ks[ok])
        nonlocal base_at
        verts.append(Va)
        faces.append(F[ok] + base_at)
        base_at += len(Va)

    for file, oid, tf in model.build:
        walk(file, oid, tf, 0)
    if not tris:
        raise Invalid("empty")
    tri = np.concatenate(tris)
    if len(tri) > MAX_TRIANGLES:
        raise Invalid("too_heavy", str(len(tri)))
    model.verts, model.faces = np.concatenate(verts), np.concatenate(faces)   # the same triangles by the file's own corners
    return tri, np.concatenate(keys), colors, [sorted(s) for s in sources]


def as_mesh(tri):
    import numpy as np
    import trimesh
    m = trimesh.Trimesh(vertices=tri.reshape(-1, 3), faces=np.arange(len(tri) * 3).reshape(-1, 3), process=False)
    m.merge_vertices()
    return m


def body_labels(V, F):
    """
    Which body every triangle belongs to: triangles that share an edge of exactly two, the corners joined by place (as
    trimesh's merge_vertices and face_adjacency do it on all the corners of all the triangles, several times slower).
    """
    import numpy as np
    from scipy.sparse import coo_matrix
    from scipy.sparse.csgraph import connected_components
    place = np.round(V * 1e8).astype(np.int64)
    order = np.lexsort((place[:, 2], place[:, 1], place[:, 0]))
    sorted_ = place[order]
    fresh = np.ones(len(order), dtype=bool)
    fresh[1:] = (sorted_[1:] != sorted_[:-1]).any(axis=1)
    corner = np.empty(len(order), dtype=np.int64)
    corner[order] = np.cumsum(fresh) - 1
    F = corner[F]
    e = np.concatenate([F[:, [0, 1]], F[:, [1, 2]], F[:, [2, 0]]])
    key = e.min(axis=1) * (int(corner.max()) + 1) + e.max(axis=1)
    by = np.argsort(key, kind="stable")
    key = key[by]
    starts = np.flatnonzero(np.concatenate(([True], key[1:] != key[:-1])))
    two = starts[np.diff(np.append(starts, len(key))) == 2]
    a, b = by[two] % len(F), by[two + 1] % len(F)
    return connected_components(coo_matrix((np.ones(len(a), dtype=np.int8), (a, b)), shape=(len(F), len(F))), directed=False)[1].astype(np.int64)


def face_areas(tri):
    import numpy as np
    return 0.5 * np.linalg.norm(np.cross(tri[:, 1] - tri[:, 0], tri[:, 2] - tri[:, 0]), axis=1)


def describe(face_area, keys, colors, sources):
    """The colours by area: name, hex, extruder, where they came from, triangles and share in per cent."""
    import numpy as np
    areas = np.bincount(keys, weights=face_area, minlength=len(colors))
    counts = np.bincount(keys, minlength=len(colors))
    total = float(areas.sum()) or 1.0
    return [{"key": int(k), "name": colors[k][0], "hex": colors[k][1], "extruder": colors[k][2], "sources": sources[k], "triangles": int(counts[k]), "share": round(100.0 * float(areas[k]) / total, 1)}
            for k in np.argsort(-areas) if counts[k] > 0]


def plan_merge(labels, face_area, keys, found, merge_below=0.0, max_colors=MAX_COLORS):
    """
    Which colours print and which join the body they sit on: a colour under `merge_below` per cent of the area, and
    beyond the `max_colors` largest, takes the colour of its body (the largest kept colour on that body, else the largest
    kept colour of all). Returns the printed colour key of every face, the kept colours (largest first) and, per merged
    colour, the kept colour most of its area went into. `labels()` tells the body of every face, asked only when needed.
    """
    import numpy as np
    # a colour that is a body of its own in the file (source "objects": the water of a map, 0.9 % of the area) was put
    # there on purpose and prints; only painted specks under the limit join their body
    kept = [c for c in found if c["share"] >= merge_below or "objects" in (c.get("sources") or [])][:max_colors] or found[:1]
    keep = {c["key"] for c in kept}
    pk = keys.copy()
    into = {}
    if len(keep) == len(found):
        return pk, kept, into
    labels = labels()
    # the area of every colour on every body, then per body the largest kept one (the first of equals)
    width = int(keys.max()) + 1
    pairs, inv = np.unique(np.asarray(labels, dtype=np.int64) * width + keys, return_inverse=True)
    inv = inv.reshape(-1)
    area = np.bincount(inv, weights=face_area, minlength=len(pairs))
    body, colour = pairs // width, pairs % width
    is_kept = np.isin(colour, sorted(keep))
    own = np.full(int(body.max()) + 1, kept[0]["key"], dtype=np.int64)
    best = np.flatnonzero(is_kept)
    best = best[np.lexsort((colour[best], -area[best], body[best]))]
    lead, at = np.unique(body[best], return_index=True)
    own[lead] = colour[best[at]]
    to = np.where(is_kept, colour, own[body])
    pk = to[inv]
    gone_area = {}
    for i in np.flatnonzero(~is_kept):
        by = gone_area.setdefault(int(colour[i]), {})
        by[int(to[i])] = by.get(int(to[i]), 0.0) + float(area[i])
    for k, by in gone_area.items():
        into[k] = max(by.items(), key=lambda kv: kv[1])[0]
    return pk, kept, into


def _read_stl_head(path):
    """Triangles and bounding box of a binary STL, None when it is not one."""
    import numpy as np
    try:
        size = os.path.getsize(path)
        with open(path, "rb") as fh:
            fh.seek(80)
            n = int(np.frombuffer(fh.read(4), dtype="<u4")[0])
        if size != 84 + 50 * n:
            return None
        rec = np.fromfile(path, dtype=[("n", "<f4", 3), ("v", "<f4", (3, 3)), ("a", "<u2")], offset=84, count=n)
        v = rec["v"].reshape(-1, 3)
        return n, v.min(axis=0), v.max(axis=0)
    except (OSError, ValueError, IndexError):
        return None


def upload(src, stl, p):
    """
    A 3MF just uploaded (ProcessModelFile, docs/AL.md §14): which colours it is painted in and how the farm would print
    them. Colours under `merge_below` per cent (and beyond the `max_colors` largest) join their body's colour. With two
    printed colours or more, the converted STL `stl` is written again with the same triangles ordered by printed colour,
    so the viewer paints the ranges in `groups` (when the converter's STL is not the same mesh - another unit, another
    count - it is left as it is and `groups` is null). `layers` says in how many 0.2 mm layers 2, 3, 4 colours meet: the
    calculator's estimate of the colour changes. With `stl` the file `stl` is written here first (the 3MF is then read
    once, not by the PHP converter and again here).
    """
    import numpy as np
    merge_below = float(p.get("merge_below", 1.0))
    max_colors = int(p.get("max_colors", 4))
    from art_tool import write_stl
    model = read_3mf(src)
    tri, keys, names, sources = gather(model)
    if p.get("stl"):
        # the converter's work, done here from the same reading of the file: every triangle of the build as it stands in it
        write_stl(stl, np.asarray(tri, dtype=np.float32))
    area = face_areas(tri)
    found = describe(area, keys, names, sources)
    base = {"ok": True, "triangles": int(len(tri)), "split_triangles": int(model.split), "found": len(found), "stl": bool(p.get("stl"))}
    if len(found) < 2:
        out(dict(base, has_colors=False, colors=[{"hex": c["hex"], "share": round(c["share"] / 100.0, 4), "merged": False} for c in found], groups=None, count=len(found)))
    pk, kept, into = plan_merge(lambda: body_labels(model.verts, model.faces), area, keys, found, merge_below, max_colors)
    kept_keys = {c["key"] for c in kept}
    hexes = {c["key"]: c["hex"] for c in found}
    colors_ = []
    for c in found:
        e = {"hex": c["hex"], "share": round(c["share"] / 100.0, 4), "merged": c["key"] not in kept_keys, "extruder": c["extruder"], "sources": c["sources"]}
        if c["key"] in into:
            e["into"] = hexes[into[c["key"]]]
        colors_.append(e)
    rank = np.full(max(hexes) + 1, len(kept), dtype=np.int64)
    for i, c in enumerate(kept):
        rank[c["key"]] = i
    r = rank[pk]
    order = np.argsort(r, kind="stable")
    counts = np.bincount(r, minlength=len(kept))[: len(kept)]
    groups, at = [], 0
    for i, c in enumerate(kept):
        n = int(counts[i])
        if n:
            groups.append({"hex": c["hex"], "from": at, "to": at + n})
            at += n
    # how many colours meet in each 0.2 mm layer: the colour changes a one-plate print needs
    z = tri[:, :, 2]
    lo_z, hi_z = float(z.min()), float(z.max())
    nl = max(1, int(np.ceil((hi_z - lo_z) / 0.2)))
    present = np.zeros((len(kept), nl), dtype=bool)
    zmin = np.clip(((z.min(axis=1) - lo_z) / 0.2).astype(np.int64), 0, nl - 1)
    zmax = np.clip(((z.max(axis=1) - lo_z) / 0.2).astype(np.int64), 0, nl - 1)
    for i in range(len(kept)):
        sel = r == i
        if not sel.any():
            continue
        diff = np.bincount(zmin[sel], minlength=nl + 1) - np.bincount(zmax[sel] + 1, minlength=nl + 1)
        present[i] = np.cumsum(diff)[:nl] > 0
    per_layer = present.sum(axis=0)
    layers = {str(k): int((per_layer == k).sum()) for k in range(2, len(kept) + 1)}
    written = False
    head = _read_stl_head(stl) if len(kept) > 1 else None
    if head is not None:
        n, lo, hi = head
        tlo, thi = tri.reshape(-1, 3).min(axis=0), tri.reshape(-1, 3).max(axis=0)
        if n == len(tri) and float(np.abs(lo - tlo).max()) < 0.05 and float(np.abs(hi - thi).max()) < 0.05:
            tmp = stl + ".colors.tmp"
            write_stl(tmp, np.asarray(tri[order], dtype=np.float32))
            os.replace(tmp, stl)
            written = True
    out(dict(base, has_colors=len(kept) > 1, colors=colors_, count=len(kept), merged=len(found) - len(kept),
             too_many=len([c for c in found if c["share"] >= merge_below]) > max_colors, groups=groups if written else None,
             layers=layers, height=round(hi_z - lo_z, 2)))


def analyse(src, p):
    import numpy as np
    if not str(src).lower().endswith(".3mf"):
        out({"ok": True, "colors": [], "has_colors": False, "not_3mf": True, "split_triangles": 0, "fits": True, "planes": None, "pieces": None, "too_many": False, "repaired": False})
    model = read_3mf(src)
    tri, keys, colors, sources = gather(model)
    m = as_mesh(tri)
    found = describe(m.area_faces, keys, colors, sources)
    lo, hi = tri.reshape(-1, 3).min(axis=0), tri.reshape(-1, 3).max(axis=0)
    out({"ok": True, "bbox": {"x": round(float(hi[0] - lo[0]), 2), "y": round(float(hi[1] - lo[1]), 2), "z": round(float(hi[2] - lo[2]), 2)}, "triangles": int(len(tri)),
         "colors": found, "has_colors": len(found) > 1, "not_3mf": False, "split_triangles": int(model.split), "fits": True, "planes": None, "pieces": len(found), "too_many": False, "repaired": False})


def _closed(faces):
    import numpy as np
    edges = np.sort(faces[:, [[0, 1], [1, 2], [2, 0]]].reshape(-1, 2), axis=1)
    _, counts = np.unique(edges, axis=0, return_counts=True)
    return bool((counts == 2).all())


def _inlay(m, fidx, normals, depth):
    """The faces fidx of m as a solid: pushed `depth` inward along the vertex normals, closed with walls along the rim."""
    import numpy as np
    import trimesh
    import mesh_tool as T
    faces = m.faces[fidx]
    used, inv = np.unique(faces, return_inverse=True)
    # the normals of the painted faces alone: at a body's edge the body's own normal leans away and the inlay would come out shallow
    N = np.asarray(trimesh.Trimesh(vertices=m.vertices, faces=faces, process=False).vertex_normals, dtype=np.float64)[used]
    flat = np.linalg.norm(N, axis=1) < 1e-9
    if flat.any():
        N[flat] = normals[used][flat]
    top = m.vertices[used] + N * PROUD
    bottom = m.vertices[used] - N * depth
    F = inv.reshape(-1, 3)
    n = len(used)
    edges = F[:, [[0, 1], [1, 2], [2, 0]]].reshape(-1, 2)
    _, first, counts = np.unique(np.sort(edges, axis=1), axis=0, return_index=True, return_counts=True)
    rim = edges[first[counts == 1]]
    a, b = rim[:, 0], rim[:, 1]
    walls = np.concatenate([np.stack([b, a, a + n], 1), np.stack([b, a + n, b + n], 1)]) if len(rim) else np.zeros((0, 3), dtype=np.int64)
    inlay = trimesh.Trimesh(vertices=np.concatenate([top, bottom]), faces=np.concatenate([F, F[:, ::-1] + n, walls]), process=False)
    inlay.merge_vertices()
    if not inlay.is_watertight or not inlay.is_winding_consistent or abs(inlay.volume) < 1e-6:
        try:
            inlay = T.solidify(inlay, float(max(inlay.extents)))
        except Exception:  # noqa: BLE001
            return None
        if not inlay.is_watertight:
            return None
    if inlay.volume < 0:
        inlay.invert()
    return inlay


def _patches(m, fidx):
    """
    The faces fidx split into patches joined by edges, each without bow-tie vertices (a vertex where the patch's rim
    touches itself: the inlay would pinch there and not close). The faces at such a vertex stay with the body's own
    colour, a few triangles at most. One inlay per patch, so one patch that will not close never takes the whole colour
    with it (28 Oct 2026: the turtle's yellow, 19 patches, 3 with a bow-tie, all lost in the green base).
    """
    import numpy as np
    import trimesh
    fidx = np.asarray(fidx, dtype=np.int64)
    if not len(fidx):
        return []
    sub = trimesh.Trimesh(vertices=m.vertices, faces=m.faces[fidx], process=False)
    labels = trimesh.graph.connected_component_labels(sub.face_adjacency, node_count=len(fidx))
    out_ = []
    for lab in np.unique(labels):
        part = fidx[labels == lab]
        for _ in range(4):
            F = m.faces[part]
            edges = np.sort(F[:, [[0, 1], [1, 2], [2, 0]]].reshape(-1, 2), axis=1)
            _, first, counts = np.unique(edges, axis=0, return_index=True, return_counts=True)
            rim = edges[first[counts == 1]]
            if not len(rim):
                break
            deg = np.bincount(rim.ravel())
            bow = np.flatnonzero(deg > 2)
            if not len(bow):
                break
            keep = ~np.isin(F, bow).any(axis=1)
            part = part[keep]
            if not len(part):
                break
        if len(part):
            # dropping faces may have cut the patch in two: each piece on its own
            if len(part) > 1:
                piece = trimesh.Trimesh(vertices=m.vertices, faces=m.faces[part], process=False)
                sub_labels = trimesh.graph.connected_component_labels(piece.face_adjacency, node_count=len(part))
                out_.extend(part[sub_labels == sl] for sl in np.unique(sub_labels))
            else:
                out_.append(part)
    return out_


def _write(dst, parts, parts_dir, in_place=False):
    """
    Every part as its own STL (set at the origin, or `in_place` where it sits in the design: the farm prints them
    together on one plate and keeps their places, docs/AL.md 14) and all of them in place as one; the list of parts
    with their triangle ranges.
    """
    import numpy as np
    from art_tool import write_stl
    listed, chunks, at = [], [], 0
    if parts_dir:
        os.makedirs(parts_dir, exist_ok=True)
    for name, mesh in parts:
        t = np.asarray(mesh.triangles, dtype=np.float32)
        if not len(t):
            continue
        lo, hi = t.reshape(-1, 3).min(axis=0), t.reshape(-1, 3).max(axis=0)
        listed.append({"name": name, "tris": [at, at + len(t)], "bbox": [round(float(c), 2) for c in (*lo, *hi)]})
        chunks.append(t)
        at += len(t)
        if parts_dir:
            write_stl(os.path.join(parts_dir, name + ".stl"), t if in_place else t - np.array([lo[0], lo[1], lo[2]], dtype=np.float32))
    tri = np.concatenate(chunks) if chunks else np.zeros((0, 3, 3), dtype=np.float32)
    write_stl(dst, tri)
    return listed, tri


def colors(src, dst, p, parts_dir, stage=lambda d, n: None):
    import numpy as np
    import trimesh
    import manifold3d as M
    import mesh_tool as T
    depth = max(0.4, min(5.0, float(p.get("depth", 1.2) or 1.2)))
    stage(dst, "loading")
    if not str(src).lower().endswith(".3mf"):
        raise Invalid("no_colors", "not a 3mf")
    model = read_3mf(src)
    tri, keys, names, sources = gather(model)
    m = as_mesh(tri)
    found = describe(m.area_faces, keys, names, sources)
    if len(found) < 2:
        raise Invalid("no_colors")
    notes = {"depth": depth, "split_triangles": int(model.split), "warnings": [], "shells": 0, "inlays": 0, "bases": 0, "triangles_in": int(len(tri))}
    if p.get("merge_below") is not None or p.get("max_colors") is not None:
        # an uploaded 3MF printed by the farm (docs/AL.md §14): the small colours join their body, as the upload's analysis said
        keys, found, into = plan_merge(lambda: trimesh.graph.connected_component_labels(m.face_adjacency, node_count=len(m.faces)), m.area_faces, keys, found, float(p.get("merge_below") or 0.0), int(p.get("max_colors") or MAX_COLORS))
        notes["merged"] = len(into)
        if len(found) < 2:
            raise Invalid("no_colors")
        notes["stable_names"] = True
    if len(found) > MAX_COLORS:
        # a file with more colours than any printer has spools: the small ones join the largest
        keep = {c["key"] for c in found[:MAX_COLORS]}
        remap = np.arange(len(names))
        for c in found[MAX_COLORS:]:
            remap[c["key"]] = found[0]["key"]
        keys = remap[keys]
        found = [c for c in found if c["key"] in keep]
        notes["warnings"].append("many_colors")
    stage(dst, "cutting")
    labels = trimesh.graph.connected_component_labels(m.face_adjacency, node_count=len(m.faces))
    normals = np.asarray(m.vertex_normals, dtype=np.float64)
    areas = m.area_faces
    by_color = {c["key"]: [] for c in found}
    kinds = {c["key"]: set() for c in found}
    sub = lambda fi: m.submesh([fi], append=True, repair=False)
    for body in np.unique(labels):
        fi = np.flatnonzero(labels == body)
        bk = keys[fi]
        present = np.unique(bk)
        if len(present) == 1:
            k = int(present[0])
            by_color[k].append(sub(fi))
            kinds[k].add("shell")
            notes["shells"] += 1
            continue
        own = int(present[np.argmax([areas[fi[bk == k]].sum() for k in present])])
        closed = _closed(m.faces[fi])
        inlays = []
        for k in present:
            k = int(k)
            if k == own:
                continue
            pieces = []
            for patch in _patches(m, fi[bk == k]):
                inlay = _inlay(m, patch, normals, depth)
                if inlay is None:
                    notes["patches_failed"] = notes.get("patches_failed", 0) + 1
                    if "inlay_failed" not in notes["warnings"]:
                        notes["warnings"].append("inlay_failed")
                    continue
                pieces.append(inlay)
            if not pieces:
                continue
            inlay = trimesh.util.concatenate(pieces) if len(pieces) > 1 else pieces[0]
            by_color[k].append(inlay)
            kinds[k].add("inlay")
            inlays.extend(pieces)
            notes["inlays"] += len(pieces)
        base = sub(fi)
        if inlays and closed:
            try:
                solid = T.as_manifold(base)
                cut = M.Manifold.batch_boolean([T.as_manifold(i) for i in inlays], M.OpType.Add)
                res = solid - cut
                if res.is_empty() or res.status() != M.Error.NoError:
                    raise ValueError("recess")
                base = T.from_manifold(res)
            except Exception:  # noqa: BLE001
                if "recess_failed" not in notes["warnings"]:
                    notes["warnings"].append("recess_failed")
        elif inlays and "body_open" not in notes["warnings"]:
            notes["warnings"].append("body_open")
        by_color[own].append(base)
        kinds[own].add("base")
        notes["bases"] += 1
    stage(dst, "layout")
    parts, report = [], []
    for i, c in enumerate(found):
        meshes = by_color[c["key"]]
        if not meshes:
            continue
        # the farm's parts keep the name the upload's analysis gave them (colour rank), even when one came out empty
        name = "color_%d" % ((i if notes.get("stable_names") else len(parts)) + 1)
        whole = trimesh.util.concatenate(meshes) if len(meshes) > 1 else meshes[0]
        parts.append((name, whole))
        report.append({"part": name, "name": c["name"], "hex": c["hex"], "extruder": c["extruder"], "sources": c["sources"], "triangles": int(len(whole.faces)), "share": c["share"],
                       "kind": "mixed" if len(kinds[c["key"]]) > 1 else (next(iter(kinds[c["key"]])) if kinds[c["key"]] else "shell"), "bodies": len(meshes)})
    if not parts:
        raise Invalid("empty_result")
    listed, tri = _write(dst, parts, parts_dir, bool(p.get("in_place")))
    stage(dst, "done")
    notes["colors"] = report
    notes["parts"] = [name for name, _ in parts]
    notes["each"] = [[round(float(v), 1) for v in mesh.extents] for _, mesh in parts]
    lo, hi = tri.reshape(-1, 3).min(axis=0), tri.reshape(-1, 3).max(axis=0)
    volume = sum(float(abs(mesh.volume)) for _, mesh in parts if mesh.is_watertight)
    out({"ok": True, "kind": "colors", "part": "all", "bbox": {"x": round(float(hi[0] - lo[0]), 2), "y": round(float(hi[1] - lo[1]), 2), "z": round(float(hi[2] - lo[2]), 2)},
         "volume_mm3": round(volume, 1), "area_mm2": round(sum(float(mesh.area) for _, mesh in parts), 1), "triangles": int(len(tri)), "notes": notes, "parts": listed})


def pack(dst, stl, spec):
    """Parts of one STL (triangle ranges) as a 3MF with a base material each: what cards and tests feed the splitter."""
    import numpy as np
    import trimesh
    m = trimesh.load(stl, force="mesh", process=False)
    parts = [p for p in spec.get("parts", []) if p.get("tris")]
    if not parts:
        raise Invalid("empty")
    xml = ['<?xml version="1.0" encoding="UTF-8"?>',
           '<model unit="millimeter" xml:lang="en-US" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02"><resources><basematerials id="1">']
    for p in parts:
        xml.append('<base name="%s" displaycolor="%sFF"/>' % (re.sub(r"[^A-Za-z0-9 _-]", "", str(p.get("name", "")))[:40], _hex(p.get("hex")) or BASE_HEX))
    xml.append("</basematerials>")
    for i, p in enumerate(parts):
        a, b = int(p["tris"][0]), int(p["tris"][1])
        piece = trimesh.Trimesh(vertices=m.vertices, faces=m.faces[a:b], process=False)
        piece.remove_unreferenced_vertices()
        xml.append('<object id="%d" type="model" pid="1" pindex="%d"><mesh><vertices>' % (i + 2, i))
        xml.extend('<vertex x="%.4f" y="%.4f" z="%.4f"/>' % tuple(v) for v in np.asarray(piece.vertices))
        xml.append("</vertices><triangles>")
        xml.extend('<triangle v1="%d" v2="%d" v3="%d"/>' % tuple(f) for f in np.asarray(piece.faces))
        xml.append("</triangles></mesh></object>")
    xml.append("</resources><build>")
    xml.extend('<item objectid="%d"/>' % (i + 2) for i in range(len(parts)))
    xml.append("</build></model>")
    with zipfile.ZipFile(dst, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                   '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/></Types>')
        z.writestr("_rels/.rels", '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                   '<Relationship Target="/3D/3dmodel.model" Id="rel0" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/></Relationships>')
        z.writestr("3D/3dmodel.model", "".join(xml))
    out({"ok": True, "out": dst, "parts": len(parts)})


def main(argv):
    try:
        if len(argv) >= 3 and argv[1] == "analyse":
            analyse(argv[2], {})
        if len(argv) >= 5 and argv[1] == "repaint":
            raw = argv[4]
            if raw.startswith("@"):
                with open(raw[1:], encoding="utf-8") as fh:
                    raw = fh.read()
            repaint(argv[2], argv[3], json.loads(raw or "{}"))
        if len(argv) >= 4 and argv[1] == "upload":
            raw = argv[4] if len(argv) > 4 else "{}"
            upload(argv[2], argv[3], json.loads(raw or "{}"))
        if len(argv) >= 5 and argv[1] == "pack":
            raw = argv[4]
            if raw.startswith("@"):
                with open(raw[1:], encoding="utf-8") as fh:
                    raw = fh.read()
            pack(argv[2], argv[3], json.loads(raw or "{}"))
        out({"ok": False, "code": "usage", "error": "usage"})
    except Invalid as e:
        out({"ok": False, "code": e.code, "error": str(e)})
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        out({"ok": False, "code": "failed", "error": str(e)})


if __name__ == "__main__":
    main(sys.argv)
