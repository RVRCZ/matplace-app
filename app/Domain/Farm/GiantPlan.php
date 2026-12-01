<?php

namespace App\Domain\Farm;

use App\Models\FarmOrder;
use Barryvdh\DomPDF\Facade\Pdf;

/** The assembly plan of a giant statue: the map of its parts layer by layer, the joints, what to glue and in what order. Goes with the parcel and is on the order's page. */
final class GiantPlan
{
    public function pdf(FarmOrder $order): string
    {
        $file = $order->modelFile;
        $report = (array) ($file?->tool_params['report'] ?? []);

        return Pdf::loadView('farm.giant_plan', [
            'order' => $order, 'front' => GiantMap::front($file), 'layers' => GiantMap::layers($file), 'report' => $report,
            'joint' => (string) ($report['joint'] ?? 'pins'), 'pins' => (int) ($report['pins'] ?? 0), 'keys' => (int) ($report['keys'] ?? 0),
            'drains' => ! empty($report['drains']) || ! empty($report['hollow']),
            'boxes' => self::boxesOf($order),
        ])->setPaper('a4')->output();
    }

    /**
     * The statue's parts in boxes, named as they are numbered on their faces (`#7`), the pins and the keys by their word.
     *
     * @return list<array{grams: float, parts: list<string>}>
     */
    public static function boxesOf(FarmOrder $order): array
    {
        $file = $order->modelFile;
        $numbers = array_column(GiantMap::pieces($file), 'n', 'part');
        $name = fn (string $part): string => isset($numbers[$part]) ? '#'.$numbers[$part] : OrderService::partLabel($file, $part);
        $pieces = $order->pieces()->get();
        $parts = $pieces->isNotEmpty()
            ? $pieces->map(fn (FarmOrder $p) => ['name' => $name($p->piecePart()), 'grams' => (float) ($p->actual_grams ?? $p->est_grams ?? 0)])->all()
            : array_map(fn ($p) => ['name' => $name((string) ($p['part'] ?? '')), 'grams' => (float) ($p['grams'] ?? 0)], (array) $order->part_plates);

        return self::boxes(array_values($parts));
    }

    /**
     * Boxes of about farm.giant.box_kg: a part goes into the first box with room for it, so the order of the assembly is
     * kept as far as the weight lets it.
     *
     * @param  list<array{name: string, grams: float}>  $parts
     * @return list<array{grams: float, parts: list<string>}>
     */
    public static function boxes(array $parts): array
    {
        $limit = 1000 * max(1.0, (float) config('farm.giant.box_kg', 10));
        $boxes = [];
        foreach ($parts as $p) {
            foreach ($boxes as $i => $b) {
                if ($b['grams'] + $p['grams'] <= $limit) {
                    $boxes[$i] = ['grams' => $b['grams'] + $p['grams'], 'parts' => [...$b['parts'], $p['name']]];

                    continue 2;
                }
            }
            $boxes[] = ['grams' => (float) $p['grams'], 'parts' => [$p['name']]];
        }

        return $boxes;
    }
}
