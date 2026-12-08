<?php

// "What stopped you?" under the price of an unpaid order (resources/views/partials/order_question.blade.php, App\Models\ExitAnswer::ON_ORDER_QUESTION)
return [
    'title' => 'What stopped you?',
    'reasons' => [
        'price' => 'Price',
        'delivery' => 'Delivery',
        'color' => 'Colour',
        'trying' => 'Just trying it out',
        'other' => 'Something else',
    ],
    'more' => 'Tell us what (optional)',
    'send' => 'Send',
    'close' => 'Close the question',
    'thanks' => 'Thank you, that helps us.',
];
