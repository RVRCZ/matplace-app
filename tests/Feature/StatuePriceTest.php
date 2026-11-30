<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\OrderService;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\User;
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

    public function test_the_tier_follows_the_largest_dimension_with_inclusive_boundaries(): void
    {
        $file = $this->generated();
        // the measured piece may run up to 2 % over the limit and keep the tier (120 mm on the slider measured 120.56 mm,
        // order 589 of 30 Nov 2026); the next size the slider offers (+5 mm) is in the next tier
        foreach ([[60, 490], [80, 490], [81.6, 490], [81.7, 690], [120, 690], [120.6, 690], [122.4, 690], [123, 990], [160, 990], [163.2, 990], [164, 1490], [210, 1490], [214.2, 1490]] as [$mm, $czk]) {
            $price = $this->price($this->order($file, $mm));
            $this->assertEquals($czk, $price['print_total'], "{$mm} mm");
            $this->assertEquals($czk, $price['total']);
            $this->assertSame('bust', $price['statue']['kind']);
            $this->assertEquals($mm, $price['statue']['size_mm']);
        }
    }

    public function test_figures_and_pets_are_statues_too_and_copies_multiply(): void
    {
        $this->assertEquals(990, $this->price($this->order($this->generated('figure'), 150))['print_total']);
        $pet = $this->price($this->order($this->generated('pet'), 100, ['copies' => 3]));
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
        // nothing prepared yet: the file's box in the chosen size (40 mm x 2.5 = 100 mm)
        $bare = $this->order($file, 1, ['check' => null, 'scale' => 2.5]);
        $this->assertEquals(690, $this->price($bare)['print_total']);
    }

    public function test_a_painted_twin_of_a_generated_bust_gets_the_tier_and_an_upload_does_not(): void
    {
        $source = $this->generated();
        $twin = ModelFile::factory()->create(['origin' => 'paint', 'origin_ref' => $source->uuid]);
        $this->assertEquals(690, $this->price($this->order($twin, 100))['print_total']);

        $upload = ModelFile::factory()->create(['origin' => 'upload']);
        $price = $this->price($this->order($upload, 100));
        $this->assertArrayNotHasKey('statue', $price);
        $this->assertLessThan(300, $price['print_total']);

        // a generated model that is not from a photo (a design from words) has no kind
        $text = GenerationRequest::create(['token' => 'tokword', 'type' => 'text', 'status' => 'done', 'description' => []]);
        $this->assertArrayNotHasKey('statue', $this->price($this->order(ModelFile::factory()->create(['origin' => 'generated', 'origin_ref' => $text->token]), 100)));
    }

    public function test_over_the_last_tier_the_computed_price_applies_but_never_under_the_floor(): void
    {
        $file = $this->generated();
        $price = $this->price($this->order($file, 250));
        $this->assertEquals(1490, $price['print_total'], 'cheap print: the top tier is the floor');
        $this->assertEquals(1490, $price['statue']['unit']);
        $this->assertEquals(2980, $this->price($this->order($file, 250, ['copies' => 2]))['print_total']);

        // a computed price above the floor stays untouched
        $big = ['est_minutes' => 3000, 'est_grams' => 900];
        $plain = $this->price($this->order(ModelFile::factory()->create(), 250, $big));
        $this->assertGreaterThan(1490, $plain['print_total']);
        $price = $this->price($this->order($file, 250, $big));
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
        $price = $this->price($this->order($this->generated(), 100));
        $flow = app(\App\Domain\Farm\OrderFlow::class);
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
        $price = $this->price($this->order($this->generated(), 100, ['currency' => 'EUR']), 'EUR');
        $this->assertSame('EUR', $price['currency']);
        $this->assertGreaterThan(0, $price['print_total']);
        $this->assertEquals(690, $price['czk']['print_total']);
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
