<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Models\FarmPrinter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The fixed price under the size slider of the bust and pet tools (tools/_statue_price.blade.php). */
class StatuePricePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_pet_preview_uses_the_largest_enabled_farm_bed_only_for_farm_orders(): void
    {
        config(['farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'features.marketplace' => false]);
        $printer = FarmPrinter::create(['key' => 'test-max', 'name' => 'Max', 'model' => 'Kobra 3 Max', 'mode' => 'manual', 'enabled' => true,
            'bed_x' => 420, 'bed_y' => 420, 'bed_z' => 500, 'nozzle_mm' => 0.4, 'machine_profile' => 'machine.json',
            'process_profiles' => ['standard' => 'process_standard.json'], 'time_factor' => 1, 'weight_factor' => 1]);
        $bed = __('toolpage.bed', ['x' => 420, 'y' => 420]);
        $this->get(route('tools.pet'))->assertOk()->assertSee($bed)->assertSee('standardBed')->assertSee(__('product.large'));
        $this->get(route('tools.figure'))->assertOk()->assertDontSee($bed);
        config(['farm.open' => false]);
        $this->get(route('tools.pet'))->assertOk()->assertDontSee($bed);
        config(['farm.open' => true]);
        $printer->update(['enabled' => false]);
        $this->get(route('tools.pet'))->assertOk()->assertDontSee($bed);
    }

    public function test_product_prices_replace_the_old_promises_and_respect_closed_farm(): void
    {
        config(['farm.product_pricing' => true, 'farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'features.marketplace' => false]);
        foreach (['tools.figure', 'tools.pet', 'tools.charm'] as $name) {
            $this->get(route($name))->assertOk()->assertSee('id="product-price"', false)->assertDontSee('má pevnou cenu podle velikosti')->assertDontSee('Kč/g');
        }
        $this->get(route('tools.trophy'))->assertOk()->assertDontSee('id="trophy-start-price"', false)->assertDontSee('má pevnou cenu podle výšky figury');
        config(['farm.open' => false]);
        $this->get(route('tools.pet'))->assertOk()->assertDontSee('id="product-price"', false);
    }

    public function test_price_shows_only_with_tiers_and_an_open_farm(): void
    {
        config(['farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'features.marketplace' => false]);
        app(FarmSettings::class)->set('statue_prices', [[80, 490], [160, 690]]);
        foreach (['tools.figure', 'tools.pet'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('id="figure-price"', false)->assertSee('Soška na míru včetně modelu: 690')->assertSee('za kus, bez dopravy')
                ->assertSee('Nahrát fotku')->assertSee('capture="environment"', false);
        }
        $this->get(route('tools.figure', ['height' => 80]))->assertOk()->assertSee('value="80"', false)
            ->assertSee('Soška na míru včetně modelu: 490');
        config(['farm.open' => false]);
        $this->get(route('tools.pet'))->assertOk()->assertDontSee('id="figure-price"', false);
        config(['farm.open' => true]);
        app(FarmSettings::class)->set('statue_prices', []);
        $this->get(route('tools.pet'))->assertOk()->assertDontSee('id="figure-price"', false);
    }
}
