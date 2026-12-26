<?php

namespace Tests\Feature;

use App\Domain\Farm\ModelValidator;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\PreSliceQuote;
use App\Domain\Files\PaintedColors;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\MapCuzk;
use App\Domain\Tools\MapData;
use App\Domain\Tools\MapDataUnavailable;
use App\Domain\Tools\MapMonuments;
use App\Domain\Tools\MapProvider;
use App\Domain\Tools\MapProviders;
use App\Engines\DTO\Dimensions;
use App\Engines\Farm\PythonPrintPreparer;
use App\Engines\Repair\PythonTool;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\CuzkCredit;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A faithful model of a place from the Czech survey's measurements (/tools/map, type "place", docs/W.md section 10):
 * the survey's services are answered from tests/fixtures/maps/cuzk (a real window of 150 m in Útušice, fetched once:
 * heights, the aerial photograph, the outlines), Overpass and Wikidata from texts written here. Nothing touches the
 * network, no generator is called: a monument's model is made by a maker of the test.
 */
class MapMeasuredTest extends TestCase
{
    use RefreshDatabase;

    /** the centre of the fixture's window */
    private const PLACE = ['lat' => 49.677701, 'lon' => 13.391149, 'type' => 'place', 'side' => '150', 'plate' => '180', 'ground' => '1.5'];

    /** a house of the fixture (its cadastre outline's middle): the "church" a monument is laid on */
    private const HOUSE = [49.677782, 13.391476];

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        MapData::$root = storage_path('framework/testing/maps-measured');
        File::deleteDirectory(MapData::$root);
        Http::preventStrayRequests();
        $this->made = 0;
        // the maker of the tests: a plain block with a tower, standing on z = 0 (what mesh_tool.py normalize would hand over)
        MapMonuments::$makeUsing = function (array $landmark, string $dir): ?string {
            $this->made++;
            File::put($dir.'/made.stl', self::block());

            return $dir.'/made.stl';
        };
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

    private static function fixture(string $name): string
    {
        $path = base_path('tests/fixtures/maps/cuzk/'.$name);

        return is_file($path) ? (string) file_get_contents($path) : (string) gzdecode((string) file_get_contents($path.'.gz'));
    }

    /**
     * The services as the fixtures answer them. `$cuzk` false: the survey is down. `$landmarks`: the Overpass answer
     * to the question for landmarks (null = none in the window).
     */
    private function fakeServices(bool $cuzk = true, ?array $landmarks = null, ?string $city = null, array $photos = ['Kostel.jpg' => 'CC BY 4.0'], ?array $land = null, array $files = []): void
    {
        $down = Http::response('<html>503</html>', 503);
        $layer = fn (string $name) => $cuzk ? Http::response(self::fixture($name.'.json'), 200, ['Content-Type' => 'application/geo+json']) : $down;
        Http::fake([
            'ags.cuzk.cz/arcgis2/rest/services/dmp/*' => $cuzk ? Http::response($files['dmp.tif'] ?? self::fixture('dmp.tif'), 200, ['Content-Type' => 'image/tiff']) : $down,
            'ags.cuzk.cz/arcgis2/rest/services/dmr5g/*' => $cuzk ? Http::response($files['dmr.tif'] ?? self::fixture('dmr.tif'), 200, ['Content-Type' => 'image/tiff']) : $down,
            'ags.cuzk.cz/arcgis1/*' => $cuzk ? Http::response($files['orto.jpg'] ?? self::fixture('orto.jpg'), 200, ['Content-Type' => 'image/jpeg']) : $down,
            'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/1/*' => Http::response((string) json_encode(['features' => [
                ['geometry' => ['type' => 'Point', 'coordinates' => [13.391476, 49.677782]], 'properties' => ['adresa' => 'č.ev. 42, 33209 Útušice', 'cislodomovni' => 42, 'psc' => 33209]],
            ]]), 200),
            'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/3/*' => $layer('ruian'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/99/*' => $layer('buildings'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/105/*' => $layer('sheds'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/79/*' => $layer('road_79'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/80/*' => $layer('road_80'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/84/*' => $layer('road_84'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/83/*' => $layer('road_83'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/93/*' => $layer('streams'),
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/132/*' => $layer('water'),
            // what the ground is used for (round 3): arable land as `$land` gives it, nothing else is drawn
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/138/*' => $cuzk ? Http::response((string) json_encode(['type' => 'FeatureCollection', 'features' => $land ?? []]), 200) : $down,
            'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/*' => $cuzk ? Http::response('{"type":"FeatureCollection","features":[]}', 200) : $down,
            'nominatim.openstreetmap.org/*' => Http::response('[]', 200, ['Content-Type' => 'application/json']),
            // Overpass: the question for landmarks (it asks for "wikidata"), else the city of the old method
            'overpass-api.de/*' => fn ($request) => str_contains((string) $request['data'], '"wikidata"')
                ? Http::response((string) json_encode(['elements' => $landmarks ?? []]), 200)
                : Http::response($city ?? (string) file_get_contents(MapBuilder::fixture('mesto')), 200, ['Content-Type' => 'application/json']),
            'overpass.kumi.systems/*' => $down,
            'overpass.openstreetmap.fr/*' => $down,
            // Wikidata: the item's photographs; Wikimedia Commons: whose each is and under which licence (`$photos`: file => licence)
            'www.wikidata.org/*' => Http::response((string) json_encode(['entities' => ['Q4242' => ['claims' => ['P18' => array_map(fn (string $f) => ['mainsnak' => ['datavalue' => ['value' => $f]]], array_keys($photos))],
                'sitelinks' => ['cswiki' => [], 'enwiki' => []]]]]), 200),
            'commons.wikimedia.org/w/api.php*' => Http::response((string) json_encode(['query' => ['pages' => array_map(fn (string $f, string $licence) => ['title' => 'File:'.$f, 'imageinfo' => [[
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:'.$f,
                'extmetadata' => ['Artist' => ['value' => '<a href="//commons.wikimedia.org/wiki/User:Fotograf">Jan Fotograf</a>'], 'LicenseShortName' => ['value' => $licence], 'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/']],
            ]]], array_keys($photos), array_values($photos))]]), 200),
        ]);
    }

    /** The church of the tests as OpenStreetMap would give it: a building with a Wikidata item on the fixture's house. */
    private static function church(): array
    {
        [$lat, $lon] = self::HOUSE;

        return [['type' => 'way', 'id' => 1, 'bounds' => ['minlat' => $lat - 0.0001, 'minlon' => $lon - 0.00012, 'maxlat' => $lat + 0.0001, 'maxlon' => $lon + 0.00012],
            'tags' => ['building' => 'church', 'amenity' => 'place_of_worship', 'name' => 'kostel svaté Zkoušky', 'wikidata' => 'Q4242']]];
    }

    /** A closed block 20 × 10 × 8 mm with a tower 5 × 5 × 20 on one end, as a binary STL standing on z = 0. */
    private static function block(): string
    {
        $box = function (float $x0, float $y0, float $z0, float $x1, float $y1, float $z1): array {
            $v = [[$x0, $y0, $z0], [$x1, $y0, $z0], [$x1, $y1, $z0], [$x0, $y1, $z0], [$x0, $y0, $z1], [$x1, $y0, $z1], [$x1, $y1, $z1], [$x0, $y1, $z1]];
            $f = [[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [1, 2, 6], [1, 6, 5], [2, 3, 7], [2, 7, 6], [3, 0, 4], [3, 4, 7]];

            return array_map(fn ($t) => [$v[$t[0]], $v[$t[1]], $v[$t[2]]], $f);
        };
        // one closed body: the nave, and the tower standing beside it on the same ground, sharing no face
        $tris = array_merge($box(0, 0, 0, 20, 10, 8), $box(-5, 2.5, 0, -0.001, 7.5, 20));
        $out = str_pad('test monument', 80, ' ').pack('V', count($tris));
        foreach ($tris as $t) {
            $out .= pack('g3', 0, 0, 0).pack('g9', ...array_merge(...$t)).pack('v', 0);
        }

        return $out;
    }

    private function make(array $params = []): array
    {
        RateLimiter::clear('map:ip127.0.0.1');
        $r = $this->postJson('/api/tools/map', ['params' => $params + self::PLACE])->assertCreated();
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();

        return [$file, $this->getJson('/api/files/'.$file->uuid)->assertOk()->json('file')];
    }

    public function test_a_place_in_czechia_is_one_closed_solid_in_one_colour_with_a_design_in_the_colours_of_the_place(): void
    {
        $this->needsPython();
        $this->fakeServices();
        [$file, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertSame('measured', $notes['method']);
        $this->assertSame(['x' => 180.0, 'y' => 180.0], ['x' => (float) $info['bbox']['x'], 'y' => (float) $info['bbox']['y']]);
        $this->assertGreaterThanOrEqual(10, $notes['buildings'], 'the houses of the fixture with their measured roofs');
        $this->assertGreaterThan(8, $notes['roofs']['saddle']);
        $this->assertGreaterThan(300, $notes['trees']);
        $this->assertSame('1 : 830', $notes['scale']);

        // one closed body, one colour: nothing changes the filament, the farm's own verdict takes it as it comes
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertSame([], $notes['warnings']);
        $this->assertSame([], $file->tool_params['color_changes']);
        $this->assertFalse($file->tool_params['multi_material']);
        $this->assertSame([], array_values(array_intersect($info['issues'], ['not_watertight', 'open_edges', 'multiple_shells'])));
        $preparer = new PythonPrintPreparer(app(PythonTool::class));
        $bed = new Dimensions(256, 256, 256);
        $out = sys_get_temp_dir().'/mp_map_place_'.uniqid().'.stl';
        $mesh = $preparer->prepare((string) $file->absoluteStlPath(), $out, 1.0, $bed, true);
        @unlink($out);
        $this->assertTrue($mesh->wasWatertight);
        $this->assertFalse($mesh->repaired);
        $this->assertSame([0, 1], [$mesh->openEdges, $mesh->shells]);
        $this->assertSame([], ModelValidator::judge($mesh, $bed, ['min_model_mm' => 5.0, 'bed_margin_mm' => 5.0])['errors']);

        // the design in colours: the parts the place has as runs of the very file, in the palette's order, one after
        // the other, covering every triangle; the ground by what it is, the roofs by their colour in the photograph
        $groups = $notes['groups'];
        $palette = array_keys(MapBuilder::DESIGN);
        $shown = array_column($groups, 'part');
        $this->assertSame(array_values(array_intersect($palette, $shown)), $shown);
        $this->assertNotContains('houses', $shown);
        foreach (['ground', 'roads', 'trees'] as $part) {
            $this->assertContains($part, $shown);
        }
        $this->assertNotEmpty(array_intersect(['roof_red', 'roof_brown', 'roof_dark', 'roof_light'], $shown), 'the houses have roofs of some colour');
        $this->assertSame(array_map(fn (string $p) => MapBuilder::DESIGN[$p], $shown), array_column($groups, 'hex'));
        $this->assertEqualsWithDelta(1.0, array_sum($notes['ground_share']), 0.002);
        $this->assertSame(['field', 'paved', 'ground'], array_keys($notes['ground_share']));
        $this->assertSame($notes['buildings'], array_sum($notes['roof_colours']), 'every house has one roof colour');
        $this->assertSame(['cuzk', 0.0], [$notes['provider'], (float) $notes['no_data']]);
        $at = 0;
        foreach ($groups as $g) {
            $this->assertSame($at, $g['from']);
            $this->assertGreaterThan($g['from'], $g['to']);
            $at = $g['to'];
        }
        $stl = Storage::disk('models')->path($file->storage_path);
        $this->assertSame($at, unpack('V', (string) file_get_contents($stl, false, null, 80, 4))[1], 'the runs cover the file');
        $this->assertSame(84 + 50 * $at, filesize($stl), 'a binary STL');
        $this->assertStringContainsString('CUZK', (string) file_get_contents($stl, false, null, 0, 80));
        // light: the squares of flat ground saved more than half of what the same grid costs cell by cell
        $this->assertLessThan(0.5 * $notes['light']['cell_by_cell'], $at);

        // what the page gets: the runs, the address of the painted solid and of the colour project
        $this->assertSame('measured', $info['map']['method']);
        $this->assertSame($groups, $info['map']['groups']);
        $this->assertSame($shown, array_column($info['map']['groups'], 'part'));
        $design = $this->get($info['map']['design_url'])->assertOk();
        $this->assertSame(filesize($stl), (int) $design->headers->get('X-Mesh-Bytes'));
        $project = $this->get($info['map']['project_url'])->assertOk();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($project->baseResponse->getFile()->getPathname()));
        $settings = (string) $zip->getFromName('Metadata/model_settings.config');
        // a body a colour class, each with its own filament in the palette's colour
        preg_match_all('~<part id="\d+" subtype="normal_part"><metadata key="name" value="([a-z_]+)"/><metadata key="extruder" value="(\d+)"/>~', $settings, $m);
        $bodies = $m[1];
        $this->assertSame(range(1, count($bodies)), array_map('intval', $m[2]));
        $this->assertSame([], array_values(array_diff($bodies, $palette)));
        $this->assertSame(count($bodies), count(array_unique($bodies)));
        $this->assertEqualsCanonicalizing($shown, $bodies, 'the bodies of the project are the colours of the picture');
        $this->assertSame(array_map(fn (string $p) => strtoupper(MapBuilder::DESIGN[$p]), $bodies), array_map('strtoupper', json_decode((string) $zip->getFromName('Metadata/project_settings.config'), true)['filament_colour']));
        $this->assertStringContainsString('© ČÚZK', (string) $zip->getFromName('3D/3dmodel.model'));
        $zip->close();

        // how it is printed and priced: sparse inside, no supports, and the estimate before the slice half as long again
        $this->assertTrue(MapBuilder::isMeasured($file));
        $this->assertSame(['strength' => 'low', 'supports' => 'off'], MapBuilder::PRINT);

        // monuments off: nobody was asked for landmarks, no model was made
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'overpass') || str_contains($request->url(), 'wikidata'));
        $this->assertSame(0, $this->made);
        // the survey was asked politely: our name, pictures of the window only
        Http::assertSent(fn ($request) => str_contains($request->url(), 'arcgis2/rest/services/dmp/ImageServer/exportImage') && $request->hasHeader('User-Agent', MapData::USER_AGENT) && str_contains(urldecode($request->url()), 'size=300,300'));

        // the same window again: everything from the disk
        $before = count(Http::recorded());
        [, $again] = $this->make(['monuments' => false, 'ground' => '2']);
        $this->assertSame('ready', $again['status']);
        $this->assertSame($before, count(Http::recorded()));
    }

    /**
     * "Pokračovat" on a measured map led to a one-colour order only (Roman, 6 Dec 2026). The map's colour project now goes as
     * a painted file of its own (MapColours) that prints in colour on the tool changer alone: the Core One INDX, never the
     * Kobra X with its ACE that holds the same colours, and one colour stays possible (the map's own solid too).
     */
    public function test_a_measured_map_continues_as_a_colour_order_on_the_tool_changer_only(): void
    {
        $this->needsPython();
        $this->fakeServices();
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        // as on production: the parts of the colour project share the eight tools of the INDX (MAP_TOOLS=8, MAP_LAND_STEP=0.4)
        config(['maps.measured.tools' => 8, 'maps.measured.land_step' => 0.4]);
        // (a map is a big model on production and waits for the customer's button before its slice: here it is sliced at once)
        config(['engines.mesh.decimate_above' => 50_000_000, 'engines.mesh.big_slice_s' => 100_000]);
        $user = User::factory()->create();
        $this->actingAs($user);
        [$map, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $this->assertNotEmpty($info['map']['colour_url'] ?? null, 'the page is offered the order in colour');

        // the machines: a Kobra X (ACE) and the Core One INDX, both run by the agent, both holding the colours of the map
        FarmPrinter::query()->update(['enabled' => false]);
        [$agent] = FarmAgent::issue('test agent');
        $pla = FarmColor::firstOrFail()->farm_material_id;
        $hexes = array_values(array_unique(array_map('strtolower', MapBuilder::DESIGN)));
        $colours = array_map(fn (string $hex) => FarmColor::create(['farm_material_id' => $pla, 'name' => 'Barva '.$hex, 'hex' => $hex, 'enabled' => true]), array_slice($hexes, 0, 8));
        $machine = fn (string $key, string $model, string $profile, int $positions) => tap(FarmPrinter::create([
            'name' => $model, 'code' => strtoupper(substr($key, 0, 2)), 'model' => $model, 'key' => $key, 'mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id,
            'enabled' => true, 'bed_x' => 250, 'bed_y' => 250, 'bed_z' => 250, 'nozzle_mm' => 0.4, 'machine_profile' => $profile, 'process_profiles' => ['standard' => str_contains($profile, 'indx') ? 'process_standard_coreone_indx8t.json' : 'process_standard.json'], 'time_factor' => 1, 'weight_factor' => 1,
            'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'bed_clear' => true,
        ]), function (FarmPrinter $p) use ($colours, $positions) {
            for ($i = 0; $i < $positions; $i++) {
                $p->slots()->create(['slot' => $i, 'farm_color_id' => $colours[$i]->id ?? null, 'remaining_g' => 900, 'enabled' => isset($colours[$i])]);
            }
        });
        $kobra = $machine('kobra-x-01', 'Anycubic Kobra X', 'machine.json', 8);
        $indx = $machine('core-one-01', 'Prusa CORE One+ INDX', 'machine_coreone_indx8t.json', 8);
        $this->assertTrue($kobra->changesSpools() && ! $kobra->isToolChanger() && $indx->isToolChanger());

        // the colour file: the map's project as a painted 3MF, made once
        $r = $this->postJson($info['map']['colour_url'])->assertCreated();
        $twin = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame($twin->uuid, $this->postJson($info['map']['colour_url'])->assertCreated()->json('file.uuid'), 'one colour file per map');
        $this->assertStringContainsString('open='.$twin->uuid, (string) $r->json('url'));
        $this->assertSame([MapColours::ORIGIN, $map->uuid, 'ready'], [$twin->origin, $twin->origin_ref, $twin->fresh()->status]);
        $twin->refresh();
        $this->assertTrue($twin->toolChangerOnly() && MapBuilder::isMeasured($twin) && PaintedColors::painted($twin));
        $this->assertSame(0, (int) $twin->colors['merged'], 'no colour of the map joins another (the tool changer holds them all)');
        $this->assertGreaterThanOrEqual(4, count(PaintedColors::printed($twin)));
        $this->assertSame(__('map.part.ground'), OrderService::partLabel($twin, 'color_'.(array_search(strtolower(MapBuilder::DESIGN['ground']), array_map('strtolower', PaintedColors::printed($twin)), true) + 1)));

        // ordered in colour: by parts, every part from the INDX, sliced on one plate; the Kobra X holding the same spools is not taken
        $r = $this->postJson('/farm/orders', ['file' => $twin->uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $this->assertSame($indx->id, $order->farm_printer_id, (string) $order->error);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, $order->error.' '.$order->error_detail.' '.json_encode($order->timings));
        $this->assertTrue($order->onePlate());
        $state = $this->getJson(route('farm.orders.status', $order))->assertOk()->json();
        $this->assertTrue($state['painted_colors']);
        // the page offers the colours of the tool changer alone (the admin's view names the machine of every spool)
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $machines = collect($this->actingAs($admin)->getJson(route('farm.orders.status', $order))->assertOk()->json('colors'))->flatMap(fn ($c) => array_column((array) $c['machines'], 'key'))->unique()->values()->all();
        $this->assertSame(['core-one-01'], $machines);
        $this->actingAs($user);

        // in one colour: the same file by parts off goes to any machine; the map's own solid stays the other way
        $r = $this->postJson('/farm/orders', ['file' => $twin->uuid, 'colors' => 'one'])->assertCreated();
        $this->assertFalse(FarmOrder::where('token', basename($r->json('url')))->firstOrFail()->isByParts());
        $r = $this->postJson('/farm/orders', ['file' => $map->uuid])->assertCreated();
        $this->assertFalse(FarmOrder::where('token', basename($r->json('url')))->firstOrFail()->isByParts());

        // with no tool changer at the farm the colour order says why and offers one colour; the Kobra X never prints it in colour
        $indx->update(['enabled' => false]);
        $r = $this->postJson('/farm/orders', ['file' => $twin->uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $this->assertSame(FarmOrder::STATUS_FAILED, $order->status);
        $this->assertSame(['painted_one_plate', 'tool_changer'], [$order->error, $order->error_detail]);
        $state = $this->getJson(route('farm.orders.status', $order))->assertOk()->json();
        $this->assertTrue($state['offer_one_color']);
        $this->assertStringContainsString(__('farm.painted_reason.tool_changer'), (string) $state['error_text']);
    }

    /**
     * Order 666 (6 Dec 2026), the first map in colours: paved ground and paths both got the white spool (the INDX held no
     * colour nearer), and the price before the slice left out the tool changes (453 min promised, 630 sliced). Roads, paved
     * ground and paths now never share a spool (the later one takes the next nearest free spool and the order page says so),
     * the price counts the map's own solid plus every colour change at the tool changer's rate, and the calculation shows the
     * same two numbers as the order.
     */
    public function test_roads_paved_and_paths_never_share_a_spool_and_the_price_counts_the_tool_changes(): void
    {
        $this->needsPython();
        $this->fakeServices();
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['maps.measured.tools' => 8, 'maps.measured.land_step' => 0.4, 'engines.mesh.decimate_above' => 50_000_000, 'engines.mesh.big_slice_s' => 100_000,
            'farm.quote_before_slice' => true, 'farm.public' => true]);
        $user = User::factory()->create();
        $this->actingAs($user);
        [$map, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));

        // the INDX of order 666: no grey near the paved ground's, no beige near the paths', one grey for everything mid
        FarmPrinter::query()->update(['enabled' => false]);
        [$agent] = FarmAgent::issue('test agent');
        $pla = FarmColor::firstOrFail()->farm_material_id;
        $indx = FarmPrinter::create(['name' => 'Core One INDX', 'code' => 'C1', 'model' => 'Prusa CORE One+ INDX', 'key' => 'core-one-01', 'mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id,
            'enabled' => true, 'bed_x' => 250, 'bed_y' => 220, 'bed_z' => 270, 'nozzle_mm' => 0.4, 'machine_profile' => 'machine_coreone_indx8t.json',
            'process_profiles' => ['standard' => 'process_standard_coreone_indx8t.json'], 'time_factor' => 1, 'weight_factor' => 1, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'bed_clear' => true]);
        foreach (['#70a554', '#f4f4f0', '#101010', '#b2543a', '#3f7fd0', '#2e6e37', '#7a7a7a', '#c01818'] as $i => $hex) {
            $c = FarmColor::create(['farm_material_id' => $pla, 'name' => 'Barva '.$hex, 'hex' => $hex, 'enabled' => true]);
            $indx->slots()->create(['slot' => $i, 'farm_color_id' => $c->id, 'remaining_g' => 900, 'enabled' => true]);
        }
        $twin = ModelFile::where('uuid', $this->postJson($info['map']['colour_url'])->assertCreated()->json('file.uuid'))->firstOrFail();
        $own = array_filter(array_map(fn (string $hex) => MapColours::ownPart($hex), PaintedColors::printed($twin)));
        $this->assertGreaterThanOrEqual(2, count($own), 'the fixture has roads, paved ground or paths: '.json_encode(PaintedColors::printed($twin)));

        // "žehlení na silnicích ano" (Roman, 13 Dec 2026): the project the farm slices irons the tops of the part "roads"
        // and of no other part; the map's one-colour solid and a switched-off config iron nothing
        $this->assertSame(['roads' => ['ironing_type' => 'top']], MapColours::partSettings($twin));
        $this->assertSame([], MapColours::partSettings($map));
        $every = [];
        foreach (array_keys(PaintedColors::printed($twin)) as $k) {
            $every['color_'.($k + 1)] = $k + 1;
        }
        $ironed = function () use ($twin, $every): array {
            $out = MapData::root().'/ironing.3mf';
            $this->assertTrue(app(PaintedColors::class)->project($twin, $out, 1.0, [0.0, 0.0, 0.0], $every));
            $zip = new \ZipArchive;
            $zip->open($out);
            preg_match_all('~<part\b[^>]*>(.*?)</part>~s', (string) $zip->getFromName('Metadata/model_settings.config'), $parts);
            $zip->close();
            $this->assertGreaterThanOrEqual(4, count($parts[1]));

            return array_values(array_filter(array_map(fn (string $part) => str_contains($part, '<metadata key="ironing_type" value="top"/>') && preg_match('~key="name" value="([^"]+)"~', $part, $m) ? $m[1] : null, $parts[1])));
        };
        $this->assertSame(['roads'], $ironed());
        config(['maps.ironing_roads' => false]);
        $this->assertSame([], $ironed());
        config(['maps.ironing_roads' => true]);

        // the rule itself: two own parts on one spool, the later one takes the next nearest spool nobody has
        [$picks, $moved] = MapColours::separate(['color_1' => '#70a554', 'color_2' => '#a8a8a2', 'color_3' => '#e6d9b4', 'color_4' => '#5f5f64'],
            ['color_2' => 11, 'color_3' => 11, 'color_4' => 12], [10 => '#70a554', 11 => '#f4f4f0', 12 => '#7a7a7a', 13 => '#c8b88a'], 10);
        $this->assertSame([['color_2' => 11, 'color_3' => 13, 'color_4' => 12], ['color_3']], [$picks, $moved]);

        // the order: every own part from a spool of its own, and the page says which one did not get its nearest colour
        $r = $this->postJson('/farm/orders', ['file' => $twin->uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $spools = [];
        foreach ($order->partPlates() as $p) {
            if (MapColours::ownPart(PaintedColors::partHex($twin, (string) $p['part'])) !== null) {
                $spools[] = (int) ($p['color_id'] ?? 0) ?: (int) $order->slot->farm_color_id;
            }
        }
        $this->assertSame(count($spools), count(array_unique($spools)), 'roads, paved ground and paths each on a spool of its own: '.json_encode($order->partPlates()));
        $note = (string) ($this->getJson(route('farm.orders.status', $order))->assertOk()->json('colors_over.text') ?? '');
        $this->assertStringContainsString(explode(':parts', __('map.own.separate'))[0], $note);

        // the price before the slice: the map's own solid (the colour file's bodies overlap: its surface is far larger) and
        // every colour change at the tool changer's rate, on the INDX; the calculation shows the very same two numbers
        config(['farm.slice_on_demand' => true]);   // (a price before the slice: the orders above were sliced at once)
        $orders = app(OrderService::class);
        $one = $orders->quoteForFile($map, $user, null);
        $colour = $orders->quoteForFile($twin, $user, null, 1, null, true);
        $this->assertNotNull($one);
        $this->assertSame('core-one-01', $colour['printer']);
        $changes = PaintedColors::changes($twin);
        $this->assertGreaterThan(10, $changes);
        $this->assertGreaterThan((float) $map->area_mm2 * 1.1, (float) $twin->fresh()->area_mm2, 'the colour file is the bodies laid over one another');
        $plain = app(PreSliceQuote::class);
        $atIndx = $orders->quoteForFile($twin, $user, null);   // in one colour: the map's own numbers, no changes
        $this->assertEqualsWithDelta($atIndx['minutes'] + $changes * (float) config('farm.quote.map.tool_change_min'), $colour['minutes'], 1.0);
        $this->assertGreaterThan($atIndx['total'], $colour['total']);
        $c = $this->postJson('/api/calculations', ['file' => $twin->uuid, 'material' => 'PLA', 'quality' => 'standard'])->json('calculation');
        $calc = $this->getJson('/api/calculations/'.$c['token'])->json('calculation');
        $this->assertTrue($calc['colors']['farm'] ?? false, json_encode($calc['colors'] ?? null));
        $this->assertSame([(float) $atIndx['total'], (float) $colour['total']], [(float) $calc['colors']['one'], (float) $calc['colors']['multi']]);
        unset($plain, $one);
    }

    public function test_a_window_over_the_edge_of_the_survey_is_built_flat_there_and_says_so(): void
    {
        $this->needsPython();
        // the east third of the window lies "abroad": the survey's server answers it as it does at Český Těšín (zeros and
        // 1e32 instead of heights, a white photograph)
        $dir = MapData::root().'/holed';
        File::ensureDirectoryExists($dir);
        $files = [];
        foreach (['dmp.tif', 'dmr.tif'] as $name) {
            File::put($dir.'/in_'.$name, self::fixture($name));
            $code = 'import sys, numpy as np; from PIL import Image; a = np.array(Image.open(sys.argv[1])).astype(np.float32); w = a.shape[1]; '
                .'a[:, 2 * w // 3:] = 0.0; a[::2, 2 * w // 3 + 4:] = 1e32; Image.fromarray(a).save(sys.argv[2])';
            (new Process([(string) config('engines.python.bin'), '-c', $code, $dir.'/in_'.$name, $dir.'/'.$name]))->mustRun();
            $files[$name] = (string) file_get_contents($dir.'/'.$name);
        }
        $im = imagecreatefromstring(self::fixture('orto.jpg'));
        imagefilledrectangle($im, intdiv(2 * imagesx($im), 3), 0, imagesx($im), imagesy($im), imagecolorallocate($im, 255, 255, 255));
        ob_start();
        imagejpeg($im, null, 92);
        $files['orto.jpg'] = (string) ob_get_clean();
        $this->fakeServices(files: $files);

        [$file, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertSame('measured', $notes['method']);
        $this->assertContains('partly_outside', $notes['warnings']);
        $this->assertEqualsWithDelta(0.35, $notes['no_data'], 0.06);
        // no cliff at the edge and no spike of 1e32 metres: the solid is about as low as the whole window's (some 40 mm)
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertLessThan(60.0, (float) $info['bbox']['z']);
        $this->assertGreaterThanOrEqual(5, $notes['buildings'], 'the measured part keeps its houses');
        foreach (['cs', 'en', 'es'] as $locale) {
            $this->assertNotSame('map.warn.partly_outside', __('map.warn.partly_outside', [], $locale));
        }
    }

    /**
     * "Věže jsou dominanty, musí být vždy" (Roman, 6 Dec 2026): a tower is a few per cent of its church's footprint, and the
     * fitted roof (eaves at the 15th, ridge at the 97th percentile of the measured heights) cut it off at the nave. Now what
     * stands clearly over the rest of a house is built as measured, in the house's roof colour; a tree's crown hanging over a
     * roof (green as leaves in the photograph) is no tower.
     */
    public function test_a_tower_stands_as_measured_and_a_crown_over_a_roof_is_no_tower(): void
    {
        $this->needsPython();
        $dir = MapData::root().'/towers';
        File::ensureDirectoryExists($dir);
        File::put($dir.'/in_dmp.tif', self::fixture('dmp.tif'));
        // the house 8 × 14 m at 17 m west, 24 m north of the middle gets a tower 3 × 3 m standing 25 m over its roof with a
        // tip 1 m wide 6 m higher; the house 11 × 10 m at 30 m east, 54 m south (under trees already) a crown 22 m over its roof
        $code = 'import sys, numpy as np; from PIL import Image; a = np.array(Image.open(sys.argv[1])).astype(np.float32); '
            .'r, c = 102, 116; a[r-3:r+3, c-3:c+3] = a[r-12:r+12, c-8:c+8].max() + 25.0; a[r-1:r+1, c-1:c+1] += 6.0; '
            .'r, c = 258, 210; a[r-3:r+3, c-3:c+3] = a[r-10:r+10, c-11:c+11].max() + 22.0; Image.fromarray(a).save(sys.argv[2])';
        (new Process([(string) config('engines.python.bin'), '-c', $code, $dir.'/in_dmp.tif', $dir.'/dmp.tif']))->mustRun();
        $im = imagecreatefromstring(self::fixture('orto.jpg'));
        imagefilledrectangle($im, 414, 510, 426, 522, imagecolorallocate($im, 46, 128, 38));
        ob_start();
        imagejpeg($im, null, 95);
        $this->fakeServices(files: ['dmp.tif' => (string) file_get_contents($dir.'/dmp.tif'), 'orto.jpg' => (string) ob_get_clean()]);

        [$file, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertCount(1, $notes['towers'], json_encode($notes['towers']));
        $tower = $notes['towers'][0];
        $this->assertGreaterThan(25.0, $tower['top_m']);
        $this->assertGreaterThan($tower['body_m'] + 20, $tower['top_m']);
        // the house under the trees was not measured at all (11 Dec 2026): it is a plain house and the crown over it is no
        // tower; a crown over a house the photograph shows is passed over as leaves
        $this->assertGreaterThanOrEqual(1, $notes['towers_passed_over']['leaves'] + ($notes['roofs']['under_trees'] ?? 0), 'the crown over the roof is a tree: '.json_encode([$notes['towers_passed_over'], $notes['roofs'], $notes['towers']]));
        // it stands at its full height (houses keep their own: 1 : 830 is 1.2 mm a metre), in one closed printable solid
        $this->assertGreaterThan($tower['top_m'] * 1.2, (float) $info['bbox']['z']);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertSame([], $notes['printable']['empty']);
        // and its top is painted as a roof, not as the ground
        $stl = (string) file_get_contents(Storage::disk('models')->path($file->storage_path));
        $n = unpack('V', $stl, 80)[1];
        [$top, $at] = [-1.0, -1];
        for ($i = 0; $i < $n; $i++) {
            $o = 84 + 50 * $i;
            $z = max(unpack('g', $stl, $o + 20)[1], unpack('g', $stl, $o + 32)[1], unpack('g', $stl, $o + 44)[1]);
            if ($z > $top) {
                [$top, $at] = [$z, $i];
            }
        }
        $this->assertEqualsWithDelta((float) $info['bbox']['z'], $top, 0.01);
        $group = collect($notes['groups'])->first(fn (array $g) => $g['from'] <= $at && $at < $g['to']);
        $this->assertStringStartsWith('roof_', $group['part']);
    }

    /**
     * Lines and land for the tests of the detail (docs/W.md section 15), metres east and north of the window's middle: an
     * open stream and one led under the ground, a footpath, a field track and a kept one, a railway of one track, a meadow.
     */
    private function fakeDetail(): void
    {
        $at = fn (float $x, float $y) => [round(self::PLACE['lon'] + $x / (111320 * cos(deg2rad(self::PLACE['lat']))), 7), round(self::PLACE['lat'] + $y / 111320, 7)];
        $line = fn (array $a, array $b, array $attributes = []) => ['type' => 'Feature', 'properties' => $attributes + ['objectid' => 1], 'geometry' => ['type' => 'LineString', 'coordinates' => [$at(...$a), $at(...$b)]]];
        $layer = fn (array $features) => Http::response((string) json_encode(['type' => 'FeatureCollection', 'features' => $features]), 200);
        $base = 'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/';
        // registered before the fixture's answers: the first answer that fits a request is the one given
        Http::fake([
            $base.'93/*' => $layer([$line([-74, -62], [74, -40], ['typtoku_k' => '001']), $line([-74, 66], [74, 66], ['typtoku_k' => '004'])]),
            $base.'82/*' => $layer([$line([-74, 40], [74, 52])]),
            $base.'83/*' => $layer([$line([-74, -20], [74, -8], ['typcesty_k' => '025']), $line([-74, 12], [74, 20], ['typcesty_k' => '026'])]),
            $base.'75/*' => $layer([$line([-62, -74], [-58, 74], ['pocetkolej' => 1])]),
            // the cadastre's lots: a garden north of the footpath, and a lot of another kind (no garden, no fence)
            'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/5/*' => $layer([
                ['type' => 'Feature', 'properties' => ['objectid' => 1, 'druhpozemkukod' => 5], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[$at(-40, 54), $at(40, 54), $at(40, 72), $at(-40, 72), $at(-40, 54)]]]],
                ['type' => 'Feature', 'properties' => ['objectid' => 2, 'druhpozemkukod' => 14], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[$at(44, 54), $at(70, 54), $at(70, 72), $at(44, 72), $at(44, 54)]]]],
            ]),
            $base.'139/*' => $layer([['type' => 'Feature', 'properties' => ['objectid' => 1], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[$at(-40, 0), $at(74, 0), $at(74, 35), $at(-40, 35), $at(-40, 0)]]]]]),
        ]);
    }

    public function test_the_detail_draws_streams_paths_and_railways_as_parts_a_nozzle_prints(): void
    {
        $this->needsPython();
        $this->fakeDetail();
        $this->fakeServices();
        config(['maps.measured.tools' => 8]);
        [$file, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];

        // every kind of line was drawn once; the stream in a pipe was not
        $this->assertSame([1, 1, 1, 1], [$notes['lines']['streams'], $notes['lines']['footpaths'], $notes['lines']['field_tracks'], $notes['lines']['railways']]);
        $this->assertSame(1, $notes['lines']['tracks'], 'a kept track is a narrow road, a track nobody keeps a path');
        // each at least as wide as a 0.4 mm nozzle draws surely, in mm on the model
        $w = $notes['detail']['widths_mm'];
        $this->assertGreaterThanOrEqual(1.2, $w['streams']);
        $this->assertGreaterThanOrEqual(0.9, min($w['footpaths'], $w['field_tracks']));
        $this->assertGreaterThanOrEqual(1.5, $w['railways']);
        $this->assertSame(['line' => 1.2, 'path' => 0.9], array_map('floatval', $notes['detail']['least_mm']));
        // parts of their own in the painted solid, in the palette's order, and the solid is still one closed body
        $shown = array_column($notes['groups'], 'part');
        foreach (['roads', 'paths', 'rail', 'water'] as $part) {
            $this->assertContains($part, $shown);
        }
        $this->assertSame(array_values(array_intersect(array_keys(MapBuilder::DESIGN), $shown)), $shown);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertSame([], $notes['warnings']);
        $this->assertSame([[], 0], [$notes['printable']['empty'], $notes['printable']['floating']]);
        // a stream is a body of its own in the colour project (never a speck painted on the ground), and the parts share
        // the eight tools of the printer: every part in one tool, the stream and the paths in tools of their own colour
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($this->get($info['map']['project_url'])->assertOk()->baseResponse->getFile()->getPathname()));
        preg_match_all('~<part id="\d+" subtype="normal_part"><metadata key="name" value="([a-z_]+)"/><metadata key="extruder" value="(\d+)"/>~', (string) $zip->getFromName('Metadata/model_settings.config'), $m);
        $toolOf = array_combine($m[1], array_map('intval', $m[2]));
        $colours = json_decode((string) $zip->getFromName('Metadata/project_settings.config'), true)['filament_colour'];
        $zip->close();
        foreach (['paths', 'rail', 'water'] as $part) {
            $this->assertArrayHasKey($part, $toolOf);
        }
        $this->assertLessThanOrEqual(8, count($colours));
        $this->assertSame(range(1, count($colours)), array_values(array_unique(array_values($toolOf))));
        $this->assertSame(strtoupper(MapBuilder::DESIGN['water']), strtoupper($colours[$toolOf['water'] - 1]));
        $tools = $notes['detail']['tools'];
        $this->assertEqualsCanonicalizing(array_keys($toolOf), array_merge(...$tools));
        $this->assertSame($toolOf['rail'], $toolOf['roads'], 'a railway takes the roads\' filament, its bed stands above the ground');
        // the survey was asked for the new layers with the attributes that tell the kinds apart
        Http::assertSent(fn ($request) => str_contains($request->url(), 'MapServer/82/query'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'MapServer/75/query') && str_contains(urldecode($request->url()), 'pocetkolej'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'MapServer/83/query') && str_contains(urldecode($request->url()), 'typcesty_k'));
    }

    public function test_without_the_detail_the_map_is_built_as_before_and_nothing_more_is_asked(): void
    {
        $this->needsPython();
        $this->fakeDetail();
        $this->fakeServices();
        config(['maps.measured.detail' => false]);
        [$file, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertArrayNotHasKey('detail', $notes);
        $this->assertSame(['roads', 'roads_other', 'streets', 'tracks', 'water_areas', 'streams'], array_keys($notes['lines']));
        $shown = array_column($notes['groups'], 'part');
        $this->assertNotContains('paths', $shown);
        $this->assertNotContains('rail', $shown);
        Http::assertNotSent(fn ($request) => (bool) preg_match('~MapServer/(82|75|76)/query~', $request->url()));
        Http::assertNotSent(fn ($request) => str_contains(urldecode($request->url()), 'typcesty_k'));
    }

    /**
     * A river cut into the fixture (24 m wide, 6 m deep) with a street carried over it on a deck the survey measured, and a
     * footpath along the water under the deck. $files for fakeServices; the lines and the water are registered here.
     */
    private function fakeRiverBridge(float $drop = 6.0): array
    {
        $at = fn (float $x, float $y) => [round(self::PLACE['lon'] + $x / (111320 * cos(deg2rad(self::PLACE['lat']))), 7), round(self::PLACE['lat'] + $y / 111320, 7)];
        $line = fn (array $a, array $b, array $attributes = []) => ['type' => 'Feature', 'properties' => $attributes + ['objectid' => 1], 'geometry' => ['type' => 'LineString', 'coordinates' => [$at(...$a), $at(...$b)]]];
        $layer = fn (array $features) => Http::response((string) json_encode(['type' => 'FeatureCollection', 'features' => $features]), 200);
        $base = 'ags.cuzk.cz/arcgis/rest/services/ZABAGED_POLOHOPIS/MapServer/';
        Http::fake([
            $base.'84/*' => $layer([$line([-74, -30], [74, -30])]),
            $base.'82/*' => $layer([$line([13, -74], [13, 74])]),
            $base.'132/*' => $layer([['type' => 'Feature', 'properties' => ['objectid' => 1], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[$at(17, -74), $at(32, -74), $at(32, 74), $at(17, 74), $at(17, -74)]]]]]),
            'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/3/*' => $layer([]),
            $base.'99/*' => $layer([]),
            $base.'105/*' => $layer([]),
        ]);
        $dir = MapData::root().'/bridge';
        File::ensureDirectoryExists($dir);
        foreach (['dmp.tif', 'dmr.tif'] as $name) {
            File::put($dir.'/in_'.$name, self::fixture($name));
        }
        // the ground as a plain slope (no houses, no trees), the river's bed 6 m under it between the columns 170 and 218
        // (10 to 34 m east of the middle), and in the surface a deck 7 m wide from bank to bank where the street runs
        $code = 'import sys, numpy as np; from PIL import Image; from scipy import ndimage; d = sys.argv[1]; '
            .'g = ndimage.gaussian_filter(np.array(Image.open(d + "/in_dmr.tif")).astype(np.float32), 8); r = g.copy(); r[:, 170:218] -= '.$drop.'; s = r.copy(); '
            .'s[203:218, 170:218] = g[203:218, 169:170] + (g[203:218, 218:219] - g[203:218, 169:170]) * (np.arange(48)[None, :] + 1) / 49.0; '
            .'Image.fromarray(r).save(d + "/dmr.tif"); Image.fromarray(s).save(d + "/dmp.tif")';
        (new Process([(string) config('engines.python.bin'), '-c', $code, $dir]))->mustRun();

        return ['dmp.tif' => (string) file_get_contents($dir.'/dmp.tif'), 'dmr.tif' => (string) file_get_contents($dir.'/dmr.tif')];
    }

    /**
     * "Otevřený průjezd, bylo by to dobré i u mostů nad řekami, ale někdy jsou oblouky dlouhé na přemostění a museli bychom
     * dát jemné podpěry" (Roman, 13 Dec 2026): the way the measured surface carries is a deck with the river and the
     * lower path running through under it; an opening longer than a printer bridges stands on fins.
     */
    public function test_a_measured_bridge_is_a_deck_with_an_open_passage_and_fins_under_a_long_span(): void
    {
        $this->needsPython();
        $this->assertTrue(MapBuilder::detail()['detail']['open_spans']);
        $files = $this->fakeRiverBridge();
        $this->fakeServices(files: $files);
        [$file, $info] = $this->make(['monuments' => false, 'trees' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertSame([], $notes['printable']['empty']);
        $this->assertSame(1, $notes['lines']['decks'], json_encode($notes['lines']));
        $this->assertSame(1, $notes['lines']['open_spans']);
        $deck = $notes['spans']['decks'][0];
        $this->assertSame(['roads'], $deck['carries'], 'the street goes over, the path along the water under it');
        $this->assertTrue($deck['open']);
        $this->assertGreaterThanOrEqual($notes['spans']['least_clear_mm'], $deck['clear_mm']);
        // 24 m of river on a plate of 180 mm for 150 m: an opening of some 28 mm, held every 10 mm at most
        $this->assertGreaterThan(20.0, $deck['open_mm']);
        $this->assertGreaterThanOrEqual(2, $deck['fins'] + $deck['piers']);
        $this->assertSame($deck['fins'], $notes['lines']['span_supports']);
        $this->assertGreaterThanOrEqual(1, $deck['fins'], 'over the water a fin to snap off');
        foreach (['roads', 'paths', 'water'] as $part) {
            $this->assertContains($part, array_column($notes['groups'], 'part'));
        }
    }

    /**
     * "Na modelu Plzně 2 km zjednodušeně nejsou viadukty?" (Roman, 13 Dec 2026): a generalised map keeps who goes over
     * (the deck is there at the coarse level too), and a long deck whose passage is lower than a print opens is lifted
     * so that the passage opens.
     */
    public function test_a_coarse_map_keeps_the_deck_and_lifts_a_long_low_deck_so_that_its_passage_opens(): void
    {
        $this->needsPython();
        $dir = MapData::root().'/generalise_bridge';
        File::ensureDirectoryExists($dir);
        $build = function (float $drop, ?string $level, float $ex = 1.5) use ($dir): array {
            Http::swap(new Factory);        // the first stubs of a URL win: start again
            File::deleteDirectory(MapData::root().'/cuzk');      // the survey is kept per window: this window has another surface now
            $files = $this->fakeRiverBridge($drop);
            $this->fakeServices(files: $files);
            $clean = MapBuilder::clean(['monuments' => false, 'trees' => false] + self::PLACE);
            $sources = app(MapCuzk::class)->sources((float) $clean['lat'], (float) $clean['lon'], (int) $clean['side']);
            $params = MapBuilder::measuredOf($clean, $sources);
            $params['params']['exaggeration'] = $ex;
            if ($level !== null) {
                $params['detail']['generalise'] = $level;
            }

            return app(MapBuilder::class)->buildMeasured($params, $dir.'/b'.(int) ($drop * 10).($level ?? 'off').(int) ($ex * 10).'.stl');
        };
        // a high bridge: the coarse map draws the deck with the street over, as the detailed one does
        $off = $build(6.0, null);
        $coarse = $build(6.0, 'coarse');
        $this->assertSame(['roads'], $coarse['notes']['spans']['decks'][0]['carries']);
        $this->assertSame($off['notes']['lines']['decks'], $coarse['notes']['lines']['decks']);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $coarse['notes']['mesh']);
        $this->assertArrayNotHasKey('decks_raised', $off['notes']['lines'], 'the detailed map says nothing of lifts');
        // a low bridge: solid on the detailed map, lifted and open on a coarse one
        $low = $build(3.0, null, 0.3);
        $lifted = $build(3.0, 'coarse', 0.3);
        $this->assertFalse($low['notes']['spans']['decks'][0]['open'], json_encode($low['notes']['spans']['decks'][0]));
        $this->assertSame(['roads'], $lifted['notes']['spans']['decks'][0]['carries']);
        $deck = $lifted['notes']['spans']['decks'][0];
        $this->assertGreaterThan(0.0, $deck['raised_mm']);
        $this->assertLessThanOrEqual(1.6, $deck['raised_mm']);
        $this->assertTrue($deck['open'], json_encode($deck));
        $this->assertSame(1, $lifted['notes']['generalise']['decks_raised']);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $lifted['notes']['mesh']);
        $this->assertSame([], $lifted['notes']['printable']['empty']);
    }

    public function test_with_open_spans_switched_off_the_bridge_is_the_solid_span_it_was(): void
    {
        $this->needsPython();
        config(['maps.measured.open_spans' => false]);
        $this->assertArrayNotHasKey('open_spans', MapBuilder::detail()['detail']);
        config(['maps.measured.open_spans' => true, 'maps.measured.spans' => false]);
        $this->assertArrayNotHasKey('open_spans', MapBuilder::detail()['detail'], 'no open spans without the spans');
        config(['maps.measured.open_spans' => false, 'maps.measured.spans' => true]);
        $files = $this->fakeRiverBridge();
        $this->fakeServices(files: $files);
        [$file, $info] = $this->make(['monuments' => false, 'trees' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertArrayNotHasKey('spans', $notes);
        $this->assertArrayNotHasKey('decks', $notes['lines']);
    }

    /**
     * "U mapy nad 500 m se detaily tisknou docela špatně" (Roman, 13 Dec 2026): a proposal behind a switch. Off, nothing
     * is passed and nothing changes; on, a map at a fine scale (150 m on 180 mm) is still the very same map, and only a
     * map with more than 3 m a millimetre of print is generalised.
     */
    public function test_the_generalisation_is_a_switch_that_is_off_and_changes_nothing_at_a_fine_scale(): void
    {
        $this->needsPython();
        $this->assertFalse((bool) config('maps.measured.generalise'));
        $this->assertArrayNotHasKey('generalise', MapBuilder::detail()['detail']);
        $this->fakeDetail();
        $this->fakeServices();
        $clean = MapBuilder::clean(['monuments' => false] + self::PLACE);
        $sources = app(MapCuzk::class)->sources((float) $clean['lat'], (float) $clean['lon'], (int) $clean['side']);
        $dir = MapData::root().'/generalise';
        File::ensureDirectoryExists($dir);
        $build = function (string $name, $level = null) use ($clean, $sources, $dir): array {
            $params = MapBuilder::measuredOf($clean, $sources);
            if ($level !== null) {
                $params['detail']['generalise'] = $level;
            }

            return app(MapBuilder::class)->buildMeasured($params, $dir.'/'.$name.'.stl');
        };
        $off = $build('off');
        $this->assertArrayNotHasKey('generalise', $off['notes']);

        config(['maps.measured.generalise' => true]);
        $this->assertTrue(MapBuilder::detail()['detail']['generalise']);
        $on = $build('on');
        $this->assertArrayNotHasKey('generalise', $on['notes'], 'under 3 m a millimetre the map stays detailed');
        $this->assertSame(sha1_file($dir.'/off.stl'), sha1_file($dir.'/on.stl'), 'the same solid, byte for byte');
        $this->assertSame($off['notes']['groups'], $on['notes']['groups']);

        // the medium level asked for by its name (a 1 km window is not in the fixture): blocks instead of single houses,
        // woods instead of single trees, and the solid is still one closed printable body
        $medium = $build('medium', 'medium');
        $said = $medium['notes']['generalise'];
        $this->assertSame('medium', $said['level']);
        $this->assertSame([3.0, 9.0], array_map('floatval', $said['limits_m_per_mm']));
        $this->assertLessThanOrEqual($said['houses']['houses'], $said['houses']['blocks']);
        $this->assertLessThan($off['notes']['trees'], $medium['notes']['trees']);
        $this->assertSame($said['trees']['woods'] + $said['trees']['single'], $medium['notes']['trees']);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $medium['notes']['mesh']);
        $this->assertSame([], $medium['notes']['printable']['empty']);
        $this->assertArrayHasKey('stream', $said['ways']);
    }

    public function test_the_kinds_of_land_can_be_told_apart_by_height_in_the_ground_s_colour(): void
    {
        $this->needsPython();
        $this->fakeDetail();
        // a field over the whole window: with the steps it is no colour of its own
        $this->fakeServices(land: [['type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[13.3899, 49.6769], [13.3924, 49.6769], [13.3924, 49.6785], [13.3899, 49.6785], [13.3899, 49.6769]]]]]]);
        config(['maps.measured.land_step' => 0.4]);
        [$file, $info] = $this->make(['monuments' => false]);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $land = $notes['detail']['land'];
        // the owner's rule: a field lowest, a meadow, an orchard and a garden one level of grass, a garden inside its fence
        $this->assertSame([0.4, ['field' => 0, 'meadow' => 1, 'orchard' => 1, 'garden' => 1]], [(float) $land['step_mm'], $land['levels']]);
        $this->assertGreaterThan(0.02, $land['share']['garden'], 'the garden lot of the cadastre lies on the level of the grass');
        $this->assertSame([0.6, 'cadastre'], [(float) $land['fence']['rise_mm'], $land['fence']['by']]);
        $this->assertGreaterThan(0.005, $land['fence']['share'], 'a fence stands round the garden');
        $this->assertLessThan($land['share']['garden'], $land['fence']['share'], 'only the one garden lot is fenced');
        $this->assertSame([0.2, 1.8], [(float) $land['furrow']['rise_mm'], (float) $land['furrow']['apart_mm']]);
        $this->assertGreaterThan(0.02, $land['furrow']['share'], 'the field of the test is furrowed');
        $this->assertGreaterThan(0.03, $land['share']['meadow'], 'the meadow of the test stands a step above the ground');
        $this->assertNotContains('field', array_column($notes['groups'], 'part'));
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertSame([[], 0], [$notes['printable']['empty'], $notes['printable']['floating']]);
        foreach (['roads', 'paths', 'rail', 'water'] as $part) {
            $this->assertContains($part, array_column($notes['groups'], 'part'), 'the steps leave the lines as they are');
        }
    }

    public function test_the_survey_is_one_provider_behind_an_interface(): void
    {
        // today the Czech survey alone, asked for points it covers
        $providers = app(MapProviders::class);
        $this->assertSame([MapCuzk::class], array_map(fn ($p) => $p::class, $providers->all()));
        $cuzk = $providers->for(49.7475, 13.3776);
        $this->assertInstanceOf(MapProvider::class, $cuzk);
        $this->assertSame(['cuzk', 0.5, MapCuzk::CREDIT], [$cuzk->key(), $cuzk->resolution(), $cuzk->attribution()]);
        $this->assertNull($providers->for(48.2082, 16.3738));
        $this->assertFalse(MapBuilder::measured(MapBuilder::clean(['lat' => 48.2082, 'lon' => 16.3738] + self::PLACE)));

        // what the builder gets of it says whose it is and how fine, so the builder asks nothing of the survey itself
        $this->fakeServices();
        $sources = $cuzk->sources(self::PLACE['lat'], self::PLACE['lon'], 150);
        foreach (['center', 'side_m', 'raster_px', 'px_m', 'provider', 'attribution', 'height_range', 'dmp', 'dmr', 'orto', 'layers'] as $key) {
            $this->assertArrayHasKey($key, $sources);
        }
        $this->assertSame(['cuzk', 0.5, MapCuzk::CREDIT, MapCuzk::HEIGHTS], [$sources['provider'], $sources['px_m'], $sources['attribution'], $sources['height_range']]);
        $this->assertSame(['field', 'grass', 'paved', 'built'], array_keys($sources['layers']['land']));

        // another country is another class named in the config: the first provider that covers the point serves it
        config(['maps.providers' => [MapMeasuredTestProvider::class, MapCuzk::class, \stdClass::class]]);
        $this->assertSame([MapMeasuredTestProvider::class, MapCuzk::class], array_map(fn ($p) => $p::class, $providers->all()));
        $this->assertSame('test', $providers->for(48.2082, 16.3738)->key());
        $this->assertSame('cuzk', $providers->for(49.7475, 13.3776)->key());
        $this->assertTrue(MapBuilder::measured(MapBuilder::clean(['lat' => 48.2082, 'lon' => 16.3738] + self::PLACE)));
        $this->assertSame('Wien 1', $providers->addresses('Wien 1')[0]['name']);
        config(['maps.providers' => []]);
        $this->assertFalse(MapBuilder::measured(MapBuilder::clean(self::PLACE)));
    }

    public function test_outside_czechia_and_when_the_survey_is_down_the_old_method_builds_the_map(): void
    {
        $this->needsPython();
        // the survey is down: the window of the hand-made town (Prague's coordinates) is built from OpenStreetMap, and says so
        $this->fakeServices(cuzk: false);
        [$file, $info] = $this->make(['lat' => 50.0875, 'lon' => 14.4213, 'side' => '500']);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $this->assertSame(['osm', 'cuzk_down'], [$notes['method'], $notes['fallback']]);
        $this->assertGreaterThan(3, $notes['buildings']);
        $this->assertCount(2, $file->tool_params['color_changes'], 'a city as before: roads and buildings change the colour');
        $this->assertSame(['base', 'roads', 'buildings'], $info['map']['parts']);
        $this->assertArrayNotHasKey('design_url', $info['map']);
        $this->get(route('api.tools.map.design', ['modelFile' => $file->uuid]))->assertNotFound();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'ags.cuzk.cz'));

        // outside Czechia the survey is not asked at all: the same town moved to Vienna
        $this->assertFalse(MapCuzk::covers(48.2082, 16.3738));
        $this->assertTrue(MapCuzk::covers(49.7475, 13.3776));
        $town = json_decode((string) file_get_contents(MapBuilder::fixture('mesto')), true);
        foreach ($town['elements'] as &$e) {
            if (isset($e['lat'], $e['lon'])) {
                $e['lat'] += 48.2082 - 50.0875;
                $e['lon'] = 16.3738 + ($e['lon'] - 14.4213) * cos(deg2rad(50.0875)) / cos(deg2rad(48.2082));
            }
        }
        unset($e);
        $this->fakeServices(city: (string) json_encode($town));
        [$abroad, $ainfo] = $this->make(['lat' => 48.2082, 'lon' => 16.3738, 'side' => '500']);
        $this->assertSame('ready', $ainfo['status'], (string) ($ainfo['error'] ?? ''));
        $this->assertSame(['osm', 'outside'], [$abroad->tool_params['notes']['method'], $abroad->tool_params['notes']['fallback']]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ags.cuzk.cz'));

        // the switch off: OpenStreetMap everywhere
        config(['maps.measured.enabled' => false]);
        $this->assertFalse(MapBuilder::measured(MapBuilder::clean(self::PLACE)));
    }

    public function test_a_monument_is_made_once_kept_in_the_library_and_laid_on_its_footprint(): void
    {
        $this->needsPython();
        $this->fakeServices(landmarks: self::church());

        // the first map of the place: the church has a Wikidata item with a photograph, its model is made and laid
        [$file, $info] = $this->make();
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $this->assertSame(1, $this->made);
        $notes = $file->tool_params['notes'];
        $laid = collect($notes['monuments'])->firstWhere('id', 'Q4242');
        $this->assertNotNull($laid, json_encode($notes['monuments']));
        $this->assertArrayNotHasKey('skipped', $laid);
        $this->assertSame('kostel svaté Zkoušky', $laid['name']);
        $this->assertGreaterThan(3.0, $laid['size_mm'][0], 'on the footprint of the house, a few millimetres across');
        $this->assertSame('generated', $notes['monuments_made'][0]['from']);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        $this->assertNotNull(MapMonuments::modelOf('Q4242'));
        $meta = json_decode((string) file_get_contents(MapMonuments::root().'/Q4242/meta.json'), true);
        $this->assertSame('kostel svaté Zkoušky', $meta['name']);
        // whose photograph the model was made after is kept with it and goes with the map (the page shows it)
        $credit = ['author' => 'Jan Fotograf', 'licence' => 'CC BY 4.0', 'licence_url' => 'https://creativecommons.org/licenses/', 'url' => 'https://commons.wikimedia.org/wiki/File:Kostel.jpg', 'derivatives' => true];
        $this->assertSame(['Kostel.jpg', $credit], [$meta['photo'], $meta['credit']]);
        $this->assertSame($credit, $laid['credit']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'overpass-api.de') && str_contains((string) $request['data'], 'nwr["wikidata"]["amenity"="place_of_worship"]'));

        // the second map (another visitor, another size): the model comes from the library, nothing is made again
        [$second] = $this->make(['plate' => '250']);
        $this->assertSame(1, $this->made);
        $this->assertSame('library', $second->tool_params['notes']['monuments_made'][0]['from']);
        $this->assertSame('Jan Fotograf', collect($second->tool_params['notes']['monuments'])->firstWhere('id', 'Q4242')['credit']['author']);
    }

    /** Closed boxes as one binary STL. @param list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}> $boxes */
    private static function boxes(array $boxes): string
    {
        $tris = [];
        foreach ($boxes as [$x0, $y0, $z0, $x1, $y1, $z1]) {
            $v = [[$x0, $y0, $z0], [$x1, $y0, $z0], [$x1, $y1, $z0], [$x0, $y1, $z0], [$x0, $y0, $z1], [$x1, $y0, $z1], [$x1, $y1, $z1], [$x0, $y1, $z1]];
            foreach ([[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [1, 2, 6], [1, 6, 5], [2, 3, 7], [2, 7, 6], [3, 0, 4], [3, 4, 7]] as $t) {
                $tris[] = [$v[$t[0]], $v[$t[1]], $v[$t[2]]];
            }
        }
        $out = str_pad('test solid', 80, ' ').pack('V', count($tris));
        foreach ($tris as $t) {
            $out .= pack('g3', 0, 0, 0).pack('g9', ...array_merge(...$t)).pack('v', 0);
        }

        return $out;
    }

    public function test_a_monument_with_a_spire_thinner_than_the_nozzle_is_mended_and_the_map_can_be_printed(): void
    {
        $this->needsPython();
        $this->fakeServices(landmarks: self::church());
        // a cathedral as a generator hands it over: a nave, a tower, on it a needle far thinner than a nozzle at the map's
        // scale and a knob on the needle – the shape Orca refused ("empty layer between 50.2 and 53", docs/W.md section 13)
        MapMonuments::$makeUsing = function (array $landmark, string $dir): ?string {
            $this->made++;
            File::put($dir.'/made.stl', self::boxes([[0, 0, 0, 20, 10, 8], [-5, 2.5, 0, -0.001, 7.5, 20], [-2.6, 4.9, 19.9, -2.4, 5.1, 30], [-3.5, 4, 29.9, -1.5, 6, 32]]));

            return $dir.'/made.stl';
        };
        [$file, $info] = $this->make(['plate' => '250']);
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $notes = $file->tool_params['notes'];
        $laid = collect($notes['monuments'])->firstWhere('id', 'Q4242');
        $this->assertNotNull($laid, json_encode($notes['monuments']));
        $this->assertArrayNotHasKey('skipped', $laid);
        // the monument was laid as a relief of its own heights: what stood free and thinner than a line was made thicker or cut
        $this->assertGreaterThan(0, $laid['mended']['thickened'] + $laid['mended']['cut'], json_encode($laid['mended']));
        $this->assertArrayNotHasKey('monuments_dropped', $notes);
        $this->assertSame([[], 0], [$notes['printable']['empty'], $notes['printable']['floating']]);
        $this->assertSame(['closed' => true, 'bad_edges' => 0, 'shells' => 1], $notes['mesh']);
        // what the estimate of the time is counted from, and the design light enough for the colours page
        $this->assertGreaterThan(10, $notes['print']['wall_m']);
        $this->assertGreaterThan(50, $notes['print']['layers']);
        $this->assertLessThanOrEqual(1500000, $notes['design']['triangles']);

        // the same look at the finished file, as the slicer would see it
        $python = app(PythonTool::class);
        $stl = Storage::disk('models')->path($file->storage_path);
        $seen = $python->runScript('map_measured.py', ['check', $stl], 300);
        $this->assertSame([true, []], [$seen['ok'], $seen['empty']], json_encode($seen));

        // and it does see the fault: a plate, a needle 0.2 mm wide and a block on it – nothing printable from 5 to 8 mm
        $bad = sys_get_temp_dir().'/mp_map_check_'.uniqid().'.stl';
        File::put($bad, self::boxes([[0, 0, 0, 30, 30, 5], [14.9, 14.9, 4.9, 15.1, 15.1, 8.1], [13, 13, 8, 17, 17, 10]]));
        $seen = $python->runScript('map_measured.py', ['check', $bad], 60);
        @unlink($bad);
        $this->assertFalse($seen['ok']);
        $this->assertCount(1, $seen['empty']);
        $this->assertEqualsWithDelta(5.0, $seen['empty'][0][0], 0.15);
        $this->assertEqualsWithDelta(8.0, $seen['empty'][0][1], 0.15);
    }

    public function test_a_photograph_that_may_not_be_reworked_is_passed_over(): void
    {
        $this->needsPython();
        // the first photograph forbids derived works: the model is made after the second one, and says so
        $this->fakeServices(landmarks: self::church(), photos: ['Kostel.jpg' => 'CC BY-ND 4.0', 'Kostel zezadu.jpg' => 'CC BY 4.0']);
        [$file, $info] = $this->make();
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $this->assertSame(1, $this->made);
        $meta = json_decode((string) file_get_contents(MapMonuments::root().'/Q4242/meta.json'), true);
        $this->assertSame(['Kostel zezadu.jpg', 'CC BY 4.0'], [$meta['photo'], $meta['credit']['licence']]);

        // a library model whose photograph turns out not to allow it is left out: the measured roof stays
        File::put(MapMonuments::root().'/Q4242/meta.json', (string) json_encode(['credit' => ['derivatives' => false] + $meta['credit']] + $meta));
        [$file] = $this->make(['plate' => '250']);
        $this->assertSame([], $file->tool_params['notes']['monuments']);
        $this->assertSame('licence', $file->tool_params['notes']['monuments_made'][0]['skipped']);

        // only what asks for the author's name at most: share-alike (and the like) is passed over too (round 3)
        foreach (['CC BY 4.0' => true, 'CC BY 2.0' => true, 'CC0' => true, 'CC0 1.0' => true, 'Public domain' => true, 'PD-old' => true, 'CC BY-SA 3.0' => false, 'CC BY-SA 4.0' => false, 'CC-BY-SA-4.0' => false, 'GFDL' => false, 'FAL' => false, 'CC BY-ND 2.0' => false, 'CC BY-NC-SA 4.0' => false, 'CC BY-NC-ND 4.0' => false, '' => false, 'All rights reserved' => false] as $licence => $free) {
            $this->assertSame($free, MapMonuments::free((string) $licence), (string) $licence);
        }
    }

    public function test_a_landmark_with_no_free_photograph_keeps_its_measured_roof(): void
    {
        $this->needsPython();
        // share-alike is not free enough either: with only such photographs nothing is made
        $this->fakeServices(landmarks: self::church(), photos: ['Kostel.jpg' => 'CC BY-NC-ND 4.0', 'Kostel 2.jpg' => 'CC BY-SA 4.0']);
        [$file, $info] = $this->make();
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        $this->assertSame([0, []], [$this->made, $file->tool_params['notes']['monuments']]);
        $this->assertNull(MapMonuments::modelOf('Q4242'));
        $this->assertGreaterThanOrEqual(10, $file->tool_params['notes']['buildings']);
    }

    /**
     * "Generátor památek má brát dominanty, ne křížky" (Roman, 6 Dec 2026): on prod seven models were wayside crosses and a
     * column, made after CC0 photographs, while the cathedral's only Wikidata photograph is share-alike. Now the church comes
     * first, its photograph is looked for further (the Wikipedia article's picture, Commons' pictures of the item: not of
     * its inside, with sky over it), and a cross too small on the plate is not generated at all.
     */
    public function test_the_generator_takes_the_dominants_with_a_free_photograph_found_further_and_no_small_cross(): void
    {
        $this->needsPython();
        config(['maps.monuments.least_mm' => 10.0]);      // 1 : 830 here: a cross of 6 m is 7 mm, the church some 26 mm
        $picture = function (bool $sky): string {
            $im = imagecreatetruecolor(320, 240);
            imagefilledrectangle($im, 0, 0, 319, 239, imagecolorallocate($im, 120, 90, 70));
            if ($sky) {
                imagefilledrectangle($im, 0, 0, 319, 80, imagecolorallocate($im, 110, 160, 225));
            }
            ob_start();
            imagejpeg($im, null, 90);

            return (string) ob_get_clean();
        };
        // Commons: the item's pictures (one of the inside, one of the outside from the Wikipedia article), their licences
        $files = [
            'Kostel.jpg' => ['CC BY-SA 4.0', 3000, 2000, ''],
            'Kostel uvnitř 1.jpg' => ['CC BY 4.0', 4000, 3000, 'Category:Interior of kostel svaté Zkoušky'],
            'Kostel venku.jpg' => ['CC BY 4.0', 2400, 1800, 'Category:Kostel svaté Zkoušky'],
            'Kříž.jpg' => ['CC0', 2000, 1500, ''],
        ];
        $page = fn (string $f) => ['title' => 'File:'.$f, 'imageinfo' => [['width' => $files[$f][1], 'height' => $files[$f][2], 'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:'.$f,
            'extmetadata' => ['Artist' => ['value' => 'Jan Fotograf'], 'LicenseShortName' => ['value' => $files[$f][0]], 'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/']]]],
            'categories' => $files[$f][3] ? [['title' => $files[$f][3]]] : []];
        Http::fake([
            'www.wikidata.org/*' => Http::response((string) json_encode(['entities' => [
                'Q4242' => ['claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => 'Kostel.jpg']]]], 'P373' => [['mainsnak' => ['datavalue' => ['value' => 'Kostel svaté Zkoušky']]]],
                    'P31' => [['mainsnak' => ['datavalue' => ['value' => ['id' => 'Q16970']]]]]], 'sitelinks' => ['cswiki' => ['title' => 'Kostel svaté Zkoušky']]],
                'Q4343' => ['claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => 'Kříž.jpg']]]]], 'sitelinks' => []],
            ]]), 200),
            'cs.wikipedia.org/*' => Http::response((string) json_encode(['query' => ['pages' => [['title' => 'Kostel svaté Zkoušky', 'pageprops' => ['page_image_free' => 'Kostel_venku.jpg']]]]]), 200),
            'commons.wikimedia.org/w/api.php*' => function ($request) use ($files, $page) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $titles = match (true) {
                    ($q['generator'] ?? '') === 'search' => ['Kostel uvnitř 1.jpg'],
                    ($q['generator'] ?? '') === 'categorymembers' => [],
                    default => array_map(fn ($t) => preg_replace('/^File:/', '', $t), explode('|', (string) ($q['titles'] ?? ''))),
                };

                return Http::response((string) json_encode(['query' => ['pages' => array_map($page, array_values(array_intersect($titles, array_keys($files))))]]), 200);
            },
            'commons.wikimedia.org/wiki/Special:FilePath/*' => fn ($request) => Http::response($picture(str_contains(urldecode($request->url()), 'venku')), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        [$lat, $lon] = self::HOUSE;
        $cross = ['type' => 'node', 'id' => 2, 'lat' => $lat - 0.0004, 'lon' => $lon - 0.0003, 'tags' => ['historic' => 'wayside_cross', 'name' => 'Křížek', 'wikidata' => 'Q4343']];
        $this->fakeServices(landmarks: [$cross, ...self::church()]);
        $asked = [];
        MapMonuments::$makeUsing = function (array $landmark, string $dir) use (&$asked): ?string {
            $asked[] = $landmark['id'];
            File::put($dir.'/made.stl', self::block());

            return $dir.'/made.stl';
        };

        [$file, $info] = $this->make();
        $this->assertSame('ready', $info['status'], (string) ($info['error'] ?? ''));
        // only the church was generated, after the photograph of its outside that may be reworked
        $this->assertSame(['Q4242'], $asked);
        $meta = json_decode((string) file_get_contents(MapMonuments::root().'/Q4242/meta.json'), true);
        $this->assertSame(['Kostel venku.jpg', 'CC BY 4.0', 'wikipedia'], [$meta['photo'], $meta['credit']['licence'], $meta['photo_from']]);
        $made = collect($file->tool_params['notes']['monuments_made']);
        $this->assertSame('generated', $made->firstWhere('id', 'Q4242')['from']);
        // the cross is too small on this plate for a model of its own: none is made, the report says why
        $this->assertSame('small', $made->firstWhere('id', 'Q4343')['skipped']);
        $this->assertNull(MapMonuments::modelOf('Q4343'));
        // the inside was never looked at as the photograph: only the outside's thumbnail was fetched
        Http::assertNotSent(fn ($request) => str_contains(urldecode($request->url()), 'Special:FilePath/Kostel_uvnitř'));

        // the order: a dominant before anything smaller, whatever the number of articles
        $this->assertSame(['a cathedral' => 5, 'a wayside shrine' => 0], array_intersect_key(MapMonuments::RANK, ['a cathedral' => 1, 'a wayside shrine' => 1]));
        $this->assertSame(4, MapMonuments::RANK_CLASSES['Q543654'], 'a town hall');
    }

    public function test_the_caps_and_a_failed_maker_leave_the_measured_roof(): void
    {
        $this->needsPython();
        $this->fakeServices(landmarks: self::church());

        // no new model allowed for a map: the church keeps its measured roof
        config(['maps.monuments.per_map' => 0]);
        [$file] = $this->make();
        $this->assertSame([0, []], [$this->made, $file->tool_params['notes']['monuments']]);

        // none allowed today
        config(['maps.monuments.per_map' => 2, 'maps.monuments.per_day' => 0]);
        [$file] = $this->make(['ground' => '1']);
        $this->assertSame([0, []], [$this->made, $file->tool_params['notes']['monuments']]);

        // the maker fails: the map is made all the same, and the landmark is not tried again for a while
        config(['maps.monuments.per_day' => 6]);
        MapMonuments::$makeUsing = function () {
            $this->made++;

            return null;
        };
        [$file, $info] = $this->make(['ground' => '2']);
        $this->assertSame('ready', $info['status']);
        $this->assertSame([1, []], [$this->made, $file->tool_params['notes']['monuments']]);
        $this->assertSame('failed', $file->tool_params['notes']['monuments_made'][0]['from']);
        $this->assertGreaterThanOrEqual(10, $file->tool_params['notes']['buildings']);
        [$file] = $this->make(['plate' => '250']);
        $this->assertSame(1, $this->made, 'not tried again');

        // the switch off: no landmark is looked for
        config(['maps.monuments.enabled' => false]);
        $before = count(Http::recorded());
        $this->assertSame(['models' => [], 'report' => []], app(MapMonuments::class)->forWindow(49.677701, 13.391149, 150));
        $this->assertSame($before, count(Http::recorded()));
    }

    public function test_the_page_the_picture_of_the_window_and_the_address_search(): void
    {
        $this->fakeServices();
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $locale => $prefix) {
            $html = $this->get($prefix.'/tools/map')->assertOk()->getContent();
            app()->setLocale($locale);
            foreach (['o.type.place', 'o.type.place.hint', 'c.plate', 'c.ground', 'flag.trees', 'flag.monuments', 't.name.place', 'one_colour', 'colors.hint.place', 'attribution.cuzk', 'part.ground', 'part.field', 'part.paved', 'part.roof_red', 'part.roof_dark', 'part.monuments', 'part.trees'] as $key) {
                $this->assertNotSame('map.'.$key, __('map.'.$key), $locale.' '.$key);
                // (the source line carries the year: the page says it as App\Support\CuzkCredit words it)
                $this->assertStringContainsString(e($key === 'attribution.cuzk' ? CuzkCredit::line() : __('map.'.$key)), $html, $locale.' '.$key);
            }
            foreach (['stage.heights', 'stage.photo', 'stage.outlines', 'stage.monument', 'stage.roofs', 'stage.monuments', 'stage.trees', 'stage.grid', 'stage.solid', 'queued.place', 'facts.place', 'facts.place.monuments',
                'method.measured', 'method.osm', 'method.osm.outside', 'place.preview.facts.place', 'place.preview.facts.osm', 'place.moved', 'project.colours', 'error.cuzk_down', 'error.no_measurements', 'o.side.150', 'o.side.250'] as $key) {
                $this->assertNotSame('map.'.$key, __('map.'.$key), $locale.' '.$key);
            }
            $this->assertStringContainsString('ČÚZK, '.now()->year, $html);
            $this->assertStringContainsString(e(CuzkCredit::TERMS), $html);
            $this->assertStringContainsString('CC BY 4.0', $html);
            // the place from measurements is what the page opens with; its sizes and plates are offered
            $this->assertMatchesRegularExpression('/data-choice="type" value="place"[^>]*checked/', $html);
            foreach (['150', '250', '500', '1000'] as $side) {
                $this->assertStringContainsString('data-choice="side" value="'.$side.'"', $html);
            }
            foreach (['180', '250', '350'] as $plate) {
                $this->assertStringContainsString('data-choice="plate" value="'.$plate.'"', $html);
            }
            // no text of the page is a bare key
            $this->assertDoesNotMatchRegularExpression('/>\s*map\.[a-z_.]+\s*</', $html);
        }
        app()->setLocale('cs');
        $this->assertStringStartsWith('Tiskneme v jedné barvě', __('map.one_colour'));

        // the picture of a place's window: the survey's aerial photograph, with the scale
        $r = $this->post('/api/tools/map/preview', ['params' => self::PLACE])->assertOk();
        $this->assertSame('image/jpeg', $r->headers->get('Content-Type'));
        $this->assertSame(['method' => 'measured', 'scale' => '1 : 830'], json_decode((string) $r->headers->get('X-Map-Meta'), true));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'ORTOFOTO/MapServer/export') && str_contains(urldecode($request->url()), 'size=600,600'));

        // a click in the picture: its point of the window
        [$lat, $lon] = MapCuzk::pointAt(49.677701, 13.391149, 150, 0.5, 0.5);
        $this->assertEqualsWithDelta(49.677701, $lat, 1e-6);
        $this->assertEqualsWithDelta(13.391149, $lon, 1e-6);
        [$north] = MapCuzk::pointAt(49.677701, 13.391149, 150, 0.5, 0.0);
        $this->assertEqualsWithDelta(75 / 111320, $north - 49.677701, 2e-5);

        // a Czech address with a house number comes first, from the register of addresses
        $places = $this->postJson('/api/tools/map/places', ['q' => 'Útušice 42'])->assertOk()->json('places');
        $this->assertSame(['č.ev. 42, 33209 Útušice', 'address', 49.677782], [$places[0]['name'], $places[0]['kind'], $places[0]['lat']]);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'RUIAN/MapServer/1/query') && str_contains(urldecode($request->url()), 'cislodomovni = 42') && str_contains(urldecode($request->url()), "LIKE '%ÚTUŠICE%'"));
        // an address written with a comma after the house number, as people write it, asks the register too
        $this->postJson('/api/tools/map/places', ['q' => 'Akátová 435, Štěnovice'])->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'RUIAN/MapServer/1/query') && str_contains(urldecode($request->url()), 'cislodomovni = 435') && str_contains(urldecode($request->url()), "LIKE '%ŠTĚNOVICE%'"));
        // coordinates and plain names do not ask the register
        $before = count(Http::recorded(fn ($request) => str_contains($request->url(), 'RUIAN/MapServer/1')));
        $this->postJson('/api/tools/map/places', ['q' => '49.6777, 13.3911'])->assertOk();
        $this->postJson('/api/tools/map/places', ['q' => 'Plzeň'])->assertOk();
        $this->assertSame($before, count(Http::recorded(fn ($request) => str_contains($request->url(), 'RUIAN/MapServer/1'))));
    }
}

/** A provider of another country as the test imagines it: it covers Vienna, knows one address and has no measurements. */
final class MapMeasuredTestProvider implements MapProvider
{
    public function key(): string
    {
        return 'test';
    }

    public static function covers(float $lat, float $lon): bool
    {
        return $lat < 48.5;
    }

    public function resolution(): float
    {
        return 1.0;
    }

    public function attribution(): string
    {
        return '© Test';
    }

    public function sources(float $lat, float $lon, int $sideM, ?callable $stage = null): array
    {
        throw new MapDataUnavailable('no_measurements');
    }

    public function sourcesOfBox(array $box, int $n, ?callable $stage = null): array
    {
        throw new MapDataUnavailable('no_measurements');
    }

    public function groundOfBox(array $box, int $n): array
    {
        throw new MapDataUnavailable('no_measurements');
    }

    public function aerial(float $lat, float $lon, int $sideM, int $px = 600): string
    {
        throw new MapDataUnavailable('no_measurements');
    }

    public function aerialOfBox(array $box, int $w, int $h): string
    {
        throw new MapDataUnavailable('no_measurements');
    }

    public function addresses(string $q): array
    {
        return [['name' => $q, 'kind' => 'address', 'country' => 'AT', 'display' => $q, 'lat' => 48.2082, 'lon' => 16.3738]];
    }

    public function municipality(float $lat, float $lon): ?array
    {
        return null;
    }

    public function buildingPoints(array $obec): array
    {
        return [];
    }
}
