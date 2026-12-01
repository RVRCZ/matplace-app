<?php

namespace App\Engines\Scad;

/** What one OpenSCAD run came to: whether the STL was written, what the program said (cut short) and its ECHO lines. */
final class ScadResult
{
    /** @param  list<string>  $echoes  the `ECHO:` lines of the run (derived dimensions the script printed) */
    public function __construct(
        public readonly bool $ok,
        public readonly string $stderr = '',
        public readonly array $echoes = [],
        public readonly float $seconds = 0.0,
        public readonly bool $timedOut = false,
    ) {}
}
