"""
How wide a line of a plaque is when it is set in the font of the models (shape2d.text, Montserrat at its boldest), so that the trophy
page can say at once whether a name fits (docs/AX.md). One call measures many lines:

    python text_fit.py <font.ttf> <cap_mm> <json list of lines>

Answers one line of JSON: {"ok": true, "widths": [mm, ...], "missing": [chars]} - the width of each line at the capital height asked for.
"""
import json
import sys

import manifold3d as M

import shape2d as S


def main(font, cap, lines):
    widths, missing = [], set()
    for line in lines:
        line = str(line).strip()
        if not line:
            widths.append(0.0)
            continue
        cs, info = S.text(M, [line], font, float(cap))
        widths.append(round(float(S.size(cs)[0]), 2))
        missing.update(info.get("missing_chars", []))
    return {"ok": True, "widths": widths, "missing": sorted(missing)}


if __name__ == "__main__":
    try:
        print(json.dumps(main(sys.argv[1], sys.argv[2], json.loads(sys.argv[3]))))
    except Exception as e:  # noqa: BLE001 - the caller falls back to its estimate
        print(json.dumps({"ok": False, "error": str(e)[:200]}))
