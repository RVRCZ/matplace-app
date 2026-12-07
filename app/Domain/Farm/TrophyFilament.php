<?php

namespace App\Domain\Farm;

use App\Domain\Files\PaintedColors;
use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophySeries;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * A piece of a trophy series (or of a tournament) waits for the operator when the farm lacks the filament of one of its colours
 * (docs/AX.md §21; Roman, 7 Dec 2026: "Upozornit, obsluha musí doplnit filament"). It is never printed in another colour instead:
 * every part of the piece (figure, base, lettering) prints from a spool of its own colour (within TrophyColors::MAX_DISTANCE of the
 * colour the piece was made in), on one machine that changes spools by itself.
 *
 * What it waits for is kept on the piece (`series.wait` = {missing: [{color, hex, need_g, have_g, missing_g, loaded, place}], since}):
 * - before the slice, a colour no machine with a changer holds (`loaded` false): the piece is not sliced (GiantPrints::sliceNext skips it);
 * - after the slice, a spool with less on it than the piece needs (the slicer's grams of that filament, less what the queue ahead of it
 *   takes from the same spool): the piece stays queued but no machine starts it (Dispatcher::kick asks waits()).
 * The admin's order page and the overview say "Doplňte filament: stříbrná PLA, chybí ~180 g". Once the spools are saved in the admin
 * (saveSlots), on "Filament doplněn", every minute (farm:watch) and whenever a machine looks for work (Dispatcher::kick), recheck() looks
 * again: a piece with all its colours goes on by itself (planned and sliced, or started).
 */
final class TrophyFilament
{
    /** Reserve on top of the slicer's grams: the purge of a colour change and a little more (GiantPrints::needed). */
    public const RESERVE_G = 5.0;

    /**
     * The machine and the spools of a piece, strictly in its colours: on every enabled machine that changes spools by itself, the spool
     * of each part's own colour (the nearest within MAX_DISTANCE; a fuller one first when two are as near); the machine that holds the
     * most of them wins (then the one online, then the fuller spools). `missing` lists the colours that machine does not hold.
     *
     * @return array{printer: ?FarmPrinter, slot: ?FarmPrinterSlot, plates: list<array{part: string, slot_id: ?int, color_id: ?int, hex: string}>, missing: list<array<string, mixed>>}
     */
    public function plan(ModelFile $print, string $quality = 'standard'): array
    {
        $parts = OrderService::designParts($print);
        $hexes = [];
        foreach ($parts as $part) {
            $hexes[$part] = strtolower((string) PaintedColors::partHex($print, $part));
        }
        $best = null;
        foreach ($this->machines($quality) as $printerId => $spools) {
            $pick = [];
            $found = 0;
            $grams = 0.0;
            foreach ($hexes as $part => $hex) {
                $slot = $this->spoolOf($spools, $hex);
                $pick[$part] = $slot;
                $found += $slot ? 1 : 0;
                $grams += $slot ? (float) $slot->remaining_g : 0.0;
            }
            $printer = $spools->first()->printer;
            $score = [$found, $printer->isOnline() ? 1 : 0, $grams];
            if ($best === null || $score > $best['score']) {
                $best = ['score' => $score, 'pick' => $pick, 'printer' => $printer];
            }
        }
        $plates = [];
        $missing = [];
        foreach ($hexes as $part => $hex) {
            $slot = $best['pick'][$part] ?? null;
            $plates[] = ['part' => $part, 'slot_id' => $slot?->id, 'color_id' => $slot?->farm_color_id, 'hex' => $hex];
            if (! $slot && ! collect($missing)->contains(fn ($m) => Palette::distance($m['hex'], $hex) < 1.0)) {
                $missing[] = ['color' => self::colorName($hex), 'hex' => $hex, 'need_g' => null, 'have_g' => 0.0, 'missing_g' => null, 'loaded' => false, 'place' => null];
            }
        }
        $first = $best ? ($best['pick'][$parts[0] ?? ''] ?? collect($best['pick'])->filter()->first()) : null;

        return ['printer' => $best['printer'] ?? null, 'slot' => $first, 'plates' => $plates, 'missing' => $missing];
    }

    /**
     * What a piece lacks now: a part without a spool of its colour, and, once sliced, a spool with less on it than the piece needs (its
     * slicer grams and a reserve, after what the orders ahead of it on that spool take). Empty = it can print.
     *
     * @return list<array<string, mixed>>
     */
    public function missing(FarmOrder $piece): array
    {
        $plates = $piece->partPlates();
        if (! $piece->isSeriesPiece() || $plates === []) {
            return [];
        }
        $out = [];
        $need = [];
        $seen = [];
        $hexOf = [];
        foreach ($plates as $p) {
            $slotId = (int) ($p['slot_id'] ?? 0);
            // the colour the piece was made in (the plan keeps it; a sliced plate is read from the painted file again)
            $hex = strtolower((string) (($p['hex'] ?? null) ?: PaintedColors::partHex($piece->modelFile, (string) $p['part'])));
            $hexOf[$slotId] ??= $hex;
            if (! $slotId) {
                if (! collect($out)->contains(fn ($m) => Palette::distance($m['hex'], $hex) < 1.0)) {
                    $out[] = ['color' => self::colorName($hex), 'hex' => $hex, 'need_g' => null, 'have_g' => 0.0, 'missing_g' => null, 'loaded' => false, 'place' => null];
                }

                continue;
            }
            // the slicer names the grams per filament; parts that share a spool share its figure (counted once)
            $key = $slotId.'|'.(int) ($p['extruder'] ?? 0);
            if (isset($p['grams']) && ! isset($seen[$key])) {
                $seen[$key] = true;
                $need[$slotId] = ($need[$slotId] ?? 0.0) + (float) $p['grams'];
            }
            $need[$slotId] ??= 0.0;
        }
        $slots = FarmPrinterSlot::with(['color.material', 'printer'])->whereIn('id', array_keys($need))->get()->keyBy('id');
        foreach ($need as $slotId => $grams) {
            $slot = $slots[$slotId] ?? null;
            $hex = (string) ($hexOf[$slotId] ?? '');
            // the spool left its machine, was switched off, or holds another colour now: as if it were not loaded at all
            if (! $slot || ! $slot->enabled || ! $slot->color || ($hex !== '' && Palette::distance((string) $slot->color->hex, $hex) > TrophyColors::MAX_DISTANCE)) {
                $out[] = ['color' => self::colorName($hex ?: (string) $slot?->color?->hex), 'hex' => $hex, 'need_g' => null, 'have_g' => 0.0, 'missing_g' => null, 'loaded' => false, 'place' => $slot?->placeLabel()];

                continue;
            }
            if ($grams <= 0) {
                continue;   // not sliced yet: the grams are checked once the slicer has named them
            }
            $wanted = $grams + self::RESERVE_G;
            $have = $this->left($slot, $piece);
            if ($have + 0.01 < $wanted) {
                $out[] = ['color' => self::colorName((string) $slot->color->hex, $slot->color), 'hex' => strtolower((string) $slot->color->hex), 'need_g' => round($wanted), 'have_g' => round(max(0.0, $have)),
                    'missing_g' => (int) ceil($wanted - max(0.0, $have)), 'loaded' => true, 'place' => $slot->placeLabel()];
            }
        }

        return $out;
    }

    /**
     * Whether the piece must wait for filament now; keeps `series.wait` in step (set with the reason, taken off when all is there) and
     * tells the operator once when a piece starts to wait. Every order that is no piece of a series never waits here.
     */
    public function waits(FarmOrder $piece): bool
    {
        if (! $piece->isSeriesPiece()) {
            return false;
        }
        $missing = $this->missing($piece);
        $this->mark($piece, $missing);

        return $missing !== [];
    }

    /** The piece waits (or does not any more): its `series.wait`, an event, the operator's mail when it starts to wait. */
    public function mark(FarmOrder $piece, array $missing): void
    {
        $series = (array) $piece->series;
        $was = $series['wait'] ?? null;
        if ($missing === []) {
            if ($was !== null) {
                unset($series['wait']);
                $piece->forceFill(['series' => $series])->save();
                $piece->events()->create(['from' => $piece->status, 'to' => $piece->status, 'actor' => 'system', 'note' => 'filament refilled: the piece goes on']);
            }

            return;
        }
        if ($was !== null && ($was['missing'] ?? null) == $missing) {
            return;
        }
        $series['wait'] = ['missing' => $missing, 'since' => $was['since'] ?? now()->toIso8601String()];
        $piece->forceFill(['series' => $series])->save();
        $text = self::text($missing);
        $piece->events()->create(['from' => $piece->status, 'to' => $piece->status, 'actor' => 'system', 'note' => mb_substr('waits for filament: '.$text, 0, 500)]);
        if ($was === null) {
            try {
                $parent = $piece->parent;
                app(OrderFlow::class)->alertAdmin('Série trofejí '.($parent?->number ?? $piece->number).': '.$text, $parent ?? $piece,
                    ['Kus '.$piece->number.': '.TrophySeriesPrints::line((array) $piece->series), $text, 'Po doplnění cívky uložte náplně v adminu nebo stiskněte „Filament doplněn“ u zakázky; kus pak pokračuje sám.'], 'problem', null, null, true);
            } catch (\Throwable $e) {
                Log::warning('Filament mail of a trophy piece not sent', ['order' => $piece->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Every piece of a series that waits for filament looked at again (after the spools were saved, on "Filament doplněn", every minute):
     * one waiting for its slice is planned anew and, with all its colours there, sliced; one waiting in the queue starts when its machine
     * is free. Of one series alone when `$parent` is given.
     *
     * @return int how many pieces go on
     */
    public function recheck(?FarmOrder $parent = null): int
    {
        $n = 0;
        $pieces = FarmOrder::with(['parent', 'modelFile', 'printer'])->where('kind', FarmOrder::KIND_PIECE)->whereNotNull('series')
            ->whereIn('status', [FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_QUEUED])
            ->when($parent, fn ($q) => $q->where('parent_id', $parent->id))->orderBy('id')->get()
            ->filter(fn (FarmOrder $p) => ! empty($p->series['wait']));
        $parents = [];
        foreach ($pieces as $piece) {
            if ($piece->status === FarmOrder::STATUS_UPLOADED) {
                $this->replan($piece);
            }
            if (! $this->waits($piece->refresh())) {
                $n++;
                $parents[$piece->parent_id] = $piece->parent;
                if ($piece->status === FarmOrder::STATUS_QUEUED && $piece->printer) {
                    app(Dispatcher::class)->kick($piece->printer);
                }
            }
        }
        foreach (array_filter($parents) as $p) {
            app(GiantPrints::class)->sliceNext($p);
        }

        return $n;
    }

    /** A piece not sliced yet takes the machine and the spools of its colours as the farm has them now (plan()). */
    public function replan(FarmOrder $piece): void
    {
        $print = $piece->modelFile ? TrophySeries::printFile($piece->modelFile) : null;
        if (! $print) {
            return;
        }
        $plan = $this->plan($print, (string) $piece->quality);
        if (! $plan['slot']) {
            return;
        }
        $piece->forceFill([
            'farm_printer_id' => $plan['slot']->farm_printer_id, 'farm_printer_slot_id' => $plan['slot']->id, 'farm_color_id' => $plan['slot']->farm_color_id,
            'farm_material_id' => $plan['slot']->color?->farm_material_id ?? $piece->farm_material_id, 'by_parts' => true, 'part_plates' => $plan['plates'],
        ])->save();
    }

    /**
     * The pieces that wait for filament now, for the admin's overview: each with its series and what it lacks.
     *
     * @return Collection<int, FarmOrder>
     */
    public function waiting(): Collection
    {
        return FarmOrder::with(['parent', 'printer'])->where('kind', FarmOrder::KIND_PIECE)->whereNotNull('series')
            ->whereIn('status', [FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_QUEUED])->orderBy('id')->get()
            ->filter(fn (FarmOrder $p) => ! empty($p->series['wait']) && ! in_array($p->parent?->status, [FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED], true))->values();
    }

    /**
     * What several waiting pieces lack together, one line per colour and spool: the grams summed ("stříbrná PLA, chybí ~360 g").
     *
     * @param  iterable<FarmOrder>  $pieces
     * @return list<array<string, mixed>>
     */
    public static function merged(iterable $pieces): array
    {
        $out = [];
        foreach ($pieces as $p) {
            foreach ((array) ($p->series['wait']['missing'] ?? []) as $m) {
                $key = ($m['loaded'] ? 'l' : 'n').'|'.$m['hex'].'|'.($m['place'] ?? '');
                if (isset($out[$key]) && $m['loaded']) {
                    $out[$key]['need_g'] += (float) $m['need_g'];
                    $out[$key]['missing_g'] = (int) ceil(max((float) $out[$key]['missing_g'], $out[$key]['need_g'] - (float) $m['have_g']));
                }
                $out[$key] ??= $m;
            }
        }

        return array_values($out);
    }

    /**
     * What the operator reads: "Doplňte filament: stříbrná PLA (Farm U · ACE 3), chybí ~180 g; bílá PLA, není nabitá v žádné tiskárně
     * s měničem".
     *
     * @param  list<array<string, mixed>>  $missing
     */
    public static function text(array $missing): string
    {
        $parts = array_map(fn (array $m) => $m['loaded']
            ? $m['color'].($m['place'] ? ' ('.$m['place'].')' : '').', chybí ~'.(int) $m['missing_g'].' g'
            : $m['color'].', není nabitá v žádné tiskárně s měničem', $missing);

        return 'Doplňte filament: '.implode('; ', $parts);
    }

    /** "stříbrná PLA": gold, silver, bronze by their Czech names, the base's black, else the farm's colour of that hex, with its kind. */
    public static function colorName(string $hex, ?FarmColor $color = null): string
    {
        $hex = strtolower($hex);
        $color ??= FarmColor::with('material')->where('enabled', true)->get()
            ->filter(fn (FarmColor $c) => ! $c->isPatterned() && preg_match('/^#[0-9a-f]{6}$/i', (string) $c->hex) && Palette::distance((string) $c->hex, $hex) <= TrophyColors::MAX_DISTANCE)
            ->sortBy(fn (FarmColor $c) => [Palette::distance((string) $c->hex, $hex) + ($c->material?->finish === 'silk' ? 0 : 3), $c->id])->first();
        $kind = $color?->material?->code ?: 'PLA';
        foreach (TrophyColors::HEX as $key => $h) {
            if (Palette::distance($h, $hex) < 1.0) {
                return __('trophy.color.'.$key, [], 'cs').' '.$kind;
            }
        }
        if (Palette::distance(TrophyColors::BASE_HEX, $hex) < 1.0) {
            return 'černá '.$kind;
        }

        return $color ? mb_strtolower((string) $color->name).' '.$kind : $hex;
    }

    /**
     * The machines a trophy prints on: enabled, changing spools by themselves, taking the quality; each with its enabled spools of a plain
     * colour that sit on the machine (mayOffer), whatever is left on them (the grams are checked after the slice).
     *
     * @return Collection<int, Collection<int, FarmPrinterSlot>>
     */
    private function machines(string $quality): Collection
    {
        return FarmPrinterSlot::with(['color.material', 'printer'])
            ->where('enabled', true)->whereNotNull('farm_color_id')
            ->whereHas('printer', fn ($q) => $q->where('enabled', true))
            ->whereHas('color', fn ($q) => $q->where('enabled', true))
            ->get()
            ->filter(fn (FarmPrinterSlot $s) => $s->printer->changesSpools() && $s->printer->takesQuality($quality) && $s->mayOffer() && ! $s->color->isPatterned())
            ->groupBy('farm_printer_id');
    }

    /** The spool of a colour on a machine: the nearest within MAX_DISTANCE, a fuller one first when as near. */
    private function spoolOf(Collection $spools, string $hex): ?FarmPrinterSlot
    {
        return $spools->filter(fn (FarmPrinterSlot $s) => Palette::distance((string) $s->color->hex, $hex) <= TrophyColors::MAX_DISTANCE)
            ->sortBy(fn (FarmPrinterSlot $s) => [round(Palette::distance((string) $s->color->hex, $hex), 1), -(float) $s->remaining_g, $s->id])->first();
    }

    /**
     * What is left on a spool for this piece: its grams less what the open orders take from it (FarmPrinterSlot::reservedGrams) and less
     * what the other queued pieces of series ahead of this one take from it (the reservation counts a piece only once it prints).
     */
    private function left(FarmPrinterSlot $slot, FarmOrder $piece): float
    {
        $ahead = 0.0;
        $others = FarmOrder::where('kind', FarmOrder::KIND_PIECE)->whereNotNull('series')->where('id', '<', $piece->id)
            ->where('farm_printer_id', $slot->farm_printer_id)->where('status', FarmOrder::STATUS_QUEUED)->get();
        foreach ($others as $o) {
            if (! empty($o->series['wait'])) {
                continue;   // a piece that waits itself takes nothing before it is refilled
            }
            $seen = [];
            foreach ($o->partPlates() as $p) {
                $key = (int) ($p['slot_id'] ?? 0).'|'.(int) ($p['extruder'] ?? 0);
                if ((int) ($p['slot_id'] ?? 0) === (int) $slot->id && isset($p['grams']) && ! isset($seen[$key])) {
                    $seen[$key] = true;
                    $ahead += (float) $p['grams'];
                }
            }
        }

        return (float) $slot->remaining_g - $slot->reservedGrams() - $ahead;
    }
}
