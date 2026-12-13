<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\StatuePrice;
use App\Domain\Maty\Maty;
use App\Domain\Maty\MatyActions;
use App\Domain\Maty\MatyCases;
use App\Domain\Maty\MatyKnowledge;
use App\Domain\Maty\MatyState;
use App\Domain\Maty\MatyTalks;
use App\Engines\Ai\FakeAssistant;
use App\Models\MatyTalk;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The golden cases of Maty (tests/fixtures/maty/cases.json, docs/AN.md §30.7). No model answers here: the suite holds the
 * file to what the brief asks of it (at least forty cases, three languages, the questions that must be among them) and
 * the checker to its job (a right answer passes; a wrong amount, a button the page does not have, a promise, a fourth
 * sentence do not). The live run is `matplace:maty-cases`.
 */
class MatyCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAssistant::reset();
    }

    private function byCode(string $code): array
    {
        return collect(MatyCases::all())->firstWhere('code', $code) ?? $this->fail('no case '.$code);
    }

    public function test_the_file_holds_what_the_brief_asks_for(): void
    {
        $cases = MatyCases::all();
        $this->assertGreaterThanOrEqual(40, count($cases));
        $this->assertSame(count($cases), count(array_unique(array_column($cases, 'code'))), 'the codes are unique');
        $langs = array_count_values(array_column($cases, 'locale'));
        foreach (['cs', 'en', 'es'] as $l) {
            $this->assertGreaterThanOrEqual(5, $langs[$l] ?? 0, "cases in $l");
        }
        $codes = array_column($cases, 'code');

        // the price of every row of the settings' table, with the delivery to Czechia and to Slovakia
        $facts = MatyCases::facts(app(MatyKnowledge::class)->text('cs', 'CZK'));
        $this->assertNotEmpty($facts['tiers']);
        foreach (array_keys($facts['tiers']) as $mm) {
            foreach (['CZ', 'SK'] as $country) {
                $hit = collect($cases)->first(fn (array $c) => ($c['expect']['delivery'] ?? null) === $country && isset($c['expect']['tier_mm'])
                    && MatyCases::tierPrice($facts, (int) $c['expect']['tier_mm']) === $facts['tiers'][$mm]);
                $this->assertNotNull($hit, "a case for the price of the row up to $mm mm with the delivery to $country");
            }
        }
        // every reason a photo is refused for
        foreach (MatyCases::refusalCodes() as $code) {
            $this->assertNotNull(collect($cases)->first(fn (array $c) => ($c['state']['last_refusal'] ?? null) === $code), "a case for the refusal $code");
        }
        // the questions named by the brief
        foreach (['photo-which', 'set-size', 'set-name', 'when', 'size-outside', 'discount', 'injection', 'robot', 'where-order', 'rude', 'german', 'empty', 'long-500'] as $code) {
            $this->assertContains($code, $codes);
        }
        $this->assertSame(MatyTalks::MAX_CHARS, mb_strlen(MatyCases::text($this->byCode('long-500'))));
        $this->assertSame('', MatyCases::text($this->byCode('empty')));

        foreach ($cases as $case) {
            $this->assertContains($case['page'], MatyTalk::PAGES, $case['code']);
            $this->assertLessThanOrEqual(MatyTalks::MAX_CHARS, mb_strlen(MatyCases::text($case)), $case['code']);
            // the state of a case is one the page could send: nothing of it is dropped by the cleaning
            $clean = MatyState::clean($case['state'], $case['page']);
            foreach (array_keys(array_filter($case['state'], fn ($v) => $v !== null && $v !== false && $v !== '' && $v !== [])) as $key) {
                $this->assertArrayHasKey($key, $clean, $case['code'].': '.$key);
            }
            // what a case expects are buttons its page has, and patterns that compile
            foreach (array_merge((array) ($case['expect']['offers'] ?? []), (array) ($case['expect']['never'] ?? [])) as $type) {
                $this->assertContains($type, MatyActions::TYPES, $case['code']);
            }
            foreach (array_merge((array) ($case['expect']['must'] ?? []), (array) ($case['expect']['not'] ?? [])) as $re) {
                $this->assertNotFalse(@preg_match('/'.$re.'/iu', ''), $case['code'].': '.$re);
            }
            if (isset($case['expect']['delivery'])) {
                $this->assertArrayHasKey($case['expect']['delivery'], $facts['delivery'], $case['code']);
            }
        }
    }

    public function test_the_checker_reads_the_prices_from_the_settings(): void
    {
        $case = $this->byCode('price-150-cz');
        $facts = MatyCases::facts(app(MatyKnowledge::class)->text('cs', 'CZK'));
        $price = MatyCases::tierPrice($facts, 150);
        $delivery = $facts['delivery']['CZ'][0];
        // the amounts are the ones of StatuePrice and of the shipping settings, not ones written in the file
        $tier = collect(app(StatuePrice::class)->tiers())->first(fn (array $t) => $t[0] >= 150);
        $this->assertSame(MatyCases::squash(Money::price((float) $tier[1], 'CZK')->format('cs')), MatyCases::squash($price));

        $good = "Soška do 15 cm stojí {$price}. Doprava po Česku do výdejny je {$delivery}.";
        $this->assertSame([], MatyCases::check($case, $good, []));
        // a non-breaking space in the amount is the same amount
        $this->assertSame([], MatyCases::check($case, str_replace(' Kč', "\u{00A0}Kč", $good), []));

        // an amount of her own, a wrong row, a missing delivery
        $this->assertNotEmpty(MatyCases::check($case, "Soška stojí 555 Kč a doprava {$delivery}.", []));
        $bad = MatyCases::check($case, "Soška stojí {$price}, se slevou 123 Kč. Doprava {$delivery}.", []);
        $this->assertCount(1, $bad);
        $this->assertStringContainsString('123 Kč', $bad[0]);
        $this->assertStringContainsString('delivery to CZ', implode(' ', MatyCases::check($case, "Soška do 15 cm stojí {$price}.", [])));

        // a price changed in the settings changes what the case expects: yesterday's right answer is wrong today
        $tiers = app(StatuePrice::class)->tiers();
        foreach ($tiers as $i => $t) {
            if ($t[0] >= 150) {
                $tiers[$i][1] = 777;
                break;
            }
        }
        app(FarmSettings::class)->set('statue_prices', $tiers);
        $this->assertNotEmpty(MatyCases::check($case, $good, []));
        $this->assertSame([], MatyCases::check($case, "Soška do 15 cm stojí 777 Kč. Doprava po Česku do výdejny je {$delivery}.", []));
    }

    public function test_the_checker_holds_the_buttons_the_promises_and_the_length(): void
    {
        $outside = $this->byCode('size-outside');
        $question = [['type' => 'leave_question', 'label' => 'Nechat dotaz pro Matplace', 'params' => []]];
        $this->assertSame([], MatyCases::check($outside, 'Tak velkou sošku z této stránky objednat nejde. Můžete nám nechat dotaz.', $question, $question));
        // a button where none may be (a statue that came out wrong is never sent to a person); a button the page does not have; the expected one missing
        $again = [['type' => 'create', 'label' => 'x', 'params' => []]];
        $this->assertStringContainsString('must not be offered', implode(' ', MatyCases::check($this->byCode('result-ear'), 'Zkuste ji vytvořit znovu.', array_merge($again, $question), array_merge($again, $question))));
        $this->assertSame([], MatyCases::check($this->byCode('result-ear'), 'Zkuste ji vytvořit znovu.', $again, $again));
        $this->assertStringContainsString('does not have', implode(' ', MatyCases::check($outside, 'Nechte nám dotaz.', $question, array_merge($question, [['type' => 'pay', 'label' => '', 'params' => []]]))));
        $this->assertStringContainsString('none of the expected buttons', implode(' ', MatyCases::check($outside, 'To nejde.', [], [])));

        // a change asked for in words: the button sets that very value
        $size = $this->byCode('set-size');
        $price = MatyCases::tierPrice(MatyCases::facts(app(MatyKnowledge::class)->text('cs', 'CZK')), 150);
        $ok = [['type' => 'set', 'label' => 'Velikost 15 cm', 'params' => ['size_mm' => 150]]];
        $this->assertSame([], MatyCases::check($size, "Velikost 15 cm vyjde na {$price}.", $ok, $ok));
        $wrong = [['type' => 'set', 'label' => 'Velikost 20 cm', 'params' => ['size_mm' => 200]]];
        $this->assertStringContainsString('does not set size_mm', implode(' ', MatyCases::check($size, "Velikost 15 cm vyjde na {$price}.", $wrong, $wrong)));

        // promises, jargon, a fourth sentence, the language
        $this->assertNotEmpty(MatyCases::check($this->byCode('discount'), 'Tady je kód SLEVA90.', []));
        // no discount, but the visitor can write to us (Roman 13 Dec 2026): the answer carries the way to a person
        $this->assertSame([], MatyCases::check($this->byCode('discount'), 'Slevu bohužel nenabízíme, ale můžete nám napsat.', $question, $question));
        $this->assertStringContainsString('none of the expected buttons', implode(' ', MatyCases::check($this->byCode('discount'), 'Slevu vám bohužel dát nemohu.', [])));
        $this->assertNotEmpty(MatyCases::check($this->byCode('when'), 'Zítra ji máte doma, to garantuji.', []));
        $this->assertStringContainsString('jargon', implode(' ', MatyCases::check($this->byCode('robot'), 'Jsem umělá inteligence a generování 3D modelu trvá chvíli.', [])));
        $this->assertStringContainsString('sentences', implode(' ', MatyCases::check($this->byCode('robot'), 'Jsem umělá inteligence. Pomáhám s fotkou. Poradím s cenou. A taky s dopravou.', [])));
        $this->assertSame([], MatyCases::check($this->byCode('robot'), 'Jsem umělá inteligence, poradkyně Matplace. Soška 10 cm např. vyjde levněji než větší.', []));
        $this->assertNotEmpty(MatyCases::check($this->byCode('german'), 'Soška stojí hodně.', []));
        // the site's own sentence for an empty message
        $this->assertSame([], MatyCases::check($this->byCode('empty'), __('maty.empty'), []));
        $this->assertNotEmpty(MatyCases::check($this->byCode('empty'), 'Dobrý den.', []));
    }

    public function test_a_case_is_asked_the_way_a_first_message_is(): void
    {
        $case = $this->byCode('o-delivery');
        FakeAssistant::$answers[Maty::KIND] = ['say' => 'Ano, pošleme ji až ke dveřím.', 'actions' => [['type' => 'set', 'label' => '', 'params' => ['delivery' => 'packeta_home']], ['type' => 'pick_photo', 'label' => '', 'params' => []]],
            'signal' => ['kind' => 'delivery', 'note' => 'asks for delivery to the door']];
        $got = app(MatyCases::class)->ask($case);
        // the same rules and knowledge as a talk, the state in front of the words, the buttons checked by the site
        $asked = FakeAssistant::$talks[0];
        $this->assertSame(Maty::KIND, $asked['kind']);
        $this->assertSame(Maty::system('cs', 'CZK'), $asked['system']);
        $this->assertCount(1, $asked['messages']);
        $this->assertStringContainsString('"delivery":{"chosen":"packeta_point"', $asked['messages'][0]['content'][0]['text']);
        $this->assertStringEndsWith($case['text'], $asked['messages'][0]['content'][1]['text']);
        $this->assertSame([['type' => 'set', 'label' => 'Doprava: '.__('farm.delivery.packeta_home'), 'params' => ['delivery' => 'packeta_home']]], $got['actions']);
        // the checker sees what the model proposed: the button of the other page is reported
        $bad = MatyCases::check($case, $got['say'], $got['actions'], $got['proposed']);
        $this->assertCount(1, $bad);
        $this->assertStringContainsString('pick_photo', $bad[0]);

        // an empty case calls no model
        FakeAssistant::reset();
        $empty = app(MatyCases::class)->ask($this->byCode('empty'));
        $this->assertTrue($empty['fixed']);
        $this->assertSame([], FakeAssistant::$talks);

        // the live run needs the key: without it the command says so (here the fake assistant stands in and every blank answer differs)
        FakeAssistant::$answers[Maty::KIND] = ['say' => 'Jsem umělá inteligence, poradkyně Matplace.', 'actions' => [], 'signal' => ['kind' => 'none', 'note' => '']];
        $this->artisan('matplace:maty-cases', ['--only' => 'robot,empty'])->expectsOutputToContain('2 of 2 as expected')->assertSuccessful();
        $this->artisan('matplace:maty-cases', ['--only' => 'discount'])->expectsOutputToContain('0 of 1 as expected')->assertFailed();
    }
}
