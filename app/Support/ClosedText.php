<?php

namespace App\Support;

/**
 * The long texts of the site while a closed farm hides prices and the print (PricesShown::hidden, docs/AL.md §23.9):
 * the tool pages' texts (ToolSeo), "before you order" of a landing page, the sales pages, a blog article.
 *
 *  - a price in brackets ("(about 4 EUR)") or at the end of a list ("26 g, 42 min, 80 Kč") is left out, the rest stays;
 *  - a sentence that still names a price, or that promises the print with us, the order, the calculation, payment or
 *    delivery ("tisk u nás", "objednáte", "kalkulace", "cena", "we print", "order", "pedido" …), is left out – where it
 *    also offered the download, the plain download sentence stands in its place (once per text: closed.download);
 *    a sentence of clauses keeps the clauses that promise nothing, while its first one does;
 *  - a question that asks about the price or the print with us goes with its answer; an answer left empty too.
 *
 * Titles, the meta description (except a price in it) and the H1 are never touched (SEO, Roman 9 Dec 2026). Nothing
 * changes while prices are shown.
 */
final class ClosedText
{
    /** An amount of money: "490 Kč", "1 490 Kč", "19,60 €", "€19.60", "130 CZK", "4 EUR", "100 až 20 000 Kč". */
    private const PRICE = '(?<![\p{L}\d])(?:\d{1,3}(?:[\x{00A0}\x{202F} .,]\d{3})*(?:[.,]\d{1,2})?(?:\s?(?:až|to|a|-|–)\s?\d{1,3}(?:[\x{00A0}\x{202F} .,]\d{3})*(?:[.,]\d{1,2})?)?[\x{00A0}\x{202F} ]?(?:Kč|CZK|€|EUR|USD)(?![\p{L}\d])|(?:€|EUR\s?|\$)\d[\d.,]*)';

    /** What promises the print with us, the order, the calculation, the price, payment or delivery, per language. */
    private const PROMISE = [
        'cs' => '/(*UCP)\bu nás\b|\bnaš[eíi]\s+(?:tiskov[éá]\s+)?farm|\bna\s+farmě\b|\bfarma\b|\bvytiskneme\b|\btiskneme\b|\bvytisknete\s+(?:vy|u\s+vás)\b|\bnecháte\s+(?:\w+\s+)?vytisknout|\b(?:ne)?objedn\w*|\bkalkula\w*|\bcen(?:a|u|ě|y|ou|ách|ami)\b|\bnacenění\b|\b(?:ne)?zaplat\w*|\b(?:ne)?platíte\b|\b(?:ne)?platí\s+se\b|\bneplatí\b|\bkredit\w*|\bdoprav\w*|\bdoruč\w*|\bZásilkovn\w*|\bPacket\w*|\bzakázk\w*|„Pokračovat“|\bposíláme\b|\bpošleme\b|\bodesíláme\b|\bpoptat\b/iu',
        'en' => '/(*UCP)\bwe\s+(?:will\s+|\'ll\s+)?print\b|\bwith\s+us\b|\bfrom\s+us\b|\bby\s+us\b|\bour\s+(?:print\s+)?farm\b|\bon\s+the\s+farm\b|\border(?:s|ed|ing)?\b(?!\s+to\b)|\bcalculat(?:or|ion)s?\b|\bpric(?:e|es|ed|ing)\b|\bcosts?\b|\bpa(?:y|ys|id|ying|yment)\b|\bcredit\b|\bdeliver\w*|\bshipping\b|\bship\b|\bPacketa\b|“Continue”|"Continue"|\bcheckout\b|\bwe\s+send\b/iu',
        'es' => '/(*UCP)\bimprimimos\b|\blo\s+imprimimos\b|\bcon\s+nosotros\b|\bnuestra\s+granja\b|\ben\s+la\s+granja\b|\bpedid\w*|\bpedir\b|\bencarg\w*|\bcalculadora\b|\bcálculo\w*|\bprecio\w*|\bcuestan?\b|\bcost\w*|\bpag(?:a|as|an|o|ar|ue|ado)\b|\bcrédito\b|\benví\w*|\benvia\w*|\bentreg\w*|\bPacketa\b|«Continuar»|“Continuar”/iu',
    ];

    /** What offers the download of the model. */
    private const DOWNLOAD = ['cs' => '/stáhn|stažen|stáhnout/iu', 'en' => '/\bdownload/iu', 'es' => '/descarg/iu'];

    /** A question about the price or the print with us (its answer goes with it). */
    private const ASKS = [
        'cs' => '/(*UCP)\bkolik\b.*\b(?:stojí|stát|vyjde|zaplat)|\bcen(?:a|u|ě|y|ou)\b|\bu\s+(?:nás|vás)\b|\bvytisknete\s+(?:vy|u\s+vás|ho|ji|je|to)\b|\bobjedn\w*|\bzaplat\w*|\bplat(?:ím|it|í)\b|\bdoprav\w*|\bdoruč\w*|\bdostanu\b|\bkalkula\w*|\bzakázk\w*/iu',
        'en' => '/(*UCP)\bhow\s+much\b|\bpric(?:e|es|ed|ing)\b|\bcosts?\b|\bwith\s+you\b|\bdo\s+you\s+print\b|\byou\s+print\b|\border\w*|\bpa(?:y|ying|yment)\b|\bdeliver\w*|\bshipping\b|\bget\s+it\b|\bcalculat\w*/iu',
        'es' => '/(*UCP)\bcuánto\b|\bprecio\w*|\bcuesta\w*|\bcost\w*|\bimprimen\b|\bimprimís\b|\bcon\s+ustedes\b|\bpedid\w*|\bpag\w*|\benví\w*|\bentreg\w*|\brecib\w*|\bcalcul\w*/iu',
    ];

    /** A question about the price alone (the /faq page keeps its questions about orders and delivery for the customers whose orders wait). */
    private const ASKS_PRICE = [
        'cs' => '/(*UCP)\bkolik\b.*\b(?:stojí|stát|vyjde|zaplat)|\bcen(?:a|u|ě|y|ou)\b/iu',
        'en' => '/(*UCP)\bhow\s+much\b|\bpric(?:e|es|ed|ing)\b|\bcosts?\b/iu',
        'es' => '/(*UCP)\bcuánto\b|\bprecio\w*|\bcuesta\w*|\bcost\w*/iu',
    ];

    public static function hidden(): bool
    {
        return PricesShown::hidden();
    }

    /** Does the text name an amount of money? */
    public static function hasPrice(string $text): bool
    {
        return (bool) preg_match('/'.self::PRICE.'/u', $text);
    }

    /** Does the text name a price or promise the print with us, the order, the calculation, payment or delivery? */
    public static function promises(string $text, ?string $locale = null): bool
    {
        return self::hasPrice($text) || (bool) preg_match(self::PROMISE[self::locale($locale)], $text);
    }

    /** Every amount of money swapped for a dash (a row of a table, a heading of an article). */
    public static function maskPrices(string $text): string
    {
        return (string) preg_replace('/'.self::PRICE.'/u', '—', $text);
    }

    /** Only the prices out (a meta description, a blog article): the brackets and list ends that hold one, then the sentences that still do. */
    public static function prices(string $text, ?string $locale = null): string
    {
        return self::hidden() ? self::filter($text, $locale, false) : $text;
    }

    /** The prices and the promises of the print out; the download sentence where the print was offered beside it. */
    public static function text(string $text, ?string $locale = null): string
    {
        return self::hidden() ? self::filter($text, $locale, true) : $text;
    }

    /** A list of paragraphs: each filtered, the empty ones dropped. @param list<string> $paragraphs */
    public static function paragraphs(array $paragraphs, ?string $locale = null): array
    {
        if (! self::hidden()) {
            return $paragraphs;
        }

        return array_values(array_filter(array_map(fn ($p) => is_string($p) ? self::filter($p, $locale, true) : $p, $paragraphs), fn ($p) => $p !== ''));
    }

    /**
     * Questions and answers: a question about the price or the print with us goes with its answer, every other answer
     * is filtered and an answer left empty takes its question along.
     *
     * @param  list<array{q: string, a: string}>  $items
     * @return list<array{q: string, a: string}>
     */
    public static function faq(array $items, ?string $locale = null, bool $promises = true): array
    {
        if (! self::hidden()) {
            return $items;
        }
        $locale = self::locale($locale);
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['q'], $item['a'])) {
                continue;
            }
            $q = (string) $item['q'];
            if (self::hasPrice($q) || preg_match(($promises ? self::ASKS : self::ASKS_PRICE)[$locale], $q)) {
                continue;
            }
            $a = self::filter((string) $item['a'], $locale, $promises);
            if ($a !== '') {
                $out[] = ['q' => $q, 'a' => $a] + $item;
            }
        }

        return $out;
    }

    /**
     * The steps of a tool ("1. Pick the shape. …"): a step that promises the print becomes "Download the model" where it
     * offered the download too, else it goes; the texts are filtered.
     *
     * @param  list<array{name: string, text: string}>  $steps
     * @return list<array{name: string, text: string}>
     */
    public static function steps(array $steps, ?string $locale = null): array
    {
        if (! self::hidden()) {
            return $steps;
        }
        $locale = self::locale($locale);
        $out = [];
        foreach ($steps as $step) {
            if (! is_array($step) || ! isset($step['name'])) {
                continue;
            }
            $name = (string) $step['name'];
            $text = self::filter((string) ($step['text'] ?? ''), $locale, true);
            if (self::hasPrice($name) || preg_match(self::PROMISE[$locale], $name)) {
                if (! preg_match(self::DOWNLOAD[$locale], $name)) {
                    continue;
                }
                $name = __('closed.download.step', [], $locale);
                $text = $text !== '' ? $text : __('closed.download', [], $locale);
            }
            $out[] = ['name' => $name, 'text' => $text] + $step;
        }

        return $out;
    }

    private static function locale(?string $locale): string
    {
        $locale ??= app()->getLocale();

        return isset(self::PROMISE[$locale]) ? $locale : 'en';
    }

    /** The work itself, whatever the visitor (the tests call it through text()/prices()). */
    private static function filter(string $text, ?string $locale, bool $promises): string
    {
        if (trim($text) === '') {
            return $text;
        }
        $locale = self::locale($locale);
        $price = '/'.self::PRICE.'/u';
        // "(about 4 EUR)", "(100 až 20 000 Kč, 5 až 800 €)": the bracket goes, the sentence stays
        $text = (string) preg_replace('/\s*\([^()]*'.self::PRICE.'[^()]*\)/u', '', $text);
        // "26 g, 42 minut, 80 Kč." / "every medal 130 CZK.": the last item of a list
        $text = (string) preg_replace('/,\s*(?:(?:každá|každý|every|cada)\s+\p{L}+\s+)?'.self::PRICE.'(?=\s*(?:[.;:)]|$))/u', '', $text);

        $download = false;
        $kept = [];
        foreach (preg_split('/(?<=[.!?…])\s+(?=[\p{Lu}„“"«¿¡(\[])/u', trim($text)) as $sentence) {
            $bad = fn (string $s): bool => (bool) preg_match($price, $s) || ($promises && preg_match(self::PROMISE[$locale], $s));
            if (! $bad($sentence)) {
                $kept[] = $sentence;

                continue;
            }
            if ($promises && preg_match(self::DOWNLOAD[$locale], $sentence)) {
                if (! $download) {
                    $kept[] = __('closed.download', [], $locale);
                    $download = true;
                }

                continue;
            }
            // clauses after a semicolon: the ones that promise nothing stay, while the sentence still starts with its own
            $clauses = preg_split('/;\s+/u', rtrim($sentence, '.!?… '));
            if (count($clauses) > 1 && ! $bad($clauses[0])) {
                $good = array_values(array_filter($clauses, fn ($c) => ! $bad($c)));
                $kept[] = implode('; ', $good).'.';
            }
        }

        return trim(implode(' ', $kept));
    }
}
