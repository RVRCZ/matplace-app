<?php

namespace Tests\Feature;

use App\Engines\Repair\PythonTool;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The lettering of a trophy's base, built by the real engine the way TrophyMaker asks for it (the owner, 6 Dec 2026, on the round plinth
 * with "1." / "místo" on the front and "FC vejprnice" / "2027" on the back):
 *
 *  - the colours: the ends of a long line wrapped round a cylinder came out partly black with a black strip across the last letters
 *    ("bude tu problém s barvami?"): face_parts unrolled the arc at the radius of the letters' inner face, not at the one the warp laid
 *    them out at, so the outline drifted towards the middle of the line. Every triangle standing out of the wall must be a letter's
 *    (part 2), no triangle of the wall that faces out may be;
 *  - the letters stand half as far out as before ("vystouplé nápisy zapustit na polovinu proti dnešku"): 0.6 of the 1.2 mm on the
 *    round, the column and the hexagon, 0.5 of the 1 mm on the square plinth, front and back alike (mesh_tool.TROPHY_LETTER_OUT).
 */
final class TrophyLettersSunkTest extends TestCase
{
    /** Measures a finished file and its parts: the wall of the waist against the triangles that stand out of it. */
    private const CHECK = <<<'PY'
import json, sys
import numpy as np, trimesh
path, ped, z_lo, z_hi, kind = sys.argv[1], float(sys.argv[2]), float(sys.argv[3]), float(sys.argv[4]), sys.argv[5]
m = trimesh.load(path, force="mesh", process=False)
parts = np.fromfile(path + ".parts", dtype=np.uint8)
c, nrm = m.triangles_center, m.face_normals
lo = m.bounds[0][2]
foot = m.vertices[m.vertices[:, 2] < lo + 0.05]
cx, cy = (foot[:, 0].min() + foot[:, 0].max()) / 2, (foot[:, 1].min() + foot[:, 1].max()) / 2
dx, dy = c[:, 0] - cx, c[:, 1] - cy
waist = (c[:, 2] > lo + z_lo * ped) & (c[:, 2] < lo + z_hi * ped)
gold = parts == 2
if kind == "round":
    r = np.hypot(dx, dy)
    ang = np.degrees(np.arctan2(dx, -dy))
    R = float(np.median(r[waist & (np.abs(np.abs(ang) - 90) < 10)]))
    radial = np.abs(nrm[:, 0] * dx + nrm[:, 1] * dy) / np.maximum(r, 1e-9)
    stands = waist & (r > R + 0.1)
    wall = waist & (np.abs(r - R) < 0.05) & (radial > 0.9)
    out = {"standing": int(stands.sum()), "standing_not_gold": int((stands & ~gold).sum()), "wall": int(wall.sum()), "wall_gold": int((wall & gold).sum()),
           "front_out": float(r[waist & gold & (np.abs(ang) < 60)].max() - R), "back_out": float(r[waist & gold & (np.abs(ang) > 120)].max() - R)}
else:
    face_f, face_b = waist & ~gold & (nrm[:, 1] < -0.99), waist & ~gold & (nrm[:, 1] > 0.99)
    yf, yb = float(np.median(c[face_f, 1])), float(np.median(c[face_b, 1]))
    out = {"standing": int((waist & gold).sum()), "standing_not_gold": 0, "wall": int((face_f | face_b).sum()),
           "wall_gold": int((waist & gold & (((np.abs(c[:, 1] - yf) < 0.03) & (nrm[:, 1] < -0.9)) | ((np.abs(c[:, 1] - yb) < 0.03) & (nrm[:, 1] > 0.9)))).sum()),
           "front_out": float(yf - c[waist & gold & (dy < 0), 1].min()), "back_out": float(c[waist & gold & (dy > 0), 1].max() - yb)}
print(json.dumps(out))
PY;

    /** @return array<string, array{string, string, float, float, float}> base, how its waist is measured, the waist's share of the height, how far a letter stands out */
    public static function bases(): array
    {
        return [
            'the round plinth of the screenshot' => ['round', 'round', 0.25, 0.80, 0.6],
            'the column, its lines wrapped round the shaft' => ['column', 'round', 0.35, 0.75, 0.6],
            'the square plinth, flat faces' => ['square', 'flat', 0.25, 0.80, 0.5],
        ];
    }

    #[DataProvider('bases')]
    public function test_the_lettering_stands_half_out_and_every_letter_and_only_the_letters_are_gold(string $base, string $kind, float $zLo, float $zHi, float $out): void
    {
        $python = app(PythonTool::class);
        if (! $python->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
        $dir = storage_path('framework/testing/trophy_sunk_'.$base.'_'.getmypid());
        File::ensureDirectoryExists($dir);
        try {
            $stl = $dir.'/trophy.stl';
            $report = $python->run(['normalize', base_path('resources/trophy/darts.stl'), $stl, '120', '0', 'pedestal,solid', json_encode([
                'pedestal' => $base, 'name' => '1.', 'dedication' => 'místo', 'sides' => ['back' => ['FC vejprnice', '2027']],
                'height' => true, 'figure_height' => true, 'ped_h' => 30, 'source_out' => $dir.'/source.stl', 'trophy' => true, 'seat' => 'bottom',
                'parts' => true, 'font' => base_path('engines/fonts/Montserrat-wght.ttf'),
            ], JSON_UNESCAPED_UNICODE)]);
            $this->assertTrue((bool) ($report['ok'] ?? false), json_encode($report));
            $this->assertArrayHasKey('back', $report['sides'] ?? [], $base.': the back carries its lines');
            $this->assertFileExists($stl.'.parts');

            $run = new Process([(string) config('engines.python.bin'), '-c', self::CHECK, $stl, '30', (string) $zLo, (string) $zHi, $kind]);
            $run->mustRun();
            $m = json_decode(trim($run->getOutput()), true);
            $this->assertIsArray($m, $run->getOutput().$run->getErrorOutput());

            $this->assertGreaterThan(1000, $m['standing'], $base.': the letters are there');
            $this->assertGreaterThan(1000, $m['wall'], $base.': the wall is there');
            $this->assertSame(0, $m['standing_not_gold'], $base.': every triangle standing out of the wall is a letter (no black end of a line)');
            $this->assertSame(0, $m['wall_gold'], $base.': no triangle of the wall that faces out is gold (no gold strip beside a letter)');
            $this->assertEqualsWithDelta($out, $m['front_out'], 0.06, $base.': the front stands half out');
            $this->assertEqualsWithDelta($out, $m['back_out'], 0.06, $base.': the back stands half out');
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
