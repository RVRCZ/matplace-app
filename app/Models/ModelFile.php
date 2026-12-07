<?php

namespace App\Models;

use App\Domain\Farm\Palette;
use App\Domain\Generation\GenerationService;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Tools\ArtGenerator;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\ModelEditor;
use App\Domain\Tools\ParametricGenerator;
use App\Domain\Tools\TrophyMaker;
use App\Engines\DTO\Dimensions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

class ModelFile extends Model
{
    use HasFactory;

    public const DISK = 'models';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DELETED = 'deleted';   // files removed by the owner; the row stays only because an old order points to it

    protected $fillable = [
        'uuid', 'owner_user_id', 'anonymous_session_id', 'original_name', 'ext', 'mime', 'size_bytes', 'sha256',
        'storage_path', 'stl_path', 'preview_path', 'bbox', 'volume_mm3', 'area_mm2', 'triangles', 'mesh_report', 'colors',
        'origin', 'origin_ref', 'tool_params', 'status', 'error', 'timings',
    ];

    protected $casts = ['tool_params' => 'array', 'timings' => 'array',
        'bbox' => 'array',
        'mesh_report' => 'array',
        'colors' => 'array',     // the colours an uploaded 3MF is painted in (App\Domain\Files\PaintedColors), null for anything else
        'deleted_at' => 'datetime',
        'volume_mm3' => 'float',
        'area_mm2' => 'float',
        'triangles' => 'int',
        'size_bytes' => 'int',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function calculations(): HasMany
    {
        return $this->hasMany(Calculation::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AnonymousSession::class, 'anonymous_session_id');
    }

    public function absolutePath(): string
    {
        return Storage::disk(self::DISK)->path($this->storage_path);
    }

    /**
     * The box of the biggest piece of a cut model, as it lies on the plate (the tool's parts_bbox): a giant statue's file
     * is far bigger than any bed, what a machine has to take is its largest piece.
     */
    public function largestPartDims(): ?Dimensions
    {
        $boxes = array_values(array_filter((array) ($this->tool_params['parts_bbox'] ?? []), fn ($b) => is_array($b) && count($b) >= 3));
        if (! $boxes) {
            return null;
        }
        usort($boxes, fn ($a, $b) => max($b) <=> max($a));

        return new Dimensions((float) $boxes[0][0], (float) $boxes[0][1], (float) $boxes[0][2]);
    }

    public function absoluteStlPath(): ?string
    {
        return $this->stl_path ? Storage::disk(self::DISK)->path($this->stl_path) : null;
    }

    /** Where the browser's still of the coloured model is kept, by size (the print's video: 1080x1920 Short, 1920x1080). */
    public function colourShotPath(int $width, int $height): string
    {
        return $this->dir().sprintf('/colour_shot_%dx%d.jpg', $width, $height);
    }

    /**
     * The still of the coloured model as the customer saw it before going on to the print (absolute path), null when there
     * is none. A painted copy (origin paint: a bust going to print in its filament colours) has it on the generated file it
     * was painted from (origin_ref = that file's uuid). The still outlives raw.glb, which goes after a few days.
     */
    public function colourShot(int $width, int $height): ?string
    {
        $disk = Storage::disk(self::DISK);
        if ($disk->exists($rel = $this->colourShotPath($width, $height))) {
            return $disk->path($rel);
        }
        if ($this->origin === 'paint' && $this->origin_ref) {
            $source = static::query()->where('uuid', $this->origin_ref)->first();
            if ($source && $source->id !== $this->id && $disk->exists($rel = $source->colourShotPath($width, $height))) {
                return $disk->path($rel);
            }
        }

        return null;
    }

    /**
     * The coloured model a generator stored next to the STL (raw.glb, Tripo with the texture), or null. Only for the
     * preview: printing, slicing and price go on from the STL.
     * A file made by changing the base (PedestalChanger) lies in a folder of its own without the 60 MB GLB: it takes the
     * GLB of the first file of the same generation (same origin_ref), which the stored matrix in tool_params.glb points into.
     */
    public function glbPath(): ?string
    {
        $path = Storage::disk(self::DISK)->path($this->dir().'/raw.glb');
        if (is_file($path)) {
            return $path;
        }
        if ($this->origin !== 'generated' || ! $this->origin_ref) {
            return null;
        }
        $first = static::query()->where('origin', 'generated')->where('origin_ref', $this->origin_ref)->where('id', '<', $this->id ?: PHP_INT_MAX)->orderBy('id')->get(['id', 'uuid', 'storage_path']);
        foreach ($first as $other) {
            $theirs = Storage::disk(self::DISK)->path($other->dir().'/raw.glb');
            if (is_file($theirs)) {
                return $theirs;
            }
        }

        return null;
    }

    /**
     * Where the coloured model lies over this file's STL, exactly: {matrix: 16 numbers row-major (GLB coordinates to the
     * STL's), base_top_z: height in mm where the figure stands on its base, clip: the planes that cut the body, [nx, ny, nz, d]
     * kept where n.x >= d, in the STL's mm, risers: the steps of a pet base, [x0, y0, x1, y1, top] in mm}. Null for files made
     * before this was measured: the browser then fits the colours by estimate.
     *
     * @return array{matrix: list<float>, base_top_z: float, clip: list<list<float>>, risers: list<list<float>>}|null
     */
    public function glbFit(): ?array
    {
        $g = is_array($this->tool_params) ? ($this->tool_params['glb'] ?? null) : null;
        if (! is_array($g) || ! is_array($g['matrix'] ?? null) || count($g['matrix']) !== 16 || $this->glbPath() === null) {
            return null;
        }

        $clip = array_values(array_filter((array) ($g['clip'] ?? []), fn ($p) => is_array($p) && count($p) === 4));
        $risers = array_values(array_filter((array) ($g['risers'] ?? []), fn ($b) => is_array($b) && count($b) === 5));

        return ['matrix' => array_map('floatval', array_values($g['matrix'])), 'base_top_z' => (float) ($g['base_top_z'] ?? 0),
            'clip' => array_map(fn (array $p) => array_map('floatval', array_values($p)), $clip),
            'risers' => array_map(fn (array $b) => array_map('floatval', array_values($b)), $risers)];
    }

    /**
     * The coloured model the browser loads: the light copy next to raw.glb when there is one (raw.light.glb, GlbLight:
     * a twelfth of the size, the same colours), else raw.glb itself. Null when there is no coloured model.
     */
    public function previewGlbPath(): ?string
    {
        $full = $this->glbPath();
        if ($full === null) {
            return null;
        }
        $light = dirname($full).'/raw.light.glb';

        return is_file($light) ? $light : $full;
    }

    /** A faceted (low-poly) figure: made without a texture, and its coloured GLB is the smooth model, so it is never shown instead of it. */
    public function isLowpoly(): bool
    {
        return is_array($this->tool_params) && ! empty($this->tool_params['lowpoly']);
    }

    /** The coloured preview is offered only up to this size (a phone on mobile data would not load more). */
    public function glbOffered(): bool
    {
        if ($this->isLowpoly()) {
            return false;
        }
        $path = $this->previewGlbPath();

        return $path !== null && filesize($path) <= (int) config('ai.glb_preview_max_bytes', 15 * 1024 * 1024);
    }

    /** What the model is, for tool-specific defaults and texts: upload | generated | sign | lithophane | relief | … */
    public function kind(): string
    {
        return $this->origin === 'tool' ? (string) ($this->origin_ref ?: 'tool') : (string) ($this->origin ?: 'upload');
    }

    /**
     * The parts a design made here is printed as (the plates of a picture, the pieces of a split model, a box and its
     * lid): the generators' list, else the editor's; empty for an upload.
     *
     * @return list<string>
     */
    public function parts(): array
    {
        return $this->origin === 'tool' ? (ParametricGenerator::partsOf((string) $this->origin_ref, (array) $this->tool_params) ?: ModelEditor::partsOf($this)) : [];
    }

    /**
     * A figure that stands on a base of its own (docs/AX.md §23): a model generated from a photo or words (a bust, a figure, a pet on
     * its plinth), a trophy of the trophy tool, or the coloured twin of either (origin `paint`, followed to its source). Its supports
     * may stand on the model (the base), at the figures' angle: from the bed they grow as tall trunks round the base (F26-000246).
     */
    public function standsOnOwnBase(): bool
    {
        $f = $this;
        for ($hops = 0; $f && $hops < 5; $hops++) {
            if ($f->origin === 'generated' || ($f->origin === 'tool' && $f->origin_ref === 'trophy')) {
                return true;
            }
            if ($f->origin !== 'paint' || ! $f->origin_ref) {
                return false;
            }
            $f = self::where('uuid', (string) $f->origin_ref)->first();
        }

        return false;
    }

    /**
     * The height of the base a figure stands on, in the model's own units (mm of the file), as it was made: the trophy's or the changed
     * base's measure (`tool_params.pedestal_h_mm`), else the generation's; followed through the coloured twin to its source. Null when the
     * figure has no base (or says nothing of it).
     */
    public function baseHeightMm(): ?float
    {
        $f = $this;
        for ($hops = 0; $f && $hops < 5; $hops++) {
            $own = $f->tool_params['pedestal_h_mm'] ?? null;
            if (is_numeric($own)) {
                return (float) $own > 0.5 ? (float) $own : null;
            }
            if ($f->origin === 'generated' && $f->origin_ref) {
                $said = GenerationRequest::where('token', (string) $f->origin_ref)->first()?->description['pedestal_h_mm'] ?? null;

                return is_numeric($said) && (float) $said > 0.5 ? (float) $said : null;
            }
            if ($f->origin !== 'paint' || ! $f->origin_ref) {
                return null;
            }
            $f = self::where('uuid', (string) $f->origin_ref)->first();
        }

        return null;
    }

    /**
     * Sensible print settings for this kind of model; the calculator starts from them, the customer can still change them.
     *
     * @return array<string, mixed>
     */
    public function printHints(): array
    {
        return match ($this->kind()) {
            // a model coloured here (App\Domain\Tools\ModelPainter) prints as the model it was painted over
            'paint' => self::where('uuid', (string) $this->origin_ref)->first()?->printHints() ?? [],
            // a technical part of the AI designer (docs/AV.md) is drawn to print flat side down: the slicer decides on supports
            'generated' => ! empty($this->tool_params['scad']) ? [] : ['supports' => true],                                           // organic shapes: tree supports
            'lithophane' => ['infill' => 100, 'quality' => 'fine', 'supports' => false],   // must be solid, fine layers = smooth picture
            'vase' => ['supports' => false] + (($this->tool_params['purpose'] ?? 'vase') === 'vase' ? ['vase' => true] : []),   // a plain vase is one closed contour: it prints best in vase mode, one wall and no infill
            'relief', 'sign', 'logo', 'stamp', 'qr', 'stencil', 'lightbox', 'modular', 'organizer', 'box', 'phone_stand', 'cable_holder', 'cutter', 'holder', 'cap',
            'charm', 'keychain', 'earrings', 'ornament', 'magnet', 'coaster', 'gingerbread', 'name_letter', 'cookie', 'topper', 'name_cup', 'beads', 'tray' => ['supports' => false],
            // plates of a picture lie flat; the pieces of a split model lie on their cut faces (the tool laid them)
            'filament_art' => ['supports' => false],
            // halves lie parting face up, supports would scar the cavity; the master of a silicone mold is the model itself and prints as it needs
            'mold' => ($this->tool_params['type'] ?? 'rigid') === 'silicone' ? ['supports' => true, 'infill' => 15] : ['supports' => false, 'infill' => 30],
            // whatever else is cut out of a picture or a name lies flat on the bed, face up
            default => isset(ParametricGenerator::FAMILY[$this->kind()]) ? ['supports' => false] : [],
        };
    }

    /**
     * What a design may ask of the slicing process itself: key → Orca's own words, or a pattern for a number. Ironing
     * (a medal's plaque gets a smooth top), the top surface pattern. Anything else a tool writes is dropped.
     */
    public const PROCESS_HINTS = [
        'ironing_type' => ['no ironing', 'top', 'topmost', 'solid'],
        'ironing_pattern' => ['concentric', 'zig-zag'],
        'ironing_flow' => '/^(?:100|[1-9]\d?)%$/',
        'ironing_speed' => '/^(?:[1-9]\d?|1\d\d|200)$/',
        'ironing_spacing' => '/^0\.\d{1,3}$/',
        'top_surface_pattern' => ['concentric', 'zig-zag', 'monotonic', 'monotonicline', 'alignedrectilinear', 'hilbertcurve', 'archimedeanchords', 'octagramspiral'],
    ];

    /**
     * The process settings a design asks for (`tool_params.process`, written by its tool; a medal irons the top of
     * its plaque), checked against PROCESS_HINTS. The farm and the calculator slice with them as process overrides,
     * below the farm's own tuning and the customer's choices (PrepareFarmOrder::sliceSetup, docs/AL.md §10.10), so the
     * minutes and the price count them.
     *
     * @return array<string, string>
     */
    public function processHints(): array
    {
        $raw = $this->origin === 'tool' && is_array($this->tool_params['process'] ?? null) ? $this->tool_params['process'] : [];
        $out = [];
        foreach (self::PROCESS_HINTS as $key => $rule) {
            if (! isset($raw[$key]) || ! is_scalar($raw[$key])) {
                continue;
            }
            $value = trim((string) $raw[$key]);
            if (is_array($rule) ? in_array($value, $rule, true) : (bool) preg_match($rule, $value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** For generated models: the generation token and whether it can be changed in words. */
    public function generationInfo(): ?array
    {
        if ($this->origin !== 'generated' || ! $this->origin_ref) {
            return null;
        }
        $req = GenerationRequest::where('token', $this->origin_ref)->first();
        if (! $req) {
            return null;
        }

        return [
            'token' => $req->token,
            'refinable' => $req->type === 'scad' || app(GenerationService::class)->basePrompt($req) !== null,
            // a technical part (OpenSCAD): its size is its own, the page shows the sliders instead of the free design's notes (docs/AV.md)
            'scad' => $req->type === 'scad',
            // a free design of the home page (docs/AN.md §24.4): its changes in words are counted by the home page's own counts
            'design' => ! empty($req->description['intake']),
            'pedestal' => app(PedestalChanger::class)->state($this),
            // a pet figurine: its look, its base and its thinnest place (the tool page warns below 2.5 mm)
            'pet' => app(PedestalChanger::class)->petState($this),
        ];
    }

    /**
     * Height (mm) above which a tool model is meant to print in a second colour: the plate under a QR code, a raised
     * text or a logo; null for everything else. The model is never turned by the farm, so it only follows the size.
     */
    public function colorChangeMm(float $scale = 1.0): ?float
    {
        $z = $this->builtForPrinting() ? ($this->tool_params['color_change_mm'] ?? null) : null;

        return $z ? round((float) $z * $scale, 3) : null;
    }

    /**
     * Every height (mm) at which a tool model changes filament, bottom to top, with the colour it changes to. A plate
     * with a text has one; a picture whose colours lie one on another (pendant, magnet, ornament…) has one per colour.
     *
     * @return list<array{z: float, hex: string, code: ?string}>
     */
    public function colorChanges(float $scale = 1.0): array
    {
        if (! $this->builtForPrinting()) {
            return [];
        }
        $out = [];
        foreach ((array) ($this->tool_params['color_changes'] ?? []) as $change) {
            if (is_array($change) && isset($change['z']) && (float) $change['z'] > 0) {
                $hex = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($change['hex'] ?? '')) ? (string) $change['hex'] : '#2B2B2B';
                $out[] = ['z' => round((float) $change['z'] * $scale, 3), 'hex' => $hex, 'code' => isset($change['code']) ? (string) $change['code'] : null];
            }
        }
        if (! $out && ($z = $this->colorChangeMm($scale))) {
            // one change above a plate: the code of a QR sign, else the colour the design gave its raised text
            $text = $this->tool_params['part_colors']['text']['hex'] ?? null;
            $out[] = ['z' => $z, 'hex' => $this->codeColors()[1] ?? (Palette::isCustom($text) ? strtolower($text) : '#D97706'), 'code' => null];
        }

        return $out;
    }

    /**
     * The two filament colours a QR sign was designed in, as hex [plate, code]. A design from before the choice
     * existed is a white plate with a black code; null for everything that is not a code.
     *
     * @return array{0: string, 1: string}|null
     */
    public function codeColors(): ?array
    {
        if ($this->kind() !== 'qr' || ! $this->builtForPrinting()) {
            return null;
        }
        $hex = ParametricGenerator::COLOR_HEX;
        $palette = app(Palette::class);
        // the hex stored with the design wins: it is what the customer saw, even when the spool has left the catalogue
        $of = fn (string $key, string $default) => isset($this->tool_params[$key]) ? ($this->tool_params[$key.'_hex'] ?? $palette->hex($this->tool_params[$key]) ?? $hex[$default]) : $hex[$default];

        return [$of('plate_color', 'white'), $of('code_color', 'black')];
    }

    /**
     * The colours a design names, each once: those of its parts, those the print changes to, the two of a QR sign.
     * What the pages after the tool show the farm's nearest spools for.
     *
     * @return list<string> hex, lower case
     */
    public function designColors(): array
    {
        if ($this->origin !== 'tool' || ! is_array($this->tool_params)) {
            return [];
        }
        $named = array_merge(
            array_column(array_filter((array) ($this->tool_params['part_colors'] ?? []), 'is_array'), 'hex'),
            array_column(array_filter((array) ($this->tool_params['color_changes'] ?? []), 'is_array'), 'hex'),
            $this->codeColors() ?? [],
        );
        $hexes = array_filter($named, fn ($hex) => Palette::isCustom($hex));

        return array_slice(array_values(array_unique(array_map('strtolower', $hexes))), 0, 8);
    }

    /** Made by one of our measured tools: the builder laid it the way it prints best, the farm must not turn it. */
    /**
     * The model has a front we know: a figure from a photo, a trophy and a copy of them painted here are built with the
     * front looking to -Y (mesh_tool: "the front of a generated model looks towards -Y", the trophy's name on its -Y face).
     * An upload has none, and neither has a technical part of the AI designer.
     */
    public function hasKnownFront(): bool
    {
        return match ($this->origin) {
            'generated' => empty($this->tool_params['scad']),
            'tool' => $this->origin_ref === TrophyMaker::ORIGIN_REF,
            // a painted copy keeps the pose of the model it was painted over
            'paint' => (bool) static::where('uuid', (string) $this->origin_ref)->first()?->hasKnownFront(),
            default => false,
        };
    }

    public function builtForPrinting(): bool
    {
        return $this->origin === 'tool' && (array_key_exists($this->kind(), ParametricGenerator::FIELDS) || in_array($this->kind(), [ArtGenerator::KIND, MapBuilder::KIND, ...ModelEditor::KINDS], true));
    }

    /**
     * Does this file print in colour on a tool changer alone (the Prusa Core One INDX)? A map in its colours does
     * (App\Domain\Tools\MapColours, Roman 6 Dec 2026): never on a Kobra X with its ACE, never by hand. In one colour it prints anywhere.
     */
    public function toolChangerOnly(): bool
    {
        return $this->origin === MapColours::ORIGIN;
    }

    /**
     * A design whose colours share a layer and only make sense printed together (a medal with its motif flush in the
     * first layers: printed by parts the motif would come out as a loose numeral): the farm prints it on one plate
     * with a machine that changes spools, or not at all (PrepareFarmOrder, docs/AL.md §10.8). The tool says so in
     * `tool_params.one_plate_required`. A plate with flush colours saved before these print face down (docs/P.md §11) does
     * not have it, yet its parts are built anew from its parameters, face down, and the same rule holds for them: read from
     * the parameters, because the order pages ask this at every step and running the tool each time would take seconds.
     */
    public function onePlateRequired(): bool
    {
        if ($this->origin !== 'tool') {
            return false;
        }

        return ! empty($this->tool_params['one_plate_required'])
            || (in_array($this->origin_ref, ParametricGenerator::FLUSH_DOWN, true) && ! empty($this->tool_params['flush']) && ($this->tool_params['multi_material'] ?? true));
    }

    /**
     * The design is built with its face on the bed (shape_kinds.py `face_down`, docs/P.md §11): a flat plate of
     * ParametricGenerator::FLUSH_DOWN with its colours flush, a medal with its motif flush or inlaid. A relief from a
     * photo on the front turns the piece face up again (decor.needs_front_up). Read from the parameters, like
     * onePlateRequired: the pages ask at every step. The calculator and the order page show such a design turned over,
     * motif up, the way it is used; the print itself stays face down (docs/AN.md §26 C).
     */
    public function printsFaceDown(): bool
    {
        if ($this->origin !== 'tool' || ! is_array($this->tool_params)) {
            return false;
        }
        $p = $this->tool_params;
        $kind = (string) $this->origin_ref;
        $down = $kind === 'medallion'
            ? (($p['motif'] ?? 'flush') === 'flush' || ! empty($p['inlay']))
            : (in_array($kind, ParametricGenerator::FLUSH_DOWN, true) && ! empty($p['flush']));
        if (! $down) {
            return false;
        }
        foreach ((array) ($p['decor'] ?? []) as $item) {
            if (is_array($item) && ($item['kind'] ?? null) === 'photo' && ($item['face'] ?? 'front') === 'front') {
                return false;
            }
        }

        return true;
    }

    /** Organic AI meshes print best with tree supports. */
    public function wantsTreeSupports(): bool
    {
        return $this->origin === 'generated';
    }

    /** Address of the tool page that opens this design again; null when a tool did not make it or cannot reopen it. */
    public function toolUrl(): ?string
    {
        $route = 'tools.'.(in_array($this->origin_ref, ['lithophane', 'relief'], true) ? 'relief' : $this->origin_ref);
        if ($this->origin !== 'tool' || ! is_array($this->tool_params) || ! Route::has($route)) {
            return null;
        }
        // older reliefs stored only the stand flag: nothing to reopen
        if ($route === 'tools.relief' && ! isset($this->tool_params['mode'])) {
            return null;
        }

        return route($route, ['from' => $this->uuid]);
    }

    /** A small picture for lists: the stored one, else the card picture of the tool that made the model, else none. */
    public function previewUrl(): ?string
    {
        if ($this->preview_path && Storage::disk(self::DISK)->exists($this->preview_path)) {
            return route('api.files.preview', $this).'?v='.$this->updated_at?->timestamp;
        }
        $picture = 'img/tools/'.$this->kind().'-480.webp';

        return $this->origin === 'tool' && is_file(public_path($picture)) ? asset($picture) : null;
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY && $this->stl_path !== null;
    }

    /** Directory (relative to the disk) holding everything for this file. */
    public function dir(): string
    {
        return 'files/'.$this->uuid;
    }
}
