<?php

namespace App\Domain\Farm;

use App\Models\FarmOrder;
use App\Support\Countries;
use App\Support\Money;

/**
 * How a finished print gets to the customer and what that costs. A parcel goes by Packeta to a pickup point or
 * to the door, inside the EU only; the prices are the table in config/farm.php (`shipping`): zone × kind × weight
 * band, in both currencies. Pickup in person is free, and offered only while the admin has it switched on
 * (`delivery_modes`): the farm needs a place to hand prints over for that.
 */
final class Shipping
{
    public const PICKUP = 'pickup';

    public const POINT = 'packeta_point';

    public const HOME = 'packeta_home';

    /**
     * "Domluvit individuálně": no parcel and no fixed place. The customer leaves a phone and an e-mail, the operator gets
     * a mail and agrees on handing the print over or bringing it; the paid order waits until the operator starts it.
     */
    public const INDIVIDUAL = 'individual';

    /**
     * "Dopisem do schránky" (Roman, 1 Dec 2026): an ordinary letter without tracking, only within Czechia and only for a print
     * that fits one (letterFits: grams, sides and pieces, never the tool's name). Its price and limits are the setting `letter`.
     * Nothing is announced to a carrier: the operator prints the address, posts it and says it was sent.
     */
    public const LETTER = 'letter';

    /** where a letter goes */
    public const LETTER_COUNTRY = 'CZ';

    /** the ways without a parcel: nothing to weigh, no country, nothing to pay for the delivery itself */
    public const LOCAL = [self::PICKUP, self::INDIVIDUAL];

    /** delivery → the column of the price table */
    public const KINDS = [self::POINT => 'point', self::HOME => 'home'];

    public function __construct(private readonly CarrierBook $book, private readonly FarmSettings $settings) {}

    /**
     * The kinds of delivery the farm offers right now (admin's setting). A giant statue may always be agreed on
     * individually (a pallet), and above the parcel limit nothing else but a pickup is left.
     *
     * @return list<string>
     */
    public function modes(?FarmOrder $order = null): array
    {
        if ($order?->isGiant()) {
            $modes = array_values(array_unique([...array_diff($this->modes(), [self::LETTER]), self::INDIVIDUAL]));   // never a letter

            return self::parcelTooHeavy($order) ? array_values(array_diff($modes, [self::POINT, self::HOME])) : $modes;
        }

        return array_values(array_intersect([self::POINT, self::HOME, self::LETTER, self::PICKUP, self::INDIVIDUAL], (array) $this->settings->get('delivery_modes'))) ?: [self::POINT, self::HOME];
    }

    /**
     * The cheapest parcel the farm offers at home (Czechia, the zone of LETTER_COUNTRY) in this currency, the lightest band: what a
     * tool page adds under its price ("+ doprava od 99 Kč", Roman 8 Dec 2026), so the order page brings no surprise. Only the parcel
     * kinds that are switched on (delivery_modes); a letter is left out (only a few flat pieces fit one) and so is a pickup.
     * Null when no parcel is offered at home.
     */
    public function cheapestHome(string $currency): ?Money
    {
        $zone = $this->zoneOf(self::LETTER_COUNTRY);
        $first = (array) (config('farm.shipping.bands')[0] ?? []);
        $best = null;
        foreach (self::KINDS as $mode => $kind) {
            $base = config("farm.shipping.zones.{$zone}.{$kind}.{$currency}");
            if (in_array($mode, $this->modes(), true) && is_numeric($base)) {
                $best = min($best ?? INF, (float) $base + (float) ($first[$currency] ?? 0));
            }
        }

        return $best === null ? null : new Money($best, $currency);
    }

    /**
     * The cheapest parcel (the lightest band) to every country the order page offers, for the line under a tool's button:
     * code → name in the language of the page and the price. A country nobody carries to is left out, as on the order page.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function cheapestByCountry(string $currency): array
    {
        $out = [];
        foreach (Countries::names($this->countries()) as $code => $name) {
            $prices = [];
            foreach (array_intersect(array_keys(self::KINDS), $this->modes()) as $mode) {
                if ($price = $this->price($mode, $code, 1, $currency)) {
                    $prices[(string) $price->amount] = $price;
                }
            }
            if ($prices) {
                ksort($prices, SORT_NUMERIC);
                $out[$code] = [$name, reset($prices)->format()];
            }
        }

        return $out;
    }

    /** A giant statue heavier than its parcels may be (config farm.giant.parcel_max_kg). */
    public static function parcelTooHeavy(FarmOrder $order): bool
    {
        return $order->isGiant() && ! GiantPacking::parcelAllowed((float) ($order->actual_grams ?: $order->est_grams));
    }

    /** No parcel: picked up in person, or handed over the way agreed with the operator. */
    public static function isLocal(?string $delivery): bool
    {
        return in_array($delivery, self::LOCAL, true);
    }

    /** The customer can come for the print. */
    public function pickup(): bool
    {
        return in_array(self::PICKUP, $this->modes(), true);
    }

    public function zoneOf(?string $country): ?string
    {
        $country = strtoupper((string) $country);
        foreach ((array) config('farm.shipping.zones') as $zone => $def) {
            if (in_array($country, (array) $def['countries'], true)) {
                return (string) $zone;
            }
        }

        return null;
    }

    /** What the parcel weighs: the whole print (every piece) plus the box, rounded up to the step. */
    public function parcelGrams(FarmOrder $order): int
    {
        $step = max(1, (int) config('farm.shipping.weight_step_g', 50));
        $grams = (float) ($order->actual_grams ?: $order->est_grams) + (float) config('farm.shipping.packaging_g', 60);

        return (int) (ceil($grams / $step) * $step);
    }

    /** @return array{CZK: float, EUR: float, max_g: float, packaging_g: float, thickness_mm: float, mid_mm: float, long_mm: float, max_copies: int} the admin's numbers over the defaults of config/farm.php */
    public function letter(): array
    {
        return array_merge((array) config('farm.settings.letter'), (array) $this->settings->get('letter'));
    }

    /**
     * What a letter with this order weighs, in grams: the pieces and the envelope; 0 = not known yet. A plate of several
     * filaments counts the purge and the tower in its grams, which stay here: the pieces never weigh more than their solid
     * volume, so that is the cap there. (Not with one filament: a mesh with a wrong volume must not make a print lighter.)
     */
    public function letterGrams(FarmOrder $order): float
    {
        $grams = (float) ($order->actual_grams ?: $order->est_grams);
        if ($grams <= 0) {
            return 0.0;
        }
        $several = (int) ($order->slice_result['changes'] ?? 0) > 0 || count(array_filter((array) ($order->slice_result['filament_grams'] ?? []))) > 1;
        $volume = (float) $order->modelFile?->volume_mm3 * ((float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1)) ** 3;
        $density = (float) $order->material?->density;
        if ($several && $volume > 0 && $density > 0) {
            $grams = min($grams, $volume / 1000 * $density * max(1, (int) $order->copies));
        }

        return round($grams + (float) $this->letter()['packaging_g'], 1);
    }

    /**
     * The print fits an ordinary letter: light enough with the envelope, every piece thin enough and inside the envelope, and
     * the pieces fit beside or on one another. Judged by the numbers of the order – after the slice the sliced ones, before
     * it the estimate and the model's box. Parts printed on plates of their own are not judged (several loose bodies of
     * unknown sizes); parts that print together on one plate are one piece.
     */
    public function letterFits(FarmOrder $order): bool
    {
        $copies = max(1, (int) $order->copies);
        $l = $this->letter();
        if ($copies > (int) $l['max_copies'] || $order->isIndividual() || $order->isGiant() || ($order->isByParts() && ! $order->onePlate() && ! $order->modelFile?->onePlateRequired())) {
            return false;
        }
        $grams = $this->letterGrams($order);
        if ($grams <= 0 || $grams > (float) $l['max_g']) {
            return false;
        }
        $scale = (float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1);
        $box = $order->check['piece_dims'] ?? $order->check['dims'] ?? null;
        $sides = is_array($box) ? [(float) ($box['x'] ?? 0), (float) ($box['y'] ?? 0), (float) ($box['z'] ?? 0)]
            : array_map(fn (string $k) => (float) ($order->modelFile?->bbox[$k] ?? 0) * $scale, ['x', 'y', 'z']);
        sort($sides);
        [$thin, $mid, $long] = $sides;
        if ($thin <= 0 || $thin > (float) $l['thickness_mm'] || $mid > (float) $l['mid_mm'] || $long > (float) $l['long_mm']) {
            return false;
        }
        // several pieces: beside one another in the envelope, and on one another while the letter stays thin
        $grid = fn (float $a, float $b): int => (int) floor((float) $l['mid_mm'] / $a) * (int) floor((float) $l['long_mm'] / $b);

        return max($grid($mid, $long), $grid($long, $mid)) * (int) floor((float) $l['thickness_mm'] / $thin) >= $copies;
    }

    /** The letter can be chosen for this order: the farm offers it, and the print fits one. (The country is price()'s.) */
    public function letterOffered(FarmOrder $order): bool
    {
        return in_array(self::LETTER, $this->modes(), true) && $this->letterFits($order);
    }

    /** One piece is longer than a parcel may be: it cannot be sent (only picked up in person, when that is offered). */
    public function tooBig(FarmOrder $order): bool
    {
        if (self::parcelTooHeavy($order)) {
            return true;
        }
        if ($order->isGiant()) {
            foreach ((array) $order->part_plates as $plate) {   // a parcel takes the statue in parts: the longest one counts
                $d = GiantPrints::dims($order, (array) $plate);
                if ($d && ($d->max() > (float) config('farm.shipping.limits.longest_mm', 700) || $d->x + $d->y + $d->z > (float) config('farm.shipping.limits.sum_mm', 1200))) {
                    return true;
                }
            }

            return false;
        }
        $dims = (array) ($order->check['piece_dims'] ?? $order->check['dims'] ?? []);
        $sides = array_filter([(float) ($dims['x'] ?? 0), (float) ($dims['y'] ?? 0), (float) ($dims['z'] ?? 0)]);
        if (! $sides) {
            return false;
        }

        return max($sides) > (float) config('farm.shipping.limits.longest_mm', 700) || array_sum($sides) > (float) config('farm.shipping.limits.sum_mm', 1200);
    }

    /**
     * The price of delivery with VAT; null = this kind is not offered for that country or weight.
     * Pickup in person and a delivery agreed with the operator cost nothing here (whether they are offered at all is modes()).
     */
    public function price(string $delivery, ?string $country, int $grams, string $currency): ?Money
    {
        if (self::isLocal($delivery)) {
            return new Money(0, $currency);
        }
        $country = strtoupper((string) $country);
        // one price, whatever it weighs: whether the print fits a letter at all is letterFits()
        if ($delivery === self::LETTER) {
            return $country === self::LETTER_COUNTRY && isset($this->letter()[$currency]) ? new Money((float) $this->letter()[$currency], $currency) : null;
        }
        $kind = self::KINDS[$delivery] ?? null;
        $zone = $this->zoneOf($country);
        if ($kind === null || $zone === null) {
            return null;
        }
        $only = config('farm.shipping.only')[$country] ?? null;
        $base = config("farm.shipping.zones.{$zone}.{$kind}.{$currency}");
        if (($only !== null && $only !== $kind) || $base === null) {
            return null;
        }
        // somebody has to carry it there
        if ($kind === 'home' ? $this->book->home($country) === null : ! $this->book->hasPoints($country)) {
            return null;
        }
        foreach ((array) config('farm.shipping.bands') as $band) {
            if ($grams <= (int) $band['up_to_g'] && (! isset($band['zones']) || in_array($zone, (array) $band['zones'], true))) {
                return new Money((float) $base + (float) ($band[$currency] ?? 0), $currency);
            }
        }

        return null;   // heavier than the last band this zone may use
    }

    /**
     * Everything the order page needs to offer delivery: per country its name, the price of each kind (null = not
     * offered) and what the pickup point picker may show there.
     *
     * @return array{weight_g: int, too_big: bool, modes: list<string>, countries: array<string, array{name: string, point: ?float, home: ?float, letter: ?float, vendors: list<array<string, string>>}>}
     */
    public function offer(FarmOrder $order, string $currency): array
    {
        $grams = $this->parcelGrams($order);
        $tooBig = $this->tooBig($order);
        $modes = $this->modes($order);
        $letterFits = $this->letterOffered($order);
        $countries = [];
        foreach (Countries::names($this->countries()) as $code => $name) {
            $point = $tooBig || ! in_array(self::POINT, $modes, true) ? null : $this->price(self::POINT, $code, $grams, $currency)?->amount;
            $home = $tooBig || ! in_array(self::HOME, $modes, true) ? null : $this->price(self::HOME, $code, $grams, $currency)?->amount;
            $letter = $letterFits ? $this->price(self::LETTER, $code, $grams, $currency)?->amount : null;
            if ($point === null && $home === null && $letter === null) {
                continue;
            }
            $countries[$code] = ['name' => $name, 'point' => $point, 'home' => $home, 'letter' => $letter, 'vendors' => $point !== null ? $this->vendors($code) : []];
        }

        return ['weight_g' => $grams, 'too_big' => $tooBig, 'modes' => $modes, 'countries' => $countries];
    }

    /** @return list<string> every country of the price table */
    public function countries(): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(fn ($z) => (array) $z['countries'], (array) config('farm.shipping.zones'))))));
    }

    /**
     * What the picker shows in a country: Packeta's own points and boxes, or the points of the partner carrier.
     *
     * @return list<array<string, string>>
     */
    public function vendors(string $country): array
    {
        if ($this->book->internal($country)) {
            return [['country' => strtolower($country)], ['country' => strtolower($country), 'group' => 'zbox']];
        }

        return array_map(fn (int $id) => ['carrierId' => (string) $id], $this->book->points($country));
    }

    /** VAT of the print by where it goes: the destination's rate once it is written in config/farm.php, else the farm's own. */
    public function vatPercent(?string $country): float
    {
        $country = strtoupper((string) ($country ?: 'CZ'));
        $rates = (array) config('farm.vat_rate');
        $rate = $rates[$country] ?? $rates[(string) $this->zoneOf($country)] ?? null;

        return $rate !== null ? (float) $rate : (float) $this->settings->get('vat_percent');
    }

    /**
     * The destination as the order keeps it, checked: a country we send to, a pickup point of that country, a carrier
     * that goes there. Returns the address to store.
     *
     * @param  array<string, mixed>  $input  the customer's form: name, phone, country, street, city, zip, point{id, name, country, carrier_id}
     * @return array<string, mixed>|null null for pickup in person
     *
     * @throws FarmRefusal delivery | delivery_too_big | delivery_letter | delivery_country | delivery_point | delivery_address | delivery_contact
     */
    public function destination(string $delivery, array $input, FarmOrder $order, string $currency): ?array
    {
        if (! in_array($delivery, $this->modes($order), true)) {
            throw new FarmRefusal('delivery');
        }
        if ($delivery === self::PICKUP) {
            return null;
        }
        if ($delivery === self::INDIVIDUAL) {
            // the operator calls or writes to agree on the handover: both are needed (the account's e-mail when none is typed)
            $phone = trim((string) ($input['phone'] ?? ''));
            $email = strtolower(trim((string) ($input['email'] ?? ''))) ?: strtolower((string) $order->user?->email);
            if (preg_match('/\d.*\d.*\d.*\d.*\d.*\d.*\d.*\d.*\d/', $phone) !== 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new FarmRefusal('delivery_contact');
            }

            return array_filter(['name' => mb_substr(trim((string) ($input['name'] ?? '')), 0, 120), 'phone' => mb_substr($phone, 0, 30), 'email' => mb_substr($email, 0, 190)], fn ($v) => $v !== '');
        }
        if ($this->tooBig($order)) {
            throw new FarmRefusal('delivery_too_big');
        }
        if ($delivery === self::LETTER && ! $this->letterFits($order)) {
            throw new FarmRefusal('delivery_letter');
        }
        $country = strtoupper(trim((string) ($input['country'] ?? '')));
        if ($this->price($delivery, $country, $this->parcelGrams($order), $currency) === null) {
            throw new FarmRefusal('delivery_country');
        }
        $name = trim((string) ($input['name'] ?? ''));
        $phone = trim((string) ($input['phone'] ?? ''));
        if ($name === '') {
            throw new FarmRefusal('delivery_address');
        }

        if ($delivery === self::LETTER) {
            $address = array_map(fn ($k) => trim((string) ($input[$k] ?? '')), ['street' => 'street', 'city' => 'city', 'zip' => 'zip']);
            if (in_array('', $address, true)) {
                throw new FarmRefusal('delivery_address');   // nobody calls: the phone may stay empty
            }

            return ['name' => $name, 'phone' => $phone, 'country' => $country] + $address;
        }
        if ($delivery === self::HOME) {
            $address = array_map(fn ($k) => trim((string) ($input[$k] ?? '')), ['street' => 'street', 'city' => 'city', 'zip' => 'zip']);
            // the courier calls before coming: no phone, no delivery
            if (in_array('', $address, true) || $phone === '') {
                throw new FarmRefusal('delivery_address');
            }

            return ['name' => $name, 'phone' => $phone, 'country' => $country] + $address + ['carrier_id' => $this->book->home($country)];
        }

        $point = (array) ($input['point'] ?? []);
        $id = trim((string) ($point['id'] ?? ''));
        $carrier = (int) ($point['carrier_id'] ?? 0);
        // the point has to lie in the country the price was quoted for, and belong to a carrier that goes there
        if ($id === '' || strtoupper((string) ($point['country'] ?? '')) !== $country
            || ($carrier ? ! $this->book->carries($carrier, $country, 'point') : ! $this->book->internal($country))) {
            throw new FarmRefusal('delivery_point');
        }

        return ['name' => $name, 'phone' => $phone, 'country' => $country, 'pickup_point_id' => $id,
            'pickup_point_name' => mb_substr(trim((string) ($point['name'] ?? '')), 0, 200) ?: $id, 'carrier_id' => $carrier ?: null];
    }
}
