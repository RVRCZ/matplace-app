<?php

namespace Tests\Feature;

use App\Domain\Calculation\RoughEstimator;
use App\Engines\Contracts\Slicer;
use App\Engines\DTO\Dimensions;
use App\Engines\DTO\SliceParams;
use App\Engines\DTO\SliceResult;
use App\Engines\Mesh\MeshDecimator;
use App\Engines\Repair\ScriptRunner;
use App\Engines\Slicer\FakeSlicer;
use App\Jobs\BuildMap;
use App\Models\Calculation;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * A map of a place from measurements on its way through the farm (docs/W.md section 13): it is never handed to the
 * general thinner (its builder already drew it light; the thinner lost a minute and a half on it and refused its own
 * result), the slicer gets the long time limit, the calculator does not measure its shadow, and the job that builds a
 * village outlasts sixteen tiles. Fake slicer, a stand-in for the Python thinning, sync queue.
 */
final class MapFarmPathTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $dir;

    /** @var list<string> the scripts the thinner was asked to run */
    private array $thinned = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->dir = sys_get_temp_dir().'/mp_map_farm_'.uniqid();
        mkdir($this->dir);
        config(['farm.slice_on_demand' => false]);   // the order is sliced as it is made: the slice is what is looked at

        // a thinner that would thin anything over ten triangles, and says when it was asked
        $thinned = &$this->thinned;
        $python = new class($thinned) implements ScriptRunner
        {
            public function __construct(private array &$thinned) {}

            public function runScript(string $script, array $args, int $timeout = 90): array
            {
                $this->thinned[] = $script;
                copy($args[0], $args[1]);

                return ['ok' => true, 'before' => 12, 'after' => 12, 'deviation_mm' => 0.01, 'peak_mm' => 0.02, 'watertight' => true, 'seconds' => 0.3];
            }
        };
        $this->app->instance(MeshDecimator::class, new MeshDecimator($python, ['decimate_above' => 10, 'decimate_cache' => $this->dir.'/cache'] + (array) config('engines.mesh')));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** The fake slicer with a memory of what it was given. */
    private function recording(): object
    {
        $slicer = new class(new FakeSlicer(app(RoughEstimator::class))) implements Slicer
        {
            /** @var list<array{0: string, 1: SliceParams}> */
            public array $calls = [];

            public function __construct(private readonly FakeSlicer $fake) {}

            public function slice(string $meshPath, SliceParams $params): SliceResult
            {
                $this->calls[] = [$meshPath, $params];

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
        $this->app->instance(Slicer::class, $slicer);

        return $slicer;
    }

    /** A 100 mm cube uploaded; `$map`: marked as a map of a place from measurements, as the map tool stores it. */
    private function upload(bool $map): ModelFile
    {
        $path = $this->dir.'/solid_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 100.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'map.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        if ($map) {
            $file->forceFill(['origin' => 'tool', 'origin_ref' => 'map', 'tool_params' => ['type' => 'place', 'notes' => ['method' => 'measured', 'print' => ['wall_m' => 40.0, 'layers' => 500]], 'multi_material' => false]])->save();
        }

        return $file;
    }

    private function order(ModelFile $file): FarmOrder
    {
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid])->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    public function test_a_measured_map_is_sliced_whole_with_the_long_limit_and_any_other_model_as_before(): void
    {
        $slicer = $this->recording();

        // any other fine model: thinned first, the slicer's usual limit
        $plain = $this->order($this->upload(false));
        $this->assertSame(FarmOrder::STATUS_SLICED, $plain->status, json_encode($plain->check));
        $this->assertNotSame([], $this->thinned, 'the thinner was asked');
        $this->assertArrayNotHasKey('decimate_skipped', $plain->timings);
        $this->assertNull(end($slicer->calls)[1]->timeout);

        // the map: the thinner is not asked at all, the job says why, the slicer may take as long as a piece of a statue
        $this->thinned = [];
        $slicer->calls = [];
        $map = $this->order($this->upload(true));
        $this->assertSame(FarmOrder::STATUS_SLICED, $map->status, json_encode($map->check));
        $this->assertSame([], $this->thinned, 'the thinner never ran on the map');
        $this->assertSame('measured_map', $map->timings['decimate_skipped']);
        $this->assertArrayNotHasKey('decimate_s', $map->timings);
        $this->assertNotEmpty($slicer->calls);
        foreach ($slicer->calls as [, $params]) {
            $this->assertSame((int) config('engines.orca.timeout_max'), $params->timeout);
        }
        // printed the one way a map is printed
        $this->assertSame(['low', 'off'], [$map->strength, $map->supports]);
    }

    public function test_the_calculation_of_a_map_goes_to_the_slicer_unthinned_with_time_to_spare(): void
    {
        $slicer = $this->recording();
        $file = $this->upload(true);
        $token = $this->postJson('/api/calculations', ['file' => $file->uuid, 'material' => 'PLA'])->assertCreated()->json('calculation.token');
        $calc = Calculation::where('token', $token)->firstOrFail();
        $this->assertSame('measured_map', $calc->timings['decimate_skipped'] ?? null, json_encode($calc->timings));
        $params = end($slicer->calls)[1];
        $this->assertFalse($params->thinMesh);
        $this->assertGreaterThanOrEqual((int) config('engines.orca.timeout'), $params->timeout);

        // any other model: thinned by the slicer's own rule, the configured limit
        $slicer->calls = [];
        $this->postJson('/api/calculations', ['file' => $this->upload(false)->uuid, 'material' => 'PLA'])->assertCreated();
        $params = end($slicer->calls)[1];
        $this->assertTrue($params->thinMesh);
        $this->assertNull($params->timeout);
    }

    public function test_the_calculator_takes_the_box_of_a_map_for_its_shadow(): void
    {
        config(['farm.enabled' => false, 'pricing.bed_mm' => ['x' => 250, 'y' => 250, 'z' => 250]]);
        $file = $this->upload(true);
        // the stored solid is gone: had the shadow been measured, the answer would have needed the file
        Storage::disk('models')->delete((string) ($file->stl_path ?: $file->storage_path));
        Storage::disk('models')->delete((string) $file->storage_path);
        $this->actingAs($this->user)->postJson('/api/calc/plate', ['file' => $file->uuid])->assertOk()
            ->assertJsonPath('max', 4)->assertJsonPath('layout.method', 'grid');   // (250 + 5) / 105 = 2 a side
        $this->assertNull(Cache::get('plate:shadow:'.$file->uuid.':'.$file->sha256), 'no shadow was measured or kept');
    }

    public function test_the_job_that_builds_a_village_outlasts_sixteen_tiles(): void
    {
        // ten tiles of 250 mm take 205 to 435 s on the development PC (14 to 27 s a tile and the picture of the whole);
        // sixteen under a busy server were at risk of the former 900 s
        $this->assertGreaterThanOrEqual(1500, (new \ReflectionClass(BuildMap::class))->newInstanceWithoutConstructor()->timeout);
    }
}
