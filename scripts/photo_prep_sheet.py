"""
A contact sheet of a trial of the photo preparation (scripts/photo_prep_trial.php, docs/X.md §10): one row a route,
photo -> clean picture -> the printable model from its front, its side and its back (the front is what the page and
the order show first).

    python scripts/photo_prep_sheet.py <out.png> <label>=<trial dir> [<label>=<trial dir> ...]
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "engines", "python"))
import front_tool  # noqa: E402

CELL = 420


def fitted(path):
    from PIL import Image
    cell = Image.new("RGB", (CELL, CELL), (255, 255, 255))
    if path and os.path.isfile(path):
        im = Image.open(path).convert("RGB")
        im.thumbnail((CELL - 12, CELL - 12))
        cell.paste(im, ((CELL - im.size[0]) // 2, (CELL - im.size[1]) // 2))
    return cell


def views(stl):
    """Front (what the viewer shows first: the model seen from -Y), the side on the viewer's right, the back."""
    import numpy as np
    from PIL import Image
    P, N, C = front_tool.load_points(stl, False, n=700000)
    cells = []
    for az in (270.0, 0.0, 90.0):
        seen, img = front_tool.view(P, N, C, az, CELL, 8.0, tidy=True)
        rgb = np.full((CELL, CELL, 3), 255, dtype=np.uint8)
        rgb[seen] = np.clip(img[seen], 0, 255).astype(np.uint8)
        cells.append(Image.fromarray(rgb))
    return cells


def main(argv):
    from PIL import Image, ImageDraw
    out, rows = argv[1], [a.split("=", 1) for a in argv[2:]]
    heads = ["photo", "picture sent to the generator", "model: front (shown first)", "model: side", "model: back"]
    sheet = Image.new("RGB", (CELL * 5, (CELL + 26) * len(rows) + 22), (255, 255, 255))
    d = ImageDraw.Draw(sheet)
    for k, h in enumerate(heads):
        d.text((k * CELL + 8, 4), h, fill=(0, 0, 0))
    for r, (label, folder) in enumerate(rows):
        y = 22 + r * (CELL + 26)
        d.text((8, y + 4), label, fill=(160, 0, 0))
        clean = os.path.join(folder, "clean.png")
        cells = [fitted(os.path.join(folder, "photo.jpg")), fitted(clean if os.path.isfile(clean) else os.path.join(folder, "photo.jpg"))]
        stl = os.path.join(folder, "model.stl")
        cells += views(stl) if os.path.isfile(stl) else [fitted(None)] * 3
        for k, c in enumerate(cells):
            sheet.paste(c, (k * CELL, y + 22))
    os.makedirs(os.path.dirname(os.path.abspath(out)), exist_ok=True)
    sheet.save(out)
    print(out)


if __name__ == "__main__":
    main(sys.argv)
