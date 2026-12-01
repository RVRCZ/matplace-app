<?php

namespace App\Engines\Scad;

/**
 * Turns an OpenSCAD script into a binary STL. The script is written by a language model and is therefore never trusted:
 * the implementation runs it in an empty directory with a time limit and nothing it can read (ScadDesigner refuses the
 * statements that read files before it gets here).
 */
interface ScadRenderer
{
    /** The program is installed (or the stand-in is on). */
    public function available(): bool;

    /**
     * @param  array<string, int|float>  $values  `-D key=value` overrides of the script's top-level assignments
     * @param  string  $outStl  where the STL is written (its folder exists); left absent when the run fails
     */
    public function render(string $script, array $values, string $outStl): ScadResult;
}
