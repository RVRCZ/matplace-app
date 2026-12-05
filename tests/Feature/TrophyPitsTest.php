<?php

namespace Tests\Feature;

use App\Engines\Repair\PythonTool;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The guard against small blind cavities in a trophy's figure (docs/AX.md §16, engines/python/pit_tool.py): the printed trophy F26-000240 had
 * a row of ragged square holes round its bowling ball, the finger holes the generator drilled into it. Real Python: the detector on a made
 * figure (blind holes, a hole through, a shallow dish, two parts that touch), and the ready-made bowling figure in both styles at the
 * default size.
 */
final class TrophyPitsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        Storage::fake('models');
        Storage::fake('farm');
        Storage::fake('local');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->dir = sys_get_temp_dir().'/mp_pits_'.uniqid();
        mkdir($this->dir, 0777, true);
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function pits(string ...$args): array
    {
        return app(PythonTool::class)->runScript('pit_tool.py', $args, 300);
    }

    /** @return array{0: int, 1: float} the triangles of a binary STL and its volume */
    private function solid(string $stl): array
    {
        $data = (string) file_get_contents($stl);
        $n = unpack('V', substr($data, 80, 4))[1];
        $volume = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $v = array_values(unpack('g9', substr($data, 84 + $i * 50 + 12, 36)));
            $volume += ($v[0] * ($v[4] * $v[8] - $v[5] * $v[7]) - $v[1] * ($v[3] * $v[8] - $v[5] * $v[6]) + $v[2] * ($v[3] * $v[7] - $v[4] * $v[6])) / 6;
        }

        return [$n, $volume];
    }

    private function trophy(string $figure, string $style): ModelFile
    {
        $r = $this->actingAs($this->user)->postJson('/api/trophy/make', ['figure' => $figure, 'pedestal' => 'square', 'pedestal_h' => 30, 'style' => $style, 'target_mm' => 120]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    public function test_blind_holes_are_found_and_closed_and_a_hole_through_a_dish_and_a_gap_stay(): void
    {
        // a ball of 48 mm on a stem: three blind holes of 4 mm, 9 mm deep; one hole right through; a dish 1 mm deep; a second ball that touches
        $made = $this->pits('sample', $this->dir.'/sample.stl');
        $this->assertTrue($made['ok']);
        $found = $this->pits('detect', $this->dir.'/sample.stl');
        $this->assertSame(3, $found['pits'], 'the three blind holes, and neither the hole through, the dish nor the gap between the balls');
        $this->assertEqualsWithDelta(9.0, $found['pit_depth_mm'], 1.5);
        foreach ($found['pits_at'] as $pit) {
            // each lies on the ball (centre 0, 0, 96; radius 24), at its mouth
            $this->assertEqualsWithDelta(24.0, sqrt($pit['at'][0] ** 2 + $pit['at'][1] ** 2 + ($pit['at'][2] - 96) ** 2), 5.0);
        }

        $closed = $this->pits('fill', $this->dir.'/sample.stl', $this->dir.'/filled.stl');
        $this->assertSame(3, $closed['pits_filled']);
        $this->assertArrayNotHasKey('pit_fill_error', $closed);
        $this->assertSame(0, $this->pits('detect', $this->dir.'/filled.stl')['pits']);
        // what was added is the three holes (3 x 113 mm3) and nothing else: the hole through (600 mm3) and the gap are as they were
        $grew = $this->solid($this->dir.'/filled.stl')[1] - $this->solid($this->dir.'/sample.stl')[1];
        $this->assertGreaterThan(280.0, $grew);
        $this->assertLessThan(420.0, $grew);
    }

    public function test_the_bowling_ball_of_a_trophy_is_whole_in_both_styles(): void
    {
        foreach (['lowpoly', 'smooth'] as $style) {
            $file = $this->trophy('bowling', $style);
            $p = $file->tool_params;
            $this->assertSame(4, $p['pits'], $style.': the finger holes, joined inside the ball into four');
            $this->assertGreaterThanOrEqual(4, $p['pits_filled'], $style);
            $this->assertSame(0, $p['pits_left'], $style);
            $this->assertArrayNotHasKey('pit_error', $p);
            $this->assertTrue($p['trophy']['pits_checked']);
            // the figure kept beside the trophy is the whole one, so is every trophy made from it later
            $source = Storage::disk('models')->path('files/'.$file->uuid.'/source.stl');
            $this->assertSame(0, $this->pits('detect', $source)['pits'], $style);
            if ($style === 'lowpoly') {
                // still the faceted figure of the asked size, not a finer one
                $this->assertArrayHasKey('lowpoly_faces', $p, (string) json_encode($p));
                $this->assertEqualsWithDelta(2500, $p['lowpoly_faces'], 2500 * 0.15);
                $this->assertArrayNotHasKey('lowpoly_error', $p);

                // another base: the guard does not look again
                $r = $this->actingAs($this->user)->postJson('/api/trophy/'.$file->uuid.'/base', ['pedestal' => 'round', 'pedestal_h' => 20])->assertCreated();
                $next = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
                $this->assertTrue($next->tool_params['trophy']['pits_checked']);
                $this->assertArrayNotHasKey('pits', $next->tool_params);
            }
        }
    }

    public function test_a_figure_without_pits_is_left_as_it_is_and_the_customers_own_model_is_not_looked_at(): void
    {
        $file = $this->trophy('ball', 'smooth');
        $this->assertSame(0, $file->tool_params['pits']);
        $this->assertSame(0, $file->tool_params['pits_filled']);
        $this->assertSame(0, $file->tool_params['pits_left']);
        // the figure kept beside it is the ready-made one, triangle for triangle (only moved and scaled)
        $this->assertSame($this->solid(resource_path('trophy/ball.stl'))[0], $this->solid(Storage::disk('models')->path('files/'.$file->uuid.'/source.stl'))[0]);

        // the customer's own model with blind holes: a hole in it may be meant
        $this->pits('sample', $this->dir.'/own.stl');
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($this->dir.'/own.stl', 'own.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $r = $this->actingAs($this->user)->postJson('/api/trophy/make', ['file' => $uuid, 'pedestal' => 'round', 'pedestal_h' => 0, 'style' => 'smooth', 'target_mm' => 150])->assertCreated();
        $own = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertArrayNotHasKey('pits', $own->tool_params);
        $this->assertSame(3, $this->pits('detect', Storage::disk('models')->path('files/'.$own->uuid.'/source.stl'))['pits']);
    }
}
