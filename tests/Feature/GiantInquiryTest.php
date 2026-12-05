<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\Wallet;
use App\Mail\FarmAdminAlert;
use App\Mail\GiantInquiryMail;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\GiantInquiry;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * A giant statue above the inquiry line (Roman, 5 Dec 2026, App\Domain\Tools\GiantInquiries): the page gets no price, the statue is not ordered
 * straight, the visitor's inquiry reaches the operator, one button sends the offer (an order of the cut, 60 % in advance, 40 % after the
 * delivery) by e-mail with a link that opens without signing in, and the statue may leave before the rest is paid.
 */
final class GiantInquiryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->admin = User::factory()->create();
        $this->admin->setRole(User::ROLE_ADMIN, true);
        $this->withoutMiddleware(ThrottleRequests::class);
        // the deposit line far above: the 60 % come from the inquiry line alone
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com',
            'farm.settings.giant_inquiry_from' => 3000, 'farm.settings.giant_deposit_from' => 10_000_000]);
    }

    /** The cut of a statue as the tool leaves it (GiantStatueTest::giantFile): three pieces, priced far above 3 000 Kč. */
    private function giantFile(?User $owner = null, float $volume = 7_000_000.0, ?AnonymousSession $guest = null): ModelFile
    {
        $path = sys_get_temp_dir().'/mp_giantq_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20);
        $request = $owner ? $this->actingAs($owner) : $this->withCredentials()->withUnencryptedCookie(AnonymousSession::COOKIE, (string) $guest?->token);
        $uuid = $request->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $f = ModelFile::where('uuid', $uuid)->firstOrFail();
        $piece = fn (string $n, float $v, array $box) => ['name' => $n, 'tris' => [0, 12], 'bbox' => [0, 0, 0, ...$box], 'volume_mm3' => $v, 'area_mm2' => $v / 8];
        $f->forceFill(['origin' => 'tool', 'origin_ref' => 'life_size', 'tool_params' => ['giant' => true, 'height_cm' => 180, 'parts' => ['piece_1', 'piece_2', 'pins'],
            'parts_bbox' => ['piece_1' => [230.0, 220.0, 120.0], 'piece_2' => [200.0, 200.0, 100.0], 'pins' => [40.0, 40.0, 25.0]],
            'pieces' => [$piece('piece_1', $volume, [230, 220, 120]), $piece('piece_2', $volume, [200, 200, 100]), $piece('pins', 90_000.0, [40, 40, 25])],
            'report' => ['map' => [['n' => 1, 'part' => 'piece_1', 'cell' => [0, 0, 0], 'layer' => 0], ['n' => 2, 'part' => 'piece_2', 'cell' => [0, 0, 1], 'layer' => 1]]],
        ]])->save();

        return $f->refresh();
    }

    private function ask(ModelFile $f, array $more = []): TestResponse
    {
        return $this->actingAs($this->user)->postJson('/api/giant/'.$f->uuid.'/inquiry', $more + ['email' => 'customer@example.com', 'name' => 'Jana', 'phone' => '777 123 456',
            'note' => 'Do zahrady, květen', 'consent' => true]);
    }

    public function test_above_the_line_the_page_gets_no_price_and_the_statue_is_not_ordered_straight(): void
    {
        $f = $this->giantFile($this->user);
        $quote = $this->actingAs($this->user)->getJson('/api/giant/'.$f->uuid.'/quote')->assertOk()->json('quote');
        $this->assertTrue($quote['inquiry']);
        $this->assertArrayNotHasKey('total', $quote);
        $this->assertArrayNotHasKey('deposit', $quote);
        $this->assertGreaterThan(0, $quote['days'], 'the days, the pieces and the weight stay');
        $this->assertSame(3, $quote['parts']);
        $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $f->uuid, 'from' => 'tool'])->assertStatus(422)->assertJsonPath('error', 'giant_inquiry');
        $this->assertSame(0, FarmOrder::count());
        // the page knows the words and the form
        $page = $this->actingAs($this->user)->get('/tools/giant')->assertOk();
        $page->assertSee('id="giant-inquiry"', false)->assertSee(__('giant.inquiry.send'))->assertSee('"giant.inquiry.go"', false);
    }

    public function test_below_the_line_the_price_shows_and_the_statue_is_ordered_as_ever(): void
    {
        $f = $this->giantFile($this->user);
        app(FarmSettings::class)->set('giant_inquiry_from', 10_000_000);
        $quote = $this->actingAs($this->user)->getJson('/api/giant/'.$f->uuid.'/quote')->assertOk()->json('quote');
        $this->assertFalse($quote['inquiry']);
        $this->assertGreaterThan(3000, $quote['total']);
        $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $f->uuid, 'from' => 'tool'])->assertCreated();
        // the setting at 0: never an inquiry
        app(FarmSettings::class)->set('giant_inquiry_from', 0);
        $this->assertFalse($this->actingAs($this->user)->getJson('/api/giant/'.$f->uuid.'/quote')->json('quote.inquiry'));
    }

    public function test_the_inquiry_reaches_the_operator_and_the_visitor_hears_it_arrived(): void
    {
        $f = $this->giantFile($this->user);
        $this->ask($f, ['consent' => false])->assertStatus(422);
        $this->ask($f)->assertCreated()->assertJsonPath('message', __('giant.inquiry.sent'));
        $this->ask($f)->assertCreated();                       // twice: one open inquiry per file and e-mail
        $inquiry = GiantInquiry::sole();
        $this->assertSame([GiantInquiry::STATUS_NEW, 'Jana', '777 123 456', $this->user->id], [$inquiry->status, $inquiry->name, $inquiry->phone, $inquiry->user_id]);
        $this->assertGreaterThan(3000, $inquiry->calc_czk);
        Mail::assertQueued(FarmAdminAlert::class, fn ($m) => $m->hasTo('farm@example.com') && str_contains($m->subjectLine, 'Poptávka velké sochy'));
        Mail::assertQueued(GiantInquiryMail::class, fn ($m) => $m->hasTo('customer@example.com') && $m->kind === 'received');
        // somebody else's cut: nothing
        $other = User::factory()->create();
        $this->actingAs($other)->postJson('/api/giant/'.$f->uuid.'/inquiry', ['email' => 'x@example.com', 'consent' => true])->assertNotFound();
        // the admin's list shows it with the calculated price and the button
        $this->actingAs($this->admin)->get('/admin/farm/giant-inquiries')->assertOk()->assertSee('customer@example.com')->assertSee('Odeslat nabídku')->assertDontSee('nejde spočítat');
    }

    public function test_the_offer_is_an_order_of_the_cut_sixty_percent_in_advance_and_the_rest_after_the_delivery(): void
    {
        $f = $this->giantFile($this->user);
        $this->ask($f)->assertCreated();
        $inquiry = GiantInquiry::sole();
        Queue::fake();
        $this->actingAs($this->admin)->post('/admin/farm/giant-inquiries/'.$inquiry->id.'/offer')->assertRedirect()->assertSessionHas('status');
        $inquiry->refresh();
        $this->assertSame(GiantInquiry::STATUS_OFFERED, $inquiry->status);
        $order = $inquiry->order;
        $this->assertNotNull($order);
        $this->assertSame([$this->user->id, $f->id], [$order->user_id, $order->model_file_id]);
        $this->assertTrue($order->isGiant());
        Mail::assertQueued(GiantInquiryMail::class, fn ($m) => $m->kind === 'offer' && $m->link !== null && str_contains($m->link, $order->token)
            && (float) $m->quote['total'] > 3000 && (float) $m->quote['deposit']['share'] === 0.6);
        // the offer's mail says the terms
        $mail = (new GiantInquiryMail($inquiry, 'offer', ['total' => 10000, 'currency' => 'CZK', 'deposit' => ['share' => 0.6, 'amount' => 6000], 'parts' => 3, 'days' => 4, 'parcel' => false], 'https://example.com/o'))->render();
        $this->assertStringContainsString('60 %', $mail);
        $this->assertStringContainsString('40 %', $mail);
        $this->assertStringContainsString('před odesláním nebo při osobním převzetí', $mail);
        $this->assertStringContainsString('záloha se nevrací', $mail);
        // sent again: the same order, the mail again
        $this->actingAs($this->admin)->post('/admin/farm/giant-inquiries/'.$inquiry->id.'/offer')->assertRedirect();
        $this->assertSame(1, FarmOrder::count());

        // the order page prices it with the deposit (the deposit line alone would not), the customer pays 60 %
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];
        app(Wallet::class)->adjust($this->user, 3 * (float) $color['total'] + 100, 'test', $this->user->id);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total']])->assertOk();
        $order->refresh();
        $deposit = $order->price['giant']['deposit'];
        $this->assertSame(0.6, (float) $deposit['share']);
        $this->assertEqualsWithDelta((float) $order->price_total - $deposit['amount'], $order->restDue(), 0.01);
        // done with the rest unpaid: it does not leave before the rest is paid (before shipping or at pickup, Roman 5 Dec 2026)
        $order->forceFill(['status' => FarmOrder::STATUS_DONE])->save();
        $this->assertFalse($order->canMoveTo(FarmOrder::STATUS_HANDED_OVER));
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/rest", ['expected' => $order->restDue()])->assertOk();
        $this->assertSame(0.0, $order->refresh()->restDue());
        $this->assertTrue($order->canMoveTo(FarmOrder::STATUS_HANDED_OVER));
    }

    public function test_a_guests_offer_opens_from_the_mail_without_signing_in(): void
    {
        $guest = AnonymousSession::start('127.0.0.1', 'test');
        $f = $this->giantFile(null, 7_000_000.0, $guest);          // uploaded by a guest: the anonymous session owns it
        $this->assertSame($guest->id, $f->anonymous_session_id);
        $this->withCredentials()->withUnencryptedCookie(AnonymousSession::COOKIE, $guest->token)->postJson('/api/giant/'.$f->uuid.'/inquiry', ['email' => 'guest@example.com', 'consent' => true])->assertCreated();
        $inquiry = GiantInquiry::sole();
        $this->assertNull($inquiry->user_id);
        $this->assertNotNull($inquiry->anonymous_session_id);
        Queue::fake();
        $this->actingAs($this->admin)->post('/admin/farm/giant-inquiries/'.$inquiry->id.'/offer')->assertRedirect()->assertSessionHas('status');
        $order = $inquiry->refresh()->order;
        $this->assertNull($order->user_id);
        $this->assertSame($inquiry->anonymous_session_id, $order->anonymous_session_id);
        $link = null;
        Mail::assertQueued(GiantInquiryMail::class, function ($m) use (&$link) {
            $link = $m->kind === 'offer' ? $m->link : $link;

            return $m->kind === 'offer' && $m->hasTo('guest@example.com');
        });
        // somebody with the mail and no cookie of the inquiry
        auth()->logout();
        $this->flushSession();
        $this->withUnencryptedCookie(AnonymousSession::COOKIE, 'other')->get($link)->assertOk();
        // the same page without the signature: not theirs
        $this->flushSession();
        $this->withUnencryptedCookie(AnonymousSession::COOKIE, 'other')->get(route('farm.orders.show', $order))->assertNotFound();
    }
}
