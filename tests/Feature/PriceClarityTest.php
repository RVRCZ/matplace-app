<?php

namespace Tests\Feature;

use App\Console\Commands\BlogSync;
use App\Domain\Farm\FarmSettings;
use App\Models\Event;
use App\Models\ExitAnswer;
use App\Models\FarmOrder;
use App\Models\Post;
use App\Models\User;
use App\Support\SiteNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prices said before the order (Roman, 8 Dec 2026): texts that name statue prices and the free daily models read them from the
 * settings (App\Support\SiteNumbers), the new statue tiers, "+ doprava od 99 Kč" under a priced button, "Proč zatím neobjednáváte?" on the
 * order page.
 */
class PriceClarityTest extends TestCase
{
    use RefreshDatabase;

    private const NB = "\u{00A0}";

    protected function setUp(): void
    {
        parent::setUp();
        config(['farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'features.marketplace' => false,
            'ai.daily_limits.generate_guest' => 3, 'ai.daily_limits.generate_user' => 8]);
    }

    public function test_the_new_statue_tiers_are_the_default_and_the_pages_open_on_them(): void
    {
        $this->assertSame([[100, 490], [150, 690], [200, 990], [250, 1490]], config('farm.settings.statue_prices'));
        $this->assertSame([[80, 250], [120, 350], [160, 490], [210, 690]], config('farm.settings.trophy_series_prices'));
        // the pet opens at 150 mm: the second tier; the bust at 100 mm: the first tier (Roman 8 Dec 2026: the cheaper start)
        $this->assertSame(150, (int) config('ai.default_target_mm'));
        $this->get(route('tools.pet'))->assertOk()->assertSee('Soška na míru včetně modelu: 690'.self::NB.'Kč');
        $this->assertSame(100, (int) config('ai.bust_target_mm'));
        $this->get(route('tools.figure'))->assertOk()->assertSee('Soška na míru včetně modelu: 490'.self::NB.'Kč');
        // every tier is reachable with the 250 mm the size sliders end at
        foreach (['tools.figure', 'tools.pet'] as $route) {
            $this->get(route($route))->assertSee('max="250" step="5"', false);
        }
    }

    public function test_the_numbers_are_read_from_the_settings_in_the_pages_language_and_currency(): void
    {
        $n = SiteNumbers::all();
        $this->assertSame('do 10'.self::NB.'cm 490'.self::NB.'Kč, do 15'.self::NB.'cm 690'.self::NB.'Kč, do 20'.self::NB.'cm 990'.self::NB.'Kč a do 25'.self::NB.'cm 1'.self::NB.'490'.self::NB.'Kč', $n['statue_tiers']);
        $this->assertSame(['3', '8', '99'.self::NB.'Kč', '490'.self::NB.'Kč', '250'.self::NB.'Kč'], [$n['guest'], $n['account'], $n['ship_from'], $n['statue_from'], $n['trophy_from']]);

        app()->setLocale('en');
        $this->assertSame('up to 10'.self::NB.'cm €19.60', explode(',', SiteNumbers::all()['statue_tiers'])[0]);
        $this->assertSame('€4.00', SiteNumbers::all()['ship_from']);

        app()->setLocale('cs');
        app(FarmSettings::class)->set('statue_prices', [[125, 500]]);
        $this->assertSame('do 12,5'.self::NB.'cm 500'.self::NB.'Kč', SiteNumbers::all()['statue_tiers']);
        // only parcels that are switched on: the cheapest at home is then the door
        app(FarmSettings::class)->set('delivery_modes', ['packeta_home', 'pickup']);
        $this->assertSame('149'.self::NB.'Kč', SiteNumbers::all()['ship_from']);
    }

    public function test_tool_texts_and_landing_questions_name_todays_prices_and_limits(): void
    {
        $figure = $this->get(route('tools.figure'))->assertOk()->assertSee('(3 bez účtu, 8 s účtem)')->assertSee('Denně 3 bez účtu a 8 s účtem.')
            ->assertSee('do 10'.self::NB.'cm 490'.self::NB.'Kč, do 15'.self::NB.'cm 690'.self::NB.'Kč', false)->getContent();
        $this->assertStringNotContainsString('jeden model denně', $figure);
        $this->assertStringNotContainsString('do 8 cm 490', $figure);
        $this->assertStringNotContainsString(':statue_tiers', $figure);
        $this->assertStringNotContainsString(':guest', $figure);

        $pet = $this->get(route('tools.pet'))->assertOk()->assertSee('v denním limitu (3 bez účtu, 8 s účtem)')->getContent();
        $this->assertStringNotContainsString('jedna denně bez účtu', $pet);
        $this->assertStringContainsString('1'.self::NB.'490'.self::NB.'Kč (za kus, bez dopravy)', $pet);

        $trophy = $this->get(route('tools.trophy'))->assertOk()->assertSee('pevnou cenu podle výšky figury: do 8'.self::NB.'cm 250'.self::NB.'Kč', false)->getContent();
        $this->assertStringNotContainsString('ukáže slevu', $trophy);

        // a setting changed in the admin changes the texts at once
        app(FarmSettings::class)->set('statue_prices', [[100, 590]]);
        $this->get(route('tools.pet'))->assertSee('do 10'.self::NB.'cm 590'.self::NB.'Kč', false);
        config(['ai.daily_limits.generate_guest' => 5]);
        $this->get(route('tools.figure'))->assertSee('(5 bez účtu, 8 s účtem)');

        foreach (['en' => ['up to 10', 'cm €23.60', '(5 without an account, 8 with one)'], 'es' => ['hasta 10', 'cm 23,60', '(5 sin cuenta, 8 con cuenta)']] as $lang => $words) {
            $html = $this->get('/'.$lang.'/tools/pet-figurine')->assertOk()->getContent();
            foreach ($words as $w) {
                $this->assertStringContainsString($w, $html, $lang);
            }
            $this->assertStringNotContainsString(':statue_tiers', $html);
        }
    }

    public function test_a_blog_article_renders_the_price_table_and_the_numbers_and_leaves_other_braces(): void
    {
        $post = Post::create(['slug' => 'test-ceny', 'title' => ['cs' => 'Ceny'], 'body' => ['cs' => "Zdarma {guest} bez účtu, {account} s účtem, doprava {cz_point}, {nic}.\n\n[prices: statue]\n\n[prices: trophy]\n"], 'format' => Post::FORMAT_MARKDOWN, 'published_at' => now()->subDay()]);
        $html = $post->html('cs');
        $this->assertStringContainsString('Zdarma 3 bez účtu, 8 s účtem, doprava 99'.self::NB.'Kč, {nic}.', $html);
        $this->assertStringContainsString('<table data-blog-prices="statue">', $html);
        $this->assertStringContainsString('<td>do 25'.self::NB.'cm</td><td class="num">1'.self::NB.'490'.self::NB.'Kč</td>', $html);
        $this->assertStringContainsString('<table data-blog-prices="trophy">', $html);
        $this->assertStringNotContainsString('MPEMBED', $html);
        // no tiers: no table
        app(FarmSettings::class)->set('statue_prices', []);
        $this->assertStringNotContainsString('data-blog-prices="statue"', $post->fresh()->html('cs'));
    }

    public function test_the_bust_and_pet_article_in_the_repository_names_no_stale_price_or_limit(): void
    {
        $article = BlogSync::parse((string) file_get_contents(resource_path('blog/cs/figurka-z-fotky-busta-a-mazlicek.md')));
        $post = Post::create(['slug' => 'figurka-z-fotky-busta-a-mazlicek', 'title' => ['cs' => $article['title']], 'body' => ['cs' => $article['body']], 'format' => Post::FORMAT_MARKDOWN, 'published_at' => now()->subDay()]);
        $html = $this->get(route('blog.show', $post))->assertOk()->assertSee('data-blog-prices="statue"', false)->assertSee('3 bez účtu, 8 s účtem')->getContent();
        foreach (['130 Kč', '200 Kč', 'jeden model denně', '{guest}', '[prices'] as $stale) {
            $this->assertStringNotContainsString($stale, $html, $stale);
        }
        // the other Czech articles: no bust for 99 / 130 / 200 Kč and no "jeden model denně" left
        foreach (BlogSync::files() as $slug => $path) {
            $text = (string) file_get_contents($path);
            $this->assertDoesNotMatchRegularExpression('/[Bb]ust[ay][^.\n]*\b(99|130|200) Kč|jeden model denně/u', $text, $slug);
        }
    }

    public function test_the_migration_rewrites_the_database_only_bust_article_in_three_languages(): void
    {
        $bodies = [];
        foreach (['cs' => '', 'en' => '.en', 'es' => '.es'] as $lang => $suffix) {
            // the export starts with a comment of its header; the body in the database does not
            $bodies[$lang] = (string) preg_replace('/\A<!--.*?-->\n/s', '', (string) file_get_contents(resource_path('blog/cs/_import/jak-vznika-busta-z-fotky'.$suffix.'.md')));
            $this->assertStringContainsString('99', $bodies[$lang]);
        }
        $post = Post::create(['slug' => 'jak-vznika-busta-z-fotky', 'title' => ['cs' => 'Jak vzniká busta z fotky', 'en' => 'How a bust is made from a photo', 'es' => 'Cómo se hace un busto'], 'body' => $bodies, 'format' => Post::FORMAT_MARKDOWN, 'published_at' => now()->subDay()]);

        (require database_path('migrations/2026_12_08_100000_blog_bust_prices_from_settings.php'))->up();
        $post->refresh();

        foreach (['cs' => ['Denně {guest} bez účtu', 'Busty, které jsme tiskli'], 'en' => ['{guest} a day without an account', 'The busts we printed'], 'es' => ['{guest} al día sin cuenta', 'Los bustos que imprimimos']] as $lang => $words) {
            $body = $post->body[$lang];
            $this->assertStringContainsString('[prices: statue]', $body, $lang);
            foreach ($words as $w) {
                $this->assertStringContainsString($w, $body, $lang);
            }
            foreach (['| 99', '130 ', '200 ', 'One model a day', 'Un modelo al día', 'Jeden model denně'] as $stale) {
                $this->assertStringNotContainsString($stale, $body, $lang.': '.$stale);
            }
        }
        $this->get('/en/blog/jak-vznika-busta-z-fotky')->assertOk()->assertSee('Price per piece')->assertSee('3 a day without an account')->assertSee('€19.60')->assertDontSee('130 CZK');

        // run again: nothing left to change, nothing breaks
        $before = $post->fresh()->body;
        (require database_path('migrations/2026_12_08_100000_blog_bust_prices_from_settings.php'))->up();
        $this->assertSame($before, $post->fresh()->body);
    }

    public function test_a_priced_go_button_carries_the_cheapest_delivery_and_the_phone_bar_repeats_it(): void
    {
        foreach (['tools.figure', 'tools.pet', 'tools.trophy'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('id="tool-go-shipping"', $html, $route);
            $this->assertStringContainsString('data-buy-prefix="Objednat za"', $html);
            $this->assertStringContainsString('+ doprava od 99'.self::NB.'Kč', $html);
            $this->assertStringContainsString('data-sub-from="tool-go-shipping"', $html);
            // the page rule of ToolPageTest: one main button besides the phone's bar (the photo pages have "Vytvořit model" too; the
            // trophy page's window has its own steps); the line adds none
            if ($route !== 'tools.trophy') {
                $this->assertSame(str_contains($html, 'id="figure-create"') ? 2 : 1, substr_count((string) preg_replace('/<div[^>]*data-action-bar.*?data-bar-button[^>]*>/s', '', $html), 'class="btn-primary'), $route);
            }
        }
        $this->get('/en/tools/pet-figurine')->assertSee('+ delivery from €4.00')->assertSee('data-buy-prefix="Order for"', false);
        $this->get('/es/tools/pet-figurine')->assertSee('+ envío desde 4,00'.self::NB.'€');

        // no farm for this visitor: no price on the button, no line
        config(['farm.open' => false]);
        $this->get(route('tools.pet'))->assertOk()->assertDontSee('id="tool-go-shipping"', false);
    }

    public function test_an_unpaid_order_shows_the_question_bar_instead_of_the_window(): void
    {
        config(['features.exit_survey' => true]);
        $order = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_SLICED]);
        $page = $this->actingAs($order->user)->get(route('farm.orders.show', $order))->assertOk()
            ->assertSee('id="order-question"', false)->assertSee('data-order="'.$order->token.'"', false)
            ->assertSeeInOrder(['Zajímá nás váš názor', 'Proč zatím neobjednáváte?'])->assertDontSee('id="exit-survey"', false)->getContent();
        foreach (['Je to na mě drahé', 'Doprava je drahá', 'Chci jinou barvu', 'Jen se dívám', 'Něco jiného'] as $i => $word) {
            $this->assertStringContainsString('data-oq-reason="'.ExitAnswer::ON_ORDER_QUESTION[$i].'" class="chip">'.$word.'</button>', $page);
        }
        // its own switch, independent of the exit survey's
        config(['features.order_question' => false]);
        $this->actingAs($order->user)->get(route('farm.orders.show', $order))->assertDontSee('id="order-question"', false);
        config(['features.order_question' => true, 'features.exit_survey' => false]);
        $this->actingAs($order->user)->get(route('farm.orders.show', $order))->assertSee('id="order-question"', false);

        // paid: nothing to ask
        $paid = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_QUEUED, 'user_id' => $order->user_id]);
        $this->actingAs($order->user)->get(route('farm.orders.show', $paid))->assertOk()->assertDontSee('id="order-question"', false);

        // answered once: never again on that order, a second answer is not kept
        $ref = $this->postJson('/api/exit', ['reason' => 'color', 'page' => 'order', 'trigger' => 'question', 'ms' => 31000, 'order' => $order->token])->assertOk()->json('ref');
        $this->postJson('/api/exit', ['reason' => 'price', 'page' => 'order', 'trigger' => 'question', 'order' => $order->token])->assertOk()->assertJson(['ref' => $ref]);
        $this->assertSame(1, ExitAnswer::count());
        $this->assertSame(['color', 'question'], [ExitAnswer::sole()->reason, ExitAnswer::sole()->trigger]);
        $this->actingAs($order->user)->get(route('farm.orders.show', $order))->assertDontSee('id="order-question"', false);

        // "Něco jiného" and its words join the same answer
        $other = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_AWAITING_CHOICES]);
        $ref = $this->postJson('/api/exit', ['reason' => 'other', 'page' => 'order', 'trigger' => 'question', 'order' => $other->token])->json('ref');
        $this->postJson('/api/exit', ['reason' => 'other', 'page' => 'order', 'trigger' => 'question', 'order' => $other->token, 'ref' => $ref, 'text' => 'Chci ho větší'])->assertOk();
        $this->assertSame('Chci ho větší', ExitAnswer::where('ref', $ref)->sole()->text);

        // the staff never
        $fresh = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_SLICED]);
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get(route('farm.orders.show', $fresh))->assertOk()->assertDontSee('id="order-question"', false);
    }

    public function test_a_closed_question_is_kept_apart_and_the_admin_sees_the_counts(): void
    {
        $order = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_SLICED]);
        // "closed" belongs to the question only
        $this->postJson('/api/exit', ['reason' => 'closed', 'page' => 'order', 'order' => $order->token])->assertStatus(422);
        $this->post('/api/step', ['tool' => 'order', 'step' => 'oq_seen'])->assertNoContent();
        $this->post('/api/step', ['tool' => 'order', 'step' => 'oq_seen'])->assertNoContent();
        $this->postJson('/api/exit', ['reason' => 'closed', 'page' => 'order', 'trigger' => 'question', 'order' => $order->token])->assertOk();
        $this->assertSame(0, Event::where('type', 'exit_answer')->count(), 'closing says nothing about why');
        $this->actingAs($order->user)->get(route('farm.orders.show', $order))->assertDontSee('id="order-question"', false);

        $priced = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_SLICED]);
        $this->postJson('/api/exit', ['reason' => 'delivery', 'page' => 'order', 'trigger' => 'question', 'order' => $priced->token])->assertOk();

        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $html = $this->actingAs($admin)->get('/admin/farm/exits')->assertOk()->assertSee('Proč zatím neobjednáváte?')
            ->assertSee('doprava nebo termín nevyhovuje')->assertSee('objednávka, otázka pod cenou')->getContent();
        $this->assertMatchesRegularExpression('/zobrazena <strong>2×<\/strong>, odpovědělo <strong>1<\/strong> \(50 %\), zavřelo bez odpovědi 1/u', $html);
        $this->assertStringNotContainsString('zavřel otázku bez odpovědi', $html, 'a closed question is no answer in the list');
    }
}
