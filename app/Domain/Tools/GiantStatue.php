<?php

namespace App\Domain\Tools;

use App\Domain\Design\PartDesign;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GiantPacking;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\PreSliceQuote;
use App\Engines\Exceptions\EngineException;
use App\Models\AnonymousSession;
use App\Models\FarmMaterial;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The giant statue (/tools/giant, docs/AW.md): a figure scaled to up to 3 m, cut for the farm's biggest bed into numbered pieces
 * with pins, priced by its pieces. Everything the page asks of the server is here, the controller only carries it: the bed the
 * cut is made for, the planes of the preview (CutPlanner, no Python), the price range before the cut, the cut itself (the tool
 * of /tools/split and /tools/life-size with the giant's numbers), the fixed price after it, and "write to me when it can be done".
 */
final class GiantStatue
{
    /** The tool's own key: the cut file is a life_size file marked `giant` in tool_params. */
    public const ORIGIN_REF = 'life_size';

    /** Cuts a visitor may start in a day (the first cut runs on the first model, every move of the slider is another): a guest, an account; config farm.giant.cuts_* overrides. */
    public const CUTS_GUEST = 5;

    public const CUTS_USER = 15;

    public function __construct(private readonly OrderService $orders, private readonly FarmSettings $settings, private readonly PreSliceQuote $quotes) {}

    /** The cut file of the giant page: the order made of it is a giant order (OrderService::create). */
    public static function isGiantFile(?ModelFile $file): bool
    {
        return $file !== null && $file->origin === 'tool' && $file->origin_ref === self::ORIGIN_REF && ! empty($file->tool_params['giant']);
    }

    /**
     * Days of printing: ceil((the minutes of the pieces + one changeover per plate) / (machines × 24 × 60)), at least one. `machines` is
     * counted from the farm (OrderService::giantMachines), never taken from the config.
     */
    public static function days(int|float $minutes, int $plates = 0, int $machines = 1): int
    {
        $swap = (int) app(FarmSettings::class)->get('changeover_minutes');

        return max(1, (int) ceil(($minutes + $plates * $swap) / (max(1, $machines) * 24 * 60) - 1e-9));
    }

    /** The wall of the hollow by the height (mm), as engines/python/edit_tool.py wall_for. */
    public static function wallFor(float $heightMm): float
    {
        return $heightMm < 300 ? 2.0 : ($heightMm <= 1000 ? 3.0 : ($heightMm <= 2000 ? 4.0 : 5.0));
    }

    /**
     * The machine the statue is cut for and the usable bed in mm: the machine the setting `giant_bed` names when it is on, else the farm's
     * biggest; the farm's margin is kept free on each side of the plate; nothing is taken off the height.
     *
     * @return array{x: float, y: float, z: float, printer_key: ?string}
     */
    public function bed(): array
    {
        $printer = null;
        $key = trim((string) $this->settings->get('giant_bed'));
        if ($key !== '') {
            $printer = FarmPrinter::where('key', $key)->where('enabled', true)->first();
        }
        $printer ??= $this->orders->printers()->sortByDesc(fn (FarmPrinter $p) => $p->bedVolume())->first();
        if ($printer) {
            $bed = [(float) $printer->bed_x, (float) $printer->bed_y, (float) $printer->bed_z];
        } else {
            $largest = $this->orders->largestBed();
            $bed = $largest ? [$largest->x, $largest->y, $largest->z] : array_values(array_map('floatval', (array) config('pricing.bed_mm')));
        }
        $margin = 2 * (float) $this->settings->get('bed_margin_mm');

        return ['x' => round($bed[0] - $margin, 1), 'y' => round($bed[1] - $margin, 1), 'z' => $bed[2], 'printer_key' => $printer?->key];
    }

    /**
     * What the preview needs for a height: the cutting planes in the scaled model's own frame, how many pieces the planes make at
     * most, the wall, the bed, the size. `too_many` when more than `max_parts` pieces or no number of cuts fits; `too_big` when
     * a side is longer than the page's height reaches.
     *
     * @return array<string, mixed>
     */
    public function plan(ModelFile $src, float $heightCm, string $base = 'none'): array
    {
        $box = (array) $src->bbox;
        $z = (float) ($box['z'] ?? 0);
        if ($z <= 0) {
            throw new EngineException('edit_failed');
        }
        $min = (float) config('farm.giant.min_height_cm', 50);
        $max = (float) config('farm.giant.max_height_cm', 300);
        $heightCm = max($min, min($max, $heightCm));
        $factor = $heightCm * 10 / $z;
        $ext = [(float) $box['x'] * $factor, (float) $box['y'] * $factor, $heightCm * 10];
        $tooBig = max($ext) > $max * 10;
        $plate = null;
        if ($base === 'plate') {
            [$ext, $plate] = self::plateExtents($ext);
        }
        $bed = $this->bed();
        $planes = CutPlanner::planes($ext, [$bed['x'], $bed['y'], $bed['z']]);
        $cells = $planes ? CutPlanner::cells($planes) : null;
        $limit = (int) config('farm.giant.max_parts', 99);

        return [
            'planes' => $planes, 'cells' => $planes ? [count($planes['x']) + 1, count($planes['y']) + 1, count($planes['z']) + 1] : null,
            'parts_max' => $cells, 'too_many' => $planes === null || $cells > $limit, 'too_big' => $tooBig, 'max_parts' => $limit,
            'wall' => self::wallFor($heightCm * 10), 'bed' => ['x' => $bed['x'], 'y' => $bed['y'], 'z' => $bed['z']], 'height_cm' => $heightCm,
            'factor' => round($factor, 4), 'scaled' => array_map(fn ($v) => round($v, 1), $ext), 'base_d' => $plate,
        ];
    }

    /** The size with a base plate under (the Python tool's plate_extents): a 30 mm disc, the footprint's diagonal × 1.15, 300 mm at least. */
    public static function plateExtents(array $ext): array
    {
        $d = max(300.0, hypot($ext[0], $ext[1]) * 1.15);

        return [[max($ext[0], $d), max($ext[1], $d), $ext[2] + 30.0 - 0.5], round($d, 1)];
    }

    /**
     * The price before the cut: a range from the model's surface (grams = surface × scale² × wall × density × fill factor, ×0.85 … ×1.3),
     * the minutes of an average piece times the pieces, run through the order's own price function. Null when the farm has no machine.
     *
     * @return array<string, mixed>|null
     */
    public function range(ModelFile $src, array $plan, ?string $materialCode = null): ?array
    {
        $bed = $this->bed();
        $printer = $bed['printer_key'] ? FarmPrinter::where('key', $bed['printer_key'])->first() : null;
        $material = $printer ? ($this->orders->loadedMaterials($printer)->first(fn (FarmMaterial $m) => $materialCode !== null && $m->code === $materialCode) ?? $this->orders->loadedMaterials($printer)->first()) : null;
        if (! $printer || ! $material || ! $plan['planes'] || (float) $src->volume_mm3 <= 0) {
            return null;
        }
        $factor = (float) $plan['factor'];
        $wall = (float) $plan['wall'];
        $density = ((float) $material->density > 0 ? (float) $material->density : 1.24) / 1000;        // g per mm³
        // a file without a measured surface: a cube of its volume, as PreSliceQuote does
        $area = ((float) $src->area_mm2 > 0 ? (float) $src->area_mm2 : 6 * ((float) $src->volume_mm3) ** (2 / 3)) * $factor ** 2;
        $volume = (float) $src->volume_mm3 * $factor ** 3;
        if ($plan['base_d']) {
            $r = (float) $plan['base_d'] / 2;
            $area += 2 * M_PI * $r * $r + 2 * M_PI * $r * 30;
            $volume += M_PI * $r * $r * 30;
        }
        $shell = min($area * $wall, $volume) * (float) config('farm.giant.fill_factor', 1.0);
        $grams = $shell * $density;
        // the cells of the plan the model really touches: a figure fills a part of its box
        $box = (array) $plan['scaled'];
        $fill = $volume > 0 && $box[0] * $box[1] * $box[2] > 0 ? min(1.0, $volume / ($box[0] * $box[1] * $box[2])) : 0.2;
        $parts = max(1, min((int) $plan['parts_max'], (int) round($plan['parts_max'] * min(1.0, 0.25 + 2 * $fill))));
        $cell = [$box[0] / $plan['cells'][0], $box[1] / $plan['cells'][1], $box[2] / $plan['cells'][2]];
        $each = $grams / $parts;
        // the same floor by the nozzle's throughput as the fixed price of a piece has (PreSliceQuote::partRows): the range must not promise less than the cut
        $floor = $each / max(1.0, (float) config('farm.giant.g_per_hour', 40)) * 60;
        $minutes = max(PreSliceQuote::minutes($each, min($cell), $area / $parts / 100, 0.5, PreSliceQuote::family($printer), 'standard'), $floor) * $parts;
        $machines = $this->orders->giantMachines(null, null, (string) $material->code);
        $low = $this->orders->priceOfEstimate((int) round($minutes * 0.85), $grams * 0.85, $printer, $material, true);
        $high = $this->orders->priceOfEstimate((int) round($minutes * 1.3), $grams * 1.3, $printer, $material, true);

        return [
            'parts' => $parts, 'grams' => [round($grams * 0.85), round($grams * 1.3)], 'minutes' => [(int) round($minutes * 0.85), (int) round($minutes * 1.3)],
            'days' => [self::days($minutes * 0.85, $parts, $machines), self::days($minutes * 1.3, $parts, $machines)], 'machines' => $machines, 'total' => [(float) $low['total'], (float) $high['total']], 'currency' => Money::CZK,
            'parcel' => GiantPacking::parcelAllowed($grams), 'boxes' => GiantPacking::boxes($grams),
            'deposit' => $high['giant']['deposit'] ?? null, 'material' => (string) $material->code, 'printer' => (string) $printer->key,
        ];
    }

    /**
     * The cut: the model scaled to the height and cut for the bed, in the queue (App\Jobs\EditModel). The file is marked `giant`; only
     * this page marks it, the order made of it is a giant order.
     *
     * @param  array{height_cm: float, base?: string, joint?: string, numbers?: bool, wall?: float}  $in
     *
     * @throws EngineException too_many_pieces | too_big | edit_failed
     */
    public function cut(ModelFile $src, array $in, ?AnonymousSession $session, ?User $user, ModelEditor $editor): ModelFile
    {
        $base = ($in['base'] ?? 'none') === 'plate' ? 'plate' : 'none';
        $plan = $this->plan($src, (float) $in['height_cm'], $base);
        if ($plan['too_big']) {
            throw new EngineException('too_big');
        }
        if ($plan['too_many']) {
            throw new EngineException('too_many_pieces');
        }
        $bed = $this->bed();
        $margin = 2 * ModelEditor::MARGIN;       // the editor takes its own margins off a custom bed; ours are off already
        $params = [
            'height_cm' => $plan['height_cm'], 'base' => $base, 'joint' => in_array($in['joint'] ?? 'pins', ['pins', 'dovetail', 'none'], true) ? $in['joint'] ?? 'pins' : 'pins',
            'numbers' => (bool) ($in['numbers'] ?? true), 'wall' => (float) ($in['wall'] ?? 0), 'hollow' => true, 'lay' => true,
            'bed' => 'custom', 'bed_x' => min(600, $bed['x'] + $margin), 'bed_y' => min(600, $bed['y'] + $margin), 'bed_z' => min(600, $bed['z']),
        ];

        return $editor->make($src, 'life_size', $params, $session, $user, ['giant' => true, 'finish' => in_array($in['finish'] ?? 'smooth', ['smooth', 'supports'], true) ? $in['finish'] ?? 'smooth' : 'smooth']);
    }

    /** One cut at a time of this many in a day: the guest's and the account's own limit, counted in the cache. */
    public function allowCut(?AnonymousSession $session, ?User $user, bool $count = true): bool
    {
        $who = $user ? 'u'.$user->id : 's'.($session?->id ?? 'x');
        $key = 'giant:cuts:'.$who.':'.now()->format('Ymd');
        $limit = $user ? (int) config('farm.giant.cuts_user', self::CUTS_USER) : (int) config('farm.giant.cuts_guest', self::CUTS_GUEST);
        $n = (int) Cache::get($key, 0);
        if ($n >= $limit) {
            return false;
        }
        if ($count) {
            Cache::put($key, $n + 1, now()->endOfDay());
        }

        return true;
    }

    /**
     * The fixed price of a cut file (docs/AN.md §27 over the pieces): the order's own price function on an order that is never saved.
     *
     * @return array<string, mixed>|null null when the farm has no machine or does not price before the slice (the page keeps its range)
     */
    public function quote(ModelFile $cut, ?User $user, ?AnonymousSession $session, ?string $materialCode = null): ?array
    {
        if (! self::isGiantFile($cut) || ! $cut->isReady()) {
            return null;
        }
        $q = $this->orders->quoteForFile($cut, $user, $session, 1, $materialCode);
        if (! $q || empty($q['giant'])) {
            return null;
        }
        $report = (array) ($cut->tool_params['report'] ?? []);
        $warnings = array_values(array_intersect((array) ($report['warnings'] ?? []), ['thin_parts', 'small_pieces_dropped']));

        return ['total' => $q['total'], 'currency' => $q['currency'], 'parts' => (int) $q['giant']['parts'], 'grams' => (float) $q['giant']['grams'], 'minutes' => (int) $q['giant']['minutes'],
            'days' => (int) $q['giant']['days'], 'machines' => (int) ($q['giant']['machines'] ?? 1), 'boxes' => (int) $q['giant']['boxes'], 'parcel' => (bool) $q['giant']['parcel'], 'deposit' => $q['giant']['deposit'],
            'warnings' => $warnings, 'material' => $q['material'], 'height_cm' => $cut->tool_params['height_cm'] ?? null];
    }

    /**
     * The earlier designs of this visitor the statue can be made of: ready files from a bust, a figure, a pet (generated), uploaded or
     * made by a tool other than this one, the last twelve.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(?User $user, ?AnonymousSession $session): array
    {
        if (! $user && ! $session?->id) {
            return [];
        }
        $rows = ModelFile::query()
            ->where('status', ModelFile::STATUS_READY)
            ->where(fn ($q) => $user ? $q->where('owner_user_id', $user->id) : $q->where('anonymous_session_id', $session->id)->whereNull('owner_user_id'))
            ->where(fn ($q) => $q->where('origin', '!=', 'tool')->orWhere(fn ($t) => $t->where('origin', 'tool')->where('origin_ref', '!=', self::ORIGIN_REF)))
            ->whereNotNull('stl_path')->whereNotNull('bbox')
            ->latest('id')->limit(12)->get();

        return $rows->map(fn (ModelFile $f) => ['uuid' => $f->uuid, 'name' => (string) $f->original_name, 'kind' => $f->kind(), 'bbox' => $f->bbox,
            'preview' => route('api.files.preview', $f->uuid), 'stl_url' => route('api.files.stl', $f->uuid)])->values()->all();
    }

    /** "Write to me when it can be done": the e-mail kept as a request that says `later`, nothing is sent and no person is promised. */
    public function later(Request $request, string $email, string $text): void
    {
        $part = app(PartDesign::class);
        $intake = $part->intake($request, null, $text);
        $part->later($intake, $email);
    }
}
