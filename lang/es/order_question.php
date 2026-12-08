<?php

// "¿Por qué no lo pide todavía?" under the price of an unpaid order (resources/views/partials/order_question.blade.php, App\Models\ExitAnswer::ON_ORDER_QUESTION)
return [
    'title' => 'Nos interesa su opinión',
    'question' => '¿Por qué no lo pide todavía?',
    'reasons' => [
        'price' => 'Es caro para mí',
        'delivery' => 'El envío es caro',
        'color' => 'Quiero otro color',
        'looking' => 'Solo estoy mirando',
        'other' => 'Otra cosa',
    ],
    'more' => 'Díganos qué (opcional)',
    'send' => 'Enviar',
    'close' => 'Cerrar la pregunta',
    'thanks' => 'Gracias, nos ayuda mucho.',
];
