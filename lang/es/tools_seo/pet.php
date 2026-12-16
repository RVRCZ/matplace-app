<?php

return [
    'title' => 'Figura de su perro o gato a partir de una foto, en 3D',
    'heading' => 'Figura de perro o gato a partir de una foto',
    'description' => 'De una foto de su perro o gato, una figura 3D en minutos. Tres estilos, base con nombre, control de patas finas. La imprimimos o la descarga gratis.',
    'h1' => 'Figura de mascota a partir de una foto',
    'intro' => [
        'La herramienta convierte una foto de un perro, un gato u otro animal en una figura 3D para imprimir. Hay tres estilos: la realista conserva las proporciones y el pelo, la miniatura de mesa tiene las patas, la cola y las orejas engrosadas como si estuviera modelada en arcilla, y la de dibujo animado tiene la cabeza grande y formas redondeadas. La figura siempre se apoya en una base, que puede llevar el nombre.',
        'En los animales, lo que más se rompe al imprimir son las patas finas y la cola. Por eso medimos la figura terminada y le decimos cuánto mide su punto más fino. Por debajo de 2,5 mm le sugerimos otro estilo o un tamaño mayor. Una figura suele tardar de 1 a 3 minutos. El precio de impresión lo ve en la calculadora antes de pedir. Encarga la impresión con nosotros o descarga gratis el modelo para su impresora. Borramos la foto en cuanto la figura está hecha.',
    ],
    'steps' => [
        ['name' => 'Suba una foto de su mascota', 'text' => 'Un solo animal, el cuerpo entero con las patas y la cola, de lado o en ángulo, postura tranquila y fondo liso. Las fotos del otro lado y de atrás son opcionales.'],
        ['name' => 'Elija el estilo', 'text' => 'Realista, miniatura de mesa o dibujo animado. En la miniatura elige cuánto material añadir.'],
        ['name' => 'Elija el tamaño y la base', 'text' => 'El tamaño va de 30 a 250 mm. La base es ovalada, redonda o una peana más alta con nombre. El nombre es opcional.'],
        ['name' => 'Cree la figura', 'text' => 'Marque el consentimiento y pulse «Crear la figura». Tarda de 1 a 3 minutos; mientras tanto puede salir y volver con el enlace de la barra de direcciones.'],
        ['name' => 'Revísela y encargue la impresión', 'text' => 'Gire la figura y vea su punto más fino. La base y el nombre se cambian sin generar de nuevo. Después encargue la impresión o descargue el modelo.'],
    ],
    'faq' => [
        ['q' => '¿Qué foto funciona mejor?', 'a' => 'El animal entero de lado o en ángulo de tres cuartos, tomada a su altura, tranquilo, sentado o de pie, delante de un fondo liso. No debe aparecer ninguna persona: una mano que sujete al animal pasaría a formar parte de la figura. La correa y el collar no importan.'],
        ['q' => '¿Cuánto tarda?', 'a' => 'Normalmente de 1 a 3 minutos; la figura de dibujo animado, alrededor de un minuto más. Puede cerrar la página y volver con el enlace que aparece en la barra de direcciones al empezar.'],
        ['q' => '¿Cuánto cuesta?', 'a' => \App\Domain\Farm\ProductPrice::enabled() ? 'Puede crear una figura gratis dentro del límite diario (:guest sin cuenta, :account con cuenta). Cuando el modelo esté listo, verá el precio según el tamaño y la cantidad. El envío se cobra aparte. La descarga es gratuita.' : 'Crear una figura es gratis dentro del límite diario (:guest sin cuenta, :account con cuenta). Solo paga la impresión, que tiene un precio fijo según el tamaño, con el modelo a medida incluido: :statue_tiers (por pieza, sin envío). El modelo se puede descargar gratis.'],
        ['q' => '¿Qué tamaño puede tener la figura?', 'a' => 'De 30 a 250 mm en su dimensión más larga, base incluida. Una figura más pequeña tiene las patas y la cola más finas, por eso en tamaños pequeños recomendamos la miniatura o el estilo de dibujo animado.'],
        ['q' => '¿Y si las patas o la cola son finas?', 'a' => 'La página muestra cuántos milímetros mide el punto más fino. Por debajo de 2,5 mm se rompe con facilidad al imprimir. Ayuda la miniatura de mesa, que engrosa las patas, la cola y las orejas; también el estilo de dibujo animado o un tamaño mayor.'],
        ['q' => '¿Qué pasa con mi foto?', 'a' => 'La foto solo va a nuestro proveedor de generación de modelos (Tripo) y la borramos en cuanto la figura está hecha. En la figura de dibujo animado borramos también la imagen redibujada. Solo quien tiene el enlace ve la figura.'],
    ],
    'examples' => [],
];
