"""
Which side of a generated statuette is its front, and what it looks like from all sides (docs/X.md §10).

A model made of a picture looks where the camera of that picture stood, but the generator hands it over at any turn
about the upright axis (Tripo: usually facing +X). The figure is drawn from 24 sides and each drawing is laid over the
picture the model was made of (the subject on a plain background): the side whose outline, and whose colours when the
model has them, fit best is the front. The page, the order and the name plate then show that side.

    python front_tool.py front <mesh> <picture> <sheet.png> '<json>'
        json: {"yup": true,           GLB: Y up; an STL is Z up already
               "prior": 0,            where the generator's models usually look (degrees from +X, counter-clockwise), or null
               "light": "<path>"}     a thinned copy of the mesh with its texture, used when it is there
        -> {"ok": true, "azimuth": 0-359 (where the camera of the picture stood), "turn_deg": the turn about Z that brings
            that side to -Y (the front of our models), "matched": false when the picture gave no usable outline (the prior
            is then the answer), "score", "prior_score", "colour": the model had colours, "sheet": the eight views drawn (SHEET_VIEWS)}

    python front_tool.py sheet <mesh> <sheet.png> '<json>'      json as above plus "turn_deg": the eight views only
    python front_tool.py picture <mesh> <out.png> '<json>'      one view on white, the camera at "azimuth" (tests, trials)

One JSON object on stdout, like the other tools.
"""
import json
import os
import sys

STEP = 15                   # degrees between the sides tried
ROWS = 96                   # the height the outlines are compared at
PRIOR_BONUS = 0.05          # how much a side at the generator's usual front is preferred (falls to nothing 45 degrees away)
COLOUR_WEIGHT = 0.35        # the colours beside the outline
COLOUR_MAX_BYTES = int(os.environ.get("MP_FRONT_COLOUR_MAX_MB", "40")) * 1024 * 1024     # a bigger file is read without its texture (memory: two million triangles)


def out(d):
    print(json.dumps(d))
    sys.exit(0)


def fail(msg):
    print(json.dumps({"ok": False, "error": str(msg)[:300]}))
    sys.exit(0)


def load_points(path, yup, n=260000, light=None):
    """Points of the surface with their normals and, when the model has them, colours. Z up."""
    import numpy as np
    import trimesh
    src = light if light and os.path.isfile(light) else path
    is_gltf = src.lower().endswith((".glb", ".gltf"))
    coloured = is_gltf and os.path.getsize(src) <= COLOUR_MAX_BYTES
    pts, nor, col = [], [], []
    if coloured:
        try:
            scene = trimesh.load(src, process=False)
            meshes = scene.dump() if isinstance(scene, trimesh.Scene) else [scene]
            meshes = [g for g in meshes if isinstance(g, trimesh.Trimesh) and len(g.faces)]
            area = sum(float(g.area) for g in meshes) or 1.0
            for g in meshes:
                k = max(2000, int(n * float(g.area) / area))
                p, fi = trimesh.sample.sample_surface(g, k)
                pts.append(np.asarray(p))
                nor.append(g.face_normals[fi])
                col.append(colours_of(g, np.asarray(p), fi))
            if any(c is None for c in col):
                col = None
        except Exception:  # noqa: BLE001 - the outline alone is enough
            pts, nor, col, coloured = [], [], [], False
    if not pts:
        m = trimesh.load(src, force="mesh", **({"skip_materials": True} if is_gltf else {}))
        if isinstance(m, trimesh.Scene):
            m = trimesh.util.concatenate(list(m.geometry.values()))
        if m.is_empty or len(m.faces) == 0:
            raise ValueError("mesh has no faces")
        p, fi = trimesh.sample.sample_surface(m, n)
        pts, nor, col = [np.asarray(p)], [m.face_normals[fi]], None
    P, N = np.vstack(pts), np.vstack(nor)
    C = np.vstack(col) if col else None
    if yup:
        R = np.array([[1.0, 0, 0], [0, 0, -1.0], [0, 1.0, 0]])     # +90 degrees about X, as mesh_tool normalize does
        P, N = P @ R.T, N @ R.T
    return P, N, C


def colours_of(g, p, fi):
    """The colour of every sampled point: from the texture by its UV, from vertex colours, or the material's one colour."""
    import numpy as np
    import trimesh
    vis = g.visual
    try:
        if getattr(vis, "kind", None) == "texture" and vis.uv is not None:
            mat = vis.material
            img = getattr(mat, "baseColorTexture", None) or getattr(mat, "image", None)
            if img is not None:
                if max(img.size) > 2048:
                    img = img.resize((min(2048, img.size[0]), min(2048, img.size[1])))
                tex = np.asarray(img.convert("RGB"))
                bary = trimesh.triangles.points_to_barycentric(g.triangles[fi], p)
                uv = (np.asarray(vis.uv)[g.faces[fi]] * bary[:, :, None]).sum(axis=1)
                u = np.clip((uv[:, 0] % 1.0) * (tex.shape[1] - 1), 0, tex.shape[1] - 1).astype(int)
                v = np.clip((1.0 - (uv[:, 1] % 1.0)) * (tex.shape[0] - 1), 0, tex.shape[0] - 1).astype(int)
                return tex[v, u].astype(np.float32)
            factor = getattr(mat, "baseColorFactor", None)
            if factor is not None:
                c = np.asarray(factor, dtype=np.float32)[:3]
                return np.tile(c * (255.0 if c.max() <= 1.0 else 1.0), (len(p), 1))
        if getattr(vis, "kind", None) == "vertex":
            vc = np.asarray(vis.vertex_colors)[:, :3].astype(np.float32)
            bary = trimesh.triangles.points_to_barycentric(g.triangles[fi], p)
            return (vc[g.faces[fi]] * bary[:, :, None]).sum(axis=1)
    except Exception:  # noqa: BLE001
        return None
    return None


def view(P, N, C, azimuth, size, elev=0.0, tidy=False):
    """
    The figure seen by a camera standing at `azimuth` (degrees from +X, counter-clockwise, seen from above) and looking at it
    level: the nearest point of every pixel. Returns (seen mask, colour or shade image), both size x size, the figure fitted.
    """
    import numpy as np
    a, e = np.radians(270.0 - azimuth), np.radians(elev)
    rz = np.array([[np.cos(a), -np.sin(a), 0], [np.sin(a), np.cos(a), 0], [0, 0, 1]])
    rx = np.array([[1, 0, 0], [0, np.cos(e), -np.sin(e)], [0, np.sin(e), np.cos(e)]])
    r = rx @ rz
    p, q = P @ r.T, N @ r.T
    c = (p.min(0) + p.max(0)) / 2
    span = max(p[:, 0].max() - p[:, 0].min(), p[:, 2].max() - p[:, 2].min()) * 1.04
    ix = np.clip((((p[:, 0] - c[0]) / span + 0.5) * (size - 1)).round().astype(int), 0, size - 1)
    iy = np.clip(((0.5 - (p[:, 2] - c[2]) / span) * (size - 1)).round().astype(int), 0, size - 1)
    pix = iy * size + ix
    order = np.lexsort((p[:, 1], pix))
    sel = order[np.r_[True, pix[order][1:] != pix[order][:-1]]]
    seen = np.zeros(size * size, dtype=bool)
    seen[pix[sel]] = True
    light = np.array([-0.45, -0.75, 0.5])
    light /= np.linalg.norm(light)
    tone = np.clip(q[sel] @ light, 0, 1) * 0.55 + 0.45
    img = np.zeros((size * size, 3), dtype=np.float32)
    if C is not None:
        img[pix[sel]] = C[sel] * (0.75 + 0.25 * tone[:, None])
    else:
        img[pix[sel]] = tone[:, None] * np.array([205.0, 205.0, 210.0])[None, :]
    seen, img = seen.reshape(size, size), img.reshape(size, size, 3)
    if tidy:
        # a pixel no point of the near surface fell into shows the far side through a pinhole: it takes its nearer neighbour
        depth = np.full(size * size, np.inf)
        depth[pix[sel]] = p[sel, 1]
        depth = depth.reshape(size, size)
        gap = span / size * 4
        for _ in range(2):
            best_d, best_i = depth.copy(), img.copy()
            for dy in (-1, 0, 1):
                for dx in (-1, 0, 1):
                    nd, ni = np.roll(depth, (dy, dx), (0, 1)), np.roll(img, (dy, dx), (0, 1))
                    take = nd < best_d - gap
                    best_d[take], best_i[take] = nd[take], ni[take]
            was = np.isfinite(depth)
            depth, img = np.where(was, best_d, depth), np.where(was[:, :, None], best_i, img)
    return seen, img


def closed(mask, it=1):
    from scipy import ndimage
    return ndimage.binary_fill_holes(ndimage.binary_closing(mask, iterations=it, border_value=0))


def picture_mask(path, side=256):
    """
    The subject of a picture taken on a plain background: (mask, rgb), or (None, rgb) when the edge of the picture is not one
    plain colour (a photo as it was sent) or the subject cannot be told from it.
    """
    import numpy as np
    from PIL import Image
    from scipy import ndimage
    im = Image.open(path)
    alpha = None
    if im.mode in ("RGBA", "LA"):
        alpha = np.asarray(im.convert("RGBA").resize(_fit(im.size, side)))[:, :, 3]
    rgb = np.asarray(im.convert("RGB").resize(_fit(im.size, side))).astype(np.float32)
    h, w = rgb.shape[:2]
    if alpha is not None and (alpha < 128).mean() > 0.03:
        mask = alpha >= 128
    else:
        b = max(2, min(h, w) // 40)
        edge = np.concatenate([rgb[:b].reshape(-1, 3), rgb[-b:].reshape(-1, 3), rgb[:, :b].reshape(-1, 3), rgb[:, -b:].reshape(-1, 3)])
        bg = np.median(edge, axis=0)
        # a plain background: nearly all of the edge is the same colour (a soft shadow or the subject touching the edge is allowed)
        if (np.abs(edge - bg).max(axis=1) < 22).mean() < 0.8:
            return None, rgb
        mask = np.abs(rgb - bg).max(axis=2) > 20
    mask = ndimage.binary_opening(mask, iterations=1)
    mask = closed(mask, 2)
    lab, k = ndimage.label(mask)
    if k == 0:
        return None, rgb
    sizes = ndimage.sum(mask, lab, range(1, k + 1))
    keep = [i + 1 for i, s in enumerate(sizes) if s >= 0.04 * sizes.max()]
    mask = np.isin(lab, keep)
    share = float(mask.mean())
    if share < 0.03 or share > 0.92:
        return None, rgb
    return mask, rgb


def _fit(size, side):
    w, h = size
    k = side / float(max(w, h))
    return max(8, int(round(w * k))), max(8, int(round(h * k)))


def boxed(mask, img=None, rows=ROWS):
    """The outline cut to its own box and scaled to `rows` of height (its width as it comes, at most three times that)."""
    import numpy as np
    from PIL import Image
    ys, xs = np.nonzero(mask)
    if len(ys) < 8:
        return None, None
    y0, y1, x0, x1 = ys.min(), ys.max() + 1, xs.min(), xs.max() + 1
    cols = int(max(4, min(rows * 3, round((x1 - x0) * rows / float(y1 - y0)))))
    m = np.asarray(Image.fromarray((mask[y0:y1, x0:x1] * 255).astype(np.uint8)).resize((cols, rows), Image.BILINEAR)) > 127
    g = None
    if img is not None:
        g = np.asarray(Image.fromarray(np.clip(img[y0:y1, x0:x1], 0, 255).astype(np.uint8)).resize((cols, rows), Image.BILINEAR)).astype(np.float32)
    return m, g


def centred(a, cols):
    import numpy as np
    pad = cols - a.shape[1]
    left = pad // 2
    widths = [(0, 0), (left, pad - left)] + ([(0, 0)] if a.ndim == 3 else [])
    return np.pad(a, widths)


def likeness(pm, pg, vm, vg):
    """How well a drawn side fits the picture: the overlap of the two outlines, and the agreement of their light and dark."""
    import numpy as np
    cols = max(pm.shape[1], vm.shape[1])
    a, b = centred(pm, cols), centred(vm, cols)
    inter = a & b
    union = (a | b).sum()
    iou = float(inter.sum()) / float(union) if union else 0.0
    ncc = None
    if pg is not None and vg is not None and inter.sum() > 200:
        x = centred(pg, cols).mean(axis=2)[inter]
        y = centred(vg, cols).mean(axis=2)[inter]
        x, y = x - x.mean(), y - y.mean()
        d = float(np.sqrt((x * x).sum() * (y * y).sum()))
        ncc = float((x * y).sum() / d) if d > 1e-6 else 0.0
    return iou, ncc


def angle_between(a, b):
    return abs((a - b + 180.0) % 360.0 - 180.0)


def find_front(P, N, C, picture, prior):
    import numpy as np
    from scipy import ndimage
    mask, rgb = picture_mask(picture)
    note = {"matched": False, "colour": C is not None}
    if mask is None:
        return (float(prior) if prior is not None else None), note
    pm, pg = boxed(mask, rgb)
    if pm is None:
        return (float(prior) if prior is not None else None), note
    if C is not None:
        pg = ndimage.gaussian_filter(pg, sigma=(2, 2, 0))
    idx = np.random.default_rng(7).choice(len(P), size=min(len(P), 140000), replace=False)
    p, n, c = P[idx], N[idx], (C[idx] if C is not None else None)
    scores = {}
    for az in range(0, 360, STEP):
        best = -1.0
        for elev in (0.0, 12.0):
            seen, img = view(p, n, c, az, 160, elev)
            vm, vg = boxed(closed(seen, 1), img if c is not None else None)
            if vm is None:
                continue
            if vg is not None:
                vg = ndimage.gaussian_filter(vg, sigma=(2, 2, 0))
            iou, ncc = likeness(pm, pg if c is not None else None, vm, vg)
            best = max(best, iou + (COLOUR_WEIGHT * ncc if ncc is not None else 0.0))
        scores[az] = best
    ranked = sorted(scores, key=lambda az: scores[az] + (PRIOR_BONUS * max(0.0, 1.0 - angle_between(az, prior) / 45.0) if prior is not None else 0.0), reverse=True)
    top = ranked[0]
    note.update({"matched": True, "score": round(scores[top], 4), "mask_share": round(float(mask.mean()), 3),
                 "scores": {str(az): round(s, 3) for az, s in scores.items()}})
    if prior is not None:
        near = min(scores, key=lambda az: angle_between(az, prior))
        note["prior_score"] = round(scores[near], 4)
    return float(top), note


# The views of the sheet: name, quarter turns from the front, height of the camera (degrees above level). The first row
# is the four sides nearly level; the second looks down from above and from behind above, where a second tail lying on
# the ground, a leg hanging in the air behind a lying animal or a loose piece beside the body show (16 Dec 2026: two
# whippets with two tails each passed the four level views; their tails lay flat, hidden behind the body).
SHEET_VIEWS = (("1 FRONT", 0, 8.0), ("2 SIDE", 1, 8.0), ("3 BACK", 2, 8.0), ("4 SIDE", 3, 8.0),
               ("5 FROM ABOVE", 0, 80.0), ("6 BACK, FROM ABOVE", 2, 40.0), ("7 SIDE, FROM ABOVE", 1, 40.0), ("8 SIDE, FROM ABOVE", 3, 40.0))


def sheet(P, N, C, turn_deg, path, tile=420):
    """
    The figure on white, each view with its number: the four sides in the first row (front, the figure's right side as
    the viewer sees it on the right, back, left) and the same figure seen from above in the second (SHEET_VIEWS).
    """
    import numpy as np
    from PIL import Image, ImageDraw
    front_az = (270.0 - turn_deg) % 360.0
    tiles = []
    for name, quarter, elev in SHEET_VIEWS:
        seen, img = view(P, N, C, (front_az + 90.0 * quarter) % 360.0, tile, elev, tidy=True)
        rgb = np.full((tile, tile, 3), 255, dtype=np.uint8)
        rgb[seen] = np.clip(img[seen], 0, 255).astype(np.uint8)
        # pinholes between the points take the colour of a neighbour
        holes = closed(seen, 1) & ~seen
        if holes.any():
            from scipy import ndimage
            near = ndimage.distance_transform_edt(~seen, return_distances=False, return_indices=True)
            rgb[holes] = rgb[near[0][holes], near[1][holes]]
        t = Image.fromarray(rgb)
        ImageDraw.Draw(t).text((8, 6), name, fill=(0, 0, 0))
        tiles.append(t)
    img = Image.new("RGB", (tile * 4, tile * 2), (255, 255, 255))
    for k, t in enumerate(tiles):
        img.paste(t, ((k % 4) * tile, (k // 4) * tile))
    os.makedirs(os.path.dirname(os.path.abspath(path)), exist_ok=True)
    img.save(path)
    return path


def main(argv):
    if len(argv) < 2:
        fail("usage")
    cmd = argv[1]
    try:
        if cmd == "front":
            mesh, picture, sheet_path = argv[2], argv[3], argv[4]
            opt = json.loads(argv[5]) if len(argv) > 5 and argv[5] else {}
            prior = opt.get("prior")
            P, N, C = load_points(mesh, bool(opt.get("yup")), n=500000, light=opt.get("light"))
            az, note = find_front(P, N, C, picture, float(prior) if prior is not None else None)
            turn = None if az is None else round((270.0 - az) % 360.0, 1)
            res = {"ok": True, "azimuth": None if az is None else round(az % 360.0, 1), "turn_deg": turn}
            res.update(note)
            if sheet_path and sheet_path != "-":
                res["sheet"] = sheet(P, N, C, turn or 0.0, sheet_path)
            out(res)
        if cmd == "sheet":
            opt = json.loads(argv[4]) if len(argv) > 4 and argv[4] else {}
            P, N, C = load_points(argv[2], bool(opt.get("yup")), n=500000, light=opt.get("light"))
            out({"ok": True, "sheet": sheet(P, N, C, float(opt.get("turn_deg") or 0.0), argv[3], int(opt.get("tile") or 420))})
        if cmd == "picture":
            import numpy as np
            from PIL import Image
            opt = json.loads(argv[4]) if len(argv) > 4 and argv[4] else {}
            P, N, C = load_points(argv[2], bool(opt.get("yup")), n=400000)
            size = int(opt.get("size") or 420)
            seen, img = view(P, N, C, float(opt.get("azimuth") or 0.0), size, float(opt.get("elev") or 0.0), tidy=True)
            rgb = np.full((size, size, 3), 255, dtype=np.uint8)
            rgb[seen] = np.clip(img[seen] * 0.6, 0, 255).astype(np.uint8)
            Image.fromarray(rgb).save(argv[3])
            out({"ok": True, "picture": argv[3]})
        fail("unknown command " + cmd)
    except SystemExit:
        raise
    except Exception as e:  # noqa: BLE001
        fail(e)


if __name__ == "__main__":
    main(sys.argv)
