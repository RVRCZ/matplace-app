<?php

namespace Tests\Feature;

use App\Domain\Farm\Wallet;
use App\Engines\Payment\FakeGateway;
use App\Jobs\PrepareFarmOrder;
use App\Mail\FarmAdminAlert;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * The price before the slice (docs/AN.md §27, Roman 1 Dec 2026): a waiting order shows its binding price at once, a
 * changed choice is priced again without a slice, the customer pays from the choices (credit or card, account or guest),
 * the slice runs after the payment and the print goes to the queue with the price paid; a slice much dearer than the
 * price paid waits for the operator, a slice that fails gives the money back, a statue keeps its tier. Both switches
 * on (the suite's default has the slice on demand off). Fake slicer, fake gateway, sync queue.
 */
final class FarmQuoteFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private AnonymousSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        FakeGateway::$refunds = [];
    }

    private function upload(float $size = 20.0): string
    {
        $path = sys_get_temp_dir().'/mp_quote_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, $size);

        return $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
    }

    /** The order of a cube of this size, or of a file uploaded already (its processing is a queued job: before any Queue::fake). */
    private function order(float|string $file = 20.0): FarmOrder
    {
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => is_string($file) ? $file : $this->upload($file)])->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    private function state(FarmOrder $order): array
    {
        return $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
    }

    private function credit(int $amount): void
    {
        $this->actingAs($this->user)->post('/account/credit', ['amount' => $amount])->assertRedirect();
        $this->bankConfirms(Payment::latest('id')->firstOrFail());
        $this->user->refresh();
    }

    private function bankConfirms(Payment $payment): void
    {
        $this->postJson('/webhooks/payments/fake', ['ref' => $payment->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
    }

    /** Paid from credit with what the page shows: the order's own colour, picked up in person. */
    private function pay(FarmOrder $order): TestResponse
    {
        $state = $this->state($order);
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];

        return $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total']]);
    }

    private function balance(): float
    {
        return app(Wallet::class)->balance($this->user->refresh())->amount;
    }

    /** The slice as a worker runs it (the queue is faked here to see the payment's own step). */
    private function slice(FarmOrder $order): void
    {
        app()->call([new PrepareFarmOrder($order->id), 'handle']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    public function test_a_waiting_order_shows_its_binding_price_at_once_and_nothing_is_sliced(): void
    {
        $uuid = $this->upload();
        Queue::fake();
        $order = $this->order($uuid)->refresh();

        $this->assertSame(FarmOrder::STATUS_AWAITING_CHOICES, $order->status);
        Queue::assertNotPushed(PrepareFarmOrder::class);
        $this->assertNull($order->gcode_path);
        $this->assertSame(0, (int) $order->slice_run);
        // the estimate and its price are on the order from the start
        $this->assertGreaterThan(0, $order->est_minutes);
        $this->assertGreaterThan(0, $order->est_grams);
        $this->assertSame(['minutes', 'grams', 'inputs'], array_keys($order->price['quote']));
        $this->assertGreaterThan(0, (float) $order->price_total);

        $state = $this->state($order);
        $this->assertSame('awaiting_choices', $state['status']);
        $this->assertTrue($state['quote']);
        $this->assertNull($state['estimate'], 'no range: the price itself');
        $this->assertSame($order->est_minutes, $state['minutes']);
        $this->assertEquals($order->price_total, $state['total']);
        $this->assertNotNull($state['shipping'], 'the delivery is chosen on the same page');
        $this->assertNotEmpty($state['colors']);
        foreach ($state['colors'] as $c) {
            $this->assertNotNull($c['total'], $c['name'].' has its price');
            $this->assertTrue($c['sliced'], 'nothing to recalculate for another colour');
        }
        // the page: the final price, no button asking for it
        $html = (string) $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()->getContent();
        $this->assertStringContainsString(__('farm.order.price_final'), $html);
        $this->assertStringContainsString(__('farm.order.step_material_hint_quote'), $html);
        Queue::assertNotPushed(PrepareFarmOrder::class);
    }

    public function test_a_changed_choice_changes_the_price_without_a_slice(): void
    {
        $uuid = $this->upload(40.0);
        Queue::fake();
        $order = $this->order($uuid);
        $before = $this->state($order);

        $r = $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'unit' => 'mm', 'copies' => 3, 'supports' => 'off', 'slot' => $before['slot']])->assertOk();

        Queue::assertNotPushed(PrepareFarmOrder::class);
        $this->assertSame('awaiting_choices', $r->json('status'));
        $this->assertSame(3, $r->json('copies'));
        $this->assertGreaterThan($before['total'], $r->json('total'));
        $this->assertGreaterThan($before['minutes'] * 2, $r->json('minutes'));
        $order->refresh();
        $this->assertSame(0, (int) $order->slice_run, 'no slice was asked for');
        $this->assertSame('off', $order->supports);
        $this->assertSame(3, $order->price['quote']['inputs']['copies']);
        $this->assertSame(1, $order->events()->count(), 'no "slice started" event');
        // a finer quality costs more again, still without a slice
        $fine = $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'fine', 'strength' => 'standard', 'unit' => 'mm', 'copies' => 3, 'supports' => 'off', 'slot' => $before['slot']])->assertOk();
        $this->assertGreaterThan($r->json('total'), $fine->json('total'));
        Queue::assertNotPushed(PrepareFarmOrder::class);
    }

    public function test_paid_from_credit_then_sliced_and_queued_with_the_price_paid(): void
    {
        $this->credit(1000);
        $order = $this->order();
        $quoted = (float) $order->refresh()->price_total;

        Queue::fake();
        $this->pay($order)->assertOk()->assertJsonPath('status', 'uploaded');
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_UPLOADED, $order->status);
        $this->assertSame('slicing', $order->stage);
        $this->assertNotNull($order->paid_at);
        $this->assertNotNull($order->number);
        $this->assertEquals($quoted, (float) $order->price_total);
        $this->assertArrayHasKey('quote', $order->price);
        $this->assertEqualsWithDelta(1000 - $quoted, $this->balance(), 0.001, 'the price is held');
        $this->assertSame(['awaiting_choices→paid', 'paid→uploaded'], $order->events()->get()->slice(1)->map(fn ($e) => $e->from.'→'.$e->to)->values()->all());
        $this->assertStringStartsWith('sliced after payment for ', (string) $order->events()->get()->last()->note);
        Queue::assertPushed(PrepareFarmOrder::class, 1);
        // the page after the payment says the print is being prepared (farm.ts, a paid order still being sliced)
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()->assertSee('farm.order.preparing_paid', false);
        Mail::assertQueued(FarmAdminAlert::class, fn ($m) => str_contains($m->subjectLine, Lang::get('farm.admin.mail.paid_slicing', ['number' => $order->number, 'printer' => $order->printer->name], 'cs')));

        // the slice: sliced → paid → queued, the price paid stays and the real one is kept next to it
        $this->slice($order);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status, (string) $order->error);
        $this->assertEquals($quoted, (float) $order->price_total);
        $this->assertArrayHasKey('sliced_total', $order->price);
        $this->assertArrayHasKey('sliced_print_total', $order->price);
        $this->assertArrayNotHasKey('hold', $order->price);
        $this->assertNotNull($order->gcode_path);
        $this->assertEqualsWithDelta(1000 - $quoted, $this->balance(), 0.001);
    }

    public function test_a_guest_pays_by_card_from_the_choices(): void
    {
        $path = sys_get_temp_dir().'/mp_quote_guest_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $this->withCredentials()->postJson('/api/uploads', ['file' => new UploadedFile($path, 'part.stl', null, null, true)])->assertCreated();
        $file = ModelFile::latest('id')->firstOrFail();
        $this->session = AnonymousSession::findOrFail($file->anonymous_session_id);
        $guest = fn () => $this->withCredentials()->withUnencryptedCookie(AnonymousSession::COOKIE, $this->session->token);
        $order = FarmOrder::where('token', basename($guest()->postJson('/farm/orders', ['file' => $file->uuid])->assertCreated()->json('url')))->firstOrFail();

        $state = $guest()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame('awaiting_choices', $state['status']);
        $this->assertTrue($state['quote']);
        $color = $state['colors'][0];
        $r = $guest()->postJson("/farm/orders/{$order->token}/checkout", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total'], 'email' => 'host@example.com'])->assertOk();
        $this->assertNotEmpty($r->json('checkout_url'));
        $this->assertSame(FarmOrder::STATUS_AWAITING_CHOICES, $order->refresh()->status, 'nothing happens before the bank says so');

        $this->bankConfirms(Payment::latest('id')->firstOrFail());
        $order->refresh();
        $this->assertSame('paid', Payment::latest('id')->first()->context['result']);
        $this->assertNotNull($order->user_id, 'the payment made the account');
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status, (string) $order->error);   // sliced after the payment (sync queue)
        $this->assertEquals($color['total'], (float) $order->price_total);
        $this->assertArrayHasKey('sliced_total', $order->price);
        $this->assertTrue($order->events()->where('note', 'like', 'sliced after payment%')->exists());
    }

    public function test_a_slice_much_dearer_than_the_price_paid_waits_for_the_operator(): void
    {
        // a quote far too low (minutes near nothing, no minimum price) and any dearer slice holds the order
        config(['farm.quote.minutes.intercept' => -10, 'farm.settings.min_price' => 0, 'farm.quote.hold_percent' => 0, 'farm.quote.hold_czk' => 0]);
        $this->credit(1000);
        $order = $this->order(40.0);
        $quoted = (float) $order->refresh()->price_total;

        $this->pay($order)->assertOk();
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_PAID, $order->status, 'held: not in the queue');
        $this->assertEquals($quoted, (float) $order->price_total, 'the customer pays what was promised');
        $this->assertGreaterThan($order->price['hold']['quoted'], $order->price['hold']['sliced']);
        $this->assertTrue($order->waitsForOperator(false));
        Mail::assertQueued(FarmAdminAlert::class, fn ($m) => str_contains($m->subjectLine, Lang::get('farm.admin.mail.paid_hold', ['number' => $order->number], 'cs')));

        // the admin page: both prices next to the buttons
        $admin = $this->admin();
        $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}")->assertOk()->assertSee('farm-quote-check', false)->assertSee('id="farm-approve"', false)
            ->assertSee(__('farm.admin.quote.title'));
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/approve")->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);
        $this->assertEquals($quoted, (float) $order->price_total);
    }

    public function test_dearer_by_the_share_but_not_by_the_crowns_goes_on(): void
    {
        // the same too low quote of a small cube (no fee, no minimum): well over 30 % dearer, but by less than 50 Kč
        config(['farm.quote.minutes.intercept' => -10, 'farm.settings.min_price' => 0, 'farm.settings.fixed_fee' => 0]);
        $this->credit(1000);
        $order = $this->order();
        $this->pay($order)->assertOk();
        $order->refresh();

        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status);
        $this->assertArrayNotHasKey('hold', $order->price);
        $this->assertGreaterThan((float) $order->price['print_total'] * 1.3, (float) $order->price['sliced_print_total']);
        $this->assertLessThan(50, (float) $order->price['sliced_print_total'] - (float) $order->price['print_total']);
    }

    public function test_a_failed_slice_after_the_payment_gives_the_money_back(): void
    {
        $this->credit(1000);
        $order = $this->order();
        Queue::fake();
        $this->pay($order)->assertOk();
        $this->assertLessThan(1000, $this->balance());

        // the model cannot be read after all
        $order->modelFile->forceFill(['status' => ModelFile::STATUS_FAILED, 'error' => 'broken'])->save();
        $this->slice($order);
        $order->refresh();

        $this->assertSame(FarmOrder::STATUS_FAILED, $order->status);
        $this->assertSame('file_unreadable', $order->error);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001, 'the money is back without the operator');
        $this->assertStringContainsString(__('farm.order.quote_failed_credit'), (string) $this->state($order)['error_text']);
    }

    public function test_a_statue_keeps_its_tier(): void
    {
        $uuid = $this->upload();
        $token = 'tok'.uniqid();
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $req = GenerationRequest::create(['token' => $token, 'type' => 'image', 'status' => 'done', 'description' => ['kind' => 'bust']]);
        $file->forceFill(['origin' => 'generated', 'origin_ref' => $token])->save();
        $req->forceFill(['result_model_file_id' => $file->id])->save();
        $order = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();

        $state = $this->state($order);
        $this->assertTrue($state['quote']);
        $this->assertEquals(490, $state['price']['print_total'], 'a bust up to 80 mm: the first tier');
        $this->assertSame('bust', $state['price']['statue']['kind']);
        foreach ($state['colors'] as $c) {
            $this->assertEquals(490, $c['price']['print_total']);
        }

        $this->credit(1000);
        $this->pay($order)->assertOk();
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status);
        $this->assertEquals(490, $order->price['print_total']);
        $this->assertEquals(490, $order->price['sliced_print_total'], 'the tier wins over the slice too');
    }

    public function test_with_the_switch_off_the_price_waits_for_the_slice_as_before(): void
    {
        config(['farm.quote_before_slice' => false]);
        $this->credit(1000);
        $order = $this->order();
        $state = $this->state($order);

        $this->assertFalse($state['quote']);
        $this->assertNull($state['total']);
        $this->assertNull($state['colors'][0]['total']);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => 100])
            ->assertStatus(422)->assertJsonPath('error', 'not_ready');
        $this->assertSame(FarmOrder::STATUS_AWAITING_CHOICES, $order->refresh()->status);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);
    }

    public function test_a_closed_farm_still_takes_the_payment_before_the_slice(): void
    {
        // Roman, 1 Dec 2026: a price shown before the slice is payable on a closed farm too; the slice runs and the
        // print waits in the queue until the farm opens
        $this->credit(1000);
        $order = $this->order();
        $quoted = (float) $order->refresh()->price_total;
        config(['farm.open' => false]);
        Queue::fake();
        $this->pay($order)->assertOk()->assertJsonPath('status', 'uploaded');
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_UPLOADED, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertEqualsWithDelta(1000 - $quoted, $this->balance(), 0.001, 'the price is held');
        Queue::assertPushed(PrepareFarmOrder::class, 1);
    }

    /**
     * A model nobody could print on one plate is not priced before the slice: the order waits for the slice as before the
     * quote. Order 599 (1 Dec 2026): a life-size statue cut into 42 pieces in one file, a mesh of 199 shells whose volume
     * came out as 185 m³; the estimate (38 tons) overflowed `est_grams` and the page failed on every load.
     */
    public function test_a_model_nobody_could_print_on_one_plate_waits_for_the_slice_as_before(): void
    {
        $order = $this->order();
        $this->assertTrue(\App\Domain\Farm\OrderService::quoting($order));
        $this->assertTrue($this->state($order)['quote']);

        $order->modelFile->forceFill(['bbox' => ['x' => 6020.99, 'y' => 141807.58, 'z' => 5733.36], 'volume_mm3' => 185475272068.34])->save();
        $order = $order->fresh();
        $before = (float) $order->est_grams;   // the cube's estimate from the order's making
        $this->assertFalse($order->quotable());
        $this->assertFalse(\App\Domain\Farm\OrderService::quoting($order));
        $state = $this->state($order);
        $this->assertFalse($state['quote']);
        $this->assertSame($before, (float) $order->fresh()->est_grams, 'the page wrote no estimate of the nonsense');
        $this->assertLessThan(100, $before);
        // the part's page keeps its range for such a file
        $this->assertNull(app(\App\Domain\Farm\OrderService::class)->quoteForFile($order->modelFile, $this->user, null));

        // merely big (a 500 mm piece, 12 litres) is still priced: the limits catch nonsense, not large prints
        $order->modelFile->forceFill(['bbox' => ['x' => 500, 'y' => 300, 'z' => 300], 'volume_mm3' => 12_000_000])->save();
        $this->assertTrue($order->fresh()->quotable());
    }
}
