<?php

namespace Tests\Feature;

use App\Mail\GenerationReady;
use App\Models\Event;
use App\Models\GenerationRequest;
use App\Models\User;
use App\Support\Sms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Send me the result" by e-mail or by a text message, in the box under the viewer (Roman, 19 Dec 2026; docs/X.md §10.4).
 */
class NotifyContactTest extends TestCase
{
    use RefreshDatabase;

    private function gate(): void
    {
        config(['services.sms.login' => 'farm', 'services.sms.password' => 'secret', 'services.sms.enabled' => true]);
    }

    public function test_a_phone_number_is_read_as_the_gate_wants_it(): void
    {
        $this->assertSame('420777123456', Sms::number('777 123 456'));
        $this->assertSame('420777123456', Sms::number('+420 777-123-456'));
        $this->assertSame('420777123456', Sms::number('00420777123456'));
        $this->assertSame('420602111222', Sms::number('420602111222'));
        $this->assertSame('421903123456', Sms::number('+421 903 123 456'));
        $this->assertSame('491701234567', Sms::number('+49 170 1234567'));
        $this->assertNull(Sms::number('222 123 456'), 'a Czech land line takes no message');
        $this->assertNull(Sms::number('12345'));
        $this->assertNull(Sms::number('jana@example.com'));
        $this->assertNull(Sms::number('777 123 45x'));
        $this->assertNull(Sms::number(''));
        $this->assertFalse(Sms::configured(), 'no login, no text messages');
        $this->gate();
        $this->assertTrue(Sms::configured());
        config(['services.sms.enabled' => false]);
        $this->assertFalse(Sms::configured());
    }

    public function test_a_visitor_leaves_a_phone_and_gets_one_text_message_with_the_link(): void
    {
        Mail::fake();
        $this->gate();
        $sent = [];
        Http::preventStrayRequests();
        Http::fake(['smsgateapi.sms-sluzba.cz/*' => function (Request $r) use (&$sent) {
            $sent[] = $r->data() ?: [];
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $sent[count($sent) - 1] = $q;

            return Http::response('200', 200);
        }]);
        $running = GenerationRequest::create(['token' => 'tok123running', 'type' => 'image', 'status' => 'running', 'description' => ['kind' => 'pet']]);
        $this->postJson('/api/generate/tok123running/notify', ['contact' => '12345'])->assertStatus(422);
        $this->postJson('/api/generate/tok123running/notify', ['contact' => '777 123 456'])->assertOk()->assertJson(['ok' => true]);
        $running->refresh();
        $this->assertSame('420777123456', $running->notify_phone);
        $this->assertNull($running->notify_email);
        $this->assertSame('sms', Event::where('type', 'notify')->firstOrFail()->meta['step']);

        GenerationReady::sendFor($running);
        $this->assertSame([], $sent, 'nothing goes out before the model is done');
        $running->update(['status' => 'done']);
        GenerationReady::sendFor($running);
        GenerationReady::sendFor($running->refresh());
        $this->assertCount(1, $sent, 'one message, never a second');
        $this->assertSame('+420777123456', $sent[0]['number']);
        $this->assertSame('farm', $sent[0]['login']);
        $this->assertStringContainsString('generation=tok123running', $sent[0]['text']);
        $this->assertStringContainsString('hotovy', $sent[0]['text']);
        $this->assertSame($sent[0]['text'], Str::ascii($sent[0]['text']), 'no diacritics for the gate');
        $this->assertSame('420777123456', $running->notify_phone, 'the number waits for the one offer');
        $this->assertNotNull($running->notified_at);
        Mail::assertNothingQueued();
    }

    public function test_the_same_field_still_takes_an_e_mail_and_without_the_gate_a_phone_is_refused(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        $running = GenerationRequest::create(['token' => 'tok456running', 'type' => 'image', 'status' => 'running', 'description' => ['kind' => 'bust']]);
        // no login of the gate: the page offers no phone, and a number sent all the same is no e-mail
        $this->postJson('/api/generate/tok456running/notify', ['contact' => '777 123 456'])->assertStatus(422);
        $this->postJson('/api/generate/tok456running/notify', ['contact' => 'jana@example.com'])->assertOk();
        $this->assertSame('jana@example.com', $running->refresh()->notify_email);
        $this->assertSame('mail', Event::where('type', 'notify')->firstOrFail()->meta['step']);
        // the page before this change sent `email`
        $this->postJson('/api/generate/tok456running/notify', ['email' => 'petr@example.com'])->assertOk();
        $this->assertSame('petr@example.com', $running->refresh()->notify_email);
        $running->update(['status' => 'done']);
        GenerationReady::sendFor($running);
        Mail::assertQueued(GenerationReady::class, fn (GenerationReady $m) => $m->hasTo('petr@example.com'));
        $this->assertSame('petr@example.com', $running->notify_email);
        // a gate that refuses or does not answer never breaks the run
        $this->gate();
        Http::fake(['smsgateapi.sms-sluzba.cz/*' => Http::response('402 Nedostatecny kredit', 200)]);
        $this->assertFalse(Sms::send('777123456', 'x'));
    }

    public function test_the_pages_show_the_field_for_a_phone_only_with_the_gate(): void
    {
        foreach (['tools.pet', 'tools.figure'] as $tool) {
            $url = route((string) config($tool.'.route'));
            $page = $this->get($url)->assertOk();
            $page->assertSee('id="figure-notify"', false)->assertSee(__('figure.notify.lead'))->assertDontSee(__('figure.notify.contact'));
        }
        $this->gate();
        $page = $this->get(route((string) config('tools.pet.route')))->assertOk();
        $page->assertSee(__('figure.notify.lead.sms'))->assertSee(__('figure.notify.contact'))->assertSee(__('figure.notify.consent.sms'))->assertSee('data-phone="1"', false);
        foreach (['cs', 'en', 'es'] as $locale) {
            foreach (['figure.notify.lead.sms', 'figure.notify.contact', 'figure.notify.consent.sms', 'figure.sms.ready'] as $key) {
                $this->assertNotSame($key, __($key, [], $locale), $key.' '.$locale);
            }
            $this->assertLessThanOrEqual(160, mb_strlen(__('figure.sms.ready', ['url' => 'https://matplace.com/en/tools/pet-figurine?generation=abcdefghijkl'], $locale)), 'one text message');
        }
    }

    public function test_a_model_that_failed_says_so_once_and_forgets_the_contact(): void
    {
        Mail::fake();
        $this->gate();
        $sent = [];
        Http::fake(['smsgateapi.sms-sluzba.cz/*' => function (Request $r) use (&$sent) {
            $sent[] = $r->data();

            return Http::response('200 OK', 200);
        }]);
        $mail = GenerationRequest::create(['token' => 'tokfailmail01', 'type' => 'image', 'status' => 'running', 'description' => ['kind' => 'pet'], 'notify_email' => 'jana@example.com', 'notify_locale' => 'cs']);
        $text = GenerationRequest::create(['token' => 'tokfailtext01', 'type' => 'image', 'status' => 'running', 'description' => ['kind' => 'bust'], 'notify_phone' => '420777123456', 'notify_locale' => 'cs']);
        // wherever the run fails, the status alone sends the message
        $mail->update(['status' => 'failed', 'error' => 'photo_unfit']);
        $text->update(['status' => 'failed', 'error' => 'timeout']);
        $mail->update(['error' => 'again']);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(GenerationReady::class, function (GenerationReady $m) {
            $body = $m->render();

            return $m->hasTo('jana@example.com') && $m->what === 'failed' && ! str_contains($m->url(), 'generation=') && str_contains($m->url(), 'tools/pet')
                && str_contains($body, 'nepodařilo vytvořit') && $m->envelope()->subject === __('figure.mail.failed.subject');
        });
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('nepodarilo', $sent[0]['text']);
        $this->assertStringNotContainsString('generation=', $sent[0]['text']);
        foreach ([$mail, $text] as $g) {
            $g->refresh();
            $this->assertNull($g->notify_email);
            $this->assertNull($g->notify_phone);
            $this->assertNotNull($g->notified_at);
        }
        $this->assertFalse(GenerationReady::offer($mail), 'no offer for a model that failed');
    }

    public function test_the_farm_sends_one_offer_from_the_passes_page_and_the_contact_is_wiped(): void
    {
        Mail::fake();
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $g = GenerationRequest::create(['token' => 'tokoffer00001', 'type' => 'image', 'status' => 'running', 'description' => ['kind' => 'pet'], 'notify_email' => 'jana@example.com', 'notify_locale' => 'cs']);
        $this->assertFalse(GenerationReady::offer($g), 'no offer before the model is done');
        $g->update(['status' => 'done']);
        GenerationReady::sendFor($g);
        $this->post('/admin/farm/passes/offer/tokoffer00001')->assertRedirect();
        $this->assertNull($g->refresh()->offered_at, 'only the admin sends offers');

        $this->actingAs($admin)->get('/admin/farm/passes')->assertOk()->assertSee('Čekají na nabídku')->assertSee('jana@example.com')->assertSee('generation=tokoffer00001', false);
        $this->actingAs($admin)->post('/admin/farm/passes/offer/tokoffer00001', ['note' => 'Ocásek kvůli tisku trochu zesílíme.'])->assertRedirect()->assertSessionHas('status');
        $g->refresh();
        $this->assertNotNull($g->offered_at);
        $this->assertNull($g->notify_email);
        Mail::assertQueued(GenerationReady::class, function (GenerationReady $m) {
            if ($m->what !== 'offer') {
                return false;
            }
            $body = $m->render();

            return $m->hasTo('jana@example.com') && str_contains($body, '10 cm – 490 Kč') && str_contains($body, '25 cm – 1 490 Kč') && str_contains($body, 'Ocásek kvůli tisku')
                && str_contains($body, 'generation=tokoffer00001') && $m->envelope()->subject === __('figure.mail.offer.subject');
        });
        // never a second one, and the list is empty again
        $this->actingAs($admin)->post('/admin/farm/passes/offer/tokoffer00001')->assertSessionHas('error');
        Mail::assertQueuedCount(2);
        $this->actingAs($admin)->get('/admin/farm/passes')->assertOk()->assertDontSee('Čekají na nabídku');

        // by a text message: the lowest price and the link; "zahodit" sends nothing
        $this->gate();
        $sent = [];
        Http::fake(['smsgateapi.sms-sluzba.cz/*' => function (Request $r) use (&$sent) {
            $sent[] = $r->data();

            return Http::response('200 OK', 200);
        }]);
        $t = GenerationRequest::create(['token' => 'tokoffer00002', 'type' => 'image', 'status' => 'done', 'description' => ['kind' => 'bust'], 'notify_phone' => '420777123456', 'notify_locale' => 'cs', 'notified_at' => now()]);
        $this->assertTrue(GenerationReady::offer($t));
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('490 Kc', $sent[0]['text']);
        $this->assertStringContainsString('generation=tokoffer00002', $sent[0]['text']);
        $this->assertLessThanOrEqual(160, mb_strlen($sent[0]['text']), 'one text message');
        $d = GenerationRequest::create(['token' => 'tokoffer00003', 'type' => 'image', 'status' => 'done', 'description' => ['kind' => 'pet'], 'notify_email' => 'petr@example.com']);
        $this->actingAs($admin)->post('/admin/farm/passes/offer/tokoffer00003/drop')->assertRedirect();
        $this->assertNull($d->refresh()->notify_email);
        $this->assertNull($d->offered_at);
        Mail::assertQueuedCount(2);
    }

    public function test_a_contact_without_an_offer_is_wiped_after_fourteen_days(): void
    {
        $old = GenerationRequest::create(['token' => 'tokold0000001', 'type' => 'image', 'status' => 'done', 'notify_email' => 'jana@example.com', 'notify_phone' => '420777123456']);
        $old->forceFill(['created_at' => now()->subDays(GenerationReady::OFFER_DAYS + 1)])->saveQuietly();
        $new = GenerationRequest::create(['token' => 'toknew0000001', 'type' => 'image', 'status' => 'done', 'notify_email' => 'petr@example.com']);
        $this->artisan('matplace:prune')->assertSuccessful();
        $this->assertNull($old->refresh()->notify_email);
        $this->assertNull($old->notify_phone);
        $this->assertSame('petr@example.com', $new->refresh()->notify_email);
        foreach (['cs', 'en', 'es'] as $locale) {
            foreach (['figure.mail.failed.subject', 'figure.mail.failed.body', 'figure.mail.offer.subject', 'figure.mail.offer.body', 'figure.sms.failed', 'figure.sms.offer'] as $key) {
                $this->assertNotSame($key, __($key, [], $locale), $key.' '.$locale);
            }
        }
    }
}
