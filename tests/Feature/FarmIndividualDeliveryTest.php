<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Mail\FarmAdminAlert;
use App\Mail\FarmOrderStatus;
use App\Models\FarmOrder;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * "Domluvit individuálně" (Roman, 28 Nov 2026): a way of delivery the admin switches on next to pickup in person. The
 * customer leaves a phone and an e-mail, the operator gets a mail (even with the "paid" mails switched off) and agrees on
 * a pickup or a delivery; the paid order does not join the queue until the operator starts it. The order page also says
 * which colours a running slice is for.
 */
class FarmIndividualDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['farm.settings.admin_email' => 'farm@example.com']);
        app(FarmSettings::class)->set('delivery_modes', ['packeta_point', 'packeta_home', 'individual']);
        app(FarmSettings::class)->set('require_approval', false);
        $this->user = User::factory()->create(['email' => 'customer@example.com', 'name' => 'Jana Nováková']);
    }

    private function order(): FarmOrder
    {
        $path = sys_get_temp_dir().'/mp_individual_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'part.stl', null, null, true)])->assertCreated()->json('file.uuid');

        return FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
    }

    private function credit(int $amount): void
    {
        $this->actingAs($this->user)->post('/account/credit', ['amount' => $amount])->assertRedirect();
        $payment = Payment::latest('id')->firstOrFail();
        $this->postJson('/webhooks/payments/fake', ['ref' => $payment->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $this->user->refresh();
    }

    private function pay(FarmOrder $order, ?array $contact)
    {
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];

        return $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'individual', 'terms' => true, 'expected_total' => $color['total'], 'address' => $contact]);
    }

    /** @return list<FarmAdminAlert> */
    private function alerts(): array
    {
        return Mail::queued(FarmAdminAlert::class)->values()->all();
    }

    public function test_the_way_is_offered_only_when_the_admin_switched_it_on(): void
    {
        $order = $this->order();
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertContains('individual', $state['shipping']['modes']);
        // an exception the customer picks: never the way the page opens with
        $this->assertNotSame('individual', $state['delivery']);
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()
            ->assertSee('data-value="individual"', false)->assertSee('id="farm-individual"', false)->assertSee('name="contact[phone]"', false)
            ->assertSee('Domluvit individuálně')
            // the colours a running slice is for (farm.ts renderSliceColors)
            ->assertSee('id="farm-slice-colors"', false);

        app(FarmSettings::class)->set('delivery_modes', ['packeta_point', 'packeta_home']);
        $this->credit(1000);
        $this->pay($order, ['phone' => '+420 777 123 456', 'email' => 'jana@example.com'])->assertStatus(422)->assertJsonPath('error', 'delivery');
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->refresh()->status);
    }

    public function test_a_phone_and_an_e_mail_are_needed(): void
    {
        $order = $this->order();
        $this->credit(1000);
        $this->pay($order, null)->assertStatus(422)->assertJsonPath('error', 'delivery_contact');
        $this->pay($order, ['phone' => '123', 'email' => 'jana@example.com'])->assertStatus(422)->assertJsonPath('error', 'delivery_contact');
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->refresh()->status);
        Mail::assertNotQueued(FarmAdminAlert::class);
    }

    public function test_a_paid_order_waits_for_the_operator_who_gets_a_mail_with_the_contact(): void
    {
        // the "paid" mails switched off: this one still goes, it is a task for the operator
        app(FarmSettings::class)->set('notify_paid', false);
        $order = $this->order();
        $this->credit(1000);
        // no e-mail typed: the account's
        $state = $this->pay($order, ['name' => 'Jana Nováková', 'phone' => '+420 777 123 456'])->assertOk()->json();
        $order->refresh();

        // paid, not queued, although the farm does not ask for approvals
        $this->assertSame(FarmOrder::STATUS_PAID, $order->status);
        $this->assertSame('individual', $order->delivery);
        $this->assertSame(['name' => 'Jana Nováková', 'phone' => '+420 777 123 456', 'email' => 'customer@example.com'], $order->shipping_address);
        $this->assertEquals(0, (float) $order->shipping_price);
        $this->assertSame('individual', $state['queue']['blocked'] ?? null);
        $this->assertStringContainsString('+420 777 123 456', (string) $state['destination']);

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertSame('Nová zakázka '.$order->number.': zaplaceno, domluvit doručení se zákazníkem', $alerts[0]->subjectLine);
        $lines = implode(' | ', $alerts[0]->lines);
        $this->assertStringContainsString('Kontakt: tel. +420 777 123 456, e-mail customer@example.com', $lines);
        $this->assertStringContainsString('domluvte osobní odběr nebo dodání', $lines);
        $this->assertStringContainsString('Fronta: čeká, až ji po domluvě se zákazníkem spustíte v adminu', $lines);

        // the customer hears at once that we get in touch
        Mail::assertQueued(FarmOrderStatus::class, fn (FarmOrderStatus $m) => $m->status === 'paid_individual' && $m->hasTo('customer@example.com'));
        $mail = (new FarmOrderStatus($order, 'paid_individual'))->render();
        $this->assertStringContainsString('domluvíme předání', $mail);

        // the operator agrees and starts it: the order joins the queue
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get(route('admin.farm.orders.show', $order))->assertOk()
            ->assertSee('Domluveno se zákazníkem – spustit tisk')->assertSee('+420 777 123 456');
        $this->actingAs($admin)->post(route('admin.farm.orders.approve', $order))->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);
    }

    public function test_the_admin_switches_it_on_in_the_prices_and_rules(): void
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        app(FarmSettings::class)->set('delivery_modes', ['packeta_point', 'packeta_home']);
        $this->actingAs($admin)->get('/admin/farm/settings')->assertOk()->assertSee('name="delivery_modes[]" value="individual"', false)->assertSee('Domluvit individuálně');

        $settings = app(FarmSettings::class)->all();
        $form = ['topup_amounts' => implode(', ', $settings['topup_amounts']), 'qualities' => json_encode($settings['qualities']), 'strengths' => json_encode($settings['strengths']), 'delivery_modes' => ['packeta_point', 'individual']]
            + array_intersect_key($settings, array_flip(['hourly_rate', 'vat_percent', 'rounding', 'max_upload_mb', 'daily_slices_per_user', 'min_model_mm', 'bed_margin_mm', 'fixed_fee', 'min_price', 'topup_min', 'topup_max', 'generation_price', 'changeover_minutes', 'offline_after_seconds', 'terms_version', 'admin_email', 'shorts_publish_hour']));
        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['notify_paid' => 1, 'farm_open' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->app->forgetScopedInstances();
        $this->assertSame(['packeta_point', 'individual'], app(FarmSettings::class)->get('delivery_modes'));
    }
}
