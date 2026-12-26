<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Sales\SalesPrices;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapData;
use App\Jobs\BuildMap;
use App\Mail\SalesOfferAnswerMail;
use App\Mail\SalesOfferMail;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\SalesOffer;
use App\Models\User;
use App\Support\CuzkCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Field salespeople's offers of municipality models (docs/W.md section 17): who may open what, the price by the price list and its
 * discount edges, sending (the mail's content), the recipient's public page and its two answers, the state in one tap, the admin's
 * overview and export. The survey's aerial photograph is a made-up picture (Http::fake); no model is built (Queue::fake), nothing paid.
 */
final class SalesOffersTest extends TestCase
{
    use RefreshDatabase;

    /** Štěnovice, 1 km on a 250 mm plate: the offer of the walk */
    private const STENOVICE = ['type' => 'place', 'area' => 'window', 'side' => '1000', 'plate' => '250', 'ground' => '1.5', 'lat' => 49.671178, 'lon' => 13.399234, 'trees' => true, 'monuments' => false, 'place' => 'Štěnovice'];

    private User $seller;

    private User $other;

    private User $admin;

    private User $plain;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('local');
        Mail::fake();
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['maps.compositions' => false, 'farm.settings.admin_email' => 'office@example.com']);
        MapData::$root = storage_path('framework/testing/maps-sales');
        File::deleteDirectory(MapData::$root);
        Http::preventStrayRequests();
        // the survey's aerial photograph: a plain green picture of the size asked for
        Http::fake(['ags.cuzk.cz/*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            [$w, $h] = array_map('intval', explode(',', (string) ($q['size'] ?? '600,600')));
            $im = imagecreatetruecolor(max(1, $w), max(1, $h));
            imagefill($im, 0, 0, imagecolorallocate($im, 104, 138, 88));
            ob_start();
            imagejpeg($im, null, 80);

            return Http::response((string) ob_get_clean(), 200, ['Content-Type' => 'image/jpeg']);
        }]);
        $this->seller = User::factory()->create(['name' => 'Petra Obchodní', 'email' => 'petra@example.com', 'phone' => '+420 777 111 222']);
        $this->seller->setRole(User::ROLE_SALES, true);
        $this->other = User::factory()->create(['name' => 'Jan Druhý', 'email' => 'jan@example.com']);
        $this->other->setRole(User::ROLE_SALES, true);
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->setRole(User::ROLE_ADMIN, true);
        $this->plain = User::factory()->create();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(MapData::root());
        MapData::$root = null;
        parent::tearDown();
    }

    private function confirmPrices(array $over = []): void
    {
        app(FarmSettings::class)->set(SalesPrices::KEY, array_replace((array) config('farm.settings.'.SalesPrices::KEY), ['confirmed' => true], $over));
    }

    private function offerForm(array $more = [], array $params = []): array
    {
        return $more + [
            'params' => json_encode($params + self::STENOVICE), 'place_name' => 'Štěnovice', 'municipality' => 'Obec Štěnovice', 'contact_name' => 'Ing. Marie Starostová',
            'contact_role' => 'starostka', 'email' => 'starostka@stenovice.example', 'phone' => '377 000 000', 'message' => 'Děkuji za dnešní schůzku.', 'note' => 'volat po obecní radě',
            'next_step_on' => now()->addWeek()->toDateString(),
        ];
    }

    private function send(User $as, array $more = [], array $params = []): TestResponse
    {
        return $this->actingAs($as)->post('/nabidky', $this->offerForm(['action' => 'send'] + $more, $params));
    }

    private function sentOffer(?User $as = null): SalesOffer
    {
        $this->confirmPrices();
        $this->send($as ?? $this->seller)->assertRedirect(route('sales.offers.index'));

        return SalesOffer::latest('id')->firstOrFail();
    }

    public function test_only_salespeople_and_admins_see_the_offers_and_a_salesperson_sees_nothing_of_the_admin(): void
    {
        $this->get('/nabidky')->assertRedirect(route('login'));
        $this->get('/nabidky/nova')->assertRedirect(route('login'));
        $this->actingAs($this->plain)->get('/nabidky')->assertForbidden();
        $this->actingAs($this->plain)->get('/nabidky/nova')->assertForbidden();
        $this->actingAs($this->plain)->postJson('/api/sales/price', ['params' => self::STENOVICE])->assertForbidden();
        $this->actingAs($this->plain)->post('/nabidky', $this->offerForm())->assertForbidden();
        $this->assertStringNotContainsString('data-sales-nav', $this->actingAs($this->plain)->get('/account')->getContent());

        foreach ([$this->seller, $this->admin] as $who) {
            $this->actingAs($who)->get('/nabidky')->assertOk()->assertSee(__('sales.list.new'));
            $this->actingAs($who)->get('/nabidky/nova')->assertOk()->assertSee('id="sales-form"', false)->assertSee(__('sales.form.send'));
            $this->assertStringContainsString('data-sales-nav', $this->actingAs($who)->get('/account')->getContent());
        }
        // the salesperson: nothing of the farm or the admin
        foreach (['/admin/sales', '/admin/sales/prices', '/admin/farm', '/admin/users', '/admin/farm/giant-inquiries'] as $url) {
            $this->actingAs($this->seller)->get($url)->assertRedirect(route('account'));
        }
        $this->actingAs($this->admin)->get('/admin/sales')->assertOk();
        $this->actingAs($this->admin)->get('/admin/sales/prices')->assertOk();
        // the admin marks a salesperson on the users screen
        $this->actingAs($this->admin)->post(route('admin.users.role', $this->plain), ['role' => 'salesperson', 'enabled' => 1])->assertRedirect();
        $this->assertTrue($this->plain->fresh()->canSell());
        $this->actingAs($this->plain->fresh())->get('/nabidky')->assertOk();
        $this->actingAs($this->admin)->post(route('admin.users.role', $this->plain), ['role' => 'salesperson', 'enabled' => 0]);
        $this->actingAs($this->plain->fresh())->get('/nabidky')->assertForbidden();
    }

    public function test_a_salesperson_cannot_open_or_change_another_salesperson_s_offer(): void
    {
        $theirs = $this->sentOffer($this->other);
        $this->actingAs($this->seller)->get(route('sales.offers.show', $theirs))->assertForbidden();
        $this->actingAs($this->seller)->post(route('sales.offers.update', $theirs), $this->offerForm())->assertForbidden();
        $this->actingAs($this->seller)->post(route('sales.offers.state', $theirs), ['status' => 'ordered'])->assertForbidden();
        $this->actingAs($this->seller)->post(route('sales.offers.resend', $theirs))->assertForbidden();
        $this->assertSame('sent', $theirs->fresh()->status);
        $this->actingAs($this->seller)->get('/nabidky')->assertOk()->assertDontSee('data-offer="'.$theirs->id.'"', false);
        // the admin opens it
        $this->actingAs($this->admin)->get(route('sales.offers.show', $theirs))->assertOk()->assertSee('Obec Štěnovice');
    }

    public function test_the_public_still_gets_no_compositions_while_salespeople_do(): void
    {
        $tiles = ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '1'] + self::STENOVICE];
        $this->postJson('/api/tools/map/preview', $tiles)->assertNotFound();
        $this->postJson('/api/tools/map', $tiles)->assertNotFound();
        $this->actingAs($this->plain)->postJson('/api/tools/map/preview', $tiles)->assertNotFound();
        $this->actingAs($this->plain)->postJson('/api/tools/map', ['params' => ['area' => 'village'] + self::STENOVICE])->assertNotFound();
        $this->assertSame(0, ModelFile::count());
        // the public page offers the one window only; the salespeople and the admins keep the choice (Roman, 11 Dec 2026)
        $count = fn (User $u): int => substr_count((string) $this->actingAs($u)->get('/tools/map')->getContent(), 'data-choice="area"');
        $this->assertSame([1, 3], [$count($this->plain), $count($this->seller)]);
        if (! app(MapBuilder::class)->available()) {
            $this->markTestSkipped('The map tool needs Python with manifold3d.');
        }
        // a salesperson previews and builds a composition (no daily limit for them)
        $this->actingAs($this->seller)->postJson('/api/tools/map/preview', $tiles)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        for ($i = 0; $i < MapBuilder::DAILY['user'] + 1; $i++) {
            $this->actingAs($this->seller)->postJson('/api/tools/map', $tiles)->assertCreated();
        }
        Queue::assertPushed(BuildMap::class, MapBuilder::DAILY['user'] + 1);
        $this->assertSame('rect', ModelFile::latest('id')->first()->tool_params['area']);
    }

    public function test_the_price_by_the_list_and_the_edges_of_its_discounts(): void
    {
        $this->confirmPrices(['tile' => ['180' => 1000, '250' => 2000, '350' => 3000], 'discounts' => [[4, 5], [9, 10], [16, 15]], 'frame' => 700, 'label' => 300, 'vat_percent' => 21]);
        $prices = app(SalesPrices::class);
        foreach ([1 => 0, 3 => 0, 4 => 5, 8 => 5, 9 => 10, 15 => 10, 16 => 15] as $tiles => $pct) {
            $q = $prices->quote(250, $tiles);
            $this->assertSame((float) $pct, $q['discount_percent'], "$tiles tiles");
            $this->assertSame(round(2000 * $tiles * (1 - $pct / 100)), $q['net'], "$tiles tiles");
        }
        $q = $prices->quote(180, 4, true, true);
        $this->assertSame([4000.0, 200.0, 700.0, 300.0, 4800.0, 1008.0, 5808.0], [$q['tiles_total'], $q['discount'], $q['frame'], $q['label'], $q['net'], $q['vat'], $q['gross']]);
        $this->assertSame(1000.0, $prices->quote(123, 1)['unit'], 'an unknown plate is the smallest');

        // the page's price at once: a rectangle of 2 × 2 tiles is four tiles, 5 % off
        $r = $this->actingAs($this->seller)->postJson('/api/sales/price', ['params' => ['area' => 'rect', 'cols' => '2', 'rows' => '2', 'side' => '250'] + self::STENOVICE, 'frame' => true])->assertOk();
        $this->assertSame([4, 5, 8000, 400, 700, 8300], [$r->json('price.tiles'), (int) $r->json('price.discount_percent'), (int) $r->json('price.tiles_total'), (int) $r->json('price.discount'), (int) $r->json('price.frame'), (int) $r->json('price.net')]);
        $this->assertSame([2, 2, 500, 500], [$r->json('facts.cols'), $r->json('facts.rows'), $r->json('facts.assembled.x'), $r->json('facts.assembled.y')]);
        // one window of 1 km is one tile
        $this->assertSame(1, $this->actingAs($this->seller)->postJson('/api/sales/price', ['params' => self::STENOVICE])->assertOk()->json('price.tiles'));
    }

    public function test_a_side_of_its_own_is_priced_and_its_facts_follow_it(): void
    {
        $this->confirmPrices(['tile' => ['180' => 1000, '250' => 2000, '350' => 3000]]);
        $r = $this->actingAs($this->seller)->postJson('/api/sales/price', ['params' => ['side' => '1230'] + self::STENOVICE])->assertOk();
        $this->assertSame([1, 2000, 1230, '1 : 4 900'], [$r->json('price.tiles'), (int) $r->json('price.net'), $r->json('facts.side_m'), $r->json('facts.scale')]);
        // beyond the range it is clamped; the preset 750 is one tile too
        $this->assertSame(MapBuilder::OWN_SIDE['max'], $this->actingAs($this->seller)->postJson('/api/sales/price', ['params' => ['side' => '9000'] + self::STENOVICE])->assertOk()->json('facts.side_m'));
        $this->assertSame(750, $this->actingAs($this->seller)->postJson('/api/sales/price', ['params' => ['side' => '750'] + self::STENOVICE])->assertOk()->json('facts.side_m'));
        // the form offers it, and an offer saved with it opens with it picked
        $this->actingAs($this->seller)->get(route('sales.offers.create'))->assertOk()->assertSee('id="so-side-own"', false)->assertSee('value="750"', false);
        $this->actingAs($this->seller)->post('/nabidky', $this->offerForm(['action' => 'save'], ['side' => '1230']))->assertRedirect();
        $offer = SalesOffer::latest('id')->firstOrFail();
        $this->assertSame('1230', $offer->params['side']);
        $this->actingAs($this->seller)->get(route('sales.offers.show', $offer))->assertOk()->assertSee('id="so-side-own-pick" checked', false);
    }

    public function test_sending_stores_the_price_builds_the_model_and_mails_the_offer(): void
    {
        // the shipped list is a placeholder: nothing goes out before the admin confirms it
        $this->send($this->seller)->assertRedirect()->assertSessionHas('error', __('sales.error.placeholder'));
        $draft = SalesOffer::firstOrFail();
        $this->assertSame(['draft', null], [$draft->status, $draft->sent_at]);
        Mail::assertNothingQueued();
        $this->actingAs($this->seller)->get('/nabidky/nova')->assertSee('data-sales-placeholder', false);

        $this->confirmPrices();
        $this->actingAs($this->seller)->post(route('sales.offers.resend', $draft))->assertRedirect();
        $offer = $draft->fresh();
        $this->assertSame('sent', $offer->status);
        $this->assertNotNull($offer->sent_at);
        $this->assertSame(now()->addDays(30)->toDateString(), $offer->valid_until->toDateString());
        $this->assertSame([1, 250, 1000, 'window'], [$offer->tiles, $offer->plate_mm, $offer->side_m, $offer->area]);
        $this->assertSame(4900.0, $offer->price_net);
        $this->assertSame(5929.0, $offer->price_gross);
        $this->assertSame('', $offer->params['name'], 'no name strip: the label is a priced item');
        // the model behind the public page, built in the queue as the salesperson's map
        $this->assertNotNull($offer->modelFile);
        $this->assertSame([$this->seller->id, 'map', 1000], [$offer->modelFile->owner_user_id, $offer->modelFile->kind(), (int) $offer->modelFile->tool_params['side']]);
        Queue::assertPushed(BuildMap::class, 1);
        Storage::disk('local')->assertExists('sales_offers/'.$offer->token.'/aerial.jpg');

        Mail::assertQueued(SalesOfferMail::class, function (SalesOfferMail $m) use ($offer) {
            $html = $m->render();
            $this->assertTrue($m->hasTo('starostka@stenovice.example'));
            $this->assertTrue($m->hasReplyTo('petra@example.com'));
            $this->assertSame(__('sales.mail.subject', ['place' => 'Obec Štěnovice']), $m->envelope()->subject);
            foreach (['Dobrý den, Ing. Marie Starostová', 'Děkuji za dnešní schůzku.', 'území 1000 × 1000 m kolem místa Štěnovice', 'jeden díl 250 × 250 mm', "1\u{00A0}:\u{00A0}4\u{00A0}000",
                "4\u{00A0}900", "5\u{00A0}929", 'DPH 21 %', $offer->valid_until->format('j. n. Y'), 'do 4 týdnů od objednávky', 'Petra Obchodní', 'petra@example.com', '+420 777 111 222',
                e($offer->publicUrl()), route('sales.public.picture', $offer->token), CuzkCredit::line(), 'ČÚZK, '.now()->year, 'data upravena (3D model)', e(CuzkCredit::TERMS)] as $needle) {
                $this->assertStringContainsString($needle, $html, $needle);
            }
            // no promise of a human designer, no "farm in Prague", the internal note never leaves
            foreach (['designér', 'Praze', 'Praha', 'volat po obecní radě'] as $never) {
                $this->assertStringNotContainsString($never, $html, $never);
            }

            return true;
        });
        // the list and the offer itself
        $this->actingAs($this->seller)->get('/nabidky')->assertOk()->assertSee('Obec Štěnovice')->assertSee(__('sales.status.sent'))->assertSee('data-copy="'.$offer->publicUrl().'"', false);

        // sent again: the price it was sent with stays, even when the list changes
        $this->confirmPrices(['tile' => ['180' => 1, '250' => 1, '350' => 1]]);
        $this->actingAs($this->seller)->post(route('sales.offers.resend', $offer))->assertRedirect()->assertSessionHas('status');
        $this->assertSame([2, 4900.0], [$offer->fresh()->sent_count, $offer->fresh()->price_net]);
        Mail::assertQueued(SalesOfferMail::class, 2);
        Queue::assertPushed(BuildMap::class, 1);
        $this->assertSame(0, FarmOrder::count());
    }

    public function test_a_built_model_of_the_salesperson_is_the_offer_s_model_only_when_it_fits(): void
    {
        $this->confirmPrices();
        $model = fn (User $owner, array $params) => ModelFile::create(['uuid' => (string) Str::uuid(), 'owner_user_id' => $owner->id, 'original_name' => 'map.stl', 'ext' => 'stl', 'mime' => 'model/stl',
            'size_bytes' => 1, 'sha256' => '', 'storage_path' => 'files/x/original.stl', 'origin' => 'tool', 'origin_ref' => 'map', 'status' => ModelFile::STATUS_READY,
            'tool_params' => MapBuilder::clean($params + self::STENOVICE) + ['notes' => ['method' => 'measured']]]);
        $mine = $model($this->seller, ['cols' => '2']);           // the map page's default columns of a single window: no matter
        $this->send($this->seller, ['model' => $mine->uuid]);
        $this->assertSame($mine->id, SalesOffer::latest('id')->first()->model_file_id);
        Queue::assertNothingPushed();
        foreach ([$model($this->other, []), $model($this->seller, ['side' => '500']), $model($this->seller, ['name' => 'Štěnovice'])] as $wrong) {
            $this->send($this->seller, ['model' => $wrong->uuid]);
            $this->assertNotSame($wrong->id, SalesOffer::latest('id')->first()->model_file_id);
        }
        Queue::assertPushed(BuildMap::class, 3);
    }

    public function test_the_public_page_and_the_two_answers(): void
    {
        $offer = $this->sentOffer();
        $this->get('/nabidka/'.str_repeat('a', 48))->assertNotFound();
        $draft = SalesOffer::create(['user_id' => $this->seller->id, 'place_name' => 'X', 'lat' => 49.7, 'lon' => 13.4, 'params' => [], 'municipality' => 'X', 'price' => []]);
        $this->get($draft->publicUrl())->assertNotFound();

        $html = $this->get($offer->publicUrl())->assertOk()->getContent();
        foreach (['Obec Štěnovice', "5\u{00A0}929", __('sales.public.interested.button'), __('sales.public.declined.button'), 'Petra Obchodní', CuzkCredit::line(), e(CuzkCredit::TERMS), 'noindex'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString(__('sales.public.building'), $html, 'the model is still being built: the picture until then');
        $this->get(route('sales.public.picture', $offer->token))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(route('sales.public.model', $offer->token))->assertNotFound();

        // "Máme zájem" with the invoice details
        $this->post(route('sales.public.interested', $offer->token), ['message' => 'Chceme na úřad do zasedačky.', 'invoice' => ['name' => 'Obec Štěnovice', 'ico' => '00257257', 'address' => 'Čižická 15, Štěnovice', 'contact' => 'M. Starostová']])
            ->assertRedirect($offer->publicUrl())->assertSessionHas('status', __('sales.public.thanks.interested'));
        $offer->refresh();
        $this->assertSame(['interested', 'interested', '00257257', null], [$offer->status, $offer->response, $offer->invoice['ico'], $offer->handled_at]);
        $this->assertTrue($offer->waiting());
        Mail::assertQueued(SalesOfferAnswerMail::class, fn (SalesOfferAnswerMail $m) => $m->hasTo('office@example.com') && str_contains($m->render(), '00257257') && str_contains($m->render(), 'Chceme na úřad'));
        Mail::assertQueued(SalesOfferAnswerMail::class, fn (SalesOfferAnswerMail $m) => $m->hasTo('petra@example.com'));
        $this->assertSame(0, FarmOrder::count(), 'no farm order is made by itself');
        $this->post(route('sales.public.interested', $offer->token), ['invoice' => ['ico' => 'abc']])->assertSessionHasErrors('invoice.ico');
        // the admin sees it waiting; "Vyřízeno" clears it
        $this->actingAs($this->admin)->get('/admin/sales')->assertOk()->assertSee('k vyřízení');
        $this->actingAs($this->admin)->post(route('admin.sales.handled', $offer))->assertRedirect();
        $this->assertFalse($offer->fresh()->waiting());

        // "Zatím ne"
        auth()->logout();
        $this->post(route('sales.public.declined', $offer->token), ['message' => 'Rozpočet až na jaře.'])->assertRedirect();
        $this->assertSame(['declined', 'declined', 'Rozpočet až na jaře.'], [$offer->fresh()->status, $offer->fresh()->response, $offer->fresh()->response_message]);
        Mail::assertQueued(SalesOfferAnswerMail::class, 4);
        // an ordered offer stays ordered whatever is clicked
        $offer->forceFill(['status' => 'ordered'])->save();
        $this->post(route('sales.public.interested', $offer->token))->assertRedirect();
        $this->assertSame('ordered', $offer->fresh()->status);
        $this->get($offer->publicUrl())->assertOk()->assertSee(__('sales.public.ordered'));
    }

    public function test_the_state_in_one_tap_the_note_and_the_next_step(): void
    {
        $offer = $this->sentOffer();
        foreach (SalesOffer::SETTABLE as $status) {
            $this->actingAs($this->seller)->post(route('sales.offers.state', $offer), ['status' => $status])->assertRedirect();
            $this->assertSame($status, $offer->fresh()->status);
        }
        $this->actingAs($this->seller)->post(route('sales.offers.state', $offer), ['status' => 'considering', 'note' => 'zavolat 15.', 'next_step_on' => '2026-12-15'])->assertRedirect();
        $this->assertSame(['considering', 'zavolat 15.', '2026-12-15'], [$offer->fresh()->status, $offer->fresh()->note, $offer->fresh()->next_step_on->toDateString()]);
        $this->actingAs($this->seller)->post(route('sales.offers.state', $offer), ['status' => 'nonsense'])->assertSessionHasErrors('status');
        $this->actingAs($this->seller)->post(route('sales.offers.state', $offer), ['status' => 'draft'])->assertSessionHasErrors('status');
        // a draft has no state to tap yet
        $this->actingAs($this->seller)->post('/nabidky', $this->offerForm(['action' => 'save']))->assertRedirect();
        $draft = SalesOffer::latest('id')->first();
        $this->assertSame('draft', $draft->status);
        $this->actingAs($this->seller)->post(route('sales.offers.state', $draft), ['status' => 'interested'])->assertSessionHas('error');
        $this->assertSame('draft', $draft->fresh()->status);
        // the longest state fits its column (SQLite would hide an overflow MariaDB refuses)
        $this->assertLessThanOrEqual(24, max(array_map('strlen', SalesOffer::STATUSES)));
        $this->assertSame('considering', SalesOffer::where('status', 'considering')->first()?->status);
    }

    public function test_the_admin_overview_its_filters_totals_and_export_and_the_price_list(): void
    {
        $a = $this->sentOffer($this->seller);
        $b = $this->sentOffer($this->other);
        $this->actingAs($this->seller)->post('/nabidky', $this->offerForm(['action' => 'save', 'municipality' => 'Obec Rozpracovaná']));
        $b->forceFill(['status' => 'ordered'])->save();
        $this->post(route('sales.public.interested', $a->token));

        $html = $this->actingAs($this->admin)->get('/admin/sales')->assertOk()->getContent();
        $this->assertStringContainsString('data-seller="'.$this->seller->id.'"', $html);
        $this->assertStringContainsString('Obec Rozpracovaná', $html);
        $this->assertMatchesRegularExpression('~data-seller="'.$this->seller->id.'"><td[^>]*>Petra Obchodní</td><td>2</td><td>1</td><td>1</td><td>0</td>~', $html);
        $this->assertMatchesRegularExpression('~data-seller="'.$this->other->id.'"><td[^>]*>Jan Druhý</td><td>1</td><td>1</td><td>1</td><td>1</td>~', $html);
        $only = $this->actingAs($this->admin)->get('/admin/sales?user='.$this->other->id)->getContent();
        $this->assertStringNotContainsString('data-offer="'.$a->id.'"', $only);
        $this->assertStringContainsString('data-offer="'.$b->id.'"', $only);
        $this->assertStringNotContainsString('data-offer="'.$b->id.'"', $this->actingAs($this->admin)->get('/admin/sales?status=interested')->getContent());
        $this->assertStringNotContainsString('data-offer="'.$a->id.'"', $this->actingAs($this->admin)->get('/admin/sales?from='.now()->addDay()->toDateString())->getContent());

        $csv = $this->actingAs($this->admin)->get('/admin/sales/export.csv?status=interested')->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('obchodník;stav', $csv);
        $this->assertStringContainsString('"Petra Obchodní";interested;ano;"Obec Štěnovice"', $csv);
        $this->assertStringNotContainsString('Jan Druhý', $csv);
        $this->actingAs($this->seller)->get('/admin/sales/export.csv')->assertRedirect(route('account'));

        // the price list: saved, confirmed or not, the discounts written as pairs
        $form = ['tile' => ['180' => 2500, '250' => 4500, '350' => 7000], 'discounts' => '3:4, 10:12', 'frame' => 900, 'label' => 400, 'vat_percent' => 21, 'valid_days' => 14, 'delivery' => 'do 3 týdnů', 'vat_note' => 'Bez DPH.'];
        $this->actingAs($this->admin)->post('/admin/sales/prices', $form)->assertRedirect();
        $list = app(SalesPrices::class)->list();
        $this->assertSame([4500.0, [[3, 4.0], [10, 12.0]], 14, false], [$list['tile']['250'], $list['discounts'], $list['valid_days'], $list['confirmed']]);
        $this->actingAs($this->admin)->get('/admin/sales/prices')->assertSee('PLACEHOLDER');
        $this->actingAs($this->admin)->post('/admin/sales/prices', $form + ['confirmed' => 1])->assertRedirect();
        $this->assertTrue(app(SalesPrices::class)->confirmed());
        $this->actingAs($this->admin)->get('/admin/sales/prices')->assertDontSee('data-placeholder', false);
        $this->actingAs($this->admin)->post('/admin/sales/prices', ['discounts' => 'lots'] + $form)->assertSessionHas('error');
        $this->actingAs($this->seller)->post('/admin/sales/prices', $form)->assertRedirect(route('account'));
    }
}
