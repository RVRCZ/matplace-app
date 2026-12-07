<?php

namespace App\Domain\Farm;

use App\Models\FarmCommand;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrintJob;
use Illuminate\Support\Facades\DB;

/**
 * Queue → printer. A print starts by itself only when an operator has declared the plate empty, the agent says the
 * printer is idle and nothing else is running on it. Starting consumes the "plate is clear" flag: the next print
 * needs a person to take this one off and say so again.
 */
final class Dispatcher
{
    /** Try to start the next queued order of this printer. Returns the job when one was started. */
    public function kick(FarmPrinter $printer): ?FarmPrintJob
    {
        return DB::transaction(function () use ($printer) {
            $printer = FarmPrinter::whereKey($printer->id)->lockForUpdate()->first();
            if (! $printer || ! $printer->readyForAutoStart()) {
                return null;
            }
            // a pause of the farm (FarmState) holds every customer's order in the queue; the farm's own prints and an
            // admin's orders go on, in their turn among themselves
            // a machine whose changer is off prints only what comes from its direct spool alone; an order sliced for another
            // position or for several spools waits for the changer (FarmPrinter::canFeed, docs/AL.md §24)
            // a piece of a trophy series waits while a spool of its colours lacks filament: never printed in another colour (TrophyFilament)
            $order = $this->queue($printer)->first(fn (FarmOrder $o) => ! FarmState::holds($o) && $printer->canFeed($o) && ! app(TrophyFilament::class)->waits($o));
            // nothing of its own to print: a part of a giant statue any machine of its class may take (GiantPrints)
            $order ??= app(GiantPrints::class)->take($printer);
            if (! $order || ! $order->gcode_path) {
                return null;
            }

            return $this->start($printer, $order);
        });
    }

    /**
     * Queued orders of a printer in the order they will print. The parts of a giant statue wait for any machine (GiantPrints), not here.
     * A series of trophies prints nothing itself; each of its pieces is sliced for its own machine and waits in that machine's queue
     * like any order, once the series is queued (paid and, when the farm asks for it, approved: TrophySeriesPrints).
     */
    public function queue(FarmPrinter $printer)
    {
        return FarmOrder::where('farm_printer_id', $printer->id)->where('status', FarmOrder::STATUS_QUEUED)->where('giant', false)
            ->where(fn ($q) => $q->where(fn ($own) => $own->where('kind', '!=', FarmOrder::KIND_PIECE)->whereNull('series'))
                ->orWhere(fn ($piece) => $piece->where('kind', FarmOrder::KIND_PIECE)->whereNotNull('series')->whereHas('parent', fn ($p) => $p->whereIn('status', GiantPrints::RUNNING))))
            ->orderBy('queued_at')->orderBy('id')->get();
    }

    private function start(FarmPrinter $printer, FarmOrder $order): FarmPrintJob
    {
        // a multi-plate order: the next plate in line; the last one may have its own (smaller) G-code, and an order
        // printed by parts has a spool of its own for every plate
        $plate = $order->nextPlate();
        $slot = (int) ($order->plateSpool($plate)?->slot ?? 0);
        $gcode = $order->absoluteGcodePath($plate);
        $job = FarmPrintJob::create([
            'farm_order_id' => $order->id, 'farm_printer_id' => $printer->id, 'slot' => $slot, 'plate' => $plate,
            'status' => FarmPrintJob::STATUS_PENDING, 'remote_filename' => 'matplace-'.$order->number.($order->plates > 1 ? '-p'.$plate : '').'.gcode',
        ]);
        FarmCommand::create([
            'farm_printer_id' => $printer->id, 'farm_print_job_id' => $job->id, 'type' => FarmCommand::TYPE_START,
            // a plate of several filaments names the slot of every one (T0 = first); the file's header says the same
            'payload' => ['job_id' => $job->id, 'filename' => $job->remote_filename, 'slot' => $slot, 'plate' => $plate, 'sha256_slot0' => $gcode && is_file($gcode) ? hash_file('sha256', $gcode) : $order->gcode_sha256]
                + ($order->onePlate() ? ['filaments' => $order->filamentSlots()] : [])
                // no changer on the machine: the spool is fed straight into the head, the agent (0.2.14) checks no position of the
                // changer before the start; an older agent ignores the key
                + ($printer->withoutChanger() ? ['direct' => true] : []),
        ]);
        $printer->update(['bed_clear' => false]);

        return $job;
    }

    /**
     * When will this order start and finish? Minutes from now, on its printer, with the corrected times.
     *
     * @return array{start_in: int, finish_in: int, ahead: int, blocked: string|null}|null blocked: offline | approval | plate | pause (the farm is paused, FarmState: the times are not to be shown)
     */
    public function estimate(FarmOrder $order, FarmSettings $settings): ?array
    {
        if ($order->isGiant()) {
            return app(GiantPrints::class)->estimate($order, $this);   // its parts print on many machines at once
        }
        if ($order->isSeries()) {
            return $this->seriesEstimate($order, $settings);   // its pieces print on their own machines
        }
        $printer = $order->printer;
        if (! $printer || ! in_array($order->status, [FarmOrder::STATUS_PAID, FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_PRINTING], true)) {
            return null;
        }
        $swap = (int) $settings->get('changeover_minutes');
        // several plates print one after another with a plate change between them
        $plates = max(1, (int) $order->plates);
        $perPlate = (int) ceil((int) $order->est_minutes / $plates * $printer->time_factor);
        $own = $perPlate * $plates + ($plates - 1) * $swap;
        $job = $printer->activeJob();

        if ($order->status === FarmOrder::STATUS_PRINTING) {
            $platesLeft = max(0, $plates - (int) $order->plates_done - 1);
            $thisPlate = $job && $job->farm_order_id === $order->id ? (int) ceil($perPlate * (1 - min(100, $job->progress) / 100)) : $perPlate;

            return ['start_in' => 0, 'finish_in' => $thisPlate + $platesLeft * ($perPlate + $swap), 'ahead' => 0, 'blocked' => null];
        }

        // the job on the machine is this very order (sent, the printer is heating up): nobody is ahead of it
        if ($job && $job->farm_order_id === $order->id) {
            return ['start_in' => 0, 'finish_in' => $own, 'ahead' => 0, 'blocked' => $printer->isOnline() ? null : 'offline'];
        }

        $wait = 0;
        if ($job) {
            $running = (int) ceil((int) $job->order->est_minutes * $printer->time_factor);
            $wait += (int) ceil($running * (1 - min(100, $job->progress) / 100)) + $swap;
        }
        $ahead = 0;
        foreach ($this->queue($printer) as $other) {
            if ($other->id === $order->id) {
                break;
            }
            $wait += (int) ceil((int) $other->est_minutes * $printer->time_factor) + $swap;
            $ahead++;
        }
        $blocked = match (true) {
            FarmState::holds($order) => 'pause',                             // the farm is paused: nothing of a customer starts
            ! $printer->isOnline() => 'offline',
            $order->status === FarmOrder::STATUS_PAID => $order->isIndividual() && $order->approved_at === null ? 'individual' : 'approval',
            ! $job && $ahead === 0 && ! $printer->bed_clear => 'plate',      // next in line, waits for the operator
            default => null,
        };

        return ['start_in' => $wait, 'finish_in' => $wait + $own, 'ahead' => $ahead + ($job ? 1 : 0), 'blocked' => $blocked];
    }

    /**
     * A series of trophies: the first of its pieces to start and the last to finish, each in the queue of its own machine. While the
     * series waits for the operator its pieces do too.
     *
     * @return array{start_in: int, finish_in: int, ahead: int, blocked: string|null}|null
     */
    private function seriesEstimate(FarmOrder $order, FarmSettings $settings): ?array
    {
        if (! in_array($order->status, [FarmOrder::STATUS_PAID, ...GiantPrints::RUNNING], true)) {
            return null;
        }
        $times = $order->pieces()->with(['printer', 'parent'])->get()
            ->reject(fn (FarmOrder $p) => in_array($p->status, [...GiantPrints::PRINTED, FarmOrder::STATUS_CANCELLED], true))
            ->map(fn (FarmOrder $p) => $this->estimate($p, $settings))->filter()->values();
        if ($times->isEmpty()) {
            return null;
        }
        $blocked = match (true) {
            FarmState::holds($order) => 'pause',
            $order->status === FarmOrder::STATUS_PAID => $order->isIndividual() && $order->approved_at === null ? 'individual' : 'approval',
            default => $times->pluck('blocked')->filter()->first(),
        };

        return ['start_in' => (int) $times->min('start_in'), 'finish_in' => (int) $times->max('finish_in'), 'ahead' => (int) $times->min('ahead'), 'blocked' => $blocked];
    }
}
