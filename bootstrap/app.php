<?php

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        \Lab404\Impersonate\ImpersonateServiceProvider::class,
        // DevDojo\Themes\ThemesServiceProvider ya no se registra: resolvía el tema
        // contra la tabla `themes`, que salió con el esquema de Wave. Lo que sí
        // hacía falta (Folio, componentes y vistas del tema) lo monta ahora
        // App\Providers\FolioServiceProvider sin tocar la base de datos.
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Cloudflare va por delante: sin esto la IP del cliente es la del edge
        // (distinta en cada petición) y ningún throttle por IP llega a saltar.
        $middleware->trustProxies(
            at: require __DIR__.'/../config/cloudflare-proxies.php',
            // Sin X_FORWARDED_HOST a propósito: Cloudflare reenvía la cabecera
            // tal cual la manda el cliente, así que confiar en ella deja que
            // cualquiera fije el host de la petición. Con eso, un POST a
            // /forgot-password genera el enlace de reseteo apuntando al dominio
            // del atacante y el correo sale legítimo desde aquí.
            headers: Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | Illuminate\Http\Request::HEADER_X_FORWARDED_PORT
                | Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
        );

        // Host canónico (yammbo.tv): www → apex siempre, antes de la sesión.
        $middleware->prepend(\App\Http\Middleware\CanonicalHost::class);

        // SharePreviewForGuests responde a invitados con ?ver en /app/, así que
        // tiene que ejecutarse antes que Authenticate (que, por prioridad, Laravel
        // adelanta por delante del orden declarado en la ruta).
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\SharePreviewForGuests::class,
        );

        // El dueño de telemetría/me/push-token sale del token o de la sesión: tiene que
        // fijarse antes del throttle (que Laravel adelanta por prioridad) para que el
        // límite cuente por cuenta y no por IP (varias TV detrás del mismo NAT).
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\ResolveAppTvAccount::class,
        );

        // Respuestas de la app iguales para todos → cacheables en Cloudflare.
        $middleware->appendToGroup('api', \App\Http\Middleware\AppTvEdgeCache::class);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(AppServiceProvider::HOME);

        $middleware->encryptCookies(except: [
            'theme',
        ]);

        // Yammbo Tv: detect user locale from ?lang, cookie, Accept-Language
        // LegacyHostRedirect va en `web` (tras la sesión) para no sacar de tv.yammbo.com
        // a los usuarios logueados: tv.yammbo.com → yammbo.tv solo para invitados.
        $middleware->web(append: [
            \App\Http\Middleware\DetectLocale::class,
            \App\Http\Middleware\LegacyHostRedirect::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            '/webhook/paddle',
            '/webhook/stripe',
        ]);

        $middleware->web(\RalphJSmit\Livewire\Urls\Middleware\LivewireUrlsMiddleware::class);

        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
