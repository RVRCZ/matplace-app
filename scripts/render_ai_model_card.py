"""The picture of the "Tisk modelu z AI" card on the home page: a chat on a phone and the same part printed beside it.

Run: blender -b --factory-startup -P scripts/render_ai_model_card.py -- <output.png> [samples]
The -480.webp, -800.webp and -800.jpg in public/img/home/tools are made from the 1600 x 1066 output.
"""
import math
import sys

import bpy
from mathutils import Matrix, Vector

args = sys.argv[sys.argv.index("--") + 1:]
out, samples = args[0], int(args[1]) if len(args) > 1 else 128
bpy.ops.wm.read_factory_settings(use_empty=True)
scene = bpy.context.scene


def lin(h):
    c = [int(h[i:i + 2], 16) / 255 for i in (0, 2, 4)]
    return [x / 12.92 if x <= .04045 else ((x + .055) / 1.055) ** 2.4 for x in c] + [1]


def mat(name, color, rough=.5, emit=0.):
    m = bpy.data.materials.new(name)
    m.use_nodes = True
    b = m.node_tree.nodes["Principled BSDF"]
    b.inputs["Base Color"].default_value = lin(color)
    b.inputs["Roughness"].default_value = rough
    if emit:
        b.inputs["Emission Color"].default_value = lin(color)
        b.inputs["Emission Strength"].default_value = emit
    return m


def slab(name, w, h, depth, r, material, bevel=.0, holes=(), pts=None):
    """A flat shape in XY with rounded corners (one radius, or one of the upper and one of the lower pair; or the outline `pts`), extruded along Z, base at z = 0."""
    cu = bpy.data.curves.new(name, "CURVE")
    cu.dimensions, cu.fill_mode = "2D", "BOTH"
    if pts is None:
        pts = []
        top, low = r if isinstance(r, tuple) else (r, r)
        for sx, sy, r, a0 in ((1, 1, top, 0), (-1, 1, top, 90), (-1, -1, low, 180), (1, -1, low, 270)):
            cx, cy = sx * (w / 2 - r), sy * (h / 2 - r)
            pts += [(cx + r * math.cos(math.radians(a0 + t * 7.5)), cy + r * math.sin(math.radians(a0 + t * 7.5))) for t in range(13)]
    loops = [pts] + [[(x + hr * math.cos(math.tau * t / 64), y + hr * math.sin(math.tau * t / 64)) for t in range(64)] for x, y, hr in holes]
    for loop in loops:
        s = cu.splines.new("POLY")
        s.points.add(len(loop) - 1)
        for p, (x, y) in zip(s.points, loop):
            p.co = (x, y, 0, 1)
        s.use_cyclic_u = True
    cu.extrude, cu.bevel_depth, cu.bevel_resolution = depth / 2 - bevel, bevel, 4
    cu.offset = -bevel
    o = bpy.data.objects.new(name, cu)
    o.data.materials.append(material)
    scene.collection.objects.link(o)
    o.location.z = depth / 2
    return o


def group(objs, matrix):
    bpy.context.view_layer.update()
    for o in objs:
        o.matrix_world = matrix @ o.matrix_world


def flatten(objs, matrix):
    """The same with the matrix put into the mesh: a turned and then flattened shape is skewed, which no object matrix holds."""
    bpy.context.view_layer.update()
    flat = []
    for o in objs:
        mesh = bpy.data.meshes.new_from_object(o.evaluated_get(bpy.context.evaluated_depsgraph_get()))
        mesh.transform(matrix @ o.matrix_world)
        flat.append(bpy.data.objects.new(o.name, mesh))
        scene.collection.objects.link(flat[-1])
    for o in objs:
        bpy.data.objects.remove(o)
    return flat


def bracket(material):
    """The part of the story: an angle bracket with holes and a rib, 4 wide, 3.4 deep, 4 high."""
    base = slab("base", 4, 3.4, .5, (.07, .45), material, .06, holes=[(-1.15, -.55, .36), (1.15, -.55, .36)])
    wall = slab("wall", 3.98, 4, .5, (.45, .07), material, .06, holes=[(-1.15, .85, .36), (1.15, .85, .36)])
    group([wall], Matrix.Translation((0, 1.69, 2)) @ Matrix.Rotation(math.pi / 2, 4, "X"))
    rib = slab("rib", 0, 0, .5, 0, material, .05, pts=[(0, 0), (2.3, 0), (0, 2.7)])
    group([rib], Matrix.Translation((.25, 1.3, .4)) @ Matrix(((0, 0, -1, 0), (-1, 0, 0, 0), (0, 1, 0, 0), (0, 0, 0, 1))))
    return [base, wall, rib]


table, wallm = mat("table", "D9A47C", .6), mat("back", "1F4A52", .8)
body, screen = mat("body", "20262B", .3), mat("screen", "F6F3EC", .5, .25)
mine, line, light = mat("mine", "2F7F7B", .5, .15), mat("line", "C9C3B6", .6, .1), mat("bubble", "FFFFFF", .5, .3)
orange = mat("orange", "F26A1B", .42)

bpy.ops.mesh.primitive_plane_add(size=80)
bpy.context.object.data.materials.append(table)
bpy.ops.mesh.primitive_plane_add(size=80, location=(0, 9, 0), rotation=(math.pi / 2, 0, 0))
bpy.context.object.data.materials.append(wallm)

# the phone: built flat, then stood up leaning back
phone = [slab("phone", 5.2, 9.4, .45, .75, body, .12)]
def on(z, o, x, y):
    o.location = (x, y, o.location.z + z)
    phone.append(o)
on(.44, slab("screen", 4.8, 9.0, .03, .58, screen), 0, 0)
on(.46, slab("ask", 3.1, 1.25, .1, .4, mine, .03), .6, 3.2)
on(.55, slab("a1", 2.3, .2, .03, .09, light), .6, 3.42)
on(.55, slab("a2", 1.5, .2, .03, .09, light), .2, 2.98)
on(.46, slab("answer", 3.9, 4.3, .1, .4, light, .03), -.25, -.05)
on(.55, slab("b1", 3.0, .2, .03, .09, line), -.45, 1.65)
on(.55, slab("b2", 2.2, .2, .03, .09, line), -.85, 1.25)
on(.46, slab("field", 4.2, .8, .08, .38, light, .03), 0, -3.75)
on(.53, slab("send", .56, .56, .05, .27, orange), 1.7, -3.75)
mini = bracket(orange)
view = Matrix.Rotation(math.radians(-62), 4, "X") @ Matrix.Rotation(math.radians(-32), 4, "Z")
mini = flatten(mini, Matrix.Translation((-.25, -.72, .8)) @ Matrix.Diagonal((1, 1, .08, 1)) @ Matrix.Scale(.56, 4) @ view @ Matrix.Translation((0, 0, -1.6)))
phone += mini
group(phone, Matrix.Translation((-3.3, 2.2, 4.62)) @ Matrix.Rotation(math.radians(12), 4, "Z") @ Matrix.Rotation(math.radians(78), 4, "X"))

group(bracket(orange), Matrix.Translation((3.2, .3, 0)) @ Matrix.Rotation(math.radians(-32), 4, "Z") @ Matrix.Scale(1.18, 4))


def area(loc, target, size, power, color="FFFFFF"):
    l = bpy.data.lights.new("l", "AREA")
    l.size, l.energy, l.color = size, power, lin(color)[:3]
    o = bpy.data.objects.new("l", l)
    o.location = loc
    o.rotation_euler = (Vector(target) - Vector(loc)).to_track_quat("-Z", "Y").to_euler()
    scene.collection.objects.link(o)


area((-8, -9, 13), (0, 0, 2), 6, 1900, "FFF1E0")
area((11, -7, 9), (1, 0, 2), 8, 500, "E8F2FF")
w = bpy.data.worlds.new("w")
w.use_nodes = True
w.node_tree.nodes["Background"].inputs[0].default_value = lin("EFE9E0")
w.node_tree.nodes["Background"].inputs[1].default_value = .35
scene.world = w

cam = bpy.data.objects.new("cam", bpy.data.cameras.new("cam"))
cam.data.lens = 52
cam.location = (.6, -24, 9.6)
cam.rotation_euler = (Vector((0, 1, 4.35)) - cam.location).to_track_quat("-Z", "Y").to_euler()
scene.collection.objects.link(cam)
scene.camera = cam
scene.render.engine = "CYCLES"
scene.cycles.samples, scene.cycles.use_denoising = samples, True
scene.render.resolution_x, scene.render.resolution_y = 1600, 1066
scene.render.resolution_percentage = 100 if samples > 40 else 50
scene.view_settings.view_transform = "Standard"
scene.render.filepath = out
bpy.ops.render.render(write_still=True)
