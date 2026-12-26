<?php

// La página para la búsqueda «llavero con código qr» (docs/AP.md §1). 'heading' = el H1 de la página, 'h1' = el título del contenido bajo la herramienta.
return [
    'title' => 'Llavero con código QR y logotipo en 3D, modelo gratis',
    'heading' => 'Llavero con logotipo y código QR',
    'description' => 'Suba un logotipo y pegue un enlace. Delante, el logotipo en colores en relieve; detrás, un código QR liso que el móvil lee. Impresión o modelo gratis.',
    'h1' => 'Cómo se hace el llavero con código QR y cómo lograr que se lea bien',
    'intro' => [
        'La herramienta une dos cosas en un llavero: delante, un logotipo, una imagen o un nombre; detrás, un código QR con una dirección web o un texto corto. Los colores del logotipo se elevan uno sobre otro, cada uno 0,6 mm más alto si no lo cambia. El código, en cambio, queda al ras de la superficie, así que la parte trasera es lisa. El llavero mide de 36 a 80 mm de ancho y de 2,4 a 6 mm de grosor sin el logotipo, y tiene forma de etiqueta o de cuadrado redondeado con la argolla arriba en el centro. La herramienta vigila el tamaño del código: cada módulo debe medir al menos 0,9 mm; si no, indica cuánto acortar el enlace o ensanchar el llavero. También avisa cuando los colores del código y del llavero se parecen demasiado.',
        'Un ejemplo de un laminado de control (26 de diciembre de 2026, PLA): el llavero con nuestro logotipo, de 50 × 58 × 4,4 mm, tiene módulos de 1,4 mm y cuatro filamentos, y se imprime en unos 35 minutos con los cambios incluidos. Se imprime con el código hacia abajo y sin soportes. Dos colores comparten capa solo en los primeros 0,6 mm, donde está el código; por encima cada capa tiene un color, así que la impresora cambia de filamento pocas veces. Necesita una impresora que cambie el filamento sola. En nuestra granja imprimimos hasta cuatro colores por pieza, por eso el código puede compartir color con el logotipo.',
    ],
    'steps' => [
        ['name' => 'Pegue el enlace', 'text' => 'Elija si el código abre una web o muestra un texto. Una dirección más corta da módulos más grandes y una lectura más fácil. Bajo la vista previa ve cuánto mide un módulo.'],
        ['name' => 'Suba un logotipo o escriba un nombre', 'text' => 'Lo mejor es un dibujo con pocos colores lisos en PNG, JPG, WebP o SVG. Bajo el logotipo puede añadir un rótulo de hasta 24 caracteres, o usar solo el rótulo sin imagen.'],
        ['name' => 'Ajuste el tamaño y los colores', 'text' => 'Ajuste el ancho, el grosor y el agujero de la argolla; a su alrededor puede ir un anillo en uno de los colores del logotipo. Toque un círculo para cambiar el color del llavero, del código o de cada color del logotipo, y use las flechas para cambiar su orden.'],
        ['name' => 'Revise las dos caras y haga el pedido', 'text' => 'Los botones sobre la vista previa giran el llavero entre el logotipo y el código QR. Después continúe al precio de la impresión, o descargue el modelo gratis.'],
    ],
    'faq' => [
        ['q' => '¿Leerá el móvil el código de cualquier llavero?', 'a' => 'Necesita módulos bastante grandes y contraste. Lo más seguro es un código oscuro sobre fondo claro; en un llavero oscuro el código recibe una zona clara. Antes de un pedido grande, encargue una pieza y pruebe el código.'],
        ['q' => '¿Se puede cambiar el enlace después de imprimir?', 'a' => 'No, el código forma parte de la impresión. Si el destino puede cambiar, use una dirección de su propio dominio que pueda redirigir.'],
        ['q' => '¿Qué longitud de enlace cabe?', 'a' => 'Depende del ancho del llavero. Si el enlace es largo para el ancho elegido, la herramienta dice cuántos caracteres caben o cuántos milímetros de ancho hacen falta.'],
        ['q' => '¿Qué necesito para imprimirlo en casa?', 'a' => 'Una impresora que cambie el filamento sola (AMS, MMU, ACE) y tantas bobinas como colores tenga el llavero. El proyecto que descarga ya lleva los colores asignados. El código está en la primera capa en dos colores, así que no basta un cambio manual a una altura.'],
        ['q' => '¿Qué aro cabe en la argolla?', 'a' => 'El agujero mide 5 mm si no lo cambia y sirve para un aro de llaves común; se ajusta de 3 a 8 mm. El aro metálico no forma parte de la impresión.'],
    ],
    'examples' => [
        'Llavero de 50 mm con el logotipo de matplace: cuatro filamentos, el código en el verde oscuro del logotipo.',
        'Llavero azul con una huella y el nombre Rex, con un enlace web detrás.',
        'Llavero con el nombre Jana sin imagen, letras blancas sobre azul.',
    ],
];
