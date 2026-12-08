<?php

namespace App\Support;

use App\Domain\Farm\Shipping;
use App\Domain\Farm\StatuePrice;
use App\Domain\Farm\TrophySeriesPrice;

/**
 * The numbers the site's texts name, from the same settings and config the tools and the order use, so a text can never
 * say another price or limit than the page does (Roman, 8 Dec 2026: an article still said "jeden model denně" and busts
 * for 99 Kč weeks after both had changed). Written into the texts where they stand:
 *
 *   :guest / {guest}                 free models from a photo a day without an account (config ai.daily_limits.generate_guest)
 *   :account / {account}             … with an account (generate_user)
 *   :cz_point, :cz_home, :sk_point, :eu_point   a parcel (config/farm.php `shipping`) in the visitor's currency
 *   :ship_from / {ship_from}         the cheapest parcel the farm offers in Czechia (Shipping::cheapestHome)
 *   :statue_tiers / {statue_tiers}   "do 10 cm 490 Kč, do 15 cm 690 Kč … a do 25 cm 1 490 Kč" (setting statue_prices)
 *   :statue_from / {statue_from}     the price of the smallest statue
 *   :trophy_tiers, :trophy_from      the same of the trophies (setting trophy_series_prices)
 *
 * Lang files and the landing page's questions use the `:name` form (LandingPage, ToolSeo); a blog article the `{name}`
 * form (BlogEmbeds), which Markdown leaves alone. A number that cannot be named (no tiers) is a dash.
 */
final class SiteNumbers
{
    /** @return array<string, string> name (without the colon or the braces) → the text */
    public static function all(?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $currency = Currency::current();
        $zones = (array) config('farm.shipping.zones', []);
        $price = fn (?string $zone, string $kind) => isset($zones[$zone][$kind][$currency]) ? Money::of((float) $zones[$zone][$kind][$currency], $currency)->format($locale) : '—';
        $eu = collect(['EU1', 'EU2', 'EU3'])->map(fn ($z) => $zones[$z]['point'][$currency] ?? null)->filter()->min();
        $from = app(Shipping::class)->cheapestHome($currency);
        $statues = app(StatuePrice::class)->tiers();
        $trophies = app(TrophySeriesPrice::class)->tiers();

        return [
            'cz_point' => $price('CZ', 'point'), 'cz_home' => $price('CZ', 'home'), 'sk_point' => $price('SK', 'point'),
            'eu_point' => $eu !== null ? Money::of((float) $eu, $currency)->format($locale) : '—',
            'ship_from' => $from?->format($locale) ?? '—',
            'guest' => (string) (int) config('ai.daily_limits.generate_guest'), 'account' => (string) (int) config('ai.daily_limits.generate_user'),
            'statue_tiers' => self::tierWords($statues, $locale), 'statue_from' => $statues ? Money::price($statues[0][1])->format($locale) : '—',
            'trophy_tiers' => self::tierWords($trophies, $locale), 'trophy_from' => $trophies ? Money::price($trophies[0][1])->format($locale) : '—',
        ];
    }

    /** The same with the colon in front, for strtr() over a lang file's text ("… (:guest bez účtu, :account s účtem)"). */
    public static function colon(?string $locale = null): array
    {
        $out = [];
        foreach (self::all($locale) as $name => $text) {
            $out[':'.$name] = $text;
        }
        // the longer names first: strtr() takes the longest match anyway, this only keeps the list readable
        uksort($out, fn ($a, $b) => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        return $out;
    }

    /** The names a text may carry; a text without any of them is left alone and costs nothing. */
    public const NAMES = ['guest', 'account', 'cz_point', 'cz_home', 'sk_point', 'eu_point', 'ship_from', 'statue_tiers', 'statue_from', 'trophy_tiers', 'trophy_from'];

    /**
     * Every string in a nested array of texts with the numbers written in (a tool page's intro, steps and questions). The
     * numbers are worked out only when a text names one.
     */
    public static function fill(mixed $texts, ?string $locale = null): mixed
    {
        $pattern = '/:(?:'.implode('|', self::NAMES).')(?![a-z_])/';
        $numbers = null;
        $walk = function (mixed $t) use (&$walk, &$numbers, $pattern, $locale): mixed {
            if (is_string($t) && preg_match($pattern, $t)) {
                return strtr($t, $numbers ??= self::colon($locale));
            }

            return is_array($t) ? array_map($walk, $t) : $t;
        };

        return $walk($texts);
    }

    /**
     * "do 10 cm 490 Kč, do 15 cm 690 Kč, do 20 cm 990 Kč a do 25 cm 1 490 Kč" in the page's language and the visitor's currency.
     *
     * @param  list<array{0: float, 1: float}>  $tiers
     */
    public static function tierWords(array $tiers, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $items = array_map(fn (array $t) => __('price.tier', ['size' => self::cm($t[0], $locale), 'price' => Money::price($t[1])->format($locale)], $locale), $tiers);
        if (! $items) {
            return '—';
        }
        $last = array_pop($items);

        return $items ? implode(', ', $items).__('price.tier.and', [], $locale).$last : $last;
    }

    /** 100 mm → "10 cm", 125 mm → "12,5 cm" (cs, es) / "12.5 cm" (en); the space is non-breaking. */
    public static function cm(float $mm, ?string $locale = null): string
    {
        $cm = $mm / 10;
        $decimals = abs($cm - round($cm)) < 0.05 ? 0 : 1;

        return number_format($cm, $decimals, ($locale ?? app()->getLocale()) === 'en' ? '.' : ',', ' ')."\u{00A0}cm";
    }

    /**
     * The rows of a price table (a blog article's [prices: statue], blog/_prices.blade.php): [size words, price].
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function rows(string $which): array
    {
        $tiers = $which === 'trophy' ? app(TrophySeriesPrice::class)->tiers() : app(StatuePrice::class)->tiers();

        return array_map(fn (array $t) => [__('price.tier.size', ['size' => self::cm($t[0])]), Money::price($t[1])->format()], $tiers);
    }
}
