<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The window of a place moved before it is built (Roman, 6 Dec 2026): dragged in the aerial photograph or by the arrows a
 * quarter of the side to the north, south, east or west. The server moves the centre by metres and keeps it inside Czechia
 * by the same check as coordinates typed (MapPlaceSearch::country): a centre beyond the border is refused.
 */
final class MapMoveTest extends TestCase
{
    use RefreshDatabase;

    private const OBEC = 'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/12/query*';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_the_centre_moves_by_metres_and_stays_a_place_of_the_map(): void
    {
        Http::fake([self::OBEC => Http::response(['features' => [['attributes' => ['kod' => 558427, 'nazev' => 'Štěnovice']]]])]);
        // a quarter of 1 km to the north and to the east of the centre
        $place = $this->postJson('/api/tools/map/move', ['lat' => 49.6712, 'lon' => 13.3987, 'north_m' => 250, 'east_m' => 250])->assertOk()->json('place');
        $this->assertEqualsWithDelta(49.6712 + 250 / 111320, $place['lat'], 1e-6);
        $this->assertEqualsWithDelta(13.3987 + 250 / (111320 * cos(deg2rad(49.6712))), $place['lon'], 1e-6);
        $this->assertSame(['point', 'Česko'], [$place['kind'], $place['country']]);
        $this->assertSame(sprintf('%.5f, %.5f', $place['lat'], $place['lon']), $place['name']);
        $this->assertStringContainsString('Štěnovice', $place['display']);
        // to the south and the west: negative metres; nothing moved is the same point
        $back = $this->postJson('/api/tools/map/move', ['lat' => $place['lat'], 'lon' => $place['lon'], 'north_m' => -250, 'east_m' => -250])->assertOk()->json('place');
        $this->assertEqualsWithDelta(49.6712, $back['lat'], 1e-6);
        $this->assertEqualsWithDelta(13.3987, $back['lon'], 1e-6);
        $this->assertSame(49.6712, $this->postJson('/api/tools/map/move', ['lat' => 49.6712, 'lon' => 13.3987])->assertOk()->json('place.lat'));
    }

    public function test_a_centre_moved_beyond_the_border_is_refused_and_nonsense_is_not_read(): void
    {
        // beyond the country's box: nobody is asked
        Http::fake();
        $this->postJson('/api/tools/map/move', ['lat' => 48.57, 'lon' => 14.0, 'north_m' => -5000])->assertStatus(422)->assertJsonPath('error', 'outside')->assertJsonPath('message', __('map.move.outside'));
        Http::assertNothingSent();
        // inside the box, but the register has no municipality there (behind the border)
        Http::swap(new Factory);
        Http::fake([self::OBEC => Http::response(['features' => []])]);
        $this->postJson('/api/tools/map/move', ['lat' => 51.0504, 'lon' => 13.7373, 'east_m' => 100])->assertStatus(422)->assertJsonPath('error', 'outside');
        // more than a step of the largest window, or no centre at all
        $this->postJson('/api/tools/map/move', ['lat' => 49.6712, 'lon' => 13.3987, 'north_m' => 20000])->assertStatus(422);
        $this->postJson('/api/tools/map/move', ['north_m' => 100])->assertStatus(422);
        $this->postJson('/api/tools/map/move', ['lat' => 'x', 'lon' => 13.3987])->assertStatus(422);
    }

    public function test_the_pages_offer_the_arrows_in_three_languages(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $locale => $prefix) {
            $html = $this->get($prefix.'/tools/map')->assertOk()->getContent();
            foreach (['n', 's', 'e', 'w'] as $way) {
                $this->assertStringContainsString('data-map-move="'.$way.'"', $html, $locale);
                $this->assertStringContainsString(e(__('map.move.'.$way, [], $locale)), $html, $locale);
            }
            $this->assertStringContainsString('id="map-move-centre"', $html, $locale);
            $this->assertDoesNotMatchRegularExpression('/>\s*map\.move\.[a-z.]+\s*</', $html, $locale);
        }
    }
}
