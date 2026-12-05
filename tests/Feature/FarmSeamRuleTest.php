<?php

namespace Tests\Feature;

use App\Domain\Calculation\RoughEstimator;
use App\Domain\Farm\SeamRule;
use App\Domain\Farm\TestPrintService;
use App\Engines\Contracts\Slicer;
use App\Engines\DTO\Dimensions;
use App\Engines\DTO\SliceParams;
use App\Engines\DTO\SliceResult;
use App\Engines\Slicer\FakeSlicer;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterMaterial;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * Where an order's wall loops start and end (Roman, 5 Dec 2026, docs/V.md §5): the tested scarf joint on every order, the
 * seam at the back for a model of our own tools whose back still faces the rear of the plate, and whatever a printer's
 * row says about the seam stays as the row says.
 */
class FarmSeamRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $dir;

    private object $slicer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->dir = sys_get_temp_dir().'/mp_seam_'.uniqid();
        mkdir($this->dir);
        FarmPrinter::where('key', '!=', 'kobra-s1-01')->update(['enabled' => false]);
        // no row of the library says anything about the seam: the defaults are what is looked at
        foreach (FarmPrinterMaterial::all() as $row) {
            $o = (array) $row->overrides;
            $o['process'] = array_filter((array) ($o['process'] ?? []), fn ($k) => ! preg_match('/^(seam_|scarf_|staggered_)/', (string) $k), ARRAY_FILTER_USE_KEY);
            $row->forceFill(['overrides' => $o])->save();
        }
        $this->slicer = new class(new FakeSlicer(app(RoughEstimator::class))) implements Slicer
        {
            public function __construct(private readonly FakeSlicer $fake) {}

            public function slice(string $meshPath, SliceParams $params): SliceResult
            {
                return $this->fake->slice($meshPath, $params);
            }

            public function measure(string $meshPath): Dimensions
            {
                return $this->fake->measure($meshPath);
            }

            public function supportedFormats(): array
            {
                return ['stl'];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(Slicer::class, $this->slicer);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** An order over a cube; `$origin` makes the file one of our tools' (generated figure, trophy) instead of an upload. */
    private function process(array $file = [], int $copies = 1): array
    {
        $path = $this->dir.'/piece_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'piece.stl', null, null, true)])->assertCreated()->json('file.uuid');
        if ($file) {
            ModelFile::where('uuid', $uuid)->update($file);
        }
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'copies' => $copies])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error);

        return $order->slice_params['overrides']['process'];
    }

    private function scarfOf(array $process): array
    {
        return array_intersect_key($process, TestPrintService::SCARF);
    }

    public function test_an_upload_gets_the_scarf_joint_and_keeps_the_aligned_seam(): void
    {
        $p = $this->process();
        $this->assertSame(TestPrintService::SCARF, $this->scarfOf($p));
        $this->assertArrayNotHasKey('seam_position', $p, 'an upload has no known front: the profile keeps aligned');
    }

    public function test_a_model_of_our_tools_gets_the_seam_at_the_back_too(): void
    {
        foreach ([['origin' => 'generated', 'origin_ref' => 'abc'], ['origin' => 'tool', 'origin_ref' => 'trophy']] as $file) {
            $p = $this->process($file);
            $this->assertSame('back', $p['seam_position'], json_encode($file));
            $this->assertSame(TestPrintService::SCARF, $this->scarfOf($p));
        }
        // a part of the AI designer has no front
        $p = $this->process(['origin' => 'generated', 'origin_ref' => 'abc', 'tool_params' => ['scad' => 'cube(1);']]);
        $this->assertArrayNotHasKey('seam_position', $p);
    }

    public function test_a_row_that_names_the_seam_keeps_it(): void
    {
        FarmPrinter::where('key', 'kobra-s1-01')->update(['process_overrides' => ['seam_position' => 'rear']]);
        $p = $this->process(['origin' => 'generated', 'origin_ref' => 'abc']);
        $this->assertSame('rear', $p['seam_position'], 'the printer says where the seam goes');

        FarmPrinter::where('key', 'kobra-s1-01')->update(['process_overrides' => null]);
        foreach (FarmPrinterMaterial::all() as $row) {
            $o = (array) $row->overrides;
            $o['process'] = ['seam_slope_type' => 'none', 'seam_gap' => '12%'];
            $row->forceFill(['overrides' => $o])->save();
        }
        $p = $this->process();
        $this->assertSame('none', $p['seam_slope_type']);
        $this->assertSame('12%', $p['seam_gap']);
        $this->assertArrayNotHasKey('seam_slope_conditional', $p, 'a row that tuned the scarf is not completed with the defaults');
    }

    public function test_with_both_switches_off_the_overrides_are_what_they_were(): void
    {
        $on = $this->process(['origin' => 'generated', 'origin_ref' => 'abc']);
        config(['farm.seam.scarf' => false, 'farm.seam.back_for_tools' => false]);
        $off = $this->process(['origin' => 'generated', 'origin_ref' => 'abc']);
        $this->assertSame([], array_intersect_key($off, TestPrintService::SCARF + ['seam_position' => 1]));
        $this->assertSame($off, array_diff_key($on, TestPrintService::SCARF + ['seam_position' => 1]), 'nothing else moved');

        config(['farm.seam.scarf' => true]);
        $p = $this->process(['origin' => 'generated', 'origin_ref' => 'abc']);
        $this->assertArrayNotHasKey('seam_position', $p, 'the scarf switch is on, the back switch is off');
        $this->assertSame('external', $p['seam_slope_type']);
    }

    public function test_copies_laid_in_rows_keep_the_back_only_when_none_is_turned(): void
    {
        $order = new FarmOrder;
        $order->setRelation('modelFile', new ModelFile(['origin' => 'generated', 'origin_ref' => 'abc']));
        $still = ['changed' => false];
        $this->assertSame(['seam_position' => 'back'], SeamRule::back($order, [], $still, null));
        $this->assertSame(['seam_position' => 'back'], SeamRule::back($order, [], $still, ['placements' => [[0, 1.0, 2.0], [0, 30.0, 2.0]]]));
        $this->assertSame([], SeamRule::back($order, [], $still, ['placements' => [[0, 1.0, 2.0], [1, 30.0, 2.0]]]), 'a copy turned a quarter');
        $this->assertSame([], SeamRule::back($order, ['seam_position' => 'rear'], $still));
    }

    public function test_the_back_needs_the_front_to_still_look_to_minus_y_after_the_orientation_step(): void
    {
        $this->assertTrue(SeamRule::frontStaysBack(['changed' => false]));
        $this->assertTrue(SeamRule::frontStaysBack(['method' => 'none', 'changed' => false]));
        $this->assertFalse(SeamRule::frontStaysBack(null));
        $this->assertFalse(SeamRule::frontStaysBack([]), 'nothing known');
        $this->assertFalse(SeamRule::frontStaysBack(['changed' => false, 'spun_to_fit' => true]), 'turned a quarter to fit the plate');
        // tipped 10 degrees about X: the front still looks to -Y
        $c = cos(deg2rad(10));
        $s = sin(deg2rad(10));
        $this->assertTrue(SeamRule::frontStaysBack(['changed' => true, 'matrix' => [[1, 0, 0], [0, $c, -$s], [0, $s, $c]]]));
        // laid on its back (90 degrees about X): the front looks up
        $this->assertFalse(SeamRule::frontStaysBack(['changed' => true, 'matrix' => [[1, 0, 0], [0, 0, -1], [0, 1, 0]]]));
        // turned half a circle about Z: the front looks to +Y
        $this->assertFalse(SeamRule::frontStaysBack(['changed' => true, 'matrix' => [[-1, 0, 0], [0, -1, 0], [0, 0, 1]]]));
        $this->assertFalse(SeamRule::frontStaysBack(['changed' => true]), 'changed without a matrix');
    }

    public function test_a_test_print_is_left_alone(): void
    {
        $order = new FarmOrder(['kind' => FarmOrder::KIND_TEST]);
        $this->assertSame([], SeamRule::scarf($order, []));
        $this->assertSame([], SeamRule::back($order, [], ['changed' => false]));
    }
}
