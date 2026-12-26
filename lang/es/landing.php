<?php

return [
    'seo' => [
        'title' => 'Yammbo Tv — Todo el entretenimiento, en un solo lugar',
        'description' => 'Películas, series, TV en vivo y mucho más. Un catálogo infinito en una app pulida, disponible en tu móvil, web, Android TV y más.',
    ],

    'hero' => [
        'badge' => 'Streaming ilimitado',
        'heading_1' => 'Todo el entretenimiento',
        'heading_2' => 'en un solo lugar',
        'tagline' => 'Miles de películas, series, documentales y canales de TV en vivo. Descubre, organiza y mira todo desde Yammbo Tv — disponible en tu móvil, TV, navegador y más.',
        'cta_primary' => 'Empieza ahora',
        'cta_secondary' => 'Ver planes',
        'hint' => 'Cancela cuando quieras · Sin permanencia',
    ],

    // Textos de las capturas del reproductor. Vivían como ternarios de idioma
    // dentro de index.blade.php: salían bien en ES y EN, pero no había forma de
    // traducirlos sin tocar la plantilla.
    'shots' => [
        'discover_alt' => 'Pantalla de inicio de Yammbo Tv con el catálogo de películas y series',
        'discover_caption' => 'Catálogo — descubre qué ver',
        'detail_alt' => 'Ficha de un título en Yammbo Tv con sinopsis, géneros y reparto',
        'detail_caption' => 'Ficha de título — sinopsis, géneros y reparto',
        'search_alt' => 'Búsqueda en Yammbo Tv con resultados de películas y series',
        'search_caption' => 'Búsqueda instantánea en todo el catálogo',
        'board_alt' => 'Pantalla de inicio con continuar viendo en Yammbo Tv',
        'board_caption' => 'Inicio — continúa donde lo dejaste',
    ],

    'ui' => [
        'close' => 'Cerrar',
    ],

    'features' => [
        'heading' => 'Una experiencia hecha para disfrutar',
        'subheading' => 'Yammbo Tv reúne lo mejor del streaming en una interfaz limpia, rápida y pensada para ti.',
        'group3_heading' => 'Inicio, con todo donde lo dejaste',

        'f1_title' => 'Catálogo infinito',
        'f1_body' => 'Accede a cientos de miles de películas y series gracias a nuestros catálogos expandibles. Siempre hay algo nuevo que descubrir.',

        'f2_title' => 'Multi-dispositivo',
        'f2_body' => 'Úsalo en móviles Android, Android TV, Google TV y Fire TV, Windows o en el navegador. Tu cuenta, todos tus dispositivos.',

        'f3_title' => 'Subtítulos en tu idioma',
        'f3_body' => 'Subtítulos automáticos en decenas de idiomas para que nunca te pierdas un diálogo, sin importar el país de la producción.',

        'f4_title' => 'Alta calidad',
        'f4_body' => 'Las fuentes de reproducción vienen en alta calidad. La calidad final depende de la fuente de cada título.',

        'f5_title' => 'Chromecast',
        'f5_body' => 'Envía a tu televisor lo que ves en el reproductor web, con Chromecast.',

        'f6_title' => 'Sin anuncios',
        'f6_body' => 'Tu tiempo vale. Nada te interrumpe con publicidad durante la reproducción.',

        'f7_title' => 'Estrena antes',
        'f7_body' => 'Recibe antes que nadie las nuevas funciones y mejoras de la app.',

        'f8_title' => 'Soporte 24/7',
        'f8_body' => 'Nuestro equipo está listo para ayudarte por correo y chat.',
    ],

    'pricing' => [
        'heading' => 'Elige el plan perfecto para ti',
        'subheading' => 'Paga mensual o anual. Cambia o cancela cuando quieras, sin compromisos.',
        'monthly' => 'Mensual',
        'yearly' => 'Anual',
        'save' => 'Ahorra hasta 25%',
        'recommended' => 'Recomendado',
        'per_month' => '/mes',
        'per_year' => '/año',
        'cta' => 'Suscribirme',
        'cta_choose' => 'Elegir plan',
        'cta_current' => 'Plan actual',
        'already_subscribed' => 'Ya tienes :plan activo',
        'already_until' => 'hasta :date',
        'view_subscription' => 'Ver mi suscripción',
        'cta_login' => 'Inicia sesión para suscribirte',
        'special_price' => 'Precio especial para :country',
    ],

    // Descripciones de los planes. Viven aquí y no en la columna `description`
    // de la tabla `plans` porque esa es un texto único: la página salía en
    // inglés con las tres tarjetas en español.
    'plans' => [
        'basic' => 'Perfecto para empezar a disfrutar del streaming',
        'standard' => 'La mejor opción para familias y cinéfilos',
        'premium' => 'La experiencia definitiva de streaming sin límites',
    ],

    'faq' => [
        'heading' => 'Preguntas frecuentes',
        'q1_q' => '¿Cómo empiezo?',
        'q1_a' => 'Crea tu cuenta y empieza a ver al instante.',
        'q2_q' => '¿En qué dispositivos puedo usar Yammbo Tv?',
        'q2_a' => 'Móviles Android, Android TV, Google TV y Fire TV, Windows, y el navegador de cualquier computadora. No hay app para iPhone ni Apple TV. El reproductor web funciona con Chromecast.',
        'q3_q' => '¿Puedo cancelar en cualquier momento?',
        'q3_a' => 'Sí. Cancela desde la sección "Mi cuenta" en un solo clic. Mantienes el acceso hasta el fin del período pagado.',
        'q4_q' => '¿Cuántos dispositivos puedo usar a la vez?',
        'q4_a' => 'Basic: 1 dispositivo a la vez. Standard: 2 a la vez. Premium: 3 a la vez.',
        'q5_q' => '¿Qué calidad de imagen ofrecen?',
        'q5_a' => 'Todas las fuentes vienen en alta calidad; la calidad final depende de la fuente de cada título.',
    ],

    'cta' => [
        'heading' => 'Tu próxima maratón empieza aquí',
        'subheading' => 'Regístrate gratis y descubre por qué miles disfrutan Yammbo Tv todos los días.',
        'button' => 'Empezar gratis',
    ],

    'nav' => [
        'app' => 'Abrir app',
        'pricing' => 'Planes',
        'help' => 'Ayuda',
        'login' => 'Iniciar sesión',
        'register' => 'Crear cuenta',
        'my_account' => 'Mi cuenta',
    ],

    'footer' => [
        'tagline' => 'Todo el entretenimiento, en un solo lugar.',
        'section_product' => 'Producto',
        'section_company' => 'Empresa',
        'section_legal' => 'Legal',
        'section_follow' => 'Síguenos',

        'link_app' => 'Abrir aplicación',
        'link_pricing' => 'Planes y precios',
        'link_download' => 'Descargar',
        'link_features' => 'Características',

        'link_about' => 'Sobre nosotros',
        'link_blog' => 'Blog',
        'link_help' => 'Centro de ayuda',
        'link_contact' => 'Contacto',

        'link_terms' => 'Términos de servicio',
        'link_privacy' => 'Política de privacidad',
        'link_cookies' => 'Cookies',
        'link_refund' => 'Política de reembolsos',

        'copyright' => '© :year Yammbo Tv. Todos los derechos reservados.',
    ],
];
