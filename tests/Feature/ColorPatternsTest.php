<?php

namespace Tests\Feature;

use App\Domain\Farm\ColorPatterns;
use App\Domain\Farm\Palette;
use App\Domain\Tools\ModelPainter;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * Filaments of more colours than one (Roman, 3 Dec 2026; docs/AL.md §27): a colour is plain, a dual, a triple or a
 * rainbow and carries its real colours; the catalogue's patterned spools are marked by their codes at deploy; one dot
 * for every page (two halves, three sectors, a turn through the rainbow's own colours); the order page offers PLA Silk
 * as four groups; the admin's form refuses a wrong number of colours; a plain colour is drawn and sent as it always was.
 */
final class ColorPatternsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private FarmPrinter $s1;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Storage::fake('public');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        app()->setLocale('cs');
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->admin = User::factory()->create();
        $this->admin->setRole(User::ROLE_ADMIN, true);
        [$agent] = FarmAgent::issue('test agent');
        $this->s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $this->s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'bed_clear' => true]);
        FarmPrinter::where('key', '!=', 'kobra-s1-01')->update(['enabled' => false]);
    }

    private function silk(): FarmMaterial
    {
        return FarmMaterial::where('code', 'PLA')->where('finish', 'silk')->firstOrFail();
    }

    private function byCode(string $code): FarmColor
    {
        return FarmColor::where('code', $code)->firstOrFail();
    }

    private function load(int $slot, FarmColor $colour): FarmPrinterSlot
    {
        return tap($this->s1->slots()->where('slot', $slot)->firstOrFail())->update(['farm_color_id' => $colour->id, 'remaining_g' => 800, 'enabled' => true]);
    }

    private function state(FarmOrder $order, string $locale = 'cs'): array
    {
        return $this->actingAs($this->user)->getJson(($locale === 'cs' ? '' : '/'.$locale)."/farm/orders/{$order->token}/status")->assertOk()->json();
    }

    private function order(): FarmOrder
    {
        $path = sys_get_temp_dir().'/mp_patterns_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => ModelFile::where('uuid', $uuid)->firstOrFail()->uuid])->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    /** The patterned rows of production as they stood before the deploy: id is not kept, code, name and hex are. */
    private const PRODUCTION = [
        ['57_PLA_Silk_dualni_zlata_cervena_Silk_Gold', 'duální zlatá/červená', '#c8781e'],
        ['22_PLA_Silk_dual_purple_blue', 'fialová/modrá', '#5d4cb8'],
        ['26_PLA_Silk_DUAL_GOLD&Purple', 'zlatá/fialová', '#b48949'],
        ['26_PLA_Silk_DUAL_Gold&Red', 'zlatá/červená', '#d7883e'],
        ['PLA_Silk_PLA_Silk_Dual_Black_Purple', 'PLA Silk Dual černá/fialová', '#45008a'],
        ['PLA_Silk_PLA_Silk_Dual_Blue_Black', 'PLA Silk dual modrá/černá', '#00006a'],
        ['PLA_Silk_Dual_Silk_Blue_Red_Matolace', 'Dual Silk modrá/červená', '#5e30eb'],
        ['01_SILK_Green_Purple_Copper', 'zelená/fialová/měď', '#5d9474'],
        ['28_a_PLA_Silk_BLUE_PURPLE_ORANGE', 'modrá/fialová/oranžová', '#175ab4'],
        ['28_PLA_Silk_Triplet_Green_Purple_Copper', 'zelená/fialová/měď', '#5d9475'],
        ['29_PLA_Silka_Rainbow_Candy_Rainbow', 'duhová candy', '#88adb6'],
        ['29_PLA_Silk_Rainbow_Vibrant_Rainbow', 'duhová vibrant', '#a06080'],
        ['29_XX_PLA_SILK_RAINBOW_romantic_rainbow', 'duhová romantic', '#b080c0'],
        ['PLA_Silk_Rainbow_Fire_Red_Spectrum', 'Rainbow Fire Red', '#c04020'],
        ['PLA_Silk_Ocean_Melange_Rainbow_Spectrum', 'Ocean Melange Rainbow', '#2080a0'],
        ['17_PLA_LUMIOUS_RAINBOW', 'duhová', '#9b59b6'],
    ];

    public function test_the_fill_marks_the_catalogue_rows_by_code_and_touches_nothing_else(): void
    {
        // production before the deploy: every row plain, the names as the owner typed them
        DB::table('farm_printer_slots')->update(['farm_color_id' => null]);
        DB::table('farm_colors')->delete();
        $silk = $this->silk();
        foreach (self::PRODUCTION as [$code, $name, $hex]) {
            FarmColor::create(['farm_material_id' => $silk->id, 'code' => $code, 'name' => $name, 'name_en' => 'as it was', 'hex' => $hex, 'enabled' => true]);
        }
        $plain = FarmColor::create(['farm_material_id' => $silk->id, 'code' => 'PLA_Silk_Fire_Copper_Spectrum', 'name' => 'Fire copper', 'hex' => '#b0522d', 'enabled' => true]);
        $this->assertSame(count(self::PRODUCTION), count(ColorPatterns::CATALOGUE), 'every production row of the order is in the table');

        $done = ColorPatterns::fill();
        $this->assertEqualsCanonicalizing(array_column(self::PRODUCTION, 0), $done);

        // the black / blue dual the owner asked for is the row that was there: renamed, never doubled
        $blackBlue = $this->byCode('PLA_Silk_PLA_Silk_Dual_Blue_Black');
        $this->assertSame(['dual', ['#1b1b1d', '#1f5fbf'], 'černá/modrá', 'black / blue', '#1b1b1d'], [$blackBlue->pattern, $blackBlue->hexes, $blackBlue->name, $blackBlue->name_en, $blackBlue->hex]);
        $this->assertSame(1, FarmColor::where('name', 'černá/modrá')->count());
        $this->assertSame('černá/fialová', $this->byCode('PLA_Silk_PLA_Silk_Dual_Black_Purple')->name);
        $this->assertSame('modrá/červená', $this->byCode('PLA_Silk_Dual_Silk_Blue_Red_Matolace')->name);
        $goldRed = $this->byCode('57_PLA_Silk_dualni_zlata_cervena_Silk_Gold');
        $this->assertSame(['dual', ['#d4a531', '#d1232a'], 'zlatá/červená', 'gold / red'], [$goldRed->pattern, $goldRed->hexes, $goldRed->name, $goldRed->name_en]);
        $this->assertSame('#d4a531', $goldRed->hex, 'a dual shows its first colour where one colour is needed, not the muddy average');
        // a name that read well stays, with its English one
        $purpleBlue = $this->byCode('22_PLA_Silk_dual_purple_blue');
        $this->assertSame(['dual', ['#7b2d8e', '#1f5fbf'], 'fialová/modrá', 'as it was'], [$purpleBlue->pattern, $purpleBlue->hexes, $purpleBlue->name, $purpleBlue->name_en]);
        $triple = $this->byCode('28_a_PLA_Silk_BLUE_PURPLE_ORANGE');
        $this->assertSame(['triple', ['#1f5fbf', '#7b2d8e', '#f47a20'], '#1f5fbf'], [$triple->pattern, $triple->hexes, $triple->hex]);
        $this->assertSame(['triple', ['#2e9e4f', '#7b2d8e', '#b87333']], [$this->byCode('01_SILK_Green_Purple_Copper')->pattern, $this->byCode('28_PLA_Silk_Triplet_Green_Purple_Copper')->hexes]);
        // a rainbow carries its own colours and keeps the hex it had
        $candy = $this->byCode('29_PLA_Silka_Rainbow_Candy_Rainbow');
        $this->assertSame(['rainbow', 4, '#88adb6', 'duhová candy'], [$candy->pattern, count($candy->hexes), $candy->hex, $candy->name]);
        $this->assertSame(['rainbow', 'duhová Fire Red', 'Fire Red rainbow'], [$this->byCode('PLA_Silk_Rainbow_Fire_Red_Spectrum')->pattern, $this->byCode('PLA_Silk_Rainbow_Fire_Red_Spectrum')->name, $this->byCode('PLA_Silk_Rainbow_Fire_Red_Spectrum')->name_en]);
        $this->assertSame('rainbow', $this->byCode('17_PLA_LUMIOUS_RAINBOW')->pattern);
        foreach (FarmColor::whereIn('code', array_keys(ColorPatterns::CATALOGUE))->get() as $c) {
            $this->assertTrue($c->isPatterned(), $c->code.' carries the right number of valid colours');
        }
        // a plain silk of the brand "Spectrum" is no rainbow
        $this->assertSame(['solid', null, 'Fire copper', '#b0522d'], [$plain->fresh()->pattern, $plain->fresh()->hexes, $plain->fresh()->name, $plain->fresh()->hex]);

        // what the owner corrects in the admin stays: a second run changes nothing
        $candy->update(['hexes' => ['#ff0000', '#00ff00', '#0000ff']]);
        $this->assertSame([], ColorPatterns::fill());
        $this->assertSame(['#ff0000', '#00ff00', '#0000ff'], $candy->fresh()->hexes);

        // a database that knows none of the rows (a test, a fresh install): no error, nothing marked
        DB::table('farm_colors')->delete();
        $this->assertSame([], ColorPatterns::fill());
    }

    public function test_the_pattern_column_is_wide_enough_for_every_kind_and_the_seeder_brings_the_patterned_colours(): void
    {
        $src = (string) file_get_contents(database_path('migrations/2026_12_03_100000_farm_colors_pattern.php'));
        $this->assertSame(1, preg_match('/->string\(\'pattern\', (\d+)\)/', $src, $m));
        $this->assertSame(ColorPatterns::COLUMN_WIDTH, (int) $m[1]);
        foreach (ColorPatterns::KINDS as $kind) {
            $this->assertLessThanOrEqual((int) $m[1], strlen($kind));
        }
        $this->assertSame(array_keys(ColorPatterns::COUNTS), array_slice(ColorPatterns::KINDS, 1));

        // dev and tests: the seeded catalogue has its duals, triples and rainbows, and the black / blue dual once
        $this->assertSame(1, FarmColor::where('code', 'PLA_Silk_PLA_Silk_Dual_Blue_Black')->where('pattern', 'dual')->count());
        $this->assertSame('zlatá/červená', $this->byCode('57_PLA_Silk_dualni_zlata_cervena_Silk_Gold')->name);
        $this->assertSame(['dual' => 5, 'rainbow' => 4, 'triple' => 3], FarmColor::where('pattern', '!=', 'solid')->selectRaw('pattern, count(*) as n')->groupBy('pattern')->orderBy('pattern')->pluck('n', 'pattern')->map(fn ($n) => (int) $n)->all());
        $this->seed(FarmSeeder::class);
        $this->assertSame(1, FarmColor::where('code', 'PLA_Silk_PLA_Silk_Dual_Blue_Black')->count(), 'seeding again doubles nothing');
        $this->assertSame('PLA', $this->byCode('17_PLA_LUMIOUS_RAINBOW')->material->code);
        $this->assertSame('luminous', $this->byCode('17_PLA_LUMIOUS_RAINBOW')->material->finish);
    }

    public function test_the_dot_of_every_kind(): void
    {
        $dot = fn (?FarmColor $c, string $class = 'h-3 w-3 rounded-full border border-slate-300') => trim(Blade::render('<x-color-dot :color="$c" class="'.$class.'" />', ['c' => $c]));

        // a plain colour is exactly the span the pages always drew
        $red = $this->byCode('44_PLA_Silk_cervena_Silk_Red');
        $this->assertSame('<span class="h-3 w-3 rounded-full border border-slate-300" style="background: #d1232a"></span>', $dot($red));
        $this->assertSame('<span class="h-3 w-3 rounded-full border border-slate-300" style="background: #fff"></span>', $dot(null), 'an empty position');
        $this->assertSame('#d1232a', $red->dotCss());
        $this->assertSame([], $red->look());
        $this->assertSame('PLA Silk', $red->kindLabel());

        // a dual: two halves, a hard diagonal edge
        $dual = $this->byCode('26_PLA_Silk_DUAL_Gold&Red');
        $this->assertSame('linear-gradient(135deg, #d4a531 0 50%, #d1232a 50% 100%)', $dual->dotCss());
        $html = $dot($dual);
        $this->assertStringContainsString('style="background: linear-gradient(135deg, #d4a531 0 50%, #d1232a 50% 100%)"', $html);
        $this->assertStringContainsString('title="zlatá/červená · PLA Silk dvoubarevné"', $html);
        $this->assertStringContainsString('aria-label="zlatá/červená · PLA Silk dvoubarevné"', $html);
        $this->assertStringContainsString('role="img"', $html);
        $this->assertStringContainsString('border border-slate-300', $html, 'the thin border light colours need stays');

        // a triple: three sectors
        $triple = $this->byCode('28_a_PLA_Silk_BLUE_PURPLE_ORANGE');
        $this->assertSame('conic-gradient(#1f5fbf 0 120deg, #7b2d8e 120deg 240deg, #f47a20 240deg 360deg)', $triple->dotCss());
        $this->assertStringContainsString('PLA Silk tříbarevné', $dot($triple));

        // a rainbow: a smooth turn through its own colours, closed on the first
        $candy = $this->byCode('29_PLA_Silka_Rainbow_Candy_Rainbow');
        $this->assertSame('conic-gradient(#f7a8c8, #a5c8f2, #f8e58c, #a8e6c9, #f7a8c8)', $candy->dotCss());
        $vibrant = $this->byCode('29_PLA_Silk_Rainbow_Vibrant_Rainbow');
        $this->assertNotSame($candy->dotCss(), $vibrant->dotCss(), 'every rainbow has its own colours');
        $this->assertStringContainsString('title="duhová candy · PLA Silk duhové"', $dot($candy));
        $this->assertSame('PLA svítící duhové', $this->byCode('17_PLA_LUMIOUS_RAINBOW')->kindLabel(), 'any kind of plastic, not only silk');

        // a pattern without its colours is drawn plain rather than half
        $broken = new FarmColor(['hex' => '#123456', 'pattern' => 'dual', 'hexes' => ['#ffffff']]);
        $this->assertFalse($broken->isPatterned());
        $this->assertSame('#123456', $broken->dotCss());
        $this->assertSame('#ffffff', ColorPatterns::css('nonsense', 'rainbow', ['#fff', 'red', '#000000']));

        // the browser draws the same: the three shapes are written the same way in the script
        $ts = (string) file_get_contents(resource_path('js/calc/color_dot.ts'));
        foreach (['linear-gradient(135deg, ${list[0]} 0 50%, ${list[1]} 50% 100%)', 'conic-gradient(${list[0]} 0 120deg, ${list[1]} 120deg 240deg, ${list[2]} 240deg 360deg)', "conic-gradient(\${[...list, list[0]].join(', ')})"] as $shape) {
            $this->assertStringContainsString($shape, $ts);
        }
    }

    public function test_the_order_page_offers_silk_as_four_groups_in_three_languages(): void
    {
        $this->load(0, $plain = $this->byCode('55_PLA_Silk_cerna_Silk_Black'));
        $this->load(1, $dual = $this->byCode('PLA_Silk_PLA_Silk_Dual_Blue_Black'));
        $this->load(2, $triple = $this->byCode('28_a_PLA_Silk_BLUE_PURPLE_ORANGE'));
        $this->load(3, $rainbow = $this->byCode('29_PLA_Silk_Rainbow_Vibrant_Rainbow'));
        $order = $this->order();

        $want = [
            'cs' => ['PLA Silk', 'PLA Silk dvoubarevné', 'PLA Silk tříbarevné', 'PLA Silk duhové'],
            'en' => ['PLA Silk', 'PLA Silk two-colour', 'PLA Silk three-colour', 'PLA Silk rainbow'],
            'es' => ['PLA Silk', 'PLA Silk bicolor', 'PLA Silk tricolor', 'PLA Silk arcoíris'],
        ];
        foreach ($want as $locale => $kinds) {
            $state = $this->state($order, $locale);
            $this->assertTrue($state['choosing']);
            $by = collect($state['colors'])->keyBy('color_id');
            $this->assertSame($kinds, [$by[$plain->id]['kind'], $by[$dual->id]['kind'], $by[$triple->id]['kind'], $by[$rainbow->id]['kind']], $locale);
            $this->assertStringNotContainsString('farm.pattern', json_encode($state), 'no bare translation key');
            $this->assertStringNotContainsString('farm.finish', json_encode($state));
            // the dot's colours ride with the patterned ones only
            $this->assertSame(['dual', ['#1b1b1d', '#1f5fbf']], [$by[$dual->id]['pattern'], $by[$dual->id]['hexes']]);
            $this->assertSame('triple', $by[$triple->id]['pattern']);
            $this->assertSame(['rainbow', $rainbow->hexes], [$by[$rainbow->id]['pattern'], $by[$rainbow->id]['hexes']]);
            $this->assertSame('PLA Silk', $by[$dual->id]['family'], 'the group stands beside its kind of plastic');
            // a plain colour's entry is what it always was
            $this->assertArrayNotHasKey('pattern', $by[$plain->id]);
            $this->assertArrayNotHasKey('hexes', $by[$plain->id]);
            $this->assertArrayNotHasKey('family', $by[$plain->id]);
            $this->assertSame(mb_strtolower($by[$plain->id]['name']).'|silk', $by[$plain->id]['group']);
            $this->assertSame($plain->hex, $by[$plain->id]['hex']);
            $this->assertSame(mb_strtolower($by[$dual->id]['name']).'|silk|dual', $by[$dual->id]['group'], 'a dual never shares a tile with a plain colour of the same name');
            // one value for the preview stays with every colour
            $this->assertSame('#1b1b1d', $by[$dual->id]['hex']);
        }
        $this->assertSame('black / blue', collect($this->state($order, 'en')['colors'])->firstWhere('color_id', $dual->id)['name']);
    }

    public function test_the_admin_form_saves_a_pattern_and_refuses_a_wrong_number_of_colours(): void
    {
        $red = $this->byCode('44_PLA_Silk_cervena_Silk_Red');
        $form = fn (array $extra) => ['farm_material_id' => $red->farm_material_id, 'name' => $red->name, 'name_en' => $red->name_en, 'code' => $red->code, 'hex' => '#d1232a', 'enabled' => 1, 'in_stock' => 1] + $extra;
        $save = fn (array $extra) => $this->actingAs($this->admin)->from("/admin/farm/colors/{$red->id}")->post("/admin/farm/colors/{$red->id}", $form($extra));

        // a dual needs exactly 2 colours, a triple 3, a rainbow 3 to 8
        $save(['pattern' => 'dual', 'hexes' => ['#d1232a']])->assertSessionHasErrors(['hexes' => 'Dvoubarevná barva potřebuje přesně 2 barvy.']);
        $save(['pattern' => 'dual', 'hexes' => ['#d1232a', '#000000', '#ffffff']])->assertSessionHasErrors('hexes');
        $save(['pattern' => 'triple', 'hexes' => ['#d1232a', '#000000']])->assertSessionHasErrors(['hexes' => 'Tříbarevná barva potřebuje přesně 3 barvy.']);
        $save(['pattern' => 'rainbow', 'hexes' => ['#d1232a', '#000000']])->assertSessionHasErrors(['hexes' => 'Duhová barva potřebuje 3 až 8 barev.']);
        $save(['pattern' => 'rainbow', 'hexes' => array_fill(0, 9, '#d1232a')])->assertSessionHasErrors('hexes');
        $save(['pattern' => 'dual', 'hexes' => ['#d1232a', 'red']])->assertSessionHasErrors('hexes.1');
        $save(['pattern' => 'stripes', 'hexes' => ['#d1232a', '#000000']])->assertSessionHasErrors('pattern');
        $this->assertSame(['solid', null], [$red->fresh()->pattern, $red->fresh()->hexes], 'a refused form changes nothing');

        $save(['pattern' => 'dual', 'hexes' => ['#D1232A', '#000000']])->assertSessionHasNoErrors();
        $this->assertSame(['dual', ['#d1232a', '#000000'], '#d1232a'], [$red->fresh()->pattern, $red->fresh()->hexes, $red->fresh()->hex]);
        $save(['pattern' => 'rainbow', 'hexes' => ['#d1232a', '#f6c915', '#2e9e4f', '#1f6fd6', '#7b2d8e', '#000000', '#ffffff', '#888888']])->assertSessionHasNoErrors();
        $this->assertSame(['rainbow', 8], [$red->fresh()->pattern, count($red->fresh()->hexes)]);

        // a form without the field (the old row of "Materiály a barvy", an import) changes neither the pattern nor its colours
        $save([])->assertSessionHasNoErrors();
        $this->assertSame('rainbow', $red->fresh()->pattern);
        // back to plain: the colours go
        $save(['pattern' => 'solid', 'hexes' => ['#d1232a', '#000000']])->assertSessionHasNoErrors();
        $this->assertSame(['solid', null], [$red->fresh()->pattern, $red->fresh()->hexes]);

        // the pages: the form with the kind and the colour fields, the list with the new dots
        $dual = $this->byCode('26_PLA_Silk_DUAL_Gold&Red');
        $this->load(0, $dual);
        $page = $this->actingAs($this->admin)->get("/admin/farm/colors/{$dual->id}")->assertOk();
        $page->assertSee('name="pattern"', false)->assertSee('name="hexes[]" value="#d4a531"', false)->assertSee('name="hexes[]" value="#d1232a"', false)
            ->assertSee('data-pattern-preview style="background: linear-gradient(135deg, #d4a531 0 50%, #d1232a 50% 100%)"', false);
        $list = $this->actingAs($this->admin)->get('/admin/farm/materials')->assertOk();
        $list->assertSee('style="background: linear-gradient(135deg, #d4a531 0 50%, #d1232a 50% 100%)"', false)
            ->assertSee('conic-gradient(#f7a8c8, #a5c8f2, #f8e58c, #a8e6c9, #f7a8c8)', false);
        $this->actingAs($this->admin)->get("/admin/farm/printers/{$this->s1->id}/detail")->assertOk()
            ->assertSee('linear-gradient(135deg, #d4a531 0 50%, #d1232a 50% 100%)', false);
    }

    public function test_one_colour_stays_what_previews_and_matching_read(): void
    {
        $palette = app(Palette::class);
        $items = collect($palette->all())->keyBy('code');
        $dual = $items['26_PLA_Silk_DUAL_Gold&Red'];
        $this->assertSame(['#d4a531', 'dual', ['#d4a531', '#d1232a'], 'special'], [$dual['hex'], $dual['pattern'], $dual['hexes'], $dual['hue']]);
        $gold = $items['39_PLA_Silk_zlata_Silk_Gold'];
        $this->assertArrayNotHasKey('pattern', $gold);
        $this->assertNotSame('special', $gold['hue']);
        $this->assertSame('#d4a531', $palette->hex('26_PLA_Silk_DUAL_Gold&Red'), 'a design stored with the spool keeps one colour');

        // the spool nearest to a design's gold is the plain gold, never the dual that starts with the same gold
        $this->assertArrayNotHasKey('pattern', $items[$palette->nearest('#d4a531', false)]);
        $this->assertArrayNotHasKey('pattern', (array) $palette->nearestSpool('#d4a531'));
        // even a catalogue of silks alone takes the plain gold
        FarmColor::whereHas('material', fn ($m) => $m->where('finish', '!=', 'silk'))->update(['enabled' => false]);
        $this->assertSame('39_PLA_Silk_zlata_Silk_Gold', (new Palette)->nearest('#d4a531', false));

        // the painter's palette paints in single colours: a dual, a triple or a rainbow is not among its tiles
        $tiles = ModelPainter::tiles($palette);
        $names = array_column($tiles, 'name');
        $this->assertContains('zlatá', $names);
        $this->assertNotContains('zlatá/červená', $names);
        $this->assertNotContains('duhová candy', $names);
        $this->assertNotContains('černá/modrá', $names);
    }
}
