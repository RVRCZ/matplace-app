<?php

namespace Tests\Feature;

use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapData;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * A map of a place from measurements on its order page (docs/W.md section 13): the strength (10 % infill) and the
 * supports (none) are facts, not choices, in the page and on the server; the words with a count have the form the
 * language asks for; a place the geocoder found is never named by a raw OpenStreetMap tag.
 */
final class MapOrderPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create();
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true]);
    }

    /** The order of an uploaded solid; with `$map` the file is a map of a place built from measurements. */
    private function order(bool $map, array $with = []): FarmOrder
    {
        $path = sys_get_temp_dir().'/mp_map_order_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'map.stl', null, null, true)])->assertCreated()->json('file.uuid');
        if ($map) {
            ModelFile::where('uuid', $uuid)->firstOrFail()->forceFill(['origin' => 'tool', 'origin_ref' => MapBuilder::KIND, 'tool_params' => ['type' => 'place', 'notes' => ['method' => 'measured']]])->save();
        }
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid] + $with)->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    public function test_the_strength_and_the_supports_of_a_measured_map_are_facts_on_the_page_and_on_the_server(): void
    {
        $order = $this->order(true, ['strength' => 'high', 'supports' => 'auto']);
        $this->assertSame(['low', 'off'], [$order->strength, $order->supports]);

        $page = $this->actingAs($this->user)->get('/farm/orders/'.$order->token)->assertOk()->getContent();
        $this->assertStringContainsString('id="farm-map-print"', $page);
        $this->assertStringContainsString(e(__('farm.map_order.fixed_reason')), $page);
        $this->assertStringNotContainsString('data-group="strength"', $page);
        $this->assertStringNotContainsString('data-group="supports"', $page);
        $this->assertStringNotContainsString('id="farm-adv-infill"', $page);
        $this->assertStringContainsString('data-group="quality"', $page);
        // "no supports" is not the customer's wish here (the words go to the script with their accents escaped: the plain parts)
        $this->assertStringContainsString(', mapa je nepot', $page);
        $this->assertStringNotContainsString(', na va', $page);
        foreach (['cs', 'en', 'es'] as $locale) {
            foreach (['supports_off', 'fixed_title', 'fixed_reason', 'price_final', 'dispatch', 'tl_print', 'tl_dispatch', 'step_order_hint', 'pay', 'pay_card', 'preparing_paid'] as $key) {
                $this->assertNotSame("farm.map_order.$key", __("farm.map_order.$key", [], $locale), "$locale $key");
            }
        }
        app()->setLocale('cs');
        $this->assertStringNotContainsString('na vaše přání', __('farm.map_order.supports_off'));

        // a request that asks for another strength, supports or infill all the same: the map keeps its own
        $state = $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'fine', 'strength' => 'high', 'unit' => 'mm', 'supports' => 'auto', 'settings' => ['infill' => 80, 'walls' => 3]])->assertOk()->json();
        $order->refresh();
        $this->assertSame(['fine', 'low', 'off'], [$order->quality, $order->strength, $order->supports]);
        $this->assertSame(['low', 'off'], [$state['strength'], $state['supports_mode']]);
        $this->assertArrayNotHasKey('infill', (array) $order->print_settings);
        $this->assertSame(3, (int) ($order->print_settings['walls'] ?? 0));
    }

    public function test_any_other_order_keeps_its_choices(): void
    {
        $order = $this->order(false);
        $page = $this->actingAs($this->user)->get('/farm/orders/'.$order->token)->assertOk()->getContent();
        $this->assertStringNotContainsString('id="farm-map-print"', $page);
        $this->assertStringContainsString('data-group="strength"', $page);
        $this->assertStringContainsString('data-group="supports"', $page);
        $this->assertStringContainsString('id="farm-adv-infill"', $page);
        $this->assertStringContainsString(e(__('farm.order.price_final')), $page);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'high', 'unit' => 'mm', 'supports' => 'auto'])->assertOk();
        $order->refresh();
        $this->assertSame(['high', 'auto'], [$order->strength, $order->supports]);
    }

    public function test_counts_read_right_in_czech_and_the_other_languages(): void
    {
        app()->setLocale('cs');
        $this->assertStringContainsString('1 díl ', MapBuilder::many('map.order.note', 1, ['name' => 'X', 'mm' => 180, 'grid' => '1 × 1']));
        $this->assertStringContainsString('2 díly ', MapBuilder::many('map.order.note', 2, ['name' => 'X', 'mm' => 180, 'grid' => '2 × 1']));
        $this->assertStringContainsString('10 dílů ', MapBuilder::many('map.order.note', 10, ['name' => 'X', 'mm' => 180, 'grid' => '4 × 4']));
        $this->assertStringContainsString('nejvýš 3 mapy za den', MapBuilder::many('map.error.daily_limit', 3, ['h' => 24]));
        $this->assertStringContainsString('nejvýš 20 map za den', MapBuilder::many('map.error.daily_limit', 20, ['h' => 24]));
        $this->assertStringContainsString('asi :n den.', __('farm.giant.days_map.one'));
        $this->assertStringContainsString('asi :n dny.', __('farm.giant.days_map.few'));
        $this->assertStringContainsString('asi :n dní.', __('farm.giant.days_map'));
        foreach (['tiles.go', 'tiles.price', 'facts.tiles', 'place.preview.facts.tiles'] as $key) {
            $this->assertStringContainsString(':n díl ', str_replace(['(:n díl)', ':n díl:'], ':n díl ', __("map.$key.one")), $key);
            $this->assertStringContainsString(':n díly', __("map.$key.few"), $key);
        }
        foreach (['en' => ['1 tile ', '2 tiles '], 'es' => ['1 pieza ', '2 piezas ']] as $locale => [$one, $two]) {
            app()->setLocale($locale);
            $this->assertStringContainsString($one, MapBuilder::many('map.order.note', 1, ['name' => 'X', 'mm' => 180, 'grid' => '1 × 1']), $locale);
            $this->assertStringContainsString($two, MapBuilder::many('map.order.note', 2, ['name' => 'X', 'mm' => 180, 'grid' => '2 × 1']), $locale);
            $this->assertNotSame('farm.giant.days_map.one', __('farm.giant.days_map.one'));
        }
    }

    public function test_a_found_place_is_named_in_the_pages_words_never_by_a_raw_tag(): void
    {
        $this->assertSame('road', MapData::kindOf('pedestrian', 'highway'));
        $this->assertSame('road', MapData::kindOf('residential', 'highway'));
        $this->assertSame('road', MapData::kindOf('residential'));          // an answer kept from before: the class is not known any more
        $this->assertSame('tourism', MapData::kindOf('information', 'tourism'));
        $this->assertSame('village', MapData::kindOf('village', 'place'));
        $this->assertSame('shop', MapData::kindOf('bakery', 'shop'));
        $this->assertSame('place', MapData::kindOf('something_new', 'unknown_class'));
        $this->assertSame('place', MapData::kindOf(''));
        foreach (['cs', 'en', 'es'] as $locale) {
            foreach (MapData::KINDS as $kind) {
                $this->assertNotSame("map.kind.$kind", __("map.kind.$kind", [], $locale), "$locale $kind");
            }
        }
        // … and the page hands every one of those words to its script
        $html = $this->get('/tools/map')->assertOk()->getContent();
        foreach (MapData::KINDS as $kind) {
            $this->assertStringContainsString('map.kind.'.$kind, $html, $kind);
        }
        $this->assertStringContainsString('id="map-more"', $html);
    }
}
