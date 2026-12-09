<?php

namespace Tests\Feature;

use App\Domain\Generation\ModelNormalizer;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Generator\FakeGenerator;
use App\Engines\Repair\PythonTool;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * A whole figure stands on its feet, not in its base (9 Dec 2026, a sitting puppy of the figure tool whose paws showed only
 * their tips: the seat of a bust's chest and its 3.5 % joint were used for whole figures too). docs/X.md §10.1.
 */
class FigureBaseOverlapTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 5]);
        Storage::fake('models');
        Storage::fake('local');
        $this->dir = sys_get_temp_dir().'/mp_feet_'.uniqid();
        File::ensureDirectoryExists($this->dir);
        // a tall body on four thin legs 45 mm long: the section of the body is four times that of the legs, as a puppy's rump to its paws
        MeshFixtures::pawedCylinderStl($this->dir.'/paws.stl');
    }

    protected function tearDown(): void
    {
        FakeGenerator::$stl = null;
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array{0: float, 1: array<string, mixed>} how deep the lowest point of the input stands under the top of the base, and the report */
    private function sunk(string $in, string $name, array $extras, string $opts = 'clean,pedestal,solid', float $target = 80.0): array
    {
        $out = $this->dir.'/'.$name.'.stl';
        $r = app(PythonTool::class)->run(['normalize', $in, $out, (string) $target, '0', $opts, json_encode($extras)]);
        $this->assertTrue((bool) ($r['ok'] ?? false), json_encode($r));
        $T = array_chunk(array_map('floatval', $r['to_out']), 4);
        $low = INF;
        foreach (self::vertices($in) as [$x, $y, $z]) {
            $low = min($low, $T[2][0] * $x + $T[2][1] * $y + $T[2][2] * $z + $T[2][3]);
        }

        return [(float) $r['base_top_z'] - $low, $r];
    }

    /** @return \Generator<array{0: float, 1: float, 2: float}> the vertices of a binary STL (the fixtures write binary ones) */
    private static function vertices(string $path): \Generator
    {
        $data = (string) file_get_contents($path);
        $n = unpack('V', substr($data, 80, 4))[1];
        for ($i = 0; $i < $n; $i++) {
            $t = array_values(unpack('g9', substr($data, 84 + $i * 50 + 12, 36)));
            yield [$t[0], $t[1], $t[2]];
            yield [$t[3], $t[4], $t[5]];
            yield [$t[6], $t[7], $t[8]];
        }
    }

    public function test_a_whole_figure_stands_on_its_feet_and_a_bust_keeps_its_deep_joint(): void
    {
        $check = app(MeshRepair::class);
        $in = $this->dir.'/paws.stl';
        foreach (['round', 'hexagon', 'square', 'plaque', 'oval'] as $kind) {
            [$sunk, $r] = $this->sunk($in, 'feet_'.$kind, ['pedestal' => $kind, 'seat' => 'feet', 'tidy' => true]);
            $this->assertSame($kind, $r['pedestal'], $kind);
            $this->assertSame('feet', $r['seat'] ?? null, $kind);
            // the joint of the pet's paws: 1.5 % of the size, a millimetre at least (1.2 mm at 80 mm), never the bust's 3.5 % (2.8 mm)
            $this->assertLessThanOrEqual(max(1.0, 0.015 * 80) + 0.05, (float) $r['overlap_mm'], $kind);
            $this->assertEqualsWithDelta((float) $r['overlap_mm'], $sunk, 0.1, $kind.': the feet stand in the base only by the joint');
            $this->assertGreaterThan(20.0, (float) $r['contact_mm2'], $kind.': four legs of 6 x 6 mm join it');
            $solid = $check->check($this->dir.'/feet_'.$kind.'.stl');
            $this->assertTrue($solid->watertight, $kind);
            $this->assertSame(1, $solid->shells, $kind);
        }

        // without the word (what a whole figure got until 9 Dec 2026): the seat of a chest, the legs went into the base
        [$before] = $this->sunk($in, 'chest_seat', ['pedestal' => 'hexagon', 'tidy' => true]);
        $this->assertGreaterThan(20.0, $before);

        // a bust's own style ignores the word: its chest is cut and joined as before, deep
        MeshFixtures::tornBustStl($this->dir.'/bust.stl');
        [$classic, $a] = $this->sunk($this->dir.'/bust.stl', 'bust_feet', ['pedestal' => 'socle', 'seat' => 'feet']);
        [$same, $b] = $this->sunk($this->dir.'/bust.stl', 'bust_plain', ['pedestal' => 'socle']);
        $this->assertSame('socle', $a['pedestal']);
        $this->assertArrayNotHasKey('seat', $a);
        $this->assertEqualsWithDelta($same, $classic, 0.001);
        $this->assertSame(sha1_file($this->dir.'/bust_plain.stl'), sha1_file($this->dir.'/bust_feet.stl'));
        // the plain round base under a bust (no word, as GenerateModel sends it): at least the 3.5 % joint
        [$round] = $this->sunk($this->dir.'/bust.stl', 'bust_round', ['pedestal' => 'round']);
        $this->assertGreaterThanOrEqual(0.035 * 80 - 0.05, $round);
    }

    public function test_a_single_toe_on_the_ground_is_joined_deeper_but_never_like_a_bust(): void
    {
        // a cone standing on its tip under a block: at the pet's 1.2 mm its section is a fraction of a square millimetre
        $fh = fopen($this->dir.'/tip.stl', 'wb');
        $tris = [];
        $n = 48;
        for ($i = 0; $i < $n; $i++) {
            $a = 2 * M_PI * $i / $n;
            $b = 2 * M_PI * ($i + 1) / $n;
            $tris[] = [[0, 0, 0], [12 * cos($b), 12 * sin($b), 30], [12 * cos($a), 12 * sin($a), 30]];
            $tris[] = [[0, 0, 30], [12 * cos($a), 12 * sin($a), 30], [12 * cos($b), 12 * sin($b), 30]];
        }
        fwrite($fh, str_pad('tip', 80, ' ').pack('V', count($tris)));
        foreach ($tris as [$p, $q, $s]) {
            fwrite($fh, pack('f3', 0, 0, 0).pack('f3', ...$p).pack('f3', ...$q).pack('f3', ...$s).pack('v', 0));
        }
        fclose($fh);
        [$sunk, $r] = $this->sunk($this->dir.'/tip.stl', 'tip', ['pedestal' => 'round', 'seat' => 'feet']);
        $this->assertGreaterThan(1.3, (float) $r['overlap_mm'], 'deeper than the pet joint: the tip alone would hold nothing');
        $this->assertLessThanOrEqual(max(2.0, 0.035 * 80) + 0.05, $sunk, 'never deeper than the bust joint');
    }

    public function test_the_oval_base_follows_the_feet_along_the_wider_side_and_holds_the_figure(): void
    {
        $check = app(MeshRepair::class);
        // a long animal: the body along Y on two pairs of legs far apart (the table of the pet tests, 80 x 40 mm, legs 26 mm)
        MeshFixtures::tableStl($this->dir.'/long.stl', 4.0);
        $out = $this->dir.'/oval.stl';
        $n = app(ModelNormalizer::class);
        $n->toPrintableStl($this->dir.'/long.stl', $out, 80, false, ['clean', 'pedestal', 'solid'], ['pedestal' => 'oval', 'seat' => 'feet']);
        $rep = $n->report;
        $this->assertSame('oval', $rep['pedestal']);
        [$w, $d] = array_map('floatval', $rep['oval_mm']);
        $this->assertGreaterThan(1.19 * $d, $w, 'the long axis along the long side (X here)');
        $solid = $check->check($out);
        $this->assertTrue($solid->watertight);
        $this->assertSame(1, $solid->shells);
        // the stability rule (docs/X.md): the shorter side of the base at least 35 % of the figure's height
        $figureH = $solid->bbox->z - (float) $rep['pedestal_h_mm'];
        $this->assertGreaterThanOrEqual(0.35 * $figureH - 0.1, $d);
        $this->assertGreaterThanOrEqual($w - 0.5, $solid->bbox->x, 'the oval is the widest thing');
    }

    public function test_the_figure_tool_sends_the_seat_and_offers_the_oval_and_a_bust_does_not_get_it(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'animal', 'reason' => ''])]]])]);
        foreach (['' => 'Oválný', '/en' => 'Oval', '/es' => 'Ovalado'] as $prefix => $label) {
            $this->get($prefix.'/tools/figure')->assertOk()->assertSee('value="oval"', false)->assertSee($label);
        }
        FakeGenerator::$stl = $this->dir.'/paws.stl';
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('dog.jpg', 600, 600), 'kind' => 'figure', 'consent' => 1, 'pedestal' => 'oval', 'target_mm' => 110], ['Accept' => 'application/json'])->assertCreated();
        $req = GenerationRequest::firstOrFail();
        $this->assertSame('oval', $req->description['pedestal']);
        $this->assertLessThanOrEqual(0.015 * 110 + 0.05, (float) $req->description['overlap_mm'], json_encode($req->description));
        $file = ModelFile::findOrFail($req->result_model_file_id);

        // "Změnit jen podstavec a jméno": the figure keeps standing on its feet on the new base
        $new = $this->postJson('/api/files/'.$file->uuid.'/pedestal', ['type' => 'hexagon'])->assertCreated()->assertJsonPath('file.generation.pedestal.type', 'hexagon');
        $changed = ModelFile::where('uuid', $new->json('file.uuid'))->firstOrFail();
        $this->assertLessThanOrEqual(0.015 * 110 + 0.05, (float) $changed->tool_params['overlap_mm']);
        $this->postJson('/api/files/'.$changed->uuid.'/pedestal', ['type' => 'oval'])->assertCreated()->assertJsonPath('file.generation.pedestal.type', 'oval');

        // a bust: no feet seat, its joint stays the chest's
        FakeGenerator::$stl = null;
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'bust', 'consent' => 1, 'pedestal' => 'round'], ['Accept' => 'application/json'])->assertCreated();
        $bust = GenerationRequest::where('description->kind', 'bust')->firstOrFail();
        $this->assertArrayNotHasKey('overlap_mm', $bust->description);
    }
}
