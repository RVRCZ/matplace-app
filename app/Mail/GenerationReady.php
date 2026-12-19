<?php

namespace App\Mail;

use App\Domain\Farm\StatuePrice;
use App\Models\GenerationRequest;
use App\Support\Sms;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

/**
 * The messages to the contact a visitor left under the viewer while a model from a photo was being made (docs/AN.md
 * §12.5, docs/X.md §10.4), by e-mail or by a text message (App\Support\Sms):
 *  - `ready`: the model is done, here is the link (sendFor);
 *  - `failed`: the model could not be made, try another photo (sendFor; the contact is wiped with it);
 *  - `offer`: one offer with the prices and the link to the order, sent by the farm after it looked at the model
 *    (offer(), /admin/farm/passes; Roman, 19 Dec 2026). The contact is wiped once the offer went out, or after
 *    OFFER_DAYS days without one (matplace:prune), so nothing else can ever be sent to it from here.
 */
class GenerationReady extends Mailable
{
    use Queueable, SerializesModels;

    /** Days a contact waits for the farm's offer after the model was made. */
    public const OFFER_DAYS = 14;

    public function __construct(public GenerationRequest $generation, public string $what = 'ready', public ?string $note = null) {}

    /**
     * The message at the end of the generation, once: the link when the model is done (the contact stays for the offer),
     * the apology when it failed (the contact is wiped).
     */
    public static function sendFor(GenerationRequest $generation): void
    {
        $done = $generation->status === 'done';
        if ((! $generation->notify_email && ! $generation->notify_phone) || $generation->notified_at || (! $done && $generation->status !== 'failed')) {
            return;
        }
        $email = (string) $generation->notify_email;
        $phone = (string) $generation->notify_phone;
        $generation->forceFill(['notified_at' => now()] + ($done ? [] : ['notify_email' => null, 'notify_phone' => null]))->save();
        self::deliver($generation, $done ? 'ready' : 'failed', null, $email, $phone);
    }

    /** The farm's one offer for a finished model; false when there is nobody to send it to or it went already. */
    public static function offer(GenerationRequest $generation, ?string $note = null): bool
    {
        if ((! $generation->notify_email && ! $generation->notify_phone) || $generation->offered_at || $generation->status !== 'done') {
            return false;
        }
        $email = (string) $generation->notify_email;
        $phone = (string) $generation->notify_phone;
        $note = trim((string) $note) !== '' ? trim((string) $note) : null;
        $generation->forceFill(['offered_at' => now(), 'notify_email' => null, 'notify_phone' => null])->save();
        self::deliver($generation, 'offer', $note, $email, $phone);

        return true;
    }

    private static function deliver(GenerationRequest $generation, string $what, ?string $note, string $email, string $phone): void
    {
        $locale = (string) ($generation->notify_locale ?: 'cs');
        $mail = new self($generation, $what, $note);
        if ($email !== '') {
            Mail::to($email)->locale($locale)->queue($mail->locale($locale));
        }
        if ($phone !== '') {
            $tiers = app(StatuePrice::class)->tiers();
            $text = __('figure.sms.'.$what, ['url' => $mail->url(), 'price' => $tiers ? self::money($tiers[0][1]) : ''], $locale);
            Sms::send($phone, $note !== null ? $text.' '.$note : $text);
        }
    }

    /** The tool's page, with this model on it unless the model failed: the pet's page for a pet, the figure's page for the rest. */
    public function url(): string
    {
        $kind = $this->generation->description['kind'] ?? null;
        $route = (string) config('tools.'.($kind === 'pet' ? 'pet' : 'figure').'.route');

        return route($route, $this->what === 'failed' ? [] : ['generation' => $this->generation->token]);
    }

    /** The statue's prices by size, one per line ("10 cm – 490 Kč"), from the farm's settings (StatuePrice). */
    public static function prices(): string
    {
        return implode("\n", array_map(
            fn (array $t) => rtrim(rtrim(number_format($t[0] / 10, 1, ',', ''), '0'), ',').' cm – '.self::money($t[1]),
            app(StatuePrice::class)->tiers(),
        ));
    }

    private static function money(float $czk): string
    {
        return number_format($czk, 0, ',', ' ').' Kč';
    }

    private function key(string $part): string
    {
        return 'figure.mail.'.($this->what === 'ready' ? '' : $this->what.'.').$part;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __($this->key('subject')));
    }

    public function content(): Content
    {
        $text = __($this->key('body'), ['url' => $this->url(), 'prices' => self::prices(), 'note' => (string) $this->note]);

        return new Content(markdown: 'mail.plain', with: ['paragraphs' => array_values(array_filter(preg_split('/\n{2,}/', trim($text)) ?: [], fn ($p) => trim($p) !== ''))]);
    }
}
