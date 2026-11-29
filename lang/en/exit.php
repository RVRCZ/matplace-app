<?php

// "Why are you leaving?" (resources/views/partials/exit_survey.blade.php, App\Models\ExitAnswer::REASONS)
return [
    'title' => 'Before you go: what is not right here?',
    'lead' => 'One click is enough. It is anonymous and helps us improve the site.',
    'reasons' => [
        'price' => 'The price is too high',
        'look' => 'The model does not look as I expected',
        'slow' => 'It takes too long',
        'unclear' => 'I do not know how to continue',
        'delivery' => 'Delivery or timing does not suit me',
        'trust' => 'I am not sure about the payment',
        'broken' => 'Something does not work',
        'looking' => 'I am just looking around',
        'later' => 'I will come back later',
        'other' => 'Something else',
    ],
    'thanks' => 'Thank you!',
    'more' => 'Would you like to tell us more? (optional)',
    'more_ph' => 'What should we improve?',
    'send' => 'Send',
    'close' => 'Close',
    'skip' => 'I would rather not answer',
    'sent' => 'Thank you, sent.',
];
