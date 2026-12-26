<?php

namespace App\Domain\Tools;

use App\Domain\Farm\Palette;
use App\Engines\Exceptions\EngineException;
use App\Engines\Repair\PythonTool;
use App\Jobs\ProcessModelFile;
use App\Models\AnonymousSession;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Made-to-measure products from a handful of numbers: organizer, box with a lid and openings, phone stand, cable holder.
 * Exact solids from engines/python/param_tool.py. Limits live here (web layer) and again in the tool itself.
 */
final class ParametricGenerator
{
    /**
     * Things cut out of a picture or a name (engines/python/shape_kinds.py): pendant, earrings, Christmas ornament, fridge
     * magnet, coaster. Each is a kind of its own (its own page, limits and stored designs) built by the one builder;
     * what they share is written once here and the kinds only say where they differ.
     */
    public const FAMILY = ['charm' => 'shape', 'keychain' => 'shape', 'earrings' => 'shape', 'ornament' => 'shape', 'magnet' => 'shape', 'coaster' => 'shape', 'gingerbread' => 'shape', 'name_letter' => 'shape', 'cookie' => 'shape', 'topper' => 'shape', 'tray' => 'shape', 'badge' => 'shape', 'medallion' => 'shape', 'photo_organizer' => 'shape', 'bag_charm' => 'shape', 'straw' => 'shape', 'opener' => 'shape', 'qr_keychain' => 'shape'];

    private const SHAPE_FIELDS = [
        'width' => [20, 120, 45, 1], 'thickness' => [2, 6, 3, 0.2], 'frame' => [0, 3, 1.2, 0.1],
        // the picture: how many colours, how much of the background goes, how smooth the edges are, the photo's own sliders
        'colors_n' => [1, 8, 4, 1], 'bg_strength' => [0, 100, 30, 1], 'smooth' => [0, 1, 0.3, 0.05], 'contrast' => [50, 150, 100, 1], 'brightness' => [50, 150, 100, 1], 'saturation' => [0, 200, 100, 1],
        // every colour lies this much higher than the one under it: whole 0.2 mm layers, so a colour ends where a layer ends
        'relief' => [0.4, 1.2, 0.6, 0.2],
    ];

    private const SHAPE_EYELET = ['eye_pos' => [0, 100, 0, 0.5], 'eye_hole' => [2, 6, 3, 0.5], 'eye_wall' => [1.5, 3, 2, 0.1]];

    /** papel picado has steps of its own (SECTIONS): the photo and how it is read, the frame, where the portrait lies; a step shows them in the order they are written here */
    private const PAPEL_PLACE = ['darkness' => 'input', 'detail' => 'input', 'soften' => 'input', 'trim' => 'input', 'isolate' => 'input', 'invert' => 'input',
        'border' => 'frame', 'density' => 'frame', 'border_mm' => 'frame', 'scallop' => 'frame', 'scallop_edge' => 'frame', 'string_holes' => 'frame', 'backdrop' => 'frame',
        'portrait_scale' => 'placement', 'portrait_x' => 'placement', 'portrait_y' => 'placement', 'portrait_turn' => 'placement'];

    /** The values of a `body` choice that have an icon `shape-<value>` in partials/icons.blade.php: their chips show it above the text. */
    public const SHAPE_ICONS = ['image', 'circle', 'oval', 'rect', 'square', 'tag', 'heart', 'hex', 'star', 'octagon', 'shield', 'rosette'];

    /** the choices whose chips show an icon above their name: choice → its values with one (icon `shape-<value>` for `body`, else `<choice>-<value>`) */
    public const CHOICE_ICONS = ['body' => self::SHAPE_ICONS, 'hang' => ['chain', 'ribbon']];

    /** family → field, flag or choice → the section of the tool page it belongs to (fields and flags: size, choices: input, when not named) */
    public const PLACE = ['sign' => ['ring_at' => 'size', 'colors_n' => 'colors', 'smooth' => 'input'], 'headband' => ['head_size' => 'size', 'mount' => 'size'], 'qr' => ['hidden' => 'input'], 'papel' => self::PAPEL_PLACE, 'shape' => [
        'bg_strength' => 'input', 'smooth' => 'input', 'contrast' => 'input', 'brightness' => 'input', 'saturation' => 'input', 'remove_bg' => 'input',
        'colors_n' => 'colors', 'relief' => 'colors', 'flush' => 'colors', 'rim' => 'colors', 'eye_ring' => 'colors', 'body' => 'size', 'mount' => 'size', 'disc' => 'size', 'floor' => 'size', 'inside' => 'size',
        'straw_d' => 'input',      // the straw is what the topper is for: its size right under the picture and the name, not among the sizes
    ]];

    /**
     * The charm's page is made of tiles (shape, eyelet, size, colours; the shared page pattern, docs/prompts/spolecny-vzor-peti-cest.md);
     * every other field sits in the one folded "More settings" (step id `more`, drawn by tools/param.blade.php), the eyelet's ticks and
     * choice in its own step. Overrides the family's places above for this tool alone.
     */
    public const CHARM_PLACE = [
        'thickness' => 'more', 'frame' => 'more', 'eye_pos' => 'more', 'eye_hole' => 'more', 'eye_wall' => 'more',
        'bg_strength' => 'more', 'smooth' => 'more', 'contrast' => 'more', 'brightness' => 'more', 'saturation' => 'more', 'remove_bg' => 'more',
        'colors_n' => 'colors', 'relief' => 'more', 'flush' => 'more', 'rim' => 'more', 'bevel' => 'more', 'typeface' => 'more',
        'eyelet' => 'more',
    ];

    /** kind → a step of the tool page that only this tool has → the step it comes after (its name: param.<kind>.step.<id>) */
    public const SECTIONS = ['papel' => ['frame' => 'input', 'placement' => 'size'], 'charm' => ['eyelet' => 'input']];

    /** kind → the choice the first step opens with, before the picture (what is made of the picture) */
    public const FIRST = ['papel' => 'treatment', 'qr' => 'content', 'qr_keychain' => 'content', 'medallion' => ['motif', 'hang'], 'headband' => 'decoration'];

    /** fields of the input section that sit folded under "adjust the photo" */
    public const FOLDED = ['contrast', 'brightness', 'saturation'];

    /** kind → the picture of our library a new visitor starts with (a tool that needs a picture must not open empty) */
    /**
     * The typefaces of the text tools: key (what a design stores as `typeface`) → [file, the family's name, group].
     * The first four are the ones the tools started with; their keys stay, designs made before carry them. Everything in
     * engines/fonts is under the SIL Open Font License, the file untouched and its licence next to it (<Family>-OFL.txt);
     * a family that comes as one variable file is read at its boldest (shape2d.text). Only faces that print: bold cuts,
     * the whole Czech and Spanish alphabet. The pictures of the picker: `php artisan matplace:font-previews`.
     */
    public const FONTS = [
        'sans' => ['vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf', 'DejaVu Sans', 'plain'],
        'serif' => ['vendor/dompdf/dompdf/lib/fonts/DejaVuSerif-Bold.ttf', 'DejaVu Serif', 'serif'],
        'mono' => ['vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono-Bold.ttf', 'DejaVu Mono', 'tech'],
        'script' => ['engines/fonts/Pacifico-Regular.ttf', 'Pacifico', 'hand'],
        'montserrat' => ['engines/fonts/Montserrat-wght.ttf', 'Montserrat', 'plain'],
        'oswald' => ['engines/fonts/Oswald-wght.ttf', 'Oswald', 'plain'],
        'bebas' => ['engines/fonts/BebasNeue-Regular.ttf', 'Bebas Neue', 'plain'],
        'anton' => ['engines/fonts/Anton-Regular.ttf', 'Anton', 'plain'],
        'archivo' => ['engines/fonts/ArchivoBlack-Regular.ttf', 'Archivo Black', 'plain'],
        'russo' => ['engines/fonts/RussoOne-Regular.ttf', 'Russo One', 'plain'],
        'comfortaa' => ['engines/fonts/Comfortaa-wght.ttf', 'Comfortaa', 'plain'],
        'playfair' => ['engines/fonts/PlayfairDisplay-wght.ttf', 'Playfair Display', 'serif'],
        'alfa_slab' => ['engines/fonts/AlfaSlabOne-Regular.ttf', 'Alfa Slab One', 'serif'],
        'abril' => ['engines/fonts/AbrilFatface-Regular.ttf', 'Abril Fatface', 'serif'],
        'lobster' => ['engines/fonts/Lobster-Regular.ttf', 'Lobster', 'hand'],
        'caveat' => ['engines/fonts/Caveat-wght.ttf', 'Caveat', 'hand'],
        'dancing' => ['engines/fonts/DancingScript-wght.ttf', 'Dancing Script', 'hand'],
        'great_vibes' => ['engines/fonts/GreatVibes-Regular.ttf', 'Great Vibes', 'hand'],
        'sacramento' => ['engines/fonts/Sacramento-Regular.ttf', 'Sacramento', 'hand'],
        'kaushan' => ['engines/fonts/KaushanScript-Regular.ttf', 'Kaushan Script', 'hand'],
        'courgette' => ['engines/fonts/Courgette-Regular.ttf', 'Courgette', 'hand'],
        'patrick_hand' => ['engines/fonts/PatrickHand-Regular.ttf', 'Patrick Hand', 'hand'],
        'amatic' => ['engines/fonts/AmaticSC-Bold.ttf', 'Amatic SC', 'hand'],
        'bangers' => ['engines/fonts/Bangers-Regular.ttf', 'Bangers', 'fun'],
        'titan' => ['engines/fonts/TitanOne-Regular.ttf', 'Titan One', 'fun'],
        'paytone' => ['engines/fonts/PaytoneOne-Regular.ttf', 'Paytone One', 'fun'],
        'bungee' => ['engines/fonts/Bungee-Regular.ttf', 'Bungee', 'fun'],
        'righteous' => ['engines/fonts/Righteous-Regular.ttf', 'Righteous', 'fun'],
        'baloo' => ['engines/fonts/Baloo2-wght.ttf', 'Baloo 2', 'fun'],
        'press_start' => ['engines/fonts/PressStart2P-Regular.ttf', 'Press Start 2P', 'tech'],
    ];

    /** The composer: how many layers a design may have, and the shapes a layer can be (three plain ones and the plates of engines/shapes). */
    public const MAX_LAYERS = 12;

    public const LAYER_SHAPES = ['rounded', 'rect', 'circle', 'heart', 'star', 'cloud', 'bone', 'hexagon', 'banner', 'arrow', 'house', 'car', 'cat', 'candy', 'flower', 'shield', 'tag', 'bubble', 'fish'];

    /** Tools whose product the composer can start from (tool of the catalogue → preset of `compose`): their pages show the way there. */
    public const COMPOSED = ['topper' => 'topper', 'nameplate' => 'plate', 'keychain' => 'keyring', 'charm' => 'keyring', 'ornament' => 'bauble', 'name_letter' => 'initial'];

    /**
     * Decorations (docs/AR.md): a text, a relief from a photo or a logo laid on the front or the back of a product, the
     * same list `decor` in the parameters of every kind named here; engines/python/decor.py makes them for all of them.
     * A decoration: kind, face, x and y (% of the face's width from its middle), size (% of that width), turn (°), mode,
     * depth (mm), color (a filament of its own, or none = the plate's), and what it shows (lines + typeface, or image).
     */
    /**
     * Generators whose page went into another tool (the key ring into the charm, 1 Dec 2026): no card, no list, no landing
     * page of their own, kept for the designs made with them and for a re-order (`/tools/keychain?from=` opens them).
     */
    public const RETIRED = ['keychain'];

    public const DECOR = ['medallion', 'keychain', 'ornament', 'coaster', 'compose', 'charm'];

    public const MAX_DECOR = 6;

    public const DECOR_KINDS = ['text', 'photo', 'logo'];

    public const DECOR_FACES = ['front', 'back'];

    public const DECOR_MODES = ['raised', 'engraved', 'flush'];

    public const DECOR_FRAMES = ['circle', 'rect'];

    /**
     * What happens to the background of a photo (docs/AR.md §12): `remove` cuts the subject out and makes the relief of
     * it alone, `keep` makes it of the whole photo. A record without the key keeps it: that is how every design stored
     * before the key existed was built. The page starts a new photo with `remove`.
     */
    public const DECOR_BACKGROUNDS = ['keep', 'remove'];

    /** kind of decoration → [min, max, default] of its depth in mm: whole layers of 0.2 */
    public const DECOR_DEPTH = ['text' => [0.4, 1.2, 0.6], 'logo' => [0.4, 1.2, 0.6], 'photo' => [0.6, 3.0, 1.2]];

    /** [min, max, default] of what a decoration is placed by, and of a photo's own sliders */
    public const DECOR_FIELDS = ['x' => [-50, 50, 0], 'y' => [-50, 50, 0], 'size' => [10, 100, 60], 'turn' => [-180, 180, 0], 'contrast' => [50, 150, 100], 'smooth' => [0, 1, 0.35]];

    public const DECOR_LINE = 30;

    /** where the picture of decoration n is kept with a created design: artwork-<20 + n>.<ext>, next to the layers' pictures */
    public const DECOR_FILE = 20;

    /** Tools that keep to the few typefaces of their own: a letter on a bead of 8 mm has to be plain. */
    public const OWN_FACES = ['beads'];

    /**
     * What a tool lets the visitor choose from: its own choices, and for the typeface every face of the registry. The
     * faces the tool names itself come first, the very first one is what it opens with.
     *
     * @return array<string, list<string>>
     */
    public static function choicesOf(string $kind): array
    {
        $choices = self::CHOICES[$kind] ?? [];
        if (isset($choices['typeface']) && ! in_array($kind, self::OWN_FACES, true)) {
            $choices['typeface'] = array_values(array_unique([...$choices['typeface'], ...array_keys(self::FONTS)]));
        }

        return $choices;
    }

    /**
     * A tool's presets as the page gets them: a colour given as a list of spools becomes the first one the palette has
     * (its code, or "name:<words>" = the first spool whose names hold those words); none of them = the tool picks itself.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function presets(string $kind): array
    {
        $palette = app(Palette::class);
        $items = null;
        $pick = function (array $wanted) use ($palette, &$items): ?string {
            foreach ($wanted as $code) {
                if (str_starts_with($code, 'name:')) {
                    $items ??= $palette->all();
                    $words = explode(' ', Palette::plain(substr($code, 5)));
                    foreach ($items as $item) {
                        if (array_filter($words, fn (string $w) => ! str_contains((string) $item['search'], $w)) === []) {
                            return $item['code'];
                        }
                    }
                } elseif ($palette->has($code)) {
                    return $code;
                }
            }

            return null;
        };
        $out = [];
        foreach (self::PRESETS[$kind] ?? [] as $name => $values) {
            foreach ((array) ($values['part_colors'] ?? []) as $part => $color) {
                if (is_array($color)) {
                    $code = $pick($color);
                    if ($code === null) {
                        unset($values['part_colors'][$part]);
                    } else {
                        $values['part_colors'][$part] = $code;
                    }
                }
            }
            $out[$name] = $values;
        }

        return $out;
    }

    public static function fontPath(?string $typeface, string $fallback = 'sans'): string
    {
        return base_path((self::FONTS[$typeface ?? ''] ?? self::FONTS[$fallback])[0]);
    }

    /** Tools of the family whose text goes under the picture, not instead of it: a page opened with a name keeps its sample picture. */
    public const CAPTIONED = ['badge', 'qr_keychain'];

    public const SAMPLE = ['phone_stand' => 'lib:animals/cat', 'papel' => 'lib:holidays/sugar-skull', 'notes' => 'lib:animals/cat', 'hair_tie' => 'lib:hearts-stars/crown', 'candle_stand' => 'lib:holidays/christmas-tree', 'svg_to_stl' => 'lib:animals/cat', 'nameplate' => 'lib:hearts-stars/star', 'charm' => 'lib:colour/happy-ghost', 'earrings' => 'lib:colour/red-heart', 'ornament' => 'lib:colour/gingerbread-man', 'magnet' => 'lib:colour/paw-badge', 'coaster' => 'lib:colour/snowman', 'cookie' => 'lib:colour/gingerbread-man', 'tray' => 'lib:colour/paw-badge', 'badge' => 'lib:colour/smiling-star', 'photo_organizer' => 'lib:nature/cloud', 'bag_charm' => 'lib:colour/red-heart', 'straw' => 'lib:colour/smiling-star', 'opener' => 'lib:colour/paw-badge', 'qr_keychain' => 'lib:colour/matplace'];

    /** kind → field → [min, max, default, step]; integers have step 1 */
    public const FIELDS = [
        // a pen holder in the shape of a name (engines/python/name_kinds.py): printed standing, the name itself is the cup
        'name_cup' => ['width' => [80, 250, 160, 1], 'height' => [40, 120, 80, 1], 'wall' => [1.2, 3, 1.6, 0.2], 'floor' => [1.2, 4, 2, 0.2]],
        // a headband with a decoration on top (engines/python/headband_kind.py, docs/P.md §13): `head` is the head's circumference in cm,
        // `band` the band's width, `deco` the decoration's size in % of its usual one, `spacing` the distance between a pair along the
        // band, `tilt` how far a pair leans outwards, `deco_t` how thick a decoration is, `fit` the play of its tongue in the pocket
        'headband' => ['head' => [44, 64, 52, 0.5], 'band' => [8, 25, 12, 1], 'thickness' => [2, 4, 2.6, 0.2], 'deco' => [60, 160, 100, 1], 'spacing' => [30, 140, 70, 1],
            'tilt' => [-30, 30, 0, 1], 'deco_t' => [3, 8, 4, 0.2], 'fit' => [0.1, 0.4, 0.2, 0.05]],
        // a bead for every character of a text; `size` is the edge of a cube bead, the other shapes follow it
        'beads' => ['size' => [8, 14, 10, 1], 'hole' => [1.5, 4, 2.5, 0.5], 'relief' => [0.4, 1.2, 0.6, 0.2]],
        'charm' => ['width' => [20, 120, 60, 1]] + self::SHAPE_FIELDS + self::SHAPE_EYELET,
        // the eyelet starts on the left side (three quarters of the way round), where a key ring pulls along the name
        'keychain' => ['width' => [30, 100, 60, 1], 'thickness' => [2.4, 6, 3, 0.2], 'eye_pos' => [0, 100, 75, 0.5], 'eye_hole' => [3, 8, 5, 0.5]] + self::SHAPE_FIELDS + self::SHAPE_EYELET,
        'earrings' => ['width' => [10, 60, 32, 1], 'thickness' => [1.6, 3, 2.4, 0.2], 'frame' => [0, 2, 0.8, 0.1], 'relief' => [0.2, 0.8, 0.4, 0.2], 'eye_hole' => [1.5, 3, 2, 0.1], 'eye_wall' => [1.2, 3, 1.6, 0.1]] + self::SHAPE_FIELDS + self::SHAPE_EYELET,
        'ornament' => ['width' => [40, 150, 80, 1], 'thickness' => [2, 5, 3, 0.2], 'eye_hole' => [3, 6, 4, 0.5]] + self::SHAPE_FIELDS + self::SHAPE_EYELET,
        'magnet' => ['width' => [40, 100, 60, 1], 'thickness' => [3, 6, 3, 0.2], 'frame' => [0, 3, 1.5, 0.1]] + self::SHAPE_FIELDS + ['mag_d' => [4, 30, 10, 0.5], 'mag_h' => [1, 6, 2, 0.5], 'mag_gap' => [0.1, 0.3, 0.2, 0.05]],
        'coaster' => ['width' => [80, 120, 100, 1], 'thickness' => [3, 6, 4, 0.2], 'frame' => [0, 4, 2, 0.1], 'relief' => [0.2, 0.8, 0.4, 0.2]] + self::SHAPE_FIELDS,
        // the shape is ours (a gingerbread man, a heart, a star, a tree), the visitor brings the name: no picture, no picture's fields
        'gingerbread' => ['width' => [50, 150, 90, 1], 'thickness' => [2, 6, 3, 0.2], 'relief' => [0.4, 1.2, 0.6, 0.2], 'eye_hole' => [3, 6, 4, 0.5]] + self::SHAPE_EYELET,
        // a medal: the eyelet takes a link of the chain (a bar of 4 mm), `links` is how many of them are printed next to it
        // a medal: `motif` flush (face down, the motif level with the plate, two filaments in one plate) or raised (face up,
        // a change by height; the plate then as thick as a link, else the links' tops would print in the motif's colour).
        // The motif a share of the width (motif_size, %), the eyelet always on top (docs/P.md §8b)
        'medallion' => ['width' => [40, 120, 60, 1], 'thickness' => [3, 6, 4.4, 0.2], 'frame' => [0, 5, 2, 0.1], 'motif_size' => [20, 95, 55, 1]] + self::SHAPE_FIELDS + ['depth' => [0.4, 1, 0.6, 0.2], 'eye_hole' => [5, 8, 6, 0.5], 'eye_wall' => [2, 4, 3, 0.1], 'links' => [0, 80, 40, 1], 'ribbon_w' => [10, 40, 20, 1]],
        // a charm for a bag with holes: `bag_hole` is the hole of the bag the pin goes through, `bag_wall` how thick the bag is there
        'bag_charm' => ['width' => [30, 80, 45, 1], 'thickness' => [4, 8, 5, 0.2], 'frame' => [0, 3, 1.5, 0.1]] + self::SHAPE_FIELDS + ['bag_hole' => [6, 20, 12, 0.5], 'bag_wall' => [1, 10, 4, 0.5]],
        // held, not hung: a clip for a drinking straw of `straw_d`, and the tongue of a can opener; both sit on the outline at `eye_pos`
        'straw' => ['width' => [20, 60, 35, 1], 'thickness' => [2, 5, 3, 0.2], 'frame' => [0, 3, 1.5, 0.1]] + self::SHAPE_FIELDS + ['eye_pos' => [0, 100, 25, 0.5], 'straw_d' => [5, 14, 8, 0.5]],
        // a key ring with a logo on its front and a QR code flush in its back; the code takes the whole square but QR_EDGE round it
        'qr_keychain' => ['width' => [36, 80, 50, 1], 'thickness' => [2.4, 6, 2.6, 0.2], 'frame' => [1, 6, 2.5, 0.1]] + self::SHAPE_FIELDS + ['eye_hole' => [3, 8, 5, 0.5], 'eye_wall' => [1.5, 3, 2.4, 0.1]],
        'opener' => ['width' => [35, 90, 55, 1], 'thickness' => [3, 6, 4, 0.2], 'frame' => [0, 3, 1.5, 0.1]] + self::SHAPE_FIELDS + ['eye_pos' => [0, 100, 0, 0.5]],
        // a topper glued on a badge reel: `mag_d` × `mag_h` is the pocket in its back for the reel's sticky dot
        'badge' => ['width' => [25, 60, 40, 1], 'thickness' => [2, 5, 3, 0.2], 'frame' => [0, 3, 1.5, 0.1]] + self::SHAPE_FIELDS + ['mag_d' => [10, 30, 19, 0.5], 'mag_h' => [0.4, 2, 0.8, 0.2]],
        // a tall dish in the shape of a picture with compartments: `cell` is the size of one in a grid, `hole_d` a round hole for a toothbrush
        'photo_organizer' => ['width' => [60, 200, 120, 1], 'height' => [40, 120, 80, 1], 'thickness' => [1.2, 4, 2, 0.2], 'wall' => [1.2, 3, 1.6, 0.2], 'cell' => [20, 80, 40, 1], 'hole_d' => [8, 40, 20, 1]] + self::SHAPE_FIELDS,
        // a little dish in the shape of a picture: `thickness` is its floor, `height` its rim, `frame` how far the picture keeps off the wall
        'tray' => ['width' => [50, 200, 100, 1], 'height' => [8, 40, 15, 1], 'thickness' => [1.2, 4, 2, 0.2], 'frame' => [0, 10, 3, 0.5], 'wall' => [1.2, 3, 1.6, 0.2]] + self::SHAPE_FIELDS,
        // a biscuit to play with or to hang: a picture or a silhouette as dough, icing drawn on it by hand (`strokes`)
        'cookie' => ['width' => [40, 150, 80, 1], 'thickness' => [4, 10, 6, 0.5], 'frame' => [0, 6, 2, 0.1], 'eye_hole' => [3, 6, 4, 0.5]] + self::SHAPE_FIELDS + self::SHAPE_EYELET,
        // a number or a shape with a name across it and sticks under it: the name's width in % of the width, its place in % of the shape's height
        'topper' => ['width' => [50, 200, 110, 1], 'text_size' => [30, 150, 105, 1], 'text_y' => [-60, 60, -12, 1], 'spike' => [30, 100, 60, 1], 'spikes' => [1, 2, 2, 1],
            'thickness' => [2, 4, 3, 0.2], 'relief' => [0.4, 1.2, 0.8, 0.2]],
        // a big first letter with the whole name on it: thick enough to stand on a shelf
        'name_letter' => ['height' => [60, 200, 120, 1], 'thickness' => [3, 15, 8, 0.2], 'relief' => [0.4, 2, 1, 0.2], 'eye_hole' => [3, 8, 5, 0.5]] + self::SHAPE_EYELET,
        'organizer' => [
            'width' => [30, 400, 200, 1], 'depth' => [30, 400, 120, 1], 'height' => [10, 150, 40, 1],
            'rows' => [1, 8, 2, 1], 'cols' => [1, 8, 3, 1], 'radius' => [0, 20, 4, 0.5], 'wall' => [0.8, 4, 1.6, 0.2], 'floor' => [0.8, 4, 1.2, 0.2],
        ],
        'box' => [
            'inner_w' => [10, 300, 80, 1], 'inner_d' => [10, 300, 50, 1], 'inner_h' => [8, 200, 30, 1],
            'wall' => [1.2, 5, 2, 0.2], 'floor' => [1, 5, 1.6, 0.2], 'clearance' => [0.1, 0.6, 0.25, 0.05], 'radius' => [0, 30, 2.5, 0.5],
            'cable_d' => [3, 30, 8, 1],
        ],
        'phone_stand' => [
            'width' => [50, 260, 70, 1], 'device' => [7, 20, 12, 1], 'angle' => [35, 80, 65, 1], 'back' => [60, 200, 100, 1], 'thickness' => [3, 8, 5, 0.5], 'radius' => [0, 4, 2, 0.1], 'depth' => [40, 120, 60, 1], 'vent' => [1, 4, 1.5, 0.1],
            // round 2 (docs/AA.md): the cut-out's share of the rest's width, the corrugation's pitch, the Z band's thickness, the silhouette's width across the phone
            'cutout_size' => [30, 75, 55, 1], 'rib_pitch' => [4, 10, 6, 0.5], 'band' => [8, 14, 10, 0.5], 'across' => [15, 40, 25, 1],
        ],
        'cable_holder' => [
            'count' => [1, 8, 4, 1], 'cable' => [3, 14, 6, 0.5], 'depth' => [10, 80, 45, 1], 'wall' => [2, 12, 7, 0.5], 'radius' => [0, 6, 3, 0.5],
        ],
        'modular' => [
            'inner_w' => [60, 600, 300, 1], 'inner_d' => [60, 600, 150, 1], 'height' => [15, 120, 40, 1], 'cols' => [1, 12, 6, 1], 'rows' => [1, 12, 3, 1],
            'radius' => [0, 15, 6, 0.5], 'wall' => [0.8, 3, 1.6, 0.2], 'floor' => [0.8, 3, 1.2, 0.2], 'gap' => [0.3, 1.5, 0.6, 0.1],
        ],
        'vase' => [
            'height' => [40, 300, 180, 1], 'top_d' => [30, 250, 62, 1], 'bottom_d' => [30, 250, 54, 1], 'wall' => [0.8, 4, 1.6, 0.2], 'floor' => [0.8, 5, 1.6, 0.2],
            // 18 flutes 18 % deep leave the 1.6 mm wall 0.9 mm across a flute; 20 and 20 left 0.79 and the vase opened with a warning
            'ribs' => [6, 48, 18, 1], 'flute' => [0, 45, 18, 1], 'twist' => [0, 360, 200, 1],
            // the necked shape: how many waists, how high the top one sits (% of the height), how much narrower than the mouth (%).
            // One waist at 93 % and 18 % is the vase as it always was, to the last triangle: a stored design has no other
            'waists' => [0, 3, 1, 1], 'waist_at' => [30, 95, 93, 1], 'waist' => [0, 45, 18, 1],
        ],
        'sign' => ['text_height' => [4, 80, 12, 1], 'thickness' => [1.2, 30, 3, 0.2], 'relief' => [0.4, 5, 1.2, 0.2], 'margin' => [2, 30, 5, 1], 'radius' => [0, 30, 6, 0.5],
            // style `picture` (a sign that IS the picture, 21 Nov 2026): the size and the colours of the layers, built as a charm's rectangle (signAsPicture)
            'width' => [40, 120, 90, 1], 'colors_n' => [1, 8, 4, 1], 'smooth' => [0, 1, 0.3, 0.05]],
        'logo' => ['width' => [20, 250, 80, 1], 'thickness' => [0.6, 50, 2, 0.2], 'plate' => [0.8, 6, 2, 0.2], 'margin' => [0, 20, 5, 1], 'base_h' => [8, 40, 11, 1]],
        'stamp' => ['width' => [15, 120, 50, 1], 'relief' => [0.8, 4, 1.6, 0.2], 'plate' => [2, 6, 3, 0.5]],
        'qr' => ['size' => [30, 150, 70, 1], 'plate' => [1.6, 4, 2.4, 0.2], 'relief' => [0.6, 2, 1, 0.2]],
        'stencil' => ['width' => [30, 250, 120, 1], 'thickness' => [0.8, 3, 1.2, 0.2], 'margin' => [5, 40, 12, 1], 'bridge' => [0.8, 3, 1.2, 0.2]],
        // layers laid one on another by hand (engines/python/compose_kind.py): `thickness` is the lowest layer's, `step` what every next one adds
        'compose' => ['thickness' => [1.2, 8, 3, 0.2], 'step' => [0.4, 1.6, 0.8, 0.2], 'eye_hole' => [2, 8, 4, 0.5], 'spike' => [30, 100, 60, 1]],
        // a drawer insert from a photo of things on a sheet of A4 (engines/python/sheet_kinds.py): pockets `depth` deep with `gap` of play, the tray `margin` wider than the things
        'insert' => ['depth' => [4, 40, 15, 1], 'gap' => [0.3, 3, 1.5, 0.1], 'margin' => [2, 15, 5, 1], 'floor' => [1.2, 4, 1.6, 0.2]],
        // a figure standing behind a tray for sticky notes (engines/python/stand_kinds.py): `width` and `thickness` are the figure's, `pad` the side of the pad, `depth` how deep it lies
        'notes' => ['width' => [50, 150, 90, 1], 'thickness' => [2.4, 5, 3, 0.2], 'pad' => [50, 105, 76, 1], 'depth' => [8, 30, 12, 1]],
        // a figure standing behind a platform for a candle in a jar of `jar_d`
        'candle_stand' => ['width' => [50, 160, 100, 1], 'thickness' => [2.4, 5, 3, 0.2], 'jar_d' => [40, 130, 80, 1]],
        // a figure standing behind a post for hair ties: `post_d` and `post_h` are the post's
        'hair_tie' => ['width' => [50, 150, 90, 1], 'thickness' => [2.4, 5, 3, 0.2], 'post_d' => [10, 30, 14, 1], 'post_h' => [40, 150, 90, 1]],
        // papel picado: `darkness` is where a photo is split into paper and holes (50 = where the picture splits itself), `soften` how much detail is given up
        'papel' => ['width' => [80, 250, 150, 1], 'height' => [80, 250, 200, 1], 'thickness' => [0.8, 2, 1.2, 0.2], 'bridge' => [0.8, 2.4, 1.2, 0.2], 'darkness' => [10, 90, 50, 1], 'soften' => [0, 3, 1, 0.5],
            // the portrait (treatment = portrait): how fine the face is read and how much is cut off below the shoulders; the backing and
            // the layer on it; the border; where the portrait lies in its window (size, shift in mm from the middle, turn)
            'detail' => [0, 100, 45, 1], 'trim' => [0, 60, 22, 1], 'base' => [1, 3, 2, 0.2], 'relief' => [0.3, 1.2, 0.6, 0.1], 'density' => [0.2, 1, 0.5, 0.05], 'border_mm' => [6, 30, 12, 0.5],
            'portrait_scale' => [0.5, 1.5, 1, 0.05], 'portrait_x' => [-125, 125, 0, 0.5], 'portrait_y' => [-125, 125, 0, 0.5], 'portrait_turn' => [-45, 45, 0, 1]],
        'lightbox' => [
            'width' => [80, 300, 180, 1], 'depth' => [25, 80, 35, 1], 'wall' => [1.6, 4, 2, 0.2], 'face' => [0.8, 2, 1.2, 0.2], 'margin' => [6, 40, 12, 1],
            'bridge' => [0.8, 3, 1.4, 0.2], 'cable' => [3, 10, 5, 0.5], 'clearance' => [0.1, 0.6, 0.25, 0.05],
        ],
        'holder' => ['obj_w' => [10, 300, 50, 1], 'obj_d' => [5, 150, 25, 1], 'height' => [15, 150, 60, 1], 'hook_h' => [10, 150, 30, 1], 'bend' => [0, 40, 6, 0.5], 'edge' => [0, 2, 1, 0.1],
            'wall' => [2, 6, 3, 0.5], 'clearance' => [0.3, 2, 0.8, 0.1], 'radius' => [0, 12, 1.5, 0.5]],
        'cap' => ['size_a' => [5, 200, 40, 0.1], 'size_b' => [8, 200, 30, 0.1], 'height' => [4, 60, 12, 1], 'wall' => [1.2, 4, 2, 0.2], 'top' => [1.2, 5, 2, 0.2], 'clearance' => [0.1, 1, 0.3, 0.05], 'pitch' => [0.5, 6, 3, 0.05], 'edge' => [0, 3, 1, 0.5], 'mouth' => [4, 195, 21.7, 0.1], 'outer' => [0, 220, 0, 1]],
        'cutter' => ['width' => [30, 150, 70, 1], 'height' => [10, 30, 18, 1], 'wall' => [0.8, 1.6, 1.0, 0.2], 'flange' => [3, 10, 5, 1], 'flange_t' => [1, 2.5, 1.6, 0.1]],
    ];

    /** kind → choice → allowed values (the first one is the default) */
    public const CHOICES = [
        'compose' => ['base' => ['none', 'eyelet', 'sticks']],
        'notes' => ['typeface' => ['sans', 'serif', 'mono', 'script']], 'hair_tie' => ['typeface' => ['script', 'sans', 'serif', 'mono']], 'candle_stand' => ['typeface' => ['script', 'sans', 'serif', 'mono']],
        'papel' => ['treatment' => ['cutout', 'portrait'], 'border' => ['flowers', 'diamonds', 'dots', 'hearts', 'leaves', 'stars', 'folk', 'none'], 'scallop_edge' => ['bottom', 'all'], 'backdrop' => ['plain', 'pattern']],
        'name_cup' => ['typeface' => ['script', 'sans', 'serif', 'mono']],
        // the head by its age (the circumference in cm), any other by its number; the decoration a part of its own pushed into a pocket, or one piece with the band
        'headband' => ['decoration' => ['horns', 'cat', 'bunny', 'antlers', 'crown', 'halo', 'unicorn', 'none'], 'head_size' => ['custom', 'child', 'kid', 'adult'], 'mount' => ['slot', 'fused']],
        'beads' => ['shape' => ['cube', 'ball', 'heart', 'star'], 'style' => ['raised', 'engraved'], 'typeface' => ['sans', 'serif', 'mono']],
        // `eye_at`: the eyelet on top above the plate's centre of mass (the page's start), or where `eye_pos` says; a design stored without it is `free` (clean())
        'charm' => ['body' => ['image', 'circle', 'oval', 'rect', 'heart', 'hex', 'star'], 'typeface' => ['sans', 'serif', 'mono', 'script'], 'eye_at' => ['top', 'free']],
        'keychain' => ['body' => ['rect', 'image', 'circle'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'earrings' => ['body' => ['image', 'circle'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'ornament' => ['body' => ['image', 'circle', 'star'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'magnet' => ['body' => ['image', 'circle', 'rect'], 'typeface' => ['sans', 'serif', 'mono', 'script'], 'mount' => ['glue', 'press', 'through', 'none'],
            'disc' => ['custom', 'd6x2', 'd8x3', 'd10x2', 'd12x3', 'd15x3', 'd20x3']],
        'coaster' => ['body' => ['circle', 'square', 'hex'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'gingerbread' => ['cookie' => ['man', 'heart', 'star', 'tree'], 'icing' => ['wavy', 'plain', 'none'], 'typeface' => ['script', 'sans', 'serif', 'mono']],
        'name_letter' => ['letter_face' => ['sans', 'serif', 'mono'], 'typeface' => ['script', 'sans', 'serif', 'mono']],
        'cookie' => ['body' => ['image', 'circle'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'topper' => ['template' => ['number', 'heart', 'star', 'circle', 'none'], 'typeface' => ['script', 'sans', 'serif', 'mono']],
        'tray' => ['body' => ['image', 'circle'], 'floor' => ['engraved', 'colors', 'plain'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'badge' => ['body' => ['image', 'circle', 'rect'], 'typeface' => ['sans', 'serif', 'mono', 'script'], 'mount' => ['glue', 'none']],
        'medallion' => ['motif' => ['flush', 'raised'], 'hang' => ['chain', 'ribbon'], 'body' => ['circle', 'star', 'hex', 'shield', 'octagon', 'rosette', 'heart'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'photo_organizer' => ['body' => ['image', 'circle'], 'inside' => ['grid', 'holes', 'open']],
        'bag_charm' => ['body' => ['image', 'circle', 'rect'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        // the straw's size by its kind (thin, common, bubble tea), its number for any other; the name across the clip or along the straw
        'straw' => ['body' => ['image', 'circle'], 'straw_size' => ['custom', 's6', 's8', 's12'], 'text_dir' => ['across', 'along'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'qr_keychain' => ['content' => ['web', 'text'], 'body' => ['tag', 'square'], 'typeface' => ['sans', 'serif', 'mono', 'script'], 'eye_ring' => ['none', '1', '2', '3', '4']],
        'opener' => ['body' => ['image', 'circle', 'rect'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'phone_stand' => ['style' => ['plate', 'wave', 'desk', 'wedge', 'wall', 'car', 'ribbed', 'flatpack', 'ribbon', 'silhouette'], 'cutout' => ['none', 'window', 'shape'], 'pattern' => ['circles', 'hearts', 'squares', 'honeycomb']],
        'vase' => ['purpose' => ['vase', 'pot'], 'profile' => ['neck', 'belly', 'cone', 'tulip'], 'style' => ['twist', 'ribs', 'smooth'], 'flute_shape' => ['sharp', 'round']],
        // `shape`: a box, an oval, or a plate drawn as an outline (engines/shapes/<name>.svg); `motif_at`: where the picture stands against the text
        'sign' => ['style' => ['emboss', 'engrave', 'outline', 'name', 'stand', 'picture'], 'shape' => ['rounded', 'rect', 'oval', 'heart', 'star', 'cloud', 'bone', 'hexagon', 'banner', 'arrow', 'house', 'car', 'cat', 'candy', 'flower', 'shield', 'tag', 'bubble', 'circle', 'fish'],
            'typeface' => ['sans', 'serif', 'mono', 'script'], 'motif_at' => ['left', 'right', 'above'], 'ring_at' => ['left', 'right', 'top']],
        'logo' => ['mode' => ['relief', 'height', 'cutout', 'standing'], 'shape' => ['rounded', 'rect', 'circle']],
        'stamp' => ['mode' => ['raised', 'recessed'], 'handle' => ['knob', 'none']],
        // a code is read only in two colours: the plate (light ones first) and the code with its caption (dark ones first)
        'qr' => ['content' => ['web', 'wifi', 'text'], 'security' => ['wpa', 'wep', 'nopass'], 'plate_color' => ['white', 'yellow', 'grey', 'brown', 'orange', 'red', 'green', 'blue', 'black'], 'code_color' => ['black', 'blue', 'green', 'red', 'brown', 'orange', 'grey', 'yellow', 'white']],
        'lightbox' => ['shape' => ['rect', 'round'], 'led' => ['strip8', 'strip10', 'module']],
        'cutter' => ['edge' => ['sharp', 'straight'], 'typeface' => ['sans', 'serif', 'mono', 'script']],
        'holder' => ['style' => ['cradle', 'pocket', 'hook', 'clip'], 'holes' => ['round', 'keyhole']],
        'cap' => ['style' => ['push', 'plug', 'thread'], 'shape' => ['round', 'rect', 'hex'], 'head' => ['flat', 'dome'], 'seal' => ['none', 'lip', 'liner'],
            'thread' => ['custom', 'pet28', 'm6', 'm8', 'm10', 'm12', 'm14', 'm16', 'm20', 'm24', 'm30']],
    ];

    /** kind → text input → [max length, required, default] */
    public const TEXTS = [
        // a name whose handwritten letters all touch: "Jana" had to be tied by a bar, and the page opened with a note on it
        'name_cup' => ['line1' => [14, true, 'Anna']],
        'beads' => ['line1' => [16, true, 'JANA']],
        'charm' => ['line1' => [24, false, ''], 'line2' => [24, false, '']], 'keychain' => ['line1' => [24, false, 'Jana'], 'line2' => [24, false, '']], 'earrings' => ['line1' => [12, false, ''], 'line2' => [12, false, '']],
        'ornament' => ['line1' => [24, false, ''], 'line2' => [24, false, '']], 'magnet' => ['line1' => [24, false, ''], 'line2' => [24, false, '']],
        'coaster' => ['line1' => [24, false, ''], 'line2' => [24, false, '']],
        'gingerbread' => ['line1' => [16, false, 'Ela']],
        'name_letter' => ['line1' => [20, true, 'Ela'], 'initial' => [1, false, '']],
        'cookie' => ['line1' => [16, false, ''], 'line2' => [16, false, '']],
        'topper' => ['line1' => [20, false, 'Olivia'], 'number' => [3, false, '2']],
        'tray' => ['line1' => [16, false, ''], 'line2' => [16, false, '']],
        'badge' => ['line1' => [16, false, '']],
        'medallion' => ['line1' => [16, false, '1'], 'line2' => [16, false, '']],      // a medal starts as the first place
        'bag_charm' => ['line1' => [16, false, ''], 'line2' => [16, false, '']],
        'qr_keychain' => ['url' => [300, false, 'https://matplace.com'], 'text' => [300, false, ''], 'line1' => [24, false, '']],
        'straw' => ['line1' => [12, false, ''], 'line2' => [12, false, '']], 'opener' => ['line1' => [16, false, ''], 'line2' => [16, false, '']],
        'sign' => ['line1' => [40, true, 'Jana'], 'line2' => [40, false, ''], 'line3' => [40, false, '']],
        'logo' => ['line1' => [30, false, 'LOGO'], 'line2' => [30, false, '']],
        'stamp' => ['line1' => [20, false, 'EVA'], 'line2' => [20, false, '']],
        'qr' => ['url' => [300, false, 'https://matplace.com'], 'text' => [300, false, ''], 'ssid' => [32, false, ''], 'password' => [63, false, ''], 'label' => [40, false, 'matplace.com']],
        'stencil' => ['line1' => [24, false, 'BOA 8'], 'line2' => [24, false, '']],
        'notes' => ['line1' => [16, false, '']], 'hair_tie' => ['line1' => [16, false, '']], 'candle_stand' => ['line1' => [16, false, '']],
        'lightbox' => ['line1' => [16, false, 'OPEN'], 'line2' => [16, false, '']],
        'cutter' => ['line1' => [20, false, 'Ela'], 'line2' => [20, false, '']],
    ];

    /** kinds that accept an uploaded SVG or picture instead of text */
    /** Of the tools that take a picture: those where it stands next to the text, never instead of it (the text stays required). */
    public const BESIDE = ['sign'];

    /**
     * The tools that open with the picture-upload window (resources/js/calc/imgwindow.ts, 21 Nov 2026): the ones whose product
     * is a picture, a logo or a photo of the visitor. Not the bust, the figure or the pet (their own photo flow), not the tools
     * that need a silhouette or a text first (stamp, stencil, cutter, sign…). `relief` and `filament_art` are pages of their own.
     */
    public const IMAGE_WINDOW = ['charm', 'keychain', 'earrings', 'ornament', 'magnet', 'coaster', 'badge', 'bag_charm', 'relief', 'filament_art', 'sign', 'medallion', 'cutter', 'qr_keychain'];

    /** A tool that is a member of a family only while a choice says so: the sign whose style is `picture` is painted and coloured as a picture tool (param.ts, applyWhen). */
    public const FAMILY_WHEN = ['sign' => ['style=picture', 'shape']];

    /** A text that is required only while a choice does not say otherwise (the page's script keeps the field's `required` in step: applyWhen). */
    public const TEXT_OPTIONAL_WHEN = ['sign' => 'style=picture'];

    public const ARTWORK = ['phone_stand', 'sign', 'logo', 'stamp', 'stencil', 'papel', 'notes', 'hair_tie', 'candle_stand', 'insert', 'lightbox', 'cutter', 'charm', 'keychain', 'earrings', 'ornament', 'magnet', 'coaster', 'cookie', 'tray', 'badge', 'medallion', 'photo_organizer', 'bag_charm', 'straw', 'opener', 'qr_keychain'];

    /** the fields shown first; everything else sits under "more" */
    public const MAIN = [
        'name_cup' => ['width', 'height'], 'beads' => ['size', 'hole'], 'headband' => ['head', 'band', 'thickness', 'deco', 'spacing', 'tilt'],
        'charm' => ['width'], 'keychain' => ['width', 'thickness', 'frame', 'eye_pos', 'eye_hole'], 'earrings' => ['width', 'thickness', 'frame', 'eye_pos', 'eye_hole'], 'ornament' => ['width', 'thickness', 'frame', 'eye_pos', 'eye_hole'],
        'magnet' => ['width', 'thickness', 'frame', 'mag_d', 'mag_h'], 'coaster' => ['width', 'thickness', 'frame'], 'gingerbread' => ['width', 'thickness', 'eye_pos', 'eye_hole'], 'name_letter' => ['height', 'thickness'], 'cookie' => ['width', 'thickness', 'frame'], 'topper' => ['width', 'text_size', 'text_y', 'spike', 'spikes'], 'tray' => ['width', 'height', 'frame'], 'badge' => ['width', 'thickness', 'frame', 'mag_d'], 'medallion' => ['width', 'motif_size', 'depth', 'thickness', 'frame', 'links', 'ribbon_w'], 'photo_organizer' => ['width', 'height', 'cell', 'hole_d'], 'bag_charm' => ['width', 'thickness', 'bag_hole', 'bag_wall'], 'straw' => ['width', 'thickness', 'eye_pos'], 'opener' => ['width', 'thickness', 'eye_pos'], 'qr_keychain' => ['width', 'thickness', 'frame', 'eye_hole'],
        'organizer' => ['width', 'depth', 'height', 'rows', 'cols', 'radius'], 'box' => ['inner_w', 'inner_d', 'inner_h', 'radius'], 'phone_stand' => ['width', 'device', 'angle', 'back', 'depth', 'vent', 'thickness', 'radius', 'cutout_size', 'rib_pitch', 'band', 'across'],
        'cable_holder' => ['count', 'cable', 'depth'], 'modular' => ['inner_w', 'inner_d', 'height', 'cols', 'rows', 'radius'], 'vase' => ['height', 'top_d', 'bottom_d', 'waists', 'waist_at', 'ribs', 'flute', 'twist'], 'sign' => ['text_height', 'thickness', 'relief', 'radius', 'width'], 'logo' => ['width', 'thickness', 'base_h'], 'stamp' => ['width', 'relief'], 'qr' => ['size'], 'stencil' => ['width', 'margin'], 'papel' => ['width', 'height', 'base', 'relief', 'thickness'], 'notes' => ['width', 'pad', 'depth', 'thickness'], 'hair_tie' => ['width', 'post_h', 'post_d', 'thickness'], 'candle_stand' => ['width', 'jar_d', 'thickness'], 'insert' => ['depth', 'gap', 'margin'], 'compose' => ['thickness', 'step'], 'lightbox' => ['width', 'depth'], 'cutter' => ['width', 'height', 'wall', 'flange'], 'holder' => ['obj_w', 'obj_d', 'height', 'hook_h', 'bend', 'edge'], 'cap' => ['size_a', 'size_b', 'outer', 'height', 'pitch', 'mouth', 'edge'],
    ];

    /**
     * kind → size → the wall of the previewed model it moves: x (width, the right wall), y (depth, the back wall),
     * z (height, the top). The tool page puts an arrow there; dragging it changes the field. A size that grows to
     * both sides (the model is centred) counts the dragged distance twice, one that grows from the floor once.
     */
    public const HANDLES = [
        'organizer' => ['width' => 'x', 'depth' => 'y', 'height' => 'z'], 'box' => ['inner_w' => 'x', 'inner_d' => 'y', 'inner_h' => 'z'],
        'modular' => ['inner_w' => 'x', 'inner_d' => 'y', 'height' => 'z'], 'vase' => ['top_d' => 'x', 'height' => 'z'], 'phone_stand' => ['width' => 'x'],
        'cable_holder' => ['depth' => 'y'], 'holder' => ['obj_w' => 'x', 'height' => 'z'], 'cap' => ['size_a' => 'x', 'height' => 'z'],
        'logo' => ['width' => 'x'], 'stamp' => ['width' => 'x'], 'qr' => ['size' => 'x'], 'stencil' => ['width' => 'x'], 'papel' => ['width' => 'x', 'height' => 'y'], 'notes' => ['width' => 'x'], 'hair_tie' => ['width' => 'x'], 'candle_stand' => ['width' => 'x'], 'lightbox' => ['width' => 'x', 'depth' => 'z'],
        'name_cup' => ['width' => 'x', 'height' => 'z'], 'charm' => ['width' => 'x'], 'keychain' => ['width' => 'x'], 'ornament' => ['width' => 'x'], 'magnet' => ['width' => 'x'], 'coaster' => ['width' => 'x'], 'gingerbread' => ['width' => 'x'], 'name_letter' => ['height' => 'y'], 'cookie' => ['width' => 'x'], 'topper' => ['width' => 'x'], 'tray' => ['width' => 'x', 'height' => 'z'], 'badge' => ['width' => 'x'], 'medallion' => ['width' => 'x'], 'photo_organizer' => ['width' => 'x', 'height' => 'z'], 'bag_charm' => ['width' => 'x'], 'straw' => ['width' => 'x'], 'opener' => ['width' => 'x'], 'qr_keychain' => ['width' => 'x'],
        'cutter' => ['width' => 'x', 'height' => 'z'],
    ];

    public const PARTS = ['all', 'body', 'lid', 'saucer', 'handle', 'stand', 'post', 'stripe', 'imprint', 'cut', 'face', 'diffuser', 'back', 'plate', 'text', 'stamp', 'details',
        'rim', 'qr', 'color_1', 'color_2', 'color_3', 'color_4', 'color_5', 'color_6', 'color_7', 'color_8', 'icing_1', 'icing_2', 'icing_3', 'icing_4', 'icing_5', 'icing_6',
        'layer_1', 'layer_2', 'layer_3', 'layer_4', 'layer_5', 'layer_6', 'layer_7', 'layer_8', 'layer_9', 'layer_10', 'layer_11', 'layer_12',
        'decor_1', 'decor_2', 'decor_3', 'decor_4', 'decor_5', 'decor_6'];

    /** A biscuit's icing: how many strokes a drawing may have and how many points a stroke */
    public const MAX_STROKES = 60;

    public const MAX_STROKE_POINTS = 48;

    public const FLAGS = ['headband' => ['teeth'], 'name_cup' => ['base'], 'beads' => ['two_sides'], 'charm' => ['remove_bg', 'eyelet', 'flush', 'rim', 'bevel'], 'keychain' => ['remove_bg', 'eyelet', 'flush', 'rim', 'bevel'], 'earrings' => ['remove_bg', 'eyelet', 'mirror', 'flush', 'rim', 'bevel'], 'ornament' => ['remove_bg', 'eyelet', 'flush', 'rim', 'bevel'],
        'magnet' => ['remove_bg', 'flush', 'rim', 'bevel'], 'coaster' => ['remove_bg', 'grooves', 'flush', 'rim', 'bevel'], 'gingerbread' => ['eyelet', 'flush', 'bevel'], 'name_letter' => ['hang', 'stand', 'flush', 'bevel'], 'cookie' => ['remove_bg', 'hang', 'tray', 'flush'], 'topper' => ['flush'], 'tray' => ['remove_bg'], 'badge' => ['remove_bg', 'flush', 'rim', 'bevel'], 'medallion' => ['remove_bg', 'border', 'ironing'], 'photo_organizer' => ['remove_bg'], 'bag_charm' => ['remove_bg', 'flush', 'rim', 'bevel'], 'straw' => ['remove_bg', 'flush', 'rim'], 'opener' => ['remove_bg', 'flush', 'rim'], 'qr_keychain' => ['remove_bg'],
        'box' => ['lid', 'cable_slot'], 'phone_stand' => ['cable', 'screws'], 'cable_holder' => ['screws'], 'modular' => ['tray'], 'vase' => ['drainage', 'saucer'], 'sign' => ['keyring', 'border', 'bevel', 'two_color'], 'logo' => ['invert', 'bevel'], 'stamp' => ['invert'], 'stencil' => ['invert'], 'papel' => ['isolate', 'invert', 'scallop', 'string_holes'], 'notes' => ['pen', 'invert'], 'hair_tie' => ['invert'], 'candle_stand' => ['invert'], 'insert' => ['notch'], 'lightbox' => ['invert'], 'qr' => ['stand', 'hole', 'hidden'], 'cutter' => ['stamp', 'invert'], 'holder' => ['mount'], 'cap' => ['grip']];

    /** kind → field, flag or choice → [choice key, values it belongs to]; the form hides it for the other choices. The key may also be a flag, its values are then on | off. */
    public const WHEN = [
        'qr' => ['url' => ['content', ['web']], 'text' => ['content', ['text']], 'ssid' => ['content', ['wifi']], 'security' => ['content', ['wifi']], 'password' => ['security', ['wpa', 'wep']], 'hidden' => ['content', ['wifi']]],
        'qr_keychain' => ['url' => ['content', ['web']], 'text' => ['content', ['text']], 'bg_strength' => ['remove_bg', ['on']]],
        'beads' => ['relief' => ['style', ['raised']]],
        // a pair has a spacing and a tilt, one thing on top has neither; a band alone has nothing to size or to mount
        'headband' => ['spacing' => ['decoration', ['horns', 'cat', 'bunny', 'antlers', 'unicorn']], 'tilt' => ['decoration', ['horns', 'cat', 'bunny', 'antlers', 'unicorn']],
            'deco' => ['decoration', ['horns', 'cat', 'bunny', 'antlers', 'crown', 'halo', 'unicorn']], 'deco_t' => ['decoration', ['horns', 'cat', 'bunny', 'antlers', 'crown', 'halo', 'unicorn']],
            'mount' => ['decoration', ['horns', 'cat', 'bunny', 'antlers', 'crown', 'halo', 'unicorn']], 'fit' => ['mount', ['slot']]],
        // a cut-out is one thin sheet held by ties; a portrait lies on a backing and can be moved in its window
        'papel' => ['soften' => ['treatment', ['cutout']], 'thickness' => ['treatment', ['cutout']], 'bridge' => ['treatment', ['cutout']],
            'detail' => ['treatment', ['portrait']], 'trim' => ['treatment', ['portrait']], 'isolate' => ['treatment', ['portrait']], 'base' => ['treatment', ['portrait']], 'relief' => ['treatment', ['portrait']], 'backdrop' => ['treatment', ['portrait']],
            'portrait_scale' => ['treatment', ['portrait']], 'portrait_x' => ['treatment', ['portrait']], 'portrait_y' => ['treatment', ['portrait']], 'portrait_turn' => ['treatment', ['portrait']],
            'scallop_edge' => ['scallop', ['on']]],
        // a shape cut out or standing has no plate: what belongs to the plate shows only with it
        'logo' => ['bevel' => ['mode', ['cutout']], 'shape' => ['mode', ['relief', 'height']], 'plate' => ['mode', ['relief', 'height']], 'margin' => ['mode', ['relief', 'height']], 'base_h' => ['mode', ['standing']]],
        'cookie' => self::HANG_WHEN + self::SHAPE_WHEN, 'name_letter' => self::HANG_WHEN + self::SHAPE_WHEN,
        'medallion' => ['bg_strength' => ['remove_bg', ['on']], 'relief' => ['motif', ['raised']], 'depth' => ['motif', ['flush']], 'eye_hole' => ['hang', ['chain']], 'eye_wall' => ['hang', ['chain']], 'links' => ['hang', ['chain']], 'ribbon_w' => ['hang', ['ribbon']]], 'bag_charm' => self::FLUSH_DOWN_WHEN,
        // the clip and the tongue are always there: their place on the outline is not hidden behind a flag
        // along the straw the clip runs the whole side that touches it: there is no place on the outline to drag it to
        'straw' => ['bg_strength' => ['remove_bg', ['on']], 'relief' => ['flush', ['off']], 'eye_pos' => ['text_dir', ['across']]], 'opener' => ['bg_strength' => ['remove_bg', ['on']], 'relief' => ['flush', ['off']]],
        // one colour and no picture in the floor: what belongs to the picture's colours never shows ("none" is no value of the choice)
        'photo_organizer' => ['cell' => ['inside', ['grid']], 'hole_d' => ['inside', ['holes']], 'frame' => ['inside', ['none']], 'relief' => ['inside', ['none']], 'colors_n' => ['inside', ['none']]] + self::SHAPE_WHEN,
        'badge' => self::FLUSH_DOWN_WHEN + ['mag_d' => ['mount', ['glue']], 'mag_h' => ['mount', ['glue']]],
        // the step between colours means nothing in a floor ("none" is no value of the choice: the field never shows)
        'tray' => ['relief' => ['floor', ['none']], 'colors_n' => ['floor', ['engraved', 'colors']]] + self::SHAPE_WHEN,
        'topper' => self::SHAPE_WHEN, 'gingerbread' => self::SHAPE_WHEN, 'charm' => self::FLUSH_DOWN_WHEN + ['eye_at' => ['eyelet', ['on']]], 'keychain' => self::FLUSH_DOWN_WHEN, 'earrings' => self::FLUSH_DOWN_WHEN, 'ornament' => self::FLUSH_DOWN_WHEN, 'coaster' => self::FLUSH_DOWN_WHEN,
        'magnet' => self::FLUSH_DOWN_WHEN + ['disc' => ['mount', ['glue', 'press', 'through']], 'mag_d' => ['mount', ['glue', 'press', 'through']], 'mag_h' => ['mount', ['glue', 'press']], 'mag_gap' => ['mount', ['glue']]],
        'phone_stand' => ['width' => ['style', ['plate', 'wave', 'desk', 'wedge', 'wall', 'car', 'ribbed', 'flatpack', 'ribbon']], 'angle' => ['style', ['plate', 'wave', 'desk', 'wedge', 'ribbed', 'flatpack', 'ribbon', 'silhouette']],
            'back' => ['style', ['plate', 'wave', 'desk', 'ribbed', 'flatpack', 'ribbon', 'silhouette']], 'depth' => ['style', ['wedge']], 'vent' => ['style', ['car']],
            'thickness' => ['style', ['plate', 'wave', 'desk', 'wall', 'car', 'ribbed', 'flatpack', 'silhouette']], 'radius' => ['style', ['plate', 'wave', 'desk', 'wedge', 'wall', 'car']],
            'cable' => ['style', ['wave', 'desk', 'wedge', 'wall', 'car', 'ribbed']], 'screws' => ['style', ['wall']],
            'cutout' => ['style', ['plate', 'wave', 'desk', 'wall']], 'cutout_size' => ['cutout', ['shape']],      // (the page folds it away with the cut-out itself under the other types)
            'rib_pitch' => ['style', ['ribbed']], 'pattern' => ['style', ['flatpack']], 'band' => ['style', ['ribbon']], 'across' => ['style', ['silhouette']]],
        'vase' => ['drainage' => ['purpose', ['pot']], 'saucer' => ['purpose', ['pot']], 'ribs' => ['style', ['twist', 'ribs']], 'flute' => ['style', ['twist', 'ribs']], 'twist' => ['style', ['twist']],
            'flute_shape' => ['style', ['twist', 'ribs']], 'waists' => ['profile', ['neck']], 'waist_at' => ['profile', ['neck']], 'waist' => ['profile', ['neck']]],
        'sign' => ['shape' => ['style', ['emboss', 'engrave', 'outline']], 'radius' => ['shape', ['rounded']], 'border' => ['style', ['emboss', 'outline']], 'two_color' => ['style', ['emboss', 'outline', 'name']], 'ring_at' => ['keyring', ['on']],
            'bevel' => ['style', ['emboss', 'engrave', 'outline']], 'margin' => ['style', ['emboss', 'engrave', 'outline']],
            // a text that stands is letters and a foot: nothing is raised on it and nothing hangs
            'relief' => ['style', ['emboss', 'engrave', 'outline', 'name']], 'keyring' => ['style', ['emboss', 'engrave', 'outline', 'name', 'picture']],
            // only a sign that is a picture has a width of its own and layers of colours
            'width' => ['style', ['picture']], 'colors_n' => ['style', ['picture']], 'smooth' => ['style', ['picture']]],
        'holder' => ['obj_d' => ['style', ['cradle', 'pocket', 'hook']], 'height' => ['style', ['cradle', 'pocket', 'clip']], 'hook_h' => ['style', ['hook']], 'bend' => ['style', ['hook']],
            'edge' => ['style', ['hook', 'clip']], 'holes' => ['mount', ['on']], 'radius' => ['style', ['cradle', 'pocket']], 'clearance' => ['style', ['cradle', 'pocket', 'hook']]],
        'cap' => ['size_b' => ['shape', ['rect']], 'pitch' => ['style', ['thread']], 'grip' => ['style', ['push', 'thread']], 'head' => ['style', ['push']], 'edge' => ['head', ['flat']], 'seal' => ['style', ['push', 'thread']], 'mouth' => ['seal', ['lip']],
            'thread' => ['style', ['thread']], 'outer' => ['style', ['push', 'thread']]],
    ];

    /**
     * kind → choice → value → the fields it stands for. Choosing a value writes them into the form; a field edited by
     * hand puts the choice back to its first value. The server writes them too, so a saved design is consistent.
     * Threads: PET PCO 1881 (27.43 over the thread, pitch 2.7) and ISO metric coarse (major diameter, pitch).
     */
    public const FILLS = [
        // the discs sold everywhere: diameter × height
        'magnet' => ['disc' => ['d6x2' => ['mag_d' => 6, 'mag_h' => 2], 'd8x3' => ['mag_d' => 8, 'mag_h' => 3], 'd10x2' => ['mag_d' => 10, 'mag_h' => 2], 'd12x3' => ['mag_d' => 12, 'mag_h' => 3],
            'd15x3' => ['mag_d' => 15, 'mag_h' => 3], 'd20x3' => ['mag_d' => 20, 'mag_h' => 3]]],
        // drinking straws by their outer diameter: a thin one, the common one, a bubble tea straw
        'straw' => ['straw_size' => ['s6' => ['straw_d' => 6], 's8' => ['straw_d' => 8], 's12' => ['straw_d' => 12]]],
        // heads by age: a child of 3 to 6, a schoolchild, an adult (the circumference in cm)
        'headband' => ['head_size' => ['child' => ['head' => 51], 'kid' => ['head' => 54], 'adult' => ['head' => 57]]],
        'cap' => ['thread' => [
            'pet28' => ['size_a' => 27.4, 'pitch' => 2.7],
            'm6' => ['size_a' => 6, 'pitch' => 1], 'm8' => ['size_a' => 8, 'pitch' => 1.25], 'm10' => ['size_a' => 10, 'pitch' => 1.5], 'm12' => ['size_a' => 12, 'pitch' => 1.75],
            'm14' => ['size_a' => 14, 'pitch' => 2], 'm16' => ['size_a' => 16, 'pitch' => 2], 'm20' => ['size_a' => 20, 'pitch' => 2.5], 'm24' => ['size_a' => 24, 'pitch' => 3], 'm30' => ['size_a' => 30, 'pitch' => 3.5],
        ]],
    ];

    /** flags that start switched on */
    public const FLAGS_ON = ['cable', 'window', 'drainage', 'saucer', 'border', 'stamp', 'mount', 'grip', 'remove_bg', 'eyelet', 'base', 'two_sides', 'scallop', 'string_holes', 'pen', 'notch', 'isolate', 'ironing', 'teeth'];

    /** things that hang only when asked to (a biscuit, a big letter): the eyelet's sizes show with the tick */
    private const HANG_WHEN = ['eye_pos' => ['hang', ['on']], 'eye_hole' => ['hang', ['on']], 'eye_wall' => ['hang', ['on']]];

    /** the headband's usual filaments: black, white and gold, any spool of that name, a built-in colour without a farm */
    private const HB_BLACK = ['01_PLA+_cerny', 'name:černá', 'black'];

    private const HB_WHITE = ['02_PLA+_bily', 'name:bílá', 'white'];

    private const HB_GOLD = ['39_PLA_Silk_zlata_Silk_Gold', 'name:zlatá', 'yellow'];

    /** a medal's number and rim: red Silk, else red PLA+, a built-in red without a farm (Roman, 19 Oct 2026) */
    private const MEDAL_MOTIF = ['44_PLA_Silk_cervena_Silk_Red', '05_PLA+_cerveny', 'name:silk red', 'red'];

    /** the coaster's rim and motif: black PLA+, any black spool, a built-in black without a farm */
    private const COASTER_DARK = ['01_PLA+_cerny', 'name:černá', 'black'];

    /** the straw topper: a red plate, any red spool, a built-in red without a farm; its letters white */
    private const STRAW_PLATE = ['05_PLA+_cerveny', 'name:červená', 'red'];

    private const STRAW_LETTERS = ['02_PLA+_bily', 'name:bílá', 'white'];

    /** the box and its lid: Silk copper, any copper spool, a built-in brown without a farm */
    private const BOX_COPPER = ['40_PLA_Silk_medena_Silk_Copper', 'name:měděná', 'brown'];

    /** Flat plates whose flush colours print face down, smooth from the bed (shape_kinds.py FLUSH_DOWN, docs/P.md §11). */
    public const FLUSH_DOWN = ['charm', 'keychain', 'earrings', 'ornament', 'magnet', 'coaster', 'badge', 'bag_charm'];

    // the edge on the bed cannot be chamfered: with the colours flush a plate has no bevel to offer
    private const FLUSH_DOWN_WHEN = self::SHAPE_WHEN + ['bevel' => ['flush', ['off']]];

    private const SHAPE_WHEN = ['bg_strength' => ['remove_bg', ['on']], 'eye_pos' => ['eyelet', ['on']], 'eye_hole' => ['eyelet', ['on']], 'eye_wall' => ['eyelet', ['on']], 'relief' => ['flush', ['off']]];

    public const PRESETS = [
        // a headband for each costume: the decoration and the two filaments it is usually made in (the band, the decoration)
        'headband' => [
            'hb_horns' => ['decoration' => 'horns', 'part_colors' => ['body' => self::HB_BLACK, 'details' => ['05_PLA+_cerveny', 'name:červená', 'red']]],
            'hb_cat' => ['decoration' => 'cat', 'part_colors' => ['body' => self::HB_BLACK, 'details' => self::HB_BLACK]],
            'hb_bunny' => ['decoration' => 'bunny', 'part_colors' => ['body' => self::HB_WHITE, 'details' => self::HB_WHITE]],
            'hb_antlers' => ['decoration' => 'antlers', 'part_colors' => ['body' => ['name:červená', 'red'], 'details' => ['name:hnědá', 'brown']]],
            'hb_crown' => ['decoration' => 'crown', 'part_colors' => ['body' => self::HB_GOLD, 'details' => self::HB_GOLD]],
            'hb_halo' => ['decoration' => 'halo', 'part_colors' => ['body' => self::HB_WHITE, 'details' => self::HB_GOLD]],
            'hb_unicorn' => ['decoration' => 'unicorn', 'part_colors' => ['body' => self::HB_WHITE, 'details' => self::HB_GOLD]],
        ],
        // a medal for each place: the number in its metal, the plate dark so it shines. A colour is a list of spools, the
        // first the farm has is taken (presets()); "name:" looks a spool up by its name, a built-in name stands in without a farm
        'medallion' => [
            'place1' => ['line1' => '1', 'typeface' => 'archivo', 'part_colors' => ['body' => ['39_PLA_Silk_zlata_Silk_Gold', 'name:silk gold', 'yellow'], 'color_1' => self::MEDAL_MOTIF]],
            'place2' => ['line1' => '2', 'typeface' => 'archivo', 'part_colors' => ['body' => ['43_PLA_Silk_stribrna_Silk_Silver', 'name:silk silver', 'grey'], 'color_1' => self::MEDAL_MOTIF]],
            'place3' => ['line1' => '3', 'typeface' => 'archivo', 'part_colors' => ['body' => ['name:marrakech', 'name:marrákeš', '40_PLA_Silk_medena_Silk_Copper', 'name:silk copper', 'orange'], 'color_1' => self::MEDAL_MOTIF]],
        ],
        // the charm opens with our own logo, as Roman set it up (31 Oct 2026): a grey plate following the picture. Its colours
        // are the automatic ones of the picture. Since 1 Dec 2026 the eyelet sits on top above the centre of mass (`eye_at`),
        // not at a share of the outline (it was 42 % of this one): the page that was the key ring is this tool now. The second
        // start is a name on a plate, no picture (a key ring tag): `artwork` empty takes the logo away
        'charm' => [
            'matplace' => ['artwork' => 'lib:colour/matplace', 'line1' => '', 'line2' => '', 'body' => 'image', 'width' => 60, 'thickness' => 3, 'frame' => 1.7,
                'eyelet' => true, 'eye_at' => 'top', 'eye_hole' => 4.5, 'remove_bg' => true, 'bg_strength' => 25, 'smooth' => 0.3, 'colors_n' => 4, 'relief' => 0.8,
                'bevel' => false, 'flush' => false, 'rim' => false, 'part_colors' => ['body' => ['12_PLA+_sedy', 'name:šedá', 'grey']]],
            'name' => ['artwork' => '', 'line1' => 'Jana', 'line2' => '', 'body' => 'rect', 'typeface' => 'sans', 'width' => 60, 'thickness' => 3, 'frame' => 1.2,
                'eyelet' => true, 'eye_at' => 'top', 'eye_hole' => 5, 'remove_bg' => false, 'colors_n' => 4, 'relief' => 0.6,
                'bevel' => false, 'flush' => false, 'rim' => false, 'part_colors' => ['body' => ['name:modrá', 'blue'], 'color_1' => self::STRAW_LETTERS]],
        ],
        // a key ring for a firm: its logo, its address in the code; a white plate, so the code takes the logo's dark green
        // and the whole piece is four filaments, what the farm's machines hold
        'qr_keychain' => [
            'matplace' => ['artwork' => 'lib:colour/matplace', 'line1' => '', 'body' => 'tag', 'width' => 50, 'thickness' => 2.6, 'frame' => 2.5, 'eye_hole' => 5,
                'remove_bg' => true, 'bg_strength' => 25, 'smooth' => 0.3, 'colors_n' => 3, 'relief' => 0.6, 'part_colors' => ['body' => self::STRAW_LETTERS]],
            'name' => ['artwork' => '', 'line1' => 'Jana', 'body' => 'tag', 'typeface' => 'sans', 'width' => 50, 'thickness' => 2.6, 'frame' => 2.5, 'eye_hole' => 5,
                'remove_bg' => false, 'relief' => 0.6, 'part_colors' => ['body' => ['name:modrá', 'blue'], 'color_1' => self::STRAW_LETTERS]],
        ],
        // the bag charm opens like the charm: our own logo in its shape and colours (1 Dec 2026, Roman), 55 mm so that no line of the
        // logo is thinner than the printer draws; the second start is a name on a plate. The pin is the tool's own (`bag_hole`)
        'bag_charm' => [
            'matplace' => ['artwork' => 'lib:colour/matplace', 'line1' => '', 'line2' => '', 'body' => 'image', 'width' => 55, 'thickness' => 5, 'frame' => 1.5,
                'remove_bg' => true, 'bg_strength' => 25, 'smooth' => 0.3, 'colors_n' => 4, 'relief' => 0.8, 'bevel' => false, 'flush' => false, 'rim' => false,
                'bag_hole' => 12, 'bag_wall' => 4, 'part_colors' => ['body' => ['12_PLA+_sedy', 'name:šedá', 'grey']]],
            'name' => ['artwork' => '', 'line1' => 'Ema', 'line2' => '', 'body' => 'rect', 'typeface' => 'sans', 'width' => 55, 'thickness' => 5, 'frame' => 1.5,
                'remove_bg' => false, 'bevel' => false, 'flush' => false, 'rim' => false, 'bag_hole' => 12, 'bag_wall' => 4,
                'part_colors' => ['body' => ['name:modrá', 'blue'], 'color_1' => self::STRAW_LETTERS]],
        ],
        // the coaster opens as a finished thing (Roman, 29 Oct 2026): a golfer flush in a beige disc with a black rim,
        // grooves below, printed face down. A visitor sees a product first and changes what they want; the other
        // tools get such a start one by one
        // since 14 Nov 2026 the page opens with our own logo instead (Roman): a square beige plate, the logo flush, a black
        // rim; the golfer stays as the second start
        'coaster' => [
            'matplace' => ['artwork' => 'lib:colour/matplace', 'line1' => '', 'line2' => '', 'body' => 'square', 'width' => 100, 'thickness' => 4, 'frame' => 2, 'colors_n' => 4,
                'remove_bg' => true, 'bg_strength' => 30, 'smooth' => 0.3, 'grooves' => true, 'flush' => true, 'rim' => true, 'bevel' => false,
                'part_colors' => ['body' => ['13_PLA+_bezovy', 'PLA+_Beige', 'name:béžová', 'white'], 'rim' => self::COASTER_DARK, 'color_1' => self::COASTER_DARK]],
            'golf' => ['artwork' => 'lib:sport/golfer', 'body' => 'circle', 'width' => 100, 'thickness' => 4, 'frame' => 2, 'colors_n' => 4,
                'remove_bg' => true, 'grooves' => true, 'flush' => true, 'rim' => true, 'bevel' => false,
                'part_colors' => ['body' => ['13_PLA+_bezovy', 'PLA+_Beige', 'name:béžová', 'white'], 'rim' => self::COASTER_DARK, 'color_1' => self::COASTER_DARK]],
        ],
        // the box opens with its lid on, both parts copper (Roman, 29 Oct 2026): the sizes are the fields' own defaults
        'box' => [
            'lidded' => ['lid' => true, 'cable_slot' => false, 'part_colors' => ['body' => self::BOX_COPPER, 'lid' => self::BOX_COPPER]],
        ],
        // the straw topper opens as a name along a common straw (Roman, 29 Oct 2026): white letters on a red plate, the
        // clip along the whole name. A short name: twelve letters still print, three show what it is at once
        'straw' => [
            'ela' => ['line1' => 'Ela', 'line2' => '', 'body' => 'image', 'text_dir' => 'along', 'straw_size' => 's8', 'straw_d' => 8, 'typeface' => 'sans',
                'width' => 40, 'thickness' => 3, 'frame' => 1.5, 'flush' => false, 'rim' => false,
                'part_colors' => ['body' => self::STRAW_PLATE, 'color_1' => self::STRAW_LETTERS]],
        ],
        // compositions to start from; colours are named, each becomes the farm's nearest spool. The last four are the
        // products of the forms (nameplate, key ring, ornament, big letter), for a visitor who wants to lay them out by hand
        'compose' => [
            'cloud' => ['base' => 'none', 'thickness' => 3, 'step' => 0.8, 'layers' => [
                ['kind' => 'shape', 'shape' => 'cloud', 'x' => 0, 'y' => 0, 'w' => 100, 'code' => 'white'],
                ['kind' => 'text', 'text' => 'Ela', 'typeface' => 'script', 'x' => 6, 'y' => -5, 'w' => 48, 'code' => 'blue'],
                ['kind' => 'art', 'art' => 'lib:hearts-stars/star', 'x' => -30, 'y' => 8, 'w' => 18, 'turn' => 15, 'code' => 'yellow'],
            ]],
            'topper' => ['base' => 'sticks', 'spike' => 60, 'thickness' => 3, 'step' => 0.8, 'layers' => [
                ['kind' => 'text', 'text' => '2', 'typeface' => 'archivo', 'x' => 0, 'y' => 0, 'w' => 62, 'code' => 'red'],
                ['kind' => 'text', 'text' => 'Olivia', 'typeface' => 'script', 'x' => 0, 'y' => -6, 'w' => 92, 'code' => 'white'],
            ]],
            'tag' => ['base' => 'eyelet', 'eye_hole' => 4, 'thickness' => 3, 'step' => 0.8, 'layers' => [
                ['kind' => 'shape', 'shape' => 'heart', 'x' => 0, 'y' => 0, 'w' => 60, 'code' => 'red'],
                ['kind' => 'text', 'text' => 'Ema', 'typeface' => 'lobster', 'x' => 0, 'y' => 4, 'w' => 34, 'code' => 'white'],
            ]],
            'plate' => ['base' => 'none', 'thickness' => 3, 'step' => 0.8, 'layers' => [
                ['kind' => 'shape', 'shape' => 'hexagon', 'x' => 0, 'y' => 0, 'w' => 120, 'code' => 'black'],
                ['kind' => 'text', 'text' => 'Adéla', 'typeface' => 'baloo', 'x' => 10, 'y' => 0, 'w' => 58, 'code' => 'white'],
                ['kind' => 'art', 'art' => 'lib:hearts-stars/star', 'x' => -36, 'y' => 0, 'w' => 20, 'code' => 'yellow'],
            ]],
            'keyring' => ['base' => 'eyelet', 'eye_hole' => 4, 'thickness' => 3, 'step' => 0.8, 'layers' => [
                ['kind' => 'shape', 'shape' => 'bone', 'x' => 0, 'y' => 0, 'w' => 70, 'code' => 'blue'],
                ['kind' => 'text', 'text' => 'Rex', 'typeface' => 'archivo', 'x' => 0, 'y' => 0, 'w' => 28, 'code' => 'white'],
            ]],
            'bauble' => ['base' => 'eyelet', 'eye_hole' => 4, 'thickness' => 2.4, 'step' => 0.8, 'layers' => [
                ['kind' => 'shape', 'shape' => 'circle', 'x' => 0, 'y' => 0, 'w' => 70, 'code' => 'red'],
                ['kind' => 'art', 'art' => 'lib:holidays/christmas-tree', 'x' => 0, 'y' => 7, 'w' => 28, 'code' => 'white'],
                ['kind' => 'text', 'text' => '2026', 'typeface' => 'archivo', 'x' => 0, 'y' => -20, 'w' => 26, 'code' => 'white'],
            ]],
            'initial' => ['base' => 'none', 'thickness' => 6, 'step' => 1.2, 'layers' => [
                // the name runs across the letter and out of it on both sides, as such monograms are made
                ['kind' => 'text', 'text' => 'E', 'typeface' => 'archivo', 'x' => 0, 'y' => 0, 'w' => 80, 'code' => 'black'],
                ['kind' => 'text', 'text' => 'Ema', 'typeface' => 'script', 'x' => 0, 'y' => -4, 'w' => 116, 'code' => 'red'],
            ]],
        ],
        // the outline alone, pulled up: what "SVG to STL" means (its page /tools/svg-to-stl opens the logo tool with this)
        'logo' => ['extrude' => ['mode' => 'cutout', 'thickness' => 5, 'bevel' => false]],
        'vase' => [
            'spiral' => ['style' => 'twist', 'profile' => 'neck', 'height' => 180, 'top_d' => 62, 'bottom_d' => 54, 'ribs' => 18, 'flute' => 18, 'twist' => 200],
            'ribs' => ['style' => 'ribs', 'profile' => 'neck', 'height' => 170, 'top_d' => 70, 'bottom_d' => 60, 'ribs' => 18, 'flute' => 16],
            'smooth' => ['style' => 'smooth', 'profile' => 'neck', 'height' => 160, 'top_d' => 70, 'bottom_d' => 58],
            // the page opens with this one (Roman, 29 Oct 2026): a twisted cone with round flutes, drainage and saucer on.
            // Roman set 200°, which leans the flutes 65° off vertical and the page warns (steep_twist, creative_kinds.py);
            // 120° leans them 52° and opens clean (ToolPageTest: no warning before the visitor changed anything)
            'pot' => ['purpose' => 'pot', 'style' => 'twist', 'profile' => 'cone', 'flute_shape' => 'round', 'height' => 80, 'top_d' => 90, 'bottom_d' => 60, 'ribs' => 16, 'flute' => 10, 'twist' => 120],
        ],
        // gifts with a text: the same sign tool, four starting points (the landing page /gifts links to them)
        'sign' => [
            // a plate in a shape with a picture next to the name: what the card "nameplate" (/tools/nameplate) opens with
            'shaped' => ['style' => 'emboss', 'shape' => 'cloud', 'text_height' => 14, 'thickness' => 3, 'relief' => 1.2, 'margin' => 3, 'keyring' => false, 'border' => true, 'bevel' => false, 'two_color' => true, 'motif_at' => 'left'],
            // thick letters on a foot: what the card "text" (/tools/text) opens with
            'stand' => ['style' => 'stand', 'shape' => 'rect', 'typeface' => 'archivo', 'text_height' => 30, 'thickness' => 12, 'keyring' => false, 'border' => false, 'bevel' => false, 'two_color' => false],
            'name' => ['style' => 'name', 'typeface' => 'script', 'text_height' => 14, 'thickness' => 3, 'relief' => 1, 'keyring' => true, 'border' => false, 'bevel' => false, 'two_color' => false],
            'keyring' => ['style' => 'emboss', 'shape' => 'rounded', 'text_height' => 8, 'thickness' => 3, 'relief' => 1, 'margin' => 4, 'radius' => 6, 'keyring' => true, 'border' => true, 'bevel' => false, 'two_color' => true],
            'door' => ['style' => 'emboss', 'shape' => 'rounded', 'text_height' => 22, 'thickness' => 3, 'relief' => 1.4, 'margin' => 8, 'radius' => 8, 'keyring' => false, 'border' => true, 'bevel' => false, 'two_color' => true],
            'nametag' => ['style' => 'engrave', 'shape' => 'rect', 'text_height' => 10, 'thickness' => 2.4, 'relief' => 0.8, 'margin' => 4, 'keyring' => false, 'border' => false, 'bevel' => true, 'two_color' => false],
            // letters 16 mm tall: at 12 the outline round them was thinner than a printer draws cleanly, and the preset warned
            'ornament' => ['style' => 'outline', 'shape' => 'oval', 'text_height' => 16, 'thickness' => 3, 'relief' => 1.2, 'margin' => 6, 'keyring' => true, 'border' => true, 'bevel' => false, 'two_color' => true],
        ],
        'cap' => [
            // PCO 1881: 27.4 over the thread, 21.7 inside the mouth; the lip seals, the thread only holds
            'pet' => ['style' => 'thread', 'thread' => 'pet28', 'shape' => 'round', 'size_a' => 27.4, 'height' => 12, 'pitch' => 2.7, 'wall' => 2, 'top' => 2, 'clearance' => 0.3, 'seal' => 'lip', 'mouth' => 21.7, 'outer' => 0],
            'pipe' => ['style' => 'plug', 'shape' => 'round', 'size_a' => 40, 'height' => 15, 'wall' => 2, 'top' => 2, 'clearance' => 0.2],
            'profile' => ['style' => 'plug', 'shape' => 'rect', 'size_a' => 36, 'size_b' => 16, 'height' => 15, 'wall' => 2, 'top' => 2, 'clearance' => 0.2],
            'jar' => ['style' => 'push', 'shape' => 'round', 'size_a' => 70, 'height' => 14, 'wall' => 2, 'top' => 2, 'clearance' => 0.3],
        ],
        'holder' => [
            'remote' => ['style' => 'cradle', 'obj_w' => 50, 'obj_d' => 22, 'height' => 70],
            // the page opens with this one (Roman, 29 Oct 2026): a bottle in a cradle, hung on a screw in the wall
            'bottle' => ['style' => 'cradle', 'holes' => 'keyhole', 'obj_w' => 75, 'obj_d' => 75, 'height' => 90, 'radius' => 12],
            'headphones' => ['style' => 'hook', 'obj_w' => 35, 'obj_d' => 45, 'hook_h' => 25, 'bend' => 15],
            'broom' => ['style' => 'clip', 'obj_w' => 24, 'height' => 25],
        ],
        'organizer' => [
            'drawer' => ['width' => 300, 'depth' => 200, 'height' => 45, 'rows' => 2, 'cols' => 4, 'radius' => 4, 'wall' => 1.6, 'floor' => 1.2],
            'office' => ['width' => 200, 'depth' => 100, 'height' => 60, 'rows' => 1, 'cols' => 3, 'wall' => 1.6, 'floor' => 1.2],
            'parts' => ['width' => 160, 'depth' => 120, 'height' => 25, 'rows' => 4, 'cols' => 5, 'wall' => 1.2, 'floor' => 1.0],
        ],
    ];

    public const MAX_HOLES = 8;

    public const MAX_BINS = 24;

    public const COLORS = ['white', 'black', 'grey', 'brown', 'red', 'blue', 'green', 'yellow', 'orange'];

    /**
     * The built-in colours as the preview paints them (FILAMENT in resources/js/calc/viewer.ts). A colour field carries
     * one of these names (designs from before the farm's catalogue, a site without a farm) or the `code` of a spool
     * in farm_colors: App\Domain\Farm\Palette knows both and is the one place that says what a colour looks like.
     */
    public const COLOR_HEX = Palette::BUILT_IN;

    /** A choice that is a filament colour: any colour of the palette is allowed, its hex is stored next to it. */
    public static function isColor(string $choice): bool
    {
        return str_ends_with($choice, '_color');
    }

    public function __construct(private readonly PythonTool $python) {}

    public function available(): bool
    {
        return $this->python->available();
    }

    /**
     * Parts printed separately (the box and its lid, the four parts of an illuminated sign…); [] when the product is one body.
     *
     * @return list<string>
     */
    public static function partsOf(string $kind, array $p): array
    {
        return match ($kind) {
            'box' => ! empty($p['lid']) ? ['body', 'lid'] : [],
            'vase' => ($p['purpose'] ?? '') === 'pot' && ! empty($p['saucer']) ? ['body', 'saucer'] : [],
            'stamp' => ($p['handle'] ?? '') === 'knob' ? ['body', 'handle'] : [],
            'logo' => ($p['mode'] ?? '') === 'standing' ? ['body', 'stand'] : [],
            'notes', 'candle_stand' => ['body', 'stand'],
            // the band and what is pushed into its pockets; grown together they are one piece
            'headband' => ($p['mount'] ?? 'slot') === 'slot' && ($p['decoration'] ?? 'horns') !== 'none' ? ['body', 'details'] : [],
            'hair_tie' => ['body', 'stand', 'post'],                                                  // the figure, the base, and the post pushed through it from below
            // the flat-pack stand is a plate and a leg, the Z band a band and its stripe (docs/AA.md)
            'phone_stand' => match ($p['style'] ?? 'plate') {
                'flatpack' => ['body', 'stand'], 'ribbon' => ['body', 'stripe'], default => []
            },
            'papel' => ($p['treatment'] ?? 'cutout') === 'portrait' ? ['body', 'details'] : [],             // the backing and what lies on it: two colours, one print
            'compose' => array_values(array_filter((array) ($p['parts'] ?? []), fn ($part) => is_string($part) && preg_match('/^(layer_\d{1,2}|decor_[1-6])$/', $part))),
            'sign' => ! empty($p['two_color']) && ! in_array($p['style'] ?? 'emboss', ['engrave', 'stand', 'picture'], true) ? ['plate', 'text'] : [],
            'qr' => ! empty($p['stand']) ? ['body', 'stand'] : [],
            'lightbox' => ['body', 'face', 'diffuser', 'back'],
            'beads' => ($p['style'] ?? 'raised') === 'raised' ? ['body', 'text'] : [],                  // the beads and the letters raised on them: two colours
            'cutter' => array_values(array_intersect((array) ($p['parts'] ?? []), ['body', 'stamp'])),   // the stamp exists only when the drawing had inner lines: the tool says so
            'modular' => array_merge(! empty($p['tray']) ? ['tray'] : [], array_values(array_unique(array_map(fn ($b) => 'bin_'.$b['w'].'x'.$b['h'], (array) ($p['bins'] ?? []))))),
            // a picture in colours: the plate, every colour and the rim, as the tool listed them
            'charm', 'keychain', 'earrings', 'ornament', 'magnet', 'coaster', 'gingerbread', 'name_letter', 'cookie', 'topper', 'tray', 'badge', 'medallion', 'photo_organizer', 'bag_charm', 'straw', 'opener', 'qr_keychain' => array_values(array_filter((array) ($p['parts'] ?? []), fn ($part) => is_string($part) && preg_match('/^(body|rim|qr|color_[1-8]|icing_[1-6]|decor_[1-6])$/', $part))),
            default => [],
        };
    }

    /**
     * The rules of the list of decorations: the same for every kind that takes them.
     *
     * @return array<string, list<mixed>>
     */
    public static function decorRules(mixed $color): array
    {
        $f = self::DECOR_FIELDS;
        $depth = [min(array_column(self::DECOR_DEPTH, 0)), max(array_column(self::DECOR_DEPTH, 1))];
        $rules = [
            'params.decor' => ['nullable', 'array', 'max:'.self::MAX_DECOR],
            'params.decor.*.kind' => ['required', Rule::in(self::DECOR_KINDS)],
            'params.decor.*.face' => ['nullable', Rule::in(self::DECOR_FACES)],
            'params.decor.*.mode' => ['nullable', Rule::in(self::DECOR_MODES)],
            'params.decor.*.depth' => ['nullable', 'numeric', 'min:'.$depth[0], 'max:'.$depth[1]],
            'params.decor.*.color' => ['nullable'],
            'params.decor.*.lines' => ['nullable', 'array', 'max:3'],
            'params.decor.*.lines.*' => ['nullable', 'string', 'max:'.self::DECOR_LINE],
            'params.decor.*.typeface' => ['nullable', Rule::in(array_keys(self::FONTS))],
            'params.decor.*.image' => ['nullable', 'string', 'regex:'.Artwork::REF],
            'params.decor.*.image_name' => ['nullable', 'string', 'max:120'],
            'params.decor.*.frame' => ['nullable', Rule::in(self::DECOR_FRAMES)],
            'params.decor.*.background' => ['nullable', Rule::in(self::DECOR_BACKGROUNDS)],
            'params.decor.*.invert' => ['nullable', 'boolean'],
        ];
        foreach ($f as $key => [$min, $max]) {
            $rules['params.decor.*.'.$key] = ['nullable', 'numeric', 'min:'.$min, 'max:'.$max];
        }

        return $rules;
    }

    /**
     * The list of decorations as it is stored and handed to the tool: known keys only, numbers inside their limits,
     * the depth of each kind inside its own, the colour with its look. An entry that shows nothing yet (a text without
     * a line, a photo or a logo without a picture) is left out: the panel adds an empty one before it is filled.
     *
     * @return list<array<string, mixed>>
     */
    public static function cleanDecor(array $items): array
    {
        $palette = app(Palette::class);
        $out = [];
        foreach (array_slice($items, 0, self::MAX_DECOR) as $d) {
            if (! is_array($d) || ! in_array($d['kind'] ?? null, self::DECOR_KINDS, true)) {
                continue;
            }
            $kind = $d['kind'];
            $num = fn (string $k, float $min, float $max, float $default): float => round(min($max, max($min, is_numeric($d[$k] ?? null) ? (float) $d[$k] : $default)), 2);
            [$lo, $hi, $deep] = self::DECOR_DEPTH[$kind];
            $item = [
                'kind' => $kind,
                'face' => in_array($d['face'] ?? null, self::DECOR_FACES, true) ? $d['face'] : 'front',
                'x' => $num('x', ...self::DECOR_FIELDS['x']), 'y' => $num('y', ...self::DECOR_FIELDS['y']),
                'size' => $num('size', self::DECOR_FIELDS['size'][0], self::DECOR_FIELDS['size'][1], $kind === 'photo' ? 70 : 60),
                'turn' => $num('turn', ...self::DECOR_FIELDS['turn']),
                'mode' => in_array($d['mode'] ?? null, self::DECOR_MODES, true) ? $d['mode'] : 'raised',
                'depth' => round(round($num('depth', $lo, $hi, $deep) / 0.2) * 0.2, 2),
                'color' => null,
            ];
            $code = is_array($d['color'] ?? null) ? ($d['color']['code'] ?? null) : ($d['color'] ?? null);
            if (is_string($code) && $code !== '' && $palette->has($code)) {
                $item['color'] = ['code' => Palette::canonical($code), 'hex' => $palette->hex($code)];
            }
            if ($kind === 'text') {
                $lines = array_values(array_filter(array_map(fn ($l) => mb_substr(trim((string) (is_scalar($l) ? $l : '')), 0, self::DECOR_LINE), array_slice((array) ($d['lines'] ?? []), 0, 3)), fn ($l) => $l !== ''));
                if (! $lines) {
                    continue;
                }
                $item['lines'] = $lines;
                $item['typeface'] = isset(self::FONTS[$d['typeface'] ?? '']) ? $d['typeface'] : 'archivo';
            } else {
                if (! is_string($d['image'] ?? null) || ! preg_match(Artwork::REF, $d['image'])) {
                    continue;
                }
                $item['image'] = $d['image'];
                $item['image_name'] = mb_substr((string) ($d['image_name'] ?? ''), 0, 120);
                $item['invert'] = filter_var($d['invert'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($kind === 'photo') {
                    $item['frame'] = in_array($d['frame'] ?? null, self::DECOR_FRAMES, true) ? $d['frame'] : 'circle';
                    $item['contrast'] = $num('contrast', ...self::DECOR_FIELDS['contrast']);
                    $item['smooth'] = $num('smooth', ...self::DECOR_FIELDS['smooth']);
                    $item['background'] = in_array($d['background'] ?? null, self::DECOR_BACKGROUNDS, true) ? $d['background'] : 'keep';
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /** Laravel rules for one kind (used by the API; the same numbers are printed into the form as min/max). */
    public static function rules(string $kind): array
    {
        $rules = [];
        foreach (self::FIELDS[$kind] as $key => [$min, $max, , $step]) {
            $rules['params.'.$key] = ['nullable', $step === 1 ? 'integer' : 'numeric', 'min:'.$min, 'max:'.$max];
        }
        foreach (self::FLAGS[$kind] ?? [] as $flag) {
            $rules['params.'.$flag] = ['nullable', 'boolean'];
        }
        $color = Palette::rule();            // a free colour, a spool's code or a built-in name: the one rule of every colour field
        foreach (self::choicesOf($kind) as $key => $options) {
            $rules['params.'.$key] = ['nullable', self::isColor($key) ? $color : Rule::in($options)];
        }
        foreach (self::TEXTS[$kind] ?? [] as $key => [$max, $required]) {
            // (a sign that is a picture needs no text: it is only its caption)
            $rules['params.'.$key] = $required && $kind === 'sign' ? ['required_unless:params.style,picture', 'nullable', 'string', 'max:'.$max] : [$required ? 'required' : 'nullable', 'string', 'max:'.$max];
        }
        // the colour each separately printed part is meant to have (the colours section of the tool page)
        $rules['params.part_colors'] = ['nullable', 'array', 'max:16'];
        $rules['params.part_colors.*'] = ['nullable', $color];
        if (in_array($kind, self::ARTWORK, true)) {
            $rules['params.artwork'] = ['nullable', 'string', 'regex:'.Artwork::REF];
        }
        if (isset(self::FAMILY[$kind]) || isset(self::FAMILY_WHEN[$kind])) {
            // colours of the picture the visitor joined into one, and their order from the bottom up (numbers of the list shown)
            $rules += [
                'params.merge' => ['nullable', 'array', 'max:8'], 'params.merge.*' => ['array', 'size:2'], 'params.merge.*.*' => ['integer', 'min:1', 'max:8'],
                'params.order' => ['nullable', 'array', 'max:8'], 'params.order.*' => ['integer', 'min:1', 'max:8'],
            ];
        }
        if (in_array($kind, self::DECOR, true)) {
            $rules += self::decorRules($color);
        }
        if ($kind === 'cookie') {
            // icing drawn by hand: every stroke a filament, a width, a nib and its points in shares of the picture's width
            $rules += [
                'params.strokes' => ['nullable', 'array', 'max:'.self::MAX_STROKES],
                'params.strokes.*.c' => ['required', $color],
                'params.strokes.*.w' => ['required', 'numeric', 'min:1.5', 'max:4'],
                'params.strokes.*.t' => ['required', 'in:round,flat,dots,candy,sprinkles'],
                'params.strokes.*.p' => ['required', 'array', 'min:1', 'max:'.self::MAX_STROKE_POINTS],
                'params.strokes.*.p.*' => ['array', 'size:2'],
                'params.strokes.*.p.*.*' => ['numeric', 'min:-1', 'max:4'],
            ];
        }
        if ($kind === 'modular') {
            $rules += [
                'params.bins' => ['required', 'array', 'min:1', 'max:'.self::MAX_BINS],
                'params.bins.*.x' => ['required', 'integer', 'min:0', 'max:11'],
                'params.bins.*.y' => ['required', 'integer', 'min:0', 'max:11'],
                'params.bins.*.w' => ['required', 'integer', 'min:1', 'max:12'],
                'params.bins.*.h' => ['required', 'integer', 'min:1', 'max:12'],
                'params.bins.*.color' => ['nullable', $color],
            ];
        }
        if ($kind === 'compose') {
            // the layers from the bottom up: a text, a picture (of the library or an upload) or a shape, where it lies, how wide, turned how, in which filament
            $rules += [
                'params.layers' => ['required', 'array', 'min:1', 'max:'.self::MAX_LAYERS],
                'params.layers.*.kind' => ['required', 'in:text,art,shape'],
                'params.layers.*.text' => ['nullable', 'string', 'max:40'],
                'params.layers.*.typeface' => ['nullable', Rule::in(array_keys(self::FONTS))],
                'params.layers.*.art' => ['nullable', 'string', 'regex:'.Artwork::REF],
                'params.layers.*.art_name' => ['nullable', 'string', 'max:120'],
                'params.layers.*.shape' => ['nullable', Rule::in(self::LAYER_SHAPES)],
                'params.layers.*.x' => ['nullable', 'numeric', 'min:-250', 'max:250'],
                'params.layers.*.y' => ['nullable', 'numeric', 'min:-250', 'max:250'],
                'params.layers.*.w' => ['nullable', 'numeric', 'min:5', 'max:250'],
                'params.layers.*.turn' => ['nullable', 'numeric', 'min:-360', 'max:360'],
                'params.layers.*.code' => ['nullable', $color],
                'params.layers.*.hidden' => ['nullable', 'boolean'],
            ];
        }
        if ($kind === 'box') {
            $rules += [
                'params.holes' => ['nullable', 'array', 'max:'.self::MAX_HOLES],
                'params.holes.*.wall' => ['required', 'in:front,back,left,right'],
                'params.holes.*.shape' => ['required', 'in:circle,rect'],
                'params.holes.*.w' => ['required', 'numeric', 'min:2', 'max:200'],
                'params.holes.*.h' => ['nullable', 'numeric', 'min:2', 'max:200'],
                'params.holes.*.x' => ['required', 'numeric', 'min:0', 'max:300'],
                'params.holes.*.z' => ['required', 'numeric', 'min:0', 'max:200'],
            ];
        }

        return $rules;
    }

    /** Known keys only, numbers as numbers, defaults filled in: what is stored and what the tool receives. */
    public static function clean(string $kind, array $p): array
    {
        $out = [];
        foreach (self::FIELDS[$kind] as $key => [, , $default, $step]) {
            $v = $p[$key] ?? $default;
            $out[$key] = $step === 1 ? (int) $v : round((float) $v, 2);
        }
        foreach (self::FLAGS[$kind] ?? [] as $flag) {
            $out[$flag] = filter_var($p[$flag] ?? in_array($flag, self::FLAGS_ON, true), FILTER_VALIDATE_BOOLEAN);
        }
        if ($kind === 'papel' && ! isset($p['border_mm'])) {
            unset($out['border_mm']);       // a panel from before the field keeps the border it was made with (a share of its shorter side)
        }
        $palette = app(Palette::class);
        foreach (self::choicesOf($kind) as $key => $options) {
            if (self::isColor($key)) {
                // the colour and what it looks like (a design stored with a spool keeps its look when the spool leaves the stock)
                $out[$key] = is_string($p[$key] ?? null) && $palette->has($p[$key]) ? Palette::canonical($p[$key]) : $options[0];
                $out[$key.'_hex'] = $palette->hex($out[$key]) ?? self::COLOR_HEX[$options[0]];

                continue;
            }
            $out[$key] = in_array($p[$key] ?? null, $options, true) ? $p[$key] : $options[0];
            if ($key === 'eye_at' && ! in_array($p['eye_at'] ?? null, $options, true)) {
                $out[$key] = 'free';       // a design made before the eyelet could sit on top hangs where it was put: the same bytes as ever
            }
            // a standard picked by name (an M10 thread) brings its own numbers, whatever the form sent
            foreach (self::FILLS[$kind][$key][$out[$key]] ?? [] as $field => $value) {
                $out[$field] = $value;
            }
        }
        foreach (self::TEXTS[$kind] ?? [] as $key => [$max, , $default]) {
            // an emptied field stays empty (the framework turns '' into null); the default is only for a field that was never sent
            $out[$key] = mb_substr(trim((string) (array_key_exists($key, $p) ? ($p[$key] ?? '') : $default)), 0, $max);
        }
        if (in_array($kind, self::ARTWORK, true) && ! empty($p['artwork'])) {
            $out['artwork'] = (string) $p['artwork'];
        }
        if ($kind === 'charm' && ! empty($p['sign_caption'])) {
            $out['sign_caption'] = true;      // the text of a sign that is a picture stands under it, as on a badge (signAsPicture)
        }
        if ($kind === 'qr' && ! array_key_exists('content', $p)) {
            // a design from before the kinds of content (17 Oct 2026): a link stays a link, anything else typed into the
            // one field there was (a Wi-Fi string written by hand) is a text and comes out of the code as it went in
            $out['content'] = self::webAddress($out['url']) !== null ? 'web' : 'text';
            if ($out['content'] === 'text') {
                [$out['text'], $out['url']] = [$out['url'], ''];
            }
        }
        if ($kind === 'phone_stand') {
            // the A-frame's window was a switch before round 2: it is the cut-out "window" now and still its default when
            // nothing says otherwise; a cut-out shape and the silhouette need a picture, the library's cat when none came
            if (! isset($p['cutout'])) {
                $out['cutout'] = $out['style'] === 'desk' && filter_var($p['window'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'window' : 'none';
            }
            if (empty($out['artwork']) && ($out['style'] === 'silhouette' || $out['cutout'] === 'shape')) {
                $out['artwork'] = self::SAMPLE['phone_stand'];
            }
        }
        // part → its colour and what it looks like: a free colour is both ({code: hex, hex}); a stored design comes back with both
        foreach (array_slice((array) ($p['part_colors'] ?? []), 0, 16, true) as $part => $color) {
            $code = is_array($color) ? ($color['code'] ?? null) : $color;
            if (is_string($part) && preg_match('/^[a-z0-9_]{1,24}$/', $part) && is_string($code) && $palette->has($code)) {
                $out['part_colors'][$part] = ['code' => Palette::canonical($code), 'hex' => $palette->hex($code)];
            }
        }
        if (isset(self::FAMILY[$kind])) {
            $out['merge'] = array_values(array_map(fn ($pair) => [(int) $pair[0], (int) $pair[1]], array_filter(array_slice((array) ($p['merge'] ?? []), 0, 8), fn ($pair) => is_array($pair) && count($pair) === 2)));
            $out['order'] = array_values(array_unique(array_map('intval', array_slice((array) ($p['order'] ?? []), 0, 8))));
        }
        if (in_array($kind, self::DECOR, true)) {
            $decor = self::cleanDecor((array) ($p['decor'] ?? []));
            if ($decor) {
                if ($kind === 'charm' && (! empty($out['artwork']) || trim(($out['line1'] ?? '').($out['line2'] ?? '')) !== '')) {
                    // the front of a charm is its picture or its name: a raised text would sink into the colours, so decorations go on the back
                    $decor = array_map(fn ($d) => array_replace($d, ['face' => 'back']), $decor);
                }
                $out['decor'] = $decor;
                if (isset(self::FAMILY[$kind]) && ($out['body'] ?? '') === 'image' && empty($out['artwork']) && trim(($out['line1'] ?? '').($out['line2'] ?? '')) === '') {
                    // only decorations, no name and no picture to follow: the plate takes the tool's first plain shape
                    $out['body'] = $kind === 'charm' ? 'rect' : (array_values(array_diff(self::CHOICES[$kind]['body'], ['image']))[0] ?? $out['body']);
                }
                if ($kind === 'medallion' && ! array_key_exists('motif', $p) && empty($out['artwork']) && trim(($out['line1'] ?? '').($out['line2'] ?? '')) === '') {
                    // a medal with no number and no motif of its own, only decorations, and nothing said about the
                    // motif's mode: face up, so that a raised text and a relief come out raised (docs/AR.md §9). A stored
                    // design always carries its `motif` and keeps it
                    $out['motif'] = 'raised';
                }
            }
        }
        if ($kind === 'compose') {
            // a layer is drawn in a colour, never in a spool: a built-in name ("white", "blue"…) stays the name it is
            $out['layers'] = array_values(array_map(fn ($l) => [
                'kind' => in_array($l['kind'] ?? '', ['text', 'art', 'shape'], true) ? $l['kind'] : 'shape',
                'text' => mb_substr(trim((string) ($l['text'] ?? '')), 0, 40),
                'typeface' => isset(self::FONTS[$l['typeface'] ?? '']) ? $l['typeface'] : 'sans',
                'art' => (string) ($l['art'] ?? ''),
                'art_name' => mb_substr((string) ($l['art_name'] ?? ''), 0, 120),
                'shape' => in_array($l['shape'] ?? '', self::LAYER_SHAPES, true) ? $l['shape'] : 'rounded',
                'x' => round((float) ($l['x'] ?? 0), 2), 'y' => round((float) ($l['y'] ?? 0), 2), 'w' => round((float) ($l['w'] ?? 50), 2), 'turn' => round((float) ($l['turn'] ?? 0), 1),
                'code' => is_string($l['code'] ?? null) && $palette->has($l['code']) ? Palette::canonical($l['code']) : 'white',
                'hidden' => filter_var($l['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ], array_filter(array_slice((array) ($p['layers'] ?? []), 0, self::MAX_LAYERS), 'is_array')));
        }
        if ($kind === 'cookie') {
            $out['strokes'] = array_values(array_filter(array_map(function ($s) use ($palette) {
                $points = array_values(array_filter(array_slice((array) ($s['p'] ?? []), 0, self::MAX_STROKE_POINTS), fn ($pt) => is_array($pt) && count($pt) === 2));
                if (! $points || ! is_string($s['c'] ?? null) || ! $palette->has($s['c'])) {
                    return null;
                }

                return ['c' => Palette::canonical($s['c']), 'h' => $palette->hex($s['c']), 'w' => round(min(4, max(1.5, (float) ($s['w'] ?? 2.5))), 1),
                    't' => in_array($s['t'] ?? '', ['round', 'flat', 'dots', 'candy', 'sprinkles'], true) ? $s['t'] : 'round',
                    'p' => array_map(fn ($pt) => [round((float) array_values($pt)[0], 4), round((float) array_values($pt)[1], 4)], $points)];
            }, array_slice((array) ($p['strokes'] ?? []), 0, self::MAX_STROKES))));
        }
        if ($kind === 'modular') {
            $out['bins'] = array_values(array_map(function ($b) use ($palette) {
                $color = is_string($b['color'] ?? null) && $palette->has($b['color']) ? Palette::canonical($b['color']) : 'white';

                return ['x' => (int) $b['x'], 'y' => (int) $b['y'], 'w' => (int) $b['w'], 'h' => (int) $b['h'], 'color' => $color]
                    + (isset(self::COLOR_HEX[$color]) ? [] : ['hex' => $palette->hex($color)]);   // a built-in name needs no hex: old designs stay as they were stored
            }, array_slice((array) ($p['bins'] ?? []), 0, self::MAX_BINS)));
        }
        if ($kind === 'box') {
            $out['holes'] = array_values(array_map(fn ($h) => [
                'wall' => (string) $h['wall'], 'shape' => (string) $h['shape'], 'w' => round((float) $h['w'], 1),
                'h' => round((float) ($h['h'] ?? $h['w']), 1), 'x' => round((float) $h['x'], 1), 'z' => round((float) $h['z'], 1),
            ], array_slice((array) ($p['holes'] ?? []), 0, self::MAX_HOLES)));
        }

        return $out;
    }

    /**
     * @param  bool  $pieces  group the triangles by the piece they belong to and say so in meta.parts (the tool page's preview)
     * @return array{path: string, meta: array<string, mixed>} temporary STL (caller deletes) + size, volume, notes
     */
    public function build(string $kind, array $params, string $part = 'all', string $view = 'print', bool $pieces = false): array
    {
        return $this->generate($kind, $params, $part, $view, $pieces ? 'parts' : '');
    }

    /**
     * The design's model with its triangles grouped by piece. The stored model is one body (a medal's motif lies flush in
     * it), so its parts cannot be told apart; this is the same shape built once more, kept beside the file.
     *
     * @return array{stl: string, pieces: list<array{name: string, tris: array{0: int, 1: int}}>}
     */
    public function piecesOf(ModelFile $file): array
    {
        $disk = Storage::disk(ModelFile::DISK);
        $stl = $disk->path($file->dir().'/pieces.stl');
        $list = $file->dir().'/pieces.json';
        if (! is_file($stl) || ! $disk->exists($list)) {
            $built = $this->build((string) $file->origin_ref, (array) $file->tool_params, 'all', 'print', true);
            $pieces = array_map(fn ($p) => ['name' => (string) $p['name'], 'tris' => array_map('intval', (array) $p['tris'])], (array) ($built['meta']['parts'] ?? []));
            File::ensureDirectoryExists(dirname($stl));
            File::move($built['path'], $stl);
            $disk->put($list, (string) json_encode($pieces));
        }

        return ['stl' => $stl, 'pieces' => (array) json_decode((string) $disk->get($list), true)];
    }

    private function generate(string $kind, array $params, string $part, string $view, string $output): array
    {
        $pieces = $output === 'parts';
        if (! isset(self::FIELDS[$kind])) {
            throw new EngineException('Unknown product.');
        }
        if ($kind === 'sign' && ($params['style'] ?? null) === 'picture') {
            return $this->build('charm', self::signAsPicture($params), $part, $view, $pieces);
        }
        $dir = storage_path('app/tmp/param');
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.Str::uuid().($output === 'charm-zip' ? '.zip' : '.stl');
        $json = (string) json_encode($this->forTool($kind, self::clean($kind, $params)), JSON_UNESCAPED_UNICODE);
        // a drawing of many strokes is longer than a command line may be: the tool then reads it from a file
        $long = strlen($json) > 12000 ? $dir.'/'.Str::uuid().'.json' : null;
        $long && File::put($long, $json);
        try {
            $r = $this->python->runScript('param_tool.py', [$kind, $path, $long ? '@'.$long : $json, $part, $view, ...($output !== '' ? [$output] : [])], 60);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        } finally {
            $long && @unlink($long);
        }
        if (empty($r['ok']) || ! is_file($path)) {
            @unlink($path);
            $code = (string) ($r['code'] ?? 'failed');
            // geometry the numbers cannot make (cells too small, openings that collide…): a form error, not a crash
            throw ValidationException::withMessages(['params' => [self::explain($code, (string) ($r['error'] ?? ''))]])->status(422);
        }

        return ['path' => $path, 'meta' => ['part' => $r['part'] ?? 'all', 'bbox' => $r['bbox'], 'volume_mm3' => $r['volume_mm3'], 'area_mm2' => $r['area_mm2'], 'triangles' => $r['triangles'], 'notes' => $r['notes'] ?? []] + ($pieces ? ['parts' => $r['parts'] ?? []] : [])];
    }

    /**
     * A sign whose style is `picture` is the picture itself (Roman, 21 Nov 2026: "a sign made of the picture"): the layered
     * colours of the picture over a rounded rectangle, built by the charm's own pipeline (art_tool / shape_kinds: background
     * kept, colours quantised, smoothed), the sign's text under it as a caption, the key ring as the eyelet. Same bytes the
     * charm would give for these numbers, so the colours, the order and the preview behave as on every picture tool.
     *
     * @return array<string, mixed> the parameters of a charm
     */
    public static function signAsPicture(array $params): array
    {
        $sign = self::clean('sign', $params);

        return [
            'artwork' => $sign['artwork'] ?? ($params['artwork'] ?? null), 'body' => 'rect', 'width' => $sign['width'],
            'thickness' => min(6, max(2, $sign['thickness'])), 'frame' => 1.5, 'colors_n' => $sign['colors_n'], 'smooth' => $sign['smooth'],
            'remove_bg' => false, 'flush' => false, 'rim' => false, 'bevel' => ! empty($sign['bevel']), 'eyelet' => ! empty($sign['keyring']),
            'line1' => $sign['line1'], 'line2' => $sign['line2'], 'sign_caption' => true,
            'part_colors' => (array) ($params['part_colors'] ?? []), 'merge' => $params['merge'] ?? [], 'order' => $params['order'] ?? [],
        ];
    }

    /** Adds what only the server knows: the font file and where the uploaded artwork lives. */
    private function forTool(string $kind, array $clean): array
    {
        if ($kind === 'papel' && ($clean['treatment'] ?? '') === 'portrait') {
            // what a portrait takes its two colours from when the visitor named none: the lightest for the backing, the darkest
            // for the frame – free colours, like every tool page since the colour window stopped showing spools (session D)
            $clean['palette'] = self::freeColors($clean)['palette'];
        }
        if (isset(self::TEXTS[$kind]) || in_array($kind, self::ARTWORK, true)) {
            $clean['font'] = self::fontPath($clean['typeface'] ?? null);
            $clean['lines'] = array_values(array_filter([$clean['line1'] ?? '', $clean['line2'] ?? '', $clean['line3'] ?? ''], fn ($l) => $l !== ''));
            if (isset($clean['letter_face']) || $kind === 'topper') {
                // the big letter has a typeface of its own: always a bold one, it carries the name
                $clean['letter_font'] = self::fontPath(in_array($clean['letter_face'] ?? '', ['sans', 'serif', 'mono'], true) ? $clean['letter_face'] : 'sans');
            }
        }
        if (isset(self::FAMILY[$kind])) {
            $clean += self::freeColors($clean);
        }
        if ($kind === 'qr_keychain') {
            $clean['payload'] = self::qrPayload($clean, (float) $clean['width'] - 2 * self::QR_EDGE, 2 * self::QR_EDGE);
        }
        if ($kind === 'qr') {
            $clean['payload'] = self::qrPayload($clean);
        }
        if ($kind === 'compose') {
            $palette = app(Palette::class);
            foreach ($clean['layers'] ?? [] as $i => $layer) {
                // every layer brings its own font, picture or shape and the look of its filament
                $clean['layers'][$i]['font'] = self::fontPath($layer['typeface']);
                $clean['layers'][$i]['hex'] = $palette->hex($layer['code']) ?? '#888888';
                if ($layer['kind'] === 'art') {
                    $clean['layers'][$i]['art_path'] = self::artworkPath($layer['art']);
                    if (! $clean['layers'][$i]['art_path']) {
                        throw ValidationException::withMessages(['params' => [__('param.error.artwork_gone')]])->status(422);
                    }
                }
                if ($layer['kind'] === 'shape' && ! in_array($layer['shape'], ['rounded', 'rect', 'circle'], true)) {
                    $clean['layers'][$i]['shape_path'] = base_path('engines/shapes/'.$layer['shape'].'.svg');
                }
            }
        }
        foreach ($clean['decor'] ?? [] as $i => $item) {
            // every decoration brings its own font or picture
            if ($item['kind'] === 'text') {
                $clean['decor'][$i]['font'] = self::fontPath($item['typeface'], 'archivo');
            } else {
                $clean['decor'][$i]['image_path'] = self::artworkPath($item['image']);
                if (! $clean['decor'][$i]['image_path']) {
                    throw ValidationException::withMessages(['params' => [__('param.error.artwork_gone')]])->status(422);
                }
            }
        }
        if (! empty($clean['artwork'])) {
            $clean['artwork_path'] = self::artworkPath($clean['artwork']);
            if (! $clean['artwork_path']) {
                throw ValidationException::withMessages(['params' => [__('param.error.artwork_gone')]])->status(422);
            }
        } elseif (in_array($kind, self::ARTWORK, true) && empty($clean['lines']) && empty($clean['decor']) && ! ($kind === 'papel' && ($clean['treatment'] ?? '') === 'portrait') && $kind !== 'phone_stand') {
            // (a portrait panel without a picture is a frame round an empty plate: something to write or stick on;
            // a phone stand needs a picture only for a cut-out shape or the silhouette, and clean() gives those the library's cat)
            throw ValidationException::withMessages(['params' => [__('param.error.no_text')]])->status(422);
        }

        return $clean;
    }

    /**
     * What the QR code carries, from the fields of the kind of content chosen: a web address made whole (https:// when
     * the scheme is missing), a Wi-Fi string, or the text as typed. The code's modules must stay printable at the chosen
     * size, so the string may not be longer than qrCapacity() allows. A missing or wrong field is a validation error on
     * that field (params.url, params.ssid, params.password, params.text). `$size` is the code's side where it is not the
     * field `size` (the back of a key ring), `$around` what the piece is wider than its code.
     */
    public static function qrPayload(array $clean, ?float $size = null, float $around = 0): string
    {
        $fail = fn (string $field, string $code, array $r = []) => throw ValidationException::withMessages(['params.'.$field => [__('param.error.'.$code, $r)]])->status(422);
        $content = (string) ($clean['content'] ?? 'web');
        $field = ['wifi' => 'ssid', 'text' => 'text'][$content] ?? 'url';
        if ($content === 'wifi') {
            $ssid = trim((string) ($clean['ssid'] ?? ''));
            if ($ssid === '') {
                $fail('ssid', 'qr_no_ssid');
            }
            $security = (string) ($clean['security'] ?? 'wpa');
            $password = (string) ($clean['password'] ?? '');
            if ($security !== 'nopass' && $password === '') {
                $fail('password', 'qr_no_password');
            }
            $payload = self::wifiString($ssid, $security === 'nopass' ? null : $password, $security, ! empty($clean['hidden']));
        } elseif ($content === 'text') {
            $payload = trim((string) ($clean['text'] ?? ''));
            if ($payload === '') {
                $fail('text', 'qr_no_text');
            }
        } else {
            $payload = self::webAddress((string) ($clean['url'] ?? '')) ?? $fail('url', 'qr_bad_url');
        }
        $room = self::qrCapacity($size ?? (float) ($clean['size'] ?? self::FIELDS['qr']['size'][2]));
        if (strlen($payload) > $room) {
            // what fits at this size, and the size this content would need (a link cannot be shortened at will)
            $need = self::qrSizeFor(strlen($payload));
            if ($size !== null) {
                $need = (int) ceil($need + $around);
                $most = self::FIELDS['qr_keychain']['width'][1];
                $fail($field, $need <= $most ? 'qr_too_long_piece' : 'qr_too_long_any', ['n' => $room, 'm' => $need, 'x' => self::qrCapacity($most - $around)]);
            }
            $fail($field, 'qr_too_long', ['n' => $room, 'm' => $need ?? self::FIELDS['qr']['size'][1]]);
        }

        return $payload;
    }

    /** what is left of a key ring round the ground of the code on its back, mm (shape_kinds.py QR_EDGE) */
    public const QR_EDGE = 1.6;

    /** The smallest code (mm, quiet zone included) whose 0.9 mm modules hold this many bytes; null beyond version 40. */
    public static function qrSizeFor(int $bytes): ?int
    {
        foreach (self::QR_BYTES_M as $i => $room) {
            if ($room >= $bytes) {
                return (int) ceil((17 + 4 * ($i + 1) + 8) * 0.9);
            }
        }

        return null;
    }

    /**
     * The Wi-Fi string phones understand (ZXing's form): WIFI:T:<WPA|WEP|nopass>;S:<network>;P:<password>;H:true;;
     * Backslash, semicolon, comma, colon and the double quote are escaped with a backslash; a network name or password
     * made of hex digits only goes in double quotes, or a reader takes it for hex; an open network has no P: part.
     */
    public static function wifiString(string $ssid, ?string $password, string $security = 'wpa', bool $hidden = false): string
    {
        $esc = function (string $s): string {
            $out = addcslashes($s, '\\;,:"');

            return preg_match('/^[0-9a-f]+$/i', $s) ? '"'.$out.'"' : $out;
        };
        $type = ['wpa' => 'WPA', 'wep' => 'WEP', 'nopass' => 'nopass'][$security] ?? 'WPA';

        return 'WIFI:T:'.$type.';S:'.$esc($ssid).';'.($password !== null && $password !== '' ? 'P:'.$esc($password).';' : '').($hidden ? 'H:true;' : '').';';
    }

    /**
     * A web address as the code should carry it: https:// put in front when no scheme was typed, the host made ASCII
     * (an accented domain in punycode). Null when it is not an http(s) address of a named host (a dotted name, an IP
     * number or localhost) - a mailto: or a bare word is not a web address.
     */
    public static function webAddress(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/\s/u', $raw)) {
            return null;
        }
        $url = preg_match('~^[a-z][a-z0-9+.-]*:~i', $raw) ? $raw : 'https://'.$raw;
        $u = parse_url($url);
        if (! is_array($u) || ! in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true) || ($u['host'] ?? '') === '') {
            return null;
        }
        $host = $u['host'];
        if (preg_match('/[^\x00-\x7F]/', $host)) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host) : false;
            if ($ascii === false) {
                return null;
            }
            $host = $ascii;
        }
        if (! preg_match('/^([a-z0-9-]+\.)+[a-z0-9-]{2,}$/i', $host) && ! filter_var($host, FILTER_VALIDATE_IP) && strtolower($host) !== 'localhost') {
            return null;
        }

        return strtolower($u['scheme']).'://'.(isset($u['user']) ? $u['user'].(isset($u['pass']) ? ':'.$u['pass'] : '').'@' : '').$host.(isset($u['port']) ? ':'.$u['port'] : '')
            .($u['path'] ?? '').(isset($u['query']) ? '?'.$u['query'] : '').(isset($u['fragment']) ? '#'.$u['fragment'] : '');
    }

    /** bytes a code of version 1-40 holds at error level M in byte mode (ISO/IEC 18004, table 7) */
    private const QR_BYTES_M = [14, 26, 42, 62, 84, 106, 122, 152, 180, 213, 251, 287, 331, 362, 412, 450, 504, 560, 624, 666, 711, 779, 857, 911, 997, 1059, 1125, 1190, 1264, 1370, 1452, 1538, 1628, 1722, 1809, 1911, 1989, 2099, 2213, 2331];

    /**
     * How many bytes a code of the given size (mm, quiet zone of 4 modules included) can carry with modules of at
     * least 0.9 mm, the smallest the printer makes readable (the engine's own check, qr_too_dense): the biggest version
     * that fits, in byte mode at level M, at most the 300 characters of the fields. A size too small for version 1 holds 0.
     */
    public static function qrCapacity(float $size): int
    {
        $cells = (int) floor($size / 0.9 + 1e-9);
        $version = min(40, intdiv($cells - 25, 4));   // 17 + 4v modules a side plus the quiet zone on both sides

        return $version < 1 ? 0 : min(300, self::QR_BYTES_M[$version - 1]);
    }

    /**
     * What a tool of a picture in colours gets about colours. The picture keeps its own colours (`free_colors`: none is
     * matched to a spool; the farm does that later, on its own pages); `palette` is what the tool takes a colour from
     * when it has to choose one by itself (the plate under a motif, the dough of a biscuit) and where it reads the look
     * of the colours the visitor picked.
     *
     * @return array{palette: list<array{0: string, 1: string}>, free_colors: true}
     */
    public static function freeColors(array $clean): array
    {
        $picked = array_merge(array_column((array) ($clean['part_colors'] ?? []), 'code'), array_column((array) ($clean['strokes'] ?? []), 'c'));

        return ['palette' => app(Palette::class)->free($picked), 'free_colors' => true];
    }

    /**
     * The spools a picture's colours can be matched to: plain colours in stock, of the plastic most of them are made of
     * (one print is one kind of plastic). The tools no longer match by themselves (see freeColors()).
     *
     * @return list<array{0: string, 1: string}> [code, hex]
     */
    public static function spools(): array
    {
        $rows = array_values(array_filter(app(Palette::class)->all(), fn ($c) => $c['in_stock'] && $c['hue'] !== 'special'));
        $materials = array_count_values(array_column($rows, 'material'));
        arsort($materials);
        $main = array_key_first($materials);

        return array_values(array_map(fn ($c) => [$c['code'], $c['hex']], array_filter($rows, fn ($c) => $c['material'] === $main)));
    }

    /** An upload, a silhouette of the library or the copy kept with a created model: see App\Domain\Tools\Artwork. */
    public static function artworkPath(string $ref): ?string
    {
        return Artwork::path($ref);
    }

    /** Uploaded SVG or picture → a reference the form sends along with the numbers; with an owner it shows among "my pictures". */
    public static function storeArtwork(UploadedFile $file, ?string $owner = null): string
    {
        return Artwork::store($file, $owner);
    }

    /**
     * Every separately printed part of a design as its own STL in one ZIP (and the whole set as it is laid out).
     *
     * @return string path of a temporary ZIP (caller deletes)
     */
    public function zip(string $kind, array $params): string
    {
        // The picture and the lettering are expensive to trace. Export the fused STL and
        // its colour meshes from a single build, all relative to the same plate.
        if ($kind === 'charm') {
            $archive = $this->generate($kind, $params, 'all', 'print', 'charm-zip');
            if (empty($archive['meta']['notes']['charm_zip'])) {
                @unlink($archive['path']);
                throw new EngineException('The charm archive could not be written.');
            }

            return $archive['path'];
        }
        $clean = self::clean($kind, $params);
        $whole = $this->build($kind, $clean);
        if (isset($whole['meta']['notes']['parts'])) {
            $clean['parts'] = array_values((array) $whole['meta']['notes']['parts']);
        }
        $name = str_replace('_', '-', $kind);
        $path = storage_path('app/tmp/param/'.Str::uuid().'.zip');
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($whole['path']);
            throw new EngineException('The archive could not be written.');
        }
        $temp = [$whole['path']];
        $zip->addFile($whole['path'], $name.'.stl');
        foreach (array_diff(self::partsOf($kind, $clean), ['all']) as $part) {
            $one = $this->build($kind, $clean, $part);
            $temp[] = $one['path'];
            if ($one['meta']['part'] === $part) {
                $zip->addFile($one['path'], $name.'-'.$part.'.stl');
            }
        }
        $zip->close();
        array_map(fn ($t) => @unlink($t), $temp);

        return $path;
    }

    public static function explain(string $code, string $raw = ''): string
    {
        $key = 'param.error.'.$code;
        $n = preg_match('/:\s*(.+)$/', $raw, $m) ? $m[1] : '';
        $text = __($key, ['n' => $n]);

        return $text === $key ? __('param.error.failed') : $text;
    }

    public function create(string $kind, array $params, ?AnonymousSession $session, ?User $user): ModelFile
    {
        $clean = self::clean($kind, $params);
        $built = $this->build($kind, $clean);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        $abs = Storage::disk(ModelFile::DISK)->path($rel);
        File::ensureDirectoryExists(dirname($abs));
        File::move($built['path'], $abs);
        if (! empty($clean['artwork']) && ($src = self::artworkPath($clean['artwork']))) {
            File::copy($src, dirname($abs).'/artwork.'.pathinfo($src, PATHINFO_EXTENSION));
            $clean['artwork'] = 'file:'.$uuid;
        }
        foreach ($clean['layers'] ?? [] as $i => $layer) {
            // a visitor's own picture in a layer is kept with the design, as the one picture of the other tools is
            if ($layer['kind'] === 'art' && ! str_starts_with($layer['art'], 'lib:') && ($src = self::artworkPath($layer['art']))) {
                File::copy($src, dirname($abs).'/artwork-'.$i.'.'.pathinfo($src, PATHINFO_EXTENSION));
                $clean['layers'][$i]['art'] = 'file:'.$uuid.':'.$i;
            }
        }
        foreach ($clean['decor'] ?? [] as $i => $item) {
            // the photo or logo of a decoration is kept with the design too, after the pictures of the layers
            if ($item['kind'] !== 'text' && ! str_starts_with($item['image'], 'lib:') && ($src = self::artworkPath($item['image']))) {
                $n = self::DECOR_FILE + $i;
                File::copy($src, dirname($abs).'/artwork-'.$n.'.'.pathinfo($src, PATHINFO_EXTENSION));
                $clean['decor'][$i]['image'] = 'file:'.$uuid.':'.$n;
            }
        }

        if (isset($built['meta']['notes']['color_change_mm'])) {
            // a plate with a raised text or motif: from this height up the print farm can switch to a second colour
            $clean['color_change_mm'] = (float) $built['meta']['notes']['color_change_mm'];
        }
        if (isset($built['meta']['notes']['parts'])) {
            $clean['parts'] = array_values((array) $built['meta']['notes']['parts']);   // which separately printed parts this design really has
        }
        if (isset(self::FAMILY[$kind])) {
            $notes = $built['meta']['notes'];
            // the filaments the tool chose are kept with the design: opened again next month it looks the same, whatever the catalogue holds by then
            $chosen = ['body' => $notes['body_color'] ?? null, 'rim' => $notes['rim_color'] ?? null, 'qr' => $notes['qr'] ?? null] + array_column((array) ($notes['colors'] ?? []), null, 'part');
            foreach ($chosen as $part => $color) {
                if (is_array($color) && ! empty($color['code']) && ! isset($clean['part_colors'][$part]) && in_array($part, $clean['parts'] ?? [], true)) {
                    $clean['part_colors'][$part] = ['code' => (string) $color['code'], 'hex' => (string) $color['hex']];
                }
            }
            // where the print changes filament by height (more than one place: color_change_mm above knows only one), and
            // whether colours share a layer, which only a printer that changes filament by itself can print
            $clean['color_changes'] = array_values((array) ($notes['color_changes'] ?? []));
            $clean['multi_material'] = ! empty($notes['multi_material']);
            // a flush medal: its parts share layers, so they print together on one plate or not at all (never apart)
            if (! empty($notes['one_plate_required'])) {
                $clean['one_plate_required'] = true;
            } else {
                unset($clean['one_plate_required']);
            }
        }
        // settings of the slicing process the design asks for, which the farm and the calculation lay over their profile
        // (Orca's own names; flow, speed and spacing of the ironing stay the farm's): the medal's top ironed, smooth
        unset($clean['process']);
        if (! empty($clean['ironing'])) {
            $clean['process'] = ['ironing_type' => 'topmost'];
        }
        if ($kind === 'papel' && ($clean['treatment'] ?? '') === 'portrait') {
            // the backing and the dark layer on it: the filaments the tool chose stay with the design, and so does the one
            // height at which the print changes from the first to the second (the farm ticks its spools by it, the 3MF is cut there)
            foreach ((array) ($built['meta']['notes']['part_colors'] ?? []) as $part => $color) {
                if (! isset($clean['part_colors'][$part]) && ! empty($color['code'])) {
                    $clean['part_colors'][$part] = ['code' => (string) $color['code'], 'hex' => (string) $color['hex']];
                }
            }
            $clean['color_changes'] = array_values((array) ($built['meta']['notes']['color_changes'] ?? []));
            $clean['multi_material'] = false;
        }
        if ($kind === 'compose') {
            // layers lie one on another like the colours of a picture: the same notes for the farm and the slicer projects
            foreach ((array) ($built['meta']['notes']['layers'] ?? []) as $layer) {
                $clean['part_colors'][$layer['part']] = ['code' => (string) $layer['code'], 'hex' => (string) $layer['hex']];
            }
            $clean['color_changes'] = array_values((array) ($built['meta']['notes']['color_changes'] ?? []));
            // layers never share a band of the print; a decoration in its own filament beside them may
            $clean['multi_material'] = ! empty($built['meta']['notes']['multi_material']);
            if ($clean['multi_material'] && ! empty($built['meta']['notes']['one_plate_required'])) {
                $clean['one_plate_required'] = true;
            } else {
                unset($clean['one_plate_required']);
            }
        }
        foreach ((array) ($built['meta']['notes']['decor'] ?? []) as $placed) {
            // a decoration in its own filament is a part: its colour goes with the others
            if (! empty($placed['part']) && ! empty($placed['code'])) {
                $clean['part_colors'][$placed['part']] = ['code' => (string) $placed['code'], 'hex' => (string) ($placed['hex'] ?? '')];
            }
        }
        // what has to fit a printer is each part alone, not the plate they are laid out on: the check reads these sizes
        $parts = array_diff(self::partsOf($kind, $clean), ['all']);
        if ($parts && ! in_array($kind, ['modular', 'compose', 'papel'], true) && ! isset(self::FAMILY[$kind])) {       // the colours of a picture all lie on the one plate
            foreach ($parts as $part) {
                $one = $this->build($kind, $clean, $part);
                @unlink($one['path']);
                $clean['parts_bbox'][$part] = [(float) $one['meta']['bbox']['x'], (float) $one['meta']['bbox']['y'], (float) $one['meta']['bbox']['z']];
            }
        }

        $o = $built['meta']['notes']['outer'] ?? [$built['meta']['bbox']['x'], $built['meta']['bbox']['y'], $built['meta']['bbox']['z']];
        $name = str_replace('_', '-', $kind).'-'.implode('x', array_map(fn ($v) => (string) round((float) $v), $o));
        $file = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $user?->id, 'anonymous_session_id' => $session?->id,
            'original_name' => $name.'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
            'storage_path' => $rel, 'origin' => 'tool', 'origin_ref' => $kind, 'tool_params' => $clean, 'status' => ModelFile::STATUS_UPLOADED,
        ]);
        ProcessModelFile::dispatch($file->id);

        return $file->refresh();
    }
}
