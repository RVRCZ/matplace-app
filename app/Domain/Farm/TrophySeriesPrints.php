<?php

namespace App\Domain\Farm;

use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophySeries;
use App\Models\FarmOrder;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A series of trophies ordered as ONE order (docs/AX.md §19; the owner, 6 Dec 2026: "jak mapy"). The customer sees one order with one
 * price (pieces × the band of the figure, TrophySeriesPrice), pays it once and gets one parcel. When it is paid every distinct line of
 * the series becomes a child order of its own (FarmOrder kind "piece", parent_id, piece, `series` = its row), the very mechanism of a
 * giant statue and a map of tiles (GiantPrints): no customer, no price, no mails; sliced one after another; the parent goes "printing"
 * with its first piece and "done" with its last; a stopped piece waits for the operator and is printed again alone.
 *
 * Unlike a part of a statue, a piece of a series is a whole painted file in three colours (figure, base, lettering): it is sliced for one
 * machine that changes spools by itself, with the spools of its colours (TrophyColors::plan: gold, silver or bronze by its placing, the
 * base black), and waits in that machine's queue like any order (Dispatcher::queue), once the series is queued.
 */
final class TrophySeriesPrints
{
    public function __construct(private readonly OrderService $orders) {}

    /** The paid series' pieces as orders of their own, the first slice started. Asked twice, nothing happens twice. */
    public function start(FarmOrder $parent): void
    {
        DB::transaction(function () use ($parent) {
            $fresh = FarmOrder::with(['slot.color.material', 'slot.printer'])->whereKey($parent->id)->lockForUpdate()->first();
            if (! $fresh?->isSeries() || $fresh->pieces()->exists()) {
                return;
            }
            $rows = array_values((array) ($fresh->series['pieces'] ?? []));
            $files = ModelFile::whereIn('uuid', array_column($rows, 'file'))->get()->keyBy('uuid');
            foreach ($rows as $i => $row) {
                $file = $files[$row['file'] ?? ''] ?? $fresh->modelFile;
                $spools = $this->spools($file, $row['color'] ?? null, (string) $fresh->quality) ?? ['slot' => $fresh->slot, 'plates' => []];
                $slot = $spools['slot'];
                $piece = FarmOrder::create([
                    'token' => Str::random(32), 'number' => $fresh->number.'-'.sprintf('%02d', $i + 1), 'kind' => FarmOrder::KIND_PIECE,
                    'parent_id' => $fresh->id, 'piece' => $i + 1, 'model_file_id' => $file?->id ?? $fresh->model_file_id,
                    'status' => FarmOrder::STATUS_UPLOADED, 'slice_run' => 0, 'quality' => $fresh->quality, 'strength' => $fresh->strength, 'supports' => $fresh->supports,
                    'copies' => max(1, (int) ($row['copies'] ?? 1)), 'unit_scale' => 1, 'scale' => 1,
                    'farm_color_id' => $slot?->farm_color_id ?? $fresh->farm_color_id, 'farm_material_id' => $slot?->color?->farm_material_id ?? $fresh->farm_material_id,
                    'farm_printer_id' => $slot?->farm_printer_id ?? $fresh->farm_printer_id, 'farm_printer_slot_id' => $slot?->id ?? $fresh->farm_printer_slot_id,
                    'by_parts' => $spools['plates'] !== [], 'part_plates' => $spools['plates'] ?: null,
                    'currency' => $fresh->currency, 'delivery' => Shipping::PICKUP, 'note' => self::line($row),
                    'series' => array_intersect_key($row, array_flip(['file', 'name', 'dedication', 'place', 'color', 'copies'])) + ['token' => (string) ($fresh->series['token'] ?? '')],
                ]);
                $piece->events()->create(['from' => null, 'to' => $piece->status, 'actor' => 'system', 'note' => 'piece '.($i + 1).' of the trophy series '.$fresh->number.($slot ? ' on '.$slot->printer?->key : '')]);
            }
            $fresh->forceFill(['plates' => max(1, count($rows)), 'plates_done' => 0])->save();
        });
        $parent->refresh();
        app(GiantPrints::class)->sliceNext($parent);
    }

    /**
     * The machine and the spools a piece prints from: its colour's spool and the black of that machine, or the trophy's own colours on
     * the machine nearest to them (TrophyColors::plan). Null when no machine with a changer can print it in colours: the piece then
     * takes the series' own spool in one colour.
     *
     * @return array{slot: FarmPrinterSlot, plates: list<array<string, mixed>>}|null
     */
    private function spools(?ModelFile $file, ?string $color, string $quality): ?array
    {
        $print = $file ? TrophySeries::printFile($file) : null;
        $plan = $print ? TrophyColors::plan($print, $color, $quality) : null;
        if (! $plan) {
            return null;
        }
        try {
            return ['slot' => $plan['slot'], 'plates' => $this->orders->spoolsForParts($plan['slot'], OrderService::designParts($print), $plan['parts'])];
        } catch (FarmRefusal $e) {
            Log::warning('Trophy piece without its colours', ['file' => $print->uuid, 'reason' => $e->reason]);

            return null;
        }
    }

    /**
     * The pieces of a series for a page: their lines, colours, copies and how far each is (before the payment: the rows of the series).
     *
     * @return list<array{n: int, line: string, color: ?string, copies: int, state: string, number: ?string}>
     */
    public function parts(FarmOrder $parent): array
    {
        $pieces = $parent->pieces()->with('printJobs')->get();
        if ($pieces->isEmpty()) {
            return array_map(fn (array $row, int $i) => ['n' => $i + 1, 'line' => self::line($row), 'color' => TrophyColors::known($row['color'] ?? null), 'copies' => max(1, (int) ($row['copies'] ?? 1)), 'state' => 'waiting', 'number' => null],
                array_values((array) ($parent->series['pieces'] ?? [])), array_keys(array_values((array) ($parent->series['pieces'] ?? []))));
        }

        return $pieces->map(function (FarmOrder $p): array {
            $job = $p->printJobs->first(fn ($j) => $j->isActive());

            return ['n' => (int) $p->piece, 'line' => self::line((array) $p->series), 'color' => TrophyColors::known($p->series['color'] ?? null), 'copies' => (int) $p->copies,
                'state' => in_array($p->status, GiantPrints::PRINTED, true) ? 'done' : ($job || $p->status === FarmOrder::STATUS_PRINTING ? 'printing' : 'waiting'), 'number' => $p->number];
        })->all();
    }

    /** A piece as a line of a page, a note or a mail: "Jan Novák; kapitán; 1. místo" (a piece without a name of its own: "—"). */
    public static function line(array $row): string
    {
        $line = implode('; ', array_filter([(string) ($row['name'] ?? ''), (string) ($row['dedication'] ?? ''), (string) ($row['place'] ?? '')], fn (string $s) => $s !== ''));

        return $line !== '' ? $line : '—';
    }
}
