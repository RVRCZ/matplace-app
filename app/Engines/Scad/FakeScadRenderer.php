<?php

namespace App\Engines\Scad;

/**
 * Tests and local work without OpenSCAD: writes the binary STL of a box (w, d, h from the values, else 20 mm) and
 * remembers every call, so a test can see which values a render was asked for.
 */
final class FakeScadRenderer implements ScadRenderer
{
    /** @var list<array{script: string, values: array<string, int|float>}> */
    public static array $calls = [];

    /** Set to a text: the next render fails with it as its stderr (once). */
    public static ?string $refuse = null;

    /** Set to true: the next render runs out of time (once), as a fine render of a heavy script would. */
    public static bool $timeoutOnce = false;

    public static function reset(): void
    {
        self::$calls = [];
        self::$refuse = null;
        self::$timeoutOnce = false;
    }

    public function available(): bool
    {
        return true;
    }

    public function render(string $script, array $values, string $outStl): ScadResult
    {
        self::$calls[] = ['script' => $script, 'values' => $values];
        if (self::$timeoutOnce) {
            self::$timeoutOnce = false;

            return new ScadResult(false, 'The render took longer than 120 seconds.', [], 120.0, true);
        }
        if (self::$refuse !== null) {
            $why = self::$refuse;
            self::$refuse = null;

            return new ScadResult(false, $why);
        }
        $w = (float) ($values['w'] ?? 20);
        $d = (float) ($values['d'] ?? 20);
        $h = (float) ($values['h'] ?? 20);
        file_put_contents($outStl, self::box($w, $d, $h));

        return new ScadResult(true, '', ['ECHO: "box" = '.$w.' x '.$d.' x '.$h], 0.01);
    }

    /** A box standing on z = 0 as a binary STL (12 triangles). */
    public static function box(float $w, float $d, float $h): string
    {
        $v = [[0, 0, 0], [$w, 0, 0], [$w, $d, 0], [0, $d, 0], [0, 0, $h], [$w, 0, $h], [$w, $d, $h], [0, $d, $h]];
        $faces = [[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [1, 2, 6], [1, 6, 5], [2, 3, 7], [2, 7, 6], [3, 0, 4], [3, 4, 7]];
        $out = str_pad('fake scad box', 80, "\0").pack('V', count($faces));
        foreach ($faces as $f) {
            $out .= pack('g3', 0, 0, 0);   // the normal: readers work it out from the corners
            foreach ($f as $i) {
                $out .= pack('g3', ...$v[$i]);
            }
            $out .= pack('v', 0);
        }

        return $out;
    }
}
