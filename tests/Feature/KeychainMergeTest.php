<?php

namespace Tests\Feature;

use App\Domain\Intake\IntakePrefill;
use App\Domain\Intake\IntakeRouter;
use App\Domain\Tools\ParametricGenerator;
use App\Domain\Tools\ToolVisibility;
use App\Models\ModelFile;
use App\Support\PreviewMeta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Klíčenka nebo přívěsek z obrázku" (1 Dec 2026, docs/P.md §13b): the key ring page and the charm are one tool. The eyelet
 * is on top above the centre of mass unless the visitor moved it, the charm takes decorations on its back, the key ring's
 * address goes to the charm with the name start, and the bag charm opens with a picture like the charm.
 */
class KeychainMergeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('The model generator needs Python with manifold3d.');
        }
    }

    /** What the engine says of a build: the meta (bbox, volume, triangles, notes) and the hash of the file. */
    private function built(string $kind, array $params): array
    {
        $r = app(ParametricGenerator::class)->build($kind, $params, 'all', 'print', true);
        $hash = sha1_file($r['path']);
        @unlink($r['path']);

        return $r['meta'] + ['hash' => $hash];
    }

    private function preview(string $kind, array $params): array
    {
        $r = $this->postJson('/api/tools/param/preview', ['kind' => $kind, 'params' => $params, 'pieces' => true])->assertOk();

        return PreviewMeta::whole($r->headers->get('X-Model-Meta'));
    }

    /** @return array<string, array<string, mixed>> */
    public static function outlines(): array
    {
        return [
            'the logo' => [['artwork' => 'lib:colour/matplace', 'body' => 'image', 'width' => 60, 'frame' => 1.7, 'eye_hole' => 4.5, 'remove_bg' => true, 'bg_strength' => 25, 'colors_n' => 4, 'relief' => 0.8], false],
            'a circle' => [['line1' => 'Ema', 'body' => 'circle', 'width' => 50], true],
            'a heart' => [['line1' => 'Ema', 'body' => 'heart', 'width' => 50], true],
            'a long name' => [['line1' => 'Alexandra Marie', 'body' => 'image', 'width' => 90], false],
            'a cat' => [['artwork' => 'lib:animals/cat', 'body' => 'image', 'width' => 60], false],
        ];
    }

    /** x of the area centroid of the outline the eyelet travels on (the notes carry it for the grip). */
    private static function centroidX(array $outline): float
    {
        $area = $cx = 0.0;
        for ($i = 0, $n = count($outline); $i < $n; $i++) {
            [$x0, $y0] = $outline[$i];
            [$x1, $y1] = $outline[($i + 1) % $n];
            $cross = $x0 * $y1 - $x1 * $y0;
            $area += $cross;
            $cx += ($x0 + $x1) * $cross;
        }

        return $cx / (3 * $area);
    }

    /**
     * @dataProvider outlines
     */
    public function test_the_eyelet_on_top_hangs_the_piece_straight(array $params, bool $symmetric): void
    {
        $meta = $this->built('charm', $params + ['eyelet' => true, 'eye_at' => 'top']);
        $notes = $meta['notes'];
        $eye = $notes['eyelet'];
        $this->assertEqualsWithDelta(self::centroidX($notes['outline']), $eye['x'], 0.6, 'straight above the centre of mass');
        if ($symmetric) {
            $this->assertEqualsWithDelta($meta['bbox']['x'] / 2, $eye['x'], 0.6, 'a symmetric plate hangs from its middle');
        }
        // on top: no point of the outline lies higher than the eyelet's ring reaches, and the ring sits on the outline (sunk into it)
        $near = array_filter($notes['outline'], fn ($p) => abs($p[0] - $eye['x']) < 2.5);
        $this->assertNotEmpty($near);
        $this->assertLessThan($eye['hole'] / 2 + 3.0, abs($eye['y'] - max(array_column($near, 1))), 'the eyelet is attached to the outline above the middle');
        $this->assertSame([], array_values(array_diff($notes['warnings'] ?? [], ['pieces_tied'])), 'no warning but the bridges of loose letters');
        // the eyelet moved, not the plate: the grip has its outline, as many points as with the eyelet at 0 %
        $free = $this->built('charm', $params + ['eyelet' => true, 'eye_at' => 'free', 'eye_pos' => 0])['notes'];
        $this->assertCount(count($free['outline']), $notes['outline']);
    }

    public function test_a_design_stored_before_eye_at_builds_exactly_as_before(): void
    {
        // the parameters of the page before 1 Dec 2026 (the charm's start, the eyelet at 42 % of the outline): the numbers main gave for them
        $old = ['artwork' => 'lib:colour/matplace', 'body' => 'image', 'width' => 60, 'thickness' => 3, 'frame' => 1.7, 'eyelet' => true, 'eye_pos' => 42, 'eye_hole' => 4.5,
            'remove_bg' => true, 'bg_strength' => 25, 'colors_n' => 4, 'relief' => 0.8];
        $this->assertSame('free', ParametricGenerator::clean('charm', $old)['eye_at'], 'absent = free');
        $this->assertSame('top', ParametricGenerator::clean('charm', $old + ['eye_at' => 'top'])['eye_at']);
        $this->assertSame('free', ParametricGenerator::clean('charm', $old + ['eye_at' => 'sideways'])['eye_at'], 'nonsense falls back to what it always was');
        $built = $this->built('charm', $old);
        $this->assertEquals(['x' => 64.82, 'y' => 37.32, 'z' => 5.4], $built['bbox']);
        $this->assertSame(4130.5, $built['volume_mm3']);
        $this->assertSame(5140, $built['triangles']);
        $this->assertEquals(['x' => 60.56, 'y' => 15.65, 'hole' => 4.5, 'z' => 3], $built['notes']['eyelet']);
        // and byte for byte the file it is with the choice said out loud
        $this->assertSame($built['hash'], $this->built('charm', $old + ['eye_at' => 'free'])['hash']);
        $this->assertNotSame($built['hash'], $this->built('charm', $old + ['eye_at' => 'top'])['hash']);
        // the tools that kept their eyelet keep their numbers: no choice, no change
        $this->assertArrayNotHasKey('eye_at', ParametricGenerator::clean('ornament', ['artwork' => 'lib:colour/happy-ghost']));
        $this->assertArrayNotHasKey('eye_at', ParametricGenerator::choicesOf('earrings'));
        $this->assertArrayNotHasKey('eye_at', ParametricGenerator::choicesOf('medallion'));
        $this->postJson('/api/tools/param/preview', ['kind' => 'charm', 'params' => $old + ['eye_at' => 'sideways']])->assertStatus(422);
    }

    public function test_the_page_opens_with_the_eyelet_on_top_and_the_slider_or_the_grip_say_free(): void
    {
        $html = $this->get('/tools/charm')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~data-choice="eye_at" value="top" class="sr-only" checked~', $html);
        $this->assertMatchesRegularExpression('~data-choice="eye_at" value="free"~', $html);
        $this->assertDoesNotMatchRegularExpression('~id="shape-eyelet-top"~', $html, 'the choice is the way back to the top');
        $this->assertArrayNotHasKey('eye_pos', ParametricGenerator::PRESETS['charm']['matplace'], 'the logo hangs by `top`, not by a share of its outline');
        $this->assertSame('top', ParametricGenerator::PRESETS['charm']['matplace']['eye_at']);
        // the other tools keep their button and their eyelet
        $this->get('/tools/ornament')->assertOk()->assertSee('id="shape-eyelet-top"', false)->assertDontSee('data-choice="eye_at"', false);
        // the script: dragging or the slider switch to free, a stored design without the key opens as free
        $script = (string) file_get_contents(base_path('resources/js/calc/param.ts'));
        $this->assertStringContainsString("eyeAt('free');       // dragged", $script);
        $this->assertStringContainsString("if (el.dataset.param === 'eye_pos') eyeAt('free');", $script);
        $this->assertStringContainsString("if (!('eye_at' in b.file.tool.params)) eyeAt('free');", $script);
    }

    public function test_a_charm_takes_decorations_on_its_back_and_the_front_belongs_to_its_picture_or_name(): void
    {
        $logo = ['artwork' => 'lib:colour/matplace', 'body' => 'image', 'width' => 60, 'thickness' => 3, 'frame' => 1.7, 'eyelet' => true, 'eye_at' => 'top',
            'remove_bg' => true, 'bg_strength' => 25, 'colors_n' => 4, 'relief' => 0.8];
        $text = fn (string $face, string $mode = 'raised') => ['kind' => 'text', 'face' => $face, 'mode' => $mode, 'size' => 70, 'lines' => ['+420 777 123 456'], 'typeface' => 'sans'];
        // a picture on the front: a decoration put there is moved to the back, as the page does
        $this->assertSame('back', ParametricGenerator::clean('charm', $logo + ['decor' => [$text('front')]])['decor'][0]['face']);
        $this->assertSame('back', ParametricGenerator::clean('charm', ['line1' => 'Jana', 'body' => 'rect', 'decor' => [$text('front')]])['decor'][0]['face']);
        // a plate with neither takes both faces, and a plain rectangle when no shape was asked for
        $bare = ParametricGenerator::clean('charm', ['body' => 'image', 'decor' => [$text('front')]]);
        $this->assertSame('front', $bare['decor'][0]['face']);
        $this->assertSame('rect', $bare['body']);

        $built = $this->built('charm', ParametricGenerator::clean('charm', $logo + ['flush' => true, 'decor' => [$text('front')]]));
        $placed = $built['notes']['decor'] ?? [];
        $this->assertCount(1, $placed);
        $this->assertSame('back', $placed[0]['face']);
        $this->assertFalse($placed[0]['on_bed'], 'face down, the back is the top: the text stands out of it');
        $this->assertSame('raised', $placed[0]['mode']);
        // the picture's colours are all still there
        $plain = $this->built('charm', $logo + ['flush' => true]);
        $this->assertSame(count($plain['notes']['colors']), count($built['notes']['colors']));
        // only decorations: a plain plate in the shape of the tool, the text on its front
        $only = $this->built('charm', ParametricGenerator::clean('charm', ['line1' => '', 'width' => 60, 'eyelet' => true, 'eye_at' => 'top', 'decor' => [$text('front')]]));
        $this->assertSame('front', $only['notes']['decor'][0]['face']);
        // the page shows the panel for the charm
        $this->get('/tools/charm')->assertOk()->assertSee('id="decor-panel"', false)->assertSee(__('charm.back'));
    }

    public function test_the_two_starts_of_the_charm_and_the_bag_charm_build_without_warnings(): void
    {
        foreach (['charm' => ['matplace', 'name'], 'bag_charm' => ['matplace', 'name']] as $kind => $names) {
            $presets = ParametricGenerator::presets($kind);
            $this->assertSame($names, array_keys($presets), $kind);
            foreach ($names as $name) {
                $params = $presets[$name];
                $meta = $this->preview($kind, $params);
                $this->assertSame([], $meta['notes']['warnings'] ?? [], "$kind $name");
                $this->assertGreaterThan(0, $meta['volume_mm3'], "$kind $name");
                if ($kind === 'bag_charm') {
                    $this->assertArrayHasKey('pin', $meta['notes'], 'the pin that holds it comes with it');
                    $this->assertGreaterThan($params['width'] + 10, $meta['bbox']['x'], "$kind $name: the pin lies beside the plate on the bed");
                } else {
                    $this->assertArrayHasKey('eyelet', $meta['notes']);
                    $this->assertArrayHasKey('outline', $meta['notes'], 'the grip has its outline');
                }
                foreach (['cs', 'en', 'es'] as $locale) {
                    $this->assertNotSame('param.preset.'.$kind.'.'.$name, __('param.preset.'.$kind.'.'.$name, [], $locale));
                }
            }
            // the name start is a plate with a name and no picture, the other follows the picture
            $this->assertSame('', $presets['name']['artwork']);
            $this->assertSame('rect', $presets['name']['body']);
            $this->assertSame('lib:colour/matplace', $presets['matplace']['artwork']);
            $this->assertSame('image', $presets['matplace']['body']);
        }
        // the first thing on the bag charm page is the picture, not the sample heart
        $html = $this->get('/tools/bag-charm')->assertOk()->getContent();
        $this->assertStringContainsString('preset: "matplace"', $html);
        $this->assertSame('top', ParametricGenerator::PRESETS['charm']['name']['eye_at']);
    }

    public function test_the_keychain_address_goes_to_the_charm_with_the_name_start(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $prefix) {
            $this->get($prefix.'/tools/keychain')->assertStatus(301)->assertRedirect(url($prefix.'/tools/charm?preset=name'));
            $this->get($prefix.'/tools/keychain?form=1')->assertStatus(301)->assertRedirect(url($prefix.'/tools/charm?preset=name'));
        }
        // what was typed into the address goes along
        $this->get('/tools/keychain?line1=Petr')->assertStatus(301)->assertRedirect(url('/tools/charm?preset=name&line1=Petr'));
        // a design nobody made with the key ring page is no reason to open it
        $charm = $this->postJson('/api/tools/param', ['kind' => 'charm', 'params' => ['line1' => 'Jana', 'body' => 'rect']])->assertCreated()->json('file.uuid');
        $this->get('/tools/keychain?from='.$charm)->assertStatus(301);
        $this->get('/tools/keychain?from=not-a-uuid')->assertStatus(301);
        // All three starts and the existing composer link are available in each language.
        foreach (['cs' => ['', 'Poskládat z vrstev'], 'en' => ['/en', 'Build it from layers'], 'es' => ['/es', 'Componerlo con capas']] as $locale => [$prefix, $link]) {
            $page = $this->get($prefix.'/tools/charm')->assertOk()->assertSee($link);
            foreach (['image', 'name', 'both'] as $action) {
                $page->assertSee(__('charm.'.$action, [], $locale))->assertSee('data-charm-start="'.$action.'"', false);
            }
            $html = $page->getContent();
            $this->assertStringContainsString('/tools/compose?preset=keyring', $html);
            $this->assertStringContainsString('preset: "matplace"', $html, 'a plain visit opens as the picture');
        }
        $this->get('/tools/charm?preset=name')->assertOk();
        $this->assertSame(['matplace' => 'matplace', 'name' => 'name'], array_combine(array_keys(ParametricGenerator::presets('charm')), array_keys(ParametricGenerator::presets('charm'))));
    }

    public function test_a_design_made_with_the_old_page_opens_in_its_old_editor(): void
    {
        $quick = $this->postJson('/api/tools/param', ['kind' => 'keychain', 'params' => ['line1' => 'Jana']])->assertCreated()->json('file.uuid');
        $this->assertStringContainsString('kind: "keychain"', $this->get('/tools/keychain?from='.$quick)->assertOk()->getContent());
        $composed = $this->postJson('/api/tools/param', ['kind' => 'compose', 'params' => ParametricGenerator::PRESETS['compose']['keyring']])->assertCreated()->json('file.uuid');
        $html = $this->get('/tools/keychain?from='.$composed)->assertOk()->getContent();
        $this->assertStringContainsString('kind: "compose"', $html);
        $this->assertStringContainsString('id="compose-layers"', $html);
        // (the design list sends a quick one to this address, a composed one to the composer)
        $this->assertStringContainsString('/tools/keychain?from='.$quick, (string) ModelFile::where('uuid', $quick)->firstOrFail()->toolUrl());
        // the generator and its parameters are the ones they were
        $this->assertArrayHasKey('keychain', ParametricGenerator::FIELDS);
        $this->assertSame('rect', ParametricGenerator::choicesOf('keychain')['body'][0]);
        $this->assertSame('keyring', ParametricGenerator::COMPOSED['keychain']);
        $this->assertGreaterThan(0, $this->preview('keychain', ['line1' => 'Jana'])['volume_mm3']);
        $this->assertGreaterThan(0, $this->preview('keychain', ['line1' => 'Jana', 'decor' => [['kind' => 'text', 'face' => 'back', 'lines' => ['123']]]])['volume_mm3']);
    }

    public function test_the_key_ring_is_in_no_list_and_its_words_went_to_the_charm(): void
    {
        $this->assertNull(config('tools.keychain'));
        $this->assertFalse(ToolVisibility::isPublic('keychain'));
        $this->assertNull(config('landing.pages.keychain'));
        foreach (['cs', 'en', 'es'] as $locale) {
            $this->assertFileDoesNotExist(lang_path($locale.'/tools_seo/keychain.php'));
        }
        // the lists that named it name the charm, once
        foreach ((array) config('landing.pages') as $page => $definition) {
            $this->assertNotContains('keychain', (array) ($definition['related'] ?? []), "$page: related");
            $this->assertSame(array_values(array_unique($definition['related'] ?? [])), array_values($definition['related'] ?? []), "$page: no tool twice");
            $this->assertNotContains($page, (array) ($definition['related'] ?? []), "$page: not itself");
        }
        foreach ((array) config('home.hints.events') as $key => $event) {
            $this->assertNotContains('keychain', $event['examples'], $key);
            $this->assertSame(array_values(array_unique($event['examples'])), array_values($event['examples']), "$key: no example twice");
        }
        $this->assertNotContains('keychain', config('seo.footer_tools'));
        $this->assertNotContains('keychain', config('tool_intents.business.tools'));
        foreach (['cs' => 'klíčenka', 'en' => 'keychain', 'es' => 'llavero'] as $locale => $word) {
            $search = (array) trans('tools.keywords', [], $locale);
            $this->assertStringContainsString($word, (string) $search['charm'], $locale);
            $this->assertArrayNotHasKey('keychain', $search, $locale);
        }
        // the lists the visitor sees
        $this->get('/tools')->assertOk()->assertDontSee('/tools/keychain', false)->assertSee('/tools/charm', false);
        $this->get('/gifts')->assertOk()->assertDontSee('/tools/keychain', false);
        // the charm's page says what the key ring's said, and no longer asks how it differs from it
        foreach (['cs', 'en', 'es'] as $locale) {
            $seo = require lang_path($locale.'/tools_seo/charm.php');
            $this->assertLessThanOrEqual(60, mb_strlen($seo['title']), $locale);
            $this->assertLessThanOrEqual(155, mb_strlen($seo['description']), $locale);
            $this->assertGreaterThanOrEqual(110, mb_strlen($seo['description']), $locale);
            $this->assertStringNotContainsStringIgnoringCase($locale === 'cs' ? 'Čím se liší od klíčenky' : ($locale === 'en' ? 'How does it differ from the keychain' : 'En qué se diferencia del llavero'), json_encode($seo, JSON_UNESCAPED_UNICODE) ?: '');
            $this->assertStringContainsString($locale === 'cs' ? 'Klíčenka' : ($locale === 'en' ? 'Keychain' : 'Llavero'), $seo['title']);
        }
    }

    public function test_a_wish_for_a_keychain_opens_the_charm(): void
    {
        // the words alone (no model): "keychain" is the charm in every language
        foreach (['Klíčenka se jménem Petr', 'Klíčenka z loga našeho klubu', 'A keychain with the name Jane', 'Un llavero con el nombre Lucía'] as $text) {
            $this->assertSame('charm', IntakeRouter::guess($text, false)['tool_key'], $text);
        }
        $this->assertArrayNotHasKey('keychain', IntakeRouter::TOOLS);
        $this->assertContains('charm', IntakeRouter::DECORATED);
        $this->assertNotContains('keychain', IntakePrefill::PICTURE_TOOLS);
        $this->assertArrayNotHasKey('keychain', IntakePrefill::KIND);
        $values = fn (string $wish, bool $photo = false) => IntakePrefill::values('charm', IntakeRouter::params(IntakePrefill::complete([], $wish, 'charm'), 'charm'), $wish, $photo);
        // a name: the plate with the name, no picture of ours
        $name = $values('Klíčenka se jménem Petr');
        $this->assertSame('Petr', $name['line1']);
        $this->assertSame('rect', $name['body']);
        $this->assertSame('', $name['artwork']);
        $this->assertTrue($name['_plain']);
        // a logo: the picture is the visitor's, the shape follows it, nothing is typed
        $logo = $values('Klíčenka z loga našeho klubu', true);
        $this->assertArrayNotHasKey('line1', $logo);
        $this->assertNotSame('rect', $logo['body'] ?? 'image');
        $this->assertTrue($logo['_plain']);
        $this->assertSame('picture', IntakePrefill::ask('charm', [], $logo, false, 'cs')['kind'] ?? 'picture');
    }
}
