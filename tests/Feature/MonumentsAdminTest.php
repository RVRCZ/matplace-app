<?php

namespace Tests\Feature;

use App\Domain\Tools\MapData;
use App\Domain\Tools\MapMonuments;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The monuments of the maps in the admin (/admin/farm/monuments, docs/W.md section 23). Roman, 7 Dec 2026: "Generovat
 * automaticky. V adminu nové památky mít jako schválené." A new monument is approved as it is made, with what the page
 * shows; a rejected one is laid on no map and not generated again; "Vrátit" lets it back. Nothing is generated for real:
 * the maker of the test stands in for the photo → picture → Tripo chain, the services answer from texts written here.
 */
class MonumentsAdminTest extends TestCase
{
    use RefreshDatabase;

    /** a church of the window (a way with its box) and the window's middle */
    private const CHURCH = [49.677782, 13.391476];

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        MapData::$root = storage_path('framework/testing/maps-monuments-admin');
        File::deleteDirectory(MapData::$root);
        Http::preventStrayRequests();
        $this->made = 0;
        MapMonuments::$makeUsing = function (array $landmark, string $dir): ?string {
            $this->made++;
            // a binary STL of one triangle, padded over the library's least size
            File::put($dir.'/made.stl', str_pad('test', 80).pack('V', 1).str_repeat("\0", 50).str_repeat("\0", 1200));
            File::put($dir.'/photo.jpg', 'jpeg');

            return $dir.'/made.stl';
        };
        [$lat, $lon] = self::CHURCH;
        Http::fake([
            'overpass-api.de/*' => Http::response((string) json_encode(['elements' => [[
                'type' => 'way', 'id' => 1, 'bounds' => ['minlat' => $lat - 0.0001, 'minlon' => $lon - 0.00012, 'maxlat' => $lat + 0.0001, 'maxlon' => $lon + 0.00012],
                'tags' => ['building' => 'church', 'amenity' => 'place_of_worship', 'name' => 'kostel svaté Zkoušky', 'wikidata' => 'Q4242'],
            ]]]), 200),
            'www.wikidata.org/*' => Http::response((string) json_encode(['entities' => ['Q4242' => [
                'claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => 'Kostel.jpg']]]]], 'sitelinks' => ['cswiki' => []],
            ]]]), 200),
            'commons.wikimedia.org/w/api.php*' => Http::response((string) json_encode(['query' => ['pages' => [['title' => 'File:Kostel.jpg', 'imageinfo' => [[
                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Kostel.jpg',
                'extmetadata' => ['Artist' => ['value' => 'Jan Fotograf'], 'LicenseShortName' => ['value' => 'CC BY 4.0'], 'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/by/4.0']],
            ]]]]]]), 200),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(MapData::root());
        MapData::$root = null;
        MapMonuments::$makeUsing = null;
        parent::tearDown();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    /** The monuments of the window as a map of `$file` asks for them (1.2 mm a metre: the church some 27 mm). */
    private function window(?ModelFile $file = null): array
    {
        $context = $file ? ['subject_type' => 'model_file', 'subject_id' => $file->id, 'user_id' => $file->owner_user_id] : [];

        return app(MapMonuments::class)->forWindow(49.677701, 13.391149, 150, null, $context, 1.2);
    }

    public function test_a_new_monument_is_approved_with_what_the_admin_shows(): void
    {
        $owner = User::factory()->create(['email' => 'mapar@example.com']);
        $file = ModelFile::factory()->create(['owner_user_id' => $owner->id]);
        $out = $this->window($file);

        $this->assertSame(1, $this->made);
        $this->assertSame('Q4242', $out['models'][0]['id']);
        $meta = MapMonuments::metaOf('Q4242');
        $this->assertSame(MapMonuments::APPROVED, $meta['status']);
        $this->assertSame(['kostel svaté Zkoušky', 'Kostel.jpg', 'CC BY 4.0', 'Jan Fotograf'], [$meta['name'], $meta['photo'], $meta['credit']['licence'], $meta['credit']['author']]);
        $this->assertSame(['subject_type' => 'model_file', 'subject_id' => $file->id, 'user_id' => $owner->id], $meta['made_for']);
        $this->assertNotEmpty($meta['made_at']);
        $this->assertFalse(MapMonuments::rejected('Q4242'));

        // the page: the monument approved, its photograph, the map it was made for and its order, the one button
        $order = FarmOrder::factory()->create(['model_file_id' => $file->id]);
        $page = $this->actingAs($this->admin())->get('/admin/farm/monuments')->assertOk()
            ->assertSee('Památky na mapách')->assertSee('kostel svaté Zkoušky')->assertSee('https://www.wikidata.org/wiki/Q4242', false)
            ->assertSee('Schváleno')->assertSee('Zamítnout')->assertDontSee('Vrátit')
            ->assertSee('Kostel.jpg')->assertSee('CC BY 4.0')->assertSee('Jan Fotograf')
            ->assertSee('soubor #'.$file->id)->assertSee('mapar@example.com')->assertSee(route('admin.farm.orders.show', $order), false);
        $page->assertSee(route('admin.farm.monuments.file', ['Q4242', 'photo.jpg']), false);
        $this->get(route('admin.farm.monuments.file', ['Q4242', 'photo.jpg']))->assertOk();
        $this->get('/admin/farm/monuments/Q4242/model.stl')->assertNotFound();
    }

    public function test_a_rejected_monument_is_laid_on_no_map_and_not_made_again_and_vratit_lets_it_back(): void
    {
        $this->window();
        $this->assertSame(1, $this->made);
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/farm/monuments/Q4242/reject')->assertRedirect();
        $this->assertTrue(MapMonuments::rejected('Q4242'));
        $this->assertSame($admin->email, MapMonuments::metaOf('Q4242')['status_by']);
        $this->assertSame('kostel svaté Zkoušky', MapMonuments::metaOf('Q4242')['name'], 'the rest of meta.json stays');

        // the next map: no model laid, none generated, the report says why
        $out = $this->window();
        $this->assertSame([], $out['models']);
        $this->assertSame([['id' => 'Q4242', 'name' => 'kostel svaté Zkoušky', 'skipped' => 'rejected']], $out['report']);
        $this->assertSame(1, $this->made);
        // not even when its model is gone from the library: a rejected monument is never generated again by itself
        File::delete(MapMonuments::root().'/Q4242/model.stl');
        $this->assertSame([], $this->window()['models']);
        $this->assertSame(1, $this->made);
        File::put(MapMonuments::root().'/Q4242/model.stl', str_repeat("\0", 1400));

        $this->get('/admin/farm/monuments')->assertOk()->assertSee('Zamítnuto')->assertSee('Vrátit')->assertDontSee('>Zamítnout<', false);

        // "Vrátit": approved again and laid from the library, nothing generated
        $this->post('/admin/farm/monuments/Q4242/restore')->assertRedirect();
        $this->assertFalse(MapMonuments::rejected('Q4242'));
        $out = $this->window();
        $this->assertSame('Q4242', $out['models'][0]['id']);
        $this->assertSame('library', $out['report'][0]['from']);
        $this->assertSame(1, $this->made);

        $this->post('/admin/farm/monuments/Q999/reject')->assertNotFound();
    }

    public function test_the_monuments_of_before_show_as_approved_whatever_their_meta_lacks(): void
    {
        // as on the server: models put in by hand or made before the admin, with a meta.json of a few fields or none
        foreach (['Q378455' => ['name' => 'Mariánský sloup', 'photo' => 'MarianskySloup.png', 'credit' => ['licence' => 'Public domain', 'author' => 'admin']], 'Q66051873' => null] as $qid => $meta) {
            File::ensureDirectoryExists(MapMonuments::root().'/'.$qid);
            File::put(MapMonuments::root().'/'.$qid.'/model.stl', str_pad('x', 80).pack('V', 7).str_repeat("\0", 1400));
            if ($meta) {
                File::put(MapMonuments::root().'/'.$qid.'/meta.json', (string) json_encode($meta));
            }
        }
        $rows = collect(MapMonuments::library())->keyBy('id');
        $this->assertSame([MapMonuments::APPROVED, MapMonuments::APPROVED], [$rows['Q378455']['status'], $rows['Q66051873']['status']]);
        $this->assertSame(7, $rows['Q378455']['triangles']);

        $this->actingAs($this->admin())->get('/admin/farm/monuments')->assertOk()
            ->assertSee('Mariánský sloup')->assertSee('Q66051873')->assertSee('Public domain')->assertSee('neznámo')
            ->assertSeeInOrder(['Schváleno', 'Schváleno']);
        // the one without meta.json can be rejected too: its meta.json is written then
        $this->post('/admin/farm/monuments/Q66051873/reject')->assertRedirect();
        $this->assertTrue(MapMonuments::rejected('Q66051873'));
    }

    public function test_the_page_is_for_admins_only(): void
    {
        File::ensureDirectoryExists(MapMonuments::root().'/Q4242');
        File::put(MapMonuments::root().'/Q4242/model.stl', str_repeat("\0", 1400));

        $this->get('/admin/farm/monuments')->assertRedirect(route('login'));
        // a signed-in visitor who is no admin is sent to the account with the role's message (EnsureRole), never the page
        $user = User::factory()->create();
        $this->actingAs($user)->get('/admin/farm/monuments')->assertRedirect(route('account'))->assertSessionHas('error');
        $this->actingAs($user)->post('/admin/farm/monuments/Q4242/reject');
        $this->assertFalse(MapMonuments::rejected('Q4242'), 'nobody but an admin rejects');
        $this->actingAs($user)->get('/admin/farm/monuments/Q4242/photo.jpg')->assertRedirect(route('account'));
    }
}
