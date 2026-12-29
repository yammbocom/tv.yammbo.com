<?php

use App\Http\Controllers\AppTv\AppTvAuthController;
use App\Http\Controllers\AppTv\AppTvLibraryController;
use App\Http\Controllers\AppTv\AppTvStatusController;
use App\Http\Controllers\AppTv\AppTvWatchingController;
use App\Http\Controllers\AppTv\PortalCoreController;
use Illuminate\Http\Request;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return auth()->user();
});

/*
|--------------------------------------------------------------------------
| YamboTV APK — stateless JSON endpoints
|--------------------------------------------------------------------------
| Consumidos por NativeAuthAty + ActivateAty$StatusTask. Sin CSRF (API puro).
| Login por email/password; devuelve un JWT que el cliente debe reenviar como
| `Authorization: Bearer` en los endpoints que exponen datos de la cuenta.
*/

// Públicas: emiten credenciales o no revelan datos de una cuenta concreta.
// login/register van con throttle propio: son el punto de fuerza bruta.
Route::prefix('app-tv')->group(function () {
    Route::post('login', [AppTvAuthController::class, 'login'])->middleware('throttle:8,1');
    Route::post('register', [AppTvAuthController::class, 'register'])->middleware('throttle:5,10');

    // TV-LINK-QR-API-V54
    Route::post('tv-link/generate', [\App\Http\Controllers\AppTv\TvLinkController::class, 'generate'])->middleware('throttle:20,1');
    Route::post('tv-link/poll', [\App\Http\Controllers\AppTv\TvLinkController::class, 'poll'])->middleware('throttle:30,1');
    Route::get('version', \App\Http\Controllers\AppTv\AppVersionController::class)->middleware('throttle:60,1');
    Route::get('version-movil', \App\Http\Controllers\AppTv\MobileVersionController::class)->middleware('throttle:60,1');
    Route::get('mi-plan', \App\Http\Controllers\AppTv\MyPlanController::class)->middleware('throttle:60,1');
    Route::get('acceso-check', \App\Http\Controllers\AppTv\AccessCheckController::class)->middleware('throttle:60,1');
        Route::get('avatars', [\App\Http\Controllers\AppTv\AvatarsController::class, 'index'])->middleware('throttle:30,1');
    Route::get('trailer', \App\Http\Controllers\AppTv\TrailerController::class)->middleware('throttle:60,1');
    Route::get('ficha', \App\Http\Controllers\AppTv\FichaController::class)->middleware('throttle:60,1');
    Route::get('cinema', \App\Http\Controllers\AppTv\CinemaController::class)->middleware('throttle:60,1,app-cinema');
    Route::get('podcasts/home', [\App\Http\Controllers\AppTv\PodcastController::class, 'home'])->middleware('throttle:60,1');
    Route::get('podcasts/search', [\App\Http\Controllers\AppTv\PodcastController::class, 'search'])->middleware('throttle:30,1');
    Route::get('podcasts/show/{browseId}', [\App\Http\Controllers\AppTv\PodcastController::class, 'show'])
        ->where('browseId', 'MPSP[\w\-]{8,80}')->middleware('throttle:60,1');
    // TV-EXTRAS-API: novedades, perfiles y anuncios de la app de TV
    Route::get('news', \App\Http\Controllers\AppTv\TvNewsController::class)->middleware('throttle:60,1');
    Route::get('profiles', [\App\Http\Controllers\AppTv\TvProfilesController::class, 'index'])->middleware('throttle:60,1');
    Route::post('profiles/save', [\App\Http\Controllers\AppTv\TvProfilesController::class, 'save'])->middleware('throttle:30,1');
    Route::post('profiles/delete', [\App\Http\Controllers\AppTv\TvProfilesController::class, 'delete'])->middleware('throttle:30,1');
    Route::get('ads/next', [\App\Http\Controllers\AppTv\TvAdsController::class, 'next'])->middleware('throttle:60,1');
    Route::post('ads/event', [\App\Http\Controllers\AppTv\TvAdsController::class, 'event'])->middleware('throttle:60,1');
    Route::post('play', \App\Http\Controllers\AppTv\PlayController::class)->middleware('throttle:30,1');
});

// Cuenta y telemetría para las apps (nativas con X-App-Token / ?t=, SPA con sesión web).
// El middleware fija el usuario antes del throttle, que así cuenta por cuenta y no por IP.
Route::prefix('app-tv')
    ->middleware(\App\Http\Middleware\ResolveAppTvAccount::class)
    ->group(function () {
        Route::post('telemetry', \App\Http\Controllers\AppTv\TelemetryController::class)->middleware('throttle:60,1,app-telemetry');
        Route::get('me', [\App\Http\Controllers\AppTv\AppAccountController::class, 'me'])->middleware('throttle:60,1,app-me');
        Route::post('verification/resend', [\App\Http\Controllers\AppTv\AppAccountController::class, 'resendVerification'])->middleware('throttle:3,10,app-resend');
        Route::post('push-token', [\App\Http\Controllers\AppTv\AppAccountController::class, 'pushToken'])->middleware('throttle:30,1,app-push');
        Route::post('push-token/delete', [\App\Http\Controllers\AppTv\AppAccountController::class, 'pushTokenDelete'])->middleware('throttle:30,1,app-push-delete');
    });

// Privadas: el dueño sale de la sesión web o del JWT, nunca del request.
// StartSession es necesario porque el grupo `api` no arranca sesión y la SPA
// de /app se identifica con la cookie (fetch con credentials: 'same-origin').
Route::prefix('app-tv')
    ->middleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \App\Http\Middleware\ResolveAppTvUser::class,
    ])
    ->group(function () {
        Route::get('status', AppTvStatusController::class);

        // Yambo Library + Calendar (independiente de Stremio Cloud)
        Route::get('library', [AppTvLibraryController::class, 'index']);
        Route::get('library/status', [AppTvLibraryController::class, 'status']);
        Route::post('library/toggle', [AppTvLibraryController::class, 'toggle']);
        Route::post('library/progress', [AppTvLibraryController::class, 'progress']);
        Route::post('library/sync-episodes', [AppTvLibraryController::class, 'syncEpisodes']);
        Route::get('calendar', [AppTvLibraryController::class, 'calendar']);

        // Continuar viendo. Cada pestaña guarda como mucho cada 15 s.
        Route::get('watching', [AppTvWatchingController::class, 'index']);
        Route::post('watching', [AppTvWatchingController::class, 'save'])->middleware('throttle:60,1,app-watching');
        Route::post('watching/remove', [AppTvWatchingController::class, 'remove'])->middleware('throttle:60,1,app-watching-remove');
        Route::post('watching/import', [AppTvWatchingController::class, 'import'])->middleware('throttle:6,1,app-watching-import');
    });

/*
|--------------------------------------------------------------------------
| Mock portal API legacy (XuperTV) — para que el APK YamboTV cargue
|--------------------------------------------------------------------------
| El APK llama /api/portalCore/v8/active al startup; sin esto se queda en
| pantalla de carga porque el wrapper RxJava espera ActiveResult exitoso.
| Catch-all loguea otros endpoints portalCore que el APK pida — útil para
| iterar si la app pide más endpoints.
*/
Route::post('portalCore/v8/active', [PortalCoreController::class, 'active']);
Route::any('portalCore/{path?}', [PortalCoreController::class, 'fallback'])
    ->where('path', '.*');

