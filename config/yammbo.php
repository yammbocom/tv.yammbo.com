<?php

/*
 * Config propia de Yammbo Tv. Reemplaza las claves de config/wave.php que
 * usa el código nuestro, para poder retirar Wave sin dejar lecturas huérfanas.
 *
 * Las claves de Stripe se leen con env() aquí, en el fichero de config, que es
 * donde sigue funcionando con `config:cache`; llamar a env() desde un
 * controlador devuelve null cuando la config está cacheada.
 */

return [

    // Rol Spatie que se asigna al crear una cuenta y al cancelar una suscripción.
    'default_user_role' => 'registered',

    'billing_provider' => env('BILLING_PROVIDER', 'stripe'),

    'stripe' => [
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    /*
     * Addon de streams premium. La URL del proveedor vive en .env y NUNCA se
     * manda al navegador: el SPA instala /aio/{token}/manifest.json, que la
     * proxea. Antes iba escrita en App.js, o sea que viajaba en el bundle y
     * el dialogo "Compartir complemento" la repartia con un clic.
     */
    'aio' => [
        'base' => env('YAMBO_AIO_BASE'),
        'max_ips_per_day' => (int) env('YAMBO_AIO_MAX_IPS', 8),
    ],

    /*
     * Promo de alta: toda cuenta nueva recibe este plan durante N dias, sin
     * avisarle (fila en subscriptions con vendor_slug 'promo'). Pasado ese
     * plazo tiene que pagar: solo Premium (incluida esta promo) reproduce.
     * 0 = desactivada. Los usuarios anteriores conservan lo que ya tienen.
     * Nombre de env nuevo a proposito (TV_SIGNUP_TRIAL_DAYS): el antiguo
     * TV_SIGNUP_PROMO_DAYS valia 365 y ya no se lee.
     */
    'signup_promo' => [
        'days' => (int) env('TV_SIGNUP_TRIAL_DAYS', 7),
        'plan_id' => (int) env('TV_SIGNUP_PROMO_PLAN_ID', 3),
    ],

    /*
     * Avisos operativos a Telegram (Worker yammbo-alerts). La ruta del webhook
     * es un secreto compartido y vive solo en .env (YAMBO_ALERTS_PATH); nunca
     * se registra en logs ni se manda al navegador.
     */
    'alerts' => [
        'url' => env('YAMBO_ALERTS_URL', 'https://yammbo-alerts.yambo-es.workers.dev'),
        'path' => env('YAMBO_ALERTS_PATH'),
    ],

    /*
     * Monitor del reproductor (yambo:monitor-playback). Comprueba el addon
     * publico, el proveedor MovieMaster, sus CDNs desde el VPS y los avisos de
     * red bloqueada que manda el reproductor web.
     */
    'monitor' => [
        'base_url' => env('YAMBO_TV_BASE_URL', 'https://yammbo.tv'),
        'embed_url' => env('YAMBO_MONITOR_EMBED', 'https://api.moviemaster.lat/e/movie/550?autoplay=1'),
        'cdns' => [
            'https://latgw.fun/',
            'https://stream.andromedans.live/',
        ],
        'block_window_minutes' => 30,
        'block_min_installs' => 3,
        'refresh_max_hours' => 48,
    ],

];
