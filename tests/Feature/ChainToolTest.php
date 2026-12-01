<?php

namespace Tests\Feature;

use App\Domain\Tools\ParametricGenerator;
use App\Engines\Mesh\StlTopology;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\PreviewMeta;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The chain printed in one go (engines/python/chain_kind.py, docs/P.md §15): links through one another with a gap, laid on
 * the bed as a row, a ring or a spiral, a lock of two halves; the page's button says the order's own price.
 */
final class ChainToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('The model generator needs Python with manifold3d.');
        }
        config(['tools' => array_replace_recursive((array) config('tools'), ['chain' => ['available' => true]])]);
    }

    /** @return array<string, mixed> */
    private function meta(array $params): array
    {
        $r = $this->postJson('/api/tools/param/preview', ['kind' => 'chain', 'params' => $params, 'view' => 'use', 'pieces' => true])->assertOk();

        return PreviewMeta::whole($r->headers->get('X-Model-Meta'));
    }

    public function test_every_link_keeps_its_gap_and_the_chain_fits_the_bed(): void
    {
        foreach (['cuban', 'round', 'flat'] as $link) {
            $m = $this->meta(['link' => $link, 'length' => 70, 'width' => 35, 'closure' => 'closed']);
            $this->assertSame('closed', $m['notes']['closure'], $link);
            // measured on the links as they were laid, not on two of them in a row
            $this->assertGreaterThanOrEqual(0.35, $m['notes']['gap'], $link);
            $this->assertLessThan(0.45, $m['notes']['gap'], $link);
            $this->assertEqualsWithDelta(700, $m['notes']['length'], $m['notes']['pitch'], $link);
            $this->assertLessThanOrEqual(240, max($m['bbox']['x'], $m['bbox']['y']), $link);
            $this->assertSame([], $m['notes']['warnings'], $link);
            // the links are one thing for the page, not pieces to spread out
            $this->assertSame(['body'], array_column($m['parts'], 'name'), $link);
        }
        // a flat one is the lowest print, a fine one the smallest
        $this->assertLessThan(10, $this->meta(['link' => 'flat', 'length' => 20, 'width' => 35, 'closure' => 'open'])['bbox']['z']);
        $keys = $this->meta(['length' => 10, 'width' => 20, 'closure' => 'open']);
        $this->assertSame('open', $keys['notes']['closure']);
        $this->assertEqualsWithDelta(100, $keys['notes']['length'], 10);
    }

    public function test_a_bracelet_gets_a_lock_and_a_big_chain_says_it_needs_a_bigger_bed(): void
    {
        $wrist = $this->meta(['length' => 20, 'width' => 20, 'closure' => 'closed']);
        $this->assertSame('lock', $wrist['notes']['closure']);
        $this->assertSame(['chain_locked'], $wrist['notes']['warnings']);
        // the lock's opening lets the neighbour's wire through
        $this->assertGreaterThan(0.75 * $wrist['notes']['wire'], $wrist['notes']['lock']['opening']);
        $this->assertEqualsWithDelta(200, $wrist['notes']['length'], $wrist['notes']['pitch']);
        $long = $this->meta(['length' => 120, 'width' => 35, 'closure' => 'lock']);
        $this->assertContains('chain_big', $long['notes']['warnings']);
        $this->assertLessThanOrEqual(405, max($long['bbox']['x'], $long['bbox']['y']));
        $this->assertGreaterThanOrEqual(0.35, $long['notes']['gap']);
    }

    public function test_the_gap_is_the_farms_setting(): void
    {
        config(['engines.chain.gap_mm' => 0.6]);
        $this->assertEqualsWithDelta(0.6, $this->meta(['length' => 20, 'width' => 35, 'closure' => 'open', 'gap' => 0.1])['notes']['gap'], 0.05);
    }

    public function test_the_design_is_closed_bodies_printed_without_supports_and_without_a_brim(): void
    {
        $uuid = $this->postJson('/api/tools/param', ['kind' => 'chain', 'params' => ['length' => 20, 'width' => 28, 'closure' => 'lock']])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $this->assertSame('chain', $file->origin_ref);
        $this->assertTrue(StlTopology::check($file->absoluteStlPath())['watertight']);
        $this->assertSame(['supports' => false], $file->printHints());
        $this->assertSame(['brim_type' => 'no_brim'], $file->processHints(), 'a brim would weld the links together');
        $this->assertSame([], $file->parts());
    }

    public function test_the_page_in_three_languages_and_hidden_until_it_is_switched_on(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $lang => $prefix) {
            app()->setLocale($lang);
            $html = (string) $this->get($prefix.'/tools/chain')->assertOk()->assertSee(__('tools.chain.title'))->assertSee('data-preset="chain_wrist"', false)->assertSee(__('param.o.chain.cuban'))->getContent();
            $this->assertDoesNotMatchRegularExpression('/>\s*(param|tools|toolpage)\.[a-z_.]+\s*</', $html, $lang);
            $this->assertStringContainsString('param.warn.chain_big', $html);
        }
        app()->setLocale('cs');
        config(['tools' => array_replace_recursive((array) config('tools'), ['chain' => ['available' => false]])]);
        $this->get('/tools/chain')->assertNotFound();
        $this->get('/tools')->assertOk()->assertDontSee(__('tools.chain.title'));
    }

    public function test_the_button_says_the_price_the_order_then_has(): void
    {
        $this->seed(FarmSeeder::class);
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true]);
        $user = User::factory()->create();
        $params = ['length' => 50, 'width' => 28, 'closure' => 'lock', 'part_colors' => ['body' => 'white']];
        $m = $this->actingAs($user)->meta($params);
        $quote = $this->postJson('/api/tools/param/quote', ['kind' => 'chain', 'bbox' => $m['bbox'], 'volume_mm3' => $m['volume_mm3'], 'area_mm2' => $m['area_mm2'], 'color' => 'white', 'material' => 'PLA', 'copies' => 2])->assertOk()->json('quote');
        $this->assertIsArray($quote);
        $this->assertStringContainsString('Kč', $quote['text']);
        $uuid = $this->postJson('/api/tools/param', ['kind' => 'chain', 'params' => $params])->assertCreated()->json('file.uuid');
        $url = $this->postJson('/farm/orders', ['file' => $uuid, 'copies' => 2, 'material' => 'PLA', 'from' => 'tool'])->assertCreated()->json('url');
        $this->assertEquals($quote['total'], FarmOrder::where('token', basename($url))->firstOrFail()->price_total);
        // nothing else asks for a price here, and no design without its numbers
        $this->postJson('/api/tools/param/quote', ['kind' => 'box', 'bbox' => $m['bbox'], 'volume_mm3' => 1000, 'area_mm2' => 1000])->assertStatus(422);
        config(['farm.quote_before_slice' => false]);
        $this->assertNull($this->postJson('/api/tools/param/quote', ['kind' => 'chain', 'bbox' => $m['bbox'], 'volume_mm3' => $m['volume_mm3'], 'area_mm2' => $m['area_mm2']])->assertOk()->json('quote'));
    }
}
