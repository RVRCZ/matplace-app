<?php

// "¿Qué le ha frenado?" under the price of an unpaid order (resources/views/partials/order_question.blade.php, App\Models\ExitAnswer::ON_ORDER_QUESTION)
return [
    'title' => '¿Qué le ha frenado?',
    'reasons' => [
        'price' => 'El precio',
        'delivery' => 'El envío',
        'color' => 'El color',
        'trying' => 'Solo estoy probando',
        'other' => 'Otra cosa',
    ],
    'more' => 'Díganos qué (opcional)',
    'send' => 'Enviar',
    'close' => 'Cerrar la pregunta',
    'thanks' => 'Gracias, nos ayuda mucho.',
];
