<?php

namespace Tests\Unit;

use App\Domain\Tools\MapPlaceLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The point a visitor's pasted text names (/tools/map, "vložte odkaz z mapy nebo souřadnice"): plain coordinates in
 * the ways people write them, the coordinates in the links of map sites, and what is refused. Nothing is fetched:
 * the reader is a function of the text alone.
 */
class MapPlaceLinkTest extends TestCase
{
    /** @return array<string, array{0: string, 1: float, 2: float}> */
    public static function read(): array
    {
        return [
            // plain coordinates
            'decimal, comma' => ['49.6712, 13.3987', 49.6712, 13.3987],
            'decimal, space' => ['49.6712 13.3987', 49.6712, 13.3987],
            'decimal, no space' => ['49.6712,13.3987', 49.6712, 13.3987],
            'decimal, semicolon' => ['49.6712; 13.3987', 49.6712, 13.3987],
            'decimal commas' => ['49,6712, 13,3987', 49.6712, 13.3987],
            'decimal commas, space' => ['49,6712 13,3987', 49.6712, 13.3987],
            'letters after' => ['49.6712N 13.3987E', 49.6712, 13.3987],
            'letters after, comma' => ['49.6712N, 13.3987E', 49.6712, 13.3987],
            'letters before' => ['N 49.6712 E 13.3987', 49.6712, 13.3987],
            'degree signs' => ['49.6712°N, 13.3987°E', 49.6712, 13.3987],
            'longitude first by letters' => ['13.3987E 49.6712N', 49.6712, 13.3987],
            'Czech letters' => ['49.6712S 13.3987V', 49.6712, 13.3987],
            'lower case letters' => ['49.6712n 13.3987e', 49.6712, 13.3987],
            'longitude first, no letters, Czechia' => ['13.3987, 49.6712', 49.6712, 13.3987],
            'whole degrees' => ['50, 14', 50.0, 14.0],
            'a prefix' => ['GPS: 49.6712, 13.3987', 49.6712, 13.3987],
            'degrees minutes seconds' => ['49°40\'16.3"N 13°23\'55.3"E', 49.671194, 13.398694],
            'dms, typographic marks' => ['49°40′16.3″N, 13°23′55.3″E', 49.671194, 13.398694],
            'dms, decimal commas' => ['49°40\'16,3"N 13°23\'55,3"E', 49.671194, 13.398694],
            'dms, letters before' => ['N 49°40\'16.3" E 13°23\'55.3"', 49.671194, 13.398694],
            'dms, spaces only' => ['49 40 16.3 N 13 23 55.3 E', 49.671194, 13.398694],
            'degrees and minutes' => ['N 49°40.272\' E 13°23.922\'', 49.6712, 13.3987],
            'degrees and minutes, after' => ['49°40.272\'N 13°23.922\'E', 49.6712, 13.3987],
            'west and south' => ['33.8688S 151.2093E', -33.8688, 151.2093],
            'negative' => ['-33.8688, 151.2093', -33.8688, 151.2093],
            'west' => ['40.7128N 74.0060W', 40.7128, -74.006],
            'geo uri' => ['geo:49.6712,13.3987?z=17', 49.6712, 13.3987],
            // Google Maps
            'google @' => ['https://www.google.com/maps/@49.6712,13.3987,17z', 49.6712, 13.3987],
            'google @ with data' => ['https://www.google.com/maps/@49.6712,13.3987,17z/data=!3m1!1e3?entry=ttu', 49.6712, 13.3987],
            'google place: the pin before the view' => ['https://www.google.com/maps/place/%C5%A0t%C4%9Bnovice/@49.6689,13.3712,14z/data=!3m1!4b1!4m6!3m5!1s0x470af:0x400af0!8m2!3d49.6704!4d13.3995!16s%2Fg%2F1', 49.6704, 13.3995],
            'google.cz' => ['https://www.google.cz/maps/@49.6712,13.3987,650m/data=!3m1!1e3', 49.6712, 13.3987],
            'google q' => ['https://www.google.com/maps?q=49.6712,13.3987', 49.6712, 13.3987],
            'google q, encoded' => ['https://maps.google.com/?q=49.6712%2C13.3987&z=16', 49.6712, 13.3987],
            'google q, loc:' => ['https://maps.google.com/maps?q=loc:49.6712,13.3987', 49.6712, 13.3987],
            'google ll' => ['https://maps.google.com/?ll=49.6712,13.3987&z=15', 49.6712, 13.3987],
            'google search api=1' => ['https://www.google.com/maps/search/?api=1&query=49.6712%2C13.3987', 49.6712, 13.3987],
            'google dir destination' => ['https://www.google.com/maps/dir/?api=1&destination=49.6712,13.3987', 49.6712, 13.3987],
            'google place path' => ['https://www.google.com/maps/place/49.6712,13.3987', 49.6712, 13.3987],
            'google search path' => ['https://www.google.com/maps/search/49.6712,+13.3987?entry=tts', 49.6712, 13.3987],
            'google dms in path with pin' => ['https://www.google.com/maps/place/49%C2%B040\'16.3%22N+13%C2%B023\'55.3%22E/@49.6711944,13.3961197,17z/data=!3m1!4b1!4m4!3m3!8m2!3d49.6711944!4d13.3986946', 49.671194, 13.398695],
            'no scheme' => ['www.google.com/maps/@49.6712,13.3987,17z', 49.6712, 13.3987],
            'a sentence with a link' => ['Tady bydlíme: https://www.google.com/maps/@49.6712,13.3987,17z díky', 49.6712, 13.3987],
            // mapy.cz / mapy.com (x is the longitude)
            'mapy.cz' => ['https://mapy.cz/zakladni?x=13.3987&y=49.6712&z=17', 49.6712, 13.3987],
            'mapy.com' => ['https://mapy.com/cs/letecka?x=13.3987000&y=49.6712000&z=18', 49.6712, 13.3987],
            'en.mapy.cz' => ['https://en.mapy.cz/turisticka?y=49.6712&x=13.3987&z=14', 49.6712, 13.3987],
            'mapy.cz, a point picked' => ['https://mapy.cz/zakladni?source=coor&id=13.4001%2C49.6720&x=13.3987&y=49.6712&z=17', 49.672, 13.4001],
            'mapy.cz q' => ['https://mapy.cz/zakladni?q=49.6712N%2C%2013.3987E', 49.6712, 13.3987],
            'mapy.cz fragment' => ['https://mapy.cz/#!x=13.3987&y=49.6712&z=13', 49.6712, 13.3987],
            'mapy.cz no scheme' => ['mapy.cz/zakladni?x=13.3987&y=49.6712&z=17', 49.6712, 13.3987],
            // OpenStreetMap
            'osm map' => ['https://www.openstreetmap.org/#map=17/49.6712/13.3987', 49.6712, 13.3987],
            'osm map with layers' => ['https://www.openstreetmap.org/#map=17/49.67120/13.39870&layers=N', 49.6712, 13.3987],
            'osm marker before the view' => ['https://www.openstreetmap.org/?mlat=49.6712&mlon=13.3987#map=12/49.7000/13.4500', 49.6712, 13.3987],
            'osm.org' => ['https://osm.org/?mlat=49.6712&mlon=13.3987', 49.6712, 13.3987],
            // other sites that write the point into the link
            'lat and lon' => ['https://example.org/map?lat=49.6712&lon=13.3987', 49.6712, 13.3987],
            'lat and lng' => ['https://example.org/map?lng=13.3987&lat=49.6712', 49.6712, 13.3987],
            'apple ll' => ['https://maps.apple.com/?ll=49.6712,13.3987&q=Dum', 49.6712, 13.3987],
            'bing cp' => ['https://www.bing.com/maps?cp=49.6712~13.3987&lvl=16', 49.6712, 13.3987],
        ];
    }

    #[DataProvider('read')]
    public function test_a_point_is_read(string $text, float $lat, float $lon): void
    {
        $point = MapPlaceLink::read($text);
        $this->assertArrayNotHasKey('error', $point, $text);
        $this->assertEqualsWithDelta($lat, $point['lat'], 2e-6, $text);
        $this->assertEqualsWithDelta($lon, $point['lon'], 2e-6, $text);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refused(): array
    {
        return [
            'google short link' => ['https://maps.app.goo.gl/AbCdEf123456', MapPlaceLink::SHORT],
            'goo.gl' => ['https://goo.gl/maps/AbCdEf', MapPlaceLink::SHORT],
            'goo.gl without scheme' => ['maps.app.goo.gl/AbCdEf123456', MapPlaceLink::SHORT],
            'g.co' => ['https://g.co/kgs/abc', MapPlaceLink::SHORT],
            'mapy.cz short link' => ['https://mapy.cz/s/hazofubeka', MapPlaceLink::SHORT],
            'mapy.com short link' => ['https://mapy.com/s/hazofubeka', MapPlaceLink::SHORT],
            'en.mapy.cz short link' => ['https://en.mapy.cz/s/hazofubeka', MapPlaceLink::SHORT],
            'osm short link' => ['https://osm.org/go/0J0kf3sQ--', MapPlaceLink::SHORT],
            'bit.ly' => ['https://bit.ly/3xyzABC', MapPlaceLink::SHORT],
            'google place by name only' => ['https://www.google.com/maps/place/%C5%A0t%C4%9Bnovice/', MapPlaceLink::LINK_WITHOUT],
            'google q with a name' => ['https://www.google.com/maps?q=Štěnovice', MapPlaceLink::LINK_WITHOUT],
            'google cid' => ['https://maps.google.com/?cid=1234567890123456789', MapPlaceLink::LINK_WITHOUT],
            'mapy.cz without a point' => ['https://mapy.cz/zakladni?q=Štěnovice', MapPlaceLink::LINK_WITHOUT],
            'any page' => ['https://www.matplace.com/tools/map', MapPlaceLink::LINK_WITHOUT],
            'a link with numbers that are no point' => ['https://example.org/item/12345?page=2&size=40', MapPlaceLink::LINK_WITHOUT],
            'latitude out of range in a link' => ['https://www.google.com/maps/@149.6712,13.3987,17z', MapPlaceLink::LINK_WITHOUT],
            'empty fields in a link' => ['https://example.org/map?lat=0&lon=0', MapPlaceLink::LINK_WITHOUT],
            'empty' => ['   ', MapPlaceLink::NO_COORDINATES],
            'a name' => ['Štěnovice', MapPlaceLink::NO_COORDINATES],
            'an address' => ['Akátová 435, Štěnovice', MapPlaceLink::NO_COORDINATES],
            'a street with a number' => ['17. listopadu 5', MapPlaceLink::NO_COORDINATES],
            'one number' => ['49.6712', MapPlaceLink::NO_COORDINATES],
            'three numbers' => ['49.6712, 13.3987, 17', MapPlaceLink::NO_COORDINATES],
            'out of range' => ['95.5, 200.1', MapPlaceLink::NO_COORDINATES],
            'minutes of 60' => ['49°60\'00"N 13°23\'55"E', MapPlaceLink::NO_COORDINATES],
            'two latitudes' => ['49.6712N 13.3987N', MapPlaceLink::NO_COORDINATES],
            'one letter' => ['49.6712N 13.3987', MapPlaceLink::NO_COORDINATES],
            'a sign and a letter' => ['-49.6712N 13.3987E', MapPlaceLink::NO_COORDINATES],
            'a script' => ['<script>alert(1)</script>', MapPlaceLink::NO_COORDINATES],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_text_without_a_point_is_refused_with_its_reason(string $text, string $reason): void
    {
        $this->assertSame(['error' => $reason], MapPlaceLink::read($text));
    }

    public function test_a_very_long_text_is_cut_and_read_without_trouble(): void
    {
        $this->assertSame(['error' => MapPlaceLink::NO_COORDINATES], MapPlaceLink::read(str_repeat('49.6712, ', 5000)));
        $this->assertSame(['error' => MapPlaceLink::LINK_WITHOUT], MapPlaceLink::read('https://example.org/?'.str_repeat('a=1&', 5000)));
    }
}
