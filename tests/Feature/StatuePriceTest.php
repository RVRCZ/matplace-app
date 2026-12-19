<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\ProductPrice;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Statues made from a photo cost a fixed price by size (App\Domain\Farm\StatuePrice, decided 29 Nov 2026). */
class StatuePriceTest extends TestCase
{
    use RefreshDatabase;

    private function printer(): FarmPrinter
    {
        return FarmPrinter::firstOrCreate(['key' => 'k1'], ['name' => 'S1', 'model' => 'Kobra S1', 'mode' => 'manual', 'enabled' => true, 'bed_x' => 250, 'bed_y' => 250, 'bed_z' => 250,
            'nozzle_mm' => 0.4, 'machine_profile' => 'machine.json', 'process_profiles' => ['standard' => 'process_standard.json'], 'time_factor' => 1, 'weight_factor' => 1]);
    }

    private function generated(string $kind = 'bust'): ModelFile
    {
        $token = 'tok'.uniqid();
        $req = GenerationRequest::create(['token' => $token, 'type' => 'image', 'status' => 'done', 'description' => ['kind' => $kind]]);
        $file = ModelFile::factory()->create(['origin' => 'generated', 'origin_ref' => $token]);
        $req->forceFill(['result_model_file_id' => $file->id])->save();

        return $file;
    }

    private function order(ModelFile $file, float $mm, array $over = []): FarmOrder
    {
        return FarmOrder::factory()->create($over + ['model_file_id' => $file->id, 'farm_printer_id' => $this->printer()->id,
            'check' => ['dims' => ['x' => $mm, 'y' => $mm / 2, 'z' => $mm / 3]]]);
    }

    private function price(FarmOrder $order, string $currency = 'CZK'): array
    {
        $order->refresh();

        return app(OrderService::class)->priceFor($order, $order->printer, 'pickup', null, null, $currency);
    }

    public function test_pet_uses_the_lower_of_the_batch_price_and_interpolated_size_limit(): void
    {
        config(['farm.product_pricing' => true, 'farm.open' => true, 'farm.public' => true, 'farm.enabled' => true, 'features.marketplace' => false]);
        $shape = ['status' => 'ready', 'stl_path' => 'sample.stl', 'bbox' => ['x' => 148.51, 'y' => 250, 'z' => 208.96],
            'volume_mm3' => 1560886.353, 'area_mm2' => 141655.896];
        $file = $this->generated('pet')->forceFill($shape);
        $file->save();
        $service = app(ProductPrice::class);
        $prices = $service->sizes($file);
        foreach ([80 => 217, 100 => 349, 120 => 349, 135 => 520, 150 => 690, 175 => 700, 200 => 709, 225 => 1100, 250 => 1490] as $mm => $expected) {
            $this->assertSame($expected, $prices[$mm][0], "$mm mm");
            $this->assertSame($expected, $service->forFile($file, 1, $mm / 250)['total']);
        }
        $this->assertSame(635, $prices[100][1]);
        $this->assertSame(635, $prices[120][1]);
        $this->assertLessThan(2980, $prices[250][1]);
        foreach ($prices as $mm => $row) {
            if ($mm <= 200) {
                $this->assertLessThanOrEqual(0.9 * ($mm <= 120 ? 499 : 899), $row[0] + 99);
            }
            // Stage limits resizing of an existing file to 25–400% of its original size.
            $this->assertSame($row[1], $service->forFile($file, 2, max(0.25, $mm / 250))['total'], "$mm mm");
        }
        $order = $this->order($file, 250, ['copies' => 1, 'scale' => 1]);
        $this->assertEquals(1490, $this->price($order)['print_total']);
        $this->assertEquals(Money::czk(1490)->to('EUR')->amount, $this->price($order, 'EUR')['print_total']);
        $order->forceFill(['scale' => 0.48, 'copies' => 2])->save();
        $this->assertEquals(635, $this->price($order)['print_total']);
        $order->forceFill(['paid_at' => now(), 'price' => ['statue' => ['product_grams' => 434.5, 'total' => 2323]]])->save();
        $this->assertSame(2323, $service->forOrder($order)['total']);
        $bust = $this->generated('bust')->forceFill($shape);
        // a bust never costs more than the statue tier of its HEIGHT (Roman, 19 Dec 2026): 209 mm tall is the tier up to 250 mm,
        // though it is 250 mm across and 2 323 Kč by weight; at 240 on the slider it is 200.6 mm tall, the tier up to 200 mm
        $busts = $service->sizes($bust);
        $this->assertSame(1490, $busts[250][0]);
        $this->assertSame(1490, $service->forFile($bust, 1)['total']);
        $this->assertSame(990, $busts[240][0]);
        $this->assertSame(990, $service->forFile($bust, 1, 0.96)['total']);
        $this->assertLessThanOrEqual(490, $busts[100][0]);
        $this->assertSame($busts[80][0], $service->forFile($this->generated('bust')->forceFill(['bbox' => ['x' => 148.51, 'y' => 250, 'z' => 900]] + $shape), 1, 0.32)['total'], 'under the tier the weight decides');
        // taller than the last tier there is no limit
        $this->assertSame(2323, $service->forFile($this->generated('bust')->forceFill(['bbox' => ['x' => 148.51, 'y' => 250, 'z' => 260]] + $shape), 1)['total']);
        $light = $this->generated('pet')->forceFill(['volume_mm3' => 50000, 'area_mm2' => 15000] + $shape);
        $this->assertLessThan(1490, $service->forFile($light, 1)['total']);
    }

    public function test_product_price_matches_the_size_slider_for_pets_and_busts_only(): void
    {
        config(['farm.product_pricing' => true, 'farm.open' => true, 'farm.public' => true, 'farm.enabled' => true, 'features.marketplace' => false]);
        foreach (['pet', 'bust'] as $kind) {
            $file = $this->generated($kind);
            $file->forceFill(['status' => 'ready', 'stl_path' => 'sample.stl', 'bbox' => ['x' => 83, 'y' => 52, 'z' => 100], 'volume_mm3' => 147000, 'area_mm2' => 28500])->save();
            $prices = app(ProductPrice::class)->sizes($file);
            $order = $this->order($file, 125, ['scale' => 1.25, 'copies' => 2]);
            $this->assertEquals($prices[125][1], $this->price($order)['print_total']);
            $this->assertLessThan(2 * $prices[125][0], $prices[125][1]);
            $this->assertEquals(Money::czk($prices[125][1])->to('EUR')->amount, $this->price($order, 'EUR')['print_total']);
        }
        $this->assertEquals(990, $this->price($this->order($this->generated('figure'), 180))['print_total']);
        $map = ModelFile::factory()->create(['origin' => 'tool', 'origin_ref' => 'map']);
        $this->assertNull(app(ProductPrice::class)->forFile($map, 1));
    }

    public function test_the_tier_follows_the_largest_dimension_with_inclusive_boundaries(): void
    {
        $file = $this->generated();
        // the measured piece may run up to 2 % over the limit and keep the tier (120 mm on the slider measured 120.56 mm,
        // order 589 of 30 Nov 2026); the next size the slider offers (+5 mm) is in the next tier. The tiers of 8 Dec 2026:
        // up to 100 / 150 / 200 / 250 mm for 490 / 690 / 990 / 1 490 Kč
        foreach ([[60, 490], [100, 490], [102, 490], [102.1, 690], [105, 690], [150, 690], [150.6, 690], [153, 690], [154, 990], [155, 990], [200, 990], [204, 990], [205, 1490], [250, 1490], [255, 1490]] as [$mm, $czk]) {
            $price = $this->price($this->order($file, $mm));
            $this->assertEquals($czk, $price['print_total'], "{$mm} mm");
            $this->assertEquals($czk, $price['total']);
            $this->assertSame('bust', $price['statue']['kind']);
            $this->assertEquals($mm, $price['statue']['size_mm']);
        }
    }

    public function test_figures_and_pets_are_statues_too_and_copies_multiply(): void
    {
        $this->assertEquals(990, $this->price($this->order($this->generated('figure'), 180))['print_total']);
        $pet = $this->price($this->order($this->generated('pet'), 120, ['copies' => 3]));
        $this->assertEquals(2070, $pet['print_total']);
        $this->assertEquals(690, $pet['statue']['unit']);
        $this->assertSame(3, $pet['statue']['copies']);
    }

    public function test_the_piece_size_wins_and_the_file_box_is_the_fallback(): void
    {
        $file = $this->generated();
        $file->forceFill(['bbox' => ['x' => 40, 'y' => 20, 'z' => 20]])->save();
        $order = $this->order($file, 200, ['check' => ['dims' => ['x' => 200, 'y' => 10, 'z' => 10], 'piece_dims' => ['x' => 70, 'y' => 10, 'z' => 10]]]);
        $this->assertEquals(490, $this->price($order)['print_total']);
        // nothing prepared yet: the file's box in the chosen size (40 mm x 3 = 120 mm)
        $bare = $this->order($file, 1, ['check' => null, 'scale' => 3]);
        $this->assertEquals(690, $this->price($bare)['print_total']);
    }

    public function test_a_painted_twin_of_a_generated_bust_gets_the_tier_and_an_upload_does_not(): void
    {
        $source = $this->generated();
        $twin = ModelFile::factory()->create(['origin' => 'paint', 'origin_ref' => $source->uuid]);
        $this->assertEquals(690, $this->price($this->order($twin, 120))['print_total']);

        $upload = ModelFile::factory()->create(['origin' => 'upload']);
        $price = $this->price($this->order($upload, 100));
        $this->assertArrayNotHasKey('statue', $price);
        $this->assertLessThan(300, $price['print_total']);

        // a generated model that is not from a photo (a design from words) has no kind
        $text = GenerationRequest::create(['token' => 'tokword', 'type' => 'text', 'status' => 'done', 'description' => []]);
        $this->assertArrayNotHasKey('statue', $this->price($this->order(ModelFile::factory()->create(['origin' => 'generated', 'origin_ref' => $text->token]), 100)));
    }

    public function test_within_a_tier_the_fixed_price_is_exact_even_when_the_print_computes_dearer(): void
    {
        // four walls and solid thin parts (9 Dec 2026) made a 350 Kč trophy compute to 443 Kč: the page's price holds
        $big = ['est_minutes' => 3000, 'est_grams' => 900];
        $plain = $this->price($this->order(ModelFile::factory()->create(), 120, $big));
        $this->assertGreaterThan(690, $plain['print_total']);
        $price = $this->price($this->order($this->generated(), 120, $big));
        $this->assertEquals(690, $price['print_total']);
        $this->assertTrue($price['statue']['within']);
        $this->assertEqualsWithDelta($price['print_total'], $price['net'] + $price['vat'], 0.01);
    }

    public function test_over_the_last_tier_the_computed_price_applies_but_never_under_the_floor(): void
    {
        $file = $this->generated();
        $price = $this->price($this->order($file, 270));
        $this->assertEquals(1490, $price['print_total'], 'cheap print: the top tier is the floor');
        $this->assertEquals(1490, $price['statue']['unit']);
        $this->assertEquals(2980, $this->price($this->order($file, 270, ['copies' => 2]))['print_total']);

        // a computed price above the floor stays untouched
        $big = ['est_minutes' => 3000, 'est_grams' => 900];
        $plain = $this->price($this->order(ModelFile::factory()->create(), 270, $big));
        $this->assertGreaterThan(1490, $plain['print_total']);
        $price = $this->price($this->order($file, 270, $big));
        $this->assertEquals($plain['print_total'], $price['print_total']);
        $this->assertArrayNotHasKey('statue', $price);
    }

    public function test_an_empty_list_switches_it_off(): void
    {
        $order = $this->order($this->generated(), 60);
        app(FarmSettings::class)->set('statue_prices', []);
        $this->app->forgetScopedInstances();
        $price = $this->price($order);
        $this->assertArrayNotHasKey('statue', $price);
        $this->assertLessThan(300, $price['print_total']);
    }

    public function test_the_lines_add_up(): void
    {
        $price = $this->price($this->order($this->generated(), 100));
        $this->assertEqualsWithDelta($price['net'], $price['time'] + $price['material'] + $price['fixed'], 0.011);
        $this->assertEqualsWithDelta($price['print_total'], $price['net'] + $price['vat'], 0.011);
        $this->assertEquals(0, $price['rounding_added']);
        $this->assertFalse($price['min_price_applied']);
        $this->assertGreaterThan(30, $price['fixed'], 'the fixed line grew');
    }

    public function test_a_stopped_statue_keeps_the_printed_share_not_the_whole_price(): void
    {
        $price = $this->price($this->order($this->generated(), 120));
        $flow = app(OrderFlow::class);
        $this->assertSame(690.0, (float) $price['print_total']);
        // nothing printed: only the fee of an order stays, a tenth printed: a little more, everything printed: the whole price
        $none = $flow->shareOfPrice($price, 0.0);
        $this->assertLessThan(60, $none);
        $this->assertGreaterThan(0, $none);
        $tenth = $flow->shareOfPrice($price, 0.1);
        $this->assertGreaterThan($none, $tenth);
        $this->assertLessThan(140, $tenth);
        $this->assertSame(690.0, $flow->shareOfPrice($price, 1.0));
    }

    public function test_an_order_in_euros_is_converted(): void
    {
        $price = $this->price($this->order($this->generated(), 120, ['currency' => 'EUR']), 'EUR');
        $this->assertSame('EUR', $price['currency']);
        $this->assertGreaterThan(0, $price['print_total']);
        $this->assertEquals(690, $price['czk']['print_total']);
    }

    public function test_one_trophy_costs_the_trophy_band_of_its_figure_and_a_figure_past_the_bands_the_statue_tier(): void
    {
        $trophy = fn (float $figure) => ModelFile::factory()->create(['origin' => 'tool', 'origin_ref' => 'trophy', 'tool_params' => ['trophy' => ['target_mm' => $figure], 'pedestal_h_mm' => 30]]);
        // the figure's height decides, not the 30 mm base under it (trophy_series_prices: 80 / 120 / 160 / 210 mm for 250 / 350 / 490 / 690 Kč)
        foreach ([[80, 250], [100, 350], [120, 350], [150, 490], [200, 690]] as [$figure, $czk]) {
            $price = $this->price($this->order($trophy($figure), $figure + 30));
            $this->assertEquals($czk, $price['print_total'], "a figure of {$figure} mm");
            $this->assertSame('figure', $price['statue']['kind']);
            $this->assertEquals($figure, $price['statue']['size_mm']);
        }
        // the coloured twin of a trophy too
        $twin = ModelFile::factory()->create(['origin' => 'paint', 'origin_ref' => $trophy(120)->uuid]);
        $this->assertEquals(350, $this->price($this->order($twin, 150))['print_total']);

        // a figure taller than the last band (a series of it is an inquiry) and a farm without bands: the statue tier of its size
        app(FarmSettings::class)->set('trophy_series_prices', [[100, 300]]);
        $this->app->forgetScopedInstances();
        $this->assertEquals(300, $this->price($this->order($trophy(90), 120))['print_total']);
        $this->assertEquals(690, $this->price($this->order($trophy(120), 150))['print_total']);
        app(FarmSettings::class)->set('trophy_series_prices', []);
        $this->assertEquals(490, $this->price($this->order($trophy(90), 120))['print_total']);

        // a bust is never priced by the trophy bands
        app(FarmSettings::class)->set('trophy_series_prices', [[300, 100]]);
        $this->assertEquals(690, $this->price($this->order($this->generated(), 120))['print_total']);
    }

    public function test_the_admin_saves_the_tiers_and_a_malformed_list_is_refused(): void
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $settings = app(FarmSettings::class)->all();
        $form = ['topup_amounts' => implode(', ', $settings['topup_amounts']), 'qualities' => json_encode($settings['qualities']), 'strengths' => json_encode($settings['strengths']), 'delivery_modes' => $settings['delivery_modes']]
            + array_intersect_key($settings, array_flip(['hourly_rate', 'vat_percent', 'rounding', 'max_upload_mb', 'daily_slices_per_user', 'min_model_mm', 'bed_margin_mm', 'fixed_fee', 'min_price', 'topup_min', 'topup_max', 'generation_price', 'changeover_minutes', 'offline_after_seconds', 'terms_version', 'admin_email', 'shorts_publish_hour']));

        $this->actingAs($admin)->get('/admin/farm/settings')->assertOk()->assertSee('name="statue_prices"', false);
        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['statue_prices' => '[[100, 500], [200, 900.5]]'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals([[100, 500], [200, 900.5]], app(FarmSettings::class)->get('statue_prices'));

        foreach (['not json', '{"a":1}', '[[100]]', '[[0, 500]]', '[[100, "x"]]', '[100, 500]'] as $bad) {
            $this->actingAs($admin)->post('/admin/farm/settings', $form + ['statue_prices' => $bad])->assertSessionHasErrors('statue_prices');
        }
        $this->assertEquals([[100, 500], [200, 900.5]], app(FarmSettings::class)->get('statue_prices'));

        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['statue_prices' => '[]'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(FarmSettings::class)->get('statue_prices'));
    }
}
