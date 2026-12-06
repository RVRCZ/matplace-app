<?php

namespace App\Mail;

use App\Models\SalesOffer;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The recipient answered a salesperson's offer on its public page (App\Domain\Sales\SalesOffers::answer): the office and the salesperson
 * are told who, what and the invoice details given. Internal, in Czech like the farm's other mails to its people; a reply goes to the recipient.
 */
class SalesOfferAnswerMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public SalesOffer $offer) {}

    public function envelope(): Envelope
    {
        $o = $this->offer;
        $what = $o->response === 'interested' ? 'Zájem o nabídku' : 'Nabídka odmítnuta';

        return new Envelope(subject: '[nabídky] '.$what.': '.$o->municipality, replyTo: $o->email ? [new Address($o->email, (string) $o->contact_name)] : []);
    }

    public function content(): Content
    {
        $o = $this->offer;
        $invoice = (array) $o->invoice;
        $lines = array_values(array_filter([
            'Obec: '.$o->municipality.' (místo modelu: '.$o->place_name.')',
            'Kontakt: '.collect([$o->contact_name, $o->contact_role, $o->email, $o->phone])->filter()->implode(', '),
            'Obchodník: '.($o->user?->name ?? '?').' <'.($o->user?->email ?? '?').'>',
            'Cena nabídky: '.Money::czk($o->price_net)->format().' bez DPH, '.Money::czk($o->price_gross)->format().' s DPH, dílů: '.$o->tiles.', deska '.$o->plate_mm.' mm',
            'Odesláno: '.$o->sent_at?->timezone(config('app.timezone'))->format('j. n. Y').', platnost do '.$o->valid_until?->format('j. n. Y').($o->expired() ? ' (už vypršela)' : ''),
            $o->response === 'interested' ? 'Odpověď: MÁME ZÁJEM – k vyřízení (faktura, žádná zakázka farmy se nezaložila sama)' : 'Odpověď: zatím ne',
            $o->response_message ? 'Zpráva: '.$o->response_message : null,
            $invoice ? 'Fakturační údaje: '.collect(['name' => 'název', 'ico' => 'IČO', 'address' => 'adresa', 'contact' => 'kontakt'])->map(fn ($label, $k) => isset($invoice[$k]) ? $label.' '.$invoice[$k] : null)->filter()->implode('; ') : null,
        ]));

        return new Content(markdown: 'mail.farm_admin_alert', with: ['subjectLine' => ($o->response === 'interested' ? 'Zájem o nabídku: ' : 'Nabídka odmítnuta: ').$o->municipality, 'lines' => $lines,
            'url' => route('sales.offers.show', $o)]);
    }
}
