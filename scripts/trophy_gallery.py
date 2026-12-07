"""
The ready-made figures of the trophy page (/tools/trophy, docs/AX.md §8), round 2: detailed models made ONCE by the 3D generator
the app itself uses (Tripo, text to model) and brought to a printable statuette by the app's own mesh pipeline. The results
(resources/trophy/<key>.stl + .png) are committed; the app only reads them. Supersedes engines/python/trophy_figures.py
(the figures of round 1, built of primitives), whose preview renderer is still used here.

    python scripts/trophy_gallery.py generate <key|all> [--work DIR]
        one text-to-model task per figure (30 credits: geometry only, detailed); the raw GLB is kept in the work folder
        (storage/app/trophy_gallery/<key>_<n>.glb, not in git) so the build below can be run again without the generator
    python scripts/trophy_gallery.py build <key> <raw.glb> [--turns 0-3] [--cut 0.02] [--grow MM] [--faces 60000] [--out DIR]
        raw GLB -> mesh_tool.py normalize (clean, solid: one closed body, mm, Z up) -> quarter turns about Z so the front
        looks to -Y -> the bottom cut flat (--cut = share of the height taken off) -> thinnest carrying place measured at
        80 mm of height (pet_kind.thinnest; under 2.5 mm the figure is grown, pet_kind.thicken, or --grow says how much)
        -> thinned to --faces triangles -> 100 mm high, on z = 0, centred -> STL + gold preview PNG; prints one JSON line
    python scripts/trophy_gallery.py check [--out DIR]
        the six files as they lie: watertight, one body, z0, triangles, thinnest at 80 mm
    python scripts/trophy_gallery.py sheet <out.png> [--out DIR]
        the six previews side by side

The key is read from the .env of the repo (TRIPO_API_KEY); it is never printed and never written anywhere.
"""
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ENGINE = os.path.join(ROOT, "engines", "python")
OUT = os.path.join(ROOT, "resources", "trophy")
WORK = os.path.join(ROOT, "storage", "app", "trophy_gallery")
HEIGHT = 100.0
CHECK_AT = 80.0          # the smallest trophy the page makes
SAFE_MM = 2.5            # the thinnest carrying place at that size
FACES = 60000

STYLE = ("Award trophy statuette, sculptural, cast in one solid piece of metal, chunky and sturdy, every part thick, "
         "no thin wires, no strings, no base, no plinth, no stand, no text. Single object, standing upright.")
FIGURE = " a stylised athletic bronze figure with strong thick arms and legs, smooth simplified face and hair, both feet or one foot firmly on the ground. "
PROMPTS = {
    "ball": "A football (soccer ball) trophy topper: one perfect sphere with clearly raised pentagon and hexagon panels and deep grooved seams between them. " + STYLE,
    "cup": "A classic winner's cup: a wide goblet bowl with a rolled rim, two thick ear-shaped handles, a short thick stem with a ring and a wide round foot; the bowl is filled solid. " + STYLE,
    "star": "A five-pointed star, thick and bevelled with a ridge from the centre to each point, rising from a short thick tapered column with a wide round foot. " + STYLE,
    "medal": "A big round medal held upright: a thick disc with a raised laurel wreath round the rim and a large raised number 1 in the middle, a thick folded ribbon above it, on a short thick neck with a wide round foot. " + STYLE,
    "runner": "A sprinter running at full stride, a stylised athletic bronze figure with strong thick arms and legs, smooth simplified face and hair, the rear foot firmly on the ground. " + STYLE,
    "football": "A football (soccer) player kicking a ball, the ball touching his foot," + FIGURE + STYLE,
    "hockey": "An ice hockey player in full gear and helmet skating with a very thick hockey stick held low in both hands, the blade of the stick on the ground," + FIGURE + STYLE,
    "hockey_goalie": "An ice hockey goalkeeper crouching in big leg pads, mask, blocker and catching glove, holding a very thick goalie stick whose blade rests on the ground," + FIGURE + STYLE,
    "golf": "A golfer at the end of the swing, the very thick golf club held over the shoulder close to the body," + FIGURE + STYLE,
    "minigolf": "A minigolf player bending over a short very thick putter, a ball on the ground at the putter's head," + FIGURE + STYLE,
    "tennis": "An adult tennis player serving, one arm up, holding a tennis racket whose head is one solid thick oval plate with only a shallow engraved grid on it (no holes, no strings) and a thick handle," + FIGURE + STYLE,
    "floorball": "A floorball player running with a very thick floorball stick held low in both hands, the blade on the ground beside a ball," + FIGURE + STYLE,
    "basketball": "A basketball player jumping to shoot, the ball in the raised hands, one foot still on the ground," + FIGURE + STYLE,
    "volleyball": "A volleyball player spiking, one arm raised high to hit the ball that touches the hand, one foot on the ground," + FIGURE + STYLE,
    # round 3 (7 Dec 2026, docs/AX.md §22): made by the picture route alone (trophy_variants.CONCEPTS["nohejbal_1"]); these words were never sent
    "nohejbal": "A nohejbal (Czech foot tennis) player kicking a football high with one foot, the ball touching the foot, the hands not touching the ball," + FIGURE + STYLE,
    "handball": "A handball player in a throwing pose, the arm with the ball drawn back, the other arm forward," + FIGURE + STYLE,
    "cyclist": "A racing cyclist riding a road bicycle, crouched over the handlebars, seen from the side: solid disc wheels with thick tyres, very thick frame tubes, no spokes, no cables, no chain; a stylised bronze sculpture with thick limbs. " + STYLE,
    "swimmer": "A swimmer on a starting block in the start dive pose, bent forward with the arms stretched down to the block, cap and goggles; the starting block is a solid thick block under the feet;" + FIGURE + STYLE,
    "skier": "A downhill skier in a low tuck on two thick wide skis, helmet and goggles, the very thick ski poles tucked tight under the arms along the body," + FIGURE + STYLE,
    "table_tennis": "A table tennis player in a low ready stance holding a thick paddle (a thick solid disc with a short thick handle) in front of the body," + FIGURE + STYLE,
    "darts": "A dartboard as a thick solid disc with clearly raised rings, segments and numbers ring, one very thick chunky dart stuck in the bullseye, the board standing upright on a short thick neck with a wide round foot. " + STYLE,
    "chess": "A chess knight piece: a horse head with a strong neck, mane and detailed face on a turned round collar and a wide round foot. " + STYLE,
    "fishing": "An angler standing and proudly holding a big carp in both arms against the chest, wearing a hat and a vest, no fishing rod, no line;" + FIGURE + STYLE,
    "bowling": "Ninepin bowling: a big bowling ball lying on the ground in front of three thick bowling pins that stand close together and touch each other and the ball. " + STYLE,
    "pool": "Pool billiards: a pyramid pile of big billiard balls stacked in three tiers (six, three and one on top, the top ball with the number 8), with two very thick short cues leaning against the pile, crossed, touching the balls along their whole length. Compact and upright. " + STYLE,
}


# round 2a had "bicycle" (a road bicycle alone); the owner replaced it with "cyclist" the same day (TrophyGallery::ALIASES)


def env(name, default=""):
    """A value of the repo's .env (never printed)."""
    value = os.environ.get(name, "")
    path = os.path.join(ROOT, ".env")
    if not value and os.path.isfile(path):
        with open(path, encoding="utf-8") as fh:
            for line in fh:
                if line.startswith(name + "="):
                    value = line.split("=", 1)[1].strip().strip('"').strip("'")
    return value or default


def api(method, path, body=None):
    key = env("TRIPO_API_KEY")
    if not key:
        raise SystemExit("TRIPO_API_KEY is not set in .env")
    req = urllib.request.Request(env("TRIPO_BASE_URL", "https://openapi.tripo3d.ai").rstrip("/") + path, method=method,
                                 data=json.dumps(body).encode() if body is not None else None,
                                 headers={"Authorization": "Bearer " + key, "Accept": "application/json", "Content-Type": "application/json", "User-Agent": "trophy-gallery/1"})
    try:
        with urllib.request.urlopen(req, timeout=90) as res:
            return json.loads(res.read().decode())
    except urllib.error.HTTPError as e:
        text = e.read().decode(errors="replace")[:300]
        raise SystemExit("Tripo HTTP %d: %s" % (e.code, text))


def attempts(work):
    path = os.path.join(work, "attempts.json")
    return json.load(open(path, encoding="utf-8")) if os.path.isfile(path) else []


def generate(keys, work, prompt=None):
    """The same request the app sends (App\\Engines\\Generator\\TripoGenerator::fromText): geometry only, detailed."""
    os.makedirs(work, exist_ok=True)
    log = attempts(work)
    tasks = {}
    for key in keys:
        n = 1 + sum(1 for a in log if a["key"] == key)
        if n > 3:
            print(key, "skipped: three attempts used")
            continue
        text = prompt or PROMPTS[key]
        made = api("POST", "/v3/generation/text-to-model", {
            "prompt": text[:1000], "model": env("TRIPO_MODEL", "v3.1-20260211"), "texture": False, "pbr": False, "export_uv": False, "geometry_quality": "detailed"})
        task = (made.get("data") or {}).get("task_id")
        if not task:
            raise SystemExit("no task for %s: %s" % (key, str(made.get("message"))[:200]))
        log.append({"key": key, "n": n, "task": task, "prompt": text, "at": time.strftime("%Y-%m-%d %H:%M:%S")})
        json.dump(log, open(os.path.join(work, "attempts.json"), "w", encoding="utf-8"), indent=1)
        tasks[key] = (task, n)
        print(key, "attempt", n, "started", flush=True)
    waiting = dict(tasks)
    started = time.time()
    while waiting and time.time() - started < 1500:
        time.sleep(8)
        for key, (task, n) in list(waiting.items()):
            try:
                d = api("GET", "/v3/tasks/" + task).get("data") or {}
            except SystemExit as e:        # a passing fault of the API: asked again
                print(key, "poll:", e, flush=True)
                continue
            status = d.get("status")
            if status in ("queued", "running"):
                continue
            del waiting[key]
            url = (d.get("output") or {}).get("model_url") or (d.get("output") or {}).get("base_model_url")
            if status != "success" or not url:
                print(key, "FAILED:", status, flush=True)
                continue
            path = os.path.join(work, "%s_%d.glb" % (key, n))
            urllib.request.urlretrieve(url, path)
            print(key, "done ->", path, os.path.getsize(path), "bytes", flush=True)
    for key in waiting:
        print(key, "TIMEOUT (task still running)")


def _engine():
    sys.path.insert(0, ENGINE)
    import mesh_tool
    import pet_kind
    import trophy_figures
    return mesh_tool, pet_kind, trophy_figures


def thin_at(m, pet_kind, at=CHECK_AT):
    """The thinnest carrying place when the figure is `at` mm high."""
    c = m.copy()
    c.apply_scale(at / float(c.extents[2]))
    return float(pet_kind.thinnest(c))


def build(key, raw, out, turns=0, cut=0.02, grow=None, faces=FACES, tilt=None, local=None):
    import numpy as np
    import trimesh
    mesh_tool, pet_kind, figures = _engine()
    os.makedirs(WORK, exist_ok=True)
    # the app's own pipeline: Y-up GLB -> mm, Z up, dust dropped, holes closed, one watertight body
    # (kept beside the raw file: another build of the same raw model starts from it)
    tmp = os.path.splitext(raw)[0] + ".normalized.stl"
    if not (os.path.isfile(tmp) and os.path.getmtime(tmp) >= os.path.getmtime(raw)):
        r = subprocess.run([sys.executable, os.path.join(ENGINE, "mesh_tool.py"), "normalize", raw, tmp, str(HEIGHT), "1", "clean,solid", "{}"], capture_output=True, text=True)
        rep = json.loads(r.stdout.strip().splitlines()[-1]) if r.stdout.strip() else {"ok": False, "error": r.stderr[-300:]}
        if not rep.get("ok") or not os.path.isfile(tmp):
            raise SystemExit("normalize failed: %s" % rep.get("error"))
    m = trimesh.load(tmp, force="mesh")
    note = {"key": key, "normalized_faces": len(m.faces)}
    if tilt:
        # a figure the generator handed over leaning: degrees about X and Y
        m.apply_transform(trimesh.transformations.rotation_matrix(np.radians(tilt[0]), [1, 0, 0]))
        m.apply_transform(trimesh.transformations.rotation_matrix(np.radians(tilt[1]), [0, 1, 0]))
    if turns:
        m.apply_transform(trimesh.transformations.rotation_matrix(np.pi / 2 * turns, [0, 0, 1]))
    if not m.is_watertight:
        raise SystemExit("not watertight after normalize")
    # the main body alone (a crumb beside it is no part of a statuette)
    parts = m.split(only_watertight=False)
    if len(parts) > 1:
        m = max(parts, key=lambda p: abs(float(p.volume)))
        note["dropped_bodies"] = len(parts) - 1
    thin = thin_at(m, pet_kind)
    note["thinnest_raw_mm_at_80"] = round(thin, 2)
    if grow is None and thin < SAFE_MM and local is None:
        # half the missing diameter all round, at the 100 mm the figure is worked at, and a little over
        grow = (SAFE_MM - thin) / 2 * (float(m.extents[2]) / CHECK_AT) + 0.25
    if grow:
        m, grown = pet_kind.thicken(m, HEIGHT, grow=float(grow))
        note["grown_mm"] = round(float(grow), 2)
    # a flat bottom: the lowest `cut` of the height goes
    lo, hi = m.bounds
    z = float(lo[2] + cut * (hi[2] - lo[2]))
    flat = mesh_tool.from_manifold(mesh_tool.as_manifold(m).trim_by_plane([0, 0, 1], z))
    if not (len(flat.faces) and flat.is_watertight):
        raise SystemExit("the bottom could not be cut flat")
    m = flat
    parts = m.split(only_watertight=False)
    if len(parts) > 1:
        m = max(parts, key=lambda p: abs(float(p.volume)))
    if len(m.faces) > faces:
        # the app's own thinning (decimate_tool.py: edge collapse checked for closedness and for the distance to the original)
        a, b = os.path.join(WORK, key + "_fine.stl"), os.path.join(WORK, key + "_thin.stl")
        m.export(a)
        r = subprocess.run([sys.executable, os.path.join(ENGINE, "decimate_tool.py"), a, b, str(int(faces)), "0.15", "0.8"], capture_output=True, text=True)
        d = json.loads(r.stdout.strip().splitlines()[-1]) if r.stdout.strip() else {"ok": False, "reason": r.stderr[-200:]}
        thinned = trimesh.load(b, force="mesh") if d.get("ok") and os.path.isfile(b) else None
        if thinned is None or not thinned.is_watertight or len(thinned.split(only_watertight=False)) != 1:
            # exact merging of near-flat triangles (manifold), looser step by step until the count is reached
            note["decimate"] = str(d.get("reason"))[:80]
            thinned = m
            for tol in (0.01, 0.02, 0.03, 0.05, 0.08, 0.12):
                thinned = mesh_tool.simplified(m, tol)
                if len(thinned.faces) <= faces * 1.5:
                    break
        else:
            note["deviation_mm"] = d.get("deviation_mm")
        for f in (a, b):
            if os.path.isfile(f):
                os.remove(f)
        if not thinned.is_watertight:
            raise SystemExit("not watertight after thinning")
        m = thinned
    if local is not None and grow is None:
        # only the thin parts are made up (trophy_variants.thin_parts, docs/AX.md §13): the rest keeps its detail. Done last,
        # on the mesh that is written, so that what is measured is what is delivered; a sleeve may reach under the bottom
        # (the measure fills its grid from random points and finds a part at the limit one time and not the next: three rounds)
        for _ in range(3):
            made, made_up = local(m)
            if not made_up.get("parts"):
                if thin_at(m, pet_kind) >= SAFE_MM:
                    break
                continue
            flat = mesh_tool.from_manifold(mesh_tool.as_manifold(made).trim_by_plane([0, 0, 1], float(m.bounds[0][2])))
            if not (len(flat.faces) and flat.is_watertight and len(flat.split(only_watertight=False)) == 1):
                note["thin_parts_failed"] = "not one closed body after the sleeves"
                break
            m = flat
            note.setdefault("thin_parts", []).append(made_up)
            if min(thin_at(m, pet_kind), thin_at(m, pet_kind)) >= SAFE_MM:
                break
    if len(m.faces) > 150000:
        raise SystemExit("more than 150 000 triangles after the sleeves: build again (the measure differs a little each time) or use --grow")
    m.apply_scale(HEIGHT / float(m.extents[2]))
    lo, hi = m.bounds
    m.apply_translation([-(lo[0] + hi[0]) / 2, -(lo[1] + hi[1]) / 2, -lo[2]])
    if m.volume < 0:
        m.invert()
    os.makedirs(out, exist_ok=True)
    m.export(os.path.join(out, key + ".stl"))
    figures.preview(m, os.path.join(out, key + ".png"))
    note.update(report(m, pet_kind))
    print(json.dumps(note))
    return note


def report(m, pet_kind):
    import numpy as np
    bottom = float(m.area_faces[(np.abs(m.triangles[:, :, 2]) < 0.02).all(axis=1)].sum())
    return {"watertight": bool(m.is_watertight), "bodies": len(m.split(only_watertight=False)), "faces": len(m.faces), "z0": round(float(m.bounds[0][2]), 3),
            "extents": [round(float(v), 1) for v in m.extents], "bottom_mm2": round(bottom, 1), "thinnest_mm_at_80": round(thin_at(m, pet_kind), 2)}


def check(out):
    import trimesh
    _, pet_kind, _ = _engine()
    for key in PROMPTS:
        if not os.path.isfile(os.path.join(out, key + ".stl")):
            print(key, "MISSING")
            continue
        m = trimesh.load(os.path.join(out, key + ".stl"), force="mesh")
        print(key, json.dumps(report(m, pet_kind)))


def sheet(path, out):
    from PIL import Image, ImageDraw
    keys = [k for k in PROMPTS if os.path.isfile(os.path.join(out, k + ".png"))]
    tiles = [Image.open(os.path.join(out, k + ".png")).convert("RGBA") for k in keys]
    w, h = tiles[0].size
    cols = 6
    rows = -(-len(tiles) // cols)
    img = Image.new("RGBA", (w * cols, (h + 24) * rows), (255, 255, 255, 255))
    d = ImageDraw.Draw(img)
    for i, (k, t) in enumerate(zip(keys, tiles)):
        x, y = (i % cols) * w, (i // cols) * (h + 24)
        img.alpha_composite(t, (x, y))
        d.text((x + 8, y + h + 4), k, fill=(20, 20, 20, 255))
    img.convert("RGB").save(path)
    print(path)


def main(argv):
    def opt(name, default=None, cast=str):
        return cast(argv[argv.index(name) + 1]) if name in argv else default
    out = opt("--out", OUT)
    work = opt("--work", WORK)
    if len(argv) >= 2 and argv[0] == "generate":
        keys = list(PROMPTS) if argv[1] == "all" else [k for k in argv[1].split(",") if k in PROMPTS]
        batch = opt("--batch", 5, int)       # so many tasks at a time (the generator's rate limit)
        for i in range(0, len(keys), batch):
            generate(keys[i:i + batch], work, opt("--prompt"))
    elif len(argv) >= 3 and argv[0] == "build" and argv[1] in PROMPTS:
        tilt = opt("--tilt")
        build(argv[1], argv[2], out, opt("--turns", 0, int), opt("--cut", 0.02, float), opt("--grow", None, float), opt("--faces", FACES, int), [float(v) for v in tilt.split(",")] if tilt else None)
    elif argv and argv[0] == "check":
        check(out)
    elif len(argv) >= 2 and argv[0] == "sheet":
        sheet(argv[1], out)
    else:
        print(__doc__)


if __name__ == "__main__":
    main(sys.argv[1:])
