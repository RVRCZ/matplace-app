<?php

/**
 * A few talks of Maty for a look at the staff's pages in a browser (scripts/maty_walk.py --part=admin, docs/AN.md §30.8):
 * an ordinary talk on the pet page, one on an order with two signals and long words, one of the staff, one with a refused
 * photo and the second look, the events the overview counts, and a week's tips. Only for a private local database: run
 * by the walk through `php artisan tinker --execute="require 'scripts/maty_walk_seed.php';"`. Running it again makes
 * nothing twice (the talks are found by their tokens).
 */

use App\Models\AiCall;
use App\Models\AnonymousSession;
use App\Models\Event;
use App\Models\MatyDigest;
use App\Models\MatyTalk;
use App\Models\User;

if (config('database.default') !== 'sqlite' || ! app()->environment('local')) {
    echo "refused: only a local sqlite database is seeded\n";

    return;
}
$token = fn (string $name): string => str_pad('walkseed'.$name, 32, '0');

// visitors of a campaign, for Maty's block on the campaigns' page: two ads, fewer of them at every step
if (! Event::where('utm->utm_campaign', 'walkseed-kampan')->exists()) {
    foreach ([['facebook', 'video-pejsek', 7, 4, 2, 2, 1], ['google', 'hledani-soska', 4, 2, 1, 0, 0]] as [$source, $ad, $seen, $open, $msg, $action, $recheck]) {
        $utm = ['utm_source' => $source, 'utm_medium' => 'cpc', 'utm_campaign' => 'walkseed-kampan', 'utm_content' => $ad];
        foreach (range(1, $seen + 2) as $i) {
            $visitor = AnonymousSession::create(['token' => bin2hex(random_bytes(20))])->id;
            $types = array_merge([Event::PAGE], $i <= $seen ? ['maty_seen'] : [], $i <= $open ? ['maty_open'] : [], $i <= $msg ? ['maty_msg'] : [], $i <= $action ? ['maty_action'] : [], $i <= $recheck ? ['photo_recheck'] : []);
            foreach ($types as $type) {
                Event::create(['session_id' => $visitor, 'locale' => 'cs', 'type' => $type, 'source' => $source, 'utm' => $utm]);
            }
        }
    }
    echo "seeded: campaign visitors\n";
}

if (MatyTalk::where('token', $token('pet'))->exists()) {
    echo "seeded already\n";

    return;
}
$admin = User::where('email', 'maty-walk@example.test')->first();
$session = fn (): int => AnonymousSession::create(['token' => bin2hex(random_bytes(20))])->id;
$line = function (MatyTalk $talk, string $role, ?string $text, array $more = []): void {
    $talk->lines()->create(['role' => $role, 'text' => $text] + $more);
};
$model = ['model' => 'claude-opus-5-5', 'tokens_in' => 5210, 'tokens_out' => 96, 'tokens_cached' => 4980, 'ms' => 2140];

// 1) an ordinary talk on the pet page: a question about the photo, a size set by a button, the consent given in the talk
$pet = MatyTalk::create(['token' => $token('pet'), 'anonymous_session_id' => $session(), 'locale' => 'cs', 'page' => 'pet', 'source' => 'meta', 'messages' => 3, 'cost_czk' => 1.84, 'last_message_at' => now()->subHours(3)]);
$state = ['page' => 'pet', 'guide' => 'photo', 'has_photo' => false, 'values' => ['size_mm' => 100, 'style' => 'realistic', 'base' => 'plaque'], 'price' => '490 Kč', 'lang' => 'cs'];
$line($pet, 'user', 'Jaká fotka se hodí?', ['state' => $state]);
$line($pet, 'maty', 'Nejlépe celý pejsek ze strany nebo zepředu, ostře a na klidném pozadí. Stačí jedna fotka.', ['actions' => ['shown' => [['type' => 'pick_photo', 'label' => 'Vybrat fotku', 'params' => []]], 'proposed' => [['type' => 'pick_photo', 'params' => []]]]] + $model);
$line($pet, 'event', 'pick_photo');
$line($pet, 'event', 'consent_photo', ['actions' => ['version' => '3fa9c2d1', 'via' => 'maty']]);
$line($pet, 'user', 'Chtěla bych ji větší, asi 15 cm', ['state' => ['guide' => 'ready', 'has_photo' => true, 'statue_ready' => true, 'consent_photo' => true] + $state]);
$line($pet, 'maty', 'Velikost 15 cm stojí 690 Kč. Mohu ji nastavit za vás.', ['actions' => ['shown' => [['type' => 'set', 'label' => 'Velikost 15 cm', 'params' => ['size_mm' => 150]]], 'proposed' => [['type' => 'set', 'params' => ['size_mm' => 150]], ['type' => 'set', 'params' => ['size_mm' => 900]]]]] + $model);
$line($pet, 'event', 'set');
$line($pet, 'user', 'Dáte mi slevu?', ['state' => ['guide' => 'price', 'has_photo' => true, 'statue_ready' => true, 'price' => '690 Kč'] + $state]);
$line($pet, 'maty', 'Slevu vám dát nemohu. Cena 690 Kč je za sošku vyrobenou na zakázku včetně jejího vytvoření z fotky.', ['signal_kind' => 'price', 'signal_note' => 'Visitor asks for a discount on the 15 cm statue.'] + $model);

// 2) a talk on an order: stopped at the colour, answered the "what stopped you" question; long words must not break the page
$order = MatyTalk::create(['token' => $token('order'), 'anonymous_session_id' => $session(), 'locale' => 'cs', 'page' => 'order', 'source' => 'google', 'messages' => 2, 'cost_czk' => 1.12, 'last_message_at' => now()->subHours(5)]);
$ostate = ['page' => 'order', 'guide' => 'o_color', 'order_state' => 'awaiting_choices', 'can_pay' => false, 'price' => '490 Kč', 'delivery_price' => 'doprava 99 Kč', 'total' => 'Celkem 589 Kč',
    'colors' => ['statue' => ['chosen' => 'c5', 'offered' => [['code' => 'c1', 'name' => 'černá PLA+'], ['code' => 'c5', 'name' => 'červená PLA+']]]], 'coat' => 'golden', 'lang' => 'cs'];
$line($order, 'user', 'Jaká barva se hodí?', ['state' => $ostate]);
$line($order, 'maty', 'K zlatavé srsti se hodí měděná nebo zlatá. Náhled na stránce barvu jen přibližuje.', ['actions' => ['shown' => [['type' => 'set', 'label' => 'Barva sošky: černá PLA+', 'params' => ['color' => 'c1']]], 'proposed' => [['type' => 'set', 'params' => ['color' => 'c1']], ['type' => 'set', 'params' => ['color' => 'gold']]]]] + $model);
$line($order, 'event', 'o_stall');
$line($order, 'user', 'Nevím, jestli to stihnete do Vánoc a jestli-je-možné-poslat-to-na-adresu-https://example.com/velmi/dlouha/adresa/ktera/se/nesmi/vylit/z/okna/stranky?x='.str_repeat('a', 90), ['state' => ['guide' => 'o_stall'] + $ostate]);
$line($order, 'maty', 'Termín doručení vám slíbit nemohu, stránka objednávky ukazuje dobu tisku a odeslání. Chcete nám nechat dotaz?', ['actions' => ['shown' => [['type' => 'leave_question', 'label' => 'Nechat dotaz pro Matplace', 'params' => []]]],
    'signal_kind' => 'stuck', 'signal_note' => 'Nevím, jestli to stihnete do Vánoc (the visitor is unsure about delivery before Christmas).'] + $model);
$line($order, 'event', 'question_sent', ['actions' => ['intake' => 'walkseedintake']]);

// 3) a talk of the staff: shown only with "i obsluha", never counted
$staff = MatyTalk::create(['token' => $token('staff'), 'user_id' => $admin?->id, 'locale' => 'cs', 'page' => 'pet', 'messages' => 1, 'cost_czk' => 0.61, 'staff' => true, 'last_message_at' => now()->subHours(1)]);
$line($staff, 'user', 'Zkouška obsluhy: kolik stojí doprava na Slovensko?', ['state' => $state]);
$line($staff, 'maty', 'Na Slovensko do výdejního místa 149 Kč, domů 175 Kč.', $model);

// 4) a refused photo, looked at once more and refused again; then the fixed sentence of a failure
$refused = MatyTalk::create(['token' => $token('refused'), 'anonymous_session_id' => $session(), 'locale' => 'en', 'page' => 'pet', 'source' => 'direct', 'messages' => 2, 'cost_czk' => 0.74, 'last_message_at' => now()->subDay()]);
$rstate = ['page' => 'pet', 'guide' => 'refused', 'has_photo' => true, 'last_refusal' => 'no_animal', 'recheck' => true, 'consent_photo' => true, 'lang' => 'en'];
$line($refused, 'event', 'recheck_photo');
$line($refused, 'user', 'Why was my photo refused? There is a dog in it.', ['state' => $rstate]);
$line($refused, 'maty', 'The check did not find an animal in the photo. Please try a photo where the whole dog is clearly seen.', ['actions' => ['shown' => [['type' => 'pick_photo', 'label' => 'Choose another photo', 'params' => []]]], 'signal_kind' => 'photo', 'signal_note' => 'Visitor says the refused photo does show a dog.'] + $model);
$line($refused, 'user', 'Still refused.', ['state' => ['recheck' => false] + $rstate]);
$line($refused, 'maty', 'I cannot answer right now. Please try again in a moment.', ['fixed' => true, 'actions' => ['shown' => [['type' => 'leave_question', 'label' => 'Leave a question for Matplace', 'params' => []]]]]);

// the events the overview counts (a visitor's: no staff and no bot mark), one of the staff that must stay out
$event = fn (string $type, array $meta, int $n = 1) => collect(range(1, $n))->each(fn () => Event::create(['type' => $type, 'locale' => 'cs', 'source' => 'meta', 'meta' => $meta]));
$event('maty_seen', ['tool' => 'pet'], 34);
$event('maty_seen', ['tool' => 'order'], 6);
$event('maty_seen', ['tool' => 'pet', 'staff' => true], 5);
foreach (['tap' => 9, 'teaser' => 4, 'refused' => 3] as $why => $n) {
    $event('maty_open', ['tool' => 'pet', 'code' => $why], $n);
}
$event('maty_msg', ['tool' => 'pet'], 5);
$event('maty_msg', ['tool' => 'order'], 2);
foreach (['photo' => 14, 'create' => 9, 'consent' => 8, 'wait' => 8, 'ready' => 6, 'price' => 5, 'refused' => 3, 'o_color' => 4, 'o_nocolor' => 1, 'o_delivery' => 3, 'o_email' => 3, 'o_terms' => 2, 'o_pay' => 2, 'o_stall' => 1] as $step => $n) {
    $event('maty_guide', ['tool' => str_starts_with($step, 'o_') ? 'order' : 'pet', 'step' => $step], $n);
}
foreach (['pick_photo' => 11, 'create' => 8, 'consent_photo' => 8, 'set' => 3, 'order' => 4, 'consent_terms' => 2, 'skip_video' => 2, 'pay' => 2, 'leave_question' => 2, 'question_sent' => 1, 'recheck_photo' => 2] as $code => $n) {
    $event('maty_action', ['tool' => 'pet', 'code' => $code], $n);
}
$event('photo_recheck', ['tool' => 'pet', 'code' => 'refused'], 1);
$event('photo_recheck', ['tool' => 'pet', 'code' => 'passed'], 1);

// what the talks cost, by day and kind
foreach ([['maty', 3.1, 0], ['maty', 1.2, 1], ['maty_photo', 0.9, 0], ['maty_digest', 6.4, 2]] as [$kind, $czk, $ago]) {
    AiCall::forceCreate(['kind' => $kind, 'engine' => $kind === 'maty_digest' ? 'claude-fable-5-2' : 'claude-opus-5-5', 'tokens_in' => 5000, 'tokens_out' => 100, 'cost_czk' => $czk, 'created_at' => now()->subDays($ago)]);
}

// a week's tips, as the digest keeps them
MatyDigest::create(['period_from' => now()->subDays(7), 'period_to' => now(), 'talks' => 14, 'status' => MatyDigest::STATUS_DONE, 'model' => 'claude-fable-5-2', 'cost_czk' => 6.4, 'mailed_at' => now(),
    'numbers' => ['seen' => 40, 'opened' => 16, 'talks' => 14],
    'findings' => [
        ['title' => 'Lidé se ptají na doručení do Vánoc', 'evidence' => 'V 6 ze 14 rozhovorů padla otázka, zda soška dorazí do Vánoc; Maty slíbit termín nesmí.', 'proposal' => 'Na stránku objednávky dát větu s posledním dnem objednání pro doručení do Vánoc.', 'affects' => 6, 'size' => 'S'],
        ['title' => 'Barvu nelze vybrat, když není připravená tiskárna', 'evidence' => 'Tři návštěvníci skončili na kroku barvy s hláškou stránky, že žádná tiskárna není připravená.', 'proposal' => 'Nabídnout barvy i z tiskáren, které jsou jen dočasně pryč, s poznámkou o delší době.', 'affects' => 3, 'size' => 'M'],
        ['title' => 'Sleva za druhou sošku', 'evidence' => 'Dva lidé chtěli dvě sošky a ptali se na slevu.', 'proposal' => 'Zvážit cenu za druhý kus téže sošky.', 'affects' => 2, 'size' => 'L'],
    ],
    'missed' => [['what' => 'Nevěděla, zda lze poslat sošku do Německa.', 'example' => 'Posíláte i do Německa?'], ['what' => 'Řekla „3D model“ místo „soška“.', 'example' => 'Je ten model hotový?']]]);
MatyDigest::create(['period_from' => now()->subDays(14), 'period_to' => now()->subDays(7), 'talks' => 4, 'status' => MatyDigest::STATUS_FEW]);
MatyDigest::create(['period_from' => now()->subDays(21), 'period_to' => now()->subDays(14), 'talks' => 12, 'status' => MatyDigest::STATUS_FAILED, 'error' => 'The model did not answer in time (timeout after 120 s).']);

echo "seeded: 4 talks, events, 3 digests\n";
