<?php

namespace App\Domain\Files;

use App\Domain\Calculation\MaterialCatalog;
use App\Domain\Farm\ColorLimit;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\ParametricGenerator;
use App\Engines\Mesh\StlFile;
use App\Engines\Repair\PythonTool;
use App\Models\ModelFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The colours an uploaded 3MF is painted in (TODO #50, docs/AL.md §14): Bambu Studio, OrcaSlicer and Anycubic Slicer
 * Next keep them as `paint_color` on every triangle, PrusaSlicer as `slic3rpe:mmu_segmentation`, older files as base
 * materials or an extruder per object (engines/python/colors_tool.py reads them all).
 *
 *   analyse    when the upload is processed (ProcessModelFile): the colours by area, the small ones (under
 *              engines.colors.merge_below per cent, and beyond what the farm's biggest changer holds, ColorLimit::farm,
 *              7 with the Kobra X) joined to the colour of their body; the converted STL written again ordered by
 *              colour with `groups` (triangle ranges) for the viewer;
 *              how many 0.2 mm layers hold 2, 3, 4 colours (the colour changes of a one-plate print)
 *   parts      for the farm: one part per printed colour (color_1… by area), the painted areas as inlays 1.2 mm deep
 *              (the colour splitter of /tools/colors with the same merge), into files/<uuid>/parts where
 *              OrderService::partStl looks for parts; made once, when the order is prepared
 *
 * Stored on the file as `colors` (null for a file without colours):
 *   {v, status: done|failed, count, merged, too_many, max, colors: [{hex, share 0..1, merged, into?, extruder, sources}],
 *    groups: [{hex, from, to}]|null, layers: {"2": n, …}, height, split_triangles, ms, error?}
 *   `max` is the colour limit the analysis merged with; the parts are cut with the same number, whatever the farm holds later.
 */
final class PaintedColors
{
    public function __construct(private readonly PythonTool $python) {}

    /**
     * Reads the colours of a 3MF and orders its STL by them. Null when the file is not a 3MF; a failure is kept as
     * `status: failed` and never fails the upload (the model prints in one colour as before).
     *
     * @return array<string, mixed>|null
     */
    public function analyse(ModelFile $file, string $stlAbs): ?array
    {
        return $this->read($file, $stlAbs)['colors'];
    }

    /**
     * analyse(), and with `$convert` the 3MF's STL written to `$stlAbs` by the same reading of the file (`stl` says whether
     * it was): a painted model of 1.4 M triangles was read twice, 9 s by the PHP converter and 28 s here (1 Dec 2026,
     * docs/AL.md §14.10). Without it (a file the tool cannot read) the converter does its work as before.
     *
     * @return array{colors: array<string, mixed>|null, stl: bool}
     */
    public function read(ModelFile $file, string $stlAbs, bool $convert = false): array
    {
        if ($file->ext !== '3mf') {
            return ['colors' => null, 'stl' => false];
        }
        $t = microtime(true);
        // as many colours as the farm's biggest changer holds (the Kobra X 7); the smaller ones join their body
        // … a file that prints in colour on a tool changer alone (a map in its colours): as many as a tool changer holds
        $max = $file->toolChangerOnly() ? ColorLimit::toolChangers() : ColorLimit::farm();
        try {
            $r = $this->python->runScript('colors_tool.py', ['upload', $file->absolutePath(), $stlAbs, (string) json_encode([
                'merge_below' => self::mergeBelow($file), 'max_colors' => $max, 'stl' => $convert,
            ])], (int) config('engines.colors.timeout', 180));
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => $e->getMessage()];
        }
        $ms = (int) round((microtime(true) - $t) * 1000);
        if (empty($r['ok'])) {
            Log::warning('3MF colours could not be read', ['file' => $file->id, 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 300)]);

            return ['colors' => ['v' => 1, 'status' => 'failed', 'error' => mb_substr((string) ($r['code'] ?? $r['error'] ?? 'failed'), 0, 200), 'ms' => $ms], 'stl' => false];
        }
        $stl = $convert && ! empty($r['stl']) && StlFile::binaryCount($stlAbs) > 0;
        if (empty($r['has_colors'])) {
            return ['colors' => null, 'stl' => $stl];   // one colour: nothing to show, nothing to change
        }

        return ['stl' => $stl, 'colors' => ['v' => 1, 'status' => 'done', 'count' => (int) $r['count'], 'merged' => (int) ($r['merged'] ?? 0), 'too_many' => (bool) ($r['too_many'] ?? false), 'max' => $max,
            'colors' => array_values((array) $r['colors']), 'groups' => $r['groups'] ?? null, 'layers' => (array) ($r['layers'] ?? []),
            'height' => (float) ($r['height'] ?? 0), 'split_triangles' => (int) ($r['split_triangles'] ?? 0), 'ms' => $ms]];
    }

    /**
     * Under how many per cent of the area a colour joins its body: the setting for a file painted in a slicer (the
     * turtle's eyes, 0.8 %), none for a model coloured here (App\Domain\Tools\ModelPainter): every colour of it was
     * put there on purpose, and its specks under the nozzle's width were merged when it was written.
     */
    public static function mergeBelow(ModelFile $file): float
    {
        // (a map in its colours neither: its water or its paths are a small share and a colour of their own)
        return in_array($file->origin, ['paint', MapColours::ORIGIN], true) ? 0.0 : (float) config('engines.colors.merge_below', 1.0);
    }

    /** The printed colours of a file painted in two or more (largest first), as hex. */
    public static function printed(ModelFile $file): array
    {
        $c = $file->colors;
        if (! is_array($c) || ($c['status'] ?? null) !== 'done' || (int) ($c['count'] ?? 0) < 2) {
            return [];
        }

        return array_values(array_column(array_filter((array) $c['colors'], fn ($x) => is_array($x) && empty($x['merged'])), 'hex'));
    }

    /** An upload (not a tool's design) painted in two printed colours or more: the farm prints it on one plate or not in colour. */
    public static function painted(?ModelFile $file): bool
    {
        return $file !== null && $file->origin !== 'tool' && self::printed($file) !== [];
    }

    /** The parts of a painted upload the farm prints: color_1… one per printed colour. */
    public static function partNames(ModelFile $file): array
    {
        $n = count(self::printed($file));

        return $n >= 2 ? array_map(fn ($i) => 'color_'.$i, range(1, $n)) : [];
    }

    /** The colour of one part (color_2 → the second printed colour), null when it is not one. */
    public static function partHex(ModelFile $file, string $part): ?string
    {
        // a design of /tools/colors: the colour its own report names for the part
        if ($file->origin === 'tool' && $file->origin_ref === 'colors') {
            $hex = collect((array) ($file->tool_params['report']['colors'] ?? []))->firstWhere('part', $part)['hex'] ?? null;

            return is_string($hex) ? $hex : null;
        }

        return preg_match('/^color_(\d{1,2})$/', $part, $m) ? (self::printed($file)[(int) $m[1] - 1] ?? null) : null;
    }

    /**
     * The parts of every printed colour as STL in files/<uuid>/parts (made once; the splitter takes about 10 s for the
     * turtle of 317 686 triangles). False when they cannot be made: the order then prints in one colour.
     */
    public function ensureParts(ModelFile $file): bool
    {
        $names = self::partNames($file);
        if (! $names) {
            return false;
        }
        $dir = Storage::disk(ModelFile::DISK)->path($file->dir().'/parts');
        $have = fn () => array_filter($names, fn ($n) => is_file($dir.'/'.$n.'.stl'));
        if (count($have()) === count($names)) {
            return true;
        }
        File::ensureDirectoryExists($dir);
        $out = $dir.'/all.stl';
        $t = microtime(true);
        try {
            // the same merge as the analysis (its `max`), so the parts are the colours the customer saw
            $r = $this->python->runScript('edit_tool.py', ['colors', $file->absolutePath(), $out, (string) json_encode([
                'depth' => 1.2, 'in_place' => true, 'merge_below' => self::mergeBelow($file), 'max_colors' => (int) (($file->colors['max'] ?? 0) ?: ($file->toolChangerOnly() ? ColorLimit::toolChangers() : ColorLimit::farm())),
            ]), $dir], (int) config('engines.colors.timeout', 180) * 2);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => $e->getMessage()];
        }
        $colors = (array) $file->colors;
        $colors['parts'] = ['ok' => ! empty($r['ok']) && count($have()) === count($names), 'ms' => (int) round((microtime(true) - $t) * 1000),
            'warnings' => (array) ($r['notes']['warnings'] ?? []), 'error' => empty($r['ok']) ? mb_substr((string) ($r['code'] ?? $r['error'] ?? ''), 0, 200) : null];
        $file->forceFill(['colors' => $colors])->save();
        if (! $colors['parts']['ok']) {
            Log::warning('3MF colour parts could not be made', ['file' => $file->id, 'error' => $colors['parts']['error'], 'have' => array_values($have())]);
        }

        return $colors['parts']['ok'];
    }

    /**
     * The painted 3MF itself as the project Orca slices on one plate (docs/AL.md §14): every colour mapped onto the
     * filament of its part (`$partFilament`: color_1 → 1-based filament), a merged colour onto its body's, scaled and
     * moved as the parts were on the plate, the project's purge matrix left to Orca (it computes one from the spools'
     * colours). Orca paints every layer exactly, no inlays: the turtle's yellow on its curved shell sliced as parts was
     * refused (the inlay hangs in the air on its own, the support check stops the slice), the painted file was not.
     * `$copies`: where every piece of the plate goes, as offsets from the first one (mm): the same object placed again.
     * False when it cannot be done (a colour from base materials has no extruder to map): the order then cannot print
     * in colour (PrepareFarmOrder says why and offers one colour).
     *
     * @param  array<string, int>  $partFilament
     * @param  array{0: float, 1: float, 2: float}  $move
     * @param  list<array{0: float, 1: float, 2: float}>  $copies
     */
    public function project(ModelFile $file, string $out, float $scale, array $move, array $partFilament, array $copies = [[0.0, 0.0, 0.0]]): bool
    {
        $c = $file->colors;
        $printed = self::printed($file);
        if ($file->ext !== '3mf' || ! $printed || ! is_array($c)) {
            return false;
        }
        $map = [];
        foreach ((array) $c['colors'] as $color) {
            $extruder = (int) ($color['extruder'] ?? 0);
            if ($extruder < 1) {
                return false;   // a colour from the file's materials: no extruder to map
            }
            $hex = empty($color['merged']) ? $color['hex'] : ($color['into'] ?? $printed[0]);
            $k = array_search($hex, $printed, true);
            $filament = $k === false ? null : ($partFilament['color_'.($k + 1)] ?? null);
            if (! $filament) {
                return false;
            }
            $map[(string) $extruder] = (int) $filament;
        }
        try {
            $r = $this->python->runScript('colors_tool.py', ['repaint', $file->absolutePath(), $out, (string) json_encode([
                'map' => $map, 'scale' => $scale, 'move' => array_values($move), 'keep_project' => true,
                // print settings of single parts (a map in its colours: ironing on the roads alone, MapColours::partSettings)
                'part_settings' => (object) MapColours::partSettings($file),
                'copies' => array_map(fn ($c) => array_map('floatval', array_values($c)), array_values($copies)),
            ])], (int) config('engines.colors.timeout', 180));
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => $e->getMessage()];
        }
        if (empty($r['ok']) || ! is_file($out)) {
            Log::warning('The painted 3MF could not be mapped onto the order\'s filaments', ['file' => $file->id, 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 300)]);

            return false;
        }

        return true;
    }

    /**
     * What a slicer project for a printer at home needs to open in the file's colours (ProjectExporter, hint `colours`):
     * a filament per colour (two parts of one colour share it), the painted 3MF mapped onto them (`project`, written at
     * `$out`; null when its colours are no filaments of a slicer), and the same colours as triangle ranges of the file's
     * STL (`runs`: [from, to, filament]; null when the STL is not ordered by them). Null when neither can be had: the
     * project then opens in one colour as before.
     *
     * @return array{hexes: list<string>, project: ?string, runs: ?list<array{0: int, 1: int, 2: int}>}|null
     */
    public function forProject(ModelFile $file, string $out, float $scale): ?array
    {
        $printed = array_map('strtolower', self::printed($file));
        $hexes = array_values(array_unique($printed));
        if (count($hexes) < 2) {
            return null;
        }
        $filament = array_flip($hexes);
        $partFilament = [];
        foreach ($printed as $i => $hex) {
            $partFilament['color_'.($i + 1)] = $filament[$hex] + 1;
        }
        $pieces = self::pieces($file);
        $runs = $pieces === null ? null : array_map(fn (array $p) => [$p['tris'][0], $p['tris'][1], $partFilament[$p['name']]], $pieces);
        $project = $this->project($file, $out, $scale, [0.0, 0.0, 0.0], $partFilament) ? $out : null;

        return $project === null && $runs === null ? null : ['hexes' => $hexes, 'project' => $project, 'runs' => $runs];
    }

    /**
     * The same for a design made here whose colours share layers: a plate with its motif flush in it (`multi_material`)
     * or the inlays of /tools/colors. Every part is a closed body, so the project gives each its own filament (`bodies`)
     * instead of painting the surface. `stl`: the design with its triangles grouped by part, which is what `runs` count
     * in. Null for a design in one colour, and for one whose colours lie one on another (ModelFile::colorChanges: the
     * project stops the printer at a height).
     *
     * @return array{hexes: list<string>, project: null, runs: list<array{0: int, 1: int, 2: int}>, bodies: true, stl: string}|null
     */
    public static function ofDesign(ModelFile $file): ?array
    {
        $p = (array) $file->tool_params;
        if ($file->origin !== 'tool' || ! ($split = $file->origin_ref === 'colors') && (empty($p['multi_material']) || ! isset(ParametricGenerator::FIELDS[(string) $file->origin_ref]))) {
            return null;
        }
        $grouped = $split ? ['stl' => $file->absoluteStlPath(), 'pieces' => (array) ($p['pieces'] ?? [])] : app(ParametricGenerator::class)->piecesOf($file);
        $hexes = $runs = [];
        $at = 0;
        foreach ($grouped['pieces'] as $piece) {
            $name = (string) ($piece['name'] ?? '');
            $hex = strtolower((string) (($p['part_colors'][$name]['hex'] ?? null) ?: self::partHex($file, $name)));
            // the ranges have to name a colour for every triangle, one after another
            if (! preg_match('/^#[0-9a-f]{6}$/', $hex) || (int) ($piece['tris'][0] ?? -1) !== $at || (int) ($piece['tris'][1] ?? 0) <= $at) {
                return null;
            }
            $k = array_search($hex, $hexes, true);
            if ($k === false) {
                $k = count($hexes);
                $hexes[] = $hex;
            }
            $runs[] = [$at, $at = (int) $piece['tris'][1], $k + 1];
        }

        return count($hexes) < 2 || ! is_file((string) $grouped['stl']) || StlFile::binaryCount($grouped['stl']) !== $at ? null
            : ['hexes' => $hexes, 'project' => null, 'runs' => $runs, 'bodies' => true, 'stl' => $grouped['stl']];
    }

    /**
     * The colour changes a one-plate print of the file needs and what they add per piece: one change per layer for every
     * colour beyond the first that the layer holds (the slicer ends a layer in the colour the next one starts with), from
     * the 0.2 mm layers the analysis counted, scaled to the quality's layer and the model's scale; each change flushes
     * `flush_mm3` into the tower and the infill and takes `change_minutes` (measured on the turtle with Orca 2.4 for the
     * S1 with ACE, docs/AL.md §14.5). Null for a file not painted in two colours or more.
     *
     * @return array{count: int, changes: int, grams: float, minutes: int}|null
     */
    public static function extra(ModelFile $file, string $quality = 'standard', float $scale = 1.0, string $material = 'PLA'): ?array
    {
        if (self::printed($file) === []) {
            return null;
        }
        $changes = self::changes($file, $quality, $scale);
        if ($file->toolChangerOnly()) {
            // a map in its colours prints on the tool changer: a change takes the tool, no tower, almost no purge, at the rate the
            // price before the slice counts it too (PreSliceQuote, config farm.quote.map.tool_change_*; docs/W.md section 20)
            return ['count' => count(self::printed($file)), 'changes' => $changes, 'grams' => round($changes * (float) config('farm.quote.map.tool_change_g', 0.0), 1),
                'minutes' => (int) ceil($changes * (float) config('farm.quote.map.tool_change_min', 0.32))];
        }
        $density = app(MaterialCatalog::class)->density($material);
        $grams = $changes * (float) config('engines.colors.flush_mm3', 30) / 1000.0 * $density + (float) config('engines.colors.tower_g', 0.5);

        return ['count' => count(self::printed($file)), 'changes' => $changes, 'grams' => round($grams, 1), 'minutes' => (int) ceil($changes * (float) config('engines.colors.change_minutes', 2.2))];
    }

    /**
     * The colour changes of one plate of the file: one per layer for every colour beyond the first that the layer holds, from
     * the 0.2 mm layers the analysis counted, scaled to the quality's layer and the model's scale. 0 for a file in one colour.
     */
    public static function changes(ModelFile $file, string $quality = 'standard', float $scale = 1.0): int
    {
        if (self::printed($file) === []) {
            return 0;
        }
        $layer = (float) (config('pricing.quality_layer_mm.'.$quality) ?: 0.2);
        $per02 = 0;
        foreach ((array) ($file->colors['layers'] ?? []) as $k => $n) {
            $per02 += max(0, (int) $k - 1) * (int) $n;
        }

        return (int) round($per02 * 0.2 / $layer * max(0.1, $scale));
    }

    /**
     * The painted file's STL as the parts of its order, for the order's preview before the parts are made: its STL is
     * ordered by colour (`groups`), every range named after its part (color_1…). Null when the ranges are not exactly
     * the printed colours (a colour merged into another, an STL that is not the painted mesh).
     *
     * @return list<array{name: string, tris: array{0: int, 1: int}}>|null
     */
    public static function pieces(ModelFile $file): ?array
    {
        $groups = array_values((array) (($file->colors['groups'] ?? null) ?: []));
        $printed = array_map('strtolower', self::printed($file));
        if (count($groups) < 2 || count($groups) !== count($printed)) {
            return null;
        }
        $out = [];
        foreach ($groups as $i => $g) {
            if (! is_array($g) || strtolower((string) ($g['hex'] ?? '')) !== $printed[$i] || ! isset($g['from'], $g['to'])) {
                return null;
            }
            $out[] = ['name' => 'color_'.($i + 1), 'tris' => [(int) $g['from'], (int) $g['to']]];
        }

        return $out;
    }

    /**
     * What the pages show of the colours: the list by area (share 0..1, merged ones with the colour they joined), the
     * preview's triangle ranges and the counts. Null for a file without colours or whose colours could not be read.
     *
     * @return array{colors: list<array<string, mixed>>, groups: ?list<array<string, mixed>>, info: array<string, mixed>}|null
     */
    public static function describe(ModelFile $file): ?array
    {
        $c = $file->colors;
        if (! is_array($c) || ($c['status'] ?? null) !== 'done') {
            return null;
        }

        return [
            'colors' => array_map(fn ($x) => array_filter(['hex' => $x['hex'], 'share' => (float) $x['share'], 'merged' => (bool) ($x['merged'] ?? false), 'into' => $x['into'] ?? null], fn ($v) => $v !== null), (array) $c['colors']),
            'groups' => $c['groups'] ?? null,
            'info' => ['count' => (int) $c['count'], 'merged' => (int) ($c['merged'] ?? 0), 'too_many' => (bool) ($c['too_many'] ?? false), 'status' => 'done'],
        ];
    }
}
