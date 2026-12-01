<?php

namespace App\Engines\Scad;

/**
 * How finely OpenSCAD draws every circle of a design (docs/AV.md §9). Roman, 1 Dec 2026, on the first real gear: "the wheel
 * is not quite smooth" – the bore and the flanks showed facets, because nothing set `$fn`/`$fa`/`$fs` and OpenSCAD's own
 * defaults ($fa = 12°, $fs = 2 mm) give some 30 segments to a circle. The shop sets the resolution, not the script: a header
 * with fine global `$fa`/`$fs` goes before every script (a circle of r 20 mm gets about 180 segments, a tiny fillet does not
 * get thousands of triangles the way a fixed `$fn` would), and a global `$fn`/`$fa`/`$fs` statement of the script goes
 * (the model cannot make it coarser; a `$fn` passed as an argument to one small hole stays). When the fine render runs
 * out of time, the job renders once more with COARSE and says so in the notes (App\Jobs\RenderScadDesign).
 */
final class ScadResolution
{
    /** degrees per segment at most, millimetres per segment at least */
    public const FINE = ['fa' => 2, 'fs' => 0.3];

    public const COARSE = ['fa' => 4, 'fs' => 0.6];

    /** a global resolution statement of the script: `$fn = 96;`, `$fa=12;`, with or without a comment, alone on its line */
    private const GLOBAL = '/^[ \t]*\$(fn|fa|fs)[ \t]*=[ \t]*[0-9.]+[ \t]*;[ \t]*(\/\/[^\n]*)?$/m';

    /**
     * The script as it is rendered: the shop's resolution first, the script's own global resolution statements taken out.
     *
     * @param  array{fa: float|int, fs: float|int}  $resolution
     */
    public static function prepare(string $script, array $resolution = self::FINE): string
    {
        $body = (string) preg_replace(self::GLOBAL, '// (resolution: set by the shop, see the first line)', $script);

        return self::header($resolution)."\n".ltrim($body, "\r\n");
    }

    /** @param  array{fa: float|int, fs: float|int}  $resolution */
    public static function header(array $resolution = self::FINE): string
    {
        $n = fn (float $v): string => rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');

        return '$fa = '.$n((float) $resolution['fa']).'; $fs = '.$n((float) $resolution['fs']).'; // the resolution of every circle, set by the shop';
    }
}
