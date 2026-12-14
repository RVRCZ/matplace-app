<?php

namespace Tests\Feature;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyGallery;
use App\Domain\Tools\TrophyMaker;
use App\Domain\Tools\TrophySeries;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Repair\PythonTool;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Lettering on every base of a trophy and the round base with a flat plate (docs/AX.md §12; the owner, 3 Dec 2026: "máme kulatý podstavec s
 * vystouplou rovnou plaketou? Nápisy by měly být možné na všech podstavcích"). Real Python on realistic sizes (figures 120-150 mm on 30 mm
 * bases); the generator is the fake one.
 */
final class TrophyPlinthTextTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_TYPES = ['round_plate', 'hexagon', 'column'];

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

    private function made(string $uuid): ModelFile
    {
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /**
     * What every base with lines has to be: the type asked, 30 mm high, two lines of capitals at least 3 mm inside the face, a plinth of a
     * sane size, one closed body, and three colour parts (figure, base, letters) for the gold / black / gold print.
     */
    private function assertLettered(ModelFile $file, string $type, float $target, string $name, string $second): void
    {
        $p = (array) $file->tool_params;
        $this->assertSame($type, $p['pedestal'], $type);
        $this->assertSame($name, $p['name'], $type);
        $this->assertSame($second, $p['dedication'], $type);
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h'], 0.01, $type.': the default height');
        $this->assertEqualsWithDelta(30.0, (float) $p['pedestal_h_mm'], 0.2, $type.': the height asked is the height made');
        $this->assertEqualsWithDelta($target + 30.0, (float) $file->bbox['z'], 0.5, $type.': the figure keeps its height, the base comes under it');
        $this->assertCount(2, $p['text_cap_mm'], $type.': both lines are set');
        $this->assertGreaterThanOrEqual(3.0, min($p['text_cap_mm']), $type);
        $this->assertCount(2, $p['text_width_mm'], $type);
        $this->assertLessThanOrEqual(TrophySeries::FACE_FILL * (float) $p['face_width_mm'] + 0.2, max($p['text_width_mm']), $type.': the lines stay inside the face');
        // the plinth: at least a quarter of the figure's height, never a table under it
        $this->assertCount(2, $p['plinth_mm'], $type);
        $this->assertGreaterThanOrEqual(0.25 * $target - 0.1, min($p['plinth_mm']), $type);
        $this->assertLessThanOrEqual(135.0, max($p['plinth_mm']), $type);
        $this->assertSame($type === 'column', (bool) ($p['text_wrapped'] ?? false), $type.': only the column has its lines wrapped');
        $report = app(MeshRepair::class)->check($file->absoluteStlPath());
        $this->assertTrue($report->watertight, $type);
        $this->assertSame(1, $report->shells, $type.': one watertight shell');
        // the colours: gold figure, black base, gold letters; the letters are found on every base
        $twin = ModelPainter::twinOf($file);
        $this->assertNotNull($twin, $type);
        $parts = (string) Storage::disk('models')->get('files/'.$twin->uuid.'/paint/states.bin');
        $letters = substr_count($parts, chr(2));
        $this->assertGreaterThan(500, $letters, $type.': the letters are a part of their own');
        $this->assertGreaterThan(500, substr_count($parts, chr(1)), $type.': the base is a part of its own');
        $this->assertGreaterThan($letters, substr_count($parts, chr(0)), $type.': the figure is not taken for lettering');
        $this->assertTrue($twin->refresh()->isReady(), $twin->status.' '.$twin->error);
    }

    public function test_every_base_but_none_carries_the_lines_and_the_page_offers_the_square_one_not_the_plaque(): void
    {
        $this->assertSame(['square', 'plaque', 'round', 'round_plate', 'hexagon', 'column'], TrophyMaker::NAMED);
        $this->assertSame(array_values(array_diff(TrophyMaker::TYPES, ['none'])), TrophyMaker::NAMED, 'every type except none');
        $this->assertSame(array_values(array_diff(TrophyMaker::TYPES, ['plaque'])), TrophyMaker::OFFERED, 'the page has no plaque of its own, the key stays');
        $lines = ['name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026', 'target_mm' => 120];
        foreach (TrophyMaker::NAMED as $type) {
            $clean = TrophyMaker::clean($lines + ['pedestal' => $type]);
            $this->assertSame('Jan Novák', $clean['name'], $type);
            $this->assertSame('Hráč sezóny 2026', $clean['dedication'], $type);
            $this->assertEqualsWithDelta(30.0, (float) $clean['pedestal_h'], 0.01, $type.' starts 30 mm high');
            // a base with lines is never lower than its lines need
            $this->assertEqualsWithDelta(TrophyMaker::minHeight($type), (float) TrophyMaker::clean($lines + ['pedestal' => $type, 'pedestal_h' => 3])['pedestal_h'], 0.01, $type);
            $this->assertTrue($type === 'plaque' || PedestalChanger::lined($type, true), $type.' of a figure from a photo made for a trophy');
        }
        $this->assertFalse(PedestalChanger::lined('hexagon'), 'the figure page: a hexagon without lines, as it was');
        $this->assertFalse(PedestalChanger::lined('column'));
        $this->assertSame('', TrophyMaker::clean($lines + ['pedestal' => 'none'])['name']);
        $this->assertGreaterThanOrEqual(14.0, TrophyMaker::minHeight('round_plate'));
        $this->assertGreaterThan(TrophyMaker::minHeight('hexagon'), TrophyMaker::minHeight('column'));
        // a face asked wider than the base can be is cut to what it can be
        $this->assertEqualsWithDelta(65.0, (float) TrophyMaker::clean($lines + ['pedestal' => 'hexagon', 'plaque_w' => 120])['plaque_w'], 0.01);
        $this->assertEqualsWithDelta(91.0, (float) TrophyMaker::clean($lines + ['pedestal' => 'round_plate', 'plaque_w' => 120])['plaque_w'], 0.01);
        $this->assertEqualsWithDelta(120.0, (float) TrophyMaker::clean($lines + ['pedestal' => 'column', 'plaque_w' => 120])['plaque_w'], 0.01);

        foreach (['cs' => ['Hranatý', 'Kulatý', 'Kulatý s plaketou', 'Šestihran', 'Sloupek', 'Bez podstavce'], 'en' => ['Square', 'Round', 'Round with a plate', 'Hexagon', 'Column', 'No base'],
            'es' => ['Cuadrada', 'Redonda', 'Redonda con placa', 'Hexágono', 'Columna', 'Sin base']] as $locale => $labels) {
            foreach (TrophyMaker::OFFERED as $i => $type) {
                $this->assertSame($labels[$i], __('trophy.base.'.$type, [], $locale), $locale.' '.$type);
            }
        }
        $html = $this->get('/tools/trophy')->assertOk()->getContent();
        $this->assertStringContainsString('"figure":["square","round","round_plate","hexagon","column","none"]', $html, 'the bases of a figure: no plaque');
        $this->assertStringContainsString('named: ["square","plaque","round","round_plate","hexagon","column"]', $html, 'the inscription fields are open for every base but none');
        foreach (TrophyMaker::OFFERED as $type) {
            $this->assertMatchesRegularExpression('/<label class="(?![^"]*\bhidden\b)[^"]*" data-base-for="'.$type.'">/', $html, $type.' has its button');
            $this->assertStringContainsString('>'.__('trophy.base.'.$type).'<', $html);
        }
        // the plaque's button is there for an animal only (hidden until the page is told it is one)
        $this->assertSame(1, substr_count($html, 'data-base-for="plaque"'));
        $this->assertMatchesRegularExpression('/<label class="[^"]*\bhidden\b[^"]*" data-base-for="plaque">/', $html);
        $this->assertStringNotContainsString('s nápisem', $html, 'every base carries the text: no label says so');
        $this->assertMatchesRegularExpression('/name="trophy_base" value="square"\s+checked/', $html);
    }

    /** @return array<string, array{0: string, 1: string, 2: float}> */
    public static function bases(): array
    {
        return ['round with a flat plate' => ['round_plate', 'hockey', 130.0], 'hexagon' => ['hexagon', 'hockey', 120.0], 'column' => ['column', 'cup', 150.0]];
    }

    #[DataProvider('bases')]
    public function test_a_trophy_on_each_new_base_is_thirty_millimetres_high_with_both_lines_in_gold(string $type, string $figure, float $target): void
    {
        $this->python();
        $this->assertNotNull(TrophyGallery::stlPath($figure));
        $plan = $this->act()->getJson('/api/trophy/fit?target_mm='.$target.'&pedestal='.$type.'&name='.rawurlencode('Jan Novák').'&dedication='.rawurlencode('Hráč sezóny 2026'))->assertOk()->json();
        $this->assertTrue($plan['fits'], $type);
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => $figure, 'pedestal' => $type, 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026', 'style' => 'smooth', 'target_mm' => $target, 'plaque_w' => $plan['plaque_w']]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = $this->made($r->json('file.uuid'));
        $this->assertLettered($file, $type, $target, 'Jan Novák', 'Hráč sezóny 2026');
        $p = (array) $file->tool_params;
        if ($type !== 'column') {
            // a flat face: as wide as the plan asked at the least, within what the base can be
            $this->assertGreaterThanOrEqual((float) $plan['plaque_w'] - 0.2, (float) $p['face_width_mm']);
            $this->assertLessThanOrEqual((float) $plan['face_max_mm'] + 0.2, (float) $p['face_width_mm']);
        }
        if ($type === 'round_plate') {
            // the plate is a chord of the cylinder (never wider than 0.7 of its diameter) and stands out of it at the front
            $this->assertEqualsWithDelta((float) $p['plinth_mm'][0], (float) $p['plinth_mm'][1], 0.1, 'a round plinth');
            $this->assertLessThanOrEqual(0.7 * (float) $p['plinth_mm'][0] + 0.2, (float) $p['face_width_mm']);
        }
        if ($type === 'hexagon') {
            // a regular hexagon with a flat face to the front: across the corners twice the face, across the flats 0.866 of that
            $this->assertEqualsWithDelta(2 * (float) $p['face_width_mm'], (float) $p['plinth_mm'][0], 0.3);
            $this->assertEqualsWithDelta(0.866 * (float) $p['plinth_mm'][0], (float) $p['plinth_mm'][1], 0.3);
        }
    }

    /** One figure, another base: the change of the base and the pieces of a series (one base per name) work with the new types. */
    public function test_the_base_is_changed_to_each_new_type_and_a_series_piece_keeps_it(): void
    {
        $this->python();
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'cup', 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026', 'style' => 'smooth', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = $this->made($r->json('file.uuid'));
        $this->assertSame('square', $file->tool_params['pedestal']);
        $changed = $file;
        foreach (self::NEW_TYPES as $type) {
            $next = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => $type, 'pedestal_h' => 30, 'name' => 'Petr Svoboda', 'dedication' => 'Nejlepší střelec']);
            $this->assertSame(201, $next->status(), $type.' '.$next->getContent());
            $changed = $this->made($next->json('file.uuid'));
            $this->assertLettered($changed, $type, 120.0, 'Petr Svoboda', 'Nejlepší střelec');
            $this->assertSame($type, TrophyMaker::state($changed)['pedestal']);
        }
        // a piece of a series from the last one (the column): a file of its own with its name on the same base
        $token = 'series-token-'.uniqid();
        $piece = $this->act()->postJson('/api/trophy/series/piece', ['file' => $changed->uuid, 'token' => $token, 'name' => 'Eva Malá', 'dedication' => 'Skokan roku', 'target_mm' => 120]);
        $this->assertSame(201, $piece->status(), $piece->getContent());
        $one = $this->made($piece->json('file.uuid'));
        $this->assertSame('column', $one->tool_params['pedestal']);
        $this->assertSame('Eva Malá', $one->tool_params['name']);
        $this->assertSame($token, $one->tool_params['trophy_series']);
        $this->assertCount(2, $one->tool_params['text_cap_mm']);
        $this->assertTrue((bool) $one->tool_params['text_wrapped']);
        // and a low base is raised to what two lines need
        $low = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'hexagon', 'pedestal_h' => 5, 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026'])->assertCreated();
        $lowFile = $this->made($low->json('file.uuid'));
        $this->assertEqualsWithDelta(TrophyMaker::minHeight('hexagon'), (float) $lowFile->tool_params['pedestal_h_mm'], 0.2);
        $this->assertGreaterThanOrEqual(3.0, min($lowFile->tool_params['text_cap_mm']));
    }

    /** The widest face differs by the base: the fit check and the piece of a series refuse a line by the base it is for. */
    public function test_the_fit_check_knows_the_face_of_each_base_and_refuses_a_name_too_long_for_it(): void
    {
        $this->python();
        $ask = fn (string $type, string $name, string $second = '') => $this->getJson('/api/trophy/fit?target_mm=120&pedestal='.$type.'&name='.rawurlencode($name).'&dedication='.rawurlencode($second))->assertOk()->json();
        $this->assertEqualsWithDelta(130.0, (float) $ask('square', 'Jan')['face_max_mm'], 0.01);
        $this->assertEqualsWithDelta(130.0, (float) $ask('plaque', 'Jan')['face_max_mm'], 0.01);
        $this->assertEqualsWithDelta(130.0, (float) $ask('round', 'Jan')['face_max_mm'], 0.01);
        $this->assertEqualsWithDelta(130.0, (float) $ask('column', 'Jan')['face_max_mm'], 0.01);
        $this->assertEqualsWithDelta(91.0, (float) $ask('round_plate', 'Jan')['face_max_mm'], 0.01);
        $this->assertEqualsWithDelta(65.0, (float) $ask('hexagon', 'Jan')['face_max_mm'], 0.01);
        $this->assertEqualsWithDelta(130.0, (float) $this->getJson('/api/trophy/fit?target_mm=120&name=Jan')->assertOk()->json('face_max_mm'), 0.01, 'no word about the base: the square plinth, as before');

        // the usual two lines fit every base
        foreach (TrophyMaker::NAMED as $type) {
            $plan = $ask($type, 'Jan Novák', 'Hráč sezóny 2026');
            $this->assertTrue($plan['fits'], $type);
            $this->assertLessThanOrEqual((float) $plan['face_max_mm'], (float) $plan['plaque_w'], $type);
        }
        // a hexagon grows only as far as 3 mm capitals need, the others for 4 mm
        $w3 = (float) $ask('hexagon', 'Jan Novák', 'Hráč sezóny 2026')['lines'][0]['dedication']['width_mm'];
        $this->assertEqualsWithDelta($w3 / TrophySeries::FACE_FILL, (float) $ask('hexagon', 'Jan Novák', 'Hráč sezóny 2026')['plaque_w'], 0.2);
        $this->assertEqualsWithDelta($w3 * 4 / 3 / TrophySeries::FACE_FILL, (float) $ask('round_plate', 'Jan Novák', 'Hráč sezóny 2026')['plaque_w'], 0.2);

        // sixteen wide letters (83 mm at 3 mm capitals): on the square plinth and the column yes, on the plate and on the hexagon no
        $long = str_repeat('W', 16);
        $this->assertTrue($ask('square', $long)['fits']);
        $this->assertTrue($ask('column', $long)['fits']);
        $this->assertFalse($ask('round_plate', $long)['fits']);
        $this->assertFalse($ask('hexagon', $long)['fits']);
        $this->assertFalse($ask('hexagon', $long)['lines'][0]['name']['fits']);
        // forty wide letters fit nowhere
        foreach (self::NEW_TYPES as $type) {
            $this->assertFalse($ask($type, 'Jan', str_repeat('W', 40))['fits'], $type);
        }

        // the piece of a series is refused by the base its figure stands on
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'cup', 'pedestal' => 'hexagon', 'name' => 'Jan', 'style' => 'smooth', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = $this->made($r->json('file.uuid'));
        $refused = $this->act()->postJson('/api/trophy/series/piece', ['file' => $file->uuid, 'token' => 'series-token-'.uniqid(), 'name' => $long, 'target_mm' => 120]);
        $refused->assertStatus(422)->assertJsonPath('error', 'name_too_long');
        $this->assertStringContainsString('65 mm', (string) $refused->json('message'));
        // a long line that still fits: the hexagon grows for it by itself, the capitals stay readable
        $grown = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'hexagon', 'name' => 'Maximilián Hohenlohe', 'dedication' => ''])->assertCreated();
        $g = $this->made($grown->json('file.uuid'));
        $this->assertGreaterThanOrEqual(3.0, min($g->tool_params['text_cap_mm']));
        $this->assertGreaterThan((float) $file->tool_params['face_width_mm'], (float) $g->tool_params['face_width_mm'], 'the face grew for the longer line');
        $this->assertLessThanOrEqual(65.1, (float) $g->tool_params['face_width_mm']);
    }

    /** The owner, 3 Dec 2026: "hranatý s nápisem a s cedulkou mi přijdou stejné": one button, the old key keeps working. */
    public function test_a_make_request_with_the_plaque_still_works_though_the_page_has_no_button_for_it(): void
    {
        $this->python();
        $html = $this->get('/tools/trophy')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<label class="(?![^"]*\bhidden\b)[^"]*" data-base-for="plaque">/', $html, 'no plaque button among the bases of a figure');
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'cup', 'pedestal' => 'plaque', 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026', 'style' => 'smooth', 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = $this->made($r->json('file.uuid'));
        $this->assertSame('plaque', $file->tool_params['pedestal']);
        $this->assertSame('plaque', TrophyMaker::state($file)['pedestal']);
        $this->assertCount(2, $file->tool_params['text_cap_mm']);
        $this->assertEqualsWithDelta(30.0, (float) $file->tool_params['pedestal_h_mm'], 0.2);
        // and it is changed and changed back like any other
        $back = $this->act()->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'plaque', 'name' => 'MVP'])->assertCreated();
        $this->assertSame('plaque', $this->made($back->json('file.uuid'))->tool_params['pedestal']);
    }

    /**
     * The figure and bust pages (no `trophy`): the hexagon and the column are what they were, to the triangle. The numbers are those of
     * origin/main (055337e6) taken again on 4 Dec 2026 for the hockey player rebuilt with thin parts only (aff3d6ba) at 120 mm; the old
     * figure through today's engine still gives the old numbers (218215.6 mm3, 62206 triangles). Taken once more on 14 Dec 2026 for the
     * same player with the cut bottom given back (docs/AX.md §25; before: 203337.0 mm3, 92132 triangles, 5.9, 127.79, 146.34 for the
     * hexagon and 219137.3 mm3, 94754 triangles, 12.3, 134.15, 134.15 for the column).
     */
    public function test_a_hexagon_and_a_column_without_the_trophy_are_what_they_were(): void
    {
        $this->python();
        $normalizer = app(ModelNormalizer::class);
        $dir = sys_get_temp_dir().'/mp_plinth_'.uniqid();
        mkdir($dir, 0777, true);
        try {
            foreach (['hexagon' => [204129.6, 92246, 6.0, 127.61, 146.1], 'column' => [219690.7, 94876, 12.5, 133.7, 133.7]] as $type => [$volume, $triangles, $high, $x, $y]) {
                $out = $dir.'/'.$type.'.stl';
                $normalizer->toPrintableStl((string) TrophyGallery::stlPath('hockey'), $out, 120.0, false, ['pedestal', 'solid'], ['pedestal' => $type, 'height' => true, 'name' => 'Jan Novák', 'dedication' => 'Hráč sezóny 2026']);
                $report = $normalizer->report;
                foreach (['text_cap_mm', 'text_width_mm', 'face_width_mm', 'text_wrapped', 'engraved_lines', 'plinth_mm'] as $key) {
                    $this->assertArrayNotHasKey($key, $report, $type.' has no lettering without the trophy');
                }
                $this->assertSame($type, $report['pedestal']);
                $this->assertEqualsWithDelta($high, (float) $report['pedestal_h_mm'], 0.05, $type);
                $check = app(MeshRepair::class)->check($out);
                $this->assertEqualsWithDelta($volume, $check->volumeMm3, 1.0, $type.': the same volume as before');
                $this->assertSame($triangles, $check->triangles, $type.': the same triangles as before');
                $this->assertEqualsWithDelta($x, $check->bbox->x, 0.01, $type);
                $this->assertEqualsWithDelta($y, $check->bbox->y, 0.01, $type);
                $this->assertEqualsWithDelta(120.0, $check->bbox->z, 0.01, $type);
            }
            // the round base with a plate is a base of the trophy only: without the word it is the plain round one
            $normalizer->toPrintableStl((string) TrophyGallery::stlPath('hockey'), $dir.'/plain.stl', 120.0, false, ['pedestal', 'solid'], ['pedestal' => 'round_plate', 'height' => true, 'name' => 'Jan Novák']);
            $this->assertSame('round', $normalizer->report['pedestal']);
            $this->assertArrayNotHasKey('text_cap_mm', $normalizer->report);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    /** A person from a photo made on the trophy page: the new bases carry both lines there too (GenerationController, PedestalChanger). */
    public function test_a_figure_from_a_photo_made_for_a_trophy_stands_on_the_new_bases_with_both_lines(): void
    {
        $this->python();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'person', 'reason' => ''])]]])]);
        $gen = $this->act()->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'tool' => 'trophy', 'consent' => 1, 'pedestal' => 'round_plate', 'pedestal_h' => 30,
            'pedestal_name' => 'Jan Novák', 'pedestal_dedication' => 'Hráč sezóny', 'style' => 'lowpoly', 'target_mm' => 120], ['Accept' => 'application/json']);
        $gen->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::where('token', $gen->json('generation.token'))->firstOrFail();
        $this->assertSame('round_plate', $req->description['pedestal']);
        $this->assertSame('Hráč sezóny', $req->description['pedestal_dedication']);
        $base = $this->made($gen->json('generation.file.uuid'));
        $this->assertSame('round_plate', $base->tool_params['pedestal'] ?? $req->description['pedestal']);
        foreach (['hexagon', 'column'] as $type) {
            $r = $this->act()->postJson('/api/trophy/'.$base->uuid.'/base', ['pedestal' => $type, 'pedestal_h' => 30, 'name' => 'Petr Svoboda', 'dedication' => 'Nejlepší střelec']);
            $this->assertSame(201, $r->status(), $type.' '.$r->getContent());
            $next = $this->made($r->json('file.uuid'));
            $this->assertSame($type, $next->tool_params['pedestal']);
            $this->assertSame('Petr Svoboda', $next->tool_params['name']);
            $this->assertSame('Nejlepší střelec', $next->tool_params['dedication']);
            $this->assertEqualsWithDelta(30.0, (float) $next->tool_params['pedestal_h_mm'], 2.5, $type);
            $this->assertTrue(app(MeshRepair::class)->check($next->absoluteStlPath())->watertight, $type);
        }
        // the figure page (no word about a trophy) does not know the plate: it gets the plain round base
        $plain = $this->act()->post('/api/generate', ['image' => UploadedFile::fake()->image('me2.jpg', 600, 800), 'kind' => 'figure', 'consent' => 1, 'pedestal' => 'round_plate',
            'pedestal_name' => 'Jan Novák', 'target_mm' => 120], ['Accept' => 'application/json']);
        $plain->assertCreated();
        $this->assertSame('round', GenerationRequest::where('token', $plain->json('generation.token'))->firstOrFail()->description['pedestal']);
    }
}
