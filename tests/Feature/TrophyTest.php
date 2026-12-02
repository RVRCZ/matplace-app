<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\StatuePrice;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyGallery;
use App\Domain\Tools\TrophySeries;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Repair\PythonTool;
use App\Mail\FarmAdminAlert;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * The trophy tool (docs/AX.md): the page in three languages, the ready-made figures, a trophy from a ready-made figure and from the customer's
 * own model without a generator, the price of one piece (the fixed price of its size) and of a series (computed, with the discount, or an inquiry),
 * and a series of names from one generation. Real Python on realistic sizes (figures 80-200 mm, bases 60-130 mm); the generator is the fake one.
 */
final class TrophyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 40, 'ai.daily_limits.generate_user' => 40, 'engines.repair' => 'trimesh',
            'farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        Storage::fake('models');
        Storage::fake('farm');
        Storage::fake('local');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->dir = sys_get_temp_dir().'/mp_trophy_'.uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    private function act(): static
    {
        return $this->actingAs($this->user);
    }

    /** A trophy of a ready-made figure with a named plaque (the realistic default: 120 mm tall in all, base included). */
    private function ball(array $more = [], string $figure = 'ball'): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => $figure, 'pedestal' => 'plaque', 'name' => 'Hráč sezóny', 'target_mm' => 120] + $more);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /** The fixed price of a size from the setting, the way StatuePrice picks it. */
    private function tier(float $mm): float
    {
        foreach (app(StatuePrice::class)->tiers() as [$upTo, $price]) {
            if ($mm <= $upTo * (1 + StatuePrice::TOLERANCE) + 1e-6) {
                return $price;
            }
        }

        $all = app(StatuePrice::class)->tiers();

        return (float) end($all)[1];
    }

    /** @return array{0: float, 1: float} lowest z and the height of a binary STL */
    private function zRange(string $stl): array
    {
        $data = (string) file_get_contents($stl);
        $n = unpack('V', substr($data, 80, 4))[1];
        $lo = INF;
        $hi = -INF;
        for ($i = 0; $i < $n; $i++) {
            foreach ([0, 1, 2] as $v) {
                $z = unpack('g', substr($data, 84 + $i * 50 + 12 + $v * 12 + 8, 4))[1];
                $lo = min($lo, $z);
                $hi = max($hi, $z);
            }
        }

        return [$lo, $hi - $lo];
    }

    // ── the page ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_page_renders_in_three_languages_and_is_in_the_catalogue(): void
    {
        foreach (['cs' => '/tools/trophy', 'en' => '/en/tools/trophy', 'es' => '/es/tools/trophy'] as $lang => $path) {
            app()->setLocale($lang);
            $page = $this->get($path)->assertOk()->assertSee(__('tools.trophy.title'))->assertSee(__('trophy.lead'))->assertSee('data-module="trophy"', false)->assertSee('window.MP_TROPHY', false)
                ->assertSee('window.MP_ROUTES', false)->assertSee('trophy-drop', false)->assertSee(__('trophy.way.photo'))->assertSee(__('trophy.way.figure'))->assertSee(__('trophy.way.file'))
                ->assertSee(__('trophy.series.label'))->assertSee(__('trophy.section.base'))->assertSee('trophy-price-amount', false)->assertSee('data-bar-price', false);
            foreach (TrophyGallery::keys() as $key) {
                $page->assertSee(__('trophy.figure.'.$key))->assertSee('/tools/trophy/figure/'.$key.'.png', false);
                $this->assertNotSame('trophy.figure.'.$key, __('trophy.figure.'.$key), $lang);
            }
            $this->assertDoesNotMatchRegularExpression('/>\s*(trophy|tools|toolpage|param)\.[a-z_.]+\s*</', $page->getContent(), $lang);
            $this->assertNotSame('trophy.lead', __('trophy.lead'));
            if ($out = getenv('TROPHY_HTML_OUT')) {
                file_put_contents($out.'_'.$lang.'.html', $page->getContent());
            }
        }
        app()->setLocale('cs');
        $this->get('/tools')->assertOk()->assertSee(route('tools.trophy'));
        $this->assertSame(['figure', 'pet', 'sign'], config('landing.next.trophy.related'));
        $this->get('/tools/trophy/figure/ball.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/tools/trophy/figure/nope.png')->assertNotFound();
    }

    public function test_the_ready_made_figures_are_closed_one_body_and_stand_on_the_bed(): void
    {
        $this->python();
        $check = app(MeshRepair::class);
        $this->assertCount(6, TrophyGallery::keys());
        foreach (TrophyGallery::keys() as $key) {
            $stl = TrophyGallery::stlPath($key);
            $this->assertNotNull($stl, $key);
            $this->assertFileExists((string) TrophyGallery::previewPath($key));
            $this->assertLessThan(1_000_000, filesize($stl), $key.' stays under about 1 MB');
            $report = $check->check($stl);
            $this->assertTrue($report->watertight, $key);
            $this->assertSame(1, $report->shells, $key.' is one body');
            [$low, $height] = $this->zRange($stl);
            $this->assertEqualsWithDelta(0.0, $low, 0.01, $key.' stands on z = 0');
            $this->assertEqualsWithDelta(100.0, $height, 1.0, $key.' is about 100 mm tall');
        }
    }

    // ── the trophy from a figure of ours and from the customer's model, no generator ──────────

    public function test_a_ready_made_ball_becomes_a_gold_black_gold_trophy_without_the_generator(): void
    {
        $this->python();
        Http::fake();
        $file = $this->ball();
        $this->assertSame('tool', $file->origin);
        $this->assertSame('trophy', $file->origin_ref);
        $this->assertSame('ball', $file->tool_params['trophy']['figure']);
        $this->assertSame('plaque', $file->tool_params['pedestal']);
        $this->assertSame('Hráč sezóny', $file->tool_params['name']);
        // 120 mm in all (the figure and its base): a realistic size, far from a 20 mm cube
        $this->assertEqualsWithDelta(120.0, $file->bbox['z'], 3.0);
        Storage::disk('models')->assertExists('files/'.$file->uuid.'/source.stl');
        $this->assertTrue(app(MeshRepair::class)->check($file->absoluteStlPath())->watertight);

        // the colours: gold figure, black base, gold name (the farm has a machine with three spools)
        $twin = ModelPainter::twinOf($file);
        $this->assertNotNull($twin);
        $this->assertTrue($twin->refresh()->isReady(), $twin->status.' '.$twin->error);
        $this->assertSame(array_map('strtolower', (array) config('engines.paint.auto_palette_lowpoly')), $twin->tool_params['paint']['palette']);
        $this->assertCount(3, $twin->tool_params['paint']['palette']);
        // for the screenshots of the page (TROPHY_DUMP=<dir>): what the browser would be given of this real trophy
        if ($dump = getenv('TROPHY_DUMP')) {
            foreach (['base' => $file, 'twin' => $twin] as $name => $f) {
                $info = $this->act()->getJson('/api/files/'.$f->uuid)->assertOk()->json('file');
                file_put_contents($dump.'/'.$name.'.json', json_encode($info));
                file_put_contents($dump.'/'.$name.'.stl', $this->act()->get($info['stl_url'])->streamedContent());
            }
            file_put_contents($dump.'/quote.json', json_encode($this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=1')->json()));
        }
        // no generator, no credits
        $this->assertSame(0, GenerationRequest::count());
        Http::assertNothingSent();

        // another name and height later: a new file from the figure kept beside it
        $r = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'plaque', 'name' => 'MVP', 'pedestal_h' => 30])->assertCreated();
        $this->assertNotSame($file->uuid, $r->json('file.uuid'));
        $next = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame('MVP', $next->tool_params['name']);
        $this->assertEqualsWithDelta(30.0, (float) $next->tool_params['pedestal_h'], 0.01);
        $this->assertSame(0, GenerationRequest::count());
    }

    public function test_the_customers_own_model_gets_a_base_and_goes_into_an_order(): void
    {
        $this->python();
        MeshFixtures::pawedCylinderStl($this->dir.'/own.stl', 0.0, 60, 30.0);
        $uuid = $this->act()->postJson('/api/uploads', ['file' => new UploadedFile($this->dir.'/own.stl', 'own.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $r = $this->act()->postJson('/api/trophy/make', ['file' => $uuid, 'pedestal' => 'round', 'target_mm' => 150])->assertCreated();
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady());
        $this->assertSame('upload', $file->tool_params['trophy']['figure']);
        $this->assertEqualsWithDelta(150.0, $file->bbox['z'], 3.0);
        $this->assertSame(0, GenerationRequest::count());
        $gone = $this->act()->postJson('/api/trophy/make', ['file' => (string) Str::uuid(), 'pedestal' => 'round']);
        $this->assertSame(404, $gone->status(), $gone->getContent());

        $print = ModelPainter::twinOf($file) ?? $file;
        $order = $this->act()->postJson('/farm/orders', ['file' => $print->uuid, 'from' => 'tool'])->assertCreated();
        $this->assertNotNull(FarmOrder::where('token', basename($order->json('url')))->first());
    }

    /** A ball sat on a plaque a third of its width and hid it (2 Dec 2026): the plinth reaches beyond the figure, and both lines are raised on it. */
    public function test_the_plinth_holds_the_whole_figure_and_carries_both_lines(): void
    {
        $this->python();
        $file = $this->ball(['dedication' => 'Jan Novák']);
        $p = (array) $file->tool_params;
        $ball = (float) $file->bbox['z'] - (float) $p['pedestal_h_mm'];                       // the sphere's diameter: the height less the plinth
        $this->assertGreaterThan(1.2 * $ball, (float) $p['face_width_mm'], 'the plinth is wider than the ball');
        $this->assertGreaterThanOrEqual(1.2 * $ball, (float) $file->bbox['y'], 'and deeper than it');
        $this->assertCount(2, $p['text_cap_mm'], 'the name and the second line are both raised');
        $this->assertGreaterThanOrEqual(3.0, min($p['text_cap_mm']));
    }

    // ── the price ───────────────────────────────────────────────────────────────────────────────────

    public function test_one_piece_costs_the_fixed_price_of_its_size_and_the_order_says_the_same(): void
    {
        $this->python();
        $file = $this->ball([], 'runner');
        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=1')->assertOk()->json('quote');
        $this->assertNotNull($q);
        // the tier of a trophy is by its height (the size asked for), not by a plinth wider than the figure is tall
        $this->assertEquals($this->tier((float) $file->bbox['z']), $q['total']);
        $this->assertEqualsWithDelta(120.0, (float) $file->bbox['z'], 1.0);
        $this->assertEquals(0, $q['discount']);
        $this->assertFalse($q['inquiry']);
        $print = ModelPainter::twinOf($file) ?? $file;
        $order = FarmOrder::where('token', basename($this->act()->postJson('/farm/orders', ['file' => $print->uuid, 'from' => 'tool'])->assertCreated()->json('url')))->firstOrFail();
        $this->assertEquals($q['total'], (float) $order->price_total);
        $this->assertArrayNotHasKey('series', (array) $order->price);
    }

    public function test_three_pieces_cost_the_computed_price_and_the_discount_is_the_fixed_prices_minus_it(): void
    {
        $this->python();
        $file = $this->ball([], 'runner');
        $tier = $this->tier(max($file->bbox));
        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=3')->assertOk()->json('quote');
        $this->assertSame(3, $q['count']);
        $this->assertFalse($q['inquiry']);
        $this->assertEqualsWithDelta($tier * 3, $q['tier_total'], 0.01);
        $this->assertLessThan($tier * 3, $q['total'], 'the computed price is lower');
        $this->assertEqualsWithDelta($tier * 3 - $q['total'], $q['discount'], 0.01);

        // the order of the series says the very same, to the crown, and carries the discount
        $token = 'series-token-'.uniqid();
        $piece = $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => $token])->assertCreated()->json('file.uuid');
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => [['file' => $piece, 'copies' => 3]]])->assertCreated();
        $this->assertCount(1, $r->json('orders'));
        $order = FarmOrder::where('token', basename($r->json('orders.0.url')))->firstOrFail();
        $this->assertSame(3, $order->copies);
        $this->assertEquals($q['total'], (float) $order->price_total);
        $series = $order->price['series'];
        $this->assertSame(3, $series['pieces']);
        $this->assertEqualsWithDelta($q['discount'], $series['discount'], 0.01);
        $this->assertEqualsWithDelta($q['tier_total'], $series['tier_total'], 0.01);
        $this->assertFalse($series['inquiry']);
    }

    public function test_when_the_computation_is_not_lower_there_is_no_discount_and_an_inquiry_goes_to_the_operator_not_a_payment(): void
    {
        $this->python();
        $file = $this->ball([], 'runner');
        // the fixed prices set low: the computed price of three pieces is not under them
        app(FarmSettings::class)->set('statue_prices', [[300, 20]]);
        $this->app->forgetScopedInstances();
        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=3')->assertOk()->json('quote');
        $this->assertTrue($q['inquiry']);
        $this->assertEquals(0, $q['discount']);

        $token = 'series-token-'.uniqid();
        $piece = $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => $token])->assertCreated()->json('file.uuid');
        $body = ['token' => $token, 'pieces' => [['file' => $piece, 'copies' => 3]]];
        $this->act()->postJson('/api/trophy/series/order', $body)->assertStatus(422)->assertJsonPath('error', 'series_inquiry');
        $this->assertSame(0, FarmOrder::count(), 'nothing is ordered, nothing can be paid');
        $this->act()->postJson('/api/trophy/series/inquiry', $body)->assertStatus(422);       // the e-mail and the consent
        $this->act()->postJson('/api/trophy/series/inquiry', $body + ['email' => 'club@example.com', 'phone' => '777123456', 'consent' => true])->assertCreated();
        Mail::assertQueued(FarmAdminAlert::class);
        $this->assertSame(0, FarmOrder::count());
    }

    // ── a series of names from one generation ───────────────────────────────────────────────────────

    public function test_three_names_from_one_photo_are_three_bases_of_one_generation_and_three_orders(): void
    {
        $this->python();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'person', 'reason' => ''])]]])]);
        app(FarmSettings::class)->set('daily_slices_per_user', 2);
        $gen = $this->act()->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'consent' => 1, 'pedestal' => 'plaque', 'style' => 'lowpoly', 'target_mm' => 120], ['Accept' => 'application/json']);
        $gen->assertCreated()->assertJsonPath('generation.status', 'done');
        $base = ModelFile::where('uuid', $gen->json('generation.file.uuid'))->firstOrFail();
        $this->assertTrue($base->refresh()->isReady());

        $token = 'series-token-'.uniqid();
        $names = [['Jan Novák', 'Hráč sezóny'], ['Petr Svoboda', 'Nejlepší střelec'], ['Karel Dvořák', '']];
        $pieces = [];
        foreach ($names as [$name, $second]) {
            $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'name' => $name, 'dedication' => $second])->assertCreated();
            $pieces[] = ['file' => $r->json('file.uuid'), 'copies' => 1];
        }
        // one generation, three more files with a base of their own (the closed figure is kept beside each)
        $this->assertSame(1, GenerationRequest::count());
        $this->assertCount(3, array_unique(array_column($pieces, 'file')));
        foreach ($pieces as $i => $p) {
            $f = ModelFile::where('uuid', $p['file'])->firstOrFail();
            $this->assertTrue($f->refresh()->isReady());
            $this->assertSame($token, $f->tool_params['trophy_series']);
            $this->assertSame($names[$i][0], $f->tool_params['trophy_piece']['name']);
            $this->assertNotNull(ModelPainter::twinOf($f));
            Storage::disk('models')->assertExists('files/'.$f->uuid.'/source.stl');
        }

        // three names = three orders, together: the daily limit of two orders is one request here
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $this->assertCount(3, $r->json('orders'));
        $orders = FarmOrder::orderBy('id')->get();
        $this->assertCount(3, $orders);
        foreach ($orders as $i => $o) {
            $this->assertSame(1, $o->copies);
            $this->assertStringContainsString($names[$i][0], (string) $o->note);
            $this->assertStringContainsString('3', (string) $o->note);
            $this->assertArrayHasKey('series', (array) $o->price);
        }
        // a piece that is not of this series (another token) is not taken
        $this->act()->postJson('/api/trophy/series/order', ['token' => 'other-token-'.uniqid(), 'pieces' => $pieces])->assertNotFound();
    }

    // ── the names and their length ──────────────────────────────────────────────────────────────────

    public function test_the_lines_are_parsed_and_checked_against_the_plaque_before_anything_is_made(): void
    {
        $rows = TrophySeries::parse("Jan Novák; Hráč sezóny\n\n  Petr Svoboda \nJan Novák; Hráč sezóny");
        $this->assertSame([['name' => 'Jan Novák', 'dedication' => 'Hráč sezóny'], ['name' => 'Petr Svoboda', 'dedication' => ''], ['name' => 'Jan Novák', 'dedication' => 'Hráč sezóny']], $rows);
        $this->assertSame([2, 1], array_column(TrophySeries::groups($rows), 'copies'));
        $this->assertCount(4, TrophySeries::parse('', 4));
        $this->assertNull(TrophySeries::parse('', 4)[0]['name']);

        // the width of the text is measured in the font of the models, not counted in characters
        $plan = $this->getJson('/api/trophy/fit?target_mm=120&names='.rawurlencode("Petr Svoboda; Nejlepší střelec\nIng. Jan Nepomuk Novotný"))->assertOk()->json();
        $this->assertTrue($plan['fits'], 'twelve and sixteen characters, and a long name, fit a plaque that grows');
        $this->assertCount(2, $plan['lines']);
        $this->assertGreaterThan($plan['lines'][0]['name']['width_mm'], $plan['lines'][1]['name']['width_mm']);
        $this->assertGreaterThan($plan['face_mm'], $plan['plaque_w'], 'the plaque grows for the long name');
        $this->assertLessThanOrEqual(130.0, $plan['plaque_w']);
        $short = $this->getJson('/api/trophy/fit?target_mm=120&name='.rawurlencode('MVP'))->assertOk()->json();
        $this->assertSame($short['face_mm'], $short['plaque_w'], 'a short name keeps the plaque as it is');
        $this->assertGreaterThan($this->getJson('/api/trophy/fit?target_mm=80')->json('face_mm'), $this->getJson('/api/trophy/fit?target_mm=200')->json('face_mm'), 'a bigger figure has a wider plaque');
        // a second line of forty wide letters does not fit even the widest plaque
        $wide = $this->getJson('/api/trophy/fit?target_mm=120&names='.rawurlencode('Jan; '.str_repeat('W', 40)))->assertOk()->json();
        $this->assertFalse($wide['fits']);
        $this->assertTrue($wide['lines'][0]['name']['fits']);
        $this->assertFalse($wide['lines'][0]['dedication']['fits']);
    }

    public function test_a_name_too_long_for_the_plaque_is_refused_and_so_is_a_series_over_fifty(): void
    {
        $this->python();
        $file = $this->ball();
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => 'series-token-'.uniqid(), 'dedication' => str_repeat('W', 40), 'target_mm' => 120])
            ->assertStatus(422)->assertJsonPath('error', 'name_too_long');
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => 'series-token-'.uniqid(), 'name' => str_repeat('Ž', 25)])->assertStatus(422);   // over the hard limit of 24

        $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies='.implode(',', array_fill(0, 51, 1)))->assertStatus(422)->assertJsonPath('error', 'too_many');
        $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=50')->assertOk();
        $piece = $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => 'series-token-fifty-one', 'name' => 'Jan'])->assertCreated()->json('file.uuid');
        $this->act()->postJson('/api/trophy/series/order', ['token' => 'series-token-fifty-one', 'pieces' => [['file' => $piece, 'copies' => 51]]])->assertStatus(422);
        $this->assertSame(0, FarmOrder::count());
        // one piece is ordered directly, a series starts at two
        $this->act()->postJson('/api/trophy/series/order', ['token' => 'series-token-fifty-one', 'pieces' => [['file' => $piece, 'copies' => 1]]])->assertStatus(422)->assertJsonPath('error', 'not_series');
    }
}
