<?php

namespace App\Domain\Farm;

use App\Domain\Tools\MapVillage;
use App\Models\FarmOrder;
use App\Models\ModelFile;

/**
 * Where the parts of a giant statue belong, read from the report of the cut (tool_params.report of /tools/edit life_size:
 * `map` = one entry per part with its cell of the grid and its box in the standing statue, `joints` = the faces two parts
 * share). The page draws the statue from the front, the assembly plan every layer from above.
 */
final class GiantMap
{
    /** @return array<string, mixed> */
    private static function report(?ModelFile $file): array
    {
        return (array) ($file?->tool_params['report'] ?? []);
    }

    /** @return list<array{n: int, part: string, cell: list<int>, lo: list<float>, hi: list<float>}> */
    public static function pieces(?ModelFile $file): array
    {
        return array_values(array_filter(array_map(fn ($m) => is_array($m) && isset($m['n'], $m['cell'], $m['lo'], $m['hi']) ? [
            'n' => (int) $m['n'], 'part' => (string) ($m['part'] ?? 'piece_'.$m['n']), 'cell' => array_map('intval', array_values((array) $m['cell'])),
            'lo' => array_map('floatval', array_values((array) $m['lo'])), 'hi' => array_map('floatval', array_values((array) $m['hi'])),
        ] : null, (array) (self::report($file)['map'] ?? []))));
    }

    /**
     * The statue from the front: a box per column and layer of the cut, with the numbers of the parts one behind another.
     *
     * @return array{w: float, h: float, cells: list<array{x: float, y: float, w: float, h: float, parts: list<string>, n: list<int>}>}|null
     */
    public static function front(?ModelFile $file): ?array
    {
        $pieces = self::pieces($file);
        if (! $pieces) {
            return null;
        }
        $x0 = min(array_map(fn ($p) => $p['lo'][0], $pieces));
        $x1 = max(array_map(fn ($p) => $p['hi'][0], $pieces));
        $z0 = min(array_map(fn ($p) => $p['lo'][2], $pieces));
        $z1 = max(array_map(fn ($p) => $p['hi'][2], $pieces));
        $cells = [];
        foreach ($pieces as $p) {
            $key = $p['cell'][0].'.'.$p['cell'][2];
            $cells[$key] ??= ['x' => round($p['lo'][0] - $x0, 1), 'y' => round($z1 - $p['hi'][2], 1), 'w' => round($p['hi'][0] - $p['lo'][0], 1), 'h' => round($p['hi'][2] - $p['lo'][2], 1), 'parts' => [], 'n' => []];
            $cells[$key]['parts'][] = $p['part'];
            $cells[$key]['n'][] = $p['n'];
        }

        return ['w' => round($x1 - $x0, 1), 'h' => round($z1 - $z0, 1), 'cells' => array_values($cells)];
    }

    /**
     * The layers from the bottom up, each seen from above: its parts, the joints between them, the joints down to the
     * layer below with the places of their pins.
     *
     * @return list<array{n: int, from: float, to: float, w: float, d: float, parts: list<array{n: int, x: float, y: float, w: float, h: float}>, side: list<array{a: int, b: int, pins: int, key: bool}>, down: list<array{a: int, b: int, pins: int, key: bool}>, dots: list<array{x: float, y: float}>}>
     */
    public static function layers(?ModelFile $file): array
    {
        $pieces = self::pieces($file);
        if (! $pieces) {
            return [];
        }
        $byN = array_column($pieces, null, 'n');
        $x0 = min(array_map(fn ($p) => $p['lo'][0], $pieces));
        $x1 = max(array_map(fn ($p) => $p['hi'][0], $pieces));
        $y0 = min(array_map(fn ($p) => $p['lo'][1], $pieces));
        $y1 = max(array_map(fn ($p) => $p['hi'][1], $pieces));
        $out = [];
        foreach ($pieces as $p) {
            $k = $p['cell'][2];
            $out[$k] ??= ['n' => 0, 'from' => $p['lo'][2], 'to' => $p['hi'][2], 'w' => $x1 - $x0, 'd' => $y1 - $y0, 'parts' => [], 'side' => [], 'down' => [], 'dots' => []];
            // seen from above with the front of the statue (low y) at the bottom of the picture
            $out[$k]['parts'][] = ['n' => $p['n'], 'x' => $p['lo'][0] - $x0, 'y' => $y1 - $p['hi'][1], 'w' => $p['hi'][0] - $p['lo'][0], 'h' => $p['hi'][1] - $p['lo'][1]];
        }
        foreach ((array) (self::report($file)['joints'] ?? []) as $j) {
            $a = $byN[(int) ($j['a'] ?? 0)] ?? null;
            $b = $byN[(int) ($j['b'] ?? 0)] ?? null;
            if (! $a || ! $b) {
                continue;
            }
            $line = ['a' => $a['n'], 'b' => $b['n'], 'pins' => count((array) ($j['pins'] ?? [])), 'key' => ! empty($j['key'])];
            if (($j['axis'] ?? '') === 'z') {
                $k = max($a['cell'][2], $b['cell'][2]);
                $out[$k]['down'][] = $line;
                foreach ((array) ($j['pins'] ?? []) as $pin) {
                    $out[$k]['dots'][] = ['x' => (float) ($pin[0] ?? 0) - $x0, 'y' => $y1 - (float) ($pin[1] ?? 0)];
                }
            } else {
                $out[$a['cell'][2]]['side'][] = $line;
            }
        }
        ksort($out);
        $n = 0;

        return array_values(array_map(function ($l) use (&$n) {
            $l['n'] = ++$n;

            return $l;
        }, $out));
    }

    /** A plan can be made: the file was cut and says where its parts belong. */
    public static function has(FarmOrder $order): bool
    {
        // a map of tiles has its grid, but no assembly plan of a statue (pins, glue, sand)
        return $order->isGiant() && ! MapVillage::isCompositionFile($order->modelFile) && self::pieces($order->modelFile) !== [];
    }
}
