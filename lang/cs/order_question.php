<?php

// "Proč zatím neobjednáváte?" under the price of an unpaid order (resources/views/partials/order_question.blade.php, App\Models\ExitAnswer::ON_ORDER_QUESTION)
return [
    'title' => 'Zajímá nás váš názor',
    'question' => 'Proč zatím neobjednáváte?',
    'reasons' => [
        'price' => 'Je to na mě drahé',
        'delivery' => 'Doprava je drahá',
        'color' => 'Chci jinou barvu',
        'looking' => 'Jen se dívám',
        'other' => 'Něco jiného',
    ],
    'more' => 'Napište nám, co (nepovinné)',
    'send' => 'Odeslat',
    'close' => 'Zavřít otázku',
    'thanks' => 'Děkujeme, pomůže nám to.',
];
