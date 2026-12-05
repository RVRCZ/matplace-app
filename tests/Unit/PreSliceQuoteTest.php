<?php

namespace Tests\Unit;

use App\Domain\Farm\PreSliceQuote;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The minutes and grams of an order before its slice (docs/AN.md §27): the formula fitted on the farm's prints
 * (config farm.quote.minutes) against values counted by hand, the machine's family by the prefix of its key, and the
 * estimate of a 20 mm cube (RoughEstimatorTest's: 3.5 g) on an order.
 */
class PreSliceQuoteTest extends TestCase
{
    use RefreshDatabase;

    private function printer(string $key): FarmPrinter
    {
        return new FarmPrinter(['key' => $key]);
    }

    public function test_the_formula_against_values_counted_by_hand(): void
    {
        // exp(0.50 + 0.48·ln 10 + 0.15·ln 20 + 0.28·ln 24 + 0 + 0 + 0.12) = exp(3.06446) = 21.4228
        $this->assertEqualsWithDelta(21.4228, PreSliceQuote::minutes(10, 20, 24, 0, null, 'standard'), 0.001);
        // exp(0.50 + 0.48·ln 100 + 0.15·ln 80 + 0.28·ln 200 + 0.27 + 0.16 + 0.54) = 337.415
        $this->assertEqualsWithDelta(337.415, PreSliceQuote::minutes(100, 80, 200, 1, 'core-one', 'fine'), 0.01);
        // draft adds nothing, standard 0.12, fine 0.54
        $draft = PreSliceQuote::minutes(10, 20, 24, 0, null, 'draft');
        $this->assertEqualsWithDelta(exp(0.12), PreSliceQuote::minutes(10, 20, 24, 0, null, 'standard') / $draft, 1e-9);
        $this->assertEqualsWithDelta(exp(0.54), PreSliceQuote::minutes(10, 20, 24, 0, null, 'fine') / $draft, 1e-9);
        // supports: 0.27 at full, half at s = 0.5
        $this->assertEqualsWithDelta(exp(0.135), PreSliceQuote::minutes(10, 20, 24, 0.5, null, 'draft') / $draft, 1e-9);
    }

    public function test_the_coefficients_come_from_the_config(): void
    {
        $before = PreSliceQuote::minutes(10, 20, 24, 0, 'kobra-x', 'standard');
        config(['farm.quote.minutes.intercept' => 1.5, 'farm.quote.minutes.family.kobra-x' => 0.0]);
        $this->assertEqualsWithDelta(exp(1.0 - 0.09), PreSliceQuote::minutes(10, 20, 24, 0, 'kobra-x', 'standard') / $before, 1e-9);
    }

    public function test_the_family_is_the_longest_prefix_of_the_key(): void
    {
        $this->assertSame('kobra-x', PreSliceQuote::family($this->printer('kobra-x-01')));
        $this->assertSame('core-one', PreSliceQuote::family($this->printer('core-one-01')));
        $this->assertSame('kobra-3-max', PreSliceQuote::family($this->printer('kobra-3-max-01')));
        $this->assertNull(PreSliceQuote::family($this->printer('kobra-s1-01')));
        $this->assertNull(PreSliceQuote::family($this->printer('u1')));
        // −0.10 for the big Kobra 3 Max, nothing for the S1
        $this->assertEqualsWithDelta(exp(-0.10), PreSliceQuote::minutes(10, 20, 24, 0, 'kobra-3-max', 'draft') / PreSliceQuote::minutes(10, 20, 24, 0, null, 'draft'), 1e-9);
    }

    public function test_a_map_from_measurements_takes_half_as_long_again_and_no_supports(): void
    {
        $material = new FarmMaterial(['code' => 'PLA', 'density' => 1.24]);
        $plain = ModelFile::factory()->create();   // the 20 mm cube
        $order = FarmOrder::factory()->create(['model_file_id' => $plain->id, 'quality' => 'standard', 'strength' => 'standard', 'supports' => 'off', 'copies' => 1, 'check' => null]);
        $base = app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material);
        $this->assertSame(13, $base['minutes']);   // 12.94
        $this->assertArrayNotHasKey('map_factor', $base['inputs']);

        // the same solid as a map of a place (docs/W.md section 12): the time × 1.5, the grams as they are; supports
        // left to the slicer add nothing, a map has no overhangs
        $map = ModelFile::factory()->create(['origin' => 'tool', 'origin_ref' => 'map', 'tool_params' => ['type' => 'place', 'notes' => ['method' => 'measured']]]);
        $order->forceFill(['model_file_id' => $map->id, 'supports' => 'auto'])->save();
        $order->unsetRelation('modelFile');
        $quote = app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material);
        $this->assertSame([19, $base['grams'], 0.0, 1.5], [$quote['minutes'], $quote['grams'], (float) $quote['inputs']['supports'], $quote['inputs']['map_factor']]);   // 1.5 × 12.94 = 19.4

        // the factor is the farm's to set, and never shortens
        config(['farm.quote.map_minutes_factor' => 2.0]);
        $this->assertSame(26, app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material)['minutes']);
        config(['farm.quote.map_minutes_factor' => 0.5]);
        $this->assertSame(13, app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material)['minutes']);

        // a map built from OpenStreetMap (a city, a place abroad) is priced as before
        $map->forceFill(['tool_params' => ['type' => 'place', 'notes' => ['method' => 'osm']]])->save();
        $order->unsetRelation('modelFile');
        config(['farm.quote.map_minutes_factor' => 1.5]);
        $this->assertArrayNotHasKey('map_factor', app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material)['inputs']);
    }

    public function test_an_order_of_a_cube_its_grams_minutes_and_copies(): void
    {
        $file = ModelFile::factory()->create();   // 20 mm cube: 8000 mm³, 2400 mm²
        $material = new FarmMaterial(['code' => 'PLA', 'density' => 1.24]);
        $order = FarmOrder::factory()->create(['model_file_id' => $file->id, 'quality' => 'standard', 'strength' => 'standard', 'supports' => 'off', 'copies' => 1, 'check' => null]);
        $quote = app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material);

        // grams: RoughEstimator's 3.5 g (infill 15 % of the standard strength); minutes: exp(0.50 + 0.48·ln 3.5 + 0.15·ln 20 + 0.28·ln 24 + 0.12) = 12.94
        $this->assertSame(3.5, $quote['grams']);
        $this->assertSame(13, $quote['minutes']);
        $this->assertSame(20.0, $quote['inputs']['height_mm'], 'no check yet: the file box');
        $this->assertSame(24.0, $quote['inputs']['area_cm2']);
        $this->assertSame(0.0, (float) $quote['inputs']['supports']);

        // three copies: three times both
        $order->forceFill(['copies' => 3])->save();
        $three = app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material);
        $this->assertSame(10.5, $three['grams']);
        $this->assertSame(39, $three['minutes']);   // 3 × 12.94 = 38.8

        // supports left to the slicer with no measured overhangs count half: grams × (1 + 0.12 × 0.5), and 0.27 × 0.5 more in the exponent
        $order->forceFill(['copies' => 1, 'supports' => 'auto'])->save();
        $auto = app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material);
        $this->assertSame(0.5, (float) $auto['inputs']['supports']);
        $this->assertSame(round(3.5 * 1.06, 1), $auto['grams']);
        $this->assertSame((int) round(PreSliceQuote::minutes(3.5 * 1.06, 20, 24, 0.5, null, 'standard')), $auto['minutes']);

        // twice the size: the height and the surface follow the scale
        $order->forceFill(['supports' => 'off', 'scale' => 2])->save();
        $big = app(PreSliceQuote::class)->estimate($order, $this->printer('kobra-s1-01'), $material);
        $this->assertSame(40.0, $big['inputs']['height_mm']);
        $this->assertSame(96.0, $big['inputs']['area_cm2']);
    }
}
