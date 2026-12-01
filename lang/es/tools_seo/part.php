<?php

return [
    'title' => 'Pieza de repuesto a medida desde una foto (impresión 3D)',
    'description' => 'Sube una foto de una pieza de repuesto y escribe qué es. La IA diseña un modelo con medidas exactas, ajustas cada medida con un deslizador y pides la pieza.',
    'h1' => 'Pieza de repuesto a medida desde una foto o una descripción',
    'intro' => [
        'La herramienta diseña una pieza técnica: un engranaje, un soporte, una tapa, un separador o un adaptador. Basta una foto de la pieza, una foto del lugar al que pertenece o una foto junto a una regla, y una frase sobre qué es. La IA solo pregunta por las dos o tres medidas sin las que no se puede y rellena cada una con una estimación a partir de las fotos. Tú solo la confirmas o escribes tu valor.',
        'El resultado es un modelo paramétrico con medidas exactas. Cada medida tiene un deslizador y un campo numérico, la pieza se redibuja tras un cambio y ves enseguida un precio orientativo de impresión. Una estimación desde una foto es solo eso: mide con calibre las medidas de las que depende el ajuste antes de pedir. Borramos las fotos del servidor tras el diseño.',
    ],
    'steps' => [
        ['name' => 'Añade fotos y una frase', 'text' => 'Sube hasta tres fotos: la pieza sola, el lugar al que va y la pieza junto a una regla. Cada una es opcional, con una basta. Escribe qué es y dónde va.'],
        ['name' => 'Confirma las medidas', 'text' => 'Mostramos dos o tres medidas de las que depende la pieza, cada una con una estimación desde las fotos. Confírmalas o sobrescríbelas con valores medidos.'],
        ['name' => 'Deja que se diseñe la pieza', 'text' => 'Pulsa «Diseñar la pieza». El diseño tarda un momento y luego el modelo se abre en la vista previa.'],
        ['name' => 'Ajusta las medidas y el color', 'text' => 'Mueve un deslizador o escribe un número para cada medida. Elige un color y, si quieres, di con palabras qué cambiar.'],
        ['name' => 'Ve a la impresión', 'text' => 'El botón te lleva directo al pedido, donde ves el precio exacto antes de pagar nada.'],
    ],
    'faq' => [
        ['q' => '¿Qué piezas diseña la herramienta?', 'a' => 'Piezas técnicas sencillas que se describen con medidas: engranajes, soportes, tapas, tapones, separadores, adaptadores y similares. Si la cosa entera es demasiado grande, diseña una parte imprimible, por ejemplo un mango o una contera.'],
        ['q' => '¿Qué no sabe hacer?', 'a' => 'No diseña una pieza a partir de un plano con tolerancias, una rosca según norma ni una pieza que deba soportar mucha carga. Un engranaje de plástico en la caja de un taladro no durará mucho, y la herramienta lo dice junto al diseño.'],
        ['q' => '¿Encajará la pieza exactamente?', 'a' => 'Eso nadie lo puede garantizar. Las medidas desde una foto son una estimación que puede errar unos pocos por ciento. Mide con calibre las que determinan el ajuste antes de pedir y sobrescríbelas en el panel.'],
        ['q' => '¿Cuánto cuesta imprimir la pieza?', 'a' => 'Bajo la vista previa ves un rango de precio según el volumen de la pieza, el material y las unidades. La página siguiente muestra el precio exacto antes de que pagues nada. El diseño es gratis, pero el número de diseños gratis es limitado.'],
        ['q' => '¿Y si no se puede diseñar la pieza?', 'a' => 'La página lo dice enseguida. Puedes subir tu propio modelo o dejar un correo y te escribimos cuando se consiga. No pagas nada por ello.'],
        ['q' => '¿Qué pasa con mis fotos?', 'a' => 'Solo las usamos para diseñar la pieza. La copia con la que trabaja el diseño se borra después; otra copia para los cambios con palabras se guarda 30 días como máximo.'],
    ],
    'examples' => [],
];
