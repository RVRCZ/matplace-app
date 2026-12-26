<?php

namespace Tests\Feature;

use App\Domain\Generation\PhotoPrep;
use App\Engines\Generator\FakeGenerator;
use App\Engines\Repair\PythonTool;
use App\Models\GenerationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * "A boy or a girl?" above the name on the pet page (Roman, 14 Dec 2026: the generator made a male of the female Meggy,
 * request 579): a girl is drawn as a female in every picture the model is made of; a boy or nothing said changes nothing.
 */
class PetSexTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 20]);
        Storage::fake('models');
        Storage::fake('local');
        FakeGenerator::$restyled = [];
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'pet', 'reason' => ''])]]])]);
    }

    private function make(array $more = [])
    {
        return $this->post('/api/generate', ['image' => UploadedFile::fake()->image('meggy.jpg', 800, 600), 'kind' => 'pet', 'consent' => 1] + $more, ['Accept' => 'application/json']);
    }

    public function test_the_page_asks_a_boy_or_a_girl_above_the_name_in_three_languages(): void
    {
        $cs = $this->get('/tools/pet-figurine')->assertOk()->getContent();
        $this->assertStringContainsString('Je to kluk, nebo holka?', $cs);
        $this->assertStringContainsString('name="sex" value="female"', $cs);
        $this->assertLessThan(strpos($cs, 'name="pedestal_name"'), strpos($cs, 'name="sex"'));
        $this->get('/en/tools/pet-figurine')->assertOk()->assertSee('A boy or a girl?');
        $this->get('/es/tools/pet-figurine')->assertOk()->assertSee('¿Es macho o hembra?');
    }

    public function test_a_girl_is_drawn_as_a_female_and_a_boy_or_nothing_changes_nothing(): void
    {
        $words = PhotoPrep::instruction('pet', '', 'ears down', 'above', 'female');
        $this->assertStringContainsString(PhotoPrep::FEMALE, $words);
        // the customer's wish stays last
        $this->assertLessThan(strpos($words, 'ears down'), strpos($words, PhotoPrep::FEMALE));
        $this->assertStringContainsString(PhotoPrep::FEMALE, PhotoPrep::instruction('pet', '', '', '', 'female'));
        foreach ([PhotoPrep::instruction('pet', '', '', 'above', 'male'), PhotoPrep::instruction('pet', '', '', '', ''),
            PhotoPrep::instruction('pet', 'all', '', '', 'female'), PhotoPrep::instruction('figure', '', '', '', 'female')] as $plain) {
            $this->assertStringNotContainsString('female', $plain);
        }
        // no anatomical word: Tripo's image model refused one (GenerateModel::KEEP_SEX)
        $this->assertDoesNotMatchRegularExpression('/genital|penis|vulva|sheath|testic/i', PhotoPrep::FEMALE);
    }

    public function test_what_hangs_under_a_girls_belly_is_cut_off_standing_or_sitting_and_the_tail_legs_and_a_lying_body_stay(): void
    {
        $py = <<<'PY'
import json, sys
import numpy as np, trimesh
sys.path.insert(0, sys.argv[1])
import pet_kind

def animal(hanging=True, lying=False):
    body_z = 3.0 if lying else 30.0
    parts = [trimesh.creation.box(extents=[60, 22, 26], transform=trimesh.transformations.translation_matrix([0, 0, body_z + 13]))]
    # the head, high at the front end
    parts.append(trimesh.creation.box(extents=[16, 16, 18], transform=trimesh.transformations.translation_matrix([34, 0, body_z + 30])))
    if not lying:
        for x, y in [(-24, -8), (-24, 8), (24, -8), (24, 8)]:
            leg = trimesh.creation.cylinder(radius=3.0, height=body_z + 2, sections=24)
            leg.apply_translation([x, y, (body_z + 2) / 2])
            parts.append(leg)
    # a tail hanging from the rump behind the body
    tail = trimesh.creation.cylinder(radius=2.0, height=16, sections=16)
    tail.apply_translation([-31.5, 0, body_z + 16])
    parts.append(tail)
    if hanging:
        # what the generator hangs under the belly, just in front of the hind legs
        bit = trimesh.creation.cylinder(radius=2.6, height=9, sections=20)
        bit.apply_translation([-12, 0, body_z - 3.5])
        parts.append(bit)
    return trimesh.boolean.union(parts, engine='manifold')

def under(m, x0, x1, z1):
    v = m.vertices
    return int(((v[:, 0] > x0) & (v[:, 0] < x1) & (v[:, 2] < z1) & (np.abs(v[:, 1]) < 5)).sum())

# the coloured copy of the page, in other coordinates (Y up, smaller): it loses the same part
import os, tempfile
girl = animal()
to_mesh = trimesh.transformations.rotation_matrix(np.pi / 2, [1, 0, 0]) @ np.diag([100.0, 100.0, 100.0, 1.0])
shown = girl.subdivide().subdivide().subdivide()
shown.apply_transform(np.linalg.inv(to_mesh))
glb = os.path.join(tempfile.mkdtemp(), 'raw.glb')
shown.export(glb)
size = os.path.getsize(glb)
out, note = pet_kind.smooth_belly(girl, [glb], to_mesh)
look = trimesh.load(glb, force='mesh')
look.apply_transform(to_mesh)
same = os.path.getsize(glb) == size and len(look.faces) == len(shown.faces)

# a part that lies along the belly and never hangs free (requests 730 and 732)
rod = trimesh.creation.capsule(radius=2.6, height=12)
rod.apply_transform(trimesh.transformations.rotation_matrix(np.pi / 2, [0, 1, 0]))
rod.apply_translation([-14, 0, 29.0])
flat, flat_note = pet_kind.smooth_belly(trimesh.boolean.union([animal(hanging=False), rod], engine='manifold'))
smooth = pet_kind.smooth_belly(animal(hanging=False))[1]
lying = pet_kind.smooth_belly(animal(lying=True))[1]

# an animal that sits, its face to -Y (request 734): a small bit on the belly and a ball on the ground ahead of the rump
def ball(r, at, stretch=(1, 1, 1)):
    b = trimesh.creation.icosphere(subdivisions=4, radius=r)
    b.apply_scale(stretch)
    b.apply_translation(at)
    return b

def rod(a, b, r):
    return trimesh.creation.cylinder(radius=r, segment=[a, b], sections=24)

def sitting(male=False, tucked=False):
    parts = [ball(15, [0, 20, 15]), rod([0, 20, 14], [0, -14, 56], 11), ball(13, [0, -14, 56]), ball(11, [0, -24, 78]), rod([0, -14, 56], [0, -24, 78], 8)]
    parts += [rod([x, -20, 0], [x, -14, 52], 3.5) for x in (-9, 9)]
    parts += [rod([1.6 * x, 0, 3], [x, 20, 3], 3) for x in (-14, 14)]
    # the tail: away behind the rump, or drawn forward under the body
    parts.append(rod([0, 45, 2.5], [0, 25, 2.5], 2.5) if not tucked else rod([0, 38, 2.5], [0, 1, 2.5], 2.5))
    if male:
        parts += [rod([0, 1, 9], [0, 9, 18], 1.8), rod([0, 5, 3], [0, 12, 8], 2.8)]
    ground = trimesh.creation.box(bounds=[[-90, -90, -30], [90, 90, 0]])
    return trimesh.boolean.difference([trimesh.boolean.union(parts, engine='manifold'), ground], engine='manifold')

def ahead(m):
    # how far forward the figure reaches on its middle line, low (the rump itself begins at about 5)
    v = m.vertices
    return round(float(v[(v[:, 1] > -8) & (np.abs(v[:, 0]) < 3) & (v[:, 2] < 10), 1].min()), 1)

sat, sat_note = pet_kind.smooth_belly(sitting(male=True))
tail_in = sitting(tucked=True)
kept, kept_note = pet_kind.smooth_belly(tail_in)
print(json.dumps({
    'note': note.get('belly'), 'watertight': bool(out.is_watertight),
    'hanging_left': under(out, -16, -8, 28.5),
    'glb_left': under(look, -16, -8, 28.5), 'glb_same': bool(same), 'glb_error': note.get('belly_error'),
    'flat': flat_note.get('belly'), 'flat_left': under(flat, -21, -7, 28.2),
    'legs': int((out.vertices[:, 2] < 1).sum() > 0),
    'tail': under(out, -34, -29, 46),
    'share': note.get('belly_cut_share', 0),
    'sit': [sat_note.get('belly'), sat_note.get('belly_pose'), bool(sat.is_watertight)], 'sit_before': ahead(sitting(male=True)), 'sit_left': ahead(sat),
    'tail_behind': float(sat.bounds[1][1]), 'tail_pose': kept_note.get('belly_pose'), 'tail_under': [ahead(tail_in), ahead(kept), round(float(kept.volume / tail_in.volume), 3)],
    'again': pet_kind.smooth_belly(girl)[1] == {k: x for k, x in note.items() if k != 'belly_error'},
    'smooth': smooth.get('belly'), 'lying': lying.get('belly'),
}))
PY;
        $script = tempnam(sys_get_temp_dir(), 'belly').'.py';
        file_put_contents($script, $py);
        $run = new Process([config('engines.python.bin', 'python'), $script, base_path('engines/python')]);
        $run->setTimeout(240)->run();
        @unlink($script);
        // only a missing library skips the test: a script that breaks is a failure
        if (! $run->isSuccessful()) {
            $this->assertMatchesRegularExpression('/No module named \W(numpy|trimesh|scipy|manifold3d|skimage)/', $run->getErrorOutput());
            $this->markTestSkipped('Python with trimesh, scipy and manifold3d is not here: '.mb_substr($run->getErrorOutput(), -300));
        }
        $got = json_decode(trim($run->getOutput()), true);
        $this->assertSame(['cut', true, 0, 1], [$got['note'], $got['watertight'], $got['hanging_left'], $got['legs']], json_encode($got));
        $this->assertSame([0, true, null], [$got['glb_left'], $got['glb_same'], $got['glb_error']], 'the coloured copy: '.json_encode($got));
        $this->assertSame(['cut', 0], [$got['flat'], $got['flat_left']], 'a part lying along the belly: '.json_encode($got));
        $this->assertGreaterThan(0, $got['tail'], 'the tail stays');
        $this->assertLessThan(0.02, $got['share']);
        $this->assertSame(['smooth', 'not_standing'], [$got['smooth'], $got['lying']]);
        $this->assertSame(['cut', 'sitting', true], $got['sit'], 'a girl that sits: '.json_encode($got));
        $this->assertLessThan(1.5, $got['sit_before']);
        $this->assertGreaterThan(3.5, $got['sit_left'], 'a girl that sits: '.json_encode($got));
        $this->assertGreaterThan(44, $got['tail_behind'], 'the tail behind her stays');
        $this->assertSame('sitting', $got['tail_pose']);
        $this->assertLessThan(3, $got['tail_under'][0]);
        $this->assertSame($got['tail_under'][0], $got['tail_under'][1], 'a tail drawn under the body stays: '.json_encode($got));
        $this->assertGreaterThan(0.998, $got['tail_under'][2]);
        $this->assertTrue($got['again'], 'the same figure gives the same result');
    }

    public function test_the_answer_goes_with_the_request_into_the_picture_the_model_is_made_of(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
        // the cartoon is drawn by the generator's image model: the words it gets are seen here
        $this->make(['style' => 'cartoon', 'sex' => 'female'])->assertCreated()->assertJsonPath('generation.options.sex', 'female');
        $girl = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('female', $girl->description['sex']);
        $this->assertStringContainsString(PhotoPrep::FEMALE, (string) end(FakeGenerator::$restyled));
        // the finished model went through pet_kind.smooth_belly: what it did is kept with the request
        $this->assertArrayHasKey('belly', $girl->description);

        $this->make(['style' => 'cartoon', 'sex' => 'male'])->assertCreated();
        $boy = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('male', $boy->description['sex']);
        $this->assertArrayNotHasKey('belly', $boy->description);
        $this->assertStringNotContainsString(PhotoPrep::FEMALE, (string) end(FakeGenerator::$restyled));

        $this->make(['style' => 'cartoon'])->assertCreated();
        $this->assertArrayNotHasKey('sex', GenerationRequest::latest('id')->firstOrFail()->description);

        $this->make(['sex' => 'unicorn'])->assertStatus(422)->assertJsonValidationErrors('sex');
    }
}
