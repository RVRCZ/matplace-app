<?php

namespace Tests\Feature;

use App\Models\Calculation;
use App\Models\ModelFile;
use App\Models\Post;
use App\Models\User;
use App\Support\ClosedText;
use Carbon\Carbon;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A closed farm shows a visitor who is not an admin no price, no button or link into the calculation or the calculator
 * and no promise of a print with us; the tools and the download stay (Roman, 9 Dec 2026; docs/AL.md §23.9). An admin
 * sees every page as with an open farm; an open farm is unchanged. Titles, meta descriptions without a price and the H1
 * stay the same in every state.
 */
class ClosedFarmNoPricesTest extends TestCase
{
    use RefreshDatabase;

    /** An amount of money as the pages write it: "490 Kč", "1 490 Kč", "19,60 €", "€19.60", "130 CZK", "4 EUR". */
    private const PRICE = '/(?<![\p{L}\d])\d{1,3}(?:[\x{00A0}\x{202F} .,]\d{3})*(?:[.,]\d{1,2})?[\x{00A0}\x{202F} ]?(?:Kč|CZK|€|EUR)(?![\p{L}])|€\s?\d/u';

    /** The pages of the brief: tool pages (figure, pet, trophy, stamp, charm, gingerbread, a landing page), home, gifts, a blog post with [prices: statue]. */
    private const PAGES = ['/tools/figure', '/tools/pet-figurine', '/tools/trophy', '/tools/stamp', '/tools/charm', '/tools/gingerbread', '/tools/qr', '/', '/gifts', '/blog/ceny-sosek', '/en/tools/charm', '/es/tools/gingerbread', '/en/gifts'];

    /** The tool pages among them: a main button into the calculation or the order while prices are shown. */
    private const TOOLS = ['/tools/figure', '/tools/pet-figurine', '/tools/trophy', '/tools/stamp', '/tools/charm', '/tools/gingerbread', '/tools/qr', '/en/tools/charm', '/es/tools/gingerbread'];

    /** Promises of the print with us that must not stay on a closed farm's pages (cs, en, es). */
    private const PROMISES = ['Objednejte tisk', 'tisk u nás', 'Tisk u nás', 'Vytiskneme', 'Spočítat cenu', 'Spočítat dobu tisku', 'Cena ze souboru', 'Než objednáte',
        'Order the print', 'with us', 'We print it', 'Price from a file', 'Before you order', 'Pida la impresión', 'con nosotros', 'Lo imprimimos', 'Antes de pedir'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        $this->seed(FarmSeeder::class);
        config(['features.marketplace' => false, 'farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'farm.state' => 'open', 'features.exit_survey' => true]);
        $this->admin = User::factory()->create(['email' => 'owner@example.com']);
        $this->admin->setRole(User::ROLE_ADMIN, true);
        $this->admin = $this->admin->fresh();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Europe/Prague'));
        foreach (['cs', 'en', 'es'] as $l) {
            $body[$l] = "Soška stojí {statue_from}, celý ceník: {statue_tiers}. Doprava od {ship_from}.\n\n[prices: statue]\n\n- Busta za {statue_from}\n- Model zdarma\n\nKonec článku.";
        }
        Post::create(['slug' => 'ceny-sosek', 'title' => ['cs' => 'Ceny sošek', 'en' => 'Statue prices', 'es' => 'Precios'], 'excerpt' => ['cs' => 'Soška od {statue_from}. '.str_repeat('Úvod článku. ', 12)],
            'body' => $body, 'format' => Post::FORMAT_MARKDOWN, 'published_at' => now()->subDay(), 'author_name' => 'matplace']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function close(): void
    {
        config(['farm.open' => false, 'farm.state' => 'closed']);
    }

    /** The text a visitor sees: no scripts, no element hidden by an attribute or the class hidden / !hidden (the scripts' templates). */
    private function visible(string $html): string
    {
        $doc = new \DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xp = new \DOMXPath($doc);
        $gone = $xp->query('//head|//script|//style|//svg|//template|//*[@hidden]|//*[contains(concat(" ", normalize-space(@class), " "), " hidden ")]|//*[contains(concat(" ", normalize-space(@class), " "), " !hidden ")]');
        foreach (iterator_to_array($gone) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $text = [];
        foreach ($xp->query('//text()|//@alt|//@title|//@aria-label|//@placeholder') as $node) {
            $text[] = $node->nodeValue;
        }

        return preg_replace('/\s+/u', ' ', implode(' ', $text));
    }

    /** A key of window.MP_TOOL as Js::from writes it (the quotes may come as "). */
    private static function flag(string $key, string $value): string
    {
        return '/(?:"|\\\\u0022)'.$key.'(?:"|\\\\u0022):'.$value.'\b/';
    }

    private function seoOf(string $html): array
    {
        preg_match('/<title>(.*?)<\/title>/s', $html, $title);
        preg_match('/<h1[^>]*>(.*?)<\/h1>/s', $html, $h1);

        return [$title[1] ?? null, trim(strip_tags($h1[1] ?? ''))];
    }

    public function test_a_guest_of_a_closed_farm_sees_no_price_no_calculation_and_no_promise_of_a_print(): void
    {
        $open = [];
        foreach (self::PAGES as $page) {
            $open[$page] = (string) $this->get($page)->assertOk()->getContent();
        }
        $this->close();
        foreach (self::PAGES as $page) {
            $html = (string) $this->get($page)->assertOk()->getContent();
            $seen = $this->visible($html);
            // no amount anywhere: not on the page, not in the structured data, not in the texts handed to the scripts
            $this->assertDoesNotMatchRegularExpression(self::PRICE, $html, "$page names a price");
            foreach (self::PROMISES as $promise) {
                $this->assertStringNotContainsString($promise, $seen, "$page: $promise");
            }
            // no way into the calculation: no main button, no phone bar, no delivery line, no "Price from a file", no shared calculation
            foreach (['id="tool-go"', 'data-action-bar', 'id="tool-go-shipping"', 'id="figure-price"', 'data-blog-prices', 'data-page-prices', 'id="calc-trust"', 'id="cta-farm"'] as $needle) {
                $this->assertStringNotContainsString($needle, $html, "$page: $needle");
            }
            $this->assertDoesNotMatchRegularExpression('#href="[^"]*/c/[a-z0-9]{6,}"#', $html, "$page links a calculation");
            $this->assertSame($this->seoOf($open[$page]), $this->seoOf($html), "$page: the title and the H1 stay");
        }
        foreach (self::TOOLS as $page) {
            $html = (string) $this->get($page)->getContent();
            // the download is the one main action, the page says how to download, not what the calculation shows
            // (the figure, the pet and the trophy have their own buttons that make the model, as with an open farm)
            if (! preg_match('#/tools/(figure|pet-figurine|trophy)$#', $page)) {
                $this->assertSame(1, substr_count($html, 'class="btn-primary'), "$page: one main button");
            }
            $this->assertMatchesRegularExpression('/<button type="button" id="tool-download" class="btn-primary/', $html, $page);
            $this->assertMatchesRegularExpression(self::flag('closed', 'true'), $html, "$page: the scripts know the farm is closed");
            $this->assertMatchesRegularExpression(self::flag('price', 'null'), $html, "$page: no estimate for the scripts");
        }
        $tool = (string) $this->get('/tools/stamp')->getContent();
        $this->assertStringContainsString(e(__('param.go.hint.closed')), $tool);
        $this->assertStringNotContainsString('kalkulac', mb_strtolower(__('param.go.hint.closed')), 'the hint under the buttons says the download, not the calculation');
        // a landing page asks its questions "before you start", without the price
        $this->assertStringContainsString(e(__('landing.titles.order.closed')), (string) $this->get('/tools/qr')->getContent());
        // the blog's price table, its sentences with a price and the calculator's button are gone; the rest of the article stays
        $blog = (string) $this->get('/blog/ceny-sosek')->getContent();
        $this->assertStringContainsString('Model zdarma', $blog);
        $this->assertStringContainsString('Konec článku.', $blog);
        $this->assertStringNotContainsString(e(__('site.blog.cta_price')), $blog);
        // the header has no "Price from a file" and no currency to pick
        $this->assertStringNotContainsString(e(__('nav.price')), (string) $this->get('/tools')->getContent());
    }

    public function test_an_admin_of_a_closed_farm_sees_the_pages_of_an_open_one(): void
    {
        $this->close();
        $this->actingAs($this->admin);
        foreach (self::TOOLS as $page) {
            $html = (string) $this->get($page)->assertOk()->getContent();
            $this->assertStringContainsString('id="tool-go"', $html, $page);
            $this->assertMatchesRegularExpression(self::flag('closed', 'false'), $html, $page);
            $this->assertMatchesRegularExpression('/<button type="button" id="tool-download" class="btn-secondary/', $html, $page);
        }
        $this->assertMatchesRegularExpression(self::PRICE, (string) $this->get('/tools/figure')->getContent(), 'the statue price');
        $this->assertMatchesRegularExpression(self::PRICE, (string) $this->get('/tools/trophy')->getContent(), 'the trophy prices');
        $this->assertStringContainsString('data-blog-prices', (string) $this->get('/blog/ceny-sosek')->getContent());
        $this->assertStringContainsString(e(__('nav.price')), (string) $this->get('/tools')->getContent());
        $this->assertStringContainsString(e(__('site.blog.cta_price')), (string) $this->get('/blog/ceny-sosek')->getContent());
        $this->assertStringContainsString(e(ClosedText::text(__('landing.titles.order'))), (string) $this->get('/tools/qr')->getContent());
    }

    public function test_an_open_farm_is_unchanged(): void
    {
        foreach (self::TOOLS as $page) {
            $html = (string) $this->get($page)->assertOk()->getContent();
            $this->assertStringContainsString('id="tool-go"', $html, $page);
            $this->assertMatchesRegularExpression(self::flag('closed', 'false'), $html, $page);
        }
        $this->assertMatchesRegularExpression(self::PRICE, (string) $this->get('/tools/figure')->getContent());
        $this->assertStringContainsString('data-blog-prices', (string) $this->get('/blog/ceny-sosek')->getContent());
        $this->assertStringContainsString(e(__('landing.titles.order')), (string) $this->get('/tools/qr')->getContent());
        $this->assertStringContainsString(e(__('nav.price')), (string) $this->get('/tools')->getContent());
        $this->assertSame('Než objednáte', __('landing.titles.order'), 'the open wording, not the closed one');
    }

    /** The calculator stays at its address (the home page's router and the downloads open it): a closed farm's guest sees the facts, no price, no print. */
    public function test_a_shared_calculation_shows_the_model_without_its_price_to_a_guest_of_a_closed_farm(): void
    {
        $file = ModelFile::factory()->create(['original_name' => 'kocka.stl', 'bbox' => ['x' => 80, 'y' => 81.09, 'z' => 6]]);
        Calculation::create(['token' => 'lfa9iggn3hls', 'model_file_id' => $file->id, 'params' => ['material' => 'PLA', 'quantity' => 1], 'params_hash' => 'x',
            'status' => Calculation::STATUS_DONE, 'slicer' => ['grams' => 9.6, 'minutes' => 17], 'pricing_context' => ['farm' => true],
            'prices' => [['profile' => 'farm', 'label' => 'Tisk u nás (PLA)', 'quantity' => 1, 'total' => 99, 'minutes' => 17]]]);
        $this->close();
        $guest = (string) $this->get('/c/lfa9iggn3hls')->assertOk()->getContent();
        $this->assertStringContainsString('"prices":[]', $guest);
        $this->assertStringContainsString('"minutes":17', $guest, 'the print time stays');
        $this->assertStringNotContainsString('"total":99', $guest);
        $this->assertStringNotContainsString('id="cta-farm"', $guest);
        $this->getJson('/api/calculations/lfa9iggn3hls')->assertOk()->assertJsonPath('calculation.prices', []);

        $this->actingAs($this->admin);
        $this->assertStringContainsString('"total":99', (string) $this->get('/c/lfa9iggn3hls')->assertOk()->getContent());
    }

    public function test_the_text_filter_leaves_out_prices_and_promises_and_offers_the_download(): void
    {
        $this->close();
        $this->assertSame('Čtvercový podtácek 100 mm: 26 g, 42 minut.', ClosedText::text('Čtvercový podtácek 100 mm: 26 g, 42 minut, 80 Kč.', 'cs'));
        $this->assertSame(__('closed.download', [], 'cs'), ClosedText::text('Vytiskneme ho, nebo si model zdarma stáhnete.', 'cs'));
        $this->assertSame('Busty podpěry nepotřebovaly.', ClosedText::text('Busty podpěry nepotřebovaly; kontrola v kalkulaci to ověří.', 'cs'));
        $this->assertSame('Panel weighs 27 g.', ClosedText::text('Panel weighs 27 g. It costs 100 CZK (about 4 EUR) from us.', 'en'));
        $this->assertSame('', ClosedText::text('Cenu vidíte předem.', 'cs'));
        $this->assertSame([], ClosedText::faq([['q' => 'Kolik to stojí?', 'a' => 'Model je zdarma.']], 'cs'));
        $this->assertSame([['q' => 'Jaký materiál?', 'a' => 'PLA.']], ClosedText::faq([['q' => 'Jaký materiál?', 'a' => 'PLA. Platíte jen tisk u nás.']], 'cs'));
        $this->assertSame([['name' => __('closed.download.step', [], 'cs'), 'text' => __('closed.download', [], 'cs')]], ClosedText::steps([['name' => 'Objednejte tisk, nebo stáhněte', 'text' => 'Zaplatíte kreditem.']], 'cs'));
        // an admin, and an open farm: nothing changes
        $this->actingAs($this->admin);
        $this->assertSame('Stojí 80 Kč.', ClosedText::text('Stojí 80 Kč.', 'cs'));
    }
}
