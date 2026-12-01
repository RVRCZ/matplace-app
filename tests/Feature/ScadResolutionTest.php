<?php

namespace Tests\Feature;

use App\Engines\Mesh\StlFile;
use App\Engines\Scad\OpenScadRenderer;
use App\Engines\Scad\ScadResolution;
use Tests\TestCase;

/**
 * The resolution the shop renders every design at (App\Engines\Scad\ScadResolution, docs/AV.md §9): the header, what of the
 * script's own `$fn`/`$fa`/`$fs` goes and what stays, and – where OpenSCAD is installed – that a circle really comes out
 * smooth whatever the script asked for.
 */
class ScadResolutionTest extends TestCase
{
    public function test_the_header_goes_first_and_the_scripts_global_resolution_goes(): void
    {
        $script = "// a part\nw = 30;\n\$fn = 16;\n  \$fa=12; // coarse\n\$fs = 2.0;\ndifference() {\n    cube([w, w, 5]);\n    cylinder(d = 3, h = 20, \$fn = 16);\n    cylinder(d = 2,\n        \$fn = 12);\n}\n";
        $out = ScadResolution::prepare($script);
        $lines = explode("\n", $out);
        $this->assertSame('$fa = 2; $fs = 0.3; // the resolution of every circle, set by the shop', $lines[0]);
        $this->assertSame('// a part', $lines[1]);
        $this->assertStringNotContainsString("\$fn = 16;\n", $out);
        $this->assertStringNotContainsString('$fa=12;', $out);
        $this->assertStringNotContainsString('$fs = 2.0;', $out);
        $this->assertStringContainsString('cylinder(d = 3, h = 20, $fn = 16);', $out, 'an argument stays');
        $this->assertStringContainsString('        $fn = 12);', $out, 'an argument on its own line stays (it ends with a bracket, not a number)');
        $this->assertSame(3, substr_count($out, '// (resolution: set by the shop, see the first line)'));
        $this->assertSame('$fa = 4; $fs = 0.6; // the resolution of every circle, set by the shop', explode("\n", ScadResolution::prepare($script, ScadResolution::COARSE))[0]);
    }

    public function test_a_script_without_any_resolution_only_gets_the_header(): void
    {
        $this->assertSame(ScadResolution::header()."\ncube(10);\n", ScadResolution::prepare("\n\ncube(10);\n"));
    }

    /** Where OpenSCAD is installed (the server): a cylinder the script wanted at 12 segments comes out with far more. */
    public function test_openscad_draws_a_circle_smooth_whatever_the_script_asked(): void
    {
        $renderer = new OpenScadRenderer(['bin' => (string) env('OPENSCAD_BIN', 'openscad'), 'timeout' => 60, 'work_dir' => sys_get_temp_dir().'/scad-test']);
        if (! $renderer->available()) {
            $this->markTestSkipped('OpenSCAD is not installed.');
        }
        $out = tempnam(sys_get_temp_dir(), 'scad').'.stl';
        try {
            $script = "\$fn = 12;\ncylinder(r = 20, h = 5);\n";
            $coarse = $renderer->render($script, [], $out);
            $this->assertTrue($coarse->ok);
            $this->assertLessThan(60, StlFile::binaryCount($out), '12 segments: some four triangles each (44 on 2021.01, the caps are fans)');
            $fine = $renderer->render(ScadResolution::prepare($script), [], $out);
            $this->assertTrue($fine->ok);
            $this->assertGreaterThan(400, StlFile::binaryCount($out), 'over 100 segments a circle');
        } finally {
            @unlink($out);
        }
    }
}
