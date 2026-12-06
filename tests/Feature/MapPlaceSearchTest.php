<?php

namespace Tests\Feature;

use App\Domain\Tools\MapPlaceSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The place of a map from measurements (/tools/map): the survey's own search of the Czech register (suggestions, the
 * one picked), and a pasted link or coordinates. The survey's services are faked with answers of the shape they gave
 * on 6 Dec 2026 (C:\tmp\map_search\cuzk_live_responses*.json): nothing here touches the network.
 */
class MapPlaceSearchTest extends TestCase
{
    use RefreshDatabase;

    private const SUGGEST = 'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/exts/GeocodeSOE/suggest*';

    private const FIND = 'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/exts/GeocodeSOE/find*';

    private const OBEC = 'ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/12/query*';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('map:cuzk');
        Http::preventStrayRequests();
    }

    /** `suggest` as the service answers "Štěnovice": every layer of the register, the municipality first. */
    private static function suggestions(): array
    {
        $s = fn (string $text, string $key, string $type) => ['text' => $text, 'magicKey' => $key, 'isCollection' => false, 'type' => $type];

        return ['suggestions' => [
            $s('Štěnovice (Plzeň-jih)', '12_2698', 'Obec'),
            $s('Štěnovice (Plzeň-jih)', '11_7498', 'CastObce'),
            $s('Štěnovice (Plzeň-jih)', '7_6283', 'KatastralniUzemi'),
            $s('Štěnovice (Plzeň-jih)', '6_11761', 'ZakladniSidelniJednotka'),
            $s('Štěnovice-průmyslová zóna (Plzeň-jih)', '6_11762', 'ZakladniSidelniJednotka'),
            $s('Štěnovický Borek (Plzeň-město)', '11_9001', 'CastObce'),
            $s('Luční, Štěnovice', '4_116225', 'Ulice'),
            $s('Farní, Štěnovice', '4_116122', 'Ulice'),
            $s('Polní, Štěnovice', '4_116161', 'Ulice'),
            $s('Selská, Štěnovice', '4_116127', 'Ulice'),
            $s('Lipová, Štěnovice', '4_116120', 'Ulice'),
            $s('Akátová 435, 33209 Štěnovice', '1_1409001', 'AdresniMisto'),
            $s('Akátová 436, 33209 Štěnovice', '1_1409002', 'AdresniMisto'),
            $s('Akátová 437, 33209 Štěnovice', '1_1409003', 'AdresniMisto'),
        ]];
    }

    /** `find` with a suggestion's key: the one place, WGS 84. */
    private static function found(string $name, string $type, float $lat, float $lon): array
    {
        $sr = ['wkid' => 4326, 'latestWkid' => 4326];

        return ['locations' => [['name' => $name, 'extent' => ['xmin' => $lon - 0.01, 'ymin' => $lat - 0.01, 'xmax' => $lon + 0.01, 'ymax' => $lat + 0.01, 'spatialReference' => $sr],
            'feature' => ['geometry' => ['x' => $lon, 'y' => $lat, 'spatialReference' => $sr],
                'attributes' => ['Addr_type' => '', 'Loc_name' => '', 'Type' => $type, 'City' => '', 'Country' => '', 'Match_addr' => $name, 'Score' => 100]]]], 'spatialReference' => $sr];
    }

    public function test_suggestions_are_municipalities_parts_streets_and_addresses_asked_once(): void
    {
        Http::fake([self::SUGGEST => Http::response(self::suggestions())]);
        $got = $this->postJson('/api/tools/map/suggest', ['q' => 'Štěnov'])->assertOk()->json('suggestions');
        // the layers the page does not offer are left out, a part named as its municipality too, eight at most
        $this->assertCount(MapPlaceSearch::SHOWN, $got);
        $this->assertSame(['text' => 'Štěnovice (Plzeň-jih)', 'key' => '12_2698', 'kind' => 'municipality'], $got[0]);
        $this->assertSame(['text' => 'Štěnovický Borek (Plzeň-město)', 'key' => '11_9001', 'kind' => 'part'], $got[1]);
        $this->assertSame(['text' => 'Luční, Štěnovice', 'key' => '4_116225', 'kind' => 'road'], $got[2]);
        $this->assertSame(['text' => 'Akátová 435, 33209 Štěnovice', 'key' => '1_1409001', 'kind' => 'address'], $got[7]);
        Http::assertSent(fn (Request $r) => $r['text'] === 'Štěnov' && $r['f'] === 'json' && $r->hasHeader('User-Agent'));
        // the same letters again (any case, spaces round them) ask nobody
        $this->postJson('/api/tools/map/suggest', ['q' => '  štěnov '])->assertOk()->assertJsonCount(MapPlaceSearch::SHOWN, 'suggestions');
        Http::assertSentCount(1);
        // one letter is no question
        $this->postJson('/api/tools/map/suggest', ['q' => 'Š'])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_nothing_found_is_an_empty_list_and_a_whole_name_is_tried_in_the_form_a_map_knows(): void
    {
        Http::fake([self::SUGGEST => fn (Request $r) => Http::response($r['text'] === 'Praha' ? ['suggestions' => [['text' => 'Praha', 'magicKey' => '12_3468', 'isCollection' => false, 'type' => 'Obec']]] : ['suggestions' => []])]);
        $this->postJson('/api/tools/map/suggest', ['q' => 'Xyzov'])->assertOk()->assertExactJson(['suggestions' => []]);
        // typed letters are asked as they are; the words of a wish ("mapa Prahy") as the name a map knows
        $this->postJson('/api/tools/map/suggest', ['q' => 'Prahy'])->assertOk()->assertJsonCount(0, 'suggestions');
        $this->postJson('/api/tools/map/suggest', ['q' => 'Prahy', 'whole' => true])->assertOk()->assertJsonPath('suggestions.0.key', '12_3468');
    }

    public function test_a_picked_suggestion_is_a_place_of_the_map(): void
    {
        Http::fake([self::FIND => fn (Request $r) => Http::response(match ($r['magicKey']) {
            '12_2698' => self::found('Štěnovice', 'Obec', 49.66894488329042, 13.404996794174599),
            '4_116225' => self::found('Luční, Štěnovice', 'Ulice', 49.66777300085863, 13.399591279493311),
            '1_1227720' => self::found('Klatovská třída 455/12, Jižní Předměstí, 30100 Plzeň', 'AdresniMisto', 49.74377067879352, 13.371942972990258),
            '1_1409784' => self::found('č.p. 4, 33209 Útušice', 'AdresniMisto', 49.6781, 13.3899),
            default => ['locations' => [], 'spatialReference' => ['wkid' => 4326]],
        })]);
        $place = $this->postJson('/api/tools/map/pick', ['key' => '12_2698', 'text' => 'Štěnovice (Plzeň-jih)'])->assertOk()->json('place');
        // the same shape the general search gives the page: the name for the map, what the visitor saw, the point
        $this->assertSame(['name' => 'Štěnovice', 'kind' => 'municipality', 'country' => 'Česko', 'display' => 'Štěnovice (Plzeň-jih)', 'lat' => 49.668945, 'lon' => 13.404997], $place);
        Http::assertSent(fn (Request $r) => $r['magicKey'] === '12_2698' && (int) $r['outSR'] === 4326 && $r['text'] === 'Štěnovice (Plzeň-jih)');
        $this->postJson('/api/tools/map/pick', ['key' => '4_116225', 'text' => 'Luční, Štěnovice'])->assertOk()->assertJsonPath('place.name', 'Luční')->assertJsonPath('place.kind', 'road');
        $this->postJson('/api/tools/map/pick', ['key' => '1_1227720', 'text' => 'Klatovská třída 455/12, Jižní Předměstí, 30100 Plzeň'])->assertOk()
            ->assertJsonPath('place.name', 'Klatovská třída 455/12')->assertJsonPath('place.kind', 'address')->assertJsonPath('place.lat', 49.743771);
        $this->postJson('/api/tools/map/pick', ['key' => '1_1409784', 'text' => 'č.p. 4, 33209 Útušice'])->assertOk()->assertJsonPath('place.name', 'č.p. 4, Útušice');
        // kept: the same suggestion picked again asks nobody
        $this->postJson('/api/tools/map/pick', ['key' => '12_2698', 'text' => 'Štěnovice (Plzeň-jih)'])->assertOk();
        Http::assertSentCount(4);
        // a key the register no longer has; a key that is none
        $this->postJson('/api/tools/map/pick', ['key' => '12_999999', 'text' => 'Nikde'])->assertStatus(404)->assertJsonPath('error', 'place_gone')->assertJsonPath('message', __('map.place.none.cuzk'));
        $this->postJson('/api/tools/map/pick', ['key' => '12_2698; drop', 'text' => 'x'])->assertStatus(422);
        $this->postJson('/api/tools/map/pick', ['key' => '12_2698'])->assertStatus(422);
    }

    public function test_a_search_that_does_not_answer_is_said_in_the_visitors_words(): void
    {
        $message = __('map.error.cuzk_search_down');
        $this->assertNotSame('map.error.cuzk_search_down', $message);
        // the server's error, an error told in the body of a 200 (as ArcGIS does), no answer in time, something that is no JSON
        foreach ([Http::response('', 500), Http::response(['error' => ['code' => 400, 'message' => 'Invalid URL', 'details' => []]]), fn () => throw new ConnectionException('cURL error 28: Operation timed out'), Http::response('<html>maintenance</html>')] as $i => $answer) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['ags.cuzk.cz/*' => $answer]);
            RateLimiter::clear('map:cuzk');
            $this->postJson('/api/tools/map/suggest', ['q' => 'Útušice '.$i])->assertStatus(503)->assertJsonPath('error', 'cuzk_search_down')->assertJsonPath('message', $message);
            $this->postJson('/api/tools/map/pick', ['key' => '12_805'.$i, 'text' => 'Útušice'])->assertStatus(503)->assertJsonPath('message', $message);
        }
        // a failure is not kept: the next question is asked again and answered
        Http::swap(new Factory);
        Http::fake([self::SUGGEST => Http::response(self::suggestions())]);
        RateLimiter::clear('map:cuzk');
        $this->postJson('/api/tools/map/suggest', ['q' => 'Útušice 0'])->assertOk()->assertJsonCount(MapPlaceSearch::SHOWN, 'suggestions');
    }

    public function test_the_survey_is_asked_at_most_four_times_a_second_and_a_busy_moment_is_said(): void
    {
        Http::fake([self::SUGGEST => Http::response(self::suggestions())]);
        // the slots of this second are taken (by measurements being fetched, say) and stay taken
        RateLimiter::shouldReceive('attempt')->andReturn(false);
        RateLimiter::shouldReceive('tooManyAttempts')->andReturn(false);
        RateLimiter::shouldReceive('hit', 'availableIn', 'clear', 'limiter', 'for')->andReturnNull();
        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/tools/map/suggest', ['q' => 'Plzeň'])->assertStatus(503)->assertJsonPath('error', 'busy')->assertJsonPath('message', __('map.error.busy'));
        Http::assertNothingSent();
    }

    public function test_the_endpoints_are_throttled(): void
    {
        Http::fake([self::SUGGEST => Http::response(self::suggestions()), self::OBEC => Http::response(['features' => [['attributes' => ['kod' => 558427, 'nazev' => 'Štěnovice']]]])]);
        for ($i = 0; $i < 90; $i++) {
            $this->postJson('/api/tools/map/suggest', ['q' => 'Štěnov'])->assertOk();
        }
        $this->postJson('/api/tools/map/suggest', ['q' => 'Štěnov'])->assertStatus(429);
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/tools/map/locate', ['text' => '49.6712, 13.3987'])->assertOk();
        }
        $this->postJson('/api/tools/map/locate', ['text' => '49.6712, 13.3987'])->assertStatus(429);
        // (the survey itself was asked twice: once for the letters, once for the point)
        Http::assertSentCount(2);
    }

    public function test_coordinates_and_a_link_of_a_map_site_become_the_same_place(): void
    {
        Http::fake([self::OBEC => Http::response(['features' => [['attributes' => ['kod' => 558427, 'nazev' => 'Štěnovice']]]])]);
        $want = ['name' => '49.67120, 13.39870', 'kind' => 'point', 'country' => 'Česko', 'display' => '49.67120, 13.39870 · Štěnovice', 'lat' => 49.6712, 'lon' => 13.3987];
        foreach (['49.6712, 13.3987', '49.6712N 13.3987E', 'N 49°40.272\' E 13°23.922\'', 'https://www.google.com/maps/@49.6712,13.3987,17z', 'https://mapy.cz/zakladni?x=13.3987&y=49.6712&z=17',
            'https://www.openstreetmap.org/#map=17/49.6712/13.3987'] as $text) {
            $this->assertSame($want, $this->postJson('/api/tools/map/locate', ['text' => $text])->assertOk()->json('place'), $text);
        }
        // only the survey was asked (which municipality the point lies in, once: the answer is kept); the link itself never
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'ags.cuzk.cz') && $r['geometry'] === '13.398700,49.671200' && $r['returnGeometry'] === 'false');
    }

    public function test_a_link_is_never_opened_and_what_cannot_be_read_is_refused_in_the_visitors_words(): void
    {
        Http::fake();
        foreach (['https://maps.app.goo.gl/AbCdEf123456' => 'short_link', 'https://mapy.cz/s/hazofubeka' => 'short_link', 'https://www.google.com/maps/place/%C5%A0t%C4%9Bnovice/' => 'link_without',
            'Štěnovice u Plzně' => 'no_coordinates', '49.6712' => 'no_coordinates'] as $text => $reason) {
            $message = __('map.link.'.$reason);
            $this->assertNotSame('map.link.'.$reason, $message);
            $this->postJson('/api/tools/map/locate', ['text' => $text])->assertStatus(422)->assertJsonPath('error', $reason)->assertJsonPath('message', $message);
        }
        $this->postJson('/api/tools/map/locate', ['text' => ''])->assertStatus(422);
        $this->postJson('/api/tools/map/locate', ['text' => str_repeat('a', 2001)])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_a_place_outside_czechia_is_refused(): void
    {
        // far away: the country's box says so, nobody is asked
        Http::fake();
        foreach (['48.8584, 2.2945', 'https://www.google.com/maps/@40.7128,-74.0060,15z', 'https://www.openstreetmap.org/#map=15/48.2082/16.3738', '33.8688S 151.2093E'] as $text) {
            $this->postJson('/api/tools/map/locate', ['text' => $text])->assertStatus(422)->assertJsonPath('error', 'outside')->assertJsonPath('message', __('map.link.outside'));
        }
        Http::assertNothingSent();
        // just behind the border (Dresden lies inside the box): the register has no municipality there
        Http::swap(new Factory);
        Http::fake([self::OBEC => Http::response(['features' => []])]);
        $this->postJson('/api/tools/map/locate', ['text' => '51.0504, 13.7373'])->assertStatus(422)->assertJsonPath('error', 'outside');
        $this->postJson('/api/tools/map/locate', ['text' => '51.0504, 13.7373'])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_a_point_is_let_through_when_the_register_does_not_say_where_it_lies(): void
    {
        Http::fake([self::OBEC => Http::response('', 503)]);
        $place = $this->postJson('/api/tools/map/locate', ['text' => '49.6712, 13.3987'])->assertOk()->json('place');
        // (the measurements themselves say the rest when the map is built); no name of a municipality, and nothing kept
        $this->assertSame(['49.67120, 13.39870', '49.67120, 13.39870', 49.6712, 13.3987], [$place['name'], $place['display'], $place['lat'], $place['lon']]);
        Http::swap(new Factory);
        Http::fake([self::OBEC => Http::response(['features' => [['attributes' => ['kod' => 558427, 'nazev' => 'Štěnovice']]]])]);
        RateLimiter::clear('map:cuzk');
        $this->postJson('/api/tools/map/locate', ['text' => '49.6712, 13.3987'])->assertOk()->assertJsonPath('place.display', '49.67120, 13.39870 · Štěnovice');
    }

    public function test_the_page_offers_both_ways_and_has_their_texts_in_three_languages(): void
    {
        $html = $this->get('/tools/map')->assertOk()->getContent();
        foreach (['id="map-link"', 'id="map-link-use"', 'id="map-link-state"', e(__('map.link.label')), e(__('map.place.hint.cuzk')), 'tools\/map\/suggest', 'tools\/map\/pick', 'tools\/map\/locate', 'map.kind.part', 'map.place.none.cuzk'] as $piece) {
            $this->assertStringContainsString($piece, $html, $piece);
        }
        // the survey is asked by the server alone: its address is nowhere in the page
        $this->assertStringNotContainsString('ags.cuzk.cz', $html);
        $keys = array_keys(json_decode((string) file_get_contents(base_path('lang/src/map_place_search.json')), true, 512, JSON_THROW_ON_ERROR));
        $this->assertContains('map.link.outside', $keys);
        foreach (['cs', 'en', 'es'] as $lang) {
            $texts = json_decode((string) file_get_contents(base_path("lang/{$lang}.json")), true, 512, JSON_THROW_ON_ERROR);
            foreach ($keys as $key) {
                $this->assertNotEmpty($texts[$key] ?? '', "{$lang}: {$key}");
            }
        }
    }
}
