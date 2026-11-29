<?php

// "Why are you leaving?" (resources/views/partials/exit_survey.blade.php, App\Models\ExitAnswer::REASONS)
return [
    'title' => 'Antes de irte: ¿qué no te convence?',
    'lead' => 'Basta un clic. Es anónimo y nos ayuda a mejorar la web.',
    'reasons' => [
        'price' => 'El precio es demasiado alto',
        'look' => 'El modelo no se ve como esperaba',
        'slow' => 'Tarda demasiado',
        'unclear' => 'No sé cómo continuar',
        'delivery' => 'El envío o el plazo no me convienen',
        'trust' => 'No estoy seguro del pago',
        'broken' => 'Algo no funciona',
        'looking' => 'Solo estoy mirando',
        'later' => 'Volveré más tarde',
        'other' => 'Otra cosa',
    ],
    'thanks' => '¡Gracias!',
    'more' => '¿Quieres contarnos más? (opcional)',
    'more_ph' => '¿Qué deberíamos mejorar?',
    'send' => 'Enviar',
    'close' => 'Cerrar',
    'skip' => 'Prefiero no responder',
    'sent' => 'Gracias, enviado.',
];
