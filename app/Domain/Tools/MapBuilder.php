<?php

namespace App\Domain\Tools;

use App\Domain\Farm\Palette;
use App\Engines\Exceptions\EngineException;
use App\Engines\Repair\PythonTool;
use App\Jobs\BuildMap;
use App\Models\AnonymousSession;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A 3D map of a city or a landscape (/tools/map, docs/W.md): the settings of the page, their rules, the design as a
 * model file made in the queue (App\Jobs\BuildMap), and the offline build over files on disk that the job, the
 * examples and the tests share (engines/python/map_tool.py). The data of a place come from App\Domain\Tools\MapData.
 *
 * The third type, "place" (docs/W.md section 10): a faithful model of a chosen area from the measurements of the
 * Czech state survey (App\Domain\Tools\MapCuzk → engines/python/map_measured.py), shown in colours and printed in
 * one. Outside Czechia, or when the survey does not answer, the same window is built as a city from OpenStreetMap.
 */
final class MapBuilder
{
    public const KIND = 'map';

    /** field → [min, max, default, step] */
    public const FIELDS = [
        'size' => [80, 250, 150, 1],            // the plate, mm square, frame included
        'base_h' => [3, 10, 4, 0.5],            // the plate's height
        'frame_mm' => [3, 15, 6, 0.5],          // the frame round the window
        'default_h' => [3, 30, 6, 1],           // a building OpenStreetMap gives no height for, in metres (two floors)
        'exaggeration' => [1, 3, 1.5, 0.1],     // a landscape's heights, times
    ];

    public const CHOICES = [
        'type' => ['city', 'landscape', 'place'], 'style' => ['sleek', 'miniature'], 'side' => ['150', '250', '500', '750', '1000', '2000', '5000', '10000', '20000'],
        'roads' => ['raised', 'sunk', 'none'], 'roofs' => ['houses', 'data', 'flat'],
        // a place from measurements: the farm's plates (mm a side) and how many times the ground's heights are enlarged
        'plate' => ['180', '250', '350'], 'ground' => ['1.5', '1', '2'],
        // one window, or a composition of tiles (MapVillage): the built-up part of the village, or columns × rows of tiles
        // `edge`: the village's tiles with five houses at least, or every tile with a house. The scale of the tiles (`scale`,
        // the admin) is no list: 'side' or any number MapVillage::scale() keeps, the side then follows from the plate
        'edge' => ['dense', 'all'],
        'area' => ['window', 'village', 'rect'], 'cols' => ['2', '1', '3', '4', '5', '6', '7', '8', '9'], 'rows' => ['2', '1', '3', '4', '5', '6', '7', '8', '9'],
    ];

    /** the sides a type offers, metres: a city 0.5–2 km, a landscape 2–20 km, a place from measurements 150 m – 1 km */
    public const SIDES = ['city' => [500, 1000, 2000], 'landscape' => [2000, 5000, 10000, 20000], 'place' => [150, 250, 500, 750, 1000]];

    /**
     * A place's one window may also have a side of its own ("Vlastní", Roman 6 Dec 2026), whole metres: the page steps it by
     * `step`, the server keeps any whole value inside the range and clamps the rest. The most is what builds comfortably in
     * the queue next to everything else on the server (docs/W.md section 10, measured 6 Dec 2026 on the PC, centre of
     * Plzeň, fetch + build: 1 km 27 + 27 s, 2.0 GB; 1.5 km 39 + 39 s, 2.7 GB; 2 km 49 + 54 s, 3.7 GB, Prague 3.8 GB).
     * A composition's tiles keep their own sides (MapVillage::SIDES).
     */
    public const OWN_SIDE = ['min' => 150, 'max' => 1500, 'step' => 10];

    public const FLAGS = ['frame', 'water', 'rail', 'green', 'towns', 'trees', 'monuments'];

    public const FLAGS_ON = ['frame', 'water', 'rail', 'towns', 'trees', 'monuments'];

    public const PLACE = 'place';

    /**
     * What a place from measurements shows, each in its colour in the design (the print is one colour): a small fixed
     * palette, the same as engines/python/map_measured.py COLOURS. The ground is grass, a field or paved, a roof one of four.
     */
    public const DESIGN = ['ground' => '#70a554', 'field' => '#cdb978', 'paved' => '#a8a8a2', 'roads' => '#5f5f64', 'paths' => '#e6d9b4', 'rail' => '#35353a', 'water' => '#3f7fd0', 'roof_red' => '#b2543a',
        'roof_brown' => '#765244', 'roof_dark' => '#545860', 'roof_light' => '#c4c4c0', 'monuments' => '#d9cfb8', 'trees' => '#2e6e37',
        // a design stored before round 3 (docs/W.md section 12) named all houses as one part
        'houses' => '#edeae0'];

    public const TEXTS = ['name' => 40, 'place' => 120];

    /** the parts a type prints in, in the order of the print (the plate first), each in its own colour */
    public const PARTS = ['city' => ['base', 'roads', 'buildings'], 'landscape' => ['base', 'terrain'], 'place' => []];

    public const COLORS = ['base' => '#e8e4d8', 'roads' => '#2b2b2b', 'buildings' => '#c9a96b', 'water' => '#3b82c4', 'terrain' => '#2d6a4f'];

    /** maps a day: a visitor without an account, a signed-in one */
    public const DAILY = ['anon' => 3, 'user' => 20];

    /** the zoom of the height tiles: a landscape needs breadth, a city needs its slope only */
    public const ZOOM = ['city' => 14, 'landscape' => 12, 'place' => 14];

    public function __construct(private readonly PythonTool $python, private readonly MapData $data, private readonly MapProviders $providers, private readonly MapMonuments $monuments) {}

    public function available(): bool
    {
        return $this->python->available();
    }

    /** Laravel rules for the page's settings (the same numbers the page prints as min/max). */
    public static function rules(): array
    {
        $rules = [
            'params' => ['required', 'array'],
            'params.lat' => ['required', 'numeric', 'min:-85', 'max:85'],
            'params.lon' => ['required', 'numeric', 'min:-180', 'max:180'],
            'params.part_colors' => ['nullable', 'array', 'max:6'],
            'params.part_colors.*' => ['nullable', Palette::rule()],
        ];
        foreach (self::FIELDS as $key => [$min, $max, , $step]) {
            $rules['params.'.$key] = ['nullable', $step === 1 ? 'integer' : 'numeric', 'min:'.$min, 'max:'.$max];
        }
        foreach (self::FLAGS as $flag) {
            $rules['params.'.$flag] = ['nullable', 'boolean'];
        }
        foreach (self::CHOICES as $key => $options) {
            $rules['params.'.$key] = ['nullable', Rule::in($options)];
        }
        // a place's own side: any number of metres (clean() keeps whole metres inside OWN_SIDE and clamps the rest)
        $rules['params.side'] = ['nullable', 'numeric', 'min:1', 'max:100000'];
        // the scale of a composition's tiles: 'side' (by the metres) or the number after "1 :" (MapVillage::scale clamps it)
        $rules['params.scale'] = ['nullable', 'regex:/^(side|\d{1,6})$/'];
        // the tiles of a composition picked by hand, by their names in the grid
        $rules['params.pick'] = ['nullable', 'array', 'max:'.(MapVillage::MAX_TILES_ADMIN * 2)];
        $rules['params.pick.*'] = ['string', 'regex:/^[A-Z][1-9]\d?$/'];
        foreach (self::TEXTS as $key => $max) {
            $rules['params.'.$key] = ['nullable', 'string', 'max:'.$max];
        }

        return $rules;
    }

    /** Known keys only, numbers as numbers, defaults filled in, the side one the type offers: what is stored and what the tool receives. */
    public static function clean(array $p): array
    {
        $out = ['lat' => round((float) ($p['lat'] ?? 0), 6), 'lon' => round((float) ($p['lon'] ?? 0), 6)];
        foreach (self::FIELDS as $key => [, , $default, $step]) {
            $v = $p[$key] ?? $default;
            $out[$key] = $step === 1 ? (int) $v : round((float) $v, 2);
        }
        foreach (self::FLAGS as $flag) {
            $out[$flag] = filter_var($p[$flag] ?? in_array($flag, self::FLAGS_ON, true), FILTER_VALIDATE_BOOLEAN);
        }
        foreach (self::CHOICES as $key => $options) {
            $out[$key] = in_array($p[$key] ?? null, $options, true) ? $p[$key] : $options[0];
        }
        if (isset($p['roads_on']) && ! filter_var($p['roads_on'], FILTER_VALIDATE_BOOLEAN)) {
            $out['roads'] = 'none';                              // a design stored when the roads were a switch
        }
        $out['scale'] = (string) (MapVillage::scale($p['scale'] ?? null) ?? 'side');
        $sides = self::SIDES[$out['type']];
        $out['side'] = (string) (in_array((int) $out['side'], $sides, true) ? (int) $out['side'] : $sides[1] ?? $sides[0]);
        $own = self::ownSide($p['side'] ?? null);
        if ($out['type'] === self::PLACE && $out['area'] === 'window' && $own !== null) {
            $out['side'] = (string) $own;                        // a side of its own (a preset is one of them too)
        }
        if ($out['type'] === self::PLACE) {
            // a place from measurements is as large as the plate picked, its ground enlarged by the factor picked
            $out['size'] = (int) $out['plate'];
            $out['exaggeration'] = (float) $out['ground'];
            if ($out['area'] !== 'window' && (! in_array((int) $out['side'], MapVillage::SIDES, true) || ($own !== null && ! in_array($own, MapVillage::SIDES, true)))) {
                $out['side'] = '250';                            // a tile of a composition shows 150 to 500 m
            }
        } else {
            $out['area'] = 'window';
        }
        if ($out['area'] === 'window') {
            [$out['scale'], $out['edge']] = ['side', 'dense'];
        } else {
            $out['side'] = (string) MapVillage::tileMetres($out);
            $pick = array_values(array_unique(array_filter((array) ($p['pick'] ?? []), fn ($l) => is_string($l) && preg_match('/^[A-Z][1-9]\d?$/', $l))));
            if ($pick) {
                $out['pick'] = $pick;
            }
        }
        foreach (self::TEXTS as $key => $max) {
            $out[$key] = mb_substr(trim((string) ($p[$key] ?? '')), 0, $max);
        }
        // the colours of the parts, as the page sends them ({code: hex, hex} or a hex), each one kept with its look
        foreach (self::partsOf($out) as $part) {
            $given = $p['part_colors'][$part] ?? null;
            $hex = is_array($given) ? ($given['hex'] ?? $given['code'] ?? null) : $given;
            if (is_string($hex) && ! Palette::isCustom($hex)) {
                $hex = app(Palette::class)->hex($hex);          // a spool's code or a built-in name: its look
            }
            $hex = Palette::isCustom($hex) ? strtolower($hex) : self::COLORS[$part];
            $out['part_colors'][$part] = ['code' => $hex, 'hex' => $hex];
        }

        return $out;
    }

    /** A place's own side from what was sent: whole metres, clamped into OWN_SIDE; null when it is no number. */
    public static function ownSide(mixed $v): ?int
    {
        if (! is_numeric($v) || ! is_finite((float) $v) || (float) $v <= 0) {
            return null;
        }

        return max(self::OWN_SIDE['min'], min(self::OWN_SIDE['max'], (int) round((float) $v)));
    }

    /** What the pages say of a side of its own: the range in the language's numbers ("Vlastní rozsah 150 až 2 000 m."). */
    public static function ownSideHint(): string
    {
        $n = fn (int $v): string => number_format($v, 0, '', app()->getLocale() === 'en' ? ',' : "\u{00A0}");

        return __('map.c.side.own.hint', ['min' => $n(self::OWN_SIDE['min']), 'max' => $n(self::OWN_SIDE['max'])]);
    }

    /** @return list<string> the parts printed one above the other, bottom first */
    public static function partsOf(array $p): array
    {
        $parts = self::PARTS[$p['type'] ?? 'city'] ?? self::PARTS['city'];

        // a city without roads has no part in the roads' colour
        return ($p['roads'] ?? 'raised') === 'none' ? array_values(array_diff($parts, ['roads'])) : $parts;
    }

    /**
     * The design as a model file, made in the queue: the page asks /api/files/{uuid} for its state and reads the phase
     * (report()) until it is ready.
     */
    public function create(array $params, ?AnonymousSession $session, ?User $user): ModelFile
    {
        $clean = self::clean($params);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        File::ensureDirectoryExists(dirname(Storage::disk(ModelFile::DISK)->path($rel)));
        $name = Str::slug($clean['name'] ?: $clean['place'] ?: 'map') ?: 'map';
        $file = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $user?->id, 'anonymous_session_id' => $session?->id,
            'original_name' => 'map-'.$name.'-'.$clean['size'].'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => 0, 'sha256' => '',
            'storage_path' => $rel, 'origin' => 'tool', 'origin_ref' => self::KIND, 'status' => ModelFile::STATUS_UPLOADED, 'tool_params' => $clean,
        ]);
        BuildMap::dispatch($file->id);

        return $file->refresh();
    }

    /**
     * The files the builder needs for a design, fetched or taken from the cache: the Overpass answer of the square
     * and, for a landscape, its height tiles. `$stage` is told what is being fetched (the page shows it).
     *
     * @return array{osm: string, dem: list<array{z: int, x: int, y: int, path: string}>, center: array{0: float, 1: float}, side_m: int, zoom: int, font: string, params: array<string, mixed>}
     *
     * @throws MapDataUnavailable
     */
    public function sources(array $clean, ?callable $stage = null): array
    {
        $side = (int) $clean['side'];
        $stage && $stage('osm');
        $osm = $this->data->osm((float) $clean['lat'], (float) $clean['lon'], $side, (string) $clean['type']);
        $dem = [];
        if ($clean['type'] === 'landscape') {
            $stage && $stage('terrain');
            $dem = $this->data->dem((float) $clean['lat'], (float) $clean['lon'], $side, self::ZOOM['landscape']);
        }

        return self::sourcesOf($clean, $osm, $dem);
    }

    /** The strip of the name in front of a place's map, mm: the map itself is that much smaller than the plate. */
    public const STRIP = 12;

    /**
     * The scale of a map as every place says it (the page's hint, the picture of the window, the facts of the model):
     * the window against the map's own side, to two digits ("1 : 1 400"). The same rule as map_measured.py and map.ts.
     */
    public static function scaleOf(float $sideM, float $mapMm): string
    {
        $n = $sideM * 1000 / max(1.0, $mapMm);
        $step = 10 ** max(0, (int) floor(log10($n)) - 1);

        return '1 : '.number_format(round($n / $step) * $step, 0, '', ' ');
    }

    /**
     * A place's design as the city OpenStreetMap can build of the same window (outside Czechia, the survey down):
     * the settings a city needs at their defaults, three colours by height as every city.
     */
    public static function asCity(array $clean): array
    {
        if (($clean['type'] ?? '') !== self::PLACE) {
            return $clean;
        }
        $city = ['type' => 'city', 'frame' => trim((string) ($clean['name'] ?? '')) !== '', 'green' => true] + $clean;
        foreach (self::PARTS['city'] as $part) {
            $city['part_colors'][$part] = ['code' => self::COLORS[$part], 'hex' => self::COLORS[$part]];
        }

        return $city;
    }

    /** A file of the map tool that was built from measurements (a single map, a composition or one of its tiles). */
    public static function isMeasured(?ModelFile $f): bool
    {
        // … or the colour twin of one (MapColours): it prints the same way, its notes copied from the map
        return $f !== null && (($f->origin === 'tool' && $f->origin_ref === self::KIND) || $f->origin === MapColours::ORIGIN) && ($f->tool_params['notes']['method'] ?? '') === 'measured';
    }

    /**
     * A text of the map tool with a count in it, in the form the language has for that count: "<key>.one" for 1,
     * "<key>.few" for 2 to 4 (Czech: 1 díl, 2 díly, 5 dílů), the key itself for the rest and wherever a form is not written.
     */
    public static function many(string $key, int $n, array $replace = []): string
    {
        $form = $n === 1 ? $key.'.one' : ($n >= 2 && $n <= 4 ? $key.'.few' : $key);

        return __(Lang::has($form, null, false) ? $form : $key, ['n' => $n] + $replace);
    }

    /** How such a map is printed (docs/W.md section 12): infill 10 % (the strength "low"), no supports: it has no overhangs. */
    public const PRINT = ['strength' => 'low', 'supports' => 'off'];

    /** Does this design ask for the measured method, and may it be tried at all (the switch, the place inside Czechia)? */
    public static function measured(array $clean): bool
    {
        return ($clean['type'] ?? '') === self::PLACE && (bool) config('maps.measured.enabled', true) && app(MapProviders::class)->for((float) $clean['lat'], (float) $clean['lon']) !== null;
    }

    /**
     * The files of a place from measurements (heights, the aerial photograph, outlines: a MapProvider) and the models of
     * its monuments (MapMonuments, when the design wants them), fetched or taken from the cache. The measurements come
     * from the provider that covers the point (MapProviders; the Czech survey, App\Domain\Tools\MapCuzk).
     *
     * @return array<string, mixed> params.json of engines/python/map_measured.py
     *
     * @throws MapDataUnavailable
     */
    public function measuredSources(array $clean, ?callable $stage = null, array $context = []): array
    {
        $lat = (float) $clean['lat'];
        $lon = (float) $clean['lon'];
        $side = (int) $clean['side'];
        $provider = $this->providers->for($lat, $lon) ?? throw new MapDataUnavailable('no_measurements', 'no provider covers the point');
        $sources = $provider->sources($lat, $lon, $side, $stage);
        $monuments = ! empty($clean['monuments']) ? $this->monuments->forWindow($lat, $lon, $side, $stage, $context, (float) ($clean['size'] ?? 180) / max(1, $side)) : ['models' => [], 'report' => []];

        return self::measuredOf($clean, $sources, $monuments['models']) + ['monument_report' => $monuments['report']];
    }

    /** The same, over files already on disk (a fixture): nothing is fetched. */
    public static function measuredOf(array $clean, array $sources, array $monuments = []): array
    {
        return $sources + ['monuments' => array_values($monuments), 'font' => str_replace('\\', '/', ParametricGenerator::fontPath('sans')), 'params' => $clean] + self::detail();
    }

    /**
     * The detail of the topographic map a place is built with (config/maps.php `measured`, docs/W.md section 15): lines
     * by their kind at widths a nozzle prints, the kinds of land as steps of height, parts sharing the tools of a
     * printer. Nothing when all of it is off: the builder then works as before the detail existed.
     *
     * @return array{detail?: array<string, mixed>}
     */
    public static function detail(): array
    {
        $step = (float) config('maps.measured.land_step', 0);
        $detail = array_filter([
            'lines' => (bool) config('maps.measured.detail', true),
            'land' => $step > 0 ? ['step' => $step, 'levels' => (array) config('maps.measured.land_levels', ['field' => 0, 'meadow' => 1, 'orchard' => 1, 'garden' => 1]), 'fence' => (float) config('maps.measured.land_fence', 0.6), 'furrow' => (float) config('maps.measured.land_furrow', 0.2)] : null,
            'sheds' => (bool) config('maps.measured.sheds', true),
            'spans' => (bool) config('maps.measured.spans', true),
            'open_spans' => (bool) config('maps.measured.spans', true) && (bool) config('maps.measured.open_spans', true),
            // generalisation by the scale of the print (docs/W.md section 16): the builder picks the level itself
            'generalise' => (bool) config('maps.measured.generalise', false),
            'tools' => (int) config('maps.measured.tools', 0),
        ]);

        return $detail ? ['detail' => $detail] : [];
    }

    /** The same, over files already on disk (a fixture, the examples): nothing is fetched. */
    public static function sourcesOf(array $clean, string $osm, array $dem = []): array
    {
        return [
            'osm' => str_replace('\\', '/', $osm), 'dem' => $dem, 'center' => [(float) $clean['lat'], (float) $clean['lon']], 'side_m' => (int) $clean['side'],
            'zoom' => self::ZOOM[$clean['type'] ?? 'city'], 'font' => str_replace('\\', '/', ParametricGenerator::fontPath('sans')),
            'params' => $clean + ['colors' => array_map(fn ($c) => $c['hex'], (array) ($clean['part_colors'] ?? []))],
        ];
    }

    /**
     * Builds the STL of a design over its source files: the job's work, and the examples' and the tests' way to a
     * map without the network.
     *
     * @return array{bbox: array{x: float, y: float, z: float}, volume_mm3: float, area_mm2: float, triangles: int, notes: array<string, mixed>}
     *
     * @throws EngineException
     */
    public function build(array $sources, string $dst, int $timeout = 300, string $script = 'map_tool.py'): array
    {
        $json = $dst.'.params.json';
        File::ensureDirectoryExists(dirname($dst));
        File::put($json, (string) json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            $r = $this->python->runScript($script, ['build', $json, $dst], $timeout);
        } finally {
            @unlink($json);
        }
        if (empty($r['ok']) || ! is_file($dst)) {
            throw new EngineException((string) ($r['code'] ?? $r['error'] ?? 'map_failed'));
        }

        return ['bbox' => $r['bbox'], 'volume_mm3' => (float) $r['volume_mm3'], 'area_mm2' => (float) $r['area_mm2'], 'triangles' => (int) $r['triangles'], 'notes' => (array) ($r['notes'] ?? [])];
    }

    /**
     * A place from measurements over its source files (measuredSources / measuredOf): the one-colour solid at `$dst`,
     * the colour parts at `$dst.design.3mf`, the picture from above at `$dst.top.png`.
     *
     * @return array{bbox: array{x: float, y: float, z: float}, volume_mm3: float, area_mm2: float, triangles: int, notes: array<string, mixed>}
     *
     * @throws EngineException `no_measurements` when the window has no heights (outside Czechia)
     */
    public function buildMeasured(array $sources, string $dst, int $timeout = 540): array
    {
        return $this->build(array_diff_key($sources, ['monument_report' => 1]), $dst, $timeout, 'map_measured.py');
    }

    /**
     * The area from above as a PNG (600 × 600): what the plate will show, drawn from the same data before the solid is built.
     *
     * @return array<string, mixed> buildings, roads_m, scale
     *
     * @throws EngineException
     */
    public function preview(array $sources, string $png): array
    {
        $json = $png.'.params.json';
        File::ensureDirectoryExists(dirname($png));
        File::put($json, (string) json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            $r = $this->python->runScript('map_tool.py', ['preview', $json, $png], 120);
        } finally {
            @unlink($json);
        }
        if (empty($r['ok']) || ! is_file($png)) {
            throw new EngineException((string) ($r['code'] ?? $r['error'] ?? 'map_failed'));
        }

        return array_diff_key($r, ['ok' => 1]);
    }

    /** What the page shows of a map made here: the tool's notes, and while it works, the phase it is in. */
    public static function report(ModelFile $f): ?array
    {
        if ($f->origin !== 'tool' || $f->kind() !== self::KIND) {
            return null;
        }
        $notes = (array) ($f->tool_params['notes'] ?? []);
        $stage = Storage::disk(ModelFile::DISK)->path($f->storage_path).'.stage';
        if ($f->status !== ModelFile::STATUS_READY && is_file($stage)) {
            $notes['stage'] = trim((string) file_get_contents($stage));
        }

        // a place built from OpenStreetMap (outside Czechia) prints as a city does: its parts are the city's
        $params = ($notes['method'] ?? '') === 'osm' ? self::asCity((array) $f->tool_params) : (array) $f->tool_params;
        if (($notes['method'] ?? '') === 'measured' && $f->status === ModelFile::STATUS_READY) {
            $notes['design_url'] = route('api.tools.map.design', ['modelFile' => $f->uuid]);
            if (empty($notes['tiles'])) {
                $notes['project_url'] = route('api.tools.map.project', ['modelFile' => $f->uuid]);
                // the way to the order in the map's colours, on a tool changer (MapColours); "Pokračovat" alone is one colour
                if (MapColours::offered($f)) {
                    $notes['colour_url'] = route('api.tools.map.colours', ['modelFile' => $f->uuid]);
                }
            } else {
                // a composition: its price and its orders are asked for the tiles together
                $notes['quote_url'] = route('api.tools.map.tiles.quote', ['modelFile' => $f->uuid]);
                $notes['order_url'] = route('api.tools.map.tiles.order', ['modelFile' => $f->uuid]);
            }
        }

        return $notes + ['regions' => array_values((array) ($f->tool_params['regions'] ?? [])), 'parts' => self::partsOf($params)];
    }

    /**
     * Height tiles of a hill, drawn here, for the examples and the tests: the tiles a square needs at the landscape's
     * zoom, each 256 × 256 Terrarium pixels (height = R·256 + G + B/256 − 32768) from 300 m at the rim of the square's
     * middle tile to 700 m in its centre. Kept in storage/app/tmp/map/dem-fixture.
     *
     * @return list<array{z: int, x: int, y: int, path: string}>
     */
    public static function demFixture(float $lat, float $lon, int $sideM): array
    {
        $zoom = self::ZOOM['landscape'];
        [$south, $west, $north, $east] = MapData::bbox($lat, $lon, $sideM);
        [$x0, $y0] = MapData::tile($north, $west, $zoom);
        [$x1, $y1] = MapData::tile($south, $east, $zoom);
        [$cx, $cy] = MapData::tile($lat, $lon, $zoom);
        $tiles = [];
        for ($y = (int) floor($y0); $y <= (int) floor($y1); $y++) {
            for ($x = (int) floor($x0); $x <= (int) floor($x1); $x++) {
                $path = storage_path(sprintf('app/tmp/map/dem-fixture/%d/%d/%d.png', $zoom, $x, $y));
                if (! is_file($path)) {
                    File::ensureDirectoryExists(dirname($path));
                    $img = imagecreatetruecolor(256, 256);
                    $reach = 256 * max(0.5, $sideM / 2 / (40075016.686 * cos(deg2rad($lat)) / (1 << $zoom)));      // half the square, in tile pixels
                    for ($py = 0; $py < 256; $py++) {
                        for ($px = 0; $px < 256; $px++) {
                            $d = hypot($x + $px / 256 - $cx, $y + $py / 256 - $cy) * 256 / $reach;
                            $h = 300 + 400 * max(0.0, 1 - $d * $d) + 32768;
                            $r = (int) floor($h / 256);
                            imagesetpixel($img, $px, $py, imagecolorallocate($img, $r, (int) floor($h - $r * 256), (int) round(($h - floor($h)) * 255)));
                        }
                    }
                    imagepng($img, $path);
                    imagedestroy($img);
                }
                $tiles[] = ['z' => $zoom, 'x' => $x, 'y' => $y, 'path' => $path];
            }
        }

        return $tiles;
    }

    /** The name of the file an example is drawn from: tests/fixtures/maps/<name>.json (the examples and the tests are offline). */
    public static function fixture(string $name): string
    {
        return base_path('tests/fixtures/maps/'.$name.'.json');
    }
}
