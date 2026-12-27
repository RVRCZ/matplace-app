<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Intake\IntakeDesign;
use App\Support\NextStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One layout and one wording on every tool page and on the order page (docs/AN.md §29, the owner's word of 5 Dec 2026):
 * the model on the left and the controls on the right, the window for the input by one rule, the phone's bar with
 * "Objednat za X" when the price is known and "Pokračovat" when it is not, circles for every choice of a colour, the
 * button for the price anchored, and the whole show of dots for a job that takes a while. The pages themselves are
 * walked in a browser; here the pieces they hang on.
 */
final class UnifiedLayoutTest extends TestCase
{
    use RefreshDatabase;

    private const TOOLS = ['/tools/figure', '/tools/pet-figurine', '/tools/trophy', '/tools/giant', '/tools/part', '/tools/relief', '/tools/charm', '/tools/headband',
        '/tools/papel-picado', '/tools/box', '/tools/map', '/tools/filament-art', '/tools/hollow', '/tools/split', '/tools/paint', '/tools/mold', '/tools/repair', '/tools/check'];

    private function direct(): void
    {
        config(['features.marketplace' => false, 'farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'farm.slice_on_demand' => true,
            'engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k']);      // the generator and the designer are on, as on the site
        IntakeDesign::save(['enabled' => false, 'param_enabled' => true]);
    }

    private function script(string $name): string
    {
        return (string) file_get_contents(resource_path('js/'.$name.'.ts'));
    }

    public function test_every_tool_page_has_the_model_on_the_left_and_the_controls_on_the_right(): void
    {
        foreach (self::TOOLS as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<div id="tool-page"[^>]*class="([^"]*)"/', $html, $grid), $url);
            $this->assertStringContainsString('lg:grid-cols-[minmax(0,1fr)_340px]', $grid[1], $url.': the wide column first');
            $this->assertSame(1, preg_match('/<div id="tool-stage"[^>]*class="([^"]*)"/', $html, $stage), $url);
            $this->assertStringContainsString('lg:col-start-1', $stage[1], $url.': the preview on the left');
            $this->assertStringContainsString('lg:row-span-2', $stage[1], $url);
            foreach (['<header id="tool-head"', '<div id="tool-panel"'] as $open) {
                $this->assertSame(1, preg_match('/'.preg_quote($open, '/').'[^>]*class="([^"]*)"/', $html, $m), $url.' '.$open);
                $this->assertStringContainsString('lg:col-start-2', $m[1], $url.': the controls on the right');
            }
            // a phone keeps its order (head, preview, controls) and the keyboard walks the form before the buttons, as before
            $this->assertStringContainsString('order-2', $stage[1], $url);
            $this->assertLessThan(strpos($html, 'id="tool-stage"'), strpos($html, 'id="tool-panel"'), $url);
        }
    }

    public function test_the_window_for_the_input_is_one_rule_for_every_tool_that_starts_in_it(): void
    {
        $this->direct();
        foreach (['/tools/figure', '/tools/pet-figurine', '/tools/part', '/tools/giant', '/tools/trophy'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<div id="tool-empty"[^>]*>/', $html, $m), $url);
            $this->assertStringContainsString('data-input-window', $m[0], $url);
            $this->assertStringContainsString('data-input-slot', $html, $url);
        }
        // a tool whose viewer is only empty has no window
        $this->assertStringNotContainsString('data-input-window', (string) $this->get('/tools/box')->assertOk()->getContent());

        $css = (string) file_get_contents(resource_path('css/app.css'));
        foreach (['#tool-empty[data-input-window]:not(.hidden)', '#tool-empty[data-input-window] > [data-input-slot]', '#tool-stage:has(#tool-empty[data-input-window]:not(.hidden)) #tool-viewer'] as $rule) {
            $this->assertStringContainsString($rule, $css, $rule);
        }
        // on a phone the window grows with its content: no scrollbar of its own inside the page's
        foreach (['_figure_drop', '_part_drop', '_giant_drop', '_trophy_drop'] as $partial) {
            $blade = (string) file_get_contents(resource_path('views/tools/'.$partial.'.blade.php'));
            $this->assertSame(1, preg_match('/<div id="[a-z]+-drop" class="([^"]*)"/', $blade, $box), $partial);
            $this->assertSame(0, preg_match('/(?<![:\w-])(overflow-y-auto|max-h-full)/', $box[1]), $partial.': the inner scroll is for lg only');
            $this->assertStringContainsString('lg:max-h-full lg:overflow-y-auto', $box[1], $partial);
        }
        // the trophy's own script for the same thing is gone
        $this->assertStringNotContainsString("canvasEl.classList.toggle('max-lg:hidden'", $this->script('calc/trophy'));
    }

    public function test_the_main_button_says_the_price_when_it_is_known_and_order_a_print_when_it_is_not(): void
    {
        $this->direct();
        app(FarmSettings::class)->set('statue_prices', [[80, 490], [160, 690]]);
        app(FarmSettings::class)->set('charm_prices', [[40, 49], [60, 69]]);
        $this->app->forgetScopedInstances();

        // every tool opens with the same word
        foreach (['/tools/figure', '/tools/pet-figurine', '/tools/trophy', '/tools/giant', '/tools/part', '/tools/relief', '/tools/charm', '/tools/box', '/tools/hollow'] as $url) {
            $this->assertTrue(NextStep::direct('box'));
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<span id="tool-go-label">Objednat tisk</span>', $html, $url);
            $this->assertStringNotContainsString('Přejít k tisku', $html, $url);
        }
        // a statue's fixed price goes on the button (figure.ts): the page hands it the sentence
        foreach (['/tools/figure', '/tools/pet-figurine'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<p id="figure-price"[^>]*>/', $html, $m), $url);
            $this->assertStringContainsString('data-buy="Objednat za :price"', $m[0], $url);
        }
        $this->assertStringContainsString("if (buy && stage.cfg.order) stage.go({ label: hit ? buy.replace(':price', hit[1]) : goWord });", $this->script('calc/figure'));

        // one sentence in every language, one key in every script
        foreach (['cs' => 'Objednat za 120 Kč', 'en' => 'Order for 120 Kč', 'es' => 'Encargar por 120 Kč'] as $locale => $text) {
            $this->assertSame($text, __('param.go.buy', ['price' => '120 Kč'], $locale));
        }
        foreach (['cs' => 'Objednat tisk', 'en' => 'Order a print', 'es' => 'Encargar la impresión'] as $locale => $text) {
            $this->assertSame($text, __('param.go.order', [], $locale));
        }
        foreach (['part' => 'part.go.price', 'giant' => 'giant.go.price', 'trophy' => 'trophy.go.price', 'param' => 'param.go.print'] as $module => $old) {
            $ts = $this->script('calc/'.$module);
            $this->assertStringContainsString("t('param.go.buy'", $ts, $module);
            $this->assertStringNotContainsString("'".$old."'", $ts, $module);
        }
        foreach (['/tools/part', '/tools/giant', '/tools/trophy', '/tools/charm'] as $url) {
            $this->assertStringContainsString('param.go.buy', (string) $this->get($url)->assertOk()->getContent(), $url.': the script gets the sentence');
        }

        // where the page does not go straight to the order nothing names a price on the button
        config(['farm.slice_on_demand' => false]);
        $html = (string) $this->get('/tools/figure')->assertOk()->getContent();
        $this->assertStringContainsString('id="figure-price"', $html);
        $this->assertStringNotContainsString('data-buy=', $html);
    }

    public function test_the_phones_bar_says_a_price_once(): void
    {
        $this->direct();
        // the part, the giant statue and the trophy name a price of their own: the bar shows it beside the button until the button says it
        foreach (['/tools/part' => 'part-price-amount', '/tools/giant' => 'giant-price-amount', '/tools/trophy' => 'trophy-price-amount'] as $url => $price) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<div[^>]*data-action-bar[^>]*>/', $html, $bar), $url);
            foreach (['data-bar-auto', 'data-price-from="'.$price.'"', 'data-for="tool-go"', 'lg:hidden'] as $piece) {
                $this->assertStringContainsString($piece, $bar[0], $url.' '.$piece);
            }
            $this->assertStringContainsString('id="'.$price.'"', $html, $url);
        }
        // every other tool: the button alone over the whole width
        foreach (['/tools/figure', '/tools/box', '/tools/relief', '/tools/hollow'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<div[^>]*data-action-bar[^>]*>/', $html, $bar), $url);
            $this->assertStringContainsString('class="action-bar action-bar-solo lg:hidden"', $bar[0], $url);
            $this->assertStringNotContainsString('data-bar-auto', $bar[0], $url);
        }
        $ts = $this->script('site/sticky');
        $this->assertStringContainsString("bar.classList.toggle('action-bar-solo', price === '' || said);", $ts);
        $this->assertStringContainsString('priceEl.hidden = price === \'\' || said;', $ts);
    }

    public function test_the_order_page_picks_one_colour_from_circles_and_anchors_the_button_for_the_price(): void
    {
        $ts = $this->script('calc/farm');
        // the customer's choice of one colour: circles named for a pointer, a screen reader and the eye; the admin keeps the tiles
        $this->assertStringContainsString('if (!state.admin) {', $ts);
        foreach (['role="radio" aria-checked="${a.slot === picked}" data-slot="${a.slot}" data-circle', 'aria-label="${esc(why ? `${full} – ${why}` : full)}"', 'h-9 w-9 shrink-0 rounded-full border border-slate-300',
            "box.addEventListener('keydown', circleKeys);", '} else box.innerHTML = tiles.map((entries) => {'] as $piece) {
            $this->assertStringContainsString($piece, $ts, $piece);
        }
        // the same circle as a row of a design in more colours
        $this->assertStringContainsString("dot(a, 'h-9 w-9')", $ts);

        $blade = (string) file_get_contents(resource_path('views/farm/order.blade.php'));
        $this->assertSame(1, preg_match('/<x-action-bar for="farm-slice-start"[^>]*>/', $blade, $bar));
        $this->assertStringContainsString('id="farm-price-bar"', $bar[0]);
        $this->assertStringNotContainsString('lg:hidden', $bar[0], 'the button for the price is anchored on a desktop too, as the pay button is');
        $this->assertStringContainsString(' hidden', $bar[0], 'shown by the script only while the order waits');
        foreach (['id="farm-colors"', 'id="farm-slice-start"', 'id="farm-kinds"', 'id="farm-start-note"'] as $id) {
            $this->assertStringContainsString($id, $blade, $id.' stays');
        }
    }

    public function test_a_job_that_takes_a_while_gets_the_whole_show_of_dots(): void
    {
        $ts = $this->script('calc/tool_page');
        $this->assertSame(1, preg_match('/static readonly LONG_MS = (\d+);/', $ts, $m));
        $this->assertGreaterThanOrEqual(2000, (int) $m[1]);
        $this->assertLessThanOrEqual(5000, (int) $m[1], 'anything over about five seconds is the whole show');
        $this->assertStringContainsString("busy(on: boolean, text?: string, long: boolean | 'now' = false): void {", $ts);
        $this->assertStringContainsString('this.busyDots = startParticles(box);', $ts);
        // no model came over an empty viewer: the window for the file comes back
        $this->assertStringContainsString('void (this.busyFrom.empty && this.shows === this.busyFrom.shows ? dots.fail() : dots.finish());', $ts);

        // the jobs that say so; the map shows the dots from the first phase
        foreach (['edit' => 2, 'mold' => 2, 'repair' => 1, 'check' => 1, 'paint' => 1, 'param' => 1, 'art' => 2] as $module => $times) {
            $this->assertSame($times, substr_count($this->script('calc/'.$module), 'stage.busy(true, undefined, true)'), $module);
        }
        $this->assertStringContainsString("if (k) stage.busy(true, el.textContent, 'now');", $this->script('calc/map'));
        $this->assertSame(3, substr_count($this->script('calc/giant'), "stage.busy(true, t('giant.upload.working'), true);"));
        $this->assertSame(2, preg_match_all("/stage\.busy\(true, t\('(design\.params\.rendering|part\.refine\.working)'\), true\);/", $this->script('calc/part')));
        // the bust's badge beside its coloured model stays a badge: the model is in view
        $this->assertStringContainsString("stage.busy(true, say('figure.preparing.badge', 'figure.generating'));", $this->script('calc/figure'));
    }
}
