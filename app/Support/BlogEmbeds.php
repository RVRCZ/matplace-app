<?php

namespace App\Support;

use App\Domain\Farm\ProductPrice;
use App\Models\Calculation;
use App\Models\FarmVideo;

/**
 * What a blog article can embed without HTML in its Markdown (docs/AP.md §7.1): a line of its own
 *
 *   [video: <youtube id>]   a published video of the farm (FarmVideo), the no-cookie player only after a click;
 *   [video: latest]         the newest published one; nothing when there is none
 *   [calc: <token>]         a shared calculation /c/<token> as a card with its size, grams, print time and price,
 *                           or just the link while the calculation is not here (another database, a typo)
 *   [farm: <YYYY-MM>]       the farm's figures for that month (FarmMonthStats), counted when the page is shown, so an
 *                           article scheduled for the month after carries real numbers; nothing for a bad month
 *   [prices: statue]        the fixed prices of a statue from a photo by size (setting statue_prices) as a table, in the
 *   [prices: trophy]        reader's currency; the trophies' (trophy_series_prices); nothing while the list is empty
 *
 * and inside any sentence a number in braces, written in when the page is shown from the same settings the tools use
 * (App\Support\SiteNumbers, Roman 8 Dec 2026: an article must never name an old price or limit again):
 *
 *   {guest} {account}       free models from a photo a day without / with an account
 *   {cz_point} {ship_from}  a parcel to a pickup point in Czechia, the cheapest parcel at home
 *   {statue_from} {statue_tiers} {trophy_from} {trophy_tiers}   the smallest price, the whole list in words
 *
 * The line is swapped for a plain word before Markdown renders (raw HTML is stripped there on purpose) and the
 * paragraph the word becomes is swapped for the view afterwards.
 */
final class BlogEmbeds
{
    // only spaces at the ends of the line: \s would eat the blank line after it and glue the word to the next paragraph
    private const LINE = '/^\[(video|calc|farm|prices):[ \t]*([A-Za-z0-9_-]{1,40})\][ \t]*$/m';

    /** {guest}, {statue_tiers} …: a name of SiteNumbers::NAMES in braces; anything else in braces stays as written. */
    private const NUMBER = '/\{(?<name>[a-z_]{3,20})\}/';

    /** @param  callable(string): string  $toHtml  the Markdown renderer */
    public static function render(string $markdown, callable $toHtml): string
    {
        $markdown = self::numbers($markdown);
        // a closed farm (PricesShown, docs/AL.md §23.9): no sentence with a price for a visitor who is not an admin
        $markdown = self::withoutPrices($markdown);
        $embeds = [];
        $markdown = (string) preg_replace_callback(self::LINE, function (array $m) use (&$embeds) {
            $embeds[] = [$m[1], $m[2]];

            return 'MPEMBED'.(count($embeds) - 1).'END';
        }, $markdown);
        $html = $toHtml($markdown);
        foreach ($embeds as $i => [$kind, $ref]) {
            $html = (string) preg_replace('#<p>\s*MPEMBED'.$i.'END\s*</p>#', self::view($kind, $ref), $html, 1);
        }

        return $html;
    }

    /** @return list<string> the tokens of the calculations an article embeds (to check they are public) */
    public static function calculations(string $markdown): array
    {
        preg_match_all(self::LINE, $markdown, $m, PREG_SET_ORDER);

        return array_values(array_unique(array_map(fn ($x) => $x[2], array_filter($m, fn ($x) => $x[1] === 'calc'))));
    }

    /** The numbers in braces written in ("{guest} bez účtu" → "3 bez účtu"); worked out only when the text names one. */
    public static function numbers(string $markdown): string
    {
        // Published posts in the database predate the change. Leave the stored Markdown intact.
        if (ProductPrice::enabled()) {
            $markdown = strtr($markdown, [
                'Busta má pevnou cenu podle velikosti (nejdelší strany), včetně modelu na míru:' => 'Cena zahrnuje model na míru.',
                'Busta i soška mazlíčka mají pevnou cenu podle velikosti (nejdelší strany), včetně modelu na míru:' => 'Cena busty i sošky mazlíčka zahrnuje model na míru.',
                'A bust has a fixed price by size (its longest side), the custom model included:' => 'The price includes your custom bust design.',
                'Un busto tiene un precio fijo según el tamaño (su lado más largo), con el modelo a medida incluido:' => 'El precio incluye el diseño personalizado del busto.',
                'busta nebo soška z fotky má pevnou cenu podle velikosti včetně modelu na míru, {statue_tiers}' => 'cenu busty nebo sošky z fotky uvidíte přímo u hotového modelu',
                'Busty a sošky z fotky mají pevnou cenu podle velikosti včetně modelu na míru: {statue_tiers}' => 'Cenu busty nebo sošky z fotky uvidíte u modelu po výběru velikosti a počtu kusů',
                'Bustu nebo sošku přímo z fotky u nás vytvoříte i s modelem za pevnou cenu od {statue_from}' => 'Cenu busty nebo sošky z fotky uvidíte u hotového modelu',
                '[prices: statue]' => __('product.pending'),
                '[prices: trophy]' => __('product.pending'),
            ]);
        }
        $numbers = null;

        return (string) preg_replace_callback(self::NUMBER, function (array $m) use (&$numbers) {
            if (! in_array($m['name'], SiteNumbers::NAMES, true)) {
                return $m[0];
            }
            $numbers ??= SiteNumbers::all();

            return $numbers[$m['name']] ?? $m[0];
        }, $markdown);
    }

    /**
     * The article without its prices while a closed farm hides them: a line of a table or a heading keeps its words with a
     * dash for the amount, every other line loses the sentences that name one (ClosedText::prices); a list item or a
     * paragraph left empty goes. Nothing changes while prices are shown.
     */
    public static function withoutPrices(string $markdown): string
    {
        if (! ClosedText::hidden() || ! ClosedText::hasPrice($markdown)) {
            return $markdown;
        }
        $lines = [];
        foreach (preg_split('/\R/u', $markdown) as $line) {
            if (! ClosedText::hasPrice($line)) {
                $lines[] = $line;
            } elseif (preg_match('/^\s*[|#]/u', $line)) {
                $lines[] = ClosedText::maskPrices($line);
            } else {
                preg_match('/^(\s*(?:[-*+]\s+|\d+[.)]\s+|>\s*)?)(.*)$/u', $line, $m);
                $rest = ClosedText::prices($m[2]);
                if ($rest !== '') {
                    $lines[] = $m[1].$rest;
                }
            }
        }

        return implode("\n", $lines);
    }

    private static function view(string $kind, string $ref): string
    {
        // a closed farm shows no price table and no calculation's card to a visitor who is not an admin (PricesShown)
        if (($kind === 'prices' || $kind === 'calc') && ClosedText::hidden()) {
            return '';
        }
        if ($kind === 'prices') {
            $rows = in_array($ref, ['statue', 'trophy'], true) ? SiteNumbers::rows($ref) : [];

            return $rows ? view('blog._prices', ['rows' => $rows, 'which' => $ref])->render() : '';
        }
        if ($kind === 'video') {
            $query = FarmVideo::query()->where('status', FarmVideo::STATUS_PUBLISHED)->whereNotNull('youtube_id');
            $video = $ref === 'latest' ? $query->latest('published_at')->first() : $query->where('youtube_id', $ref)->first();

            return $video ? view('blog._video', ['video' => $video])->render() : '';
        }
        if ($kind === 'farm') {
            $stats = FarmMonthStats::month($ref);

            return $stats ? view('blog._farm_month', ['stats' => $stats, 'ym' => $ref])->render() : '';
        }
        $calc = Calculation::query()->with('modelFile')->where('token', $ref)->first();

        return view('blog._calc', ['calc' => $calc && $calc->status === Calculation::STATUS_DONE ? $calc : null, 'token' => $ref])->render();
    }
}
