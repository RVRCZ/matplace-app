<?php

namespace Tests\Feature;

use App\Domain\Files\PaintedColors;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophySeries;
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
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The placing and the colour of a piece of a trophy series (docs/AX.md §18; the owner, 5 Dec 2026): a row "Jan Novák; kapitán; 1. místo"
 * letters its placing on one side of the base and makes its figure gold, silver or bronze, from the farm's real spools; a team shares
 * a placing; rows of one or two fields are what they always were. Real Python on a ready-made figure of 120 mm.
 */
final class TrophySeriesPlacesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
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
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /**
     * The S1 becomes a machine that changes spools by itself and holds the farm's silk black, gold, silver and copper (the colours of
     * the catalogue); `$without` leaves a colour out.
     *
     * @return array<string, int> name → colour id
     */
    private function spools(array $without = []): array
    {
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $silk = fn (string $name) => FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned()) ?? $this->fail($name);
        $ids = [];
        $slots = $s1->slots()->orderBy('slot')->get();
        foreach (array_values(array_diff(['černá', 'zlatá', 'stříbrná', 'měděná'], $without)) as $i => $name) {
            $color = $silk($name);
            $slots[$i]->update(['farm_color_id' => $color->id, 'remaining_g' => 800, 'enabled' => true]);
            $ids[$name] = $color->id;
        }
        foreach ($slots->slice(count($ids)) as $rest) {
            $rest->update(['farm_color_id' => null, 'enabled' => false, 'remaining_g' => 0]);
        }

        return $ids;
    }

    /** @param  list<string>  $hexes */
    private function sorted(array $hexes): array
    {
        // the figure and the lettering are two parts of the print in one colour: the colour counts once
        $hexes = array_values(array_unique(array_map('strtolower', $hexes)));
        sort($hexes);

        return $hexes;
    }

    /**
     * The series paid from credit (one payment, docs/AX.md §19): its pieces, the child orders, made at once (their slices not run).
     *
     * @return Collection<int, FarmOrder>
     */
    private function paid(FarmOrder $series)
    {
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 5000, 'currency' => 'CZK']);
        $state = $this->act()->getJson("/farm/orders/{$series->token}/status")->assertOk()->json();
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$series->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();

        return $series->refresh()->pieces()->get();
    }

    private function piece(ModelFile $base, string $token, array $body): array
    {
        $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token] + $body);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return [$file, $r];
    }

    // ── the rows ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_row_carries_its_placing_and_colour_and_old_rows_are_what_they_were(): void
    {
        // one and two fields: the very rows of before, no new key
        $this->assertSame([['name' => 'Jan Novák', 'dedication' => 'Hráč sezóny'], ['name' => 'Petr Svoboda', 'dedication' => '']], TrophySeries::parse("Jan Novák; Hráč sezóny\nPetr Svoboda"));
        $this->assertNull(TrophySeries::colorOf(TrophySeries::parse('Jan Novák; Hráč sezóny')[0]));

        $rows = TrophySeries::parse("Jan Novák; kapitán; 1. místo\nPetr Svoboda; ; 2. místo\nKarel Dvořák; brankář; 3. místo; zlatá\nEva Malá; ; stříbrná\nIvo Tichý; trenér; Cena fair play");
        $this->assertSame(['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo'], $rows[0]);
        $this->assertSame(['name' => 'Petr Svoboda', 'dedication' => '', 'place' => '2. místo'], $rows[1]);
        $this->assertSame(['name' => 'Karel Dvořák', 'dedication' => 'brankář', 'place' => '3. místo', 'color' => 'gold'], $rows[2]);
        $this->assertSame(['name' => 'Eva Malá', 'dedication' => '', 'color' => 'silver'], $rows[3]);      // a colour alone is no placing
        $this->assertSame(['name' => 'Ivo Tichý', 'dedication' => 'trenér', 'place' => 'Cena fair play'], $rows[4]);

        // the colour: the word of the row first, then the placing, and only with the switch on
        $this->assertSame(['gold', 'silver', 'gold', 'silver', null], array_map(fn ($r) => TrophySeries::colorOf($r), $rows));
        $this->assertSame([null, null, 'gold', 'silver', null], array_map(fn ($r) => TrophySeries::colorOf($r, false), $rows));

        foreach (['1. místo' => 'gold', '1.' => 'gold', ' 2. místo' => 'silver', '3.místo' => 'bronze', '1st place' => 'gold', '2nd' => 'silver', '3rd place' => 'bronze', '1.º puesto' => 'gold', '1.er puesto' => 'gold',
            '4. místo' => null, '10. místo' => null, '1.5 km' => null, '12. ročník' => null, 'místo 1.' => null, '' => null, '2026' => null] as $place => $color) {
            $this->assertSame($color, TrophyColors::fromPlace((string) $place), (string) $place);
        }
        foreach (['Zlatá' => 'gold', 'STŘÍBRNÁ' => 'silver', 'bronzová' => 'bronze', 'gold' => 'gold', 'Silver' => 'silver', 'bronze' => 'bronze', 'oro' => 'gold', 'plata' => 'silver', 'bronce' => 'bronze', 'měděná' => 'bronze',
            'zelená' => null, 'kapitán' => null, '' => null] as $word => $color) {
            $this->assertSame($color, TrophyColors::fromWord((string) $word), (string) $word);
        }
    }

    public function test_only_identical_inscriptions_can_share_a_print_file(): void
    {
        $rows = TrophySeries::parse("Jan; Kapitán\nJAN; Kapitán\nJan; kapitán\nJan; Kapitán");
        $this->assertSame([2, 1, 1], array_column(TrophySeries::groups($rows), 'copies'));
    }

    public function test_a_team_shares_a_placing_and_the_same_row_twice_is_one_piece_with_two_copies(): void
    {
        $rows = TrophySeries::parse("Jan Novák; kapitán; 1. místo\nPetr Svoboda; ; 1. místo\nJan Novák; kapitán; 1. místo\nJan Novák; kapitán; 2. místo\nKarel Dvořák; ; 2. místo");
        $groups = TrophySeries::groups($rows);
        // the same name with another placing is another piece; a whole team in one placing is as many pieces as names, all in its colour
        $this->assertSame([2, 1, 1, 1], array_column($groups, 'copies'));
        $this->assertSame(['gold', 'gold', 'silver', 'silver'], array_map(fn ($g) => TrophySeries::colorOf($g), $groups));
        $this->assertSame('1. místo', $groups[1]['place']);
        // rows without a placing group as they always did
        $this->assertSame([2, 1], array_column(TrophySeries::groups(TrophySeries::parse("Jan Novák; Hráč sezóny\nPetr Svoboda\nJan Novák; Hráč sezóny")), 'copies'));
    }

    // ── the fit ─────────────────────────────────────────────────────────────────────────────────────

    public function test_the_fit_measures_the_placing_on_its_side_and_tells_the_colours_the_farm_has(): void
    {
        $this->spools(['měděná']);
        $names = rawurlencode("Jan Novák; kapitán; 1. místo\nPetr Svoboda\nKarel Dvořák; ; ".str_repeat('W', 24));
        $plan = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=square&names='.$names)->assertOk()->json();
        $this->assertTrue($plan['lines'][0]['place']['fits']);
        $this->assertGreaterThan(5, $plan['lines'][0]['place']['width_mm']);
        $this->assertArrayNotHasKey('place', $plan['lines'][1]);          // a row without a placing has none to check
        $this->assertFalse($plan['lines'][2]['place']['fits']);           // 24 wide letters: no face holds them, and the row is told so
        $this->assertTrue($plan['lines'][2]['name']['fits']);
        $this->assertFalse($plan['fits']);
        $this->assertSame(3, $plan['pieces']);
        // the colours: gold and silver are loaded in a machine with a changer, copper is not
        $this->assertTrue($plan['colors']['gold']['available']);
        $this->assertTrue($plan['colors']['silver']['available']);
        $this->assertFalse($plan['colors']['bronze']['available']);
        $this->assertSame('#c0c2c5', $plan['colors']['silver']['hex']);
        $this->assertNotEmpty($plan['colors']['silver']['spool']);

        // a placing on the back grows the base like a line of the front; on a side it does not
        $long = rawurlencode('Jan; ; Mistr okresu 2026 dorost');
        $back = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=square&place_side=back&names='.$long)->assertOk()->json();
        $left = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=square&place_side=left&names='.$long)->assertOk()->json();
        $this->assertGreaterThan($left['plaque_w'], $back['plaque_w']);
        $this->assertTrue($left['lines'][0]['place']['fits']);
        // a base without that side letters no placing: nothing to refuse (the placing is then only the colour)
        $round = $this->getJson('/api/trophy/fit?target_mm=120&pedestal=round&place_side=left&names='.rawurlencode('Jan; ; '.str_repeat('W', 24)))->assertOk()->json();
        $this->assertArrayNotHasKey('place', $round['lines'][0]);
        $this->assertTrue($round['fits']);
        $this->getJson('/api/trophy/fit?place_side=top&names=Jan')->assertStatus(422);
    }

    // ── the pieces ──────────────────────────────────────────────────────────────────────────────────

    public function test_a_piece_letters_its_placing_on_the_chosen_side_and_falls_back_to_the_common_side(): void
    {
        $this->python();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120, 'sides' => ['back' => ['FC Vejprnice', 'Turnaj 2026'], 'left' => ['2026']]]);
        $token = 'series-token-'.uniqid();

        // the placing chosen for the back takes its first line; the second line of the back stays the series'; the left stays
        [$first] = $this->piece($base, $token, ['name' => 'Petr Svoboda', 'dedication' => 'kapitán', 'place' => '1. místo', 'place_side' => 'back']);
        $this->assertSame(['back' => ['1. místo', 'Turnaj 2026'], 'left' => ['2026', '']], $first->tool_params['trophy']['sides']);
        $this->assertSame(['back', 'left'], array_keys($first->tool_params['text_sides']));
        $this->assertSame(['name' => 'Petr Svoboda', 'dedication' => 'kapitán', 'place' => '1. místo', 'place_side' => 'back'], $first->tool_params['trophy_piece']);
        $this->assertArrayNotHasKey('place', $first->tool_params['trophy']);          // nothing on the front but the name and the second line

        // a row without a placing: the common back as it is
        [$plain] = $this->piece($base, $token, ['name' => 'Karel Dvořák']);
        $this->assertSame($base->tool_params['trophy']['sides'], $plain->tool_params['trophy']['sides']);
        $this->assertSame(['name' => 'Karel Dvořák', 'dedication' => ''], $plain->tool_params['trophy_piece']);
        $this->assertArrayNotHasKey('figure_color', $plain->tool_params);

        // the placing on the right side: the back stays common
        [$right] = $this->piece($base, $token, ['name' => 'Ivo Tichý', 'place' => '2.', 'place_side' => 'right']);
        $this->assertSame(['FC Vejprnice', 'Turnaj 2026'], $right->tool_params['trophy']['sides']['back']);
        $this->assertSame(['2.', ''], $right->tool_params['trophy']['sides']['right']);
        $this->assertSame(['back', 'left', 'right'], array_keys($right->tool_params['text_sides']));

        // a placing that does not fit the real width of a side face is refused with the side's explanation: nothing grows, nothing is made
        $before = ModelFile::count();
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'name' => 'Ivo Tichý', 'place' => str_repeat('W', 18), 'place_side' => 'right'])
            ->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'right');
        $this->assertSame($before, ModelFile::count());
        // … and one no face could hold is refused before anything is tried, on the back and in front (where a placing goes unless said)
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'name' => 'Ivo Tichý', 'place' => str_repeat('W', 24), 'place_side' => 'back'])
            ->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'back');
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'name' => 'Ivo Tichý', 'place' => str_repeat('W', 24)])
            ->assertStatus(422)->assertJsonPath('error', 'side_too_long')->assertJsonPath('side', 'front');
        // a placing over 24 characters is not taken at all
        $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token, 'name' => 'Ivo Tichý', 'place' => str_repeat('W', 25)])->assertStatus(422)->assertJsonValidationErrors('place');

        // the trophy on the page was not touched
        $this->assertSame(['back' => ['FC Vejprnice', 'Turnaj 2026'], 'left' => ['2026', '']], $base->refresh()->tool_params['trophy']['sides']);
    }

    public function test_pieces_come_in_gold_silver_and_bronze_from_one_figure_and_their_orders_start_with_those_spools(): void
    {
        $this->python();
        $ids = $this->spools();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $this->assertSame(['#1b1b1d', '#d4a531', '#f4f4f2'], $this->sorted(PaintedColors::printed(ModelPainter::twinOf($base)->refresh())), 'a trophy without a colour is what it always was');
        $token = 'series-token-'.uniqid();
        $want = [['Jan Novák', 'kapitán', '1. místo', 'gold', 'zlatá'], ['Petr Svoboda', '', '1. místo', 'gold', 'zlatá'], ['Karel Dvořák', '', '2. místo', 'silver', 'stříbrná'], ['Ivo Tichý', '', '3. místo', 'bronze', 'měděná']];
        $pieces = [];
        foreach ($want as [$name, $second, $place, $color]) {
            [$file, $r] = $this->piece($base, $token, ['name' => $name, 'dedication' => $second, 'place' => $place, 'color' => $color]);
            $r->assertJsonPath('color', $color)->assertJsonPath('color_missing', null);
            $this->assertSame($color, $file->tool_params['figure_color']);
            $this->assertSame($color, $file->tool_params['trophy']['figure_color']);
            $this->assertSame($color, $file->tool_params['trophy_piece']['color']);
            // the placing in front over the name (the default side), no other side lettered
            $this->assertSame($place, $file->tool_params['trophy']['place']);
            $this->assertArrayNotHasKey('sides', $file->tool_params['trophy']);
            // the figure and the lettering in the colour, the base black
            $twin = ModelPainter::twinOf($file)->refresh();
            $this->assertSame(ModelFile::STATUS_READY, $twin->status, (string) $twin->error);
            $this->assertSame($this->sorted(['#1b1b1d', TrophyColors::HEX[$color]]), $this->sorted(PaintedColors::printed($twin)));
            // the same figure under every colour: a base of the trophy on the page, its closed figure kept beside the piece
            $this->assertSame('chess_3', $file->tool_params['trophy']['figure']);
            Storage::disk('models')->assertExists('files/'.$file->uuid.'/source.stl');
            $pieces[] = ['file' => $file->uuid, 'copies' => 1];
        }
        $this->assertSame(0, GenerationRequest::count());
        // the trophy on the page keeps its own colours
        $this->assertArrayNotHasKey('figure_color', $base->refresh()->tool_params);

        // the price of the series: pieces × the band of the figure, as for names alone (docs/AX.md §19)
        $q = $this->act()->getJson('/api/trophy/'.$base->uuid.'/quote?copies=1,1,1,1')->assertOk()->json('quote');
        $this->assertSame(4, $q['count']);
        $this->assertEquals(4 * $q['unit'], $q['total']);

        // ONE order; paid, every piece is a child order in its colours
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $series = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertArrayHasKey('series', (array) $series->price);
        $orders = $this->paid($series);
        $this->assertCount(4, $orders);
        foreach ($orders as $i => $o) {
            [$name, , $place, $color, $spool] = $want[$i];
            $this->assertStringContainsString($name, (string) $o->note);
            $this->assertStringContainsString($place, (string) $o->note);
            // the order starts with the colours chosen: the figure's part from the spool of its placing, the base from the black of that machine
            $this->assertTrue($o->isByParts());
            $byHex = [];
            foreach ($o->partPlates() as $plate) {
                $byHex[strtolower((string) PaintedColors::partHex($o->modelFile, (string) $plate['part']))] = (int) $plate['color_id'];
            }
            $this->assertSame($ids[$spool], $byHex[TrophyColors::HEX[$color]], $name);
            $this->assertSame($ids['černá'], $byHex['#1b1b1d'], $name);
            $this->assertContains((int) $o->farm_color_id, [$ids[$spool], $ids['černá']]);
            $this->assertSame(FarmPrinter::where('key', 'kobra-s1-01')->value('id'), $o->farm_printer_id);
        }
        // the two gold pieces of the team are two orders of the same colours
        $this->assertSame(array_column($orders[0]->partPlates(), 'color_id'), array_column($orders[1]->partPlates(), 'color_id'));
    }

    public function test_a_colour_the_farm_has_no_spool_for_falls_back_to_the_colours_of_today_and_says_so(): void
    {
        $this->python();
        // the seeded farm has no machine with a changer at all, then one without silver
        $this->assertSame(['gold' => false, 'silver' => false, 'bronze' => false], array_map(fn ($c) => $c['available'], TrophyColors::offer()));
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $token = 'series-token-'.uniqid();
        [$none, $r] = $this->piece($base, $token, ['name' => 'Petr Svoboda', 'place' => '2. místo', 'color' => 'silver']);
        $r->assertJsonPath('color', null)->assertJsonPath('color_missing', 'silver');
        $this->assertArrayNotHasKey('figure_color', $none->tool_params);
        $this->assertSame('silver', $none->tool_params['trophy_piece']['color_missing']);
        $this->assertSame('2. místo', $none->tool_params['trophy']['place']);          // the placing is lettered all the same
        $this->assertSame(['#1b1b1d', '#d4a531', '#f4f4f2'], $this->sorted(PaintedColors::printed(ModelPainter::twinOf($none)->refresh())));

        $ids = $this->spools(['stříbrná']);
        $this->assertSame(['gold' => true, 'silver' => false, 'bronze' => true], array_map(fn ($c) => $c['available'], TrophyColors::offer()));
        [$gold] = $this->piece($base, $token, ['name' => 'Jan Novák', 'place' => '1. místo', 'color' => 'gold']);
        [$silver, $r] = $this->piece($base, $token, ['name' => 'Karel Dvořák', 'place' => '2. místo', 'color' => 'silver']);
        $r->assertJsonPath('color_missing', 'silver');
        // the order of the series is made: the gold piece with its spools, the one without a spool in the trophy's own colours on the
        // machine nearest to them (its figure white or silver, its name gold, its base black)
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => [['file' => $gold->uuid, 'copies' => 1], ['file' => $silver->uuid, 'copies' => 1]]])->assertCreated();
        $orders = $this->paid(FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail());
        $this->assertCount(2, $orders);
        $this->assertContains($ids['zlatá'], array_column($orders[0]->partPlates(), 'color_id'));
        $this->assertNull($orders[1]->series['color']);
        $this->assertTrue($orders[1]->isByParts());
        $this->assertContains($ids['černá'], array_column($orders[1]->partPlates(), 'color_id'));
        $this->assertContains($ids['zlatá'], array_column($orders[1]->partPlates(), 'color_id'));

        // a spool with too little on it, a grey one and one in a machine without a changer are not the colour
        FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail()->slots()->where('farm_color_id', $ids['zlatá'])->update(['remaining_g' => 20]);
        $this->assertNull(TrophyColors::spool('gold'));
        $this->assertNull(TrophyColors::pick(TrophySeries::printFile($gold), 'gold'));
        $this->assertNull(TrophyColors::spool('nothing'));
    }

    public function test_a_faceted_piece_in_silver_is_silver_on_black_and_a_trophy_made_in_a_colour_keeps_it(): void
    {
        $this->python();
        $this->spools();
        // the trophy itself may be made in a colour (one piece with a placing): the figure and the lettering silver
        // faceted named: the trophy starts smooth since 6 Dec 2026 (docs/AX.md §19.6)
        $one = $this->made(['figure' => 'ball', 'name' => 'Jan Novák', 'style' => 'lowpoly', 'target_mm' => 120, 'figure_color' => 'silver']);
        $this->assertSame('silver', $one->tool_params['figure_color']);
        $this->assertSame(['#1b1b1d', '#c0c2c5'], $this->sorted(PaintedColors::printed(ModelPainter::twinOf($one)->refresh())));
        // another name keeps the colour; the word "no colour" takes it away
        $r = $this->act()->postJson('/api/trophy/'.$one->uuid.'/base', ['name' => 'Petr Svoboda'])->assertCreated();
        $this->assertSame('silver', ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail()->tool_params['figure_color']);
        $r = $this->act()->postJson('/api/trophy/'.$one->uuid.'/base', ['name' => 'Petr Svoboda', 'figure_color' => null])->assertCreated();
        $plain = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertArrayNotHasKey('figure_color', $plain->tool_params);
        $this->assertSame(['#1b1b1d', '#d4a531'], $this->sorted(PaintedColors::printed(ModelPainter::twinOf($plain)->refresh())));
        $this->act()->postJson('/api/trophy/'.$one->uuid.'/base', ['figure_color' => 'green'])->assertStatus(422);
        // a piece of a series made from the silver trophy without a colour is in the colours of always
        [$piece] = $this->piece($one, 'series-token-'.uniqid(), ['name' => 'Karel Dvořák']);
        $this->assertArrayNotHasKey('figure_color', $piece->tool_params);
    }

    // ── the page ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_page_shows_the_row_with_a_placing_and_the_switch_of_colours(): void
    {
        app()->setLocale('cs');
        $html = $this->get('/tools/trophy')->assertOk()->getContent();
        foreach (['Jan Novák; kapitán; 1. místo', 'id="trophy-by-place"', 'id="trophy-place-side"', 'id="trophy-places"', 'id="trophy-legend"', 'Barvy podle umístění', 'colorWords'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        // the switch is on from the start
        $this->assertMatchesRegularExpression('/id="trophy-by-place"[^>]*checked/', $html);
        $this->get('/en/tools/trophy')->assertOk()->assertSee('Colours by placing');
        $this->get('/es/tools/trophy')->assertOk()->assertSee('Colores según el puesto');
    }
}
