<?php

return [
    'title' => 'Política de privacidad',
    'effective' => 'Vigente desde el 29 de septiembre de 2026 · matplace s.r.o.',
    'footer' => ['privacy' => 'Política de privacidad', 'terms' => 'Condiciones de la granja de impresión', 'youtube' => 'Nuestro canal de YouTube'],

    'sections' => [
        [
            'h' => '1. Responsable del tratamiento',
            'p' => ['El responsable del tratamiento de sus datos personales es matplace s.r.o., número de identificación 22499008, con domicilio en Rybná 716/24, Staré Město, 110 00 Praga 1, República Checa, inscrita en el Registro Mercantil del Tribunal Municipal de Praga, expediente C 417491 («nosotros»). Contacto: info@matplace.com.'],
        ],
        [
            'h' => '2. Qué datos tratamos',
            'li' => [
                'Datos de la cuenta – nombre, correo, teléfono, dirección (si los rellena), cuenta de Google o Facebook vinculada.',
                'Archivos y solicitudes – modelos 3D, fotos y descripciones de texto con los que calculamos el precio o generamos un modelo.',
                'Consentimiento para la foto – de un cliente con sesión iniciada guardamos la fecha en que lo dio, para no preguntarle en cada modelo. Lo retira con el botón «cambiar» junto al consentimiento en la página del busto o de la mascota.',
                'Datos del pedido – material, color, precio, forma de entrega, dirección de envío, estado de la impresión.',
                'Grabación de la impresión – imágenes de la cámara de la impresora y el vídeo time-lapse hecho con ellas. Solo muestran la base de impresión y el objeto impreso; en un modelo hecho a partir de una foto, el vídeo muestra también la foto con la que se hizo (véase el punto 5).',
                'Datos de pago – los trata únicamente la pasarela de pago Stripe; nosotros guardamos solo el identificador y el estado del pago y su saldo de crédito.',
                'Datos del programa de socios – solo si participa en él: su código, los datos de pago de la comisión que usted mismo indique (por ejemplo un número de cuenta), el número de clics en su enlace sin direcciones IP y el listado de sus comisiones.',
                'Correo para un modelo a partir de una foto – si pide que le enviemos el enlace al modelo («Guarde su modelo»), guardamos la dirección, el modelo al que pertenece y si pidió un recordatorio. El recordatorio solo se envía si lo marca; el enlace «No deseo más correos» del correo lo cancela.',
                'Contacto para el aviso sobre un modelo a partir de una foto – cuando nos deja un correo o un teléfono mientras se crea el modelo («¿No quiere esperar?»), le enviamos allí el enlace al modelo terminado, o un mensaje de que el modelo no se pudo crear, y como máximo una oferta con el precio de la impresión y el enlace al pedido. No enviamos nada más.',
                'La conversación con Maty, la asistente – en la página de la figura de mascota y de su pedido responde una inteligencia artificial. Guardamos el texto de sus mensajes, sus respuestas, los botones que ha pulsado y el estado de la página (tamaño elegido, precio, color, envío). Maty no ve ni guarda la foto. Guardamos un correo solo cuando usted mismo lo escribe en «Dejar una pregunta a Matplace».',
                'Datos técnicos – dirección IP, tipo de navegador, hora de acceso, cookies necesarias.',
            ],
        ],
        [
            'h' => '3. Para qué tratamos los datos',
            'li' => [
                'Calcular el precio, imprimir y entregar los pedidos, gestionar su cuenta y su crédito – ejecución de un contrato (art. 6.1.b RGPD).',
                'Obligaciones contables y fiscales – obligación legal (art. 6.1.c RGPD).',
                'Seguridad del servicio y prevención de abusos – interés legítimo (art. 6.1.f RGPD).',
                'Guardar poco tiempo la foto frontal de un modelo hecho a partir de una foto (como máximo 14 días), para averiguar por qué un modelo no salió bien o por qué la comprobación rechazó la foto – su consentimiento dado con la foto (art. 6.1.a RGPD). Solo el operador ve la foto; no la cedemos a nadie ni entrenamos con ella ninguna inteligencia artificial.',
                'Publicar el vídeo time-lapse en YouTube – nuestro interés legítimo en mostrar nuestra producción (art. 6.1.f RGPD), al que puede oponerse en cualquier momento en la página del pedido; las impresiones hechas a partir de fotos solo con su consentimiento expreso (art. 6.1.a RGPD), véase el punto 5.',
            ],
        ],
        [
            'h' => '4. Con quién compartimos los datos',
            'p' => ['No vendemos datos. Solo los compartimos en la medida necesaria con estos encargados:'],
            'li' => [
                'Stripe, Inc. – pagos con tarjeta al recargar crédito (stripe.com/privacy).',
                'Anthropic, PBC – reconocer el objeto de una foto, revisar las fotos subidas y las respuestas de Maty, la asistente (anthropic.com/privacy).',
                'Google (Gemini, ai.google.dev) – preparar la foto antes de construir el modelo: la persona o el animal sin el fondo y con la parte que queda fuera del encuadre dibujada; solo cuando crea un modelo a partir de una foto. Enviamos la foto solo para esto.',
                'Tripo (VAST, tripo3d.ai) y Meshy (meshy.ai) – generar un modelo 3D a partir de una foto o un texto, solo si usa esta función. Les enviamos la foto solo para crear el modelo y la procesan fuera de la UE.',
                'Google Ireland Ltd. (Google Analytics) y Meta Platforms Ireland Ltd. (píxel de Meta): medición de visitas y de publicidad, solo si usted lo permitió en la barra de cookies.',
                'Packeta s.r.o.: nombre, dirección o punto de recogida, correo y teléfono para entregar un paquete.',
                'Google LLC (YouTube) – vídeos time-lapse cuya publicación ha autorizado.',
                'Hetzner Online GmbH – alojamiento, servidores en la UE.',
                'Transportistas – solo nombre, dirección y teléfono para entregar el paquete.',
            ],
        ],
        [
            'h' => '5. Vídeos de impresión y YouTube API Services',
            'p' => [
                'La cámara de la impresora graba cada impresión de nuestra granja y con sus imágenes hacemos un breve vídeo time-lapse. Puede verlo en la página de su pedido. En un modelo hecho a partir de una foto (busto, figura) conservamos la foto frontal como máximo 24 horas junto al modelo creado y, al pedir, una copia con el pedido, solo para estos vídeos, durante los 14 días en que guardamos las imágenes de la impresión; después la borramos. La foto aparece siempre en su propio vídeo y en un vídeo publicado en YouTube solo con su consentimiento.',
                'La casilla para publicar el vídeo siempre está desmarcada al hacer el pedido. Solo con su permiso subimos el vídeo como privado a nuestro canal de YouTube «Matplace – 3D». Nuestro equipo lo revisa antes de publicarlo. Para subirlo usamos YouTube API Services. A YouTube enviamos solo el vídeo con su título y descripción (material, color, tipo de impresora, tiempo de impresión); nunca su nombre, correo ni archivos subidos. En el pedido guardamos solo el identificador del vídeo en YouTube y su estado.',
                'Puede rechazar la publicación o retirar el consentimiento en cualquier momento en la página del pedido, aunque el vídeo ya esté en YouTube. Entonces borramos el vídeo de YouTube automáticamente. También puede pedir el borrado en info@matplace.com.',
                'Nuestra aplicación no accede a su cuenta de Google ni de YouTube y no lee ninguno de sus datos de YouTube. El acceso a la API de YouTube lo usa solo nuestro equipo para nuestro propio canal.',
                'Al ver vídeos en YouTube acepta las Condiciones de servicio de YouTube (https://www.youtube.com/t/terms). El tratamiento de datos por parte de Google se rige por la Política de privacidad de Google (https://policies.google.com/privacy). Puede revisar y retirar el acceso de cualquier aplicación a su cuenta de Google en https://myaccount.google.com/permissions.',
            ],
        ],
        [
            'h' => '6. Transferencias fuera de la UE',
            'p' => ['Stripe, Anthropic y Google tienen su sede en EE. UU., Tripo y Meshy fuera de la UE. Las transferencias se basan en las cláusulas contractuales tipo de la Comisión Europea u otro mecanismo del capítulo V del RGPD.'],
        ],
        [
            'h' => '7. Cuánto tiempo guardamos los datos',
            'li' => [
                'Cuenta – mientras exista; se borra o anonimiza en 30 días tras cerrarla.',
                'Pedidos y pagos – 5 años desde su finalización (normas contables y fiscales), facturas hasta 10 años según la ley.',
                'Guardamos durante 30 días las fotos de la solicitud inicial y del diseño de piezas para poder hacer cambios. Eliminamos las copias de trabajo de las piezas tras procesarlas. Las demás fotos para reconocimiento y generación se guardan un día como máximo y los archivos sin pedido, 30 días.',
                'Fotos para modelos 3D (busto, figura, mascota) – las fotos laterales, y la imagen que se crea de la foto antes de construir el modelo, se borran en cuanto se crea el modelo; la foto frontal tal como la envió se guarda como máximo 14 días (también la rechazada), para poder averiguar por qué un modelo no salió bien, y después se borra; si encarga la impresión, una copia queda 14 días con el pedido para el vídeo de su impresión y después se borra. Solo quien tenga el enlace ve el modelo terminado; a los visitantes sin cuenta se les borra a los 30 días.',
                'Vídeos time-lapse – con el pedido mientras exista su cuenta (la copia de la foto frontal de un modelo hecho a partir de una foto solo 14 días, véase el punto 5); en YouTube hasta que rechace la publicación, retire el consentimiento o los borremos.',
                'Correo para un modelo a partir de una foto – 180 días; durante ese tiempo no borramos el modelo aunque no esté pedido. Si se da de baja, no le enviamos nada más.',
                'Contacto para el aviso sobre un modelo a partir de una foto – lo borramos tras enviar la oferta o, si no, a más tardar 14 días después de crear el modelo; si el modelo falla, justo después de enviar el mensaje.',
                'Textos escritos en las herramientas de creación de modelos (el deseo para la foto, la descripción, la inscripción de la base) y el motivo por el que rechazamos una foto o un deseo – 90 días, para poder mejorar el servicio. La foto frontal se guarda con ellos solo 14 días (véase arriba).',
                'Conversaciones con Maty, la asistente – 90 días, para poder mejorar la página y sus respuestas; después las borramos.',
                'Registros técnicos – como máximo 12 meses.',
                'Datos del programa de socios – mientras participe; los registros de comisiones pagadas, 5 años (normas contables y fiscales).',
            ],
        ],
        [
            'h' => '8. Sus derechos',
            'p' => ['Tiene derecho de acceso, rectificación, supresión, limitación del tratamiento, portabilidad, oposición, a retirar el consentimiento en cualquier momento y a presentar una reclamación ante la Oficina checa de Protección de Datos (uoou.gov.cz). Envíe sus solicitudes a info@matplace.com; respondemos en 30 días.'],
        ],
        [
            'h' => '9. Borrar la cuenta y los datos',
            'p' => ['Puede borrar la cuenta usted mismo en su perfil (Mi cuenta → Perfil → Borrar la cuenta). O escriba desde el correo de su cuenta a info@matplace.com con el asunto «Borrar cuenta». En 30 días borramos o anonimizamos su perfil, datos de contacto, archivos subidos y vínculos con Google/Facebook, y borramos sus vídeos de YouTube. Los documentos que la ley nos obliga a conservar quedan en la contabilidad, anonimizados respecto a su perfil.'],
        ],
        [
            'h' => '10. Cookies y seguridad',
            'p' => ['Sin su consentimiento usamos solo cookies necesarias para iniciar sesión, proteger formularios y recordar sus opciones. Google Analytics y el píxel de Meta se cargan solo después de que los permita en la barra de cookies; puede cambiar su elección en cualquier momento con el enlace «Configuración de cookies» al pie de página. Nuestras propias estadísticas de visitas se llevan en nuestro servidor sin más cookies. La comunicación está cifrada (TLS), las contraseñas se guardan como hash unidireccional y nunca vemos los números de tarjeta.'],
        ],
        [
            'h' => '11. Cambios',
            'p' => ['Anunciaremos los cambios importantes en la web o por correo con al menos 14 días de antelación.'],
        ],
    ],
];
