<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\Shipping;
use App\Jobs\PrepareFarmOrder;
use App\Mail\FarmAdminAlert;
use App\Mail\FarmOrderStatus;
use App\Models\FarmOrder;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Dopisem do schránky" (Roman, 1 Dec 2026, docs/AN.md §28): an ordinary letter without tracking, within Czechia, offered to
 * an order by its numbers alone. Paid like a parcel with an address, judged again after the slice, posted by the operator
 * without any carrier. Price before the slice on, fake slicer and gateway, sync queue.
 */
final class FarmLetterShippingTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESS = ['name' => 'Jana Nováková', 'street' => 'Dlouhá 12', 'city' => 'Plzeň', 'zip' => '301 00', 'country' => 'CZ'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        app(FarmSettings::class)->set('delivery_modes', ['packeta_point', 'packeta_home', 'letter']);
        app(FarmSettings::class)->set('require_approval', false);
        $this->user = User::factory()->create(['email' => 'customer@example.com', 'name' => 'Jana Nováková']);
    }

    /** A box of these sides as a binary STL, uploaded and ordered: the order waits priced before the slice. */
    private function order(float $x, float $y, float $z): FarmOrder
    {
        $v = [[0, 0, 0], [$x, 0, 0], [$x, $y, 0], [0, $y, 0], [0, 0, $z], [$x, 0, $z], [$x, $y, $z], [0, $y, $z]];
        $faces = [[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [2, 3, 7], [2, 7, 6], [0, 4, 7], [0, 7, 3], [1, 2, 6], [1, 6, 5]];
        $stl = str_pad('box', 80, "\0").pack('V', count($faces));
        foreach ($faces as [$a, $b, $c]) {
            $stl .= pack('f3', 0, 0, 0).pack('f3', ...$v[$a]).pack('f3', ...$v[$b]).pack('f3', ...$v[$c]).pack('v', 0);
        }
        $path = sys_get_temp_dir().'/mp_letter_'.uniqid().'.stl';
        file_put_contents($path, $stl);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'box.stl', null, null, true)])->assertCreated()->json('file.uuid');

        return FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
    }

    private function keyring(): FarmOrder
    {
        return $this->order(50, 30, 4);
    }

    private function state(FarmOrder $order): array
    {
        return $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
    }

    private function slot(FarmOrder $order): int
    {
        $state = $this->state($order);

        return (int) (collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0])['slot'];
    }

    private function credit(int $amount = 1000): void
    {
        $this->actingAs($this->user)->post('/account/credit', ['amount' => $amount])->assertRedirect();
        $this->postJson('/webhooks/payments/fake', ['ref' => Payment::latest('id')->firstOrFail()->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $this->user->refresh();
    }

    private function pay(FarmOrder $order, ?array $address = self::ADDRESS, ?float $total = null): TestResponse
    {
        $slot = $this->slot($order);
        $total ??= (float) $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/quote", ['slot' => $slot, 'delivery' => 'letter', 'country' => 'CZ'])->assertOk()->json('total');

        return $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $slot, 'delivery' => 'letter', 'terms' => true, 'expected_total' => $total, 'address' => $address]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    /** Paid with a letter, sliced and brought to "done" by the operator's moves. */
    private function printed(): FarmOrder
    {
        $this->credit();
        $order = $this->keyring();
        $this->pay($order)->assertOk();
        $flow = app(OrderFlow::class);
        $flow->move($order->refresh(), FarmOrder::STATUS_PRINTING, 'admin');
        $flow->move($order, FarmOrder::STATUS_DONE, 'admin');

        return $order->refresh();
    }

    public function test_a_flat_light_print_is_offered_a_letter_within_czechia_only(): void
    {
        $order = $this->keyring();
        $state = $this->state($order);
        $this->assertTrue($state['quote']);
        $this->assertContains('letter', $state['shipping']['modes']);
        $this->assertEquals(39, $state['shipping']['countries']['CZ']['letter']);
        $this->assertSame('letter', $state['delivery'], 'the page opens with the cheapest way');
        foreach ($state['shipping']['countries'] as $code => $c) {
            $this->assertSame($code === 'CZ', $c['letter'] !== null, $code);
        }
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/quote", ['slot' => $this->slot($order), 'delivery' => 'letter', 'country' => 'SK'])->assertStatus(422);
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()->assertSee('data-value="letter"', false)->assertSee('Dopisem do schránky')->assertSee('id="farm-letter-hint"', false);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function orders(): array
    {
        return [
            'three pieces' => [['copies' => 3, 'est_grams' => 21], true],
            'four pieces' => [['copies' => 4, 'est_grams' => 20], false],
            'too heavy with the envelope' => [['copies' => 3, 'est_grams' => 25.5], false],
            'just light enough' => [['copies' => 1, 'est_grams' => 25], true],
            'grams not known' => [['est_grams' => null], false],
            'an agreed handover' => [['delivery' => 'individual'], false],
            'parts on plates of their own' => [['by_parts' => true], false],
            'parts together on one plate' => [['by_parts' => true, 'slice_params' => ['one_plate' => true]], true],
            'a statue is too thick' => [['check' => ['piece_dims' => ['x' => 40, 'y' => 45, 'z' => 80]]], false],
            'a sign is too long' => [['check' => ['piece_dims' => ['x' => 240, 'y' => 40, 'z' => 3]]], false],
            'too wide' => [['check' => ['piece_dims' => ['x' => 160, 'y' => 160, 'z' => 2]]], false],
            'standing on its edge' => [['check' => ['piece_dims' => ['x' => 4, 'y' => 60, 'z' => 90]]], true],
            'bigger by its scale' => [['scale' => 5], false],
            // three thick pieces that neither fit beside one another nor on one another
            'a thick stack' => [['copies' => 3, 'check' => ['piece_dims' => ['x' => 140, 'y' => 120, 'z' => 10]]], false],
            'a thin stack' => [['copies' => 3, 'check' => ['piece_dims' => ['x' => 140, 'y' => 120, 'z' => 4]]], true],
            // the purge of a plate of several colours stays here: 6 cm³ of PLA weigh 7.4 g, whatever the plate used
            'several colours' => [['est_grams' => 60, 'slice_result' => ['changes' => 4, 'filament_grams' => [30, 30]]], true],
            'one colour that heavy' => [['est_grams' => 60], false],
        ];
    }

    #[DataProvider('orders')]
    public function test_what_fits_a_letter(array $changes, bool $fits): void
    {
        $order = $this->keyring();
        $order->forceFill($changes);
        $this->assertSame($fits, app(Shipping::class)->letterFits($order));
    }

    public function test_the_way_is_not_offered_while_the_farm_does_not_offer_it(): void
    {
        app(FarmSettings::class)->set('delivery_modes', ['packeta_point', 'packeta_home']);
        $order = $this->keyring();
        $state = $this->state($order);
        $this->assertNotContains('letter', $state['shipping']['modes']);
        $this->assertNull($state['shipping']['countries']['CZ']['letter']);
        $this->credit();
        $this->pay($order, self::ADDRESS, 1)->assertStatus(422)->assertJsonPath('error', 'delivery');
        $this->assertNotContains('letter', config('farm.settings.delivery_modes'), 'the admin switches it on');
    }

    public function test_a_letter_needs_an_address_and_no_phone(): void
    {
        $this->credit();
        $order = $this->keyring();
        foreach ([null, ['name' => 'Jana', 'country' => 'CZ'], ['zip' => ''] + self::ADDRESS] as $address) {
            $r = $this->pay($order, $address)->assertStatus(422);
            $this->assertContains($r->json('error'), ['delivery_address', 'delivery_country']);
        }
        $this->pay($order, ['country' => 'SK'] + self::ADDRESS)->assertStatus(422)->assertJsonPath('error', 'delivery_country');
        $this->assertNull($order->refresh()->paid_at);

        $this->pay($order)->assertOk();
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status);
        $this->assertSame('letter', $order->delivery);
        $this->assertEquals(39, (float) $order->shipping_price);
        $this->assertEquals(39, (float) $order->price['shipping']);
        $this->assertEqualsWithDelta((float) $order->price['print_total'] + 39, (float) $order->price_total, 0.01);
        $this->assertSame('Dlouhá 12', $order->shipping_address['street']);
        $this->assertArrayNotHasKey('carrier_id', $order->shipping_address);
        $this->assertStringContainsString('dopisem do schránky: Jana Nováková, Dlouhá 12, 301 00 Plzeň', (string) $this->state($order)['destination']);
    }

    public function test_a_print_that_does_not_fit_is_refused(): void
    {
        $this->credit();
        $order = $this->order(40, 40, 40);
        $state = $this->state($order);
        $this->assertNull($state['shipping']['countries']['CZ']['letter']);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/quote", ['slot' => $this->slot($order), 'delivery' => 'letter', 'country' => 'CZ'])->assertStatus(422)->assertJsonPath('error', 'delivery_letter');
        $this->pay($order, self::ADDRESS, 1)->assertStatus(422)->assertJsonPath('error', 'delivery_letter');
    }

    public function test_a_slice_too_heavy_for_the_letter_waits_for_the_operator_who_sends_a_parcel(): void
    {
        // the "paid" mails switched off: this one still goes, it is a task for the operator
        app(FarmSettings::class)->set('notify_paid', false);
        $this->credit();
        $order = $this->keyring();
        // the estimate fits and is paid for; the slice then weighs more than the letter may
        Queue::fake();
        $this->pay($order)->assertOk();
        $letter = app(Shipping::class)->letter();
        app(FarmSettings::class)->set('letter', ['max_g' => 16.0] + $letter);
        app()->call([new PrepareFarmOrder($order->id), 'handle']);
        $order->refresh();

        $this->assertSame(FarmOrder::STATUS_PAID, $order->status, 'held: not in the queue');
        $this->assertTrue($order->waitsForOperator(false));
        $this->assertGreaterThan(16, $order->price['hold_letter']['grams']);
        Mail::assertQueued(FarmAdminAlert::class, fn ($m) => str_contains($m->subjectLine, 'do dopisu se nevejde') && str_contains(implode(' ', $m->lines), 'změňte na balík'));

        $admin = $this->admin();
        $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}")->assertOk()->assertSee('id="farm-letter"', false)->assertSee(__('farm.admin.letter.parcel'))->assertSee('id="farm-approve"', false);
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/letter-parcel")->assertSessionHas('status');
        $order->refresh();
        $this->assertSame('packeta_home', $order->delivery);
        $this->assertNotEmpty($order->shipping_address['carrier_id']);
        $this->assertEquals(39, (float) $order->shipping_price, 'the customer pays nothing more');
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/approve")->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);
        // a parcel cannot be turned into one again
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/letter-parcel")->assertSessionHas('error');
    }

    public function test_the_operator_prints_the_address_and_posts_it(): void
    {
        $order = $this->printed();
        $this->assertSame(__('farm.status.done_parcel'), $order->statusText());
        Mail::assertQueued(FarmOrderStatus::class, fn (FarmOrderStatus $m) => $m->status === FarmOrder::STATUS_DONE);
        (new FarmOrderStatus($order, FarmOrder::STATUS_DONE))->assertSeeInText('obyčejným dopisem')->assertDontSeeInText('sledování zásilky');
        Mail::assertQueued(FarmAdminAlert::class, fn ($m) => str_contains(implode(' ', $m->lines), 'Odesláno dopisem'));

        $admin = $this->admin();
        $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}")->assertOk()->assertSee(__('farm.admin.letter.sent'))->assertSee('Dlouhá 12')
            ->assertDontSee(route('admin.farm.orders.ship', $order).'"', false);
        $pdf = $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}/letter.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        // nothing is announced to a carrier for a letter
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/ship")->assertSessionHas('error');

        Mail::fake();
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/ship-letter")->assertSessionHas('status');
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_HANDED_OVER, $order->status);
        $this->assertNotNull($order->shipped_at);
        $this->assertNull($order->packeta_packet_id);
        $this->assertNull($order->tracking_url);
        Mail::assertQueued(FarmOrderStatus::class, 1);
        (new FarmOrderStatus($order, FarmOrder::STATUS_HANDED_OVER))->assertHasSubject('Zakázka '.$order->number.' je odeslaná dopisem')->assertSeeInText('nemá sledovací číslo')->assertDontSeeInText('Sledovat zásilku');
        $this->assertStringContainsString('odesláno dopisem dne '.now()->timezone(config('app.timezone'))->format('j. n. Y').', bez sledovacího čísla', (string) $this->state($order)['destination']);
        $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}")->assertOk()->assertSee('bez sledovacího čísla');
        // a second press changes nothing
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/ship-letter")->assertSessionHas('error');
    }

    public function test_the_page_opens_with_the_last_letter_only_when_this_print_fits_one(): void
    {
        $this->printed();
        $this->assertSame('letter', $this->state($this->keyring())['delivery']);
        $this->assertNotSame('letter', $this->state($this->order(40, 40, 40))['delivery']);
    }

    public function test_the_admin_sets_the_price_and_the_limits(): void
    {
        $admin = $this->admin();
        $page = $this->actingAs($admin)->get('/admin/farm/settings')->assertOk()->assertSee('name="delivery_modes[]" value="letter"', false)->assertSee('name="letter[CZK]"', false)->assertSee('name="letter_return"', false);
        $this->assertStringContainsString('value="39"', (string) $page->getContent());
        app(FarmSettings::class)->set('letter', ['CZK' => 45.0, 'max_g' => 30.0]);
        $order = $this->keyring();
        $this->assertEquals(45, $this->state($order)['shipping']['countries']['CZ']['letter']);
        $order->forceFill(['est_grams' => 16]);
        $this->assertFalse(app(Shipping::class)->letterFits($order), '31 g with the envelope');
        $this->assertSame(1.6, (float) app(Shipping::class)->price('letter', 'CZ', 0, 'EUR')->amount, 'what is not set keeps its default');
    }
}
