<?php

namespace App\Mail;

use App\Domain\Sales\SalesOffers;
use App\Models\SalesOffer;
use App\Support\CuzkCredit;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A salesperson's offer of a municipality's model (App\Domain\Sales\SalesOffers): the picture, what the model shows, its size and tiles,
 * the price with and without VAT as it was sent, the validity, the delivery time, the salesperson's name and contact, the link to the
 * public page with the 3D preview and the two answers, and the source line the ČÚZK licence asks for. A reply goes to the salesperson.
 */
class SalesOfferMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public SalesOffer $offer) {}

    public function envelope(): Envelope
    {
        $seller = $this->offer->user;

        return new Envelope(subject: __('sales.mail.subject', ['place' => $this->offer->municipality]),
            replyTo: $seller?->email ? [new Address($seller->email, $seller->name)] : []);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.sales_offer', with: self::facts($this->offer) + [
            'offer' => $this->offer, 'seller' => $this->offer->user, 'url' => $this->offer->publicUrl(),
            'picture' => app(SalesOffers::class)->picture($this->offer) ? route('sales.public.picture', $this->offer->token).'?v='.$this->offer->sent_count : null,
            'credit' => CuzkCredit::line(), 'terms' => CuzkCredit::TERMS,
        ]);
    }

    /**
     * What the mail and the public page say of an offer, in words and money of the offer's language: the area, the size, the tiles, the
     * price rows as it was sent.
     *
     * @return array<string, mixed>
     */
    public static function facts(SalesOffer $offer): array
    {
        $p = (array) $offer->price;
        $f = (array) ($p['facts'] ?? []);
        $money = fn ($v) => Money::czk((float) $v)->format();
        $tiles = (int) ($f['tiles'] ?? $offer->tiles);
        $plate = (int) ($f['plate'] ?? $offer->plate_mm);
        $side = (int) ($f['side_m'] ?? $offer->side_m);
        $cols = (int) ($f['cols'] ?? 1);
        $rows = (int) ($f['rows'] ?? 1);
        $area = match ($offer->area) {
            'village' => __('sales.facts.area.village', ['place' => ($f['village'] ?? '') ?: $offer->place_name, 'c' => $cols, 'r' => $rows, 'm' => $side]),
            'rect' => __('sales.facts.area.rect', ['x' => number_format($cols * $side, 0, ',', ' '), 'y' => number_format($rows * $side, 0, ',', ' '), 'place' => $offer->place_name]),
            default => __('sales.facts.area.window', ['m' => $side, 'place' => $offer->place_name]),
        };
        $size = $tiles > 1
            ? trans_choice('sales.facts.size.tiles', $tiles, ['n' => $tiles, 'mm' => $plate, 'x' => $cols * $plate, 'y' => $rows * $plate])
            : __('sales.facts.size.one', ['mm' => $plate]);
        $rows_ = [[trans_choice('sales.price.tiles', $tiles, ['n' => $tiles, 'unit' => $money($p['unit'] ?? 0)]), $money($p['tiles_total'] ?? 0)]];
        if ((float) ($p['discount'] ?? 0) > 0) {
            $rows_[] = [__('sales.price.discount', ['pct' => rtrim(rtrim(number_format((float) $p['discount_percent'], 1, ',', ''), '0'), ',')]), '− '.$money($p['discount'])];
        }
        if ((float) ($p['frame'] ?? 0) > 0) {
            $rows_[] = [__('sales.price.frame'), $money($p['frame'])];
        }
        if ((float) ($p['label'] ?? 0) > 0) {
            $rows_[] = [__('sales.price.label'), $money($p['label'])];
        }

        return [
            // (a scale never wraps: "1 : 4 000")
            'area' => $area, 'size' => $size, 'scale' => str_replace(' ', "\u{00A0}", (string) ($f['scale'] ?? '')), 'tiles' => $tiles, 'priceRows' => $rows_,
            'net' => $money($p['net'] ?? $offer->price_net), 'vat' => $money($p['vat'] ?? 0), 'gross' => $money($p['gross'] ?? $offer->price_gross),
            'vatPercent' => rtrim(rtrim(number_format((float) ($p['vat_percent'] ?? 21), 1, ',', ''), '0'), ','),
            'validUntil' => $offer->valid_until?->format('j. n. Y'), 'delivery' => (string) ($p['delivery'] ?? ''), 'vatNote' => (string) ($p['vat_note'] ?? ''),
        ];
    }
}
