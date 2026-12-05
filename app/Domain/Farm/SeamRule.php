<?php

namespace App\Domain\Farm;

use App\Models\FarmOrder;

/**
 * Where the wall loops of an order start and end (Roman, 5 Dec 2026, after a gold-silk chess king showed a bright line
 * down its front): the seam goes to the back of the model, or into an edge, and on round and irregular shapes it is
 * spread out by the slanted scarf joint. docs/V.md §7.
 *
 * Both parts are order defaults, below everything the farm wrote itself: a printer-material row, the printer's overrides, a
 * design's hints, the customer's numbers and the admin's overrides win (the keys are only added when nothing names them).
 * Test prints are left alone: the seam test sets its own seam.
 */
final class SeamRule
{
    /** The keys of the scarf joint (and its gap): one of them in the settings means somebody tuned the seam, all of it stays as written. */
    private const SCARF_KEYS = '/^(seam_slope_|scarf_|seam_gap$|staggered_inner_seams$)/';

    /**
     * The scarf joint of the farm's test (T26-000037) in its conditional form: a loop with a sharp corner keeps its seam
     * in the corner, only the rounded ones get the slanted joint.
     *
     * @param  array<string, mixed>  $process  the process settings the order has so far
     * @return array<string, string> what to add (empty when switched off or tuned already)
     */
    public static function scarf(FarmOrder $order, array $process): array
    {
        if (! config('farm.seam.scarf', true) || $order->isTest() || self::named($process, self::SCARF_KEYS)) {
            return [];
        }

        return TestPrintService::SCARF;
    }

    /**
     * `seam_position` = back for a model whose front we know, when its back really faces the plate's rear (+Y) in the
     * file the slicer gets: the tools build a front that looks to -Y (ModelFile::hasKnownFront), and the farm only turns a
     * model in the orientation step and in a layout of copies in rows – both are looked at here.
     *
     * @param  array<string, mixed>  $process  the process settings of the order
     * @param  array<string, mixed>|null  $orientation  PreparedMesh::orientation
     * @param  array{placements?: list<array{0: int}>}|null  $lay  PlateLayout::placements of the copies, null = one piece
     * @return array<string, string>
     */
    public static function back(FarmOrder $order, array $process, ?array $orientation, ?array $lay = null): array
    {
        if (! config('farm.seam.back_for_tools', true) || $order->isTest() || array_key_exists('seam_position', $process) || ! $order->modelFile?->hasKnownFront()) {
            return [];
        }
        if (! self::frontStaysBack($orientation)) {
            return [];
        }
        foreach ((array) ($lay['placements'] ?? []) as $placement) {
            if ((int) $placement[0] !== 0) {
                return [];   // a copy turned a quarter: its back looks sideways
            }
        }

        return ['seam_position' => 'back'];
    }

    /**
     * The front (-Y when the model was built) after the orientation step still points to -Y within about 25 degrees:
     * not turned to fit the plate and, when it was tipped, the matrix keeps the front towards -Y. Unknown → false.
     *
     * @param  array<string, mixed>|null  $orientation
     */
    public static function frontStaysBack(?array $orientation): bool
    {
        if ($orientation === null || ! empty($orientation['spun_to_fit'])) {
            return false;
        }
        if (empty($orientation['changed'])) {
            return array_key_exists('changed', $orientation);
        }
        $m = $orientation['matrix'] ?? null;
        if (! is_array($m) || ! isset($m[1][1])) {
            return false;
        }

        // the image of (0, -1, 0) is minus the second column of the matrix; its y part must stay below -0.9
        return -(float) $m[1][1] <= -0.9;
    }

    private static function named(array $process, string $pattern): bool
    {
        foreach (array_keys($process) as $key) {
            if (preg_match($pattern, (string) $key)) {
                return true;
            }
        }

        return false;
    }
}
