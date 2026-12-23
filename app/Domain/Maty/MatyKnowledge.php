<?php

namespace App\Domain\Maty;

use App\Domain\Affiliate\Coupons;
use App\Domain\Farm\FigureMinSize;
use App\Domain\Farm\Palette;
use App\Domain\Farm\Shipping;
use App\Domain\Farm\StatuePrice;
use App\Domain\Generation\KeptPhotos;
use App\Domain\Generation\Refusals;
use App\Domain\Intake\IntakePage;
use App\Http\Controllers\Api\GenerationController;
use App\Support\Currency;
use App\Support\Money;
use App\Support\SiteNumbers;
use App\Support\Sms;
use Illuminate\Support\Facades\Lang;

/**
 * What Maty knows about the pet statue: one block of text made on the server from the same settings and texts the page and
 * the order read (StatuePrice, Shipping, FarmSettings, SiteNumbers, the page's own sentences), so she can never name another
 * price, limit or time than the page does. No number is written here by hand.
 *
 * The block is a part of the cached system prompt: for one language and one currency it has to come out byte for byte the
 * same on every message of a talk. So nothing of the clock, nothing random, every list in a fixed order.
 */
final class MatyKnowledge
{
    public function __construct(private readonly StatuePrice $statues, private readonly Shipping $shipping, private readonly Palette $palette) {}

    /**
     * @param  bool  $closed  the farm is closed for this visitor (Maty::farm): the pages show no prices then, so the block
     *                        holds none either – what is not in it cannot be said
     */
    public function text(string $locale, ?string $currency = null, bool $closed = false): string
    {
        $currency ??= Currency::current();
        $say = fn (string $key, array $replace = []): string => self::plain((string) Lang::get($key, $replace, $locale));
        $money = fn (float $czk): string => self::plain(Money::price($czk, $currency)->format($locale));

        $out = ['KNOWLEDGE (made by the site from its own settings; the only source of prices, delivery and times)',
            'Language of the page: '.$locale.'. Currency of this visitor: '.$currency.'. Write every amount exactly as it stands here.'];

        if ($closed) {
            $out[] = '';
            $out[] = 'THE FARM IS CLOSED RIGHT NOW';
            $out[] = $say('farm.state.closed.note');
            $out[] = 'No order can be made and the pages show no prices: you know no price and no delivery price, so name none. A statue can still be made from a photo and looked at. For everything about ordering offer "leave_question".';
            $out[] = 'The page offers sizes from '.Maty::SIZE_MIN.' mm to '.Maty::SIZE_MAX.' mm in steps of '.Maty::SIZE_STEP.' mm; it opens at '.(int) config('ai.pet_target_mm', 100).' mm.';
            $out[] = self::thinRule();
        } else {
            // ── sizes and prices ──
            $tiers = $this->statues->tiers();
            $out[] = '';
            $out[] = 'PET STATUE: SIZES AND PRICES';
            $out[] = 'The size is the longest side of the print, the base included. The price is for one statue made to order, the making of it from the photo included; delivery is added on the order page.';
            foreach ($tiers as [$mm, $price]) {
                $out[] = '- up to '.self::plain(SiteNumbers::cm($mm, $locale)).' ('.(int) round($mm).' mm): '.$money($price);
            }
            if (! $tiers) {
                $out[] = '- no fixed prices are set right now: the order page shows the price once it is calculated.';
            }
            $out[] = 'The page offers sizes from '.Maty::SIZE_MIN.' mm to '.Maty::SIZE_MAX.' mm in steps of '.Maty::SIZE_STEP.' mm; it opens at '.(int) config('ai.pet_target_mm', 100).' mm. A size between two rows costs the price of the next larger row. A statue larger than '.Maty::SIZE_MAX.' mm cannot be ordered from this page.';
            $out[] = self::thinRule();
            $out[] = 'The price the page shows for the chosen size is in the page state ("price"); on the order page the exact price, the delivery and the total are in the page state.';

            // ── delivery ──
            $out[] = '';
            $out[] = 'DELIVERY (by the carrier Packeta / Zásilkovna; prices for a parcel of a statue from this page, the exact price is shown on the order page)';
            $modes = $this->shipping->modes();
            $band = (array) (config('farm.shipping.bands')[0] ?? []);
            foreach ((array) config('farm.shipping.zones', []) as $zone) {
                $parts = [];
                foreach (Shipping::KINDS as $mode => $kind) {
                    $base = $zone[$kind][$currency] ?? null;
                    if (in_array($mode, $modes, true) && is_numeric($base)) {
                        $parts[] = ($kind === 'point' ? 'to a pick-up point or box' : 'to the door').' '.self::plain((new Money((float) $base + (float) ($band[$currency] ?? 0), $currency))->format($locale));
                    }
                }
                if ($parts) {
                    $out[] = '- '.implode(', ', (array) $zone['countries']).': '.implode('; ', $parts);
                }
            }
            foreach ((array) config('farm.shipping.only', []) as $country => $kind) {
                $out[] = '- '.$country.' has only delivery '.($kind === 'point' ? 'to a pick-up point' : 'to the door').'.';
            }
            if (in_array(Shipping::PICKUP, $modes, true)) {
                $out[] = '- Collection in person is offered too (free); the order page says where.';
            }
            $out[] = 'Countries not listed: we do not deliver there from this page.';
        }

        // ── times ──
        $out[] = '';
        $out[] = 'HOW LONG IT TAKES (never promise a date)';
        $out[] = '- Making the statue from the photo: '.$say('pet.wait');
        // 19 Dec 2026: the box right under the viewer while the statue is made; a phone only when the text gate is set up
        $out[] = '- Not waiting for it: while the statue is made, a box right under the 3D window takes '.(Sms::configured() ? 'an e-mail or a mobile number' : 'an e-mail').' and one message with the link to the finished statue is sent there (or one saying the statue could not be made). After looking at the statue the farm may send one offer there with the prices and the link to the order; then the contact is deleted, within 14 days at the latest. A statue that came out wrong is made once more by itself first, which can double the wait.';
        $out[] = '- Printing: the order page shows the print time of this statue once its price is calculated. Printing starts when a printer is free.';
        $out[] = '- Dispatch: '.$say('farm.order.tl.dispatch');
        $out[] = '- Delivery: '.$say('farm.order.tl.parcel');
        $out[] = '- '.$say('farm.order.tl.estimate');
        // Christmas: only the sentence the home page itself shows (the farm's setting christmas_deadline, IntakePage::christmas)
        $christmas = $closed ? null : self::christmas($locale);
        $out[] = $christmas !== null
            ? '- Christmas: the site itself says "'.$say('router.deadline', ['date' => $christmas]).'" This is the one date you may name, in these words and with this day; promise nothing beyond it.'
            : '- Christmas: the site makes no promise of delivery by Christmas right now, so make none.';

        // ── the photo ──
        $out[] = '';
        $out[] = 'WHICH PHOTO WORKS';
        foreach (['body', 'ground', 'angle', 'pose', 'wall', 'alone'] as $step) {
            $out[] = '- '.$say('pet.howto.'.$step);
        }
        $out[] = '- '.$say('pet.howto.note');
        $out[] = 'When paws were hidden on the photo, the finished statue has legs without paws and the page warns: "'.$say('pet.stumps').'" On a phone a short form of it stands right under the preview: "'.$say('pet.stumps.short').'" The cure is another photo, with the pet on flat ground; changing the base does not bring the paws back.';
        $out[] = 'One photo is enough; photos from the left, the back and the right can be added and make the likeness better. The largest photo is '.GenerationController::PHOTO_MB.' MB.';
        $out[] = 'WHY A PHOTO IS REFUSED (the code of the last refusal is in the page state; the page has already shown the visitor this sentence)';
        foreach (Refusals::ON_PAGE['pet'] as $code) {
            $out[] = '- '.$code.': '.self::plain((string) Lang::get(Refusals::key('pet', $code), [], $locale));
        }
        $out[] = KeptPhotos::days() > 0
            ? 'A refused photo is not used for anything. Like every photo sent for a statue, it is kept at most '.KeptPhotos::days().' days, seen only by Matplace to find out what went wrong, and then deleted.'
            : 'A refused photo is deleted at once.';

        // ── limits ──
        $out[] = '';
        $out[] = 'LIMITS';
        $out[] = '- Statues made from a photo are free: '.(int) config('ai.daily_limits.generate_guest').' a day without an account, '.(int) config('ai.daily_limits.generate_user').' a day with an account (the account is free). Only the print is paid.';

        // ── what can be changed ──
        $out[] = '';
        $out[] = 'WHAT CAN BE CHANGED';
        $out[] = '- The second line under the name is the field "'.$say('pet.dedication').'" of this page, right under the choice of the side the name stands on; it is shown only with the base "'.$say('pet.base.plaque').'". The visitor writes it himself; no "set" fills it.';
        $out[] = '- Before the statue is made: the size, the look ('.implode(', ', array_map(fn ($s) => $s.' = '.$say('pet.style.'.$s), Maty::petStyles())).'), the base ('.implode(', ', array_map(fn ($b) => $b.' = '.$say('pet.base.'.$b), Maty::BASES)).'), the name on the base (at most '.Maty::NAME_MAX.' characters) and the side the name stands on.';
        // a boy or a girl above the name (Roman, 14 Dec 2026: the generator made a male of a female dog; PhotoPrep::FEMALE)
        $out[] = '- Above the name the page asks "'.$say('pet.sex').'" ('.$say('pet.sex.male').' / '.$say('pet.sex.female').'), not required. With "'.$say('pet.sex.female').'" the statue is shaped as a female, also when the photo does not show it; it is said before the statue is made, a change afterwards means making it again (a new statue, into the daily limit). The visitor clicks it himself; no "set" picks it.';
        $out[] = '- After it is made, without making it again: the size, the base, the name, the second line under the name (only on the base "plaque"), the height of the base and the side of the name. Another look or another photo makes a new statue and counts into the daily limit.';
        $out[] = '- When the statue came out wrong: the field "'.$say('figure.wish').'" on this page takes what should be different from the photo ('.$say('pet.wish.ph').'), and the statue is made again by it; making it again from the same photo gives a slightly different statue; a photo on which the part is clearly seen helps most. Each of these makes a new statue and counts into the daily limit. Nobody repairs a statue by hand.';
        $out[] = '- '.$say('pet.base.hint');
        // the look under the preview (tools/_print_look.blade.php, print_look.ts; Roman 12 Dec 2026)
        $out[] = '- The preview of the finished statue shows the colours of the photo. We do not print those colours: the statue is printed in coloured plastic, the figure in one colour, the base in another. Under the preview there are two buttons: "'.$say('look.print.photo').'" and "'.$say('look.print.print').'"; the second one shows the statue in the plastic colours it will be printed in.';
        $out[] = '- Next to those buttons are colour dots: a click on a dot shows the figure in that plastic colour, and the order then starts with it. The dots are the colours loaded on the printers now. The base keeps its colour here.';
        $out[] = '- The colours of the statue, of the base and of the name can still be changed on the order page, from the filaments loaded on the printers. The preview only approximates a colour.';
        $colors = collect($this->palette->all())->filter(fn ($c) => ! empty($c['loaded']) || ! $this->palette->fromFarm())->sortBy('code')->pluck('name')->map(fn ($n) => self::plain((string) $n))->unique()->take(40)->values()->all();
        if ($colors) {
            $out[] = '- Colours on the printers now: '.implode(', ', $colors).'. The order page offers the exact list.';
        }

        // ── the order ──
        $out[] = '';
        $out[] = 'THE ORDER AND THE PAYMENT';
        $out[] = '- The steps on the order page: the colours, the delivery, the e-mail, the terms, then the payment. No account is needed; the confirmation with a link to the order comes by e-mail.';
        $out[] = '- '.$say('farm.credit.lead');
        $out[] = '- The consent to a video of the print is voluntary and changes nothing about the order. It is a box on the order page next to the terms; until the order is paid the visitor can untick it himself.';
        // the discount code (docs/AT.md): the field is on the order page only while the codes are switched on
        $out[] = app(Coupons::class)->enabled()
            ? '- A discount code: the order page has a field for it ("'.$say('farm.promo.placeholder').'") with the button "'.$say('farm.promo.apply').'", right above the box of the terms. '.$say('farm.promo.not_delivery').' The page itself says whether a code holds; you cannot check one or give one.'
            : '- Discount codes are not taken right now: the order page has no field for one.';
        $out[] = '- Where an order or a parcel is: the link in the confirmation e-mail shows it. You cannot look orders up.';
        // card or credit, nothing else (the business terms; a bank transfer was asked for on 12 Dec 2026)
        $out[] = '- The payment is by card or from the credit of the account, at the end of the order page. Nothing else is taken: no bank transfer, no cash on delivery.';
        // more pieces (Roman 13 Dec 2026: "zatím ne")
        $out[] = '- More pieces of one statue in one order, and a lower price for more pieces, are not offered yet. No discount is offered either; who wants one can write to us at info@matplace.com.';

        // ── the material ── (config/materials.php, the page /materials: the same words and numbers)
        $out[] = '';
        $out[] = 'THE MATERIAL AND OUTDOORS (the site\'s page "'.$say('site.materials.title').'", '.self::address('materials').')';
        $out[] = '- A statue is printed in the plastic of the colour chosen on the order page. Most colours are the common plastic (PLA, PLA+ is the same for this); a few colours are of another one. On the order page the name of a colour carries its material where the page shows it.';
        foreach ((array) config('materials.items') as $code => $m) {
            if (isset($m['props']) && ($m['slice'] ?? true) !== false && in_array($code, $this->loadedMaterials(), true)) {
                $out[] = '- '.$code.' ("'.$say('materials.'.$code.'.label').'"): '.$say('site.materials.outdoor').': '.$say('compare.outdoor.'.$m['props']['outdoor']).'; '.$say('site.materials.heat').' '.$m['props']['heat'].' °C.';
            }
        }
        $out[] = '- Asked whether the statue can stand outdoors (rain, sun, frost, a grave, a garden): answer by the material, with the words above. When the material is not known, answer for the common plastic (PLA): it is for indoors, and say at what heat it starts to soften (a car in summer, a sunny window sill). A statue for outdoors needs a colour in a material that stands it; whether one is loaded the order page shows. Promise no number of years.';

        // ── who we are, the photo ── (the pages /contact and /privacy; Roman 13 Dec 2026)
        $out[] = '';
        $out[] = 'WHO MATPLACE IS';
        $out[] = '- The service is run by the company '.$say('pages.contact.sections.1.li.0').' from the Czech Republic; the statues are printed on its own printers. E-mail: info@matplace.com. The seat, the company number and the rest are on the page "'.$say('pages.contact.title').'" ('.self::address('pages.contact').'); name that page, do not recite the details.';
        $out[] = '- The visitor\'s photo serves only to make the statue. We do not use it in advertising and we do not teach any artificial intelligence on it. The one place where other people can see it is the published video of the print, and only when the visitor leaves the consent to the video ticked on the order page. '.(KeptPhotos::days() > 0 ? 'Matplace keeps the front photo as it was sent at most '.KeptPhotos::days().' days, seen only by its own people to find out why a statue did not come out well, then deletes it. ' : '').'(What is deleted and when stands in the consent on this page.)';

        // ── the other pages ── (the home page's own catalogue; Roman 13 Dec 2026: a button to the page that makes it)
        $out[] = '';
        $out[] = 'OTHER PAGES (what Matplace makes elsewhere; the button "tool" with the key opens the page. You guide only this page.)';
        foreach (Maty::tools() as $key => $tool) {
            $out[] = '- '.$key.' = "'.$say('tools.'.$key.'.title').'": '.$tool['makes'].'. When: '.$tool['when'].'.';
        }

        // ── not satisfied ── (Roman 13 Dec 2026: first ask politely what is wrong against the order; the page /complaints)
        $out[] = '';
        $out[] = 'WHEN THE VISITOR IS NOT SATISFIED WITH A PRINTED STATUE (it was paid, printed or delivered)';
        $out[] = '- First ask politely what exactly is different from what was ordered and from what the page showed beforehand: the preview of the statue, the size, the colours, the name. One question, no defence, no promise of money back or of a new print.';
        $out[] = '- When the visitor has said it: a complaint goes by e-mail to info@matplace.com with the number of the order, what is wrong and photos on which it is seen (the page "'.$say('pages.complaints.title').'", '.self::address('pages.complaints').'). Offer "leave_question" too, so that a person looks at it.';
        $out[] = '- What that page says, for a direct question: we answer for the print matching the ordered statue, material, colour and settings; small marks of the supports, visible layers and tenths of a millimetre are not a fault; a print made to order and without a fault is not taken back within 14 days. Say it only when asked, never as the first answer.';

        return implode("\n", $out);
    }

    /** A text of the page as plain words: no tags, no non-breaking spaces (they would be copied into the answers as odd bytes). */
    /** The address of a page of the site as a visitor types it: no scheme, the language of the talk left to the site. */
    private static function address(string $route): string
    {
        return 'matplace.com'.route($route, [], false);
    }

    /** @return list<string> the materials of the colours loaded on the printers now (PLA+ counts as PLA); only PLA when the farm lists none */
    private function loadedMaterials(): array
    {
        $found = collect($this->palette->all())->filter(fn ($c) => ! empty($c['loaded']))->pluck('material')->map(fn ($m) => rtrim((string) $m, '+'))->unique()->values()->all();

        return $found ?: ['PLA'];
    }

    /** The day the site names for Christmas orders, written in the language of the talk (IntakePage writes it in the language of the request). */
    private static function christmas(string $locale): ?string
    {
        $was = app()->getLocale();
        app()->setLocale($locale);
        try {
            return IntakePage::christmas();
        } finally {
            app()->setLocale($was);
        }
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', strip_tags($text))));
    }

    /** A finished statue with a thin leg or neck is offered from a larger size only (FigureMinSize, docs/AL.md §10.16). */
    private static function thinRule(): string
    {
        $limit = FigureMinSize::limit();

        return $limit > 0
            ? 'A finished statue whose legs or neck are thin is offered only from a larger size: the slider then starts at that size and a line under it says so. '
                .'At a smaller size those parts would be thinner than '.rtrim(rtrim(number_format($limit, 1, '.', ''), '0'), '.').' mm and break in print, so it cannot be ordered smaller. '
                .'What helps: the larger size, or another photo with the animal sitting or lying.'
            : 'No size of a finished statue is held back.';
    }
}
