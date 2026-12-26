<?php

namespace Tests\Feature;

use App\Domain\Files\PaintedColors;
use App\Domain\Tools\ParametricGenerator;
use App\Engines\Mesh\StlFile;
use App\Engines\Repair\PythonTool;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\PreviewMeta;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The key ring with a logo and a QR code (26 Dec 2026, Roman's own key ring as the model): the code is flush in the first
 * layers of the back, flat on the bed; the logo's colours stand one on another on the front, one filament a layer.
 */
class QrKeychainTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://stopano.com/go';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('The parametric tools need Python with manifold3d and segno.');
        }
    }

    private function preview(array $params, string $part = 'all')
    {
        return $this->postJson('/api/tools/param/preview', ['kind' => 'qr_keychain', 'params' => $params + ['url' => self::LINK], 'part' => $part, 'pieces' => $part === 'all']);
    }

    private function meta(array $params): array
    {
        return PreviewMeta::whole($this->preview($params)->assertOk()->headers->get('X-Model-Meta'));
    }

    /** What a phone reads on the back: the `qr` part as it lies on the bed, seen from below. Null without a reader. */
    private function readBack(array $params, bool $ground): ?string
    {
        $data = $this->preview($params, 'qr')->assertOk()->baseResponse->getFile()->getContent();
        $tris = [];
        for ($i = 0, $n = unpack('V', $data, 80)[1]; $i < $n; $i++) {
            $t = array_values(unpack('g9', $data, 84 + 50 * $i + 12));
            if (max($t[2], $t[5], $t[8]) < 0.01) {
                $tris[] = $t;
            }
        }
        $this->assertNotEmpty($tris, 'the code lies on the bed');
        $side = max(array_map(fn ($t) => max($t[0], $t[3], $t[6]), $tris));
        $px = 14;
        $img = imagecreatetruecolor((int) ceil($side * $px), (int) ceil($side * $px));
        [$dark, $light] = [imagecolorallocate($img, 10, 60, 50), imagecolorallocate($img, 255, 255, 255)];
        imagefill($img, 0, 0, $ground ? $dark : $light);
        foreach ($tris as $t) {
            $points = [];
            foreach ([0, 3, 6] as $k) {
                array_push($points, (int) round(($side - $t[$k]) * $px), (int) round(($side - $t[$k + 1]) * $px));      // from below: left and right change places
            }
            imagefilledpolygon($img, $points, $ground ? $light : $dark);
        }
        $png = sys_get_temp_dir().'/qrk-'.bin2hex(random_bytes(4)).'.png';
        imagepng($img, $png);
        $r = app(PythonTool::class)->runScript('qr_decode.py', [$png]);
        @unlink($png);
        if (empty($r['ok']) && str_contains((string) ($r['error'] ?? ''), 'cv2')) {
            return null;
        }

        return (string) ($r['text'] ?? json_encode($r));
    }

    public function test_the_code_is_flush_in_the_back_and_the_logos_colours_stand_one_on_another(): void
    {
        $m = $this->meta(['artwork' => 'lib:colour/matplace', 'part_colors' => ['body' => '#06483f']]);
        $n = $m['notes'];
        $z = array_map(fn ($p) => [round($p['bbox'][2], 2), round($p['bbox'][5], 2)], array_column($m['parts'], null, 'name'));
        $this->assertSame([0.0, 2.6], array_map('floatval', $z['body']));
        $this->assertSame([0.0, 0.6], array_map('floatval', $z['qr']));
        $colours = array_values(array_filter($n['colors'], fn ($c) => str_starts_with($c['part'], 'color_')));
        $this->assertGreaterThanOrEqual(2, count($colours));
        foreach ($colours as $i => $c) {
            $this->assertEqualsWithDelta([2.6 + 0.6 * $i, 3.2 + 0.6 * $i], $z[$c['part']], 0.001, 'one filament a layer above the code');
        }
        $this->assertTrue($n['one_plate_required']);
        $this->assertTrue($n['qr']['ground'], 'a dark plate: the second colour is the light ground, the modules are the plate');
        $this->assertGreaterThan(4.5, $n['qr']['contrast']);
        $this->assertSame([], $n['warnings']);

        // what the page opens with fits the farm's machines: the code takes a colour of the logo, four filaments in all
        $start = $this->meta(ParametricGenerator::presets('qr_keychain')['matplace'])['notes'];
        $this->assertSame([4, []], [$start['filaments'], $start['warnings']]);
        $this->assertContains($start['qr']['hex'], array_column($start['colors'], 'hex'));
    }

    public function test_the_eyelet_gets_a_ring_in_a_colour_of_the_logo(): void
    {
        $logo = ParametricGenerator::presets('qr_keychain')['matplace'];
        $plain = $this->meta($logo);
        $ring = $this->meta(['eye_ring' => '2'] + $logo);
        // the ring lies on the plate and on every lower colour: more plastic, no filament and no height more
        $this->assertGreaterThan($plain['volume_mm3'] + 10, $ring['volume_mm3']);
        $this->assertSame([$plain['notes']['filaments'], $plain['notes']['outer'], []], [$ring['notes']['filaments'], $ring['notes']['outer'], $ring['notes']['warnings']]);
        // a colour the logo does not have falls back to its biggest one, a name has one colour
        $this->assertGreaterThan($plain['volume_mm3'] + 5, $this->meta(['eye_ring' => '4'] + $logo)['volume_mm3']);
        $this->meta(['line1' => 'Jana', 'eye_ring' => '1', 'eye_wall' => 1.5]);
        $this->preview(['line1' => 'Jana', 'eye_ring' => '9'])->assertStatus(422);
    }

    public function test_a_phone_reads_the_back_of_a_dark_and_of_a_light_key_ring(): void
    {
        $dark = ['artwork' => 'lib:colour/matplace', 'part_colors' => ['body' => '#06483f', 'qr' => '#ffffff']];
        $read = $this->readBack($dark, true);
        if ($read === null) {
            $this->markTestSkipped('No QR reader (cv2) here.');
        }
        $this->assertSame(self::LINK, $read);
        $light = ['line1' => 'Jana', 'body' => 'square', 'part_colors' => ['body' => '#f4f4f0', 'color_1' => '#1830c0', 'qr' => '#111111']];
        $this->assertFalse($this->meta($light)['notes']['qr']['ground']);
        $this->assertSame(self::LINK, $this->readBack($light, false));
        $this->assertSame('Ztracené klíče: 123', $this->readBack(['content' => 'text', 'text' => 'Ztracené klíče: 123'] + $dark, true));
    }

    public function test_a_long_link_says_how_wide_the_key_ring_would_have_to_be_and_close_colours_are_warned_of(): void
    {
        $long = 'https://example.com/'.str_repeat('a', 40);
        $error = $this->preview(['line1' => 'A', 'width' => 36, 'url' => $long])->assertStatus(422)->json('errors')['params.url'][0];
        preg_match('/(\d+) mm/', $error, $mm);
        $this->preview(['line1' => 'A', 'width' => (int) $mm[1], 'url' => $long])->assertOk();
        $this->assertStringContainsString('příliš dlouhý', $this->preview(['line1' => 'A', 'content' => 'text', 'text' => str_repeat('ě', 280)])->assertStatus(422)->json('errors')['params.text'][0]);
        $this->preview(['line1' => 'A', 'url' => 'no link'])->assertStatus(422);
        $this->preview([])->assertStatus(422);        // neither a logo nor a text
        $this->assertContains('qr_low_contrast', $this->meta(['line1' => 'A', 'part_colors' => ['body' => '#808080', 'qr' => '#8c8c8c']])['notes']['warnings']);
        $this->expectException(ValidationException::class);
        ParametricGenerator::qrPayload(['content' => 'web', 'url' => $long], 32.8, 3.2);
    }

    public function test_the_design_downloads_with_a_filament_per_part_and_the_page_says_it_in_three_languages(): void
    {
        $uuid = $this->postJson('/api/tools/param', ['kind' => 'qr_keychain', 'params' => ['line1' => 'Jana', 'url' => self::LINK, 'part_colors' => ['body' => '#06483f', 'color_1' => '#d2f7a5', 'qr' => '#ffffff']]])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $this->assertSame(['body', 'color_1', 'qr'], ParametricGenerator::partsOf('qr_keychain', $file->tool_params));
        $this->assertTrue($file->onePlateRequired());
        $this->assertFalse($file->printsFaceDown(), 'the logo is up as it prints');
        $this->assertSame('#ffffff', $file->tool_params['part_colors']['qr']['hex']);
        $this->assertEqualsCanonicalizing(['#06483f', '#d2f7a5', '#ffffff'], PaintedColors::ofDesign($file)['hexes']);

        foreach (['cs' => 'Klíčenka s logem a QR kódem', 'en' => 'Key ring with a logo and a QR code', 'es' => 'Llavero con logotipo y código QR'] as $locale => $title) {
            $html = $this->get(($locale === 'cs' ? '' : '/'.$locale).'/tools/qr-keychain')->assertOk()->assertSee($title)->getContent();
            $this->assertStringContainsString('data-text="url"', $html);
            $this->assertSame(5, substr_count($html, 'data-choice="eye_ring"'), 'no ring, or one of four colours');
            $this->assertDoesNotMatchRegularExpression('/>\s*(param|tools|toolpage)\.[a-z_.]+\s*</', $html, 'a key without its text');
        }
    }

    public function test_the_farm_prints_it_on_one_plate_with_every_part_at_its_height(): void
    {
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $user = User::factory()->create();
        [$agent] = FarmAgent::issue('test agent');
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $want = ['body' => '#06483f', 'color_1' => '#d2f7a5', 'qr' => '#ffffff'];
        $colors = [];
        $free = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->orderBy('id')->take(3)->get();
        foreach (array_keys($want) as $i => $part) {
            $free[$i]->update(['hex' => $want[$part], 'enabled' => true]);
            $colors[$part] = $free[$i]->id;
            $s1->slots()->orderBy('slot')->skip($i)->firstOrFail()->update(['farm_color_id' => $free[$i]->id, 'remaining_g' => 800, 'enabled' => true]);
        }
        $uuid = $this->actingAs($user)->postJson('/api/tools/param', ['kind' => 'qr_keychain', 'params' => ['line1' => 'Jana', 'url' => self::LINK, 'part_colors' => $want]])->assertCreated()->json('file.uuid');
        $r = $this->postJson('/farm/orders', ['file' => $uuid, 'color' => $colors['body'], 'by_parts' => 1, 'part_color' => ['color_1' => $colors['color_1'], 'qr' => $colors['qr']]])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertSame([FarmOrder::STATUS_SLICED, null], [$order->status, $order->error], (string) $order->error_detail);
        $this->assertTrue($order->onePlate());
        $z = [];
        foreach ($order->partPlates() as $i => $plate) {
            [$lo, $hi] = StlFile::bounds(Storage::disk('farm')->path($order->dir().'/plate-part-'.($i + 1).'.stl'));
            $z[$plate['part']] = [round($lo[2], 2), round($hi[2], 2)];
        }
        $this->assertEquals(['body' => [0, 2.6], 'color_1' => [2.6, 3.2], 'qr' => [0, 0.6]], $z);
    }
}
