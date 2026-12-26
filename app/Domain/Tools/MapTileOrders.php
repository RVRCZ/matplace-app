<?php

namespace App\Domain\Tools;

use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\OrderService;
use App\Domain\Files\PaintedColors;
use App\Http\Controllers\Farm\OrderController;
use App\Models\FarmOrder;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The tiles of a composition ordered in their colours, all with one click (the admin; Roman, 26 Dec 2026: "tisknout se
 * bude jen na Prusovi s 8 barvami, jinde ne"; docs/W.md section 24). Every tile is an order of its own for the tool changer
 * (its colour twin, MapColours), and one ground is one spool on all of them: each colour of the design is printed from the
 * spool the leading order has for it, or neighbouring tiles would differ (each picks its nearest spools by itself). When a
 * tile is paid, the tiles still waiting take over the spools it was paid with (`follow`, OrderFlow::pay).
 */
final class MapTileOrders
{
    public function __construct(private readonly MapColours $colours, private readonly OrderService $orders) {}

    /**
     * The colour files of the tiles; `$make` starts those that do not exist (or failed), else they are only looked at.
     *
     * @return array<string, ModelFile|null> the tile's mark → its colour file
     */
    public function files(ModelFile $parent, User $user, bool $make): array
    {
        $out = [];
        foreach (MapVillage::tilesOf($parent) as $t) {
            $uuid = $t['file']->tool_params['colour_file'] ?? null;
            $out[$t['label']] = $make ? $this->colours->for($t['file'], null, $user) : (is_string($uuid) ? ModelFile::where('uuid', $uuid)->first() : null);
        }

        return $out;
    }

    /**
     * An order for every tile (one that exists and was not cancelled is kept), in the order of the tiles.
     *
     * @param  array<string, ModelFile>  $files  ready colour files (files())
     * @return list<FarmOrder>
     *
     * @throws FarmRefusal
     */
    public function order(ModelFile $parent, array $files, User $user): array
    {
        return Cache::lock('map-tile-orders:'.$parent->id, 120)->block(60, function () use ($files, $user) {
            $orders = $new = [];
            foreach ($files as $file) {
                $order = self::orderOf($file, $user->id);
                // (one that waits for another machine or in one colour is no print of the tool changer: it is left alone)
                if (! $order || ($order->paid_at === null && ! ($order->isByParts() && $order->printer?->isToolChanger()))) {
                    // switched off or out of reach: nothing is made, or the tiles would go to another machine in one colour
                    if (! $this->orders->offeredColors('standard')->contains(fn (array $r) => $r['printer']->isToolChanger())) {
                        throw new FarmRefusal('no_tool_changer');
                    }
                    $pick = app(OrderController::class)->preselect($file, 'standard', null, []);
                    $order = $this->orders->create($user, $file, 'standard', MapBuilder::PRINT['strength'], null, 1, 1.0, $pick['color'], MapBuilder::PRINT['supports'], null, null, null, null, $pick['by_parts'] ? $pick['parts'] : null);
                    $new[] = $order->id;
                }
                $orders[] = $order;
            }
            // whose spools the others take: a tile already paid, else one that waited here before, else the one of the most colours
            $lead = collect($orders)->sortBy(fn (FarmOrder $o) => [$o->paid_at ? 0 : 1, in_array($o->id, $new, true) ? 1 : 0, -count($o->partPlates())])->first();
            foreach ($orders as $order) {
                if (in_array($order->id, $new, true) && $order->id !== $lead->id) {
                    $this->take($order, $lead);
                }
            }

            return array_map(fn (FarmOrder $o) => $o->refresh(), $orders);
        });
    }

    /** A tile was paid: the tiles of its composition that still wait print from the same spools. Never lets a payment down. */
    public function follow(FarmOrder $paid): void
    {
        try {
            foreach ($this->siblings($paid) as $row) {
                if ($row['order'] && $row['order']->id !== $paid->id && $row['order']->paid_at === null) {
                    $this->take($row['order'], $paid);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('The other tiles of a map did not take the spools over', ['order' => $paid->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The composition this order's tile belongs to: every tile with its order, if it has one. [] for any other order and
     * for a composition of a single tile.
     *
     * @return list<array{label: string, order: ?FarmOrder}>
     */
    public function siblings(FarmOrder $order): array
    {
        $file = $order->modelFile;
        if ($file?->origin !== MapColours::ORIGIN || ! $order->user_id) {
            return [];
        }
        $uuid = ModelFile::where('uuid', (string) $file->origin_ref)->first()?->tool_params['village'] ?? null;
        $parent = is_string($uuid) ? ModelFile::where('uuid', $uuid)->first() : null;
        $tiles = $parent ? MapVillage::tilesOf($parent) : [];
        if (count($tiles) < 2) {
            return [];
        }

        return array_map(function (array $t) use ($order) {
            $twin = MapColours::twinOf($t['file']);

            return ['label' => $t['label'], 'order' => $twin?->id === $order->model_file_id ? $order : ($twin ? self::orderOf($twin, (int) $order->user_id) : null)];
        }, $tiles);
    }

    /** The latest order of a tile's colour file that was not cancelled. */
    private static function orderOf(ModelFile $file, int $userId): ?FarmOrder
    {
        return FarmOrder::where('model_file_id', $file->id)->where('user_id', $userId)->where('kind', FarmOrder::KIND_PRINT)
            ->whereNotIn('status', [FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED])->latest('id')->first();
    }

    /** `$order` prints every colour of the design from the spool `$lead` has for it; a colour the lead lacks keeps its own. */
    private function take(FarmOrder $order, FarmOrder $lead): void
    {
        $order->loadMissing('modelFile');
        $lead->loadMissing('modelFile');
        if (! $order->isByParts() || ! $lead->isByParts() || ! $order->awaitsChoices()) {
            return;
        }
        $hexOf = fn (FarmOrder $o, string $part): string => strtolower((string) PaintedColors::partHex($o->modelFile, $part));
        $spools = [];
        foreach ($lead->partPlates() as $p) {
            $spools[$hexOf($lead, (string) $p['part'])] = (int) $p['slot_id'];
        }
        $slots = FarmPrinterSlot::with('color')->where('farm_printer_id', $lead->farm_printer_id)->get()->keyBy('id');
        $slotOf = $known = $new = [];
        foreach ($order->partPlates() as $p) {
            $part = (string) $p['part'];
            $hex = $hexOf($order, $part);
            $slotOf[$part] = $spools[$hex] ?? ($slots->has((int) $p['slot_id']) ? (int) $p['slot_id'] : (int) $lead->farm_printer_slot_id);
            isset($spools[$hex]) ? $known[$part] = $hex : $new[$part] = $hex;
        }
        // the lead's own choice stays as it is; only a road, paved ground or path it does not have may move to a free spool
        if ($new) {
            $colour = fn (int $slot): int => (int) $slots[$slot]?->farm_color_id;
            $offered = $slots->filter(fn (FarmPrinterSlot $s) => $s->enabled && $s->color)->mapWithKeys(fn (FarmPrinterSlot $s) => [(int) $s->farm_color_id => (string) $s->color->hex])->all();
            [$picks] = MapColours::separate($known + $new, array_map($colour, $slotOf), $offered, $colour((int) $lead->farm_printer_slot_id));
            foreach (array_keys($new) as $part) {
                $slotOf[$part] = (int) ($slots->first(fn (FarmPrinterSlot $s) => $s->enabled && (int) $s->farm_color_id === (int) $picks[$part])?->id ?? $slotOf[$part]);
            }
        }
        $first = (string) ($order->partPlates()[0]['part'] ?? '');
        $this->orders->reslice($order, (string) $order->quality, (string) $order->strength, null, slotId: $slotOf[$first] ?? null, partSlotIds: $slotOf);
    }
}
