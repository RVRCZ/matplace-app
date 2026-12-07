<?php

namespace App\Domain\Farm;

use App\Engines\DTO\Dimensions;
use App\Jobs\PrepareFarmOrder;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\FarmPrintJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A giant statue (docs/prompts/velka-socha.md): one customer's order, 10 to 99 parts, many machines at once.
 *
 * Every part is a small order of its own (FarmOrder kind "piece", parent_id, piece): it is sliced, queued, printed,
 * stopped and printed again exactly like any other order, so one spoiled part never stops the statue. A piece has no
 * customer, no price and no mails; the customer sees the parent alone. The pieces are made when the parent is paid and
 * sliced one after another on the slow queue; none of them starts before the operator approves the parent (the parent
 * is "paid" till then, and the dispatcher takes pieces only of a parent that is queued or printing).
 *
 * The machine: a piece is sliced for one class of machines (the same slicer profile, plate and tuning) and any machine
 * of the class with the colour loaded takes it when it has nothing of its own to print – customers' other orders always
 * go first. The classes share the parts so that they finish together; parts that fit only the big plates go there.
 */
final class GiantPrints
{
    /** A parent in these states lets its pieces print. */
    public const RUNNING = [FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_PRINTING];

    /** Pieces that are printed. */
    public const PRINTED = [FarmOrder::STATUS_DONE, FarmOrder::STATUS_HANDED_OVER];

    /** A slice started longer ago than this that says nothing was lost with its worker. */
    private const SLICE_LOST_MINUTES = 40;

    /** The reason of a part that stopped because its whole statue did. */
    private const STOPPED_WITH = 'the statue was stopped';

    public function __construct(private readonly FarmSettings $settings) {}

    // ── making the pieces ────────────────────────────────────────────────────────────────────────────────────────

    /** The paid statue's parts as orders of their own, the first slice started. Asked twice, nothing happens twice. */
    public function start(FarmOrder $parent): void
    {
        DB::transaction(function () use ($parent) {
            $fresh = FarmOrder::whereKey($parent->id)->lockForUpdate()->first();
            if (! $fresh?->isGiant() || $fresh->pieces()->exists()) {
                return;
            }
            $plates = array_values(array_filter((array) $fresh->part_plates, fn ($p) => is_array($p) && ! empty($p['part'])));
            foreach ($this->plan($fresh, $plates) as $i => $row) {
                $piece = FarmOrder::create([
                    'token' => Str::random(32), 'number' => $fresh->number.'-'.sprintf('%02d', $i + 1), 'kind' => FarmOrder::KIND_PIECE,
                    'parent_id' => $fresh->id, 'piece' => $i + 1, 'model_file_id' => $fresh->model_file_id,
                    'status' => FarmOrder::STATUS_UPLOADED, 'slice_run' => 0, 'quality' => $fresh->quality, 'strength' => $fresh->strength, 'supports' => $fresh->supports,
                    'copies' => 1, 'unit_scale' => $fresh->unit_scale, 'scale' => $fresh->scale, 'print_settings' => $fresh->print_settings, 'admin_overrides' => $fresh->admin_overrides,
                    'farm_color_id' => $row['color_id'], 'farm_material_id' => $row['material_id'], 'farm_printer_id' => $row['printer_id'], 'farm_printer_slot_id' => $row['slot_id'],
                    'part_plates' => [$row['plate']], 'est_minutes' => (int) round((float) ($row['plate']['minutes'] ?? 0)) ?: null, 'est_grams' => $row['plate']['grams'] ?? null,
                    'currency' => $fresh->currency, 'delivery' => Shipping::PICKUP,
                ]);
                $piece->events()->create(['from' => null, 'to' => $piece->status, 'actor' => 'system', 'note' => 'part '.$row['plate']['part'].' of '.$fresh->number]);
            }
            $fresh->forceFill(['plates' => max(1, count($plates)), 'plates_done' => 0])->save();
        });
        $parent->refresh();
        $this->sliceNext($parent);
    }

    /**
     * Which machine every part is sliced for. Parts from the biggest down: each goes to the class of machines (of those
     * whose plate takes it and that hold its colour) that would finish it first, the bigger plate on a tie. A part no
     * class takes is given the biggest machine; its slice then says that it does not fit.
     *
     * @param  list<array<string, mixed>>  $plates
     * @return list<array{plate: array, color_id: int|null, material_id: int|null, printer_id: int|null, slot_id: int|null}>
     */
    public function plan(FarmOrder $parent, array $plates): array
    {
        $classes = [];
        $load = [];      // class → minutes given to every one of its machines
        $chosen = [];
        $colorOf = fn (array $plate): int => (int) ($plate['color_id'] ?? 0) ?: (int) $parent->farm_color_id;
        $order = array_keys($plates);
        usort($order, fn ($a, $b) => self::size($parent, $plates[$b]) <=> self::size($parent, $plates[$a]));
        foreach ($order as $i) {
            $colorId = $colorOf($plates[$i]);
            $classes[$colorId] ??= $this->classes($colorId, (string) $parent->quality);
            $dims = self::dims($parent, $plates[$i]);
            $best = null;
            foreach ($classes[$colorId] as $key => $class) {
                if ($dims !== null && ! $class['printer']->fits($dims)) {
                    continue;
                }
                $minutes = max(1.0, (float) ($plates[$i]['minutes'] ?? 60)) * (float) ($class['printer']->time_factor ?: 1) / $class['machines'];
                $end = ($load[$key] ?? 0.0) + $minutes;
                if ($best === null || $end < $best['end'] - 0.01 || (abs($end - $best['end']) <= 0.01 && $class['printer']->bedVolume() > $best['class']['printer']->bedVolume())) {
                    $best = ['key' => $key, 'class' => $class, 'end' => $end];
                }
            }
            if ($best !== null) {
                $load[$best['key']] = $best['end'];
            }
            $chosen[$i] = $best['class'] ?? collect($classes[$colorId])->sortByDesc(fn ($c) => $c['printer']->bedVolume())->first();
        }
        $out = [];
        foreach ($plates as $i => $plate) {
            $colorId = $colorOf($plate);
            $slot = $chosen[$i]['slot'] ?? null;
            $out[] = ['plate' => $plate, 'color_id' => $colorId ?: null,
                'material_id' => (int) (FarmColor::whereKey($colorId)->value('farm_material_id') ?: $parent->farm_material_id) ?: null,
                'printer_id' => $slot?->farm_printer_id ?? $parent->farm_printer_id, 'slot_id' => $slot?->id ?? $parent->farm_printer_slot_id];
        }

        return $out;
    }

    /**
     * The machines that hold a colour, put into classes that print the same G-code. A tool changer is left out: its
     * files name the tool the spool sits in (docs/AM.md §12j).
     *
     * @return array<string, array{printer: FarmPrinter, slot: FarmPrinterSlot, machines: int, printers: list<FarmPrinter>}>
     */
    public function classes(int $colorId, string $quality = 'standard'): array
    {
        $color = FarmColor::with('material')->find($colorId);
        if (! $color) {
            return [];
        }
        $out = [];
        foreach ($this->slots($colorId)->filter(fn (FarmPrinterSlot $s) => $s->printer->takesQuality($quality))->unique('farm_printer_id') as $slot) {
            $key = self::classOf($slot->printer, $color, $quality);
            $out[$key] ??= ['printer' => $slot->printer, 'slot' => $slot, 'machines' => 0, 'printers' => []];
            $out[$key]['machines']++;
            $out[$key]['printers'][] = $slot->printer;
        }

        return $out;
    }

    /**
     * The positions a colour is loaded in, on machines that are switched on and may take a piece.
     *
     * @return Collection<int, FarmPrinterSlot>
     */
    public function slots(int $colorId): Collection
    {
        return FarmPrinterSlot::with(['printer', 'color.material'])->where('enabled', true)->where('farm_color_id', $colorId)
            ->whereHas('printer', fn ($q) => $q->where('enabled', true))->orderBy('id')->get()
            ->filter(fn (FarmPrinterSlot $s) => $s->mayOffer() && ! $s->printer->isToolChanger())->values();
    }

    /** What the G-code of one machine depends on: the same here = the same file prints on both. */
    public static function classOf(FarmPrinter $printer, FarmColor $color, string $quality): string
    {
        return sha1((string) json_encode([
            $printer->machine_profile, round((float) $printer->nozzle_mm, 3), [(int) $printer->bed_x, (int) $printer->bed_y, (int) $printer->bed_z],
            $printer->process_profiles[$quality] ?? null, (array) $printer->process_overrides, (array) $printer->machine_overrides,
            PrintProfile::for($printer, $color->material, $color)->sliceFingerprint(), $printer->layerFor(app(FarmSettings::class)->layerFor($quality)),
        ]));
    }

    /** The part's box as it lies on the plate, when anybody measured it. */
    public static function dims(FarmOrder $parent, array $plate): ?Dimensions
    {
        $d = $plate['dims'] ?? null;
        if (is_array($d)) {
            return new Dimensions((float) ($d['x'] ?? 0), (float) ($d['y'] ?? 0), (float) ($d['z'] ?? 0));
        }
        $piece = collect((array) ($parent->modelFile?->tool_params['pieces'] ?? []))->firstWhere('name', $plate['part'] ?? null);
        $box = $piece['bbox'] ?? null;
        if (! is_array($box) || count($box) < 6) {
            return null;
        }
        $k = (float) ($parent->unit_scale ?: 1) * (float) ($parent->scale ?: 1);

        return new Dimensions(($box[3] - $box[0]) * $k, ($box[4] - $box[1]) * $k, ($box[5] - $box[2]) * $k);
    }

    private static function size(FarmOrder $parent, array $plate): float
    {
        $d = self::dims($parent, $plate);

        return $d ? $d->x * $d->y * $d->z : (float) ($plate['grams'] ?? 0) * 1000;
    }

    // ── slicing, one after another ───────────────────────────────────────────────────────────────────────────────

    /** The next part to slice, unless one is being sliced right now. The slow queue: customers' slices go first. */
    public function sliceNext(FarmOrder $parent): ?FarmOrder
    {
        return DB::transaction(function () use ($parent) {
            $fresh = FarmOrder::whereKey($parent->id)->lockForUpdate()->first();
            if (! $fresh || in_array($fresh->status, [FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED], true)) {
                return null;
            }
            // a piece of a trophy series that waits for a colour the farm lacks is not sliced before it is there (TrophyFilament)
            $open = $fresh->pieces()->where('status', FarmOrder::STATUS_UPLOADED)->lockForUpdate()->get()->filter(fn (FarmOrder $p) => empty($p->series['wait']))->values();
            // `stage` says that a run has it; a run lost with its worker says nothing for a long time and is started again
            $running = $open->filter(fn (FarmOrder $p) => $p->stage !== null);
            if ($running->contains(fn (FarmOrder $p) => $p->updated_at?->gt(now()->subMinutes(self::SLICE_LOST_MINUTES)))) {
                return null;
            }
            $piece = $running->first() ?? $open->first();
            if (! $piece) {
                return null;
            }
            $piece->forceFill(['slice_run' => (int) $piece->slice_run + 1, 'stage' => 'checking', 'updated_at' => now()])->save();
            PrepareFarmOrder::dispatch($piece->id, (int) $piece->slice_run)->onQueue('default')->afterCommit();

            return $piece;
        });
    }

    /** Statues whose chain of slices broke (a worker killed): picked up again every minute by farm:watch. */
    public function watch(): int
    {
        $n = 0;
        $ids = FarmOrder::where('kind', FarmOrder::KIND_PIECE)->where('status', FarmOrder::STATUS_UPLOADED)->distinct()->pluck('parent_id');
        foreach (FarmOrder::whereIn('id', $ids)->get() as $parent) {
            $n += $this->sliceNext($parent) ? 1 : 0;
        }

        return $n;
    }

    /**
     * Sliced again, for another machine when one is named (the operator's word): a part whose slice failed, or one
     * whose class of machines is down.
     *
     * @throws \DomainException the part prints or is printed, or the machine does not hold its colour
     */
    public function again(FarmOrder $piece, ?FarmPrinter $printer = null, ?int $adminId = null): void
    {
        if (! $piece->isPiece() || ! in_array($piece->status, [FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_FAILED, FarmOrder::STATUS_STOPPED], true)
            || $piece->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->exists()) {
            throw new \DomainException("Piece {$piece->number} cannot be sliced again from {$piece->status}.");
        }
        $slot = $printer ? $this->slots((int) $piece->farm_color_id)->firstWhere('farm_printer_id', $printer->id) : null;
        if ($printer && ! $slot) {
            throw new \DomainException("Printer {$printer->key} does not hold the colour of {$piece->number}.");
        }
        $from = $piece->status;
        // the run in progress, if any, is overtaken by the new number
        $piece->forceFill(['status' => FarmOrder::STATUS_UPLOADED, 'stage' => null, 'error' => null, 'error_detail' => null, 'slice_run' => (int) $piece->slice_run + 1, 'queued_at' => null]
            + ($slot ? ['farm_printer_id' => $slot->farm_printer_id, 'farm_printer_slot_id' => $slot->id] : []))->save();
        $piece->events()->create(['from' => $from, 'to' => FarmOrder::STATUS_UPLOADED, 'actor' => 'admin', 'actor_id' => $adminId, 'note' => 'slice again'.($printer ? ' for '.$printer->key : '')]);
        $this->sliceNext($piece->parent);
    }

    /**
     * The parts that have not started shared out anew over the machines that hold the colour now (the operator loaded it
     * into more of them after the payment, or a class of machines is down): those that land in another class are sliced
     * again for it, the rest keeps its file.
     *
     * @return int how many parts are sliced again
     */
    public function replan(FarmOrder $parent, ?int $adminId = null): int
    {
        $open = $parent->pieces()->with(['printer', 'color.material'])->whereIn('status', [FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_FAILED])
            ->whereDoesntHave('printJobs', fn ($q) => $q->whereIn('status', FarmPrintJob::ACTIVE))->get()->values();
        $rows = $this->plan($parent, $open->map(fn (FarmOrder $p) => ['minutes' => $p->est_minutes, 'grams' => $p->est_grams, 'color_id' => $p->farm_color_id] + (array) ($p->part_plates[0] ?? []))->all());
        $n = 0;
        foreach ($open as $i => $piece) {
            $printer = FarmPrinter::find((int) $rows[$i]['printer_id']);
            if (! $printer || ! $piece->printer || ! $piece->color
                || ($piece->status !== FarmOrder::STATUS_FAILED && self::classOf($printer, $piece->color, (string) $piece->quality) === self::classOf($piece->printer, $piece->color, (string) $piece->quality))) {
                continue;
            }
            try {
                $this->again($piece, $printer, $adminId);
                $n++;
            } catch (\DomainException $e) {
                Log::info('Part of a statue kept its machine', ['order' => $piece->id, 'reason' => $e->getMessage()]);
            }
        }

        return $n;
    }

    // ── what the pieces do to the statue ─────────────────────────────────────────────────────────────────────────

    /** A piece moved (OrderFlow::move): the next slice, the statue's count, its start and its end. */
    public function pieceMoved(FarmOrder $piece, OrderFlow $flow): void
    {
        $parent = $piece->parent()->first();
        if (! $parent) {
            return;
        }
        if (in_array($piece->status, [FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_FAILED, FarmOrder::STATUS_CANCELLED], true)) {
            $this->sliceNext($parent);
        }
        if ($piece->status === FarmOrder::STATUS_QUEUED) {
            $this->sliced($parent, $flow);
        }
        $this->count($parent, $flow);
    }

    /** Every part sliced: the statue's real minutes and grams, and its price against the one paid (PriceHold). Once. */
    private function sliced(FarmOrder $parent, OrderFlow $flow): void
    {
        $parent->refresh();
        $pieces = $parent->pieces()->get();
        if (isset($parent->slice_params['pieces_sliced_at']) || $pieces->isEmpty() || $pieces->contains(fn (FarmOrder $p) => ! $p->slice_result)) {
            return;
        }
        if ($parent->isSeries()) {
            // a series of trophies: its real minutes and grams; its price is fixed per piece (TrophySeriesPrice), nothing to hold
            $parent->forceFill(['est_minutes' => (int) $pieces->sum('est_minutes'), 'est_grams' => round((float) $pieces->sum('est_grams'), 1), 'est_meters' => round((float) $pieces->sum('est_meters'), 2),
                'slice_params' => ['pieces_sliced_at' => now()->toIso8601String()] + (array) $parent->slice_params])->save();

            return;
        }
        $plates = (array) $parent->part_plates;
        foreach ($pieces as $p) {
            $i = (int) $p->piece - 1;
            $plates[$i] = ['minutes' => (int) $p->est_minutes, 'grams' => (float) $p->est_grams] + (array) ($plates[$i] ?? []);
        }
        $parent->forceFill(['part_plates' => $plates, 'est_minutes' => (int) $pieces->sum('est_minutes'), 'est_grams' => round((float) $pieces->sum('est_grams'), 1),
            'est_meters' => round((float) $pieces->sum('est_meters'), 2), 'supports_used' => $pieces->contains(fn (FarmOrder $p) => (bool) $p->supports_used),
            'slice_params' => ['by_parts' => true, 'pieces_sliced_at' => now()->toIso8601String()] + (array) $parent->slice_params])->save();
        if (isset($parent->price['quote']) && $parent->printer) {
            try {
                $held = app(PriceHold::class)->judge($parent, $parent->printer);
                $parent->save();
                if ($held && $parent->approved_at === null) {
                    $flow->priceHeld($parent);
                }
            } catch (\Throwable $e) {
                Log::warning('Price of a sliced statue not judged', ['order' => $parent->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** plates_done, the actuals, "printing" with the first part and "done" with the last one. */
    private function count(FarmOrder $parent, OrderFlow $flow): void
    {
        $now = DB::transaction(function () use ($parent) {
            $fresh = FarmOrder::whereKey($parent->id)->lockForUpdate()->first();
            $pieces = $fresh->pieces()->lockForUpdate()->get();
            $done = $pieces->filter(fn (FarmOrder $p) => in_array($p->status, self::PRINTED, true));
            $fresh->forceFill(['plates_done' => $done->count()] + ($done->isEmpty() ? [] : [
                'actual_minutes' => (int) $done->sum(fn (FarmOrder $p) => $p->actual_minutes ?? $p->est_minutes ?? 0),
                'actual_grams' => round((float) $done->sum(fn (FarmOrder $p) => $p->actual_grams ?? $p->est_grams ?? 0), 1), 'actual_source' => 'agent',
            ]))->save();

            return ['started' => $done->isNotEmpty() || $pieces->contains(fn (FarmOrder $p) => $p->status === FarmOrder::STATUS_PRINTING),
                'done' => $pieces->isNotEmpty() && $done->count() === $pieces->count()];
        });
        $parent->refresh();
        if ($now['started'] && $parent->status === FarmOrder::STATUS_QUEUED) {
            $flow->move($parent, FarmOrder::STATUS_PRINTING, 'system', null, 'first part on a printer');
        }
        if ($now['done'] && $parent->status === FarmOrder::STATUS_PRINTING) {
            $flow->move($parent, FarmOrder::STATUS_DONE, 'system', null, $parent->plates.' parts printed');
        }
    }

    /** The statue (or a series of trophies) was cancelled, failed or stopped, or left the farm: its parts follow (OrderFlow::move). */
    public function parentMoved(FarmOrder $parent, OrderFlow $flow, string $actor, ?int $actorId): void
    {
        $to = $parent->status;
        $target = match ($to) {
            FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED => FarmOrder::STATUS_CANCELLED,
            FarmOrder::STATUS_HANDED_OVER => FarmOrder::STATUS_HANDED_OVER,
            default => null,
        };
        // printed again on the operator's word: the parts that stopped with the statue go on with it
        if ($to === FarmOrder::STATUS_QUEUED && (int) $parent->reprints > 0) {
            foreach ($parent->pieces()->where('status', FarmOrder::STATUS_STOPPED)->where('error_detail', self::STOPPED_WITH)->get() as $piece) {
                if ($piece->canMoveTo(FarmOrder::STATUS_QUEUED)) {
                    $flow->reprint($piece, (int) $actorId);
                }
            }
        }
        if ($target === null && $to !== FarmOrder::STATUS_STOPPED) {
            return;
        }
        foreach ($parent->pieces()->get() as $piece) {
            if ($to === FarmOrder::STATUS_STOPPED) {
                // the parts that run (or are about to) stop and wait; the rest waits for the statue
                if ($piece->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->exists()) {
                    $flow->stop($piece, 'operator', $actor, $actorId, self::STOPPED_WITH);
                }
            } elseif ($piece->canMoveTo($target)) {
                $flow->move($piece, $target, $actor, $actorId, 'with the statue');
            }
        }
    }

    /** How much of the statue is printed, 0–1, by weight: what a cancelled statue has cost so far. */
    public function printedShare(FarmOrder $parent): float
    {
        $all = $printed = 0.0;
        foreach ($parent->pieces()->with('printJobs')->get() as $p) {
            $g = max(0.1, (float) ($p->est_grams ?: 1));
            $all += $g;
            $printed += $g * match (true) {
                in_array($p->status, self::PRINTED, true) => 1.0,
                $p->status === FarmOrder::STATUS_PRINTING => min(1.0, (float) $p->printJobs->whereIn('status', FarmPrintJob::ACTIVE)->max('progress') / 100),
                default => 0.0,
            };
        }

        return $all > 0 ? $printed / $all : 0.0;
    }

    // ── the dispatcher's part ────────────────────────────────────────────────────────────────────────────────────

    /**
     * The piece a free machine takes: sliced for its class, its colour loaded here with enough filament, its statue
     * approved and not held by the farm's state, on no other machine; the oldest statue first and of its parts the
     * longest, so the machines finish together. The piece is moved onto this machine (printer and spool). Called inside
     * the dispatcher's transaction; the piece's row stays locked until it is committed.
     */
    public function take(FarmPrinter $printer): ?FarmOrder
    {
        if ($printer->isToolChanger()) {
            return null;
        }
        $max = (int) config('farm.giant.max_printers', 0);
        if ($max > 0 && FarmPrintJob::whereIn('status', FarmPrintJob::ACTIVE)->whereHas('order', fn ($q) => $q->where('kind', FarmOrder::KIND_PIECE))->count() >= $max) {
            return null;
        }
        $slots = $printer->slots()->with(['color.material', 'printer'])->where('enabled', true)->whereNotNull('farm_color_id')->get()->filter(fn (FarmPrinterSlot $s) => $s->mayOffer());
        if ($slots->isEmpty()) {
            return null;
        }
        // a piece of a series of trophies is sliced for the spools of its own machine and waits in its queue (Dispatcher::queue)
        $candidates = FarmOrder::with(['parent.user', 'printer', 'color.material'])->where('kind', FarmOrder::KIND_PIECE)->whereNull('series')->where('status', FarmOrder::STATUS_QUEUED)
            ->whereIn('farm_color_id', $slots->pluck('farm_color_id')->unique()->all())->whereNotNull('gcode_path')
            ->whereHas('parent', fn ($q) => $q->whereIn('status', self::RUNNING))
            ->orderBy('parent_id')->orderByDesc('est_minutes')->orderBy('id')->get();
        $here = [];
        foreach ($candidates as $piece) {
            if (FarmState::holds($piece)) {
                continue;
            }
            if ((int) $piece->farm_printer_id !== (int) $printer->id) {
                $here[$piece->farm_color_id] ??= self::classOf($printer, $piece->color, (string) $piece->quality);
                if (! $piece->printer || $piece->printer->isToolChanger() || self::classOf($piece->printer, $piece->color, (string) $piece->quality) !== $here[$piece->farm_color_id]) {
                    continue;
                }
            }
            // the spool that is nearly used up first, as long as it is enough
            $slot = $slots->filter(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id === (int) $piece->farm_color_id && (float) $s->remaining_g >= self::needed($piece))
                ->sortBy('remaining_g')->first();
            if (! $slot) {
                continue;
            }
            // two machines ask at once: the row is locked and looked at again, the jobs read as they are now
            $fresh = FarmOrder::whereKey($piece->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->status !== FarmOrder::STATUS_QUEUED || $fresh->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->lockForUpdate()->exists()
                || ! $fresh->absoluteGcodePath()) {
                continue;
            }
            $fresh->forceFill(['farm_printer_id' => $printer->id, 'farm_printer_slot_id' => $slot->id])->save();
            $fresh->unsetRelations();
            if ($printer->canFeed($fresh)) {
                return $fresh;
            }
        }

        return null;
    }

    /** Grams a spool must hold before the piece starts from it: a purge line and a little reserve; a piece of more than a spool starts on a full one. */
    public static function needed(FarmOrder $piece): float
    {
        return min(900.0, (float) ($piece->est_grams ?? 0) * 1.05 + 5);
    }

    // ── when it will be ready ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Minutes until the last part is printed: the parts that are left laid on the machines of their classes, the longest
     * first to the machine that is free first, with a plate change after each. A machine that prints something else is
     * free after it and after the orders that wait for it.
     *
     * @return array{start_in: int, finish_in: int, ahead: int, blocked: string|null}|null
     */
    public function estimate(FarmOrder $parent, Dispatcher $dispatcher): ?array
    {
        if (! in_array($parent->status, [FarmOrder::STATUS_PAID, ...self::RUNNING], true)) {
            return null;
        }
        $swap = (int) $this->settings->get('changeover_minutes');
        $left = $parent->pieces()->with(['printer', 'color.material', 'printJobs'])->get()
            ->reject(fn (FarmOrder $p) => in_array($p->status, [...self::PRINTED, FarmOrder::STATUS_CANCELLED], true));
        $machines = $free = [];
        $online = false;
        $running = 0;
        $finish = 0.0;
        $start = null;
        $todo = [];
        foreach ($left as $p) {
            $job = $p->printJobs->first(fn (FarmPrintJob $j) => $j->isActive());
            $minutes = (float) ($p->est_minutes ?: 60) * (float) ($p->printer?->time_factor ?: 1);
            if ($job) {
                $running++;
                $end = $minutes * (1 - min(100, (float) $job->progress) / 100);
                $finish = max($finish, $end);
                $free[$job->farm_printer_id] = $end + $swap;
            } elseif ($p->printer && $p->color) {
                $todo[] = ['piece' => $p, 'minutes' => $minutes];
            }
        }
        usort($todo, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);
        foreach ($todo as ['piece' => $p, 'minutes' => $minutes]) {
            $class = self::classOf($p->printer, $p->color, (string) $p->quality);
            $key = $class.'|'.$p->farm_color_id;
            if (! isset($machines[$key])) {
                $all = collect($this->classes((int) $p->farm_color_id, (string) $p->quality)[$class]['printers'] ?? [$p->printer]);
                $up = $all->filter(fn (FarmPrinter $m) => $m->isOnline());
                $online = $online || $up->isNotEmpty();
                $machines[$key] = ($up->isNotEmpty() ? $up : $all)->values();
                foreach ($machines[$key] as $m) {
                    $free[$m->id] ??= $this->busyFor($m, $dispatcher, $swap);
                }
            }
            $m = $machines[$key]->sortBy(fn (FarmPrinter $x) => $free[$x->id])->first();
            $start = $start === null ? $free[$m->id] : min($start, $free[$m->id]);
            $finish = max($finish, $free[$m->id] + $minutes);
            $free[$m->id] += $minutes + $swap;
        }
        $blocked = match (true) {
            FarmState::holds($parent) => 'pause',
            $parent->status === FarmOrder::STATUS_PAID => $parent->isIndividual() && $parent->approved_at === null ? 'individual' : 'approval',
            $running === 0 && $machines !== [] && ! $online => 'offline',
            default => null,
        };

        return ['start_in' => $running ? 0 : (int) ceil($start ?? 0), 'finish_in' => (int) ceil($finish), 'ahead' => 0, 'blocked' => $blocked];
    }

    /** Minutes a machine is busy with other orders: the one on it and those that wait for it (they go before the parts). */
    private function busyFor(FarmPrinter $m, Dispatcher $dispatcher, int $swap): float
    {
        $wait = 0.0;
        if (($job = $m->activeJob()) && $job->order) {
            $wait += (float) $job->order->est_minutes / max(1, (int) $job->order->plates) * (float) $m->time_factor * (1 - min(100, (float) $job->progress) / 100) + $swap;
        }
        foreach ($dispatcher->queue($m) as $o) {
            $wait += (float) $o->est_minutes * (float) $m->time_factor + $swap;
        }

        return $wait;
    }

    // ── what the pages show ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * The statue's parts for a page: number, name, how far each is.
     *
     * @return list<array{n: int, part: string, label: string, state: string, progress: int, minutes: int, grams: float}>
     */
    public function parts(FarmOrder $parent): array
    {
        return $parent->pieces()->with('printJobs')->get()->map(function (FarmOrder $p) use ($parent): array {
            $job = $p->printJobs->first(fn (FarmPrintJob $j) => $j->isActive());
            $part = (string) ($p->part_plates[0]['part'] ?? '');

            return ['n' => (int) $p->piece, 'part' => $part, 'label' => OrderService::partLabel($parent->modelFile, $part),
                'state' => in_array($p->status, self::PRINTED, true) ? 'done' : ($job || $p->status === FarmOrder::STATUS_PRINTING ? 'printing' : 'waiting'),
                'progress' => $job ? (int) round((float) $job->progress) : 0, 'minutes' => (int) $p->est_minutes, 'grams' => (float) $p->est_grams];
        })->all();
    }

    /**
     * Filament the statue still needs against what the farm has, by colour (the approval reads it): the grams of the
     * parts not started, the grams left on the spools in the machines, the full spools on the shelf (FarmColor::stock_spools).
     *
     * @return list<array{color: FarmColor, need_g: float, loaded_g: float, stock_g: float, missing_g: float}>
     */
    public function filament(FarmOrder $parent): array
    {
        $rows = $parent->pieces()->get();
        $lines = $rows->isNotEmpty()
            ? $rows->reject(fn (FarmOrder $p) => in_array($p->status, [...self::PRINTED, FarmOrder::STATUS_PRINTING, FarmOrder::STATUS_CANCELLED], true))
                ->map(fn (FarmOrder $p) => [(int) $p->farm_color_id, (float) $p->est_grams])
            : collect((array) $parent->part_plates)->map(fn ($p) => [(int) ($p['color_id'] ?? 0) ?: (int) $parent->farm_color_id, (float) ($p['grams'] ?? 0)]);
        $out = [];
        foreach ($lines->groupBy(0) as $colorId => $group) {
            $color = FarmColor::with('material')->find($colorId);
            if (! $color) {
                continue;
            }
            $need = (float) $group->sum(1) * 1.05;
            $loaded = (float) $this->slots((int) $colorId)->sum('remaining_g');
            $stock = (int) $color->stock_spools * 1000.0;
            $out[] = ['color' => $color, 'need_g' => $need, 'loaded_g' => $loaded, 'stock_g' => $stock, 'missing_g' => max(0.0, $need - $loaded - $stock)];
        }

        return $out;
    }
}
