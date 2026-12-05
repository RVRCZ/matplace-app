<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The work that takes a while shows the whole logo of dots with what is going on (resources/js/calc/particles.ts), as on
 * the bust's page, never only the small badge in the corner of the viewer: on a phone the badge of the trophy page was
 * under the screen, below the tall gallery (5 Dec 2026). The trophy's ready-made figure, the visitor's own model and a
 * long re-make, and the giant statue made from a photo. The pages themselves are walked in a browser; here the pieces
 * the scripts hang on.
 */
final class ProgressAnimationTest extends TestCase
{
    use RefreshDatabase;

    private function script(string $name): string
    {
        return (string) file_get_contents(resource_path('js/calc/'.$name.'.ts'));
    }

    public function test_the_trophy_shows_the_dots_for_a_ready_made_figure_a_file_and_a_long_remake(): void
    {
        $ts = $this->script('trophy');
        // the ready-made figure and the visitor's own model: the window gives way to the dots, not to the badge
        $this->assertStringContainsString("showWork(t('trophy.making'), null);", $ts);
        $this->assertStringContainsString("showWork(t('trophy.upload.working'), null);", $ts);
        $this->assertStringNotContainsString("stage.busy(true, t('trophy.making')); stage.revealStage();", $ts);
        $this->assertStringNotContainsString("stage.busy(true, t('trophy.upload.working'));", $ts);
        // a re-make keeps the badge for a moment and gets the dots when it takes long
        $this->assertSame(1, preg_match('/const LONG_MS = (\d+);/', $ts, $m));
        $this->assertGreaterThanOrEqual(2000, (int) $m[1]);
        $this->assertLessThanOrEqual(5000, (int) $m[1], 'anything over about five seconds is the whole show');
        $this->assertStringContainsString('}, LONG_MS);', $ts);
        // a failure brings the window back and the page to the line that says why
        $this->assertStringContainsString("revealIfHidden(over ? \$('tool-error') : msgEl, 'center')", $ts);
        // a phone: the canvas gives way to the window again when the work failed – by the shared rule of the window now (docs/AN.md §29)
        $this->assertStringContainsString('#tool-stage:has(#tool-empty[data-input-window]:not(.hidden)) #tool-viewer', (string) file_get_contents(resource_path('css/app.css')));
    }

    public function test_the_giant_statue_from_a_photo_shows_the_dots_with_the_phase_and_the_percent(): void
    {
        $ts = $this->script('giant');
        $this->assertStringContainsString("import { startParticles, viewerBox, type Particles } from './particles';", $ts);
        $this->assertStringContainsString("showWork(t('giant.photo.working'), Math.max(5, Math.round(now.progress ?? 0)));", $ts);
        $this->assertStringNotContainsString("stage.busy(true, t('giant.photo.working'))", $ts);
        $this->assertStringContainsString("dots?.say(t('giant.photo.done'), 100);", $ts);

        // the page hands the script the sentence of the end, in every language
        $html = (string) $this->get('/tools/giant')->assertOk()->getContent();
        $this->assertStringContainsString('giant.photo.done', $html);
        foreach (['cs', 'en', 'es'] as $locale) {
            $text = (string) __('giant.photo.done', [], $locale);
            $this->assertNotSame('giant.photo.done', $text, $locale);
            $this->assertNotSame('', trim($text), $locale);
        }
    }

    public function test_the_page_goes_to_the_dots_after_the_input_window_has_given_way(): void
    {
        $ts = $this->script('particles');
        $hide = strpos($ts, "empty?.classList.add('hidden');");
        $reveal = strpos($ts, "revealIfHidden(host, 'center')");
        $this->assertNotFalse($hide);
        $this->assertNotFalse($reveal);
        $this->assertLessThan($reveal, $hide, 'the window is hidden first: its height (the trophy gallery on a phone) must not decide where the page scrolls');
        $this->assertStringContainsString("requestAnimationFrame(() => { if (overlay.isConnected) revealIfHidden(host, 'center'); });", $ts);
    }
}
