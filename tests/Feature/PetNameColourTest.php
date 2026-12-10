<?php

namespace Tests\Feature;

use App\Domain\Tools\ModelPainter;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Roman, 10 Dec 2026: the name on the front of a pet's plinth stayed graphite in the coloured preview, like the base, though
 * it prints in copper. The viewer gets the name's triangles and colour with the file (glb_name) and draws them at once.
 */
class PetNameColourTest extends TestCase
{
    use RefreshDatabase;

    private function file(array $params = []): ModelFile
    {
        $uuid = (string) Str::uuid();

        return ModelFile::create(['uuid' => $uuid, 'original_name' => 'pet.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => 1, 'sha256' => '',
            'storage_path' => 'files/'.$uuid.'/original.stl', 'origin' => 'generated', 'status' => ModelFile::STATUS_READY, 'tool_params' => $params ?: null]);
    }

    public function test_the_runs_of_a_part_are_found_in_the_order_of_the_triangles(): void
    {
        $this->assertSame([], ModelPainter::runsOf('', "\x02"));
        $this->assertSame([], ModelPainter::runsOf("\x00\x01\x01", "\x02"));
        $this->assertSame([[2, 4], [6, 7]], ModelPainter::runsOf("\x00\x01\x02\x02\x01\x00\x02", "\x02"));
        $this->assertSame([[0, 3]], ModelPainter::runsOf("\x02\x02\x02", "\x02"));
    }

    public function test_a_model_made_before_reads_its_name_once_from_its_painted_twin(): void
    {
        Storage::fake('models');
        // Honza (10 Dec 2026): copper figure, black base, copper name; the twin keeps a byte a triangle
        $twin = $this->file(['paint' => ['palette' => ['#B87333', '#1b1b1d', '#b87333'], 'auto' => true]]);
        $twin->update(['origin' => ModelPainter::KIND]);
        Storage::disk('models')->put('files/'.$twin->uuid.'/paint/states.bin', str_repeat("\x00", 10)."\x02\x02\x02".str_repeat("\x01", 5)."\x02");
        $src = $this->file(['auto_paint' => $twin->uuid]);

        $name = ModelPainter::nameOf($src);
        $this->assertSame(['hex' => '#b87333', 'runs' => [[10, 13], [18, 19]]], $name);
        // kept on the file: read once, not at every look of the page
        $this->assertSame($name, $src->refresh()->tool_params['auto_name']);
        Storage::disk('models')->delete('files/'.$twin->uuid.'/paint/states.bin');
        $this->assertSame($name, ModelPainter::nameOf($src->refresh()));

        // a twin without a name, or a name that printed with the figure (two colours): looked once, nothing to draw
        $plain = $this->file(['paint' => ['palette' => ['#b87333', '#1b1b1d'], 'auto' => true]]);
        Storage::disk('models')->put('files/'.$plain->uuid.'/paint/states.bin', "\x00\x00\x01");
        $none = $this->file(['auto_paint' => $plain->uuid]);
        $this->assertNull(ModelPainter::nameOf($none));
        $this->assertFalse($none->refresh()->tool_params['auto_name']);
        // a model that is not generated, or has no twin: nothing is looked for and nothing is written
        $upload = $this->file();
        $this->assertNull(ModelPainter::nameOf($upload));
        $this->assertNull($upload->refresh()->tool_params);
    }

    public function test_the_viewer_draws_the_name_over_the_graphite_base(): void
    {
        $viewer = (string) file_get_contents(resource_path('js/calc/viewer.ts'));
        $this->assertStringContainsString('holder.userData.name', $viewer);
        $this->assertStringContainsString('polygonOffset: true', $viewer);
        $this->assertStringContainsString('name: file.glb_name ?? null', (string) file_get_contents(resource_path('js/calc/tool_page.ts')));
    }
}
