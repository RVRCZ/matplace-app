#!/usr/bin/env python3
"""
PrusaSlicer vendor bundle (PrusaResearch.ini) -> printer catalogue and 3MF projects PrusaSlicer opens with settings.

  prusa_profiles.py catalog <bundle.ini>
      -> {"ok": true, "printers": [{id, vendor, vendor_label, model, machine, bed, processes{draft,standard,fine}, filaments{PLA:..}}]}
  prusa_profiles.py project <bundle.ini> <printer> <print> <filament> <in.stl> <out.3mf> <overrides-json> [<colours-json>]
      -> 3MF with the mesh centred on the bed and Metadata/Slic3r_PE.config (full flattened configuration);
         colours {"runs": [[from, to, filament]], "hexes": [..]}: the STL's triangle ranges painted, a filament for each

A preset in the bundle holds only what differs from PrusaSlicer's built-in defaults, so "flattened presets + overrides"
is exactly the configuration PrusaSlicer itself would build. Only single-tool 0.4 mm printers are offered.
"""
import json
import re
import sys
import zipfile

LAYER_TARGET = {"draft": 0.30, "standard": 0.20, "fine": 0.10}
MATERIALS = {"PLA": ["PLA"], "PETG": ["PETG"], "ASA": ["ASA"], "TPU": ["FLEX", "TPU"]}   # nylon presets are carbon filled: hardened nozzle only
STYLE_RANK = ["STRUCTURAL", "QUALITY", "BALANCED", "SPEED", "DETAIL", "DRAFT"]
SKIP_PRINTER = re.compile(r"(MMU|MM\b|Multi|\dT\b|INDX|SL1|SL1S|M1\b|IS Input|Input Shaper)", re.I)
SKIP_PRINT = re.compile(r"(SOLUBLE|VASE|MMU)", re.I)
DROP_KEYS = {"inherits", "compatible_printers", "compatible_printers_condition", "compatible_prints", "compatible_prints_condition", "renamed_from"}


def out(obj):
    print(json.dumps(obj, ensure_ascii=False))
    sys.exit(0)


def fail(msg):
    out({"ok": False, "error": str(msg)})


def slug(s):
    return re.sub(r"[^a-z0-9]+", "-", s.lower()).strip("-")


class Bundle:
    def __init__(self, path):
        self.sections = {}   # (kind, name) -> {key: value}
        cur = None
        for raw in open(path, encoding="utf-8", errors="replace"):
            line = raw.rstrip("\r\n")
            if not line.strip() or line.lstrip().startswith("#"):
                continue
            m = re.match(r"^\[([a-z_]+):(.*)\]$", line.strip())
            if m:
                cur = self.sections.setdefault((m.group(1), m.group(2)), {})
                continue
            if line.strip().startswith("["):
                cur = None
                continue
            if cur is not None and "=" in line:
                k, v = line.split("=", 1)
                cur[k.strip()] = v.strip()

    def flatten(self, kind, name, depth=0):
        d = self.sections.get((kind, name))
        if d is None or depth > 30:
            return {}
        merged = {}
        for parent in [p.strip() for p in d.get("inherits", "").split(";") if p.strip()]:
            merged.update(self.flatten(kind, parent, depth + 1))
        merged.update({k: v for k, v in d.items() if k != "inherits"})
        return merged

    def names(self, kind):
        return [n for (k, n) in self.sections if k == kind and not n.startswith("*")]


def value_of(cfg, key, index=None):
    raw = cfg.get(key, "")
    if index is not None:
        parts = re.split(r"[;,]", raw)
        raw = parts[index] if index < len(parts) else (parts[0] if parts else "")
    raw = raw.strip().strip('"')
    try:
        return float(raw)
    except ValueError:
        return raw


TOKEN = re.compile(r"""\s*(?:(=~|!~)\s*/((?:[^/\\]|\\.)*)/|(==|!=|>=|<=|>|<)|(\band\b|\bor\b|\bnot\b)|(!)|([()])|("(?:[^"\\]|\\.)*")|(\d+(?:\.\d+)?)|([A-Za-z_][A-Za-z_0-9]*)(?:\[(\d+)\])?)""")


def compatible(condition, printer_cfg):
    """PrusaSlicer's compatible_printers_condition, translated token by token into a Python expression."""
    if not condition.strip():
        return True
    py, pos, pending = [], 0, None
    while pos < len(condition):
        m = TOKEN.match(condition, pos)
        if not m or m.end() == pos:
            return False
        pos = m.end()
        rx_op, rx, cmp_op, word, bang, paren, string, number, ident, idx = m.groups()
        if rx_op:
            left = py.pop()
            py.append(("" if rx_op == "=~" else "not ") + "_m(%s, %r)" % (left, rx))
        elif cmp_op:
            py.append(cmp_op)
        elif word:
            py.append(word)
        elif bang:
            py.append("not")
        elif paren:
            py.append(paren)
        elif string:
            py.append(repr(string.strip('"')))
        elif number:
            py.append(number)
        elif ident:
            if ident in ("true", "false"):
                py.append("True" if ident == "true" else "False")
            else:
                py.append("_v(%r, %s)" % (ident, idx if idx is not None else "None"))
    try:
        return bool(eval(" ".join(py), {"__builtins__": {}}, {  # noqa: S307 - expression built from a closed token set
            "_m": lambda val, rx: re.search(rx, str(val)) is not None,
            "_v": lambda k, i: value_of(printer_cfg, k, i),
        }))
    except Exception:  # noqa: BLE001
        return False


def bed_of(cfg):
    pts = [p.split("x") for p in cfg.get("bed_shape", "").split(",") if "x" in p]
    xs, ys = [float(p[0]) for p in pts] or [0], [float(p[1]) for p in pts] or [0]
    try:
        z = float(cfg.get("max_print_height", 0))
    except ValueError:
        z = 0
    return {"x": round(max(xs) - min(xs)), "y": round(max(ys) - min(ys)), "z": round(z)}, (min(xs) + max(xs)) / 2, (min(ys) + max(ys)) / 2


def pick_print(b, names, target):
    best, score = None, 1e9
    for n in names:
        if SKIP_PRINT.search(n):
            continue
        try:
            lh = float(b.flatten("print", n).get("layer_height", "x"))
        except ValueError:
            continue
        rank = next((i for i, w in enumerate(STYLE_RANK) if w in n.upper()), len(STYLE_RANK))
        s = abs(lh - target) * 100 + rank * 0.1 + len(n) * 0.0001
        if s < score:
            best, score = n, s
    return best


def pick_filament(names, words):
    best, score = None, 1e9
    for n in names:
        base = n.split("@", 1)[0].upper()
        if not any(re.search(r"(^|[^A-Z])" + w + r"([^A-Z+-]|$)", base) for w in words):
            continue
        if re.search(r"(CF|GF|SILK|MATTE|WOOD|GLOW|RPLA|BLEND|PVB|TOUGH|\+)", base):
            continue
        s = (0 if base.startswith("GENERIC") else 1 if base.startswith("PRUSAMENT") else 2) + len(n) * 0.001
        if s < score:
            best, score = n, s
    return best


def catalog(path):
    b = Bundle(path)
    models = {n: b.sections[("printer_model", n)].get("name", n) for (k, n) in b.sections if k == "printer_model"}
    printers = []
    for pname in b.names("printer"):
        cfg = b.flatten("printer", pname)
        if SKIP_PRINTER.search(pname) or cfg.get("printer_technology", "FFF") != "FFF":
            continue
        if cfg.get("printer_variant", "") not in ("0.4", "HF0.4") or "," in cfg.get("nozzle_diameter", "0.4"):
            continue
        prints = [n for n in b.names("print") if compatible(b.flatten("print", n).get("compatible_printers_condition", ""), cfg)]
        fils = [n for n in b.names("filament") if compatible(b.flatten("filament", n).get("compatible_printers_condition", ""), cfg)]
        procs = {q: pick_print(b, prints, t) for q, t in LAYER_TARGET.items()}
        mats = {c: pick_filament(fils, w) for c, w in MATERIALS.items()}
        mats = {c: n for c, n in mats.items() if n}
        if not procs["standard"] or "PLA" not in mats:
            continue
        hf = cfg.get("printer_variant") == "HF0.4"
        model = re.sub(r"^(Original\s+)?Prusa\s+(i3\s+)?", "", pname)
        model = re.sub(r"\s*(HF)?0\.4 nozzle$", "", model).strip() or models.get(cfg.get("printer_model", ""), pname)
        bed, _, _ = bed_of(cfg)
        printers.append({
            "id": slug("prusaslicer " + model + (" hf" if hf else "")), "vendor": "PrusaResearch", "vendor_label": "Prusa",
            "model": model + (" HF" if hf else ""), "machine": pname, "bed": bed,
            "processes": {q: n for q, n in procs.items() if n}, "filaments": mats,
        })
    uniq = {}
    for p in printers:
        uniq.setdefault(p["id"], p)
    out({"ok": True, "printers": sorted(uniq.values(), key=lambda p: p["model"].lower())})


# the printer options PrusaSlicer keeps once per extruder (Preset.cpp, extruder options)
EXTRUDER_KEYS = """nozzle_diameter min_layer_height max_layer_height extruder_offset retract_length retract_lift retract_lift_above
retract_lift_below retract_speed deretract_speed retract_before_wipe retract_restart_extra retract_before_travel wipe wipe_extend
retract_layer_change retract_length_toolchange retract_restart_extra_toolchange extruder_colour default_filament_profile
nozzle_high_flow travel_ramping_lift travel_max_lift travel_slope travel_lift_before_obstacle""".split()
STRING_KEYS = {"filament_type", "filament_settings_id", "filament_notes", "start_filament_gcode", "end_filament_gcode", "filament_colour",
               "filament_ramming_parameters", "extruder_colour", "default_filament_profile"}


def in_colours(cfg, filament_keys, hexes):
    """
    The configuration of one extruder for a filament per colour. These printers have one nozzle, so a change of colour is
    a change of the filament by hand (M600) with a wipe tower, without the ramming and the unloading of an MMU; who has an
    MMU picks its printer preset in PrusaSlicer and the painted colours stay.
    """
    n = len(hexes)
    for k in [k for k in cfg if k in filament_keys or k in EXTRUDER_KEYS]:
        if k in ("filament_vendor",) or cfg[k] == "":
            continue
        cfg[k] = (";" if k in STRING_KEYS or cfg[k].startswith('"') else ",").join([cfg[k]] * n)
    zero = ",".join(["0"] * n)
    cfg.update({"filament_colour": ";".join(hexes), "extruder_colour": ";".join(hexes),
                "single_extruder_multi_material": "1", "wipe_tower": "1", # not before the first filament: the printer would ask for a change at the start of the print
                "toolchange_gcode": "{if previous_extruder >= 0}M600{endif}",
                "cooling_tube_retraction": "0", "cooling_tube_length": "0", "parking_pos_retraction": "0", "extra_loading_move": "0",
                "high_current_on_filament_swap": "0", "filament_cooling_moves": zero, "filament_load_time": zero, "filament_unload_time": zero,
                "filament_ramming_parameters": ";".join(['"0 0"'] * n)})


def write_painted(dst, V, F, filaments, runs=None):
    """
    One mesh with PrusaSlicer's own painting (slic3rpe:mmu_segmentation); every triangle names its filament. With `runs`
    ([from, to, filament], closed bodies that share layers) nothing is painted: PrusaSlicer's own settings of the model
    make every range a volume with its extruder.
    """
    from paint_tool import paint_code
    codes = {f: "" if runs else ' slic3rpe:mmu_segmentation="%s"' % paint_code(f) for f in set(filaments.tolist())}
    xml = ['<?xml version="1.0" encoding="UTF-8"?>\n<model unit="millimeter" xml:lang="en-US" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02" xmlns:slic3rpe="http://schemas.slic3r.org/3mf/2017/06">\n'
           '<metadata name="slic3rpe:Version3mf">1</metadata>\n<metadata name="slic3rpe:MmPaintingVersion">1</metadata>\n<resources>\n<object id="1" type="model">\n<mesh>\n<vertices>\n']
    xml.extend('<vertex x="%.9g" y="%.9g" z="%.9g"/>\n' % tuple(v) for v in V.tolist())
    xml.append("</vertices>\n<triangles>\n")
    xml.extend('<triangle v1="%d" v2="%d" v3="%d"%s/>\n' % (a, b, c, codes[f]) for (a, b, c), f in zip(F.tolist(), filaments.tolist()))
    xml.append('</triangles>\n</mesh>\n</object>\n</resources>\n<build>\n<item objectid="1"/>\n</build>\n</model>\n')
    with zipfile.ZipFile(dst, "w", zipfile.ZIP_DEFLATED, compresslevel=4) as z:
        z.writestr("[Content_Types].xml", '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                   '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/></Types>')
        z.writestr("_rels/.rels", '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                   '<Relationship Target="/3D/3dmodel.model" Id="rel0" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/></Relationships>')
        z.writestr("3D/3dmodel.model", "".join(xml))
        if runs:
            z.writestr("Metadata/Slic3r_PE_model.config", '<?xml version="1.0" encoding="UTF-8"?>\n<config>\n<object id="1" instances_count="1">\n<metadata type="object" key="name" value="model"/>\n<metadata type="object" key="extruder" value="%d"/>\n%s</object>\n</config>\n'
                       % (int(runs[0][2]), "".join('<volume firstid="%d" lastid="%d">\n<metadata type="volume" key="name" value="color_%d"/>\n<metadata type="volume" key="volume_type" value="ModelPart"/>\n<metadata type="volume" key="extruder" value="%d"/>\n</volume>\n'
                                                   % (int(a), int(b) - 1, i, int(f)) for i, (a, b, f) in enumerate(runs, 1))))


def project(path, printer, print_name, filament, stl, dst, overrides, colours=None):
    import numpy as np
    import trimesh
    b = Bundle(path)
    for kind, n in (("printer", printer), ("print", print_name), ("filament", filament)):
        if (kind, n) not in b.sections:
            fail("unknown preset: " + n)
    pc, rc, fc = b.flatten("printer", printer), b.flatten("print", print_name), b.flatten("filament", filament)
    cfg = {}
    for part in (pc, fc, rc):
        cfg.update({k: v for k, v in part.items() if k not in DROP_KEYS})
    cfg.update({"printer_settings_id": printer, "print_settings_id": print_name, "filament_settings_id": '"%s"' % filament})
    cfg.update({k: str(v) for k, v in (overrides or {}).items()})

    _, cx, cy = bed_of(pc)
    if colours:
        from paint_tool import by_ranges, read_stl, tower_spot, weld
        hexes = [str(h).upper() for h in colours["hexes"]]
        in_colours(cfg, set(fc) | {"filament_settings_id"}, hexes)
        tri = read_stl(stl)
        filaments = by_ranges(len(tri), colours["runs"])
        V, faces = weld(tri)
        lo, hi = V.min(axis=0), V.max(axis=0)
        size, _, _ = bed_of(pc)
        spot = tower_spot(hi - lo, [cx - size["x"] / 2.0, cy - size["y"] / 2.0, cx + size["x"] / 2.0, cy + size["y"] / 2.0], len(hexes), float(cfg.get("wipe_tower_width") or 60), float(cfg.get("wipe_tower_brim_width") or 2), 35.0)
        if spot:
            # the default place of the tower (180/140) lies in the way of a plate over the middle of the bed
            cfg.update({"wipe_tower_x": "%.2f" % spot[0][0], "wipe_tower_y": "%.2f" % spot[0][1], "wipe_tower_width": "%g" % spot[2]})
            cx, cy = cx + spot[1][0], cy + spot[1][1]
        write_painted(dst, V + np.array([cx - (lo[0] + hi[0]) / 2.0, cy - (lo[1] + hi[1]) / 2.0, -lo[2]]), faces, filaments, colours["runs"] if colours.get("bodies") else None)
    else:
        m = trimesh.load(stl, force="mesh")
        lo, hi = m.bounds
        m.apply_translation([cx - (lo[0] + hi[0]) / 2.0, cy - (lo[1] + hi[1]) / 2.0, -lo[2]])
        m.export(dst, file_type="3mf")
        faces = m.faces
    lines = ["; generated by PrusaSlicer 2.9.0 (matplace project)", ""] + ["; %s = %s" % (k, cfg[k]) for k in sorted(cfg)]
    with zipfile.ZipFile(dst, "a", zipfile.ZIP_DEFLATED) as z:
        z.writestr("Metadata/Slic3r_PE.config", "\n".join(lines) + "\n")
    out({"ok": True, "out": dst, "keys": len(cfg), "layer_height": cfg.get("layer_height"), "triangles": int(len(faces)), "np": np.__version__})


def main(argv):
    try:
        if len(argv) >= 3 and argv[1] == "catalog":
            catalog(argv[2])
        if len(argv) >= 9 and argv[1] == "project":
            project(argv[2], argv[3], argv[4], argv[5], argv[6], argv[7], json.loads(argv[8] or "{}"), json.loads(argv[9]) if len(argv) > 9 else None)
        fail("usage")
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        fail(e)


if __name__ == "__main__":
    main(sys.argv)
