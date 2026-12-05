<?php

namespace App\Mail;

use App\Domain\Farm\FarmSettings;
use App\Models\GiantInquiry;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The inquirer's mails of a giant statue (App\Domain\Tools\GiantInquiries): `received` (we have it, the offer comes by e-mail) and `offer`
 * (the price, 60 % in advance and 40 % after the delivery, the deposit kept when the statue is not taken, the link to pay the deposit).
 * Amounts are the calculated ones in CZK, shown in the inquirer's currency.
 */
class GiantInquiryMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  array<string, mixed>|null  $quote  GiantStatue::quote at the time of the offer */
    public function __construct(public GiantInquiry $inquiry, public string $kind, public ?array $quote = null, public ?string $link = null) {}

    public function envelope(): Envelope
    {
        // the mail invites a reply ("want to change something? just reply"): it goes to the farm's operator
        $to = (string) app(FarmSettings::class)->get('admin_email');

        return new Envelope(subject: __('giant.inquiry.mail.'.$this->kind.'.subject', ['cm' => $this->height()]), replyTo: $to !== '' ? [new Address($to)] : []);
    }

    public function content(): Content
    {
        $q = (array) $this->quote;
        $money = fn (float $amount) => Money::of($amount, (string) ($q['currency'] ?? 'CZK'))->to($this->inquiry->currency ?: 'CZK')->format();
        $total = (float) ($q['total'] ?? 0);
        $share = (float) ($q['deposit']['share'] ?? config('farm.giant.deposit_share', 0.6));
        $deposit = (float) ($q['deposit']['amount'] ?? ceil($total * $share));

        return new Content(markdown: 'mail.giant_inquiry', with: [
            'kind' => $this->kind, 'name' => $this->inquiry->name, 'cm' => $this->height(), 'link' => $this->link,
            'total' => $total > 0 ? $money($total) : null, 'deposit' => $total > 0 ? $money($deposit) : null, 'rest' => $total > 0 ? $money($total - $deposit) : null,
            'percent' => (int) round($share * 100), 'restPercent' => 100 - (int) round($share * 100),
            'parts' => (int) ($q['parts'] ?? 0), 'days' => (int) ($q['days'] ?? 0), 'parcel' => (bool) ($q['parcel'] ?? true),
        ]);
    }

    private function height(): string
    {
        return (string) ($this->inquiry->modelFile?->tool_params['height_cm'] ?? '');
    }
}
