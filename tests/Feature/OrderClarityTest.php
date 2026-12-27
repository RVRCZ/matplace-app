<?php

namespace Tests\Feature;

use App\Domain\Farm\Shipping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Roman, 27 Dec 2026: the button names the order, delivery is told before it, and the admin sees that customers cannot order (docs/AN.md §29.3). */
class OrderClarityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.marketplace' => false, 'farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'farm.slice_on_demand' => true]);
    }

    public function test_a_tool_without_a_price_names_the_order_and_says_where_we_deliver(): void
    {
        $html = (string) $this->get('/en/tools/stamp')->assertOk()->getContent();
        $this->assertStringContainsString('<span id="tool-go-label">Order a print</span>', $html);
        $this->assertSame(1, preg_match('/<p id="tool-go-shipping"([^>]*)>([^<]*)</', $html, $m));
        $this->assertStringNotContainsString('hidden', $m[1]);
        $this->assertSame('+ delivery from €4.00 · we ship to EU countries only', html_entity_decode($m[2]));
        $this->assertStringContainsString('data-to="+ delivery (:country) from :price"', $m[1]);
        preg_match('/data-countries="([^"]*)"/', $m[1], $c);
        $countries = json_decode(html_entity_decode($c[1]), true);
        $this->assertSame(['Czechia', '€4.00'], $countries['CZ']);
        $this->assertArrayNotHasKey('US', $countries);
        $this->get('/tools/stamp')->assertSee('posíláme jen do zemí EU')->assertSee('Objednat tisk');
        $this->get('/es/tools/stamp')->assertSee('enviamos solo a países de la UE');
    }

    public function test_the_price_to_a_country_is_the_cheapest_kind_the_order_page_offers_there(): void
    {
        $ship = app(Shipping::class);
        $all = $ship->cheapestByCountry('EUR');
        foreach ($ship->countries() as $code) {
            $kinds = array_filter([$ship->price(Shipping::POINT, $code, 1, 'EUR')?->amount, $ship->price(Shipping::HOME, $code, 1, 'EUR')?->amount]);
            $kinds ? $this->assertStringContainsString(number_format(min($kinds), 2, app()->getLocale() === 'en' ? '.' : ','), $all[$code][1], $code) : $this->assertArrayNotHasKey($code, $all);
        }
    }

    public function test_the_admin_is_told_that_customers_cannot_order(): void
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $admin = $admin->fresh();
        $this->actingAs($admin)->get(route('admin.farm.settings'))->assertOk()->assertDontSee('data-farm-hidden', false)->assertSee('id="farm-public"', false);
        config(['farm.public' => false]);
        $this->get(route('admin.farm.settings'))->assertOk()->assertSee('Zákazníci teď NEMOHOU objednávat.');
        $this->get(route('admin.users.index'))->assertOk()->assertSee('data-farm-hidden', false);
        // closed has its own banner
        config(['farm.open' => false]);
        $this->get(route('admin.farm.settings'))->assertOk()->assertDontSee('data-farm-hidden', false);
    }
}
