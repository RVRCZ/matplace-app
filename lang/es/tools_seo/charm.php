<?php

// La página para la búsqueda «colgante personalizado impresión 3d» (docs/AP.md §12). 'heading' = el H1 de la página, 'h1' = el título del contenido bajo la herramienta.
return [
    'title' => 'Llavero con imagen o nombre, impreso en 3D, STL gratis',
    'heading' => 'Llavero y colgante con su propia imagen o nombre, impreso en 3D: para llaves, bolso y mochila',
    'description' => 'Una imagen, logo o nombre se convierte en un llavero en colores de filamento con el ojal arriba. Añada texto atrás. Lo imprimimos, o STL gratis.',
    'h1' => 'Cómo nace el llavero, dónde va el ojal y cuánto cuesta',
    'intro' => [
        'La herramienta convierte una imagen o un nombre en un llavero, un colgante para bolso, mochila, tirador de cremallera o etiqueta de regalo. La página se abre con una imagen: el llavero sigue su contorno. Si cambia a «Con nombre», obtiene una placa con el nombre; un texto, un logo o un relieve de una foto va en la cara trasera (con imagen o nombre, solo allí). Suba un PNG, JPG, WebP o SVG, elija un motivo de la biblioteca o escriba un nombre con una de treinta tipografías; los trozos sueltos de una tipografía se unen con un puente para que el colgante quede entero. El fondo desaparece solo y la imagen se reduce a 1 a 8 colores de filamentos que tenemos en la granja. El colgante sigue el contorno de la imagen, o es un círculo o un rectángulo, de 20 a 120 mm de ancho y de 2 a 6 mm de grosor, con un marco de hasta 3 mm alrededor de la imagen. El ojal empieza arriba, sobre el centro de masa, para que el llavero cuelgue recto; con un deslizador o arrastrándolo en la vista previa se mueve por el contorno, con un agujero de 2 a 6 mm y una pared de 1,5 a 3 mm. La anilla no se incluye en la pieza. Los colores van uno sobre otro, cada uno 0,6 mm más alto si no lo cambia.',
        'Un ejemplo de la calculadora en producción (28 de octubre de 2026, PLA): el fantasma alegre de la biblioteca, de 45 mm de ancho y 3 mm de grosor, pesa 3 g y se imprime en 7 minutos (cálculo /c/mca5ddgfzctt); el nombre Ela en caligráfica, de 60 mm de ancho, pesa 3,7 g y se imprime en 12 minutos (cálculo /c/gmfsgcpwmjl8). Varias unidades del mismo diseño se indican como cantidad y el precio por pieza baja; colgantes con nombres distintos son diseños distintos. Nuestra granja imprime hasta cuatro colores en una impresión, la base y tres más; confirma la bobina de cada color al encargar. El STL, un ZIP con un STL por color y el proyecto para el slicer se descargan gratis, sin registro.',
    ],
    'steps' => [
        ['name' => 'Suba una imagen o escriba un nombre', 'text' => 'Suba una imagen, elija una de la biblioteca o reutilice una subida antes. En lugar de una imagen puede escribir un nombre o un texto corto en una o dos líneas.'],
        ['name' => 'Afine el contorno y los colores', 'text' => 'Un deslizador de 0 a 100 fija cuánto fondo desaparece; los bordes se pueden suavizar hasta 1 mm. Elija el número de colores, asigne a cada uno un filamento en la ventana de colores y, si quiere, fusione dos colores en uno.'],
        ['name' => 'Ajuste el tamaño y el ojal', 'text' => 'Indique el ancho, el grosor y un marco de hasta 3 mm alrededor de la imagen, con borde biselado si lo quiere. Agarre el ojal en la vista previa y arrástrelo al punto del que debe colgar.'],
        ['name' => 'Encargue la impresión o descargue', 'text' => 'Junto a la vista previa ve las medidas; el cálculo tras «Continuar» muestra el precio y el tiempo exactos. También puede descargar el modelo como STL, ZIP con un STL por color o proyecto para el slicer, gratis y sin registro.'],
    ],
    'faq' => [
        ['q' => '¿Puedo usar solo un nombre en lugar de una imagen?', 'a' => 'Sí. Escriba una o dos líneas y elija una de treinta tipografías, de las sans serif en negrita a las manuscritas. La herramienta une los trozos sueltos con un pequeño puente para que el colgante quede entero, y lo avisa.'],
        ['q' => '¿Dónde puede ir el ojal y qué paso por él?', 'a' => 'Por defecto arriba, sobre el centro de masa, para que el llavero cuelgue recto. Puede moverlo a cualquier punto del contorno: con un deslizador o arrastrándolo en la vista 3D. El agujero mide de 2 a 6 mm, 3 mm por defecto, y la pared del aro de 1,5 a 3 mm. Por un agujero de 3 mm pasan una anilla de llaves corriente y un mosquetón de mochila; ninguno forma parte de la impresión.'],
        ['q' => '¿Qué tamaño de agujero necesita la anilla?', 'a' => 'Para una anilla normal de 25 a 30 mm basta un agujero de 4 a 5 mm; para un mosquetón o una anilla más gruesa, hasta 6 mm. La anilla no se incluye en la pieza.'],
        ['q' => '¿Puedo añadir un texto o un teléfono en la cara trasera?', 'a' => 'Sí. En el paso «Decoración» añade un texto, un logo o un relieve de una foto. La cara delantera es de la imagen o del nombre, así que con ellos las decoraciones van detrás; en una placa sin ninguno, también delante.'],
        ['q' => '¿Cómo se imprimen los colores?', 'a' => 'Los colores van uno sobre otro, cada uno de 0,4 a 1,2 mm más alto. Cada capa es así de un solo filamento, que se cambia a la altura correcta; el proyecto para OrcaSlicer, Bambu Studio y PrusaSlicer lleva los cambios. Los colores a ras de la superficie y el borde en color propio necesitan una impresora que cambia el filamento sola (AMS, MMU, ACE).'],
        ['q' => '¿De qué se imprime el colgante y aguanta en las llaves?', 'a' => 'Recomendamos PLA; se imprime plano, con la cara hacia arriba y sin soportes. Un grosor de 3 mm y una pared de ojal de 2 mm aguantan las llaves en el bolsillo, y la herramienta avisa de motivos finos por debajo de 0,8 mm. Para un colgante que se calentará, por ejemplo en un coche al sol, es mejor el PETG.'],
    ],
    'examples' => [
        'Fantasma alegre de 45 mm de ancho, blanco con ojos oscuros y mejillas rosas: 3 g, 7 minutos.',
        'Estrella amarilla sonriente de 50 mm de ancho, el ojal en una punta.',
        'Un llavero con el nombre Ela en caligráfica sobre una placa, de 60 mm de ancho, el ojal arriba.',
    ],
];
