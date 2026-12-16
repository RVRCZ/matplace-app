<?php

namespace Tests\Feature;

use App\Domain\Affiliate\Coupons;
use App\Domain\Farm\CharmPrice;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\ProductPrice;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\Currency;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Price bands of a key ring / charm from a picture (App\Domain\Farm\CharmPrice, 1 Dec 2026). The rule that matters most: with no
 * band saved the order is priced exactly as it was before the feature existed.
 */
class CharmPriceTest extends TestCase
{
    use RefreshDatabase;

    private function printer(): FarmPrinter
    {
        return FarmPrinter::firstOrCreate(['key' => 'k1'], ['name' => 'S1', 'model' => 'Kobra S1', 'mode' => 'manual', 'enabled' => true, 'bed_x' => 250, 'bed_y' => 250, 'bed_z' => 250,
            'nozzle_mm' => 0.4, 'machine_profile' => 'machine.json', 'process_profiles' => ['standard' => 'process_standard.json'], 'time_factor' => 1, 'weight_factor' => 1]);
    }

    private function charm(array $over = []): ModelFile
    {
        return ModelFile::factory()->create($over + ['origin' => 'tool', 'origin_ref' => 'charm']);
    }

    private function order(ModelFile $file, float $mm, array $over = []): FarmOrder
    {
        return FarmOrder::factory()->create($over + ['model_file_id' => $file->id, 'farm_printer_id' => $this->printer()->id,
            'est_minutes' => 40, 'est_grams' => 12, 'check' => ['dims' => ['x' => $mm, 'y' => $mm / 2, 'z' => 4]]]);
    }

    private function price(FarmOrder $order, string $currency = 'CZK'): array
    {
        $order->refresh();

        return app(OrderService::class)->priceFor($order, $order->printer, 'pickup', null, null, $currency);
    }

    private function farmOffered(): void
    {
        config(['farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'features.marketplace' => false]);
    }

    private function bands(array $bands): void
    {
        app(FarmSettings::class)->set('charm_prices', $bands);
        $this->app->forgetScopedInstances();
    }

    public function test_no_band_saved_the_price_is_exactly_the_computed_one(): void
    {
        $this->assertSame([], config('farm.settings.charm_prices'), 'ships empty: no live amount invented');
        $this->assertSame([], app(FarmSettings::class)->get('charm_prices'));
        $this->assertNull(app(CharmPrice::class)->forPage());

        $charm = $this->price($this->order($this->charm(), 60));
        $upload = $this->price($this->order(ModelFile::factory()->create(['origin' => 'upload']), 60));
        $keychain = $this->price($this->order(ModelFile::factory()->create(['origin' => 'tool', 'origin_ref' => 'keychain']), 60));
        $this->assertArrayNotHasKey('statue', $charm);
        // the whole breakdown of a charm is the breakdown of any other file of the same size and print
        $this->assertEquals($upload, $charm);
        $this->assertEquals($keychain, $charm);
    }

    public function test_an_empty_or_malformed_list_changes_nothing(): void
    {
        $order = $this->order($this->charm(), 60);
        $plain = $this->price($order);
        foreach ([[], [[0, 100]], [['a', 100]], [[50]], [[50, -3]]] as $bad) {
            $this->bands($bad);
            $this->assertEquals($plain, $this->price($order), json_encode($bad));
        }
    }

    public function test_a_band_sets_the_price_of_its_size_with_inclusive_boundaries_and_tolerance(): void
    {
        $this->bands([[40, 149], [60, 199], [80, 249]]);
        $file = $this->charm();
        // up to 2 % over the limit keeps the band (the slicer measures a piece a little over the page's size)
        foreach ([[20, 149], [40, 149], [40.8, 149], [41, 199], [60, 199], [61.2, 199], [62, 249], [80, 249], [81.6, 249]] as [$mm, $czk]) {
            $price = $this->price($this->order($file, $mm));
            $this->assertEquals($czk, $price['print_total'], "{$mm} mm");
            $this->assertEquals($czk, $price['total']);
            $this->assertSame('charm', $price['statue']['kind']);
        }
    }

    public function test_a_band_is_charged_as_set_even_under_the_computed_price(): void
    {
        $this->bands([[100, 20]]);
        $this->assertEquals(20, $this->price($this->order($this->charm(), 50))['print_total'], 'what the page showed');
    }

    public function test_over_the_last_band_the_price_is_todays_computed_one(): void
    {
        $order = $this->order($this->charm(), 130);
        $plain = $this->price($order);
        $this->bands([[40, 149], [60, 199], [80, 249]]);
        $over = $this->price($order);
        $this->assertArrayNotHasKey('statue', $over);
        $this->assertEquals($plain, $over, 'above the last band nothing changes, not even a floor');
        $this->assertNull(app(CharmPrice::class)->unitFor(130));
    }

    public function test_copies_multiply_and_other_files_are_never_touched(): void
    {
        $this->bands([[60, 199]]);
        $three = $this->price($this->order($this->charm(), 50, ['copies' => 3]));
        $this->assertEquals(597, $three['print_total']);
        $this->assertSame(3, $three['statue']['copies']);
        $this->assertEquals(199, $three['statue']['unit']);

        foreach ([['origin' => 'upload'], ['origin' => 'tool', 'origin_ref' => 'keychain'], ['origin' => 'tool', 'origin_ref' => 'bag_charm'], ['origin' => 'tool', 'origin_ref' => 'compose']] as $attrs) {
            $price = $this->price($this->order(ModelFile::factory()->create($attrs), 50));
            $this->assertArrayNotHasKey('statue', $price, json_encode($attrs));
            $this->assertNotEquals(199, $price['print_total']);
        }
    }

    public function test_the_lines_add_up_and_a_stopped_order_keeps_only_a_printed_share(): void
    {
        $this->bands([[60, 199]]);
        $price = $this->price($this->order($this->charm(), 50));
        $this->assertEqualsWithDelta($price['net'], $price['time'] + $price['material'] + $price['fixed'], 0.011);
        $this->assertEqualsWithDelta($price['print_total'], $price['net'] + $price['vat'], 0.011);
        $flow = app(OrderFlow::class);
        $this->assertLessThanOrEqual(199.0, $flow->shareOfPrice($price, 0.0));
        $this->assertSame(199.0, $flow->shareOfPrice($price, 1.0));
    }

    public function test_euros_are_the_converted_band_and_the_page_shows_the_same_number(): void
    {
        $this->bands([[60, 199]]);
        $price = $this->price($this->order($this->charm(), 50, ['currency' => 'EUR', 'copies' => 3]), 'EUR');
        $this->assertSame('EUR', $price['currency']);
        $this->assertEquals(199 * 3, $price['czk']['print_total']);
        $this->assertEquals(Money::czk(597)->to('EUR')->amount, $price['print_total']);

        $this->farmOffered();
        // the page's table for three pieces, in euros, is the order's print price, formatted the same way
        $page = $this->withCookie(Currency::COOKIE, 'EUR')->get('/en/tools/charm')->assertOk();
        $this->assertStringContainsString(substr(json_encode(Money::eur($price['print_total'])->format()), 1, 4), $page->getContent());
    }

    public function test_a_coupon_takes_its_share_of_the_band_price(): void
    {
        $this->bands([[60, 200]]);
        app(FarmSettings::class)->set('promo_codes_enabled', true);
        $this->app->forgetScopedInstances();
        $code = PromoCode::create(['code' => 'JARO10', 'kind' => 'percent', 'value' => 10, 'once_per_account' => false, 'active' => true]);
        $order = $this->order($this->charm(), 50, ['promo_code_id' => $code->id]);
        $price = $this->price($order);
        $this->assertTrue(app(Coupons::class)->enabled());
        $this->assertEquals(200, $price['print_before_discount']);
        $this->assertEquals(20, $price['discount']);
        $this->assertEquals(180, $price['print_total']);
        $this->assertSame('JARO10', $price['coupon']['code']);
    }

    public function test_changing_the_size_after_the_order_was_made_changes_the_price_with_it(): void
    {
        $this->bands([[40, 149], [80, 249]]);
        $file = $this->charm(['bbox' => ['x' => 30, 'y' => 20, 'z' => 4]]);
        // nothing sliced yet: the file's box in the chosen size decides
        $order = $this->order($file, 1, ['check' => null, 'scale' => 1.0]);
        $this->assertEquals(149, $this->price($order)['print_total']);
        $order->forceFill(['scale' => 2.0])->save();
        $this->assertEquals(249, $this->price($order)['print_total'], '60 mm now');
        $order->forceFill(['scale' => 3.0])->save();
        $this->assertArrayNotHasKey('statue', $this->price($order), '90 mm: over the last band');
        // the slicer's measured piece wins over the box once it is there
        $order->forceFill(['scale' => 1.0, 'check' => ['piece_dims' => ['x' => 70, 'y' => 30, 'z' => 4]]])->save();
        $this->assertEquals(249, $this->price($order)['print_total']);
    }

    public function test_the_page_carries_the_bands_only_when_there_are_some(): void
    {
        $this->farmOffered();
        $this->get('/tools/charm')->assertOk()->assertDontSee('charmPrices', false);

        $this->bands([[40, 149], [80, 249]]);
        $this->get('/tools/charm')->assertOk()->assertSee('charmPrices', false);
        config(['farm.open' => false]);
        $this->get('/tools/charm')->assertOk()->assertDontSee('charmPrices', false);
        config(['farm.open' => true]);
        $data = app(CharmPrice::class)->forPage();
        $this->assertCount(2, $data['bands']);
        $this->assertCount(64, $data['bands'][0][1]);
        $this->assertSame(Money::price(149)->format(), $data['bands'][0][1][0]);
        $this->assertSame(Money::price(298)->format(), $data['bands'][0][1][1]);
    }

    public function test_the_charm_page_is_tiles_with_one_fold_and_a_true_sentence_under_the_price(): void
    {
        $this->farmOffered();
        $html = $this->get('/tools/charm')->assertOk()->getContent();
        // the steps of the nav are the tiles; the folded settings are no step
        preg_match_all('/data-nav="([a-z]+)"/', $html, $nav);
        preg_match_all('/data-section="([a-z]+)"/', $html, $sections);
        $this->assertSame(['input', 'decor', 'eyelet', 'size', 'colors'], $nav[1]);
        $this->assertSame($nav[1], $sections[1]);
        $this->assertSame(1, substr_count($html, 'id="tool-more"'), 'one folded block');
        $this->assertStringNotContainsString('<details id="tool-more" open', $html);
        // the old inputs stay, with their data attributes
        foreach (['data-choice="body"', 'data-choice="eye_at"', 'data-eye-none', 'data-flag="eyelet"', 'data-param="width"', 'data-param="eye_pos"', 'data-param="thickness"', 'id="decor-panel"', 'id="param-qty"', 'id="charm-refused"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        // the folded settings are inside the fold, the size is not
        $fold = substr($html, strpos($html, 'id="tool-more"'));
        $this->assertStringContainsString('data-param="eye_pos"', $fold);
        $this->assertStringNotContainsString('id="param-qty"', $fold);
        $this->assertStringNotContainsString('id="decor-panel"', $fold);
        $this->assertSame(1, substr_count($html, 'id="param-qty"'));
        $this->assertSame(1, substr_count($html, 'data-flag="flush"'));
        $this->assertMatchesRegularExpression('/id="param-qty"[^>]+max="'.\App\Domain\Farm\PlateLayout::MAX_COPIES.'"/', $html);
        $this->assertLessThan(strpos($html, 'id="param-form"'), strpos($html, 'id="param-qty"'));
        foreach (['image', 'name', 'both'] as $action) {
            $this->assertSame(1, substr_count($html, 'data-charm-start="'.$action.'"'));
        }
        $this->assertStringContainsString('id="charm-list"', $html);
        $this->assertStringContainsString('name="charm-front" value="raised"', $html);
        $this->assertStringContainsString('name="charm-front" value="flush"', $html);
        $this->assertStringNotContainsString('data-param="width"', $fold);
        // no band: the usual sentence only
        $this->assertStringNotContainsString('data-hint-priced', $html);
        $this->assertStringNotContainsString(__('param.go.hint.priced'), $html);

        $this->bands([[40, 149], [80, 249]]);
        $priced = $this->get('/tools/charm')->assertOk()->getContent();
        $this->assertStringContainsString('data-hint-priced', $priced);
        $this->assertStringContainsString(__('param.go.hint.priced'), $priced);
        $this->assertStringNotContainsString('spočítat cenu', __('param.go.hint.priced'));
        $this->assertStringContainsString('Zatím nic neobjednáváte ani neplatíte.', __('param.go.hint.priced'));
    }

    public function test_the_charm_page_has_the_font_picker_no_raw_keys_and_the_tvar_step_in_order(): void
    {
        $this->farmOffered();
        foreach (['/tools/charm', '/en/tools/charm', '/es/tools/charm'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            // not one untranslated key on the page (the typeface once came out as param.o.montserrat)
            $this->assertDoesNotMatchRegularExpression('/\bparam\.(o|c|f)\./', strip_tags(preg_replace('/<script\b.*?<\/script>/s', '', $html)), $path);
            // the typeface in the folded settings is the picker with the faces drawn in themselves
            $fold = substr($html, strpos($html, 'id="tool-more"'));
            $this->assertStringContainsString('data-font-picker', $fold, $path);
            $this->assertStringNotContainsString('name="c-typeface"', substr($html, 0, strpos($html, 'id="tool-more"')), $path);
            // "Tvar": start, picture, shape tiles, then the name lines (a closed disclosure), "Upravit fotku" is gone from the step
            $step = substr($html, strpos($html, 'id="sec-input"'), strpos($html, 'id="sec-eyelet"') - strpos($html, 'id="sec-input"'));
            $this->assertLessThan(strpos($step, 'data-choice="body"'), strpos($step, 'id="param-artwork-open"'), $path);
            $this->assertLessThan(strpos($step, 'id="charm-name"'), strpos($step, 'data-choice="body"'), $path);
            $this->assertLessThan(strpos($step, 'data-text="line1"'), strpos($step, 'id="charm-name"'), $path);
            $this->assertStringNotContainsString('id="shape-adjust"', $html, $path);
            $this->assertStringNotContainsString('data-text="line1"', substr($html, strpos($html, 'id="tool-more"')), $path);
            // a refusal is ONE box with the reason and the two ways on, and the link leads to the page that takes a model
            $this->assertSame(1, substr_count($html, 'id="charm-refused"'), $path);
            $this->assertStringContainsString('data-reason', $html);
        }
        $this->get('/')->assertOk()->assertSee('.stl', false);
    }

    /** The order of a charm made from an uploaded cube, waiting for its choices (docs/AN.md §27: the price is binding before the slice). */
    private function waitingCharm(User $user, bool $charm = true, int $copies = 1): FarmOrder
    {
        $path = sys_get_temp_dir().'/mp_charmq_'.uniqid().'.stl';
        \Tests\Support\MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($user)->postJson('/api/uploads', ['file' => new \Illuminate\Http\UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        if ($charm) {
            ModelFile::where('uuid', $uuid)->firstOrFail()->forceFill(['origin' => 'tool', 'origin_ref' => 'charm'])->save();
        }
        $r = $this->actingAs($user)->postJson('/farm/orders', ['file' => $uuid, 'copies' => $copies])->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    private function quoteWorld(): User
    {
        \Illuminate\Support\Facades\Storage::fake('models');
        \Illuminate\Support\Facades\Storage::fake('farm');
        \Illuminate\Support\Facades\Mail::fake();
        $this->seed(\Database\Seeders\FarmSeeder::class);
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        \App\Engines\Payment\FakeGateway::$refunds = [];

        return User::factory()->create(['email' => 'customer@example.com']);
    }

    public function test_product_price_of_the_preview_matches_the_saved_charm_and_order(): void
    {
        config(['farm.product_pricing' => true, 'features.marketplace' => false, 'farm.open' => true]);
        $user = $this->quoteWorld();
        $input = ['kind' => 'charm', 'params' => [
            'body' => 'rect', 'width' => 60, 'thickness' => 3, 'frame' => 2, 'eyelet' => true,
            'artwork' => 'lib:colour/matplace', 'colors_n' => 1, 'relief' => 0.6, 'flush' => false,
            'part_colors' => ['body' => '#ffffff', 'color_1' => '#1a1a1a'],
            'decor' => [['kind' => 'text', 'face' => 'back', 'mode' => 'flush', 'size' => 76, 'depth' => 0.6,
                'color' => '#1a1a1a', 'typeface' => 'sans', 'lines' => ['Jana', '2027']]],
        ]];
        $preview = $this->actingAs($user)->postJson('/api/tools/param/preview', $input + ['pieces' => true, 'view' => 'use'])->assertOk();
        $prices = json_decode($preview->headers->get('X-Product-Totals'), true);
        $uuid = $this->postJson('/api/tools/param', $input)->assertCreated()->json('file.uuid');
        $r = $this->postJson('/farm/orders', ['file' => $uuid, 'copies' => 10])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertEquals($prices[9], $order->price['print_total']);
    }

    public function test_product_price_is_the_binding_quote_for_the_whole_batch_even_after_payment(): void
    {
        config(['farm.product_pricing' => true]);
        $user = $this->quoteWorld();
        $this->bands([[40, 149]]);
        $order = $this->waitingCharm($user, true, 10);
        $file = $order->modelFile;
        $totals = app(ProductPrice::class)->totals($file->volume_mm3, $file->area_mm2);
        $this->assertLessThan($totals[0] * 10, $totals[9]);
        $state = $this->actingAs($user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertTrue($state['quote']);
        foreach ($state['colors'] as $color) {
            $this->assertEquals($totals[9], $color['price']['print_total']);
        }
        $this->assertEquals($totals[9], $state['price']['print_total']);
        $this->payAndSlice($user, $order, $state, $totals[9]);
    }

    public function test_a_band_is_the_binding_price_before_the_slice_and_stays_through_payment_and_slicing(): void
    {
        $user = $this->quoteWorld();
        $this->bands([[40, 149], [80, 249]]);
        $order = $this->waitingCharm($user, true, 2);
        $state = $this->actingAs($user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame('awaiting_choices', $state['status']);
        $this->assertTrue($state['quote']);
        $this->assertEquals(298, $state['price']['print_total'], 'band x copies, as the page said');
        $this->assertSame('charm', $state['price']['statue']['kind']);
        foreach ($state['colors'] as $c) {
            $this->assertEquals(298, $c['price']['print_total']);
        }
        $this->payAndSlice($user, $order, $state, 298);
    }

    private function payAndSlice(User $user, FarmOrder $order, array $state, int $print): void
    {
        $quoted = (float) $order->refresh()->price_total;

        // paid from credit with the quoted price, then sliced: the price paid stays
        $this->actingAs($user)->post('/account/credit', ['amount' => 1000])->assertRedirect();
        $payment = \App\Models\Payment::latest('id')->firstOrFail();
        $this->postJson('/webhooks/payments/fake', ['ref' => $payment->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];
        \Illuminate\Support\Facades\Queue::fake();
        $this->actingAs($user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total']])->assertOk();
        $order->refresh();
        $this->assertNotNull($order->paid_at);
        $this->assertEquals($quoted, (float) $order->price_total);
        $this->assertEquals($print, $order->price['print_total']);

        app()->call([new \App\Jobs\PrepareFarmOrder($order->id), 'handle']);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status, (string) $order->error);
        $this->assertEquals($quoted, (float) $order->price_total, 'the slice does not move it');
        $this->assertEquals($print, $order->price['print_total']);
        $this->assertEquals($print, $order->price['sliced_print_total']);
    }

    public function test_with_no_band_the_quote_of_a_charm_is_the_quote_of_any_file(): void
    {
        $user = $this->quoteWorld();
        $this->assertSame([], app(FarmSettings::class)->get('charm_prices'));
        $charm = $this->waitingCharm($user, true, 2);
        $plain = $this->waitingCharm($user, false, 2);
        $a = $this->actingAs($user)->getJson("/farm/orders/{$charm->token}/status")->assertOk()->json();
        $b = $this->actingAs($user)->getJson("/farm/orders/{$plain->token}/status")->assertOk()->json();
        $this->assertTrue($a['quote']);
        $this->assertArrayNotHasKey('statue', $a['price']);
        $this->assertEquals($b['price']['print_total'], $a['price']['print_total']);
        $this->assertEquals($b['price']['total'], $a['price']['total']);
        $this->assertEquals($b['price']['quote']['minutes'], $a['price']['quote']['minutes']);
        $this->assertEquals($b['price']['quote']['grams'], $a['price']['quote']['grams']);
        // over the last band the quote is the same computed one too
        $this->bands([[10, 149]]);
        $c = $this->waitingCharm($user, true, 2);
        $over = $this->actingAs($user)->getJson("/farm/orders/{$c->token}/status")->assertOk()->json();
        $this->assertArrayNotHasKey('statue', $over['price']);
        $this->assertEquals($b['price']['print_total'], $over['price']['print_total']);
    }

    public function test_the_admin_saves_the_bands_and_empty_means_none(): void
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $settings = app(FarmSettings::class)->all();
        $form = ['topup_amounts' => implode(', ', $settings['topup_amounts']), 'qualities' => json_encode($settings['qualities']), 'strengths' => json_encode($settings['strengths']), 'delivery_modes' => $settings['delivery_modes']]
            + array_intersect_key($settings, array_flip(['hourly_rate', 'vat_percent', 'rounding', 'max_upload_mb', 'daily_slices_per_user', 'min_model_mm', 'bed_margin_mm', 'fixed_fee', 'min_price', 'topup_min', 'topup_max', 'generation_price', 'changeover_minutes', 'offline_after_seconds', 'terms_version', 'admin_email', 'shorts_publish_hour']));

        $this->actingAs($admin)->get('/admin/farm/settings')->assertOk()->assertSee('name="charm_prices"', false)->assertSee('placeholder="[[40', false);
        // a form without the box leaves the bands alone
        $this->actingAs($admin)->post('/admin/farm/settings', $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(FarmSettings::class)->get('charm_prices'));

        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['charm_prices' => '[[40, 149], [80, 249.5]]'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals([[40, 149], [80, 249.5]], app(FarmSettings::class)->get('charm_prices'));
        $this->actingAs($admin)->post('/admin/farm/settings', $form)->assertRedirect();
        $this->assertEquals([[40, 149], [80, 249.5]], app(FarmSettings::class)->get('charm_prices'), 'an older form keeps them');

        foreach (['not json', '{"a":1}', '[[40]]', '[[0, 100]]', '[[40, "x"]]', '[40, 100]'] as $bad) {
            $this->actingAs($admin)->post('/admin/farm/settings', $form + ['charm_prices' => $bad])->assertSessionHasErrors('charm_prices');
        }
        $this->assertEquals([[40, 149], [80, 249.5]], app(FarmSettings::class)->get('charm_prices'));

        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['charm_prices' => ''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(FarmSettings::class)->get('charm_prices'));
    }
}
