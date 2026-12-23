<?php

namespace Tests\Feature;

use App\Domain\Farm\FigureMinSize;
use App\Domain\Maty\MatyKnowledge;
use App\Engines\Mesh\ThinSection;
use App\Engines\Repair\PythonTool;
use App\Http\Controllers\Api\UploadController;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A figure made from a photo is offered and ordered only in sizes where its thinnest carrying place holds (docs/AL.md §10.16;
 * F26-000280, 20 Dec 2026: a horse 100 mm long with legs of 2 mm lost them with the supports).
 */
class FigureMinSizeTest extends TestCase
{
    use RefreshDatabase;

    /** Boxes [x0, y0, z0, x1, y1, z1] written as one binary STL. */
    private static function stl(array $boxes): string
    {
        $tris = '';
        $n = 0;
        foreach ($boxes as [$x0, $y0, $z0, $x1, $y1, $z1]) {
            $v = [[$x0, $y0, $z0], [$x1, $y0, $z0], [$x1, $y1, $z0], [$x0, $y1, $z0], [$x0, $y0, $z1], [$x1, $y0, $z1], [$x1, $y1, $z1], [$x0, $y1, $z1]];
            foreach ([[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [1, 2, 6], [1, 6, 5], [2, 3, 7], [2, 7, 6], [3, 0, 4], [3, 4, 7]] as [$a, $b, $c]) {
                $tris .= pack('g3', 0, 0, 0).pack('g3', ...$v[$a]).pack('g3', ...$v[$b]).pack('g3', ...$v[$c]).pack('v', 0);
                $n++;
            }
        }
        $path = sys_get_temp_dir().'/mp_thin_'.bin2hex(random_bytes(5)).'.stl';
        file_put_contents($path, str_pad('thin test', 80, ' ').pack('V', $n).$tris);

        return $path;
    }

    private function figure(array $thin, array $bbox = ['x' => 100, 'y' => 31, 'z' => 85], string $kind = 'pet'): ModelFile
    {
        GenerationRequest::create(['token' => 'tok'.$kind, 'type' => 'image', 'status' => 'done', 'description' => ['kind' => $kind]]);

        return ModelFile::factory()->create(['origin' => 'generated', 'origin_ref' => 'tok'.$kind, 'bbox' => $bbox, 'mesh_report' => $thin ? ['thin' => $thin] : []]);
    }

    public function test_the_thinnest_carrying_place_is_a_leg_not_a_tip_and_not_a_strand_beside_the_trunk(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
        $thin = app(ThinSection::class);
        // a body on four legs of 3 mm, on a base 5 mm high; a spike on its back carries nothing
        $legs = [];
        foreach ([[6, 6], [31, 6], [6, 31], [31, 31]] as [$x, $y]) {
            $legs[] = [$x, $y, 5, $x + 3, $y + 3, 30];
        }
        $table = self::stl([[0, 0, 0, 40, 40, 5], ...$legs, [4, 4, 30, 36, 36, 45], [19.5, 19.5, 45, 20.5, 20.5, 55]]);
        $r = $thin->measure($table, 5.0);
        $this->assertNotNull($r);
        $this->assertEqualsWithDelta(3.0, $r['mm'], 0.4, 'the legs, not the spike of 1 mm');
        $this->assertGreaterThan(5.0, $r['z']);
        $this->assertLessThan(30.5, $r['z']);
        $this->assertEqualsWithDelta(55.0, $r['longest'], 0.5);
        // a trunk with a thin strand beside it that meets it again (a jaw beside the neck): the strand carries next to nothing
        $jaw = self::stl([[0, 0, 0, 30, 30, 20], [10, 10, 20, 22, 22, 40], [24, 14, 20, 25.5, 15.5, 40], [8, 8, 40, 28, 28, 55]]);
        $this->assertGreaterThan(10.0, $thin->measure($jaw, 0.0)['mm']);
        // a plain block has no limb: its own thickness, nothing to hold back
        $block = self::stl([[0, 0, 0, 30, 20, 50]]);
        $this->assertGreaterThan(15.0, $thin->measure($block, 0.0)['mm']);
        $this->assertNull($thin->measure($table.'.missing', 0.0));
        array_map('unlink', [$table, $jaw, $block]);
    }

    public function test_the_smallest_size_is_where_the_thin_place_reaches_the_limit_on_a_step_of_the_slider(): void
    {
        // the horse of F26-000280: 1.89 mm at 100.6 mm → 4 mm at 213 mm → the step 215
        $horse = $this->figure(['mm' => 1.89, 'z' => 24.4, 'longest' => 100.6], ['x' => 100.6, 'y' => 31, 'z' => 85]);
        $this->assertSame(215, FigureMinSize::mm($horse));
        $this->assertEqualsWithDelta(2.116, FigureMinSize::scale($horse), 0.001);
        // an order asked smaller is kept at the smallest size; one large enough is left alone
        $this->assertSame(2.116, FigureMinSize::held($horse, 1.0));
        $this->assertSame(2.3, FigureMinSize::held($horse, 2.3));
        $this->assertSame(2.11, FigureMinSize::held($horse, 2.11), 'within the half per cent an order rounds by');
        // the coloured twin is the same figure
        $twin = ModelFile::factory()->create(['origin' => 'paint', 'origin_ref' => $horse->uuid, 'bbox' => $horse->bbox]);
        $this->assertSame(215, FigureMinSize::mm($twin));

        // legs too thin even at the slider's end: offered in the largest size only
        $spider = $this->figure(['mm' => 0.9, 'z' => 10, 'longest' => 100], ['x' => 100, 'y' => 100, 'z' => 40], 'figure');
        $this->assertSame(250, FigureMinSize::mm($spider));
        $this->assertSame(2.5, FigureMinSize::held($spider, 1.0));
        // thick enough, not measured, an upload, or the switch off: no limit
        $dog = $this->figure(['mm' => 5.6, 'z' => 13, 'longest' => 100], ['x' => 50, 'y' => 66, 'z' => 100], 'bust');
        $this->assertNull(FigureMinSize::mm($dog));
        $this->assertSame(0.5, FigureMinSize::held($dog, 0.5));
        $this->assertNull(FigureMinSize::mm(ModelFile::factory()->create(['origin' => 'upload', 'bbox' => ['x' => 10, 'y' => 10, 'z' => 10]])));
        $this->assertNull(FigureMinSize::mm(null));
        config(['farm.figure_min_section_mm' => 0]);
        $this->assertNull(FigureMinSize::mm($horse));
        $this->assertSame(1.0, FigureMinSize::held($horse, 1.0));
        config(['farm.figure_min_section_mm' => 3.0]);
        $this->assertSame(160, FigureMinSize::mm($horse));
    }

    public function test_only_a_figure_made_from_a_photo_is_measured_and_the_file_says_its_smallest_size(): void
    {
        $horse = $this->figure(['mm' => 1.89, 'z' => 24.4, 'longest' => 100.6], ['x' => 100.6, 'y' => 31, 'z' => 85]);
        $upload = ModelFile::factory()->create(['origin' => 'upload']);
        $this->assertSame([], app(FigureMinSize::class)->measured($upload, '/nowhere.stl'));
        $this->assertSame([], app(FigureMinSize::class)->measured($horse, '/nowhere.stl'), 'nobody could measure: nothing is held back');
        // the page reads it with the file (figure.ts: the slider starts there)
        $said = UploadController::describe($horse);
        $this->assertSame(215, $said['min_size_mm']);
        $this->assertSame(1.89, $said['thin_mm']);
        $this->assertArrayNotHasKey('min_size_mm', UploadController::describe($upload));
        // Maty knows the rule and its number
        $this->assertStringContainsString('thinner than 4 mm', (string) (new \ReflectionMethod(MatyKnowledge::class, 'thinRule'))->invoke(null));
    }
}
