<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * After the model is made the panel's button of a figure from a photo says the same as the card under the viewer: "Použít
 * změny" (no generation) while only the base or the name differs (Roman, 1 Dec 2026, resources/js/calc/figure_submit.ts).
 */
class FigureApplyButtonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k']);
    }

    public function test_the_pages_of_a_pet_and_of_a_bust_bring_the_words_and_the_elements(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $locale => $prefix) {
            foreach (['/tools/pet-figurine', '/tools/figure'] as $name) {
                $html = $this->get($prefix.$name)->assertOk()->getContent();
                foreach (['id="figure-submit"', 'id="figure-msg"', 'id="figure-rebase"'] as $element) {
                    $this->assertStringContainsString($element, $html, "$locale $name");
                }
                foreach (['figure.again', 'figure.again.why', 'figure.again.rebase', 'figure.again.rebase.why'] as $key) {
                    $this->assertNotSame($key, __($key, [], $locale));
                    $this->assertStringContainsString('"'.$key.'"', $html, "$locale $name $key");
                }
            }
        }
    }

    /** The states themselves: a changed base applies and makes nothing new, only the rest offers a new model. */
    public function test_a_changed_base_offers_to_apply_it_and_not_a_new_model(): void
    {
        if (! is_dir(base_path('node_modules/esbuild')) || ! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('Node or esbuild is not installed.');
        }
        $run = Process::path(base_path())->timeout(60)->run(['node', 'scripts/check_figure_submit.mjs']);
        $this->assertTrue($run->successful(), $run->errorOutput());
        $this->assertStringContainsString('figure submit ok', $run->output());
    }
}
