<?php

namespace Tests\Feature;

use App\Domain\Tools\MapBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * A place's range of the map (Roman 6 Dec 2026, "rozsah mapy by to chtělo ještě 750 m nebo rovnou volitelně"): 750 m as a
 * preset, and a side of its own in whole metres for the one window, kept inside MapBuilder::OWN_SIDE and clamped outside it.
 * Compositions and the other types keep their presets.
 */
final class MapSideFreeTest extends TestCase
{
    use RefreshDatabase;

    private const PLACE = ['type' => 'place', 'area' => 'window', 'lat' => 49.671178, 'lon' => 13.399234];

    private function sideOf(array $p): string
    {
        $this->assertTrue(Validator::make(['params' => $p], MapBuilder::rules())->passes(), json_encode($p));

        return MapBuilder::clean($p)['side'];
    }

    public function test_750_is_a_preset_and_the_presets_work_as_before(): void
    {
        $this->assertContains(750, MapBuilder::SIDES['place']);
        foreach (['150', '250', '500', '750', '1000'] as $side) {
            $this->assertSame($side, $this->sideOf(['side' => $side] + self::PLACE));
        }
        $this->assertSame('750', $this->sideOf(['side' => 750] + self::PLACE), 'a number as the page may send it');
        // the other types keep their own presets: 750 m is no city's range
        $this->assertSame('1000', $this->sideOf(['type' => 'city', 'side' => '750'] + self::PLACE));
        $this->assertSame('500', $this->sideOf(['type' => 'city', 'side' => '500'] + self::PLACE));
        $this->assertSame('5000', $this->sideOf(['type' => 'landscape', 'side' => '5000'] + self::PLACE));
        $this->assertSame('150', MapBuilder::clean(self::PLACE)['side'], 'no side: as before');
    }

    public function test_a_side_of_its_own_is_kept_inside_the_range_and_clamped_outside(): void
    {
        ['min' => $min, 'max' => $max] = MapBuilder::OWN_SIDE;
        $this->assertSame(150, $min);
        $this->assertGreaterThan(1000, $max);
        foreach (['1234' => '1234', '830' => '830', '615.4' => '615', (string) $max => (string) $max, '99' => (string) $min, '1' => (string) $min, '50000' => (string) $max] as $sent => $kept) {
            $this->assertSame($kept, $this->sideOf(['side' => (string) $sent] + self::PLACE), "sent $sent");
        }
        // stored as a string, as every side
        $this->assertIsString(MapBuilder::clean(['side' => 1234] + self::PLACE)['side']);
        // a composition's tiles keep their sides; a city does not take a side of its own
        $this->assertSame('250', $this->sideOf(['side' => '1234', 'area' => 'rect'] + self::PLACE));
        $this->assertSame('1000', $this->sideOf(['type' => 'city', 'side' => '1234'] + self::PLACE));
        // nothing that is not a number gets through
        foreach (['abc', '-5', '1e9', ['x']] as $bad) {
            $this->assertTrue(Validator::make(['params' => ['side' => $bad] + self::PLACE], MapBuilder::rules())->fails(), json_encode($bad));
        }
        $this->assertSame('1 : 7 300', MapBuilder::scaleOf(1234, 168), 'the scale of any side');
    }

    public function test_the_page_offers_750_and_a_field_of_its_own_with_its_range(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $locale => $prefix) {
            $html = $this->get($prefix.'/tools/map')->assertOk()->getContent();
            $this->assertStringContainsString('data-choice="side" value="750"', $html, $locale);
            $this->assertStringContainsString('id="map-side-own"', $html, $locale);
            $this->assertStringContainsString('max="'.MapBuilder::OWN_SIDE['max'].'"', $html, $locale);
            $this->assertStringContainsString(e(__('map.o.side.own', [], $locale)), $html, $locale);
            app()->setLocale($locale);
            $this->assertStringContainsString(e(MapBuilder::ownSideHint()), $html, $locale);
            $this->assertStringNotContainsString('map.c.side.own', strip_tags($html), $locale);
        }
    }
}
