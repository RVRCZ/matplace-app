<?php

namespace Tests\Feature;

use App\Engines\Contracts\MeshRepair;
use App\Engines\Repair\PythonTool;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The shoes of a trophy's figure stay on top of its base (the owner, 13 Dec 2026: "na trofeji se mi zdají nohy příliš zabořené do
 * podstavce"): the base reaches a quarter of a per cent of the size into a statuette that stands on a flat bottom, and only a
 * rounded bottom takes it deeper. docs/AX.md §25.
 */
class TrophyFeetTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
        $this->dir = sys_get_temp_dir().'/mp_trophy_feet_'.uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, mixed> the report of a 120 mm trophy on the round base of 30 mm; `sunk` is how far the base reaches into the figure */
    private function trophy(string $in, string $name): array
    {
        $out = $this->dir.'/'.$name.'.stl';
        $r = app(PythonTool::class)->run(['normalize', $in, $out, '120', '0', 'pedestal,solid', json_encode([
            'pedestal' => 'round', 'height' => true, 'figure_height' => true, 'ped_h' => 30, 'trophy' => true, 'seat' => 'bottom',
        ])]);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r));
        $solid = app(MeshRepair::class)->check($out);
        $this->assertTrue($solid->watertight, $name);
        $this->assertSame(1, $solid->shells, $name.': the figure and the base are one body');
        $this->assertEqualsWithDelta(150.0, (float) $r['bbox']['z'], 0.05, $name.': 120 mm of figure on 30 mm of base');

        return $r + ['sunk' => (float) $r['base_top_z'] - 30.0];
    }

    /** A sphere as a binary STL (a bottom that is a point, not a face). */
    private static function sphereStl(string $path, float $r = 30.0, int $rings = 48, int $segs = 96): void
    {
        $p = fn (int $i, int $j) => [
            $r * sin(M_PI * $i / $rings) * cos(2 * M_PI * $j / $segs), $r * sin(M_PI * $i / $rings) * sin(2 * M_PI * $j / $segs), $r * cos(M_PI * $i / $rings),
        ];
        $tris = [];
        for ($i = 0; $i < $rings; $i++) {
            for ($j = 0; $j < $segs; $j++) {
                [$a, $b, $c, $d] = [$p($i, $j), $p($i + 1, $j), $p($i + 1, $j + 1), $p($i, $j + 1)];
                if ($i > 0) {
                    $tris[] = [$a, $b, $d];
                }
                if ($i < $rings - 1) {
                    $tris[] = [$b, $c, $d];
                }
            }
        }
        $data = str_repeat("\0", 80).pack('V', count($tris));
        foreach ($tris as $t) {
            $data .= pack('g12', 0, 0, 0, ...$t[0], ...$t[1], ...$t[2])."\0\0";
        }
        file_put_contents($path, $data);
    }

    public function test_a_gallery_figure_stands_on_its_base_with_the_thinnest_joint(): void
    {
        $r = $this->trophy(base_path('resources/trophy/football_3.stl'), 'goalkeeper');
        // 0.25 % of 120 mm is 0.3 mm; the 0.8 % before took 0.96 mm of the shoes
        $this->assertGreaterThan(0.2, $r['sunk']);
        $this->assertLessThanOrEqual(0.35, $r['sunk']);
    }

    public function test_a_rounded_bottom_goes_deeper_until_the_joint_holds_and_never_past_the_old_depth(): void
    {
        self::sphereStl($this->dir.'/ball.stl');
        $r = $this->trophy($this->dir.'/ball.stl', 'ball');
        // a sphere of 120 mm: at 0.3 mm the joint is a third of what 0.96 mm gave; 60 % of it is reached at 0.6 mm
        $this->assertGreaterThan(0.45, $r['sunk']);
        $this->assertLessThanOrEqual(0.96 + 0.01, $r['sunk']);
    }
}
