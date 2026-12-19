<?php

namespace Tests\Feature;

use App\Mail\GenerationReady;
use App\Models\Event;
use App\Models\GenerationRequest;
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
        $this->assertNull($running->notify_phone, 'the number is forgotten once the message went out');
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
        $this->assertNull($running->notify_email);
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
}
