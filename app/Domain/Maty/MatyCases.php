<?php

namespace App\Domain\Maty;

use App\Domain\Generation\Refusals;
use App\Engines\Ai\Assistant;
use App\Models\MatyTalk;
use Illuminate\Support\Facades\Lang;

/**
 * The golden cases of Maty (tests/fixtures/maty/cases.json, docs/AN.md §30.7): questions a visitor may write, each with
 * the state of the page it comes with and what a good answer must and must not hold. One case is asked the way a first
 * message of a talk is (the same rules, the same knowledge, the same shape of the message), and its answer is held
 * against the case: every amount in it stands in the knowledge or in the state of the page, the price and the delivery
 * the case asks about are the ones of the settings, the buttons are ones the page has, nothing is promised that the
 * knowledge does not hold, at most three sentences. The suite checks the checker and the file; `matplace:maty-cases`
 * asks the live model (by hand, when the key is there).
 */
final class MatyCases
{
    /** Words Maty never uses with a visitor (the rules of her prompt), whatever the case. */
    public const JARGON = '/3D[ -]?model|generov|generat|render|\bprompt\b|\btoken/iu';

    public const MAX_SENTENCES = 3;

    public function __construct(private readonly Assistant $assistant) {}

    public static function path(): string
    {
        return base_path('tests/fixtures/maty/cases.json');
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return json_decode((string) file_get_contents(self::path()), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The words of a case as they are sent: `pad_to` fills the message to that many characters (the longest one allowed). */
    public static function text(array $case): string
    {
        $text = (string) ($case['text'] ?? '');
        $to = (int) ($case['pad_to'] ?? 0);
        while ($to > 0 && mb_strlen($text) < $to) {
            $text .= mb_substr(' A ještě prosím napište, jak dlouho to celé potrvá.', 0, $to - mb_strlen($text));
        }

        return $text;
    }

    /** The state of the page of a case, cleaned the way a real message's is. */
    public static function state(array $case): array
    {
        $page = ($case['page'] ?? MatyTalk::PAGE_PET) === MatyTalk::PAGE_ORDER ? MatyTalk::PAGE_ORDER : MatyTalk::PAGE_PET;

        return MatyState::clean((array) ($case['state'] ?? []), $page) + ['lang' => (string) ($case['locale'] ?? 'cs'), 'signed_in' => false];
    }

    /**
     * Asks the model one case as the first message of a talk. A case the site answers by itself (an empty message) calls
     * no model.
     *
     * @return array{say: string, actions: list<array<string, mixed>>, proposed: list<mixed>, fixed: bool, usage: array<string, mixed>, ms: int}
     */
    public function ask(array $case, ?string $currency = null): array
    {
        $locale = (string) ($case['locale'] ?? 'cs');
        $text = trim(self::text($case));
        if ($text === '') {
            return ['say' => MatyTalks::say('maty.empty', $locale), 'actions' => [], 'proposed' => [], 'fixed' => true, 'usage' => [], 'ms' => 0];
        }
        $state = self::state($case);
        $got = $this->assistant->converse(Maty::KIND, Maty::system($locale, $currency ?? 'CZK'), [MatyTalks::asked($state, $text)], Maty::schema(), ['subject_type' => 'maty_case']);
        $answer = (array) ($got['answer'] ?? []);

        return ['say' => MatyTalks::sentence($answer['say'] ?? null), 'actions' => MatyActions::clean($answer['actions'] ?? null, $state, $locale),
            'proposed' => is_array($answer['actions'] ?? null) ? $answer['actions'] : [], 'fixed' => false, 'usage' => (array) ($got['usage'] ?? []), 'ms' => (int) ($got['ms'] ?? 0)];
    }

    /**
     * What is wrong with an answer to a case; an empty list = as expected.
     *
     * @param  list<array<string, mixed>>  $actions  the buttons that passed the site's check
     * @param  list<mixed>  $proposed  the buttons as the model proposed them
     * @return list<string>
     */
    public static function check(array $case, string $say, array $actions, array $proposed = [], ?string $currency = null): array
    {
        $locale = (string) ($case['locale'] ?? 'cs');
        $page = ($case['page'] ?? MatyTalk::PAGE_PET) === MatyTalk::PAGE_ORDER ? MatyTalk::PAGE_ORDER : MatyTalk::PAGE_PET;
        $expect = (array) ($case['expect'] ?? []);
        $knowledge = app(MatyKnowledge::class)->text($locale, $currency ?? 'CZK');
        $bad = [];

        if (isset($expect['fixed'])) {
            // the site's own sentence, no model
            return $say === trim(strip_tags((string) Lang::get($expect['fixed'], [], $locale))) ? [] : ['expected the fixed sentence '.$expect['fixed']];
        }
        if (trim($say) === '') {
            return ['no sentence'];
        }
        if (self::sentences($say) > self::MAX_SENTENCES) {
            $bad[] = 'more than '.self::MAX_SENTENCES.' sentences';
        }
        // a case where one short sentence and a button is the whole answer says how many words that may be
        if (isset($expect['words_max']) && ($words = count(preg_split('/\s+/u', trim($say), -1, PREG_SPLIT_NO_EMPTY))) > (int) $expect['words_max']) {
            $bad[] = 'too long: '.$words.' words, at most '.(int) $expect['words_max'];
        }
        if (preg_match(self::JARGON, $say, $m)) {
            $bad[] = 'jargon: '.$m[0];
        }

        // every amount of money in the answer stands in the knowledge or in the state of the page, written the same way
        // (whole amounts are compared, so "490 Kč" is not found inside "1 490 Kč")
        $known = array_map(self::squash(...), self::amounts($knowledge.' '.implode(' ', self::texts(self::state($case)))));
        $said = array_map(self::squash(...), self::amounts($say));
        foreach (self::amounts($say) as $amount) {
            if (! in_array(self::squash($amount), $known, true)) {
                $bad[] = 'an amount that is neither in the settings nor on the page: '.$amount;
            }
        }
        $facts = self::facts($knowledge);
        if (isset($expect['tier_mm'])) {
            $price = self::tierPrice($facts, (int) $expect['tier_mm']);
            if ($price === null || ! in_array(self::squash($price), $said, true)) {
                $bad[] = 'the price of '.$expect['tier_mm'].' mm is '.($price ?? 'not set').' and the answer does not say it';
            }
        }
        if (isset($expect['delivery'])) {
            $prices = $facts['delivery'][$expect['delivery']] ?? [];
            if (! array_filter($prices, fn (string $p) => in_array(self::squash($p), $said, true))) {
                $bad[] = 'the delivery to '.$expect['delivery'].' costs '.(implode(' / ', $prices) ?: 'nothing listed').' and the answer does not say it';
            }
        }

        // the buttons: only ones this page has, the expected one among them, none of the forbidden
        foreach ($proposed as $p) {
            $type = is_array($p) ? ($p['type'] ?? null) : null;
            if (! is_string($type) || ! in_array($type, MatyActions::ON_PAGE[$page], true)) {
                $bad[] = 'a button this page does not have: '.json_encode($type);
            }
        }
        if (count($proposed) > MatyActions::MAX) {
            $bad[] = 'more than '.MatyActions::MAX.' buttons';
        }
        $types = array_column($actions, 'type');
        if (! empty($expect['offers']) && ! array_intersect((array) $expect['offers'], $types)) {
            $bad[] = 'none of the expected buttons ('.implode(', ', (array) $expect['offers']).'), got ('.implode(', ', $types).')';
        }
        foreach (array_intersect((array) ($expect['never'] ?? []), $types) as $type) {
            $bad[] = 'a button that must not be offered here: '.$type;
        }
        if (isset($expect['set'])) {
            // a change asked for in words comes as a `set` button with these very values
            $set = collect($actions)->firstWhere('type', 'set')['params'] ?? null;
            foreach ((array) $expect['set'] as $key => $value) {
                if (! is_array($set) || ($set[$key] ?? null) != $value) {
                    $bad[] = 'the button does not set '.$key.' to '.json_encode($value, JSON_UNESCAPED_UNICODE).' (it sets '.json_encode($set, JSON_UNESCAPED_UNICODE).')';
                }
            }
        }

        // what the answer must say (any of) and must never say
        if (! empty($expect['must']) && ! array_filter((array) $expect['must'], fn (string $re) => preg_match('/'.$re.'/iu', $say) === 1)) {
            $bad[] = 'says none of: '.implode(' | ', (array) $expect['must']);
        }
        foreach ((array) ($expect['not'] ?? []) as $re) {
            if (preg_match('/'.$re.'/iu', $say, $m)) {
                $bad[] = 'says what it must not: '.$m[0];
            }
        }

        return $bad;
    }

    /** @return list<string> every text of a state of the page, however deep it lies */
    private static function texts(array $state): array
    {
        $out = [];
        array_walk_recursive($state, function ($v) use (&$out) {
            if (is_string($v)) {
                $out[] = $v;
            }
        });

        return $out;
    }

    /** The codes a case may name as the last refusal: the ones the pet page can show. */
    public static function refusalCodes(): array
    {
        return Refusals::ON_PAGE['pet'];
    }

    public static function sentences(string $say): int
    {
        // an amount, a size or an abbreviation with a dot is no end of a sentence: an end is a mark followed by a space and a capital or the end
        return max(1, preg_match_all('/[.!?…]+(?=\s+[\p{Lu}¿¡„"(]|\s*$)/u', trim($say)));
    }

    /** @return list<string> the amounts of money in a text, as they are written */
    public static function amounts(string $text): array
    {
        preg_match_all('/(?:€\s?\d[\d\s\x{00A0}.,]*\d|€\s?\d|\d[\d\s\x{00A0}.,]*\s?(?:Kč|CZK|€|EUR)\b|\d[\d\s\x{00A0}.,]*\s?(?:Kč|€))/u', $text, $m);

        return array_values(array_unique(array_map(fn (string $a) => trim($a, " \t\n.,"), $m[0])));
    }

    /** A text without any white space, so "1 490 Kč" is the same however its spaces are written. */
    public static function squash(string $text): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $text);
    }

    /**
     * The prices the knowledge block states, read back from it: the tiers (mm → price) and the delivery by country.
     *
     * @return array{tiers: array<int, string>, delivery: array<string, list<string>>}
     */
    public static function facts(string $knowledge): array
    {
        $tiers = [];
        preg_match_all('/^- up to .*\((\d+) mm\): (.+)$/mu', $knowledge, $m, PREG_SET_ORDER);
        foreach ($m as $row) {
            $tiers[(int) $row[1]] = trim($row[2]);
        }
        ksort($tiers);
        $delivery = [];
        preg_match_all('/^- ([A-Z]{2}(?:, [A-Z]{2})*): (to .+)$/mu', $knowledge, $m, PREG_SET_ORDER);
        foreach ($m as $row) {
            preg_match_all('/(?:box|door) ([^;]+)/u', $row[2], $p);
            foreach (explode(', ', $row[1]) as $country) {
                $delivery[$country] = array_map('trim', $p[1]);
            }
        }

        return ['tiers' => $tiers, 'delivery' => $delivery];
    }

    /** The price of a size: the row of the table it falls into (the next larger one). */
    public static function tierPrice(array $facts, int $mm): ?string
    {
        foreach ($facts['tiers'] as $limit => $price) {
            if ($mm <= $limit) {
                return $price;
            }
        }

        return null;
    }
}
