<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calculation\CalculationService;
use App\Domain\Calculation\PricingSource;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\PlateLayout;
use App\Domain\Files\PaintedColors;
use App\Engines\DTO\Dimensions;
use App\Http\Controllers\Controller;
use App\Models\AnonymousSession;
use App\Models\Calculation;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\PricesShown;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CalculationController extends Controller
{
    /** POST /api/calculations — {file: uuid, material, quality, infill, supports, scale, quantity, geometry?, rough_only?} */
    public function store(Request $request, CalculationService $service): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'uuid'],
            'material' => ['nullable', 'string', 'max:10'],
            'quality' => ['nullable', 'in:draft,standard,fine'],
            'infill' => ['nullable', 'integer', 'min:0', 'max:100'],
            'supports' => ['nullable'],
            'scale' => ['nullable', 'numeric', 'min:0.1', 'max:'.config('pricing.max_scale', 4)],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'vase' => ['nullable', 'boolean'],
            'geometry' => ['nullable', 'array'],
            'geometry.volume_mm3' => ['nullable', 'numeric', 'min:0'],
            'geometry.area_mm2' => ['nullable', 'numeric', 'min:0'],
            'geometry.overhang_share' => ['nullable', 'numeric', 'min:0', 'max:1'],   // the range by shape (ShapeRange) follows the browser's measure of the overhangs and the box
            'geometry.bbox' => ['nullable', 'array'],
            'geometry.bbox.x' => ['nullable', 'numeric', 'min:0'],
            'geometry.bbox.y' => ['nullable', 'numeric', 'min:0'],
            'geometry.bbox.z' => ['nullable', 'numeric', 'min:0'],
            'geometry.triangles' => ['nullable', 'integer', 'min:0'],
            'rough_only' => ['nullable', 'boolean'],   // a big model on the first page: the estimate and its range, no slice (TODO #41)
        ]);

        $file = ModelFile::where('uuid', $data['file'])->firstOrFail();
        $calc = $service->create(
            $file,
            $data,
            $request->attributes->get('anon_session'),
            $request->user(),
            $data['geometry'] ?? null,
            ! $request->boolean('rough_only'),
        );
        Track::event('calculation', $file, array_filter(['tool' => $file->origin === 'tool' ? $file->kind() : null]));

        return response()->json(['calculation' => self::measured($calc->load('modelFile'))], 201);
    }

    /** GET /api/calculations/{token} */
    public function show(Calculation $calculation): JsonResponse
    {
        return response()->json(['calculation' => self::measured($calculation->load('modelFile'))]);
    }

    /**
     * The answer the browser gets. When it carries the result, its owner has seen the exact price (from the slicer) or
     * the failure: measured once (docs/AJ.md). A rough estimate shows no price while the marketplace is off: no event.
     */
    private static function measured(Calculation $calculation): array
    {
        $described = self::describe($calculation);
        $tool = $calculation->modelFile?->origin === 'tool' ? $calculation->modelFile->kind() : null;
        if ($calculation->status === Calculation::STATUS_DONE && ! empty($described['prices'])) {
            Track::outcome('price_shown', $calculation, array_filter(['kind' => 'exact', 'tool' => $tool]));
        } elseif ($calculation->status === Calculation::STATUS_FAILED) {
            Track::outcome('failed', $calculation, array_filter(['step' => 'calculation', 'tool' => $tool]));
        }

        return $described;
    }

    /**
     * Stored prices, except when the marketplace is off: then a calculation shared from before shows the farm's
     * current list, not the printers' lists it was computed with.
     */
    private static function currentPrices(Calculation $c): ?array
    {
        if (config('features.marketplace') || ! $c->prices || ! $c->slicer || ! empty($c->pricing_context['farm'])) {
            return $c->prices;
        }
        $service = app(CalculationService::class);
        $profiles = app(PricingSource::class)->fromContext(['farm' => true], (string) ($c->params['material'] ?? 'PLA'));

        return $service->pricesFor((float) ($c->slicer['grams'] ?? 0), (int) ($c->slicer['minutes'] ?? 0), (int) ($c->params['quantity'] ?? 1), $profiles);
    }

    /**
     * The first price list's total in one colour (the price as shown) and printed in the file's painted colours on one
     * plate (PaintedColors::extra: the tower and the changes on top of the same grams and minutes); null for a file
     * without colours or a calculation without a price yet.
     *
     * @return array{one: float, multi: float, count: int, changes: int}|null
     */
    private static function colorPrices(Calculation $c, ?array $prices): ?array
    {
        $file = $c->modelFile;
        if (! $file || PaintedColors::printed($file) === []) {
            return null;
        }
        $material = (string) ($c->params['material'] ?? 'PLA');
        // a map in its colours (MapColours): both numbers are the farm's binding prices its order page shows (OrderService::
        // quoteForFile, in one colour and in colour on the tool changer) – the calculation's own slice priced the colour
        // changes at a spool changer's rate, 2.2 min each, and showed another number than the order (order 666, 6 Dec 2026)
        if ($file->toolChangerOnly() && OrderService::quoteBeforeSlice()) {
            $orders = app(OrderService::class);
            $user = $c->owner_user_id ? User::find($c->owner_user_id) : null;
            $session = ! $user && $c->anonymous_session_id ? AnonymousSession::find($c->anonymous_session_id) : null;
            $one = $orders->quoteForFile($file, $user, $session, max(1, (int) ($c->params['quantity'] ?? 1)), $material);
            $multi = $orders->quoteForFile($file, $user, $session, max(1, (int) ($c->params['quantity'] ?? 1)), $material, true);
            if ($one && $multi) {
                return ['one' => (float) $one['total'], 'multi' => (float) $multi['total'], 'count' => count(PaintedColors::printed($file)), 'changes' => PaintedColors::changes($file), 'plates' => 1, 'farm' => true];
            }
        }
        $extra = PaintedColors::extra($file, (string) ($c->params['quality'] ?? 'standard'), (float) ($c->params['scale'] ?? 1), $material);
        $done = $c->status === Calculation::STATUS_DONE && $prices && $c->slicer;
        $rough = is_array($c->rough) ? $c->rough : null;
        $list = $done ? $prices : ($rough['prices'] ?? null);
        if (! $extra || ! $list || ! isset($list[0]['total'])) {
            return null;
        }
        $grams = (float) ($done ? ($c->slicer['grams'] ?? 0) : ($rough['grams'] ?? 0));
        $minutes = (int) ($done ? ($c->slicer['minutes'] ?? 0) : ($rough['minutes'] ?? 0));
        $quantity = max(1, (int) ($c->params['quantity'] ?? 1));
        // the copies share a plate and its changes (the changes go by layers, not by pieces); more copies than a plate
        // holds take more plates, every one with its changes – the plates counted as the farm lays them
        // (PlateLayout::towerGrid: the pieces as they lie, the prime tower's band), docs/AL.md §14.8
        $piece = Dimensions::fromArray((array) $file->bbox)->scaled(max(0.01, (float) ($c->params['scale'] ?? 1)));
        $max = PlateLayout::towerGrid($piece, Dimensions::fromArray((array) config('pricing.bed_mm')), (float) app(FarmSettings::class)->get('bed_margin_mm'), (int) $extra['count'])['max'];
        $plates = $max > 0 ? (int) ceil($quantity / $max) : $quantity;
        $profiles = app(PricingSource::class)->fromContext($c->pricing_context ?? ($done ? null : ['farm' => true]), $material);
        $multi = app(CalculationService::class)->pricesFor($grams + $extra['grams'] * $plates / $quantity, $minutes + (int) ceil($extra['minutes'] * $plates / $quantity), $quantity, $profiles);

        return ['one' => (float) $list[0]['total'], 'multi' => (float) ($multi[0]['total'] ?? $list[0]['total']), 'count' => $extra['count'], 'changes' => $extra['changes'] * $plates, 'plates' => $plates];
    }

    public static function describe(Calculation $c): array
    {
        // a closed farm (PricesShown, docs/AL.md §23.9): the calculation of a visitor who is not an admin carries the size, the grams
        // and the print time, never a price (the page /c/<token>, the API, an article's card)
        $hidden = PricesShown::hidden();

        return [
            'token' => $c->token,
            'url' => route('calc.share', $c->token),
            'status' => $c->status,
            'error' => $c->error,
            'params' => $c->params,
            'rough' => (config('features.marketplace') && ! $hidden) || ! is_array($c->rough) ? $c->rough : collect($c->rough)->except(['prices'])->all(),   // printers' rough lists never leak past the switch
            'slicer' => $c->slicer ? collect($c->slicer)->except(['gcode_path', 'raw'])->all() : null,
            'prices' => $prices = $hidden ? [] : self::currentPrices($c),
            // a painted 3MF (docs/AL.md §14): the price in one colour and in its colours, with the colour changes of one plate
            'colors' => $hidden ? null : self::colorPrices($c, $prices),
            'file' => $c->modelFile ? UploadController::describe($c->modelFile) : null,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
