<?php

namespace App\Domain\Farm;

use App\Domain\Calculation\MaterialCatalog;
use App\Domain\Calculation\RoughEstimator;
use App\Domain\Files\PaintedColors;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\MapVillage;
use App\Domain\Tools\ModelEditor;
use App\Engines\DTO\Dimensions;
use App\Models\Calculation;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;

/**
 * The minutes and grams of an order before it is sliced (docs/AN.md §27): what the binding price is made of. The grams
 * come from the calculator's rough estimate (RoughEstimator: real/estimate median 1.01, p10–p90 0.86–1.23 on 317
 * production orders, 1 Dec 2026); its minutes are too low for the farm (median 1.46×), so the minutes come from a
 * log-linear formula fitted on the farm's own prints (config farm.quote.minutes). Copies multiply both.
 */
final class PreSliceQuote
{
    public function __construct(private readonly RoughEstimator $rough, private readonly MaterialCatalog $catalog, private readonly FarmSettings $settings) {}

    /**
     * @return array{minutes: int, grams: float, inputs: array<string, mixed>}
     */
    public function estimate(FarmOrder $order, FarmPrinter $printer, FarmMaterial $material): array
    {
        if ($order->isGiant()) {
            return $this->estimateParts($order, $printer, $material);
        }
        $file = $order->modelFile;
        // a map in its colours (MapColours): its colour file is the bodies of the project laid one over another (its surface
        // half as large again as the print's), so the plastic and the outlines are the map's own solid's, and the colour
        // changes of its layers come on top (below). Order 666 (6 Dec 2026): 453 min promised, 630 sliced
        $colour = $file?->toolChangerOnly() ? $file : null;
        if ($colour && ($solid = MapColours::sourceOf($colour))) {
            $file = $solid;
        }
        $scale = (float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1);
        $volume = (float) ($file?->volume_mm3 ?? 0);
        $area = $file?->area_mm2 !== null ? (float) $file->area_mm2 : null;
        $quality = (string) ($order->quality ?: 'standard');
        $infill = (int) (PrintSettings::of($order)['infill'] ?? ((array) $this->settings->get('strengths'))[(string) $order->strength]['infill'] ?? 15);
        // a map from measurements has no overhangs: no share of supports, whatever the order says
        $map = MapBuilder::isMeasured($file);
        $s = $map ? 0.0 : $this->supports($order);

        $rough = $this->rough->estimate($volume, $area, (string) $material->code, $quality, $infill, false, $scale);
        // the farm's own density of the kind (a silk, a PETG) where the calculator's catalogue knows another
        $density = (float) $material->density > 0 ? (float) $material->density / $this->catalog->density((string) $material->code) : 1.0;
        // supports left to the slicer add their share by how likely they are (s = 1 is the estimator's "with supports")
        $grams = max(0.1, (float) $rough['grams'] * $density * (1 + ((float) config('pricing.rough.support_factor', 1.12) - 1) * $s));

        // the height as it prints (the check's, once the model was laid on the plate), else the file's box in this size
        $dims = $order->check['piece_dims'] ?? $order->check['dims'] ?? null;
        $height = is_array($dims) && isset($dims['z']) ? (float) $dims['z'] : (float) ($file?->bbox['z'] ?? 0) * $scale;
        // the surface of one piece in cm²; a file without a measured one: a cube of its volume
        $areaCm2 = $area !== null ? $area * $scale ** 2 / 100 : 6 * (($volume * $scale ** 3) ** (2 / 3)) / 100;
        $family = self::family($printer);
        // a map of a place is timed by its own rule (mapMinutes): its grams and the length of the outlines of its layers
        $mapTime = $map ? self::mapMinutes($grams, (array) ($file->tool_params['notes']['print'] ?? []), max((float) ($file->bbox['x'] ?? 0), (float) ($file->bbox['y'] ?? 0)) * $scale, $height, $areaCm2, $family, $quality, $scale) : null;
        $minutes = $mapTime ? $mapTime['minutes'] : self::minutes($grams, $height, $areaCm2, $s, $family, $quality);
        $copies = max(1, (int) $order->copies);
        // … in its colours on the tool changer: every change of a layer takes the tool (measured with Orca 2.5 and the INDX
        // profiles, config farm.quote.map.tool_change_min); the copies share the plate's layers and so its changes
        $changes = $colour && $order->isByParts() ? PaintedColors::changes($colour, $quality, $scale) : 0;
        $changeMinutes = $changes * (float) config('farm.quote.map.tool_change_min', 0.32);
        $changeGrams = $changes * (float) config('farm.quote.map.tool_change_g', 0.0);

        return [
            'minutes' => max(1, (int) round($minutes * $copies + $changeMinutes)),
            'grams' => round($grams * $copies + $changeGrams, 1),
            'inputs' => ['grams' => round($grams, 1), 'height_mm' => round($height, 1), 'area_cm2' => round($areaCm2, 1), 'supports' => round($s, 2),
                'family' => $family, 'quality' => $quality, 'infill' => $infill, 'scale' => round($scale, 4), 'copies' => $copies, 'printer' => $printer->key, 'material' => $material->code] + ($mapTime ? array_diff_key($mapTime, ['minutes' => 1]) : [])
                + ($changes ? ['colour_changes' => $changes, 'change_minutes' => (int) round($changeMinutes)] : []),
        ];
    }

    /**
     * A giant statue (docs/AW.md §E): its file is the sum of its pieces, each one printable on its own, so the estimate is the
     * sum over the pieces (the cut tool measured every one: volume, surface, box as it lies). The grams of a piece are its
     * volume × the density of the kind × `farm.giant.fill_factor`, its minutes the fitted formula of one piece. The pins and
     * keys count too (they print as pieces of their own). `inputs.parts` lists them: {part, minutes, grams, dims}.
     *
     * @return array{minutes: int, grams: float, inputs: array<string, mixed>}
     */
    public function estimateParts(FarmOrder $order, FarmPrinter $printer, FarmMaterial $material): array
    {
        if (MapVillage::isCompositionFile($order->modelFile)) {
            $rows = $this->tileRows($order->modelFile, $printer, $material, (string) ($order->quality ?: 'standard'), (int) (PrintSettings::of($order)['infill'] ?? $this->settings->infillFor((string) ($order->strength ?: MapBuilder::PRINT['strength']))));

            return ['minutes' => max(1, (int) array_sum(array_column($rows, 'minutes'))), 'grams' => round((float) array_sum(array_column($rows, 'grams')), 1),
                'inputs' => ['parts' => $rows, 'family' => self::family($printer), 'quality' => (string) ($order->quality ?: 'standard'), 'printer' => $printer->key, 'material' => $material->code, 'map' => 'tiles']];
        }
        $rows = $this->partRows($order->modelFile, $printer, $material, (string) ($order->quality ?: 'standard'), (string) $order->supports ?: 'auto');
        $minutes = array_sum(array_column($rows, 'minutes'));
        $grams = array_sum(array_column($rows, 'grams'));

        return [
            'minutes' => max(1, (int) $minutes),
            'grams' => round((float) $grams, 1),
            'inputs' => ['parts' => $rows, 'family' => self::family($printer), 'quality' => (string) ($order->quality ?: 'standard'), 'printer' => $printer->key, 'material' => $material->code,
                'fill_factor' => (float) config('farm.giant.fill_factor', 1.0)],
        ];
    }

    /**
     * The estimate of every piece of a cut model: {part, minutes, grams, dims: {x, y, z}} in the order the cut tool listed them.
     *
     * @return list<array{part: string, minutes: int, grams: float, dims: array{x: float, y: float, z: float}}>
     */
    public function partRows(?ModelFile $file, FarmPrinter $printer, FarmMaterial $material, string $quality = 'standard', string $supports = 'auto'): array
    {
        if (! $file) {
            return [];
        }
        if (MapVillage::isCompositionFile($file)) {
            return $this->tileRows($file, $printer, $material, $quality, $this->settings->infillFor(MapBuilder::PRINT['strength']));
        }
        $pieces = collect((array) ($file->tool_params['pieces'] ?? []))->keyBy('name');
        $boxes = (array) ($file->tool_params['parts_bbox'] ?? []);
        $density = (float) $material->density > 0 ? (float) $material->density : $this->catalog->density((string) $material->code);
        $fill = (float) config('farm.giant.fill_factor', 1.0);
        $s = $this->supportsFor($file->id, $supports);
        $family = self::family($printer);
        $rows = [];
        foreach (ModelEditor::partsOf($file) as $part) {
            $piece = (array) ($pieces[$part] ?? []);
            $box = (array) ($boxes[$part] ?? []);
            $grams = max(0.1, (float) ($piece['volume_mm3'] ?? 0) / 1000 * $density * $fill);
            $dims = ['x' => (float) ($box[0] ?? 0), 'y' => (float) ($box[1] ?? 0), 'z' => (float) ($box[2] ?? 0)];
            $areaCm2 = isset($piece['area_mm2']) ? (float) $piece['area_mm2'] / 100 : 6 * (((float) ($piece['volume_mm3'] ?? 0)) ** (2 / 3)) / 100;
            // the fitted formula was calibrated on parts of tens to hundreds of grams; a part of kilograms is floored by the throughput of the nozzle
            $floor = $grams / max(1.0, (float) config('farm.giant.g_per_hour', 40)) * 60;
            $rows[] = ['part' => $part, 'minutes' => max(1, (int) ceil(max(self::minutes($grams, $dims['z'], $areaCm2, $s, $family, $quality), $floor))), 'grams' => round($grams, 1), 'dims' => $dims];
        }

        return $rows;
    }

    /**
     * The tiles of a map composed of tiles (MapVillage, docs/W.md section 12), each estimated as the single map it is: grams
     * from the calculator's rough estimate (a tile is a plate with walls, not a solid block: the giant statue's volume ×
     * density would double it), minutes from the fitted formula without supports, times the map factor.
     *
     * @return list<array{part: string, minutes: int, grams: float, dims: array{x: float, y: float, z: float}}>
     */
    public function tileRows(ModelFile $file, FarmPrinter $printer, FarmMaterial $material, string $quality, int $infill): array
    {
        $pieces = collect((array) ($file->tool_params['pieces'] ?? []))->keyBy('name');
        $boxes = (array) ($file->tool_params['parts_bbox'] ?? []);
        $density = (float) $material->density > 0 ? (float) $material->density / $this->catalog->density((string) $material->code) : 1.0;
        $family = self::family($printer);
        $rows = [];
        foreach (ModelEditor::partsOf($file) as $part) {
            $piece = (array) ($pieces[$part] ?? []);
            $box = (array) ($boxes[$part] ?? []);
            $volume = (float) ($piece['volume_mm3'] ?? 0);
            $area = isset($piece['area_mm2']) ? (float) $piece['area_mm2'] : null;
            $grams = max(0.1, (float) $this->rough->estimate($volume, $area, (string) $material->code, $quality, $infill, false, 1.0)['grams'] * $density);
            $dims = ['x' => (float) ($box[0] ?? 0), 'y' => (float) ($box[1] ?? 0), 'z' => (float) ($box[2] ?? 0)];
            $areaCm2 = $area !== null ? $area / 100 : 6 * ($volume ** (2 / 3)) / 100;
            $time = self::mapMinutes($grams, (array) ($piece['print'] ?? []), max($dims['x'], $dims['y']), $dims['z'], $areaCm2, $family, $quality);
            $rows[] = ['part' => $part, 'minutes' => max(1, (int) ceil($time['minutes'])), 'grams' => round($grams, 1), 'dims' => $dims];
        }

        return $rows;
    }

    /**
     * Minutes of a map of a place from measurements (docs/W.md section 13). Such a map is a plate with hundreds of small
     * walls: its time is the plastic it takes plus the outlines the nozzle draws in every layer. The builder counts the
     * length of those outlines over all layers (`notes.print.wall_m`, metres), and
     *
     *     minutes = (per_gram · grams + per_wall_m · wall_m) · family · quality · margin      (config farm.quote.map)
     *
     * hit 18 slices of 11 places and two tiles of a village on 180 and 250 mm plates within −7 … +7 % before the margin (the flat × 1.5 of the
     * figures' formula was 14 to 41 % low). A map built before the builder counted its outlines has no `wall_m`: the
     * figures' formula without its family term, times `map_minutes_factor` + `per_plate_mm` for every millimetre of
     * plate over 100 (1.82 at 180 mm, 2.10 at 250 mm), times the map's own family term.
     *
     * @param  array<string, mixed>  $print  notes.print of the map (or of the tile)
     * @return array{minutes: float, map: string, map_factor?: float, wall_m?: float}
     */
    public static function mapMinutes(float $grams, array $print, float $plateMm, float $heightMm, float $areaCm2, ?string $family, string $quality, float $scale = 1.0): array
    {
        $c = (array) config('farm.quote.map');
        $machine = (float) ($c['family'][$family] ?? 1.0);
        $wall = (float) ($print['wall_m'] ?? 0) * $scale ** 2;   // a larger map has longer outlines and more layers
        if ($wall > 0) {
            $minutes = ((float) ($c['per_gram'] ?? 1.23) * $grams + (float) ($c['per_wall_m'] ?? 1.22) * $wall) * $machine * (float) ($c['quality'][$quality] ?? 1.0) * max(1.0, (float) ($c['margin'] ?? 1.0));

            return ['minutes' => $minutes, 'map' => 'walls', 'wall_m' => round($wall, 1)];
        }
        $factor = self::mapFactor($plateMm);

        return ['minutes' => self::minutes($grams, $heightMm, $areaCm2, 0.0, null, $quality) * $factor * $machine, 'map' => 'factor', 'map_factor' => $factor];
    }

    /**
     * How many times longer a map from measurements prints than the figures' formula says, when the map does not carry
     * the length of its outlines: config farm.quote.map_minutes_factor, more on a larger plate, never under 1.
     */
    public static function mapFactor(float $plateMm = 0.0): float
    {
        return max(1.0, (float) config('farm.quote.map_minutes_factor', 1.5) + (float) config('farm.quote.map.per_plate_mm', 0.004) * max(0.0, $plateMm - 100));
    }

    /**
     * Whether a piece of this box and volume (mm and mm³ as it prints) could be printed on one plate at all: the longest
     * side within config farm.quote.max_mm, the volume within max_cm3. Over either there is no price before the slice
     * (OrderService::quoting, quoteForFile) and the order waits for the slice as before the quote: the estimate of such a
     * file is nonsense and does not even fit the order's columns (order 599, 1 Dec 2026: a life-size statue cut into 42
     * pieces in one file, a mesh of 199 shells whose volume came out as 185 m³, 38 tons of filament, the page failed).
     */
    public static function printable(?Dimensions $dims, float $volumeMm3): bool
    {
        return ($dims === null || $dims->max() <= (float) config('farm.quote.max_mm', 600))
            && $volumeMm3 <= (float) config('farm.quote.max_cm3', 20000) * 1000;
    }

    /** Minutes of one piece: the fitted formula (config farm.quote.minutes). */
    public static function minutes(float $grams, float $heightMm, float $areaCm2, float $supports, ?string $family, string $quality): float
    {
        $c = (array) config('farm.quote.minutes');
        $ln = fn (float $v): float => log(max(0.1, $v));

        return exp((float) $c['intercept'] + (float) $c['grams'] * $ln($grams) + (float) $c['height'] * $ln($heightMm) + (float) $c['area'] * $ln($areaCm2)
            + (float) $c['supports'] * $supports + (float) ($c['family'][$family] ?? 0) + (float) ($c['quality'][$quality] ?? 0));
    }

    /** The machine's family by the prefix of its key (the longest one that matches); null = none of them. */
    public static function family(FarmPrinter $printer): ?string
    {
        $found = null;
        foreach (array_keys((array) config('farm.quote.minutes.family')) as $prefix) {
            if (str_starts_with((string) $printer->key, (string) $prefix) && strlen((string) $prefix) > strlen((string) $found)) {
                $found = (string) $prefix;
            }
        }

        return $found;
    }

    /**
     * 0 without supports, 1 with; `auto` by the overhanging share of the surface the first page measured (the file's
     * latest calculation, as OrderController::estimateFor), ramped like ShapeRange; unknown = config supports_unknown.
     */
    private function supports(FarmOrder $order): float
    {
        return $this->supportsFor($order->model_file_id, (string) $order->supports);
    }

    private function supportsFor(?int $fileId, string $mode): float
    {
        if ($mode === 'off') {
            return 0.0;
        }
        $rough = $fileId ? Calculation::query()->where('model_file_id', $fileId)->whereNotNull('rough')->latest('id')->value('rough') : null;
        $share = is_array($rough) && isset($rough['shape']['overhang_share']) && is_numeric($rough['shape']['overhang_share']) ? (float) $rough['shape']['overhang_share'] : null;
        if ($share === null) {
            return (float) config('farm.quote.supports_unknown', 0.5);
        }
        [$a, $b] = array_map('floatval', (array) config('farm.quote.overhang_share', [0.05, 0.3]));

        return $b <= $a ? ($share >= $b ? 1.0 : 0.0) : max(0.0, min(1.0, ($share - $a) / ($b - $a)));
    }
}
