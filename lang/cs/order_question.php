<?php

// "Co vás zastavilo?" under the price of an unpaid order (resources/views/partials/order_question.blade.php, App\Models\ExitAnswer::ON_ORDER_QUESTION)
return [
    'title' => 'Co vás zastavilo?',
    'reasons' => [
        'price' => 'Cena',
        'delivery' => 'Doprava',
        'color' => 'Barva',
        'trying' => 'Jen to zkouším',
        'other' => 'Něco jiného',
    ],
    'more' => 'Napište nám, co (nepovinné)',
    'send' => 'Odeslat',
    'close' => 'Zavřít otázku',
    'thanks' => 'Děkujeme, pomůže nám to.',
];
