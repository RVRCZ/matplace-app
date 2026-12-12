<?php

namespace Tests\Feature;

use App\Domain\Generation\PhotoPrep;
use App\Domain\Maty\MatyKnowledge;
use App\Http\Controllers\Api\StepController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Legs without paws (Roman, 12 Dec 2026: a dog photographed in snow came out with two hind legs ending in thin stumps and
 * the page said nothing): the clean picture is asked to draw hidden paws, the finished figure is measured
 * (pet_kind.stumps), and the page, the photo guide and Maty say what to do.
 */
class PawCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_leg_without_a_paw_is_found_and_whole_paws_a_raised_paw_and_a_lying_body_are_left_alone(): void
    {
        $py = <<<'PY'
import json, sys
import numpy as np, trimesh
sys.path.insert(0, sys.argv[1])
import pet_kind

def animal(feet, body_z=30.0, lying=False):
    parts = [trimesh.creation.box(extents=[60, 22, 26], transform=trimesh.transformations.translation_matrix([0, 0, 3 if lying else body_z + 13]))]
    for (x, y), kind in zip([(-24, -8), (-24, 8), (24, -8), (24, 8)], feet):
        up = 8.0 if kind == 'raised' else 0.0
        leg = trimesh.creation.cylinder(radius=2.4, height=body_z - up + 2, sections=24)
        leg.apply_translation([x, y, up + (body_z - up + 2) / 2])
        parts.append(leg)
        if kind == 'stump':
            # the leg thins out towards its end, as the generator ends a leg whose paw the photo did not show
            leg = trimesh.boolean.difference([leg, trimesh.creation.annulus(r_min=1.4, r_max=4.0, height=4.0, sections=24).apply_translation([x, y, 2.0])], engine='manifold')
            parts[-1] = leg
        if kind in ('paw', 'raised'):
            paw = trimesh.creation.cylinder(radius=4.2, height=3.0, sections=24)
            paw.apply_translation([x + 1.5, y, up + 1.5])
            parts.append(paw)
    return trimesh.boolean.union(parts, engine='manifold')

print(json.dumps({
    'whole': len(pet_kind.stumps(animal(['paw'] * 4))),
    'two_stumps': len(pet_kind.stumps(animal(['stump', 'stump', 'paw', 'paw']))),
    'raised': len(pet_kind.stumps(animal(['paw', 'paw', 'paw', 'raised']))),
    'all_sticks': len(pet_kind.stumps(animal(['stump'] * 4))),
    'lying': len(pet_kind.stumps(animal(['stump', 'stump', 'paw', 'paw'], lying=True))),
}))
PY;
        $script = tempnam(sys_get_temp_dir(), 'paws').'.py';
        file_put_contents($script, $py);
        $run = new Process([config('engines.python.bin', 'python'), $script, base_path('engines/python')]);
        $run->setTimeout(120)->run();
        @unlink($script);
        if (! $run->isSuccessful()) {
            $this->markTestSkipped('Python with trimesh and manifold3d is not here: '.mb_substr($run->getErrorOutput(), -200));
        }
        $got = json_decode(trim($run->getOutput()), true);
        $this->assertSame(['whole' => 0, 'two_stumps' => 2, 'raised' => 0, 'all_sticks' => 0, 'lying' => 0], $got);
    }

    public function test_the_clean_picture_is_asked_to_draw_paws_the_ground_hid(): void
    {
        foreach ([['pet', ''], ['figure', ''], ['pet', 'all']] as [$kind, $subjects]) {
            $words = PhotoPrep::instruction($kind, $subjects);
            $this->assertStringContainsString('snow, grass', $words);
            $this->assertStringContainsString('no leg ends where the cover began', $words);
        }
    }

    public function test_the_page_the_guide_and_maty_say_it(): void
    {
        $this->assertContains('stumps', StepController::STEPS);
        $this->post('/api/step', ['tool' => 'pet', 'step' => 'stumps'])->assertNoContent();
        foreach (['cs', 'en', 'es'] as $locale) {
            foreach (['pet.howto.ground', 'pet.stumps'] as $key) {
                $this->assertNotSame($key, Lang::get($key, [], $locale), $key.' has no text in '.$locale);
            }
        }
        $page = (string) file_get_contents(resource_path('views/tools/pet.blade.php'));
        $this->assertStringContainsString("'stumps' => 'pet.stumps'", $page);
        $this->assertStringContainsString("['body', 'ground', 'angle'", $page);
        $this->assertStringContainsString("t('figure.stumps')", (string) file_get_contents(resource_path('js/calc/figure.ts')));
        $this->assertStringContainsString('id="figure-stumps"', $page);
        $this->assertStringContainsString('id="figure-stumps-short"', $page);
        $this->assertStringContainsString("'stumps.short' => 'pet.stumps.short'", $page);
        $this->assertNotSame('pet.stumps.short', __('pet.stumps.short'));
        $knows = (string) file_get_contents(app_path('Domain/Maty/MatyKnowledge.php'));
        $this->assertStringContainsString("'ground'", $knows);
        $this->assertStringContainsString("\$say('pet.stumps')", $knows);
        $this->assertTrue(class_exists(MatyKnowledge::class));
    }
}
