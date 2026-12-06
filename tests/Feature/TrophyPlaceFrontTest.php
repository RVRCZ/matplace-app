<?php

namespace Tests\Feature;

use App\Domain\Files\PaintedColors;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophyMaker;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Repair\PythonTool;
use App\Models\CreditTransaction;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The placing of a series piece in front (docs/AX.md §18.2; the owner, 6 Dec 2026: "umístění by mělo být vpředu"): the big first line
 * of the plaque, the row's name and second line under it; the plaque grows for the line and the base for the third line. A row without
 * a placing keeps its front; the back, the left and the right stay choices that work as before. Real Python on ready-made figures.
 */
final class TrophyPlaceFrontTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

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

    private function made(array $body): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/make', $body);
        $this->assertSame(201, $r->status(), $r->getContent());

        return $this->ready($r->json('file.uuid'));
    }

    private function ready(string $uuid): ModelFile
    {
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    private function piece(ModelFile $base, string $token, array $body): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token] + $body);
        $this->assertSame(201, $r->status(), $r->getContent());

        return $this->ready($r->json('file.uuid'));
    }

    /** The heights of the lettering's lines on the front as the engine set them, top to bottom. */
    private function caps(ModelFile $f): array
    {
        return array_map('floatval', (array) ($f->tool_params['text_cap_mm'] ?? []));
    }

    /** How many triangles of the lettering lie in the front quarter of the base's depth (the front looks to -Y). */
    private function frontLettering(ModelFile $f): int
    {
        $twin = ModelPainter::twinOf($f);
        $states = (string) Storage::disk('models')->get('files/'.$twin->uuid.'/paint/states.bin');
        $stl = (string) file_get_contents($f->absoluteStlPath());
        $n = unpack('V', substr($stl, 80, 4))[1];
        $letters = [];
        [$lo, $hi] = [INF, -INF];
        for ($i = 0; $i < $n; $i++) {
            $part = ord($states[$i] ?? chr(0));
            if ($part === 0) {
                continue;
            }
            $v = unpack('g12', substr($stl, 84 + 50 * $i, 48));
            $y = ($v[5] + $v[8] + $v[11]) / 3;
            if ($part === 2) {
                $letters[] = $y;
            }
            [$lo, $hi] = [min($lo, $y), max($hi, $y)];
        }

        return count(array_filter($letters, fn (float $y) => $y < $lo + 0.25 * ($hi - $lo)));
    }

    // ── the default side and the lines of the front ─────────────────────────────────────────────────────

    public function test_the_placing_goes_in_front_by_default_over_the_name_and_the_second_line(): void
    {
        $this->python();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'style' => 'smooth', 'target_mm' => 120, 'sides' => ['back' => ['FC Vejprnice', '']]]);
        $token = 'series-token-'.uniqid();

        $piece = $this->piece($base, $token, ['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo']);
        $p = $piece->tool_params;
        $this->assertSame('1. místo', $p['trophy']['place']);
        $this->assertSame(['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo', 'place_side' => 'front'], $p['trophy_piece']);
        // the back stays the series' own: the placing took nothing of it
        $this->assertSame(['back' => ['FC Vejprnice', '']], $p['trophy']['sides']);
        // three lines in front: the placing the biggest, the name and the second line under it; capitals of at least 3 mm
        $caps = $this->caps($piece);
        $this->assertCount(3, $caps);
        $this->assertGreaterThan($caps[1], $caps[0]);
        $this->assertGreaterThanOrEqual(3.0, min($caps));
        $this->assertCount(2, $this->caps($base), 'the trophy on the page keeps its two lines');
        // three lines need the taller base (the owner, 6 Dec 2026: the name stays big): the 30 mm base grows to it, the figure keeps its size
        $this->assertEqualsWithDelta(TrophyMaker::MIN_HEIGHT_PLACED['square'], (float) $p['pedestal_h_mm'], 0.3);
        $this->assertEqualsWithDelta((float) $base->bbox['z'] + TrophyMaker::MIN_HEIGHT_PLACED['square'] - 30.0, (float) $piece->bbox['z'], 0.5);
        // the name is as big as on the front of two lines, the second line at least 5 mm (outlines: accents and tails count)
        $this->assertGreaterThanOrEqual(0.95 * $this->caps($base)[0], $caps[1]);
        $this->assertGreaterThanOrEqual(5.0, $caps[2]);
        // more lettering in front than on the trophy with two lines there
        $this->assertGreaterThan($this->frontLettering($base), $this->frontLettering($piece));
        $mesh = app(MeshRepair::class)->check($piece->absoluteStlPath());
        $this->assertTrue($mesh->watertight);
        $this->assertSame(1, $mesh->shells);

        // a row without a placing keeps the front it always had: two lines, no key
        $plain = $this->piece($base, $token, ['name' => 'Karel Dvořák', 'dedication' => 'brankář']);
        $this->assertArrayNotHasKey('place', $plain->tool_params['trophy']);
        $this->assertCount(2, $this->caps($plain));
        $this->assertSame(['name' => 'Karel Dvořák', 'dedication' => 'brankář'], $plain->tool_params['trophy_piece']);
        $this->assertSame(0, GenerationRequest::count(), 'nothing is generated again');
    }

    public function test_a_placing_with_a_name_and_no_second_line_is_a_front_of_two_lines(): void
    {
        $this->python();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $piece = $this->piece($base, 'series-token-'.uniqid(), ['name' => 'Petr Svoboda', 'place' => '2. místo']);
        $caps = $this->caps($piece);
        // the placing takes the big line, the name the small one: the front of two lines as it always was
        $this->assertCount(2, $caps);
        $this->assertGreaterThan($caps[1], $caps[0]);
        $this->assertSame('2. místo', $piece->tool_params['trophy']['place']);
        $this->assertEqualsWithDelta(30.0, (float) $piece->tool_params['pedestal_h_mm'], 0.2);
        $this->assertGreaterThan($this->frontLettering($base), $this->frontLettering($piece));
    }

    public function test_a_low_base_grows_for_the_third_line_and_a_row_without_a_placing_keeps_it(): void
    {
        $this->python();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'style' => 'smooth', 'target_mm' => 120, 'pedestal_h' => 12]);
        $this->assertEqualsWithDelta(12.0, (float) $base->tool_params['pedestal_h_mm'], 0.2);
        $token = 'series-token-'.uniqid();
        $three = $this->piece($base, $token, ['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo']);
        // three lines need 44 mm on a square plinth (TrophyMaker::MIN_HEIGHT_PLACED): the base grows to it
        $this->assertEqualsWithDelta(TrophyMaker::MIN_HEIGHT_PLACED['square'], (float) $three->tool_params['pedestal_h'], 0.01);
        $this->assertEqualsWithDelta(TrophyMaker::MIN_HEIGHT_PLACED['square'], (float) $three->tool_params['pedestal_h_mm'], 0.3);
        $this->assertCount(3, $this->caps($three));
        // asked without a word of the series (series_placed: the page always says it) a piece is as the trophy on the page was made:
        // two lines (no second line) fit the low base as they always did; a row without a placing keeps it too
        $two = $this->piece($base, $token, ['name' => 'Petr Svoboda', 'dedication' => '', 'place' => '2. místo']);
        $this->assertEqualsWithDelta(12.0, (float) $two->tool_params['pedestal_h_mm'], 0.2);
        $plain = $this->piece($base, $token, ['name' => 'Karel Dvořák', 'dedication' => 'brankář']);
        $this->assertEqualsWithDelta(12.0, (float) $plain->tool_params['pedestal_h_mm'], 0.2);
    }

    // ── one base height for the whole series (the owner, 6 Dec 2026) ──────────────────────────────────────

    public function test_every_piece_of_a_series_with_three_lines_in_front_shares_the_taller_base_and_the_price_follows(): void
    {
        $this->python();
        $body = ['figure' => 'chess_3', 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'style' => 'smooth', 'target_mm' => 120];
        // the trophy as it stands before a line with a placing is typed: 30 mm, no new key
        $plain = $this->made($body);
        $this->assertEqualsWithDelta(30.0, (float) $plain->tool_params['pedestal_h_mm'], 0.2);
        $this->assertArrayNotHasKey('series_placed', $plain->tool_params);
        $this->assertArrayNotHasKey('series_placed', $plain->tool_params['trophy']);
        // the page makes the trophy again on the series' base once a line carries a placing over its name and second line
        $r = $this->act()->postJson('/api/trophy/'.$plain->uuid.'/base', $body + ['series_placed' => true, 'pedestal_h' => 30])->assertCreated();
        $base = $this->ready($r->json('file.uuid'));
        $tall = TrophyMaker::MIN_HEIGHT_PLACED['square'];
        $this->assertTrue($base->tool_params['series_placed']);
        $this->assertEqualsWithDelta($tall, (float) $base->tool_params['pedestal_h'], 0.01);
        $this->assertEqualsWithDelta($tall, (float) $base->tool_params['pedestal_h_mm'], 0.3);
        $this->assertCount(2, $this->caps($base), 'the trophy on the page keeps its own two lines on the taller base');

        $token = 'series-token-'.uniqid();
        $pieces = [
            'three' => $this->piece($base, $token, ['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo', 'series_placed' => true]),
            'two' => $this->piece($base, $token, ['name' => 'Karel Dvořák', 'dedication' => '', 'place' => '2. místo', 'series_placed' => true]),
            'plain' => $this->piece($base, $token, ['name' => 'Eva Malá', 'dedication' => 'brankářka', 'series_placed' => true]),
            // nothing said: as the trophy on the page was made
            'inherit' => $this->piece($base, $token, ['name' => 'Ivo Tichý', 'dedication' => 'obránce']),
        ];
        foreach ($pieces as $k => $f) {
            $this->assertEqualsWithDelta($tall, (float) $f->tool_params['pedestal_h_mm'], 0.3, $k);
            $this->assertEqualsWithDelta((float) $base->bbox['z'], (float) $f->bbox['z'], 0.5, $k.': every piece as tall as the others');
        }
        $this->assertCount(3, $this->caps($pieces['three']));
        $this->assertCount(2, $this->caps($pieces['two']));
        $this->assertCount(2, $this->caps($pieces['plain']));
        $this->assertArrayNotHasKey('place', $pieces['plain']->tool_params['trophy']);
        // the three lines: the placing over the name, the name as big as on the trophy of two lines at 30 mm, the second line at least 5 mm
        $caps = $this->caps($pieces['three']);
        $this->assertGreaterThan($caps[1], $caps[0]);
        $this->assertGreaterThanOrEqual(0.95 * $this->caps($plain)[0], $caps[1]);
        $this->assertGreaterThanOrEqual(5.0, $caps[2]);

        // the taller base has more material, but a series costs pieces × the band of its figure's height (docs/AX.md §19; the owner,
        // 6 Dec 2026): the taller base of a placing in front does not move it
        $this->assertGreaterThan((float) $plain->volume_mm3, (float) $base->volume_mm3);
        $low = $this->act()->getJson('/api/trophy/'.$plain->uuid.'/quote?copies=1,1,1,1')->assertOk()->json('quote');
        $high = $this->act()->getJson('/api/trophy/'.$base->uuid.'/quote?copies=1,1,1,1')->assertOk()->json('quote');
        $this->assertEquals($low['total'], $high['total']);
        $this->assertEquals(4 * $high['unit'], $high['total']);
        // … and the one order of the pieces asks the same price as the page showed
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => array_map(fn (ModelFile $f) => ['file' => $f->uuid, 'copies' => 1], array_values($pieces))])->assertCreated();
        $this->assertEquals($high['total'], (float) $r->json('quote.total'));
        $this->assertEquals($high['total'], (float) FarmOrder::where('token', basename($r->json('order.url')))->value('price_total'));

        // the placings gone (the page says false): the trophy is back on the slider's base
        $r = $this->act()->postJson('/api/trophy/'.$base->uuid.'/base', $body + ['series_placed' => false, 'pedestal_h' => 30])->assertCreated();
        $back = $this->ready($r->json('file.uuid'));
        $this->assertEqualsWithDelta(30.0, (float) $back->tool_params['pedestal_h_mm'], 0.2);
        $this->assertArrayNotHasKey('series_placed', $back->tool_params);
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'series_placed' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors('series_placed');
    }

    public function test_a_column_series_is_uniform_and_the_other_sides_still_fit_the_taller_base(): void
    {
        $this->python();
        $sides = ['back' => ['Turnaj 2026', 'FC Štěnovice']];
        $low = $this->made(['figure' => 'chess_3', 'pedestal' => 'column', 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'style' => 'smooth', 'target_mm' => 120, 'sides' => $sides]);
        $base = $this->made(['figure' => 'chess_3', 'pedestal' => 'column', 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'style' => 'smooth', 'target_mm' => 120, 'sides' => $sides, 'series_placed' => true]);
        $tall = TrophyMaker::MIN_HEIGHT_PLACED['column'];
        $this->assertEqualsWithDelta($tall, (float) $base->tool_params['pedestal_h_mm'], 0.3);
        $token = 'series-token-'.uniqid();
        $three = $this->piece($base, $token, ['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo', 'series_placed' => true]);
        $plain = $this->piece($base, $token, ['name' => 'Eva Malá', 'dedication' => 'brankářka', 'series_placed' => true]);
        foreach ([$three, $plain] as $f) {
            $this->assertEqualsWithDelta($tall, (float) $f->tool_params['pedestal_h_mm'], 0.3);
            $this->assertEqualsWithDelta((float) $base->bbox['z'], (float) $f->bbox['z'], 0.5);
            $this->assertSame(['back' => ['Turnaj 2026', 'FC Štěnovice']], $f->tool_params['trophy']['sides']);
        }
        $caps = $this->caps($three);
        $this->assertCount(3, $caps);
        $this->assertGreaterThan($caps[1], $caps[0]);
        // the back's lines on the taller shaft: set, not refused, none smaller than on the 30 mm column
        $was = $low->tool_params['text_sides']['back']['cap_mm'];
        $now = $three->tool_params['text_sides']['back']['cap_mm'];
        $this->assertCount(2, $now);
        foreach ($now as $i => $cap) {
            $this->assertGreaterThanOrEqual((float) $was[$i] - 0.05, (float) $cap);
        }
    }

    public function test_a_long_line_on_a_narrow_side_keeps_the_size_its_width_allows_on_the_taller_base(): void
    {
        $this->python();
        $sides = ['back' => ['Turnaj 2026', 'FC Štěnovice'], 'left' => ['Okresní přebor mládeže', 'Plzeň-jih 2026'], 'right' => ['Sezóna 2026', 'TJ Sokol']];
        $low = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'style' => 'smooth', 'target_mm' => 120, 'sides' => $sides]);
        $piece = $this->piece($low, 'series-token-'.uniqid(), ['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo', 'series_placed' => true]);
        $this->assertEqualsWithDelta(TrophyMaker::MIN_HEIGHT_PLACED['square'], (float) $piece->tool_params['pedestal_h_mm'], 0.3);
        foreach (['back', 'left', 'right'] as $side) {
            $was = $low->tool_params['text_sides'][$side]['cap_mm'];
            $now = $piece->tool_params['text_sides'][$side]['cap_mm'];
            foreach ($now as $i => $cap) {
                // a line its face narrows stays at the size the width allows (not refused), the others grow with the base
                $this->assertGreaterThanOrEqual((float) $was[$i] - 0.05, (float) $cap, $side.' '.$i);
                $this->assertGreaterThanOrEqual(3.0, (float) $cap);
            }
        }
        // the long left line is held by the width: the same size as on the 30 mm base
        $this->assertEqualsWithDelta((float) $low->tool_params['text_sides']['left']['cap_mm'][0], (float) $piece->tool_params['text_sides']['left']['cap_mm'][0], 0.1);
    }

    public function test_the_least_heights_say_the_same_in_the_app_and_in_the_engine(): void
    {
        $py = (string) file_get_contents(base_path('engines/python/mesh_tool.py'));
        $this->assertSame(1, preg_match('/^FRONT3_MIN_H = \{(.*)\}$/m', $py, $m));
        preg_match_all('/"(\w+)": ([0-9.]+)/', $m[1], $pairs, PREG_SET_ORDER);
        $engine = [];
        foreach ($pairs as [, $k, $v]) {
            $engine[$k] = (float) $v;
        }
        $this->assertSame(TrophyMaker::MIN_HEIGHT_PLACED, $engine);
        foreach (TrophyMaker::MIN_HEIGHT_PLACED as $h) {
            $this->assertLessThanOrEqual(PedestalChanger::HEIGHT_MAX, $h);
        }
        // the automatic height with the series' word, the customer's taller one kept, no key without it
        $this->assertSame(44.0, TrophyMaker::clean(['pedestal' => 'square', 'pedestal_h' => 0, 'series_placed' => true])['pedestal_h']);
        $this->assertSame(50.0, TrophyMaker::clean(['pedestal' => 'square', 'pedestal_h' => 50, 'series_placed' => true])['pedestal_h']);
        $this->assertSame(54.0, TrophyMaker::clean(['pedestal' => 'column', 'pedestal_h' => 30, 'series_placed' => true])['pedestal_h']);
        $this->assertArrayNotHasKey('series_placed', TrophyMaker::clean(['pedestal' => 'square', 'series_placed' => false]));
        $this->assertSame(30.0, TrophyMaker::clean(['pedestal' => 'square'])['pedestal_h']);
        $this->assertArrayNotHasKey('series_placed', TrophyMaker::clean(['pedestal' => 'none', 'series_placed' => true]));
    }

    // ── what does not fit ─────────────────────────────────────────────────────────────────────────────

    public function test_a_front_that_cannot_hold_its_lines_is_refused_by_the_name_of_the_front(): void
    {
        $this->python();
        // the fit check: the front is the default side, a placing no plaque could hold is told
        $plan = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=square&names='.rawurlencode("Jan; kapitán; 1. místo\nPetr; ; ".str_repeat('W', 24)))->assertOk()->json();
        $this->assertTrue($plan['lines'][0]['place']['fits']);
        $this->assertFalse($plan['lines'][1]['place']['fits']);
        $this->assertFalse($plan['fits']);
        // in front the placing is a line of the plaque: a long one grows it like a long name, on the left it does not
        $long = rawurlencode('Jan; ; Mistr okresu 2026 dorost');
        $front = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=square&names='.$long)->assertOk()->json();
        $left = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=square&place_side=left&names='.$long)->assertOk()->json();
        $this->assertGreaterThan($left['plaque_w'], $front['plaque_w']);
        // a base with no lettering (none) letters no placing anywhere
        $none = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=none&names='.rawurlencode('Jan; ; '.str_repeat('W', 24)))->assertOk()->json();
        $this->assertArrayNotHasKey('place', $none['lines'][0]);

        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $before = ModelFile::count();
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => 'series-token-'.uniqid(), 'name' => 'Ivo Tichý', 'place' => str_repeat('W', 24)])
            ->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'front')->assertJsonFragment(['message' => __('trophy.error.side_long', ['side' => __('trophy.side.front.on'), 'mm' => 130])]);
        $this->assertSame($before, ModelFile::count(), 'nothing is made');

        // the engine refuses what its real front cannot hold (a small figure, a long placing, no wider plaque asked): nothing is made, the front is named
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'chess_3', 'style' => 'smooth', 'target_mm' => 80, 'name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => 'WWWWWWWWWWWWWWWWWWWW']);
        $r->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'front');
        $this->assertStringContainsString(__('trophy.side.front.on'), (string) $r->json('message'));
        $this->assertSame($before, ModelFile::count());
    }

    // ── the other sides stay choices ──────────────────────────────────────────────────────────────────

    public function test_the_back_the_left_and_the_right_work_as_before(): void
    {
        $this->python();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120, 'sides' => ['back' => ['FC Vejprnice', 'Turnaj 2026']]]);
        $token = 'series-token-'.uniqid();
        $back = $this->piece($base, $token, ['name' => 'Petr Svoboda', 'dedication' => 'kapitán', 'place' => '1. místo', 'place_side' => 'back']);
        $this->assertSame(['1. místo', 'Turnaj 2026'], $back->tool_params['trophy']['sides']['back']);
        $this->assertArrayNotHasKey('place', $back->tool_params['trophy']);
        $this->assertCount(2, $this->caps($back), 'the front carries the name and the second line only');
        $left = $this->piece($base, $token, ['name' => 'Ivo Tichý', 'place' => '2.', 'place_side' => 'left']);
        $this->assertSame(['2.', ''], $left->tool_params['trophy']['sides']['left']);
        $this->assertSame(['FC Vejprnice', 'Turnaj 2026'], $left->tool_params['trophy']['sides']['back']);
        $this->assertArrayNotHasKey('place', $left->tool_params['trophy']);
        $right = $this->piece($base, $token, ['name' => 'Eva Malá', 'place' => '3.', 'place_side' => 'right']);
        $this->assertSame(['3.', ''], $right->tool_params['trophy']['sides']['right']);
        $this->assertSame('right', $right->tool_params['trophy_piece']['place_side']);
    }

    // ── one trophy with a placing, the order ─────────────────────────────────────────────────────────

    public function test_one_trophy_with_a_placing_is_remade_with_it_in_front_and_without_it_again(): void
    {
        $this->python();
        $one = $this->made(['figure' => 'ball', 'name' => 'Jan Novák', 'dedication' => 'Turnaj 2026', 'target_mm' => 120]);
        // what the page sends for one typed line "Jan Novák; Turnaj 2026; 1. místo" with the front chosen
        $r = $this->act()->postJson('/api/trophy/'.$one->uuid.'/base', ['name' => 'Jan Novák', 'dedication' => 'Turnaj 2026', 'place' => '1. místo', 'figure_color' => null, 'sides' => []])->assertCreated();
        $placed = $this->ready($r->json('file.uuid'));
        $this->assertSame('1. místo', $placed->tool_params['trophy']['place']);
        $this->assertCount(3, $this->caps($placed));
        // another name keeps the placing (nothing said = kept), an empty one takes it away
        $r = $this->act()->postJson('/api/trophy/'.$placed->uuid.'/base', ['name' => 'Petr Svoboda'])->assertCreated();
        $this->assertSame('1. místo', $this->ready($r->json('file.uuid'))->tool_params['trophy']['place']);
        $r = $this->act()->postJson('/api/trophy/'.$placed->uuid.'/base', ['name' => 'Jan Novák', 'place' => ''])->assertCreated();
        $gone = $this->ready($r->json('file.uuid'));
        $this->assertArrayNotHasKey('place', $gone->tool_params['trophy']);
        $this->assertCount(2, $this->caps($gone));
        // a series piece of a trophy with a placing never inherits it
        $piece = $this->piece($placed, 'series-token-'.uniqid(), ['name' => 'Karel Dvořák']);
        $this->assertArrayNotHasKey('place', $piece->tool_params['trophy']);
        $this->act()->postJson('/api/trophy/'.$one->uuid.'/base', ['place' => str_repeat('x', 25)])->assertStatus(422)->assertJsonValidationErrors('place');
    }

    public function test_pieces_with_the_placing_in_front_are_ordered_with_their_colours(): void
    {
        $this->python();
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $ids = [];
        foreach ($s1->slots()->orderBy('slot')->get()->values() as $i => $slot) {
            $name = ['černá', 'zlatá', 'stříbrná', 'měděná'][$i] ?? null;
            $color = $name ? FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned()) : null;
            $slot->update(['farm_color_id' => $color?->id, 'remaining_g' => $color ? 800 : 0, 'enabled' => (bool) $color]);
            if ($name) {
                $ids[$name] = $color->id;
            }
        }
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $token = 'series-token-'.uniqid();
        $pieces = [];
        foreach ([['Jan Novák', 'kapitán', '1. místo', 'gold', 'zlatá'], ['Karel Dvořák', '', '2. místo', 'silver', 'stříbrná']] as [$name, $second, $place, $color, $spool]) {
            $f = $this->piece($base, $token, ['name' => $name, 'dedication' => $second, 'place' => $place, 'color' => $color]);
            $this->assertSame($place, $f->tool_params['trophy']['place']);
            $this->assertSame($color, $f->tool_params['figure_color']);
            $twin = ModelPainter::twinOf($f)->refresh();
            $hexes = array_values(array_unique(array_map('strtolower', PaintedColors::printed($twin))));
            sort($hexes);
            $want = ['#1b1b1d', TrophyColors::HEX[$color]];
            sort($want);
            $this->assertSame($want, $hexes, 'the figure and the lettering (the placing too) in the colour, the base black');
            $pieces[] = ['file' => $f->uuid, 'copies' => 1];
        }
        // ONE order for the series (docs/AX.md §19); paid, its pieces are child orders, each with the spools of its placing
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $this->assertSame(1, FarmOrder::count());
        $series = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertStringContainsString('1. místo', (string) $series->note);
        $this->assertStringContainsString('2. místo', (string) $series->note);
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 5000, 'currency' => 'CZK']);
        $state = $this->act()->getJson("/farm/orders/{$series->token}/status")->assertOk()->json();
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$series->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();
        $orders = $series->pieces()->get();
        $this->assertCount(2, $orders);
        foreach ([['1. místo', 'gold', 'zlatá'], ['2. místo', 'silver', 'stříbrná']] as $i => [$place, $color, $spool]) {
            $this->assertStringContainsString($place, (string) $orders[$i]->note);
            $this->assertTrue($orders[$i]->isByParts());
            $byHex = [];
            foreach ($orders[$i]->partPlates() as $plate) {
                $byHex[strtolower((string) PaintedColors::partHex($orders[$i]->modelFile, (string) $plate['part']))] = (int) $plate['color_id'];
            }
            $this->assertSame($ids[$spool], $byHex[TrophyColors::HEX[$color]]);
            $this->assertSame($ids['černá'], $byHex['#1b1b1d']);
        }
    }

    // ── a figure from a photo, the page ──────────────────────────────────────────────────────────────

    public function test_a_figure_from_a_photo_takes_its_placing_in_front_too(): void
    {
        $this->python();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'person', 'reason' => ''])]]])]);
        $gen = $this->act()->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'tool' => 'trophy', 'consent' => 1, 'pedestal' => 'square', 'pedestal_h' => 30,
            'pedestal_name' => 'Jan Novák', 'pedestal_dedication' => 'Hráč sezóny', 'style' => 'lowpoly', 'target_mm' => 120], ['Accept' => 'application/json']);
        $gen->assertCreated()->assertJsonPath('generation.status', 'done');
        $figure = $this->ready($gen->json('generation.file.uuid'));
        $piece = $this->piece($figure, 'series-token-'.uniqid(), ['name' => 'Petr Svoboda', 'dedication' => 'kapitán', 'place' => '1. místo']);
        $this->assertSame('1. místo', $piece->tool_params['place']);
        $this->assertSame('front', $piece->tool_params['trophy_piece']['place_side']);
        $this->assertTrue(app(MeshRepair::class)->check($piece->absoluteStlPath())->watertight);
        // three lines in front: the base of the series is the taller one; a piece of it without a placing stands on it too
        $this->assertEqualsWithDelta(TrophyMaker::MIN_HEIGHT_PLACED['square'], (float) $piece->tool_params['pedestal_h_mm'], 0.3);
        $plain = $this->piece($figure, 'series-token-'.uniqid(), ['name' => 'Eva Malá', 'dedication' => 'brankářka', 'series_placed' => true]);
        $this->assertTrue($plain->tool_params['series_placed']);
        $this->assertEqualsWithDelta(TrophyMaker::MIN_HEIGHT_PLACED['square'], (float) $plain->tool_params['pedestal_h_mm'], 0.3);
        $this->assertEqualsWithDelta((float) $piece->bbox['z'], (float) $plain->bbox['z'], 0.5);
        // its own base request keeps the placing unless told otherwise
        $r = $this->act()->postJson('/api/trophy/'.$piece->uuid.'/base', ['name' => 'Petr Svoboda', 'dedication' => 'kapitán', 'place' => null])->assertCreated();
        $this->assertArrayNotHasKey('place', $this->ready($r->json('file.uuid'))->tool_params);
    }

    public function test_the_page_puts_the_placing_in_front_unless_another_side_is_chosen(): void
    {
        app()->setLocale('cs');
        $html = $this->get('/tools/trophy')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="front" selected>Vpředu \(nad jménem\)<\/option>/u', $html);
        foreach (['data-place-note="front"', 'id="trophy-place-preview"', 'se napíše vpředu nad jméno', 'trophy.places.preview'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->get('/en/tools/trophy')->assertOk()->assertSee('Front (above the name)');
        $this->get('/es/tools/trophy')->assertOk()->assertSee('Delante (encima del nombre)');
    }
}
