<?php

// "Why not order yet?" under the price of an unpaid order (resources/views/partials/order_question.blade.php, App\Models\ExitAnswer::ON_ORDER_QUESTION)
return [
    'title' => "We'd like your opinion",
    'question' => 'Why not order yet?',
    'reasons' => [
        'price' => 'It\'s too expensive for me',
        'delivery' => 'Delivery is too expensive',
        'color' => 'I want a different colour',
        'looking' => 'Just looking',
        'other' => 'Something else',
    ],
    'more' => 'Tell us what (optional)',
    'send' => 'Send',
    'close' => 'Close the question',
    'thanks' => 'Thank you, that helps us.',
];
