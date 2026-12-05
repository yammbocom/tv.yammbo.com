<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dominio canónico de Yammbo Tv
    |--------------------------------------------------------------------------
    | Los hosts legacy siguen sirviendo el mismo código (las APK instaladas
    | llevan tv.yammbo.com hardcodeado). El middleware CanonicalHost solo
    | redirige rutas de navegador, y solo si legacy_redirect no es 'off'.
    */

    'canonical_host' => env('TV_CANONICAL_HOST', 'yammbo.tv'),

    'legacy_hosts' => ['tv.yammbo.com', 'www.tv.yammbo.com'],

    // Hosts que son este mismo origen (no son una fachada/proxy).
    'own_hosts' => ['yammbo.tv', 'www.yammbo.tv', 'tv.yammbo.com'],

    // 'off' | '302' | '301'
    'legacy_redirect' => env('TV_LEGACY_REDIRECT', 'off'),

];
