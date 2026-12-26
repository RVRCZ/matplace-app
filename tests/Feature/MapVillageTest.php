<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GiantMap;
use App\Domain\Farm\GiantPrints;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\Shipping;
use App\Domain\Farm\Wallet;
use App\Domain\Files\PaintedColors;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapData;
use App\Domain\Tools\MapMonuments;
use App\Domain\Tools\MapVillage;
use App\Jobs\BuildMap;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\LandingPage;
use App\Support\ToolSeo;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A map made of tiles (/tools/map, type "place", area "village" or "rect"; docs/W.md section 11). The survey is a
 * made-up one (tests/fixtures/maps/cuzk/synth.py): its heights are a function of the place, so two windows agree where
 * they overlap as the real ones do, and two of its houses stand across the line where the tiles of the test meet.
 * Nothing touches the network and no generator is called.
 */
class MapVillageTest extends TestCase
{
    use RefreshDatabase;

    /** the point the made-up survey is laid round */
    private const PLACE = ['lat' => 49.678195, 'lon' => 13.390385, 'type' => 'place', 'side' => '150', 'plate' => '180', 'ground' => '1.5', 'monuments' => false];

    private const EARTH = 6378137.0;

    /** @var array<string, string> what the made-up survey already answered (one Python run each) */
    private array $answers = [];

    private User $user;

    /** @var list<array{0: float, 1: float}>|null where the register's buildings stand in the survey of the test */
    private ?array $points = null;

    private bool $faked = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com',
            'engines.repair' => 'trimesh', 'maps.monuments.per_day' => 0,
            'maps.compositions' => true]);      // maps of tiles are off by default (MAP_COMPOSITIONS): these tests are about them
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        MapData::$root = storage_path('framework/testing/maps-village');
        File::deleteDirectory(MapData::$root);
        Http::preventStrayRequests();
        MapMonuments::$makeUsing = fn () => null;
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(MapData::root());
        MapData::$root = null;
        MapMonuments::$makeUsing = null;
        parent::tearDown();
    }

    private function needsPython(): void
    {
        if (! app(MapBuilder::class)->available()) {
            $this->markTestSkipped('The model generator needs Python with manifold3d.');
        }
    }

    /** One answer of the made-up survey (kept: the same question is answered once). */
    private function synth(array $args, string $ext): string
    {
        $key = implode(' ', $args);
        if (! isset($this->answers[$key])) {
            $out = MapData::root().'/synth_'.md5($key).'.'.$ext;
            File::ensureDirectoryExists(dirname($out));
            (new Process(array_merge([(string) config('engines.python.bin'), base_path('tests/fixtures/maps/cuzk/synth.py')], $args, [$out])))->mustRun();
            $this->answers[$key] = (string) file_get_contents($out);
        }

        return $this->answers[$key];
    }

    /**
     * The survey's services. `$points`: where the register's buildings of the municipality stand (metres east and
     * north of the point); null = the municipality is not found.
     *
     * @param  list<array{0: float, 1: float}>|null  $points
     */
    private function fakeSurvey(?array $points = null): void
    {
        $this->points = $points;
        if ($this->faked) {
            return;                                         // one answerer for the whole test: it reads what is set now
        }
        $this->faked = true;
        $k = 1 / cos(deg2rad(self::PLACE['lat']));
        $x0 = self::EARTH * deg2rad(self::PLACE['lon']);
        $y0 = self::EARTH * log(tan(M_PI / 4 + deg2rad(self::PLACE['lat']) / 2));
        $names = [3 => 'ruian', 99 => 'buildings', 105 => 'sheds', 79 => 'road_79', 80 => 'road_80', 84 => 'road_84', 83 => 'road_83', 93 => 'streams', 132 => 'water'];
        Http::fake(['ags.cuzk.cz/*' => function ($request) use ($k, $x0, $y0, $names) {
            $points = $this->points;
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (str_contains($url, '/ImageServer/')) {
                return Http::response($this->synth([str_contains($url, '/dmp/') ? 'dmp' : 'dmr', (string) $q['bbox'], (string) $q['size']], 'tif'), 200, ['Content-Type' => 'image/tiff']);
            }
            if (str_contains($url, 'arcgis1')) {
                // the aerial photograph: a plain green picture of the size asked for
                [$w, $h] = array_map('intval', explode(',', (string) $q['size']));
                $im = imagecreatetruecolor($w, $h);
                imagefill($im, 0, 0, imagecolorallocate($im, 104, 138, 88));
                ob_start();
                imagejpeg($im, null, 80);

                return Http::response((string) ob_get_clean(), 200, ['Content-Type' => 'image/jpeg']);
            }
            preg_match('~MapServer/(\d+)/~', $url, $m);
            $layer = (int) ($m[1] ?? 0);
            if ($layer === 12) {
                $ring = [[$x0 - 2000, $y0 - 2000], [$x0 + 2000, $y0 - 2000], [$x0 + 2000, $y0 + 2000], [$x0 - 2000, $y0 + 2000], [$x0 - 2000, $y0 - 2000]];

                return Http::response((string) json_encode(['features' => $points === null ? [] : [['attributes' => ['kod' => 4242, 'nazev' => 'Zkouškov'], 'geometry' => ['rings' => [$ring]]]]]), 200);
            }
            if ($layer === 2) {
                return Http::response((string) json_encode(['features' => array_map(fn (array $p) => ['geometry' => ['x' => $x0 + $p[0] * $k, 'y' => $y0 + $p[1] * $k]], (array) $points)]), 200);
            }

            return Http::response($this->synth(['layer', $names[$layer] ?? 'none'], 'json'), 200, ['Content-Type' => 'application/geo+json']);
        }]);
    }

    /** Buildings in a row from west to east, `$step` metres apart. */
    private static function row(float $from, float $to, float $step, float $y = 0.0): array
    {
        $out = [];
        for ($x = $from; $x <= $to; $x += $step) {
            $out[] = [$x, $y + (count($out) % 3) * 8.0];
        }

        return $out;
    }

    /**
     * The outline of a tile's solid on one of its sides, from above: the height at every 0.05 mm along the side (the
     * triangles' edges that lie in the side's plane, the highest one at each place).
     *
     * @return array<int, float>
     */
    private static function edge(string $stl, int $axis, float $at): array
    {
        $raw = (string) file_get_contents($stl);
        $n = unpack('V', substr($raw, 80, 4))[1];
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $v = unpack('g9', substr($raw, 84 + $i * 50 + 12, 36));
            $on = [];
            for ($k = 0; $k < 3; $k++) {
                if (abs($v[$k * 3 + 1 + $axis] - $at) < 0.002) {
                    $on[] = [$v[$k * 3 + 1 + (1 - $axis)], $v[$k * 3 + 3]];
                }
            }
            for ($a = 0; $a < count($on); $a++) {
                [$y0, $z0] = $on[$a];
                [$y1, $z1] = $on[($a + 1) % count($on)];
                if (count($on) < 2 || abs($y1 - $y0) < 1e-6) {
                    continue;
                }
                if ($y0 > $y1) {
                    [$y0, $z0, $y1, $z1] = [$y1, $z1, $y0, $z0];
                }
                for ($j = (int) ceil($y0 / 0.05 - 0.5); ($j + 0.5) * 0.05 <= $y1; $j++) {
                    $z = $z0 + ($z1 - $z0) * (($j + 0.5) * 0.05 - $y0) / ($y1 - $y0);
                    $out[$j] = max($out[$j] ?? 0.0, $z);
                }
            }
        }

        return $out;
    }

    public function test_the_grid_the_names_of_the_tiles_and_one_scale_for_all(): void
    {
        // a tile of 150 m (300 measured points) on a 180 mm plate: 600 cells of 0.3 mm, a rim of 40 points = 80 cells
        $grid = MapVillage::grid(300, 180);
        $this->assertSame([600, 40, 80], [$grid['cells'], $grid['halo_px'], $grid['halo_cells']]);
        $this->assertSame(0, ($grid['halo_px'] * MapVillage::LIGHT_CELLS) % 300, 'the rim is whole cells in the light build too');
        $this->assertSame(['A1', 'B3', 'D2'], [MapVillage::label(0, 0), MapVillage::label(2, 1), MapVillage::label(1, 3)]);

        $plan = app(MapVillage::class)->plan(MapBuilder::clean(['area' => 'rect', 'cols' => '3', 'rows' => '2'] + self::PLACE));
        $this->assertSame([3, 2, 6], [$plan['cols'], $plan['rows'], count($plan['tiles'])]);
        $this->assertSame(['A1', 'B1', 'C1', 'A2', 'B2', 'C2'], array_column($plan['tiles'], 'label'));
        $this->assertSame(['x' => 540, 'y' => 360], ['x' => (int) $plan['assembled']['x'], 'y' => (int) $plan['assembled']['y']]);
        // one way to say the scale, the same the single window uses: 150 m on 180 mm
        $this->assertSame(MapBuilder::scaleOf(150, 180), $plan['scale']);
        $this->assertSame('1 : 830', $plan['scale']);
        // neighbours share their edge exactly, and the corner lies on a whole measured point
        [$a, $b] = [$plan['tiles'][0]['box'], $plan['tiles'][1]['box']];
        $this->assertSame($a[2], $b[0]);
        $px = 0.5 / cos(deg2rad(self::PLACE['lat']));
        $this->assertEqualsWithDelta(0.0, fmod($a[0] / $px + 0.5, 1.0) - 0.5, 1e-6);

        // a single window is no composition; a city never is
        $this->assertFalse(MapVillage::isComposition(MapBuilder::clean(self::PLACE)));
        $this->assertFalse(MapVillage::isComposition(MapBuilder::clean(['type' => 'city', 'area' => 'village'] + self::PLACE)));
    }

    public function test_a_village_is_the_houses_round_the_point_and_has_a_cap(): void
    {
        // a village 200 m long: two tiles of 150 m, both with houses
        $this->fakeSurvey(self::row(-100, 100, 8));
        $plan = app(MapVillage::class)->plan(MapBuilder::clean(['area' => 'village'] + self::PLACE));
        $this->assertSame(['Zkouškov', 2, 1, ['A1', 'B1']], [$plan['name'], $plan['cols'], $plan['rows'], array_column($plan['tiles'], 'label')]);
        $this->assertSame(26, array_sum(array_column($plan['tiles'], 'buildings')));

        // the page's picture: the aerial photograph with the tiles, and what the composition will be
        $r = $this->post('/api/tools/map/preview', ['params' => ['area' => 'village'] + self::PLACE])->assertOk();
        $this->assertSame('image/jpeg', $r->headers->get('Content-Type'));
        $meta = json_decode((string) $r->headers->get('X-Map-Meta'), true);
        $this->assertSame([2, 2, 1, '1 : 830', 'Zkouškov'], [$meta['tiles'], $meta['cols'], $meta['rows'], $meta['scale'], rawurldecode($meta['village'])]);
        $this->assertSame(360, (int) $meta['assembled']['x']);

        // a farm far from the village does not make a tile of its own
        File::deleteDirectory(MapData::root());
        $this->fakeSurvey(array_merge(self::row(-100, 100, 8), [[900.0, 900.0], [910.0, 900.0]]));
        $this->assertCount(2, app(MapVillage::class)->plan(MapBuilder::clean(['area' => 'village'] + self::PLACE))['tiles']);

        // a town of 6 × 6 tiles is over the cap: said in words, nothing is built
        File::deleteDirectory(MapData::root());
        $town = [];
        for ($i = 0; $i < 6; $i++) {
            $town = array_merge($town, self::row(-400, 400, 20, -400 + $i * 150.0));
        }
        $this->fakeSurvey($town);
        $this->postJson('/api/tools/map/preview', ['params' => ['area' => 'village'] + self::PLACE])->assertStatus(422)->assertJsonPath('error', 'too_many_tiles');

        // no municipality at the point (or outside Czechia): no village
        File::deleteDirectory(MapData::root());
        $this->fakeSurvey(null);
        $this->postJson('/api/tools/map/preview', ['params' => ['area' => 'village'] + self::PLACE])->assertStatus(422)->assertJsonPath('error', 'no_village');
        $this->postJson('/api/tools/map/preview', ['params' => ['area' => 'village', 'lat' => 48.2082, 'lon' => 16.3738] + self::PLACE])->assertStatus(422)->assertJsonPath('error', 'no_village');
    }

    public function test_the_admin_cuts_a_village_by_a_scale_takes_every_house_and_picks_the_tiles(): void
    {
        // a village 200 m long and one house 250 m further (within the group's reach by a chain of single houses)
        $this->fakeSurvey(array_merge(self::row(-100, 100, 8), [[190.0, 0.0], [280.0, 0.0], [370.0, 0.0]]));
        $ask = ['area' => 'village', 'scale' => '500'] + self::PLACE;
        $clean = MapBuilder::clean($ask);
        $this->assertSame(['90', 180], [$clean['side'], $clean['size']]);
        $this->assertSame($clean, MapBuilder::clean($clean), 'cleaned twice it stays the same');
        $this->assertSame('150', MapBuilder::clean(['scale' => '500'] + self::PLACE)['side'], 'one window has no scale of tiles');

        // a scale typed in: hundreds inside the range, whole metres on every plate; a rectangle as large as 9 x 9
        $this->assertSame(['side', '300', '1500', '3000'], array_map(fn ($s) => MapBuilder::clean(['scale' => $s] + $ask)['scale'], ['side', '20', '1480', '99999']));
        $this->assertSame(['270', '375'], [MapBuilder::clean(['scale' => '1500'] + $ask)['side'], MapBuilder::clean(['scale' => '1500', 'plate' => '250'] + $ask)['side']]);
        $rect = app(MapVillage::class)->plan(MapBuilder::clean(['area' => 'rect', 'cols' => '9', 'rows' => '3', 'scale' => '2000'] + $ask), MapVillage::MAX_TILES_ADMIN);
        $this->assertSame([27, 360, '1 : 2 000', 1620], [count($rect['tiles']), $rect['tile_m'], str_replace("\u{00A0}", ' ', $rect['scale']), (int) $rect['assembled']['x']]);
        $this->postJson('/api/tools/map/preview', ['params' => ['scale' => '1:500'] + $ask])->assertStatus(422);

        $village = app(MapVillage::class);
        $dense = $village->plan($clean);
        $all = $village->plan(MapBuilder::clean(['edge' => 'all'] + $ask));
        $this->assertSame(['1 : 500', 90], [$all['scale'], $all['tile_m']]);
        $this->assertSame(29, array_sum(array_column($all['tiles'], 'buildings')), 'every house has its tile');
        $this->assertLessThan(count($all['tiles']), count($dense['tiles']));

        // the tiles picked by hand keep their names and their places in the grid
        $names = array_column($all['tiles'], 'label');
        $two = $village->plan(MapBuilder::clean(['edge' => 'all', 'pick' => array_slice($names, 1, 2)] + $ask));
        $this->assertSame(array_slice($names, 1, 2), array_column($two['tiles'], 'label'));
        $this->assertSame(array_slice($all['tiles'], 1, 2), $two['tiles']);
        $this->assertSame([$all['cols'], 360], [$two['cols'], (int) $two['assembled']['x']]);
        $this->postJson('/api/tools/map/preview', ['params' => ['pick' => ['../x']] + $ask])->assertStatus(422);

        // 36 tiles: too many for a visitor, not for the admin
        File::deleteDirectory(MapData::root());
        $town = [];
        for ($i = 0; $i < 6; $i++) {
            $town = array_merge($town, self::row(-400, 400, 20, -400 + $i * 150.0));
        }
        $this->fakeSurvey($town);
        $big = ['params' => ['area' => 'village', 'edge' => 'all'] + self::PLACE];
        $this->actingAs($this->user)->postJson('/api/tools/map/preview', $big)->assertStatus(422)->assertJsonPath('error', 'too_many_tiles');
        $this->get('/tools/map')->assertOk()->assertDontSee('data-choice="scale"', false);
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $meta = json_decode((string) $this->actingAs($admin)->post('/api/tools/map/preview', $big)->assertOk()->headers->get('X-Map-Meta'), true);
        $this->assertGreaterThan(MapVillage::MAX_TILES, $meta['tiles']);
        $this->assertCount($meta['tiles'], $meta['labels']);
        $this->get('/tools/map')->assertOk()->assertSee('data-choice="scale"', false)->assertSee('map-pick-all', false);
    }

    public function test_a_composition_goes_on_in_a_new_job_when_its_time_is_up(): void
    {
        $this->needsPython();
        config(['maps.chunk_seconds' => 1]);
        $this->fakeSurvey(self::row(-100, 100, 8));
        Queue::fake([BuildMap::class]);
        $uuid = $this->actingAs($this->user)->postJson('/api/tools/map', ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '1'] + self::PLACE])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $jobs = 0;
        while ($file->refresh()->status === ModelFile::STATUS_UPLOADED && $jobs < 12) {
            (new BuildMap($file->id))->handle(app(MapBuilder::class));
            $jobs++;
        }
        $this->assertSame(ModelFile::STATUS_READY, $file->status, (string) $file->error);
        $this->assertGreaterThan(1, $jobs);
        $this->assertCount(2, MapVillage::tilesOf($file));
        $this->assertSame(2, ModelFile::where('original_name', 'like', 'map-%-180.stl')->where('id', '!=', $file->id)->count(), 'no tile is made twice');
        $this->assertDirectoryDoesNotExist(dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path)).'/tiles');
    }

    public function test_two_tiles_meet_on_their_edge_and_are_one_order_with_the_tiles_as_its_pieces(): void
    {
        $this->needsPython();
        $this->fakeSurvey();
        RateLimiter::clear('map:u'.$this->user->id);
        $r = $this->actingAs($this->user)->postJson('/api/tools/map', ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '1'] + self::PLACE])->assertCreated();
        $parent = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $info = $this->actingAs($this->user)->getJson('/api/files/'.$parent->uuid)->assertOk()->json('file');
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $parent->tool_params['notes'];
        $this->assertSame(['measured', 2, 1, 180, '1 : 830'], [$notes['method'], $notes['cols'], $notes['rows'], (int) $notes['tile_mm'], $notes['scale']]);
        $this->assertSame(['A1', 'B1'], array_column($notes['tiles'], 'label'));
        $this->assertSame(['x' => 360, 'y' => 180], ['x' => (int) $notes['assembled']['x'], 'y' => (int) $notes['assembled']['y']]);
        $this->assertNotEmpty($notes['groups'], 'the picture of the whole composition is painted by what it shows');
        $this->assertNotEmpty($info['map']['quote_url']);
        $this->assertNotEmpty($info['map']['order_url']);

        // every tile is a file of its own: one closed solid of the plate's size, on the common zero
        $tiles = MapVillage::tilesOf($parent);
        $this->assertCount(2, $tiles);
        $paths = [];
        foreach ($tiles as $i => $t) {
            $f = $t['file'];
            $this->assertTrue($f->isReady(), $t['label']);
            $this->assertSame([$parent->uuid, $t['label'], 'tile'], [$f->tool_params['village'], $f->tool_params['tile'], $f->tool_params['area']]);
            $this->assertEqualsWithDelta(180.0, (float) $f->bbox['x'], 0.02);
            $this->assertEqualsWithDelta(180.0, (float) $f->bbox['y'], 0.02);
            $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $f->tool_params['notes']['mesh']);
            $this->assertSame($notes['zero_m'], $f->tool_params['notes']['tile']['zero_m'], 'one zero height for all the tiles');
            $this->assertTrue($notes['tiles'][$i]['closed']);
            $paths[] = Storage::disk(ModelFile::DISK)->path($f->storage_path);
        }
        // the two houses across the line are built as they were measured, the same in both tiles
        $this->assertGreaterThanOrEqual(2, $tiles[0]['file']->tool_params['notes']['roofs']['as_measured'] ?? 0);
        $this->assertGreaterThanOrEqual(2, $tiles[1]['file']->tool_params['notes']['roofs']['as_measured'] ?? 0);

        // the shared edge: the east side of A1 and the west side of B1 are the same line, ground, houses and the tree on it
        $east = self::edge($paths[0], 0, 180.0);
        $west = self::edge($paths[1], 0, 0.0);
        $both = array_intersect_key($east, $west);
        $this->assertGreaterThan(3500, count($both), 'the whole edge of 180 mm, a point every 0.05 mm');
        $worst = 0.0;
        foreach ($both as $y => $z) {
            $worst = max($worst, abs($z - $west[$y]));
        }
        $this->assertLessThan(0.02, $worst, 'neighbours agree along their edge (mm)');
        $this->assertGreaterThan(min($east) + 3.0, max($east), 'a house and a tree stand on the edge');
        // the composition's file knows its tiles as pieces (as a giant statue knows its parts): a file a tile, named
        // tile_NN, with the tile's mark
        $parent->refresh();
        $this->assertTrue(MapVillage::isCompositionFile($parent));
        $this->assertFalse(MapVillage::isCompositionFile($tiles[0]['file']));
        $this->assertSame(['tile_01', 'tile_02'], $parent->tool_params['parts']);
        $this->assertSame(['A1', 'B1'], array_column($parent->tool_params['pieces'], 'label'));
        foreach ($parent->tool_params['pieces'] as $i => $piece) {
            $path = Storage::disk(ModelFile::DISK)->path(dirname($parent->storage_path).'/parts/'.$piece['name'].'.stl');
            $this->assertFileExists($path);
            $this->assertSame(filesize($paths[$i]), filesize($path), 'the very solid of the tile');
            $this->assertGreaterThan(0, $piece['volume_mm3']);
            // what the time of the tile is estimated from: the outlines of its layers, counted by the builder (section 13)
            $this->assertGreaterThan(1.0, $piece['print']['wall_m']);
            $this->assertGreaterThan(10, $piece['print']['layers']);
        }
        $this->assertTrue(OrderService::inPieces($parent));

        // the price: ONE price for the whole composition before any slice: the tiles' minutes and grams, half as long
        // again (a map's estimate), sparse inside and without supports
        $quote = $this->actingAs($this->user)->postJson($info['map']['quote_url'])->assertOk()->json('quote');
        $this->assertSame(2, $quote['count']);
        $this->assertSame(['A1', 'B1'], array_column($quote['tiles'], 'label'));
        $this->assertGreaterThan(0, $quote['total']);
        $this->assertGreaterThan(0, $quote['grams']);
        $this->assertEqualsWithDelta(array_sum(array_column($quote['tiles'], 'grams')), $quote['grams'], 1.0);
        $this->assertGreaterThanOrEqual(1, $quote['days']);

        // the order: ONE order for the composition; the customer is sent to it
        $made = $this->actingAs($this->user)->postJson($info['map']['order_url'])->assertCreated()->json();
        $this->assertSame(2, $made['order']['tiles']);
        $orders = FarmOrder::where('user_id', $this->user->id)->orderBy('id')->get();
        $this->assertCount(1, $orders);
        $order = $orders[0];
        $this->assertStringEndsWith('/'.$order->token, $made['order']['url']);
        $this->assertSame([$parent->id, true, 'low', 'off', 1], [$order->model_file_id, $order->isGiant(), $order->strength, $order->supports, (int) $order->copies]);
        $this->assertStringContainsString('2 × 1', (string) $order->note);
        $this->assertFalse(GiantMap::has($order), 'the assembly plan of a statue cut in pieces is not for a map of tiles');
        $this->assertSame(['tile_01', 'tile_02'], array_column((array) $order->part_plates, 'part'));
        $this->assertNull($order->price['giant']['deposit'] ?? null, 'a map is paid whole, no deposit');
        $this->assertSame(2, $order->price['giant']['parts']);
        $this->assertEqualsWithDelta($quote['total'], (float) $order->price_total, 0.01, 'the price shown is the price ordered');

        // the order page tells ONE story for a composition: the operator confirms first, then the tiles print, sent when
        // the last tile is done; nothing about a print that starts by itself or leaves on the day "the print" ends
        $this->assertStringContainsString('2 díly', (string) $order->note);
        $page = $this->actingAs($this->user)->get('/farm/orders/'.$order->token)->assertOk()->getContent();
        foreach (['farm.map_order.price_final', 'farm.map_order.tl_dispatch', 'farm.map_order.step_order_hint', 'farm.map_order.fixed_reason'] as $key) {
            $this->assertStringContainsString(e(__($key)), $page, $key);
        }
        foreach (['farm.order.price_final', 'farm.order.tl.dispatch', 'farm.order.step_order_hint', 'farm.order.pay'] as $key) {
            $this->assertStringNotContainsString(e(__($key)), $page, $key);
        }
        $this->assertStringNotContainsString('data-group="strength"', $page);
        $this->assertStringNotContainsString('data-group="supports"', $page);
        $this->assertStringContainsString('id="farm-giant-fold"', $page, 'the grid of the tiles is folded, the model keeps its height');
        // … and whatever the page sends, the strength and the supports of a map stay
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'high', 'unit' => 'mm', 'supports' => 'auto', 'settings' => ['infill' => 60]])->assertOk();
        $order->refresh();
        $this->assertSame(['low', 'off', null], [$order->strength, $order->supports, $order->print_settings['infill'] ?? null]);

        // when the farm starts it, the tiles become its child orders, one a tile, each sliced on its own
        app(GiantPrints::class)->start($order);
        $pieces = $order->pieces()->orderBy('piece')->get();
        $this->assertCount(2, $pieces);
        $this->assertSame(['tile_01', 'tile_02'], $pieces->map(fn ($p) => $p->piecePart())->all());
        $this->assertSame([$order->number.'-01', $order->number.'-02'], $pieces->pluck('number')->all());
        $this->assertSame(['low', 'off'], [$pieces[0]->strength, $pieces[0]->supports]);
        $this->assertSame(1, FarmOrder::where('user_id', $this->user->id)->count(), 'the customer still sees one order');

        // a tile is no composition
        $this->actingAs($this->user)->postJson('/api/tools/map/'.$tiles[0]['file']->uuid.'/tiles/quote')->assertStatus(404);
    }

    public function test_the_admin_orders_the_tiles_in_their_colours_from_the_same_spools(): void
    {
        $this->needsPython();
        $this->fakeSurvey();
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        // the tool changer with the eight spools of the map
        $pla = FarmColor::firstOrFail()->farm_material_id;
        [$agent] = FarmAgent::issue('test agent');
        $indx = FarmPrinter::create(['name' => 'Core One INDX', 'code' => 'C1', 'model' => 'Prusa CORE One+ INDX', 'key' => 'core-one-01', 'mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id,
            'enabled' => true, 'bed_x' => 250, 'bed_y' => 220, 'bed_z' => 270, 'nozzle_mm' => 0.4, 'machine_profile' => 'machine_coreone_indx8t.json', 'process_profiles' => ['standard' => 'process_standard_coreone_indx8t.json'],
            'time_factor' => 1, 'weight_factor' => 1, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'bed_clear' => true]);
        foreach (['#8a8d91', '#2f4c9a', '#c3202e', '#d6c8ae', '#c3d2a4', '#2f3133', '#f1ead6', '#4c5631'] as $i => $hex) {
            $c = FarmColor::create(['farm_material_id' => $pla, 'name' => 'Mapa '.$i, 'hex' => $hex, 'enabled' => true]);
            $indx->slots()->create(['slot' => $i, 'farm_color_id' => $c->id, 'remaining_g' => 900, 'enabled' => true]);
        }
        $uuid = $this->actingAs($admin)->postJson('/api/tools/map', ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '1'] + self::PLACE])->assertCreated()->json('file.uuid');
        $url = '/api/tools/map/'.$uuid.'/tiles/colours';

        // the admin's alone; an order a tile, the same ones when asked again
        $this->assertContains($this->actingAs($this->user)->postJson($url)->status(), [403, 404]);
        $this->actingAs($admin)->postJson($url)->assertStatus(202)->assertJsonPath('of', 2);      // the colour files are made in the queue first
        // the tool changer out of reach: refused in words, never made on another machine in one colour
        $indx->forceFill(['last_seen_at' => now()->subDay()])->save();
        $this->actingAs($admin)->postJson($url, ['wait' => true])->assertStatus(422)->assertJsonPath('error', 'no_tool_changer');
        $this->assertSame(0, FarmOrder::count());
        $indx->forceFill(['last_seen_at' => now()])->save();
        $made = $this->actingAs($admin)->postJson($url, ['wait' => true])->assertCreated()->json();
        $this->assertSame(['A1', 'B1'], array_column($made['orders'], 'label'));
        $this->assertSame($made, $this->actingAs($admin)->postJson($url, ['wait' => true])->assertCreated()->json());
        $orders = FarmOrder::orderBy('id')->get();
        $this->assertCount(2, $orders);
        $spools = fn (FarmOrder $o): array => collect($o->partPlates())->mapWithKeys(fn ($p) => [PaintedColors::partHex($o->modelFile, $p['part']) => (int) $p['slot_id']])->sortKeys()->all();
        foreach ($orders as $o) {
            $this->assertSame([$indx->id, true, FarmOrder::STATUS_AWAITING_CHOICES], [(int) $o->farm_printer_id, $o->isByParts(), $o->status]);
        }
        $common = array_intersect_key($spools($orders[0]), $spools($orders[1]));
        $this->assertGreaterThanOrEqual(3, count($common));
        $this->assertSame($common, array_intersect_key($spools($orders[1]), $common), 'one colour of the design is one spool on every tile');
        $this->actingAs($admin)->get('/farm/orders/'.$orders[0]->token)->assertOk()->assertSee('farm-map-tiles', false)->assertSee($orders[1]->token);

        // the first tile paid with another spool for its first colour: the waiting tile takes it over
        $plates = $orders[0]->partPlates();
        $wanted = array_map('intval', array_column($plates, 'slot_id', 'part'));
        $first = (string) $plates[0]['part'];
        $other = (int) $indx->slots()->whereNotIn('id', array_values($wanted))->value('id');
        $this->assertGreaterThan(0, $other);
        $wanted[$first] = $other;
        app(Wallet::class)->adjust($admin->fresh(), 5000, 'test', $admin->id);
        app(FarmSettings::class)->set('delivery_modes', [Shipping::PICKUP]);
        Queue::fake();
        app(OrderFlow::class)->pay($orders[0]->fresh(), FarmPrinterSlot::findOrFail($other), Shipping::PICKUP, null, true, '127.0.0.1', partSlotIds: $wanted);
        [$paid, $waits] = [$orders[0]->fresh(), $orders[1]->fresh()];
        $hex = PaintedColors::partHex($paid->modelFile, $first);
        $this->assertNotNull($paid->paid_at);
        $this->assertNull($waits->paid_at);
        $this->assertSame([$other, $other], [$spools($paid)[$hex], $spools($waits)[$hex]]);
        $common = array_intersect_key($spools($paid), $spools($waits));
        $this->assertSame($common, array_intersect_key($spools($waits), $common));
        // … and the button goes on with the tile that is not paid
        $this->assertStringEndsWith($waits->token, $this->actingAs($admin)->postJson($url, ['wait' => true])->assertCreated()->json('url'));
    }

    public function test_a_composition_outside_the_survey_is_refused_in_words(): void
    {
        $this->fakeSurvey();
        RateLimiter::clear('map:u'.$this->user->id);
        $r = $this->actingAs($this->user)->postJson('/api/tools/map', ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '1', 'lat' => 48.2082, 'lon' => 16.3738] + self::PLACE])->assertCreated();
        $info = $this->actingAs($this->user)->getJson('/api/files/'.$r->json('file.uuid'))->assertOk()->json('file');
        $this->assertSame('failed', $info['status']);
    }

    /** The switch (config maps.compositions, off by default): no choice of tiles on the page, no promise of them in its texts, the API refuses. */
    public function test_maps_of_tiles_are_not_offered_while_the_switch_is_off(): void
    {
        $this->assertFalse((bool) (require config_path('maps.php'))['compositions'], 'off unless MAP_COMPOSITIONS says otherwise');
        $words = ['cs' => 'z dílů', 'en' => 'tiles', 'es' => 'piezas'];
        $said = function (string $locale): array {
            app()->setLocale($locale);

            return [json_encode(ToolSeo::texts('map', $locale), JSON_UNESCAPED_UNICODE), json_encode([LandingPage::order('map'), LandingPage::who('map')], JSON_UNESCAPED_UNICODE)];
        };

        // on: the page offers the three extents and its texts speak of tiles
        $html = $this->get('/tools/map')->assertOk()->getContent();
        foreach (['window', 'village', 'rect'] as $area) {
            $this->assertStringContainsString('data-choice="area" value="'.$area.'"', $html);
        }
        $this->assertStringContainsString(e(__('map.lead')), $html);
        foreach ($words as $locale => $word) {
            [$seo, $landing] = $said($locale);
            $this->assertStringContainsString($word, $seo, $locale);
            $this->assertStringContainsString($word, $landing, $locale);
            $this->assertCount(4, ToolSeo::texts('map', $locale)['steps'], $locale);
            $this->assertCount(7, ToolSeo::texts('map', $locale)['faq'], $locale);
        }
        app()->setLocale('cs');

        config(['maps.compositions' => false]);
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $locale => $prefix) {
            $html = $this->get($prefix.'/tools/map')->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, 'data-choice="area"'), "$locale: the one window, kept for the form");
            $this->assertStringContainsString('data-choice="area" value="window"', $html);
            foreach (['map.o.area.village', 'map.o.area.rect', 'map.o.area.window.hint', 'map.c.area', 'map.lead', 'map.more'] as $key) {
                $this->assertStringNotContainsString('>'.e(__($key, [], $locale)).'<', $html, "$locale $key");
            }
            $this->assertStringContainsString(e(__('map.lead.window', [], $locale)), $html);
            $this->assertStringNotContainsString($words[$locale], __('map.lead.window', [], $locale).__('map.more.window', [], $locale));
            [$seo, $landing] = $said($locale);
            $this->assertStringNotContainsString($words[$locale], $seo, $locale);
            $this->assertStringNotContainsString($words[$locale], $landing, $locale);
            // the texts under the tool as the page prints them (the steps, the questions, who it is for)
            foreach (array_merge(array_column(ToolSeo::texts('map', $locale)['steps'], 'name'), array_column(ToolSeo::texts('map', $locale)['faq'], 'q'), array_column(LandingPage::who('map'), 't')) as $line) {
                $this->assertStringContainsString(e($line), $html, $locale);
            }
            $this->assertCount(3, ToolSeo::texts('map', $locale)['steps'], $locale);
            $this->assertCount(6, ToolSeo::texts('map', $locale)['faq'], $locale);
            $this->assertCount(2, ToolSeo::texts('map', $locale)['intro'], $locale);
            $this->assertCount(3, LandingPage::who('map'), $locale);
            foreach (ToolSeo::texts('map', $locale)['intro'] as $paragraph) {
                $this->assertIsString($paragraph);
            }
        }
        app()->setLocale('cs');

        // the API: a composition is refused and nothing is made of it; one window goes on as before
        Queue::fake();
        RateLimiter::clear('map:u'.$this->user->id);
        $tiles = ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '1'] + self::PLACE];
        $this->actingAs($this->user)->postJson('/api/tools/map/preview', $tiles)->assertStatus(404);
        $this->actingAs($this->user)->postJson('/api/tools/map', $tiles)->assertStatus(404);
        $this->actingAs($this->user)->postJson('/api/tools/map', ['params' => ['area' => 'village'] + self::PLACE])->assertStatus(404);
        $this->assertSame(0, ModelFile::count());
        $this->actingAs($this->user)->postJson('/api/tools/map', ['params' => self::PLACE])->assertCreated();
        Queue::assertPushed(BuildMap::class, 1);

        // a composition made while the switch was on: its price and its order are closed too
        $file = ModelFile::firstOrFail();
        $this->actingAs($this->user)->postJson('/api/tools/map/'.$file->uuid.'/tiles/quote')->assertStatus(404);
        $this->actingAs($this->user)->postJson('/api/tools/map/'.$file->uuid.'/tiles/order')->assertStatus(404);
        $this->assertSame(0, FarmOrder::count());

        // the admin keeps the choice of the three extents on the page while the switch is off (11 Dec 2026)
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $html = $this->actingAs($admin)->get('/tools/map')->assertOk()->getContent();
        foreach (['window', 'village', 'rect'] as $area) {
            $this->assertStringContainsString('data-choice="area" value="'.$area.'"', $html);
        }
    }
}
