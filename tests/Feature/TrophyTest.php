<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\StatuePrice;
use App\Domain\Farm\TrophySeriesPrice;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyGallery;
use App\Domain\Tools\TrophyMaker;
use App\Domain\Tools\TrophySeries;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Exceptions\EngineException;
use App\Engines\Repair\PythonTool;
use App\Engines\Translate\ClaudeTranslator;
use App\Engines\Translate\FakeTranslator;
use App\Engines\Translate\Translation;
use App\Engines\Translate\Translator;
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
 * own model without a generator, the price of one piece (the fixed price of its size) and of a series (pieces × the band of the figure, one order; or an inquiry),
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

    /** A trophy of a ready-made figure with a named plaque of the automatic height (120 mm tall in all, base included: a realistic size). */
    private function ball(array $more = [], string $figure = 'ball'): ModelFile
    {
        // the faceted trophy these tests were written for: named since the smooth style is the default (6 Dec 2026, docs/AX.md §19.6)
        $r = $this->act()->postJson('/api/trophy/make', $more + ['figure' => $figure, 'pedestal' => 'plaque', 'pedestal_h' => 0, 'name' => 'Hráč sezóny', 'style' => 'lowpoly', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /** The fixed price of a size from the setting, the way StatuePrice picks it. */
    /** What ONE trophy with a figure of this height costs: the trophy bands since 8 Dec 2026 (StatuePrice::forOrder), not the statue tiers. */
    private function tier(float $mm): float
    {
        foreach (app(StatuePrice::class)->tiers(TrophySeriesPrice::KEY) as [$upTo, $price]) {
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
                ->assertSee(__('trophy.way.describe'))->assertSee(__('trophy.describe.go'))->assertSee('id="trophy-describe"', false)->assertSee('id="trophy-figure-find"', false)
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
        // a figure with an underscore in its key, and the old name of the cyclist
        $this->get('/tools/trophy/figure/table_tennis.png')->assertOk();
        $this->get('/tools/trophy/figure/bicycle.png')->assertOk();
    }

    /** Round 2 (the owner, 3 Dec 2026): most trophies stand on a square base 30 mm high; the page and the maker start there. */
    public function test_the_page_and_the_maker_start_with_a_square_base_thirty_millimetres_high(): void
    {
        $this->assertSame('square', TrophyMaker::TYPES[0]);
        $this->assertSame('square', TrophyMaker::DEFAULT_TYPE);
        $clean = TrophyMaker::clean(['target_mm' => 120]);
        $this->assertSame('square', $clean['pedestal']);
        $this->assertEqualsWithDelta(30.0, (float) $clean['pedestal_h'], 0.01);
        // the slider at "auto" (0) and a trophy made so (nothing stored) keep the automatic height; a number is the number
        $this->assertNull(TrophyMaker::clean(['target_mm' => 120, 'pedestal_h' => 0])['pedestal_h']);
        $this->assertNull(TrophyMaker::clean(['target_mm' => 120, 'pedestal_h' => null])['pedestal_h']);
        $this->assertEqualsWithDelta(18.0, (float) TrophyMaker::clean(['target_mm' => 120, 'pedestal_h' => 18])['pedestal_h'], 0.01);
        // both lines belong to every base (docs/AX.md §12: the hexagon and the column carry them too), only "none" has nowhere to put them
        $lines = ['name' => 'Jan Novák', 'dedication' => 'Hráč sezóny'];
        $this->assertSame('Hráč sezóny', TrophyMaker::clean($lines + ['pedestal' => 'round'])['dedication']);
        $this->assertEqualsWithDelta(30.0, (float) TrophyMaker::clean(['pedestal' => 'round'])['pedestal_h'], 0.01);
        $this->assertSame('Jan Novák', TrophyMaker::clean($lines)['name']);
        $this->assertSame('Hráč sezóny', TrophyMaker::clean($lines + ['pedestal' => 'plaque'])['dedication']);
        $this->assertSame('Jan Novák', TrophyMaker::clean($lines + ['pedestal' => 'hexagon'])['name']);
        $this->assertSame('', TrophyMaker::clean($lines + ['pedestal' => 'none'])['name']);

        $html = $this->get('/tools/trophy')->assertOk()->getContent();
        $this->assertStringContainsString('defBase: "square"', $html);
        $this->assertStringContainsString('defHeight: 30', $html);
        $this->assertMatchesRegularExpression('/name="trophy_base" value="square"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="trophy_base" value="plaque"\s+checked/', $html);
        // the square tile is the first of the bases
        $this->assertLessThan(strpos($html, 'data-base-for="plaque"'), strpos($html, 'data-base-for="square"'));
        $this->assertMatchesRegularExpression('/id="trophy-height"[^>]*value="30"/', $html);
        $this->assertMatchesRegularExpression('/id="trophy-height"[^>]*min="0"/', $html, 'the automatic height stays reachable');
    }

    public function test_the_ready_made_figures_are_closed_one_body_and_stand_on_the_bed(): void
    {
        $this->python();
        $check = app(MeshRepair::class);
        // round 2: about twenty generated statuettes (scripts/trophy_gallery.py); every key of the list has its files
        $this->assertSame(TrophyGallery::KEYS, TrophyGallery::keys(), 'every listed figure has its STL and its picture');
        $this->assertGreaterThanOrEqual(20, count(TrophyGallery::keys()));
        $this->assertSame('cyclist', TrophyGallery::resolve('bicycle'), 'the old name of the cyclist still works');
        foreach (TrophyGallery::keys() as $key) {
            $stl = TrophyGallery::stlPath($key);
            $this->assertNotNull($stl, $key);
            $this->assertFileExists((string) TrophyGallery::previewPath($key));
            $this->assertSame([300, 300], array_slice((array) getimagesize((string) TrophyGallery::previewPath($key)), 0, 2), $key.' has the picture of the tile');
            $triangles = unpack('V', (string) file_get_contents($stl, false, null, 80, 4))[1];
            $this->assertLessThanOrEqual(150_000, $triangles, $key.' has at most 150 000 triangles');
            $this->assertGreaterThan(20_000, $triangles, $key.' is a detailed model, not one of primitives');
            $report = $check->check($stl);
            $this->assertTrue($report->watertight, $key);
            $this->assertSame(1, $report->shells, $key.' is one body');
            [$low, $height] = $this->zRange($stl);
            $this->assertEqualsWithDelta(0.0, $low, 0.01, $key.' stands on z = 0');
            $this->assertEqualsWithDelta(100.0, $height, 1.0, $key.' is about 100 mm tall');
        }
    }

    /**
     * The variants (the owner, 3 Dec 2026: "nech vygenerovat pro každý sport aspoň 5 variant", docs/AX.md §11): every sport has at least five
     * figures, `<key>` first and `<key>_2` … after it, and each of them is a printable statuette like the first. One run of Python reads them all.
     */
    public function test_every_sport_has_at_least_five_figures_and_each_is_a_closed_statuette_on_the_bed(): void
    {
        $this->python();
        $figures = TrophyGallery::figures();
        foreach (TrophyGallery::KEYS as $key) {
            $variants = TrophyGallery::variants($key);
            $this->assertGreaterThanOrEqual(5, count($variants), $key.' has at least five figures');
            $this->assertSame($key, $variants[0], 'the first figure of a sport is the sport\'s own key');
            foreach (array_slice($variants, 1) as $v) {
                $this->assertMatchesRegularExpression('/^'.$key.'_\d+$/', $v);
                $this->assertSame($key, TrophyGallery::sport($v));
                $this->assertSame($v, TrophyGallery::resolve($v));
            }
        }
        $this->assertSame($figures, array_values(array_unique($figures)));
        $this->assertSame('cyclist', TrophyGallery::sport('bicycle'));
        // what is not there is not offered: a number beyond the files, the first figure under a number, a sport that is none
        foreach (['football_99', 'football_1', 'football_0', 'football_02', 'nope_2', 'football_', '_2', 'hockey_goalie_x'] as $bad) {
            $this->assertNull(TrophyGallery::resolve($bad), $bad);
            $this->assertNull(TrophyGallery::stlPath($bad), $bad);
            $this->assertNotContains($bad, TrophyGallery::accepted());
        }
        $this->assertContains('hockey_goalie_2', TrophyGallery::accepted());
        $this->assertContains('bicycle', TrophyGallery::accepted());

        $rows = app(PythonTool::class)->runScript('../../scripts/trophy_variants.py', ['closed'], 600);
        $this->assertEqualsCanonicalizing($figures, array_keys($rows), 'the script and the page list the same figures');
        foreach ($figures as $name) {
            $r = $rows[$name];
            $this->assertTrue($r['watertight'], $name.' is closed');
            $this->assertSame(1, $r['bodies'], $name.' is one body');
            $this->assertLessThanOrEqual(150_000, $r['faces'], $name.' has at most 150 000 triangles');
            $this->assertGreaterThan(20_000, $r['faces'], $name.' is a detailed model');
            $this->assertEqualsWithDelta(0.0, $r['z0'], 0.01, $name.' stands on z = 0');
            $this->assertEqualsWithDelta(100.0, $r['height'], 1.0, $name.' is about 100 mm tall');
            $this->assertSame([300, 300], array_slice((array) getimagesize((string) TrophyGallery::previewPath($name)), 0, 2), $name.' has the picture of its tile');
        }
    }

    /**
     * Round 3 (the owner, 7 Dec 2026: "Nech vygenerovat dalších 5 kvalitních trofejí pro každý sport, přidej nohejbal", docs/AX.md §22): every
     * sport of before has ten figures or more (`<key>_6` … `<key>_10`, table tennis `_7` … `_11`), and nohejbal is a sport of its own with five,
     * after volleyball, with its tile and its name in three languages. The closedness of every file is checked by the test above.
     */
    public function test_round_three_gives_every_sport_ten_figures_and_adds_nohejbal(): void
    {
        $i = array_search('nohejbal', TrophyGallery::KEYS, true);
        $this->assertNotFalse($i, 'nohejbal is a sport');
        $this->assertSame('volleyball', TrophyGallery::KEYS[$i - 1], 'nohejbal comes after volleyball');
        $this->assertCount(25, TrophyGallery::KEYS);
        $this->assertSame(['nohejbal', 'nohejbal_2', 'nohejbal_3', 'nohejbal_4', 'nohejbal_5'], TrophyGallery::variants('nohejbal'));
        $this->assertSame('nohejbal', TrophyGallery::sport('nohejbal_4'));
        $this->assertContains('nohejbal_5', TrophyGallery::accepted());
        foreach (TrophyGallery::KEYS as $key) {
            if ($key === 'nohejbal') {
                continue;
            }
            $variants = TrophyGallery::variants($key);
            $this->assertGreaterThanOrEqual(10, count($variants), $key.' has ten figures or more');
            $this->assertLessThanOrEqual(TrophyGallery::MAX_VARIANTS, count($variants), $key);
            foreach (range(6, 10) as $n) {
                $this->assertContains($key.'_'.($key === 'table_tennis' ? $n + 1 : $n), $variants, $key.' has its figures of round 3');
            }
        }
        foreach (['cs' => ['/tools/trophy', 'Nohejbal'], 'en' => ['/en/tools/trophy', 'Footvolley (nohejbal)'], 'es' => ['/es/tools/trophy', 'Futvóley (nohejbal)']] as $lang => [$path, $label]) {
            app()->setLocale($lang);
            $this->assertSame($label, __('trophy.figure.nohejbal'), $lang);
            $html = $this->get($path)->assertOk()->assertSee($label)->getContent();
            $this->assertStringContainsString('data-sport="nohejbal"', $html, $lang.': the tile of nohejbal');
            $this->assertStringContainsString('nohejbal_5', $html, $lang.': its variants are offered');
            $this->assertLessThan(strpos($html, 'data-sport="handball"'), strpos($html, 'data-sport="nohejbal"'), $lang);
            $this->assertGreaterThan(strpos($html, 'data-sport="volleyball"'), strpos($html, 'data-sport="nohejbal"'), $lang);
        }
        app()->setLocale('cs');
        $this->get('/tools/trophy/figure/nohejbal.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/tools/trophy/figure/nohejbal_3.png')->assertOk();
    }

    /** A variant makes a trophy and its own key is kept with it; the lines typed in the window's question come with the first request. */
    public function test_a_variant_makes_a_trophy_with_the_lines_typed_in_the_window_and_keeps_its_key(): void
    {
        $this->python();
        Http::fake();
        // "Pokračovat": the two lines of the question go with the make request (the default base: square, 30 mm), 120 mm of figure
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'football_3', 'name' => 'Hráč sezóny', 'dedication' => 'FK Slavoj 2026', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);
        $this->assertSame('football_3', $file->tool_params['trophy']['figure'], 'the exact variant is kept');
        $this->assertSame('square', $file->tool_params['pedestal']);
        $this->assertSame('Hráč sezóny', $file->tool_params['name']);
        $this->assertSame('FK Slavoj 2026', $file->tool_params['dedication']);
        $this->assertEqualsWithDelta(150.0, $file->bbox['z'], 1.0, '120 mm of figure on 30 mm of base');
        $this->assertTrue(app(MeshRepair::class)->check($file->absoluteStlPath())->watertight);

        // "Bez nápisu": the same request without a line is a trophy too, with nothing written on it (never a sample text)
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'cup_2', 'target_mm' => 100]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $plain = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($plain->refresh()->isReady(), $plain->status.' '.$plain->error);
        $this->assertSame('cup_2', $plain->tool_params['trophy']['figure']);
        $this->assertSame('', (string) ($plain->tool_params['name'] ?? ''));
        $this->assertSame('', (string) ($plain->tool_params['dedication'] ?? ''));
        $this->assertNotNull($this->act()->getJson('/api/trophy/'.$plain->uuid.'/quote?copies=1')->assertOk()->json('quote'), 'a trophy without a line has its price and can be ordered');

        // a variant that is not there is refused before anything is made
        foreach (['football_99', 'football_1', 'nope_2'] as $bad) {
            $this->act()->postJson('/api/trophy/make', ['figure' => $bad, 'target_mm' => 120])->assertStatus(422)->assertJsonValidationErrors('figure');
        }
        $this->assertSame(0, GenerationRequest::count());
        Http::assertNothingSent();
    }

    /**
     * The window (the owner, 3 Dec 2026): the ready-made trophies come first and take most of it, one tile a sport with its figures; the three
     * other ways are under them; then the question about the lettering; and the lettering is the first step of the panel.
     */
    public function test_the_window_puts_the_gallery_first_offers_the_variants_and_asks_for_the_lettering(): void
    {
        foreach (['cs' => '/tools/trophy', 'en' => '/en/tools/trophy', 'es' => '/es/tools/trophy'] as $lang => $path) {
            app()->setLocale($lang);
            $page = $this->get($path)->assertOk();
            $html = $page->getContent();
            $at = fn (string $what): int => strpos($html, $what) !== false ? (int) strpos($html, $what) : $this->fail($lang.': '.$what.' is not in the page');
            // the gallery before the other ways, each of which is still there
            $this->assertLessThan($at('data-other-ways'), $at('id="trophy-figures"'), $lang);
            foreach (['photo', 'file', 'describe'] as $way) {
                $this->assertLessThan($at('data-way="'.$way.'"'), $at('data-other-ways'), $lang.': '.$way.' comes under the gallery');
            }
            $this->assertLessThan($at('data-other-ways'), $at('data-way="figure"'), $lang);
            $page->assertSee(__('trophy.window.pick'))->assertSee(__('trophy.ways.other'))->assertSee('id="trophy-photo-go"', false)->assertSee('id="trophy-file-pick"', false)->assertSee('id="trophy-describe-go"', false);
            $this->assertStringNotContainsString(__('trophy.window.hint'), $html, 'no "four equal ways" any more');
            // one tile a sport, and with it the figures to choose from (the first is the sport's own key)
            $this->assertSame(count(TrophyGallery::keys()), substr_count($html, 'data-sport="'), $lang);
            foreach (TrophyGallery::keys() as $key) {
                $this->assertSame(1, preg_match('/data-sport="'.$key.'"[^>]*data-variants="([^"]*)"/', $html, $m), $key);
                $variants = json_decode(html_entity_decode($m[1]), true);
                $this->assertSame(TrophyGallery::variants($key), array_column($variants, 'key'), $key);
                foreach ($variants as $v) {
                    $this->assertStringContainsString('/tools/trophy/figure/'.$v['key'].'.png', $v['image']);
                }
            }
            // the question every way ends with: two lines, go on, without lettering, "it can be changed later" (never after the order)
            $this->assertLessThan($at('id="trophy-ask"'), $at('id="trophy-pick"'), $lang);
            $page->assertSee('id="trophy-podium"', false)->assertSee(__('trophy.quick.podium'))
                ->assertSee('id="trophy-ask-total"', false)->assertSee('id="trophy-retry"', false)
                ->assertSee('id="trophy-ask-name"', false)->assertSee('id="trophy-ask-ded"', false)->assertSee('id="trophy-ask-go"', false)->assertSee('id="trophy-ask-skip"', false)
                ->assertSee('id="trophy-variants"', false)->assertSee(__('trophy.ask.title'))->assertSee(__('trophy.ask.go'))->assertSee(__('trophy.ask.skip'))->assertSee(__('trophy.ask.later'))
                ->assertSee(__('trophy.variants.pick'))->assertSee(__('trophy.text.included'));
            $this->assertMatchesRegularExpression('/id="trophy-ask-name"[^>]*maxlength="24"/', $html);
            $this->assertMatchesRegularExpression('/id="trophy-ask-ded"[^>]*maxlength="40"/', $html);
            // the examples are placeholders only: no field of the page starts with a text
            $this->assertDoesNotMatchRegularExpression('/id="trophy-(ask-)?(name|ded)"[^>]*\svalue="[^"]/', $html);
            // the lettering is step 1 of the panel, before the style and the base, and the hint over the stage is in the page
            $this->assertLessThan($at('id="sec-style"'), $at('id="sec-text"'), $lang);
            $this->assertLessThan($at('id="sec-base"'), $at('id="sec-style"'), $lang);
            $this->assertLessThan($at('id="sec-series"'), $at('id="sec-base"'), $lang);
            $page->assertSee('id="trophy-hint"', false)->assertSee(__('trophy.hint.here'))->assertSee(__('trophy.hint.here.phone'));
            foreach (['trophy.window.pick', 'trophy.window.pick.hint', 'trophy.ways.other', 'trophy.variants.pick', 'trophy.variants.item', 'trophy.ask.title', 'trophy.ask.go', 'trophy.ask.skip',
                'trophy.ask.later', 'trophy.ask.back', 'trophy.text.included', 'trophy.hint.here', 'trophy.hint.here.phone', 'trophy.hint.close'] as $k) {
                $this->assertNotSame($k, __($k), $lang.' '.$k);
            }
            $this->assertDoesNotMatchRegularExpression('/>\s*trophy\.[a-z_.]+\s*</', $html, $lang);
        }
        app()->setLocale('cs');
        $this->get('/tools/trophy/figure/football_2.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/tools/trophy/figure/hockey_goalie_3.png')->assertOk();
        $this->get('/tools/trophy/figure/football_99.png')->assertNotFound();
        $this->get('/tools/trophy/figure/football_1.png')->assertNotFound();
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
        $this->assertNull($file->tool_params['pedestal_h'], 'the automatic height was asked for');
        $this->assertSame('Hráč sezóny', $file->tool_params['name']);
        // the figure alone is 120 mm, its base comes under it: a realistic size, far from a 20 mm cube
        $this->assertEqualsWithDelta(120.0, $file->bbox['z'] - $file->tool_params['pedestal_h_mm'], 1.0);
        $this->assertGreaterThan(130.0, $file->bbox['z']);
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
        $r = $this->act()->postJson('/api/trophy/make', ['file' => $uuid, 'pedestal' => 'round', 'pedestal_h' => 0, 'target_mm' => 150])->assertCreated();
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady());
        $this->assertSame('upload', $file->tool_params['trophy']['figure']);
        $this->assertEqualsWithDelta(150.0, $file->bbox['z'] - $file->tool_params['pedestal_h_mm'], 1.0);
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
        // the ball of the gallery is 94.4 mm wide at 100 mm of height (with its small foot): its width in this file
        $ball = 0.944 * ((float) $file->bbox['z'] - (float) $p['pedestal_h_mm']);
        // (3 Dec 2026: a quarter beyond the whole figure was a table under a player; six tenths of the figure each way is the floor)
        $this->assertGreaterThanOrEqual(0.6 * $ball - 0.5, (float) $p['plinth_mm'][0], 'the plinth is no narrow stalk under the ball');
        $this->assertGreaterThanOrEqual(0.6 * $ball - 0.5, (float) $p['plinth_mm'][1], 'nor a shallow one');
        $this->assertLessThan($ball, (float) $p['plinth_mm'][0], 'and it is not a table under it');
        $this->assertCount(2, $p['text_cap_mm'], 'the name and the second line are both raised');
        $this->assertGreaterThanOrEqual(3.0, min($p['text_cap_mm']));
    }

    /** Round 2: the square base is a plinth too. With no word about the base a trophy stands on it, 30 mm high, and carries the name and the second line. */
    public function test_a_trophy_on_the_default_square_base_is_thirty_millimetres_high_and_carries_both_lines(): void
    {
        $this->python();
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'cup', 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026', 'style' => 'smooth', 'target_mm' => 150]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);
        $p = (array) $file->tool_params;
        $this->assertSame('square', $p['pedestal']);
        $this->assertSame('Jan Novák', $p['name']);
        $this->assertSame('Hráč sezóny 2026', $p['dedication']);
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h'], 0.01);
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h_mm'], 1.5, 'the base is 30 mm high in the file');
        $this->assertCount(2, $p['text_cap_mm'], 'the name and the second line are both raised on the front face');
        $this->assertGreaterThanOrEqual(3.0, min($p['text_cap_mm']));
        // a square: as deep as wide; it follows the cup's foot and is at least six tenths of the cup over its handles (3 Dec 2026)
        $this->assertEqualsWithDelta((float) $p['plinth_mm'][0], (float) $p['plinth_mm'][1], 1.0);
        $figure = (float) $file->bbox['z'] - (float) $p['pedestal_h_mm'];                     // the cup is 100 high and 122.5 wide over its handles
        $this->assertGreaterThanOrEqual(0.6 * 1.225 * $figure - 0.5, (float) $p['plinth_mm'][0]);
        $this->assertLessThan(1.225 * $figure, (float) $p['plinth_mm'][0], 'the handles reach beyond the plinth, the plinth is not a table');
        // a realistic size: the figure is 150 mm, the 30 mm of the base come under it
        $this->assertEqualsWithDelta(180.0, (float) $file->bbox['z'], 1.5);
        $report = app(MeshRepair::class)->check($file->absoluteStlPath());
        $this->assertTrue($report->watertight);
        $this->assertSame(1, $report->shells);
        // the three colours: figure, base, lines
        $twin = ModelPainter::twinOf($file);
        $this->assertNotNull($twin);
        $this->assertTrue($twin->refresh()->isReady(), $twin->status.' '.$twin->error);
        $this->assertCount(3, $twin->tool_params['paint']['palette']);

        // the automatic height is still there, and a round base takes no line
        $auto = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'square', 'pedestal_h' => 0, 'name' => 'Jan Novák', 'dedication' => ''])->assertCreated();
        $low = ModelFile::where('uuid', $auto->json('file.uuid'))->firstOrFail();
        $this->assertNull($low->tool_params['pedestal_h']);
        $this->assertLessThan(25.0, (float) $low->tool_params['pedestal_h_mm']);
        $this->assertCount(1, $low->tool_params['text_cap_mm']);
    }

    /** The round base of a trophy is a cylinder 30 mm high with both lines wrapped round its front (the owner, 3 Dec 2026). */
    public function test_a_trophy_on_the_round_base_is_thirty_millimetres_high_and_carries_both_lines_round_its_front(): void
    {
        $this->python();
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'hockey', 'pedestal' => 'round', 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026', 'style' => 'smooth', 'target_mm' => 150]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);
        $p = (array) $file->tool_params;
        $this->assertSame('round', $p['pedestal']);
        $this->assertSame('Jan Novák', $p['name']);
        $this->assertSame('Hráč sezóny 2026', $p['dedication']);
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h'], 0.01, 'the default height');
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h_mm'], 1.5);
        $this->assertTrue((bool) ($p['text_wrapped'] ?? false), 'the lines are wrapped round the cylinder, not on a flat plate');
        $this->assertCount(2, $p['text_cap_mm']);
        $this->assertGreaterThanOrEqual(3.0, min($p['text_cap_mm']));
        // each line stays on the arc that reads from the front (120 degrees of the circumference; face_width_mm x 0.86 is that arc)
        $this->assertLessThanOrEqual(0.86 * (float) $p['face_width_mm'] + 0.2, max($p['text_width_mm']));
        // a cylinder under the skates (3 Dec 2026: no longer a quarter beyond the stick): narrower than the whole player, at least a quarter of his height
        $this->assertEqualsWithDelta((float) $p['plinth_mm'][0], (float) $p['plinth_mm'][1], 0.1);
        $this->assertLessThan(max((float) $file->bbox['x'], (float) $file->bbox['y']), (float) $p['plinth_mm'][0]);
        $this->assertGreaterThanOrEqual(0.25 * 150.0, (float) $p['plinth_mm'][0]);
        $report = app(MeshRepair::class)->check($file->absoluteStlPath());
        $this->assertTrue($report->watertight);
        $this->assertSame(1, $report->shells, 'one watertight shell');
        // the colours as on the square one: gold figure, black base, gold lines; the wrapped lines are found triangle by triangle
        $twin = ModelPainter::twinOf($file);
        $this->assertNotNull($twin);
        $parts = (string) Storage::disk('models')->get('files/'.$twin->uuid.'/paint/states.bin');
        $this->assertGreaterThan(500, substr_count($parts, chr(2)), 'the wrapped lines are a part of their own');
        $this->assertGreaterThan(500, substr_count($parts, chr(1)));
        $this->assertGreaterThan(substr_count($parts, chr(2)), substr_count($parts, chr(0)), 'and the figure is not taken for lettering');
        $this->assertTrue($twin->refresh()->isReady(), $twin->status.' '.$twin->error);
        $this->assertSame(array_map('strtolower', (array) config('engines.paint.auto_palette')), $twin->tool_params['paint']['palette']);

        // a long name grows the cylinder (the page's plan), a name too long even at 3 mm capitals is refused as on the plaque
        $plan = $this->act()->getJson('/api/trophy/fit?target_mm=150&name='.urlencode('Maximilián Hohenlohe').'&dedication=')->assertOk()->json();
        $this->assertTrue($plan['fits']);
        $long = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'round', 'name' => 'Maximilián Hohenlohe', 'dedication' => '', 'plaque_w' => $plan['plaque_w']])->assertCreated();
        $grown = ModelFile::where('uuid', $long->json('file.uuid'))->firstOrFail();
        $this->assertGreaterThanOrEqual(3.0, min($grown->tool_params['text_cap_mm']));
    }

    /** The old name of a renamed figure (bicycle, round 1) still makes its trophy. */
    public function test_the_old_key_of_a_renamed_figure_still_makes_a_trophy(): void
    {
        $this->python();
        $file = $this->ball([], 'bicycle');
        $this->assertSame('cyclist', $file->tool_params['trophy']['figure']);
    }

    // ── the figure described in words ───────────────────────────────────────────────────────────────

    public function test_a_description_becomes_a_text_generation_with_the_trophy_prefix_and_its_model_a_trophy(): void
    {
        $this->python();
        $r = $this->act()->postJson('/api/generate', ['prompt' => 'šachový kůň', 'tool' => 'trophy', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $r->assertJsonPath('generation.status', 'done');
        $gen = GenerationRequest::where('token', $r->json('generation.token'))->firstOrFail();
        $this->assertSame('text', $gen->type);
        $this->assertSame(TrophyMaker::TEXT_PREFIX.'šachový kůň', $gen->prompt);
        $this->assertStringContainsString('trophy statuette', $gen->prompt);
        $this->assertStringContainsString('no base', $gen->prompt);
        $this->assertTrue(TrophyMaker::isTextFigure($gen));
        // without the word of the trophy page the same words are an ordinary text generation
        $plain = $this->act()->postJson('/api/generate', ['prompt' => 'šachový kůň', 'target_mm' => 120])->assertCreated();
        $this->assertSame('šachový kůň', GenerationRequest::where('token', $plain->json('generation.token'))->value('prompt'));
        $this->act()->postJson('/api/trophy/make', ['generation' => $plain->json('generation.token')])->assertNotFound();

        // its model gets the base, the lines, the faceted look and the colours like any trophy
        $made = $this->act()->postJson('/api/trophy/make', ['generation' => $gen->token, 'name' => 'Jan Novák', 'dedication' => 'Šachový turnaj', 'style' => 'lowpoly', 'faces' => 1200, 'target_mm' => 120]);
        $this->assertSame(201, $made->status(), $made->getContent());
        $file = ModelFile::where('uuid', $made->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);
        $this->assertSame('text', $file->tool_params['trophy']['figure']);
        $this->assertSame($gen->token, $file->tool_params['trophy']['generation']);
        $this->assertSame('square', $file->tool_params['pedestal']);
        $this->assertSame($this->user->id, $file->owner_user_id);
        $this->assertTrue((bool) ($file->tool_params['lowpoly'] ?? false), 'the faceted style works on a figure from words');
        $this->assertCount(2, $file->tool_params['text_cap_mm']);
        $this->assertGreaterThan(100.0, (float) $file->bbox['z']);
        $this->assertNotNull(ModelPainter::twinOf($file));
        // another base without the generator, and the price of its size
        $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'round', 'pedestal_h' => 0])->assertCreated();
        $this->assertSame(2, GenerationRequest::count());
        $quote = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=1')->assertOk()->json('quote');
        $this->assertGreaterThan(0, (float) $quote['total']);

        // English words (what the fake translator takes these for) went on as typed; they stay with the request and the trophy too
        $this->assertSame('šachový kůň', $gen->description['trophy_words']);
        $this->assertSame('šachový kůň', $file->tool_params['trophy']['words']);

        // the daily limit of free generations holds for the words as for a photo
        config(['ai.daily_limits.generate_user' => 0]);
        $this->act()->postJson('/api/generate', ['prompt' => 'hokejista s holí', 'tool' => 'trophy'])->assertStatus(429);        // (an account is offered the paid one: "credit")
        // and the words have their length
        $this->act()->postJson('/api/generate', ['prompt' => 'ab', 'tool' => 'trophy'])->assertStatus(422);
    }

    /** "hokejista s holí" went to the generator as it was typed (3 Dec 2026): the app's translator makes it English first; without it the words go on as they are. */
    public function test_a_czech_description_reaches_the_generator_in_english_and_as_typed_when_the_translator_is_down(): void
    {
        $this->python();
        FakeTranslator::reset();
        FakeTranslator::$detects = 'cs';
        $r = $this->act()->postJson('/api/generate', ['prompt' => 'hokejista  s holí', 'tool' => 'trophy', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $gen = GenerationRequest::where('token', $r->json('generation.token'))->firstOrFail();
        // the fake translator answers "[en] <text>": the prompt of the generator is the prefix and the English words
        $this->assertSame(TrophyMaker::TEXT_PREFIX.'[en] hokejista s holí', $gen->prompt);
        $this->assertTrue(TrophyMaker::isTextFigure($gen));
        $this->assertSame('hokejista  s holí', $gen->description['trophy_words'], 'the words as typed are kept');
        $this->assertCount(1, FakeTranslator::$calls);
        $this->assertSame(['en'], FakeTranslator::$calls[0]['to']);
        $this->assertNull(FakeTranslator::$calls[0]['from'], 'the language is found out, not assumed');
        // a description from another page is not translated
        $this->act()->postJson('/api/generate', ['prompt' => 'hokejista s holí', 'target_mm' => 120])->assertCreated();
        $this->assertCount(1, FakeTranslator::$calls);

        // the translator is down (it throws): the words go to the generator as typed, a figure is still made
        $this->app->instance(Translator::class, new class implements Translator
        {
            public function available(): bool
            {
                return true;
            }

            public function translate(string $text, array $to, ?string $from = null, string $style = self::STYLE_FAITHFUL, array $context = []): Translation
            {
                throw new EngineException('Translation API HTTP 529');
            }
        });
        $down = $this->act()->postJson('/api/generate', ['prompt' => 'rybář s kaprem', 'tool' => 'trophy', 'target_mm' => 120])->assertCreated();
        $this->assertSame(TrophyMaker::TEXT_PREFIX.'rybář s kaprem', GenerationRequest::where('token', $down->json('generation.token'))->value('prompt'));
        $down->assertJsonPath('generation.status', 'done');
        // and not set up at all (no key): the same
        $this->app->instance(Translator::class, new ClaudeTranslator(['api_key' => '']));
        $none = $this->act()->postJson('/api/generate', ['prompt' => 'lyžař ve sjezdu', 'tool' => 'trophy', 'target_mm' => 120])->assertCreated();
        $this->assertSame(TrophyMaker::TEXT_PREFIX.'lyžař ve sjezdu', GenerationRequest::where('token', $none->json('generation.token'))->value('prompt'));
        FakeTranslator::reset();
    }

    // ── the price ───────────────────────────────────────────────────────────────────────────────────

    public function test_one_piece_costs_the_fixed_price_of_its_size_and_the_order_says_the_same(): void
    {
        $this->python();
        $file = $this->ball([], 'runner');
        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=1')->assertOk()->json('quote');
        $this->assertNotNull($q);
        // the tier of a trophy is by the height of its figure (the size asked for), not by a plinth wider than the figure is tall
        $this->assertEquals($this->tier(120.0), $q['total']);
        $this->assertEqualsWithDelta(120.0, (float) $file->bbox['z'] - (float) $file->tool_params['pedestal_h_mm'], 1.0);
        $this->assertEquals($q['total'], $q['unit']);
        $this->assertFalse($q['inquiry']);
        $print = ModelPainter::twinOf($file) ?? $file;
        $order = FarmOrder::where('token', basename($this->act()->postJson('/farm/orders', ['file' => $print->uuid, 'from' => 'tool'])->assertCreated()->json('url')))->firstOrFail();
        $this->assertEquals($q['total'], (float) $order->price_total);
        $this->assertArrayNotHasKey('series', (array) $order->price);
    }

    /**
     * The owner, 3 Dec 2026: the fixed price is the one of the figure's height ("Výška figury"), so the 30 mm base a trophy starts with
     * does not push it a tier up. 120 mm on 30 mm is about 150 mm in all and costs what 120 mm costs, alone and as the measure of a series.
     */
    public function test_the_fixed_price_is_by_the_height_of_the_figure_not_of_the_figure_and_its_base(): void
    {
        $this->python();
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'hockey', 'name' => 'Jan Novák', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);
        $this->assertSame('square', $file->tool_params['pedestal']);
        $this->assertEqualsWithDelta(30.0, (float) $file->tool_params['pedestal_h_mm'], 1.0);
        $this->assertEqualsWithDelta(150.0, (float) $file->bbox['z'], 1.5, 'the figure of 120 mm on its base of 30 mm');
        $this->assertEqualsWithDelta(120.0, (float) $file->tool_params['trophy']['target_mm'], 0.01);
        $statues = app(StatuePrice::class);
        $this->assertEqualsWithDelta(120.0, (float) $statues->trophyFigure($file), 0.01);
        $this->assertEqualsWithDelta(120.0, (float) $statues->trophyFigure(ModelPainter::twinOf($file)), 0.01, 'the coloured twin says the same');
        // the tiers of the setting: 120 mm and 150 mm are two different prices, or this test would say nothing
        $this->assertNotEquals($this->tier(120.0), $this->tier(150.0));

        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=1')->assertOk()->json('quote');
        $this->assertEquals($this->tier(120.0), $q['total']);
        $print = ModelPainter::twinOf($file) ?? $file;
        $order = FarmOrder::where('token', basename($this->act()->postJson('/farm/orders', ['file' => $print->uuid, 'from' => 'tool'])->assertCreated()->json('url')))->firstOrFail();
        $this->assertEquals($this->tier(120.0), (float) $order->price_total);
        $this->assertEqualsWithDelta(120.0, (float) $order->price['statue']['size_mm'], 0.1);

        // a series is priced by the same height of the figure: three pieces = three times the series band up to 120 mm (docs/AX.md §19)
        $three = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=3')->assertOk()->json('quote');
        $this->assertEqualsWithDelta(app(TrophySeriesPrice::class)->bandFor(120.0)[1] * 3, $three['total'], 0.01);
        $this->assertEquals(120, $three['band_mm']);

        // a trophy that does not say its figure's height (an older one) is measured: its height less its base
        $old = $file->replicate(['uuid']);
        $old->uuid = (string) Str::uuid();
        $params = (array) $file->tool_params;
        unset($params['trophy']['target_mm']);
        $old->tool_params = $params;
        $old->save();
        $this->assertEqualsWithDelta(120.0, (float) $statues->trophyFigure($old), 1.5);
    }

    public function test_three_pieces_cost_three_times_the_band_of_the_figure_and_are_one_order(): void
    {
        $this->python();
        $file = $this->ball([], 'runner');
        $unit = app(TrophySeriesPrice::class)->bandFor(120.0)[1];
        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=3')->assertOk()->json('quote');
        $this->assertSame(3, $q['count']);
        $this->assertFalse($q['inquiry']);
        $this->assertEquals($unit, $q['unit']);
        $this->assertEqualsWithDelta($unit * 3, $q['total'], 0.01);

        // the one order of the series says the very same, to the crown (docs/AX.md §19)
        $token = 'series-token-'.uniqid();
        $piece = $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => $token])->assertCreated()->json('file.uuid');
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => [['file' => $piece, 'copies' => 3]]])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertTrue($order->isSeries());
        $this->assertSame(1, $order->copies);
        $this->assertSame(3, $order->series['pieces'][0]['copies']);
        $this->assertEquals($q['total'], (float) $order->price_total);
        $this->assertSame(3, $order->price['series']['pieces']);
        $this->assertEquals($unit, $order->price['series']['unit']);
    }

    public function test_a_figure_taller_than_every_band_goes_to_an_inquiry_to_the_operator_not_a_payment(): void
    {
        $this->python();
        $file = $this->ball([], 'runner');
        // the bands set low: no band reaches a figure of 120 mm
        app(FarmSettings::class)->set('trophy_series_prices', [[100, 300]]);
        $this->app->forgetScopedInstances();
        $q = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=3')->assertOk()->json('quote');
        $this->assertTrue($q['inquiry']);
        $this->assertNull($q['unit']);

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

        // three names = ONE order of three pieces (docs/AX.md §19): the daily limit counts it once
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $this->assertCount(1, $r->json('orders'));
        $this->assertSame(1, FarmOrder::count());
        $order = FarmOrder::firstOrFail();
        $this->assertTrue($order->isSeries());
        $this->assertSame(3, $order->price['series']['pieces']);
        foreach ($names as $i => [$name]) {
            $this->assertStringContainsString($name, (string) $order->note);
            $this->assertSame($name, $order->series['pieces'][$i]['name']);
        }
        // a piece that is not of this series (another token) is not taken
        $this->act()->postJson('/api/trophy/series/order', ['token' => 'other-token-'.uniqid(), 'pieces' => $pieces])->assertNotFound();
    }

    /** A person from a photo made on the trophy page stands on the square plinth with both lines, and keeps them when the base is made again. */
    public function test_a_figure_from_a_photo_made_for_a_trophy_has_the_square_plinth_with_both_lines(): void
    {
        $this->python();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'person', 'reason' => ''])]]])]);
        $gen = $this->act()->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'tool' => 'trophy', 'consent' => 1, 'pedestal' => 'square', 'pedestal_h' => 30,
            'pedestal_name' => 'Jan Novák', 'pedestal_dedication' => 'Hráč sezóny', 'style' => 'lowpoly', 'target_mm' => 120], ['Accept' => 'application/json']);
        $gen->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::where('token', $gen->json('generation.token'))->firstOrFail();
        $this->assertTrue((bool) ($req->description['trophy'] ?? false));
        $this->assertSame('Jan Novák', $req->description['pedestal_name']);
        $this->assertSame('Hráč sezóny', $req->description['pedestal_dedication']);
        $base = ModelFile::where('uuid', $gen->json('generation.file.uuid'))->firstOrFail();
        $this->assertTrue($base->refresh()->isReady());
        // another name on the same base: both lines stay with the square plinth of a trophy (without the page's word a square base has none)
        $r = $this->act()->postJson('/api/trophy/'.$base->uuid.'/base', ['pedestal' => 'square', 'pedestal_h' => 30, 'name' => 'Petr Svoboda', 'dedication' => 'Nejlepší střelec'])->assertCreated();
        $next = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame('Petr Svoboda', $next->tool_params['name']);
        $this->assertSame('Nejlepší střelec', $next->tool_params['dedication']);
        $this->assertEqualsWithDelta(30.0, (float) $next->tool_params['pedestal_h_mm'], 2.5);
        // its fixed price is by the figure without the base too (the height less the base), while a figure of the figure page keeps its longest side
        $this->assertEqualsWithDelta((float) $next->bbox['z'] - (float) $next->tool_params['pedestal_h_mm'], (float) app(StatuePrice::class)->trophyFigure($next), 0.01);
        $req->forceFill(['description' => array_diff_key((array) $req->description, ['trophy' => 1])])->save();
        $this->assertNull(app(StatuePrice::class)->trophyFigure($next));
        $this->assertTrue(app(MeshRepair::class)->check($next->absoluteStlPath())->watertight);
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

    /**
     * The owner, 3 Dec 2026, a table tennis player on the default base: "vidím zabořené boty do podstavce a podstavec je na trofej velký".
     * The figure stands on its soles (nothing of it is cut away or sunk), the plinth follows the stance: wide as the feet, no deeper
     * than the feet and the weight need. And the price is there at once, while the coloured twin is still in the queue.
     */
    public function test_a_player_stands_on_the_plinth_and_the_plinth_follows_the_feet(): void
    {
        $this->python();
        // measured on the faceted figure (the default until 6 Dec 2026)
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'table_tennis', 'style' => 'lowpoly', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);
        $p = (array) $file->tool_params;
        $this->assertSame('square', $p['pedestal']);
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h_mm'], 1.5);
        // 120 mm of figure on 30 mm of base: the soles are not below the top of the base by more than a millimetre
        $this->assertEqualsWithDelta(150.0, (float) $file->bbox['z'], 1.5);
        // the stance is 88 mm wide and 40 mm deep at this size (89 mm before the cut bottom was given back, docs/AX.md §26: the
        // figure with its soles is 1.7 % smaller at the same height): the plinth was 113 x 113 mm
        [$w, $d] = array_map('floatval', $p['plinth_mm']);
        $this->assertGreaterThan(87.5, $w);
        $this->assertLessThan(100.0, $w);
        $this->assertLessThan(66.0, $d, 'no deeper than the feet and the weight need');
        $this->assertGreaterThanOrEqual(0.25 * 120.0, $d, 'and still a base that holds the figure: a quarter of its height at least');

        // the price while the coloured twin is not ready yet
        $twin = ModelPainter::twinOf($file);
        $this->assertNotNull($twin);
        $twin->forceFill(['status' => ModelFile::STATUS_PROCESSING])->save();
        $quote = $this->act()->getJson('/api/trophy/'.$file->uuid.'/quote?copies=1')->assertOk()->json('quote');
        $this->assertNotNull($quote, 'the price does not wait for the colours');
        $this->assertEqualsWithDelta($this->tier(120.0), (float) $quote['total'], 0.01);
    }

    // ── lettering on the other sides of the base (docs/AX.md §16) ───────────────────────────────────

    /** @return array{0: float, 1: float} how wide (x) and how deep (y) the model is between two heights: the waist of a plinth with what stands out of it */
    private function waist(string $stl, float $z0, float $z1): array
    {
        $data = (string) file_get_contents($stl);
        $n = unpack('V', substr($data, 80, 4))[1];
        $lo = [INF, INF];
        $hi = [-INF, -INF];
        for ($i = 0; $i < $n; $i++) {
            $t = array_values(unpack('g9', substr($data, 84 + $i * 50 + 12, 36)));
            // every edge cut to the band: a wall has its corners only at its top and bottom, the band is between them
            foreach ([[0, 3], [3, 6], [6, 0]] as [$a, $b]) {
                $za = $t[$a + 2];
                $zb = $t[$b + 2];
                if (max($za, $zb) < $z0 || min($za, $zb) > $z1) {
                    continue;
                }
                foreach ([$z0, $z1, $za, $zb] as $z) {
                    if ($z < $z0 || $z > $z1 || $z < min($za, $zb) || $z > max($za, $zb)) {
                        continue;
                    }
                    $k = abs($zb - $za) < 1e-9 ? 0.0 : ($z - $za) / ($zb - $za);
                    $x = $t[$a] + $k * ($t[$b] - $t[$a]);
                    $y = $t[$a + 1] + $k * ($t[$b + 1] - $t[$a + 1]);
                    $lo = [min($lo[0], $x), min($lo[1], $y)];
                    $hi = [max($hi[0], $x), max($hi[1], $y)];
                }
            }
        }

        return [$hi[0] - $lo[0], $hi[1] - $lo[1]];
    }

    private function made(array $body): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/make', $body);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /** The owner's example (5 Dec 2026): the place on the front, the club on the back; the left and the right face of the square plinth take lines too. */
    public function test_a_square_base_carries_lines_on_its_back_left_and_right_and_all_lettering_is_one_colour(): void
    {
        $this->python();
        $front = ['figure' => 'chess_3', 'name' => '1. místo', 'dedication' => 'Turnaj mladších žáků 2026', 'style' => 'smooth', 'target_mm' => 120];
        $plain = $this->made($front);
        $this->assertArrayNotHasKey('text_sides', (array) $plain->tool_params);
        $onlyBack = $this->made($front + ['sides' => ['back' => ['FC Vejprnice']]]);
        $all = $this->made($front + ['sides' => ['back' => ['FC Vejprnice', ''], 'left' => ['1.'], 'right' => ['Žáci', 'U13']]]);

        $p = (array) $all->tool_params;
        $this->assertSame(['back' => ['FC Vejprnice', ''], 'left' => ['1.', ''], 'right' => ['Žáci', 'U13']], $p['trophy']['sides']);
        $this->assertSame(['back', 'left', 'right'], array_keys($p['text_sides']));
        $this->assertCount(1, $p['text_sides']['back']['cap_mm']);
        $this->assertCount(2, $p['text_sides']['right']['cap_mm']);
        $this->assertGreaterThan($p['text_sides']['right']['cap_mm'][1], $p['text_sides']['right']['cap_mm'][0], 'the first line is the big one');
        $this->assertGreaterThanOrEqual(10.0, $p['text_sides']['left']['cap_mm'][0], 'a short text alone on a side is set large');
        foreach ($p['text_sides'] as $side => $about) {
            $this->assertGreaterThanOrEqual(3.0, min($about['cap_mm']), $side);
            $this->assertLessThanOrEqual(0.86 * $about['face_mm'] + 0.2, max($about['width_mm']), $side.': inside its face');
        }
        // the face of the back is the plinth's width, of the left and the right its depth
        $this->assertEqualsWithDelta((float) $p['plinth_mm'][0], (float) $p['text_sides']['back']['face_mm'], 0.2);
        $this->assertEqualsWithDelta((float) $p['plinth_mm'][1], (float) $p['text_sides']['left']['face_mm'], 0.2);
        // the front is what it was without the other sides
        $this->assertSame($plain->tool_params['text_cap_mm'], $p['text_cap_mm']);
        $this->assertSame($plain->tool_params['plinth_mm'], $p['plinth_mm']);

        // in the file: the letters stand half a millimetre out of the back, the left and the right face (half of the 1 mm sunk since 6 Dec 2026,
        // docs/AX.md §20); a side with no line stays plain
        [$w0, $d0] = $this->waist($plain->absoluteStlPath(), 9.0, 21.0);
        [$w1, $d1] = $this->waist($onlyBack->absoluteStlPath(), 9.0, 21.0);
        [$w2, $d2] = $this->waist($all->absoluteStlPath(), 9.0, 21.0);
        $this->assertEqualsWithDelta(0.5, $d1 - $d0, 0.1, 'the back lettering stands 0.5 mm out (1 mm, half sunk)');
        $this->assertEqualsWithDelta(0.0, $w1 - $w0, 0.05, 'the left and the right face stay plain');
        $this->assertEqualsWithDelta(0.5, $d2 - $d0, 0.1);
        $this->assertEqualsWithDelta(1.0, $w2 - $w0, 0.2, 'the left and the right lettering stand 0.5 mm out each');
        // nothing is added in height and the model stays one closed body
        $this->assertEqualsWithDelta((float) $plain->bbox['z'], (float) $all->bbox['z'], 0.01);
        $report = app(MeshRepair::class)->check($all->absoluteStlPath());
        $this->assertTrue($report->watertight);
        $this->assertSame(1, $report->shells);

        // still three colours: the figure, the base, and the lettering of all the sides as one part (the order's row "Nápis")
        $twin = ModelPainter::twinOf($all);
        $this->assertNotNull($twin);
        $this->assertTrue($twin->refresh()->isReady(), $twin->status.' '.$twin->error);
        $this->assertCount(3, $twin->tool_params['paint']['palette']);
        $plainTwin = ModelPainter::twinOf($plain);
        $this->assertTrue($plainTwin->refresh()->isReady());
        $this->assertSame($plainTwin->tool_params['paint']['palette'], $twin->tool_params['paint']['palette']);

        // another height keeps the sides; an empty list takes them away, an empty name takes the name away
        $r = $this->act()->postJson('/api/trophy/'.$all->uuid.'/base', ['pedestal_h' => 34])->assertCreated();
        $taller = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame($p['trophy']['sides'], $taller->tool_params['trophy']['sides']);
        $this->assertSame(['back', 'left', 'right'], array_keys($taller->tool_params['text_sides']));
        $r = $this->act()->postJson('/api/trophy/'.$all->uuid.'/base', ['sides' => [], 'name' => '', 'dedication' => 'Turnaj'])->assertCreated();
        $bare = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertArrayNotHasKey('sides', $bare->tool_params['trophy']);
        $this->assertArrayNotHasKey('text_sides', (array) $bare->tool_params);
        $this->assertSame('', $bare->tool_params['name']);
        $this->assertCount(1, $bare->tool_params['text_cap_mm']);
    }

    /** A round base has a front and a back: the lines of the back are wrapped round the back of the wall; a left or a right side is not there to letter. */
    public function test_a_round_base_and_the_others_carry_lines_round_the_back_only(): void
    {
        $this->python();
        $this->assertSame(['back', 'left', 'right'], TrophyMaker::SIDES['square']);
        foreach (['round', 'round_plate', 'hexagon', 'column'] as $type) {
            $this->assertSame(['back'], TrophyMaker::SIDES[$type], $type);
        }
        $this->assertArrayNotHasKey('none', TrophyMaker::SIDES);
        $this->assertArrayNotHasKey('sides', TrophyMaker::clean(['pedestal' => 'none', 'sides' => ['back' => ['FC Vejprnice']]]));
        $front = ['figure' => 'chess_3', 'pedestal' => 'round', 'name' => '1. místo', 'dedication' => 'Turnaj mladších žáků 2026', 'style' => 'smooth', 'target_mm' => 120];
        $plain = $this->made($front);
        $file = $this->made($front + ['sides' => ['back' => ['FC Vejprnice'], 'left' => ['2026']]]);
        $p = (array) $file->tool_params;
        $this->assertSame(['back' => ['FC Vejprnice', '']], $p['trophy']['sides'], 'a round base has no left side: the line is dropped');
        $this->assertSame(['back'], array_keys($p['text_sides']));
        $this->assertTrue($p['text_sides']['back']['wrapped']);
        $this->assertGreaterThanOrEqual(3.0, min($p['text_sides']['back']['cap_mm']));
        $this->assertSame($plain->tool_params['text_cap_mm'], $p['text_cap_mm']);
        [$w0, $d0] = $this->waist($plain->absoluteStlPath(), 9.0, 21.0);
        [$w1, $d1] = $this->waist($file->absoluteStlPath(), 9.0, 21.0);
        $this->assertEqualsWithDelta(0.6, $d1 - $d0, 0.15, 'the lines stand out of the back of the wall, half of their 1.2 mm (6 Dec 2026)');
        $report = app(MeshRepair::class)->check($file->absoluteStlPath());
        $this->assertTrue($report->watertight);
        $this->assertSame(1, $report->shells);
        $twin = ModelPainter::twinOf($file);
        $this->assertTrue($twin->refresh()->isReady(), $twin->status.' '.$twin->error);
        $this->assertCount(3, $twin->tool_params['paint']['palette']);

        // the hexagon letters its back face, the column the back of its shaft
        foreach (['hexagon' => false, 'column' => true] as $type => $wrapped) {
            $f = $this->made(['pedestal' => $type, 'sides' => ['back' => ['FC Vejprnice', 'oddíl kopané']]] + $front);
            $about = $f->tool_params['text_sides']['back'];
            $this->assertSame($wrapped, $about['wrapped'], $type);
            $this->assertCount(2, $about['cap_mm'], $type);
            $this->assertGreaterThanOrEqual(3.0, min($about['cap_mm']), $type);
            $this->assertTrue(app(MeshRepair::class)->check($f->absoluteStlPath())->watertight, $type);
        }
    }

    /** A trophy without the other sides is made of the params it always had; one stored before they existed is made again as it was. */
    public function test_a_trophy_without_other_sides_keeps_its_params_and_an_old_one_is_made_again(): void
    {
        $this->python();
        $clean = TrophyMaker::clean(['pedestal' => 'square', 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny', 'target_mm' => 120]);
        $this->assertSame(['pedestal', 'target_mm', 'pedestal_h', 'name', 'dedication', 'plaque_w', 'style', 'faces'], array_keys($clean));
        $this->assertSame([], TrophyMaker::cleanSides(null, 'square'));
        $this->assertSame([], TrophyMaker::cleanSides(['back' => ['', '  ']], 'square'));
        $this->assertSame(['back' => [str_repeat('a', 24), str_repeat('b', 40)]], TrophyMaker::cleanSides(['back' => [str_repeat('a', 30), str_repeat('b', 50), 'third'], 'top' => ['x']], 'square'));

        $file = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny', 'style' => 'smooth', 'target_mm' => 120]);
        $this->assertSame(['pedestal', 'target_mm', 'pedestal_h', 'name', 'dedication', 'plaque_w', 'style', 'faces', 'figure', 'pits_checked'], array_keys($file->tool_params['trophy']));
        $this->assertArrayNotHasKey('text_sides', (array) $file->tool_params);
        // the request of the page before the sides (no word about them) makes the same trophy again
        $r = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'square', 'pedestal_h' => 30, 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny'])->assertCreated();
        $again = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame($file->tool_params['trophy'], $again->tool_params['trophy']);
        $this->assertSame($file->tool_params['text_cap_mm'], $again->tool_params['text_cap_mm']);
        $this->assertSame($file->tool_params['plinth_mm'], $again->tool_params['plinth_mm']);
        foreach (['x', 'y', 'z'] as $axis) {
            $this->assertEqualsWithDelta((float) $file->bbox[$axis], (float) $again->refresh()->bbox[$axis], 0.05, $axis);
        }
    }

    /** A line too long for the real width of its side is refused by the name of the side; nothing is made. The back grows the base like the front. */
    public function test_a_line_too_long_for_its_side_is_refused_by_name_and_the_back_grows_the_base(): void
    {
        $this->python();
        $front = ['figure' => 'chess_3', 'name' => '1. místo', 'style' => 'smooth', 'target_mm' => 80];
        $long = 'MISTROVSTVÍ REPUBLIKY 26';
        $before = ModelFile::count();
        $r = $this->act()->postJson('/api/trophy/make', $front + ['sides' => ['left' => [$long]]]);
        $r->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'left');
        $this->assertStringContainsString('levé straně', (string) $r->json('message'));
        $this->assertStringContainsString((string) (int) round((float) $r->json('face_mm')).' mm', (string) $r->json('message'));
        $this->assertSame($before, ModelFile::count(), 'nothing is made');
        // the same words on the back without a wider base: refused too, as the back
        $this->act()->postJson('/api/trophy/make', $front + ['sides' => ['back' => [$long]]])->assertStatus(422)->assertJsonPath('side', 'back');
        // the fit check plans the back like a line of the front: the base grows for it, and then it is made
        $q = http_build_query(['target_mm' => 80, 'pedestal' => 'square', 'name' => '1. místo', 'sides' => ['back' => [$long, '']]]);
        $plan = $this->act()->getJson('/api/trophy/fit?'.$q)->assertOk()->assertJsonPath('fits', true)->assertJsonPath('sides.back.fits', true);
        $this->assertCount(1, $plan->json('lines'), 'the back is not a piece');
        $this->assertGreaterThan((float) $plan->json('face_mm'), (float) $plan->json('plaque_w'));
        $file = $this->made($front + ['plaque_w' => $plan->json('plaque_w'), 'sides' => ['back' => [$long]]]);
        $this->assertGreaterThanOrEqual(3.0, min($file->tool_params['text_sides']['back']['cap_mm']));
        // an existing trophy: the refused side leaves it as it was (no new file), the message names the side
        $count = ModelFile::count();
        $r = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['sides' => ['back' => [$long], 'right' => [$long, 'a ještě druhý řádek k tomu navíc']]]);
        $r->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'right');
        $this->assertStringContainsString('pravé straně', (string) $r->json('message'));
        $this->assertSame($count, ModelFile::count());
        // a line no face could hold is said by the fit check at once; over the limit of characters the request itself is refused
        $q = http_build_query(['target_mm' => 80, 'pedestal' => 'square', 'sides' => ['left' => [str_repeat('W', 30), '']]]);
        $this->act()->getJson('/api/trophy/fit?'.$q)->assertOk()->assertJsonPath('fits', false)->assertJsonPath('sides.left.fits', false);
        $this->act()->postJson('/api/trophy/make', $front + ['sides' => ['left' => [str_repeat('W', 30)]]])->assertStatus(422)->assertJsonValidationErrors('sides.left.0');
    }

    /** In a series the name of each piece is its front; the other sides are the series' own, the same on every piece (from a ready-made figure and from a photo). */
    public function test_the_pieces_of_a_series_share_the_other_sides(): void
    {
        $this->python();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120, 'sides' => ['back' => ['1.', 'místo']]]);
        $token = 'series-token-'.uniqid();
        $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'name' => 'Petr Svoboda', 'dedication' => 'Nejlepší střelec'])->assertCreated();
        $piece = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame('Petr Svoboda', $piece->tool_params['name']);
        $this->assertSame(['back' => ['1.', 'místo']], $piece->tool_params['trophy']['sides']);
        $this->assertCount(2, $piece->tool_params['text_sides']['back']['cap_mm']);
        $this->assertSame($token, $piece->tool_params['trophy_series']);

        // a figure from a photo made for a trophy: the other sides come with a new base and stay on the pieces
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'person', 'reason' => ''])]]])]);
        $gen = $this->act()->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'tool' => 'trophy', 'consent' => 1, 'pedestal' => 'square', 'pedestal_h' => 30,
            'pedestal_name' => 'Jan Novák', 'style' => 'lowpoly', 'target_mm' => 120], ['Accept' => 'application/json']);
        $gen->assertCreated()->assertJsonPath('generation.status', 'done');
        $photo = ModelFile::where('uuid', $gen->json('generation.file.uuid'))->firstOrFail();
        $this->assertTrue($photo->refresh()->isReady());
        $r = $this->act()->postJson('/api/trophy/'.$photo->uuid.'/base', ['pedestal' => 'square', 'pedestal_h' => 30, 'name' => 'Jan Novák', 'sides' => ['back' => ['1.', 'místo'], 'left' => ['2026']]])->assertCreated();
        $lettered = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame(['back' => ['1.', 'místo'], 'left' => ['2026', '']], $lettered->tool_params['sides']);
        $this->assertSame(['back', 'left'], array_keys($lettered->tool_params['text_sides']));
        $this->assertTrue($lettered->refresh()->isReady());
        $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $lettered->uuid, 'token' => $token, 'name' => 'Karel Dvořák'])->assertCreated();
        $piece = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame('Karel Dvořák', $piece->tool_params['name']);
        $this->assertSame($lettered->tool_params['sides'], $piece->tool_params['sides']);
        $this->assertSame(['back', 'left'], array_keys($piece->tool_params['text_sides']));
        // a base made again without a word about the sides keeps them
        $r = $this->act()->postJson('/api/trophy/'.$lettered->uuid.'/base', ['pedestal' => 'square', 'pedestal_h' => 30, 'name' => 'Jiný'])->assertCreated();
        $this->assertSame($lettered->tool_params['sides'], ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail()->tool_params['sides']);
    }

    public function test_the_page_offers_lettering_on_another_side(): void
    {
        app()->setLocale('cs');
        $html = $this->get('/tools/trophy')->assertOk()->getContent();
        $this->assertStringContainsString('Přidat nápis na další stranu', $html);
        foreach (['trophy-side-add', 'trophy-side-1', 'trophy-side-2', 'trophy-side-hint', 'name="trophy_side" value="back"', 'name="trophy_side" value="left"', 'name="trophy_side" value="right"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        // the owner's example in the placeholders: the place on the front, the club on another side
        $this->assertStringContainsString('placeholder="1. místo"', $html);
        $this->assertStringContainsString('placeholder="Turnaj mladších žáků 2026"', $html);
        $this->assertStringContainsString('placeholder="FC Vejprnice"', $html);
        $this->get('/en/tools/trophy')->assertOk()->assertSee('Add an inscription on another side');
        $this->get('/es/tools/trophy')->assertOk()->assertSee('Añadir una inscripción en otro lado');
    }
}
