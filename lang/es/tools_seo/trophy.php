<?php

return [
    'title' => 'Trofeo a medida: figura con base y nombre (impresión 3D)',
    'description' => 'Trofeo desde una foto, una figura lista (balón, copa, bici, corredor) o tu modelo, sobre una base con placa. Series con nombres; precio al instante.',
    'h1' => 'Trofeo a medida con base y nombre',
    'intro' => [
        'La herramienta monta un trofeo: la figura se apoya en una base con placa y nombre. La figura sale de una foto de una persona o un animal, de nuestras figuras listas (balón, copa, estrella, medalla, bicicleta, corredor) o de tu propio modelo. El estilo facetado es dorado sobre una base negra con la inscripción dorada.',
        \App\Domain\Farm\ProductPrice::enabled() ? 'Escriba cada nombre en una línea. Puede añadir una dedicatoria en la base y encargar todo el conjunto a la vez.' : '¿Necesitas más piezas? Escribe los nombres uno bajo otro, una línea es una pieza, la segunda línea tras un punto y coma. La figura se crea una vez, cada nombre es solo otra base. Una pieza y cada pieza de una serie tienen un precio fijo según la altura de la figura. Si la figura es más alta de lo que cubre la lista de precios, enviamos el precio de la serie de forma individual en un día laborable.',
    ],
    'steps' => [
        ['name' => 'Elige la figura', 'text' => 'Sube una foto, elige una figura lista o sube tu propio modelo.'],
        ['name' => 'Ajusta estilo y tamaño', 'text' => 'Estilo facetado o liso y la altura de la figura de 80 a 200 mm.'],
        ['name' => 'Elige la base', 'text' => 'Peana con placa, redonda, cuadrada, hexágono o columna, y su altura.'],
        ['name' => 'Escribe la inscripción', 'text' => 'La primera y la segunda línea en la placa. La página muestra al instante si el nombre cabe.'],
        ['name' => 'Pide', 'text' => 'El precio se ve bajo los ajustes. Una serie con nombres se pide y se paga de una vez, con un solo envío.'],
    ],
    'faq' => [
        ['q' => '¿Cuánto cuesta un trofeo?', 'a' => \App\Domain\Farm\ProductPrice::enabled() ? 'El precio que aparece junto al modelo incluye la base. Para un conjunto verá el precio total y la media por trofeo. El envío se cobra aparte.' : 'Una pieza y cada pieza de una serie tienen un precio fijo según la altura de la figura: :trophy_tiers (por pieza, sin envío).'],
        ['q' => '¿Cuántas piezas a la vez?', 'a' => 'Como máximo 50 piezas con nombres en una serie.'],
        ['q' => '¿De qué colores es el trofeo?', 'a' => 'Figura dorada, base negra e inscripción dorada. Los colores se ajustan solos.'],
        ['q' => '¿Y si el nombre es largo?', 'a' => 'La página lo marca en rojo al instante y bloquea el pedido hasta que lo acortes.'],
        ['q' => '¿Puedo subir mi propio modelo?', 'a' => 'Sí, un archivo STL, 3MF u OBJ, por ejemplo de Printables.'],
    ],
    'examples' => [],
];
