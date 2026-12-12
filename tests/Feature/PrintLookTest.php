<?php

namespace Tests\Feature;

use App\Domain\Farm\Palette;
use App\Domain\Maty\MatyKnowledge;
use App\Domain\Tools\ModelPainter;
use App\Jobs\PaintModel;
use App\Models\FarmColor;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Roman, 12 Dec 2026: the page of a statuette showed the dog in the photo's colours and the order a copper statuette,
 * and the visitors left there. Under the preview the statuette can be seen as we print it, in filament colours, and
 * the figure's colour picked with a dot; the model then goes to the order with a twin in that colour.
 */
class PrintLookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Queue::fake();
    }

    private function file(array $params = [], string $origin = 'generated'): ModelFile
    {
        $uuid = (string) Str::uuid();

        return ModelFile::create(['uuid' => $uuid, 'original_name' => 'pet.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => 1, 'sha256' => '',
            'storage_path' => 'files/'.$uuid.'/original.stl', 'stl_path' => 'files/'.$uuid.'/model.stl', 'origin' => $origin, 'status' => ModelFile::STATUS_READY, 'tool_params' => $params ?: null]);
    }

    /** A generated model with its painted twin of that palette: [the model, the twin]. */
    private function statue(array $palette): array
    {
        $twin = $this->file(['paint' => ['v' => 1, 'triangles' => 6, 'palette' => $palette, 'heights' => [], 'auto' => true, 'report' => ['triangles' => 6]]], ModelPainter::KIND);
        Storage::disk('models')->put('files/'.$twin->uuid.'/paint/states.bin', "\x00\x00\x01\x01\x02\x02");
        $src = $this->file(['auto_paint' => $twin->uuid, 'auto_name' => ['hex' => $palette[2] ?? $palette[0], 'runs' => [[4, 6]]]]);
        $twin->update(['origin_ref' => $src->uuid]);

        return [$src, $twin];
    }

    public function test_the_page_gets_the_colours_the_statuette_prints_in(): void
    {
        [$src] = $this->statue(['#b87333', '#1b1b1d', '#b87333']);
        $this->assertSame(['figure' => '#b87333', 'base' => '#1b1b1d', 'name' => '#b87333'], ModelPainter::lookOf($src));
        $this->getJson('/api/files/'.$src->uuid)->assertOk()->assertJsonPath('file.print_look.figure', '#b87333')->assertJsonPath('file.print_look.base', '#1b1b1d');
        // a model without a twin has no print look: the page shows no switch
        $plain = $this->file();
        $this->assertNull(ModelPainter::lookOf($plain));
        $this->getJson('/api/files/'.$plain->uuid)->assertOk()->assertJsonPath('file.print_look', null);
    }

    public function test_another_colour_makes_a_twin_of_the_same_parts_and_the_model_prints_with_it(): void
    {
        // a pet: the name prints in the figure's colour and follows it
        [$src, $twin] = $this->statue(['#b87333', '#1b1b1d', '#b87333']);
        $new = app(ModelPainter::class)->recolour($src, '#D4A531');
        $this->assertNotNull($new);
        $this->assertNotSame($twin->id, $new->id);
        $this->assertSame(['#d4a531', '#1b1b1d', '#d4a531'], $new->tool_params['paint']['palette']);
        $this->assertTrue($new->tool_params['paint']['auto']);
        $this->assertArrayNotHasKey('report', $new->tool_params['paint']);
        $this->assertSame([ModelPainter::KIND, $src->uuid, ModelFile::STATUS_UPLOADED], [$new->origin, $new->origin_ref, $new->status]);
        $this->assertSame("\x00\x00\x01\x01\x02\x02", Storage::disk('models')->get('files/'.$new->uuid.'/paint/states.bin'));
        Queue::assertPushed(PaintModel::class, fn (PaintModel $j) => $j->modelFileId === $new->id);
        $src->refresh();
        $this->assertSame($new->uuid, $src->tool_params['auto_paint']);
        $this->assertSame('#d4a531', $src->tool_params['auto_name']['hex']);
        $this->assertSame('#d4a531', ModelPainter::lookOf($src)['figure']);

        // the same colour again, and back to the first one: the twins made before are taken, nothing new is painted
        $this->assertSame($new->id, app(ModelPainter::class)->recolour($src->refresh(), '#d4a531')->id);
        $this->assertSame($twin->id, app(ModelPainter::class)->recolour($src->refresh(), '#b87333')->id);
        $this->assertSame($twin->uuid, $src->refresh()->tool_params['auto_paint']);
        Queue::assertPushed(PaintModel::class, 1);

        // a bust: the name has its own colour (gold) and keeps it
        [$bust] = $this->statue(['#f4f4f2', '#1b1b1d', '#d4a531']);
        $silver = app(ModelPainter::class)->recolour($bust, '#c0c0c0');
        $this->assertSame(['#c0c0c0', '#1b1b1d', '#d4a531'], $silver->tool_params['paint']['palette']);
        $this->assertSame('#d4a531', $bust->refresh()->tool_params['auto_name']['hex']);

        // no twin to take the parts from, or no colour: nothing
        $this->assertNull(app(ModelPainter::class)->recolour($this->file(), '#c0c0c0'));
        $this->assertNull(app(ModelPainter::class)->recolour($bust, 'silver'));
    }

    public function test_the_dots_offer_loaded_colours_and_the_page_asks_for_one_of_them(): void
    {
        $this->seed(FarmSeeder::class);
        [$src, $twin] = $this->statue(['#b87333', '#1b1b1d', '#b87333']);
        // a dot is a colour on a machine that holds the base's black too (Roman, 12 Dec 2026): without black there, no dot
        $many = FarmPrinterSlot::with(['printer', 'color'])->where('enabled', true)->whereNotNull('farm_color_id')->get()
            ->filter(fn ($s) => $s->printer->colorLimit() >= 2 && $s->mayOffer() && $s->color && Palette::distance((string) $s->color->hex, '#1b1b1d') > 20);
        $this->assertNotEmpty($many, 'the seeded farm has a machine of two colours');
        $onMachine = fn ($printerId) => FarmPrinterSlot::with('color')->where('farm_printer_id', $printerId)->get();
        foreach ($many->pluck('farm_printer_id')->unique() as $pid) {
            foreach ($onMachine($pid)->filter(fn ($s) => $s->color && Palette::distance((string) $s->color->hex, '#1b1b1d') <= 20) as $dark) {
                $dark->update(['enabled' => false]);
            }
        }
        $lone = $many->first();
        $this->assertNotContains($lone->farm_color_id, array_column(ModelPainter::figureColours('#1b1b1d'), 'id'), 'a machine without black: its colour is no dot');
        $black = FarmColor::where('hex', '#1b1b1d')->first() ?? tap($lone->color->replicate(), fn ($c) => $c->fill(['hex' => '#1b1b1d', 'name' => 'černá zkušební'])->save());
        $other = $onMachine($lone->farm_printer_id)->first(fn ($s) => $s->id !== $lone->id);
        $this->assertNotNull($other, 'the machine has a second position');
        $other->update(['farm_color_id' => $black->id, 'enabled' => true, 'remaining_g' => 800]);
        $offered = ModelPainter::figureColours('#1b1b1d');
        $this->assertContains($lone->farm_color_id, array_column($offered, 'id'), 'with black beside it the colour is a dot');
        foreach ($offered as $c) {
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $c['hex']);
            $this->assertGreaterThan(8, Palette::distance($c['hex'], '#1b1b1d'), 'the base keeps its colour: black is no dot');
        }
        // the page asks without a model: the same dots, black left out, and one dot per shade
        $this->assertSame($offered, ModelPainter::figureColours());
        foreach ($offered as $i => $c) {
            foreach (array_slice($offered, $i + 1) as $d) {
                $this->assertGreaterThanOrEqual(6, Palette::distance($c['hex'], $d['hex']), 'two dots of one shade: '.$c['name'].' / '.$d['name']);
            }
        }
        // a colour nobody offered is refused, the model keeps its twin
        $this->postJson('/api/files/'.$src->uuid.'/print-colour', ['color' => 999999])->assertStatus(422)->assertJsonPath('error', 'colour_unavailable');
        $this->assertSame($twin->uuid, $src->refresh()->tool_params['auto_paint']);
        // a file that is no statuette with a twin has no such address
        $this->postJson('/api/files/'.$this->file()->uuid.'/print-colour', ['color' => 1])->assertNotFound();
        if ($offered === []) {
            $this->markTestIncomplete('The seeded farm offers no colour on a machine of two colours: the accepted colour is not tried.');
        }
        $pick = collect($offered)->first(fn ($c) => $c['hex'] !== '#b87333');
        $r = $this->postJson('/api/files/'.$src->uuid.'/print-colour', ['color' => $pick['id']])->assertOk();
        $r->assertJsonPath('print_look.figure', $pick['hex'])->assertJsonPath('print_look.base', '#1b1b1d');
        $this->assertSame($src->refresh()->tool_params['auto_paint'], $r->json('print_uuid'));
        $this->assertNotSame($twin->uuid, $r->json('print_uuid'));
    }

    public function test_the_page_carries_the_switch_and_its_steps_are_recorded(): void
    {
        foreach (['look_photo', 'look_print', 'look_color', 'o_part_color', 'o_by_parts'] as $step) {
            $this->post('/api/step', ['tool' => 'pet', 'step' => $step, 'what' => 'c12'])->assertNoContent();
        }
        foreach (['tools/pet.blade.php', 'tools/figure.blade.php'] as $view) {
            $this->assertStringContainsString("@include('tools._print_look'", (string) file_get_contents(resource_path('views/'.$view)));
        }
        $look = (string) file_get_contents(resource_path('js/calc/print_look.ts'));
        foreach (["step('look_photo')", "step('look_print')", "step('look_color'", 'stage.beforeLeave', 'setPrintLook'] as $needle) {
            $this->assertStringContainsString($needle, $look);
        }
        $farm = (string) file_get_contents(resource_path('js/calc/farm.ts'));
        $this->assertStringContainsString("step('o_part_color', part)", $farm);
        $this->assertStringContainsString("step('o_by_parts'", $farm);
    }

    public function test_maty_knows_the_switch_and_the_dots(): void
    {
        $text = app(MatyKnowledge::class)->text('cs', 'CZK');
        $this->assertStringContainsString('Jak ji vytiskneme', $text);
        $this->assertStringContainsString('Barvy z fotky', $text);
        $this->assertStringContainsString('colour dots', $text);
    }
}
