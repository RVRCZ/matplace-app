<?php

namespace Tests\Feature;

use App\Domain\Farm\Shipping;
use App\Domain\Intake\IntakePage;
use App\Models\ToolFlag;
use App\Support\Money;
use App\Support\ToolSeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeShowcaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'features.marketplace' => false, 'farm.enabled' => true, 'farm.open' => true,
            'farm.state' => 'open', 'farm.public' => true, 'ai.pet_target_mm' => 100,
            'farm.settings.statue_prices' => [[130, 705], [100, 503]],
            'farm.settings.delivery_modes' => [Shipping::POINT],
        ]);
    }

    public function test_workshop_photos_link_to_the_matching_tools_and_the_pet_price_waits_for_the_model(): void
    {
        config(['farm.product_pricing' => true]);
        $home = $this->get('/')->assertOk();
        $catalogue = $this->get('/tools')->assertOk();
        $home->assertSee('id="router-prints"', false)->assertSee(__('product.pending'))
            ->assertSee('name="height" class="sr-only" value="120"', false)
            ->assertDontSee(Money::czk(503)->format())->assertDontSee(Money::czk(705)->format());
        foreach (['charm' => 'front', 'trophy' => 'rook', 'pet' => 'max'] as $tool => $sample) {
            $src = 'media/tool-prints/'.$sample.'.webp';
            $home->assertSeeInOrder(['id="router-prints"', 'href="'.ToolSeo::url($tool).'"', $src, 'alt="'.e(__('prints.'.$sample.'.alt')).'"', 'id="intake-form"'], false);
            $catalogue->assertSeeInOrder(['id="tool-picks"', 'data-key="'.$tool.'"', $src, 'id="tool-cats"'], false);
        }
        $catalogue->assertSee('media/tool-prints/king.webp', false)->assertSee('img/tools/giant-800.jpg', false)
            ->assertSee('img/home/tools/organizer-480.webp', false);
    }

    public function test_workshop_gallery_respects_the_homepage_switches(): void
    {
        ToolFlag::create(['tool' => 'trophy', 'public' => true, 'home' => false]);
        ToolFlag::create(['tool' => 'charm', 'public' => false, 'home' => true]);
        $this->get('/')->assertOk()->assertDontSee('media/tool-prints/rook.webp', false)
            ->assertDontSee('media/tool-prints/front.webp', false)->assertSee('media/tool-prints/max.webp', false);
    }

    public function test_examples_lead_to_localized_tools_and_show_the_farm_price_including_domestic_shipping(): void
    {
        foreach (['cs' => '/', 'en' => '/en', 'es' => '/es'] as $lang => $path) {
            $page = $this->get($path)->assertOk();
            $html = $page->getContent();
            $this->assertSame(1, substr_count($html, '<h1'));
            $page->assertSeeInOrder(['id="storefront"', 'data-example="pet"', 'data-example="part"', 'data-example="qr"', 'id="intake-text"', 'id="router-file"'], false);
            $page->assertSee('action="'.ToolSeo::url('pet', $lang).'"', false)
                ->assertSee('href="'.ToolSeo::url('part', $lang).'"', false)
                ->assertSee('href="'.ToolSeo::url('qr', $lang).'"', false);
            foreach (['pet', 'part', 'qr'] as $example) {
                $page->assertSee('img/home/tools/'.$example.'-1200.webp', false)
                    ->assertSee('alt="'.e(__('storefront.image.'.$example)).'"', false);
            }
            $page->assertSee(__('storefront.image.label'));
            $currency = $lang === 'cs' ? Money::CZK : Money::EUR;
            $delivery = app(Shipping::class)->cheapestHome($currency);
            foreach ([100 => 503, 120 => 705] as $mm => $amount) {
                $price = Money::price($amount, $currency);
                $page->assertSee('name="height" class="sr-only" value="'.$mm.'"', false)
                    ->assertSee($price->format($lang))->assertSee($price->plus($delivery)->format($lang));
            }
        }
    }

    public function test_home_art_has_mobile_and_fallback_files_and_does_not_replace_catalogue_pictures(): void
    {
        foreach (['pet', 'figure', 'part', 'qr', 'trophy', 'charm', 'topper', 'coaster', 'organizer', 'cutter'] as $key) {
            $picture = $this->view('tools.picture', ['key' => $key, 'homeArt' => true]);
            foreach (['-480.webp', '-800.webp', '-800.jpg'] as $suffix) {
                $path = 'img/home/tools/'.$key.$suffix;
                $this->assertFileExists(public_path($path));
                $picture->assertSee($path, false);
            }
            $this->view('tools.picture', ['key' => $key])->assertDontSee('img/home/tools/', false);
        }
        foreach (['pet', 'figure', 'part', 'qr'] as $key) {
            $this->assertFileExists(public_path('img/home/tools/'.$key.'-1200.webp'));
        }
        $this->view('tools.picture', ['key' => 'headband', 'homeArt' => true])
            ->assertSee('img/tools/headband-800.jpg', false);
    }

    public function test_featured_trophy_links_to_its_own_page_in_both_home_sections(): void
    {
        ToolFlag::create(['tool' => 'trophy', 'public' => true, 'home' => true]);
        ToolFlag::create(['tool' => 'beads', 'public' => true, 'home' => false]);
        $page = $this->get('/')->assertOk()->assertSee('data-gift="trophy"', false)
            ->assertSee('data-key="trophy"', false)->assertDontSee('data-gift="beads"', false)
            ->assertSee(ToolSeo::url('trophy'), false);
        $this->assertSame(2, substr_count($page->getContent(), 'img/home/tools/trophy-800.jpg'));
    }

    public function test_pet_preserves_a_valid_size_and_ignores_out_of_range_or_off_step_values(): void
    {
        foreach ([120 => 120, 122 => 100, 280 => 100, 'bad' => 100] as $request => $expected) {
            $page = $this->get(ToolSeo::url('pet').'?height='.$request)->assertOk();
            $this->assertMatchesRegularExpression('/id="figure-size"[^>]+value="'.$expected.'"/', $page->getContent());
            $page->assertSee(Money::price($expected === 120 ? 705 : 503)->format());
        }
    }

    public function test_hidden_home_tools_are_skipped_and_no_shopping_offer_is_made_when_closed(): void
    {
        ToolFlag::create(['tool' => 'pet', 'public' => true, 'home' => false]);
        ToolFlag::create(['tool' => 'part', 'public' => false, 'home' => true]);
        $this->get('/')->assertOk()->assertDontSee('data-example="pet"', false)
            ->assertDontSee('data-example="part"', false)->assertSee('data-example="figure"', false);
        $this->assertSame(['qr'], array_keys(IntakePage::showcase(false)));
        config(['farm.open' => false, 'farm.state' => 'closed']);
        $this->get('/')->assertOk()->assertDontSee('id="storefront"', false)->assertSee('id="intake-text"', false);
    }

    public function test_missing_delivery_or_fixed_prices_never_invent_an_amount(): void
    {
        config(['farm.settings.delivery_modes' => [Shipping::PICKUP], 'farm.settings.statue_prices' => [[100, 498]]]);
        $this->assertSame([100], array_keys(IntakePage::statueExamples()));
        $this->assertNull(IntakePage::statueExamples()[100]['total']);
        config(['farm.settings.statue_prices' => []]);
        $this->get('/')->assertOk()->assertSee('href="'.ToolSeo::url('pet').'"', false)
            ->assertDontSee('class="storefront-size"', false);
    }
}
