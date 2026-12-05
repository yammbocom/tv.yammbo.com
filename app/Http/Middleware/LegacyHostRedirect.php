<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lleva a yammbo.tv las páginas de navegador que llegan por un host legacy
 * (tv.yammbo.com), pero solo a invitados: corre dentro del grupo `web`, tras la
 * sesión, y un usuario logueado se queda donde está (la cookie es host-only y
 * perdería la sesión). Las APK instaladas siguen usando el host viejo y no
 * admiten redirecciones, así que solo se redirige una lista cerrada de rutas y
 * nunca a clientes de app/WebView/fachada ni a PWA standalone de iOS. Con
 * config('tv.legacy_redirect') en 'off' (o sin definir) el host legacy no se toca.
 */
class LegacyHostRedirect
{
    /** Rutas de navegador que sí se redirigen (comparadas sin barras en los extremos). */
    private const EXACT = [
        '/', 'app', 'login', 'register', 'forgot-password', 'install',
        'pricing', 'privacy', 'terms', 'help', 'verifica-tu-correo',
    ];

    private const PREFIXES = ['app/', 'auth/', 'install/', 'ver/', 'pricing/'];

    /** Bajo auth/ pero con URL firmada (el host entra en la firma) o con efecto de estado. */
    private const NEVER = ['auth/logout', 'auth/verify-email/'];

    private const APP_UA = ['dalvik', 'okhttp', 'yammbo', '; wv)'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        if (! in_array($host, (array) config('tv.legacy_hosts', []), true)) {
            return $next($request);
        }

        $flag = (string) config('tv.legacy_redirect', 'off');
        if ($flag !== '301' && $flag !== '302') {
            return $next($request);
        }

        if ($this->isAppClient($request) || $this->isIosStandalone($request)) {
            return $next($request);
        }

        // Solo invitados. auth()->check() lee sesión/remember sin escribir nada.
        if (! auth()->guest()) {
            return $next($request);
        }

        if (! $this->isBrowserRoute($request)) {
            return $next($request);
        }

        $canonical = (string) config('tv.canonical_host', 'yammbo.tv');
        // getPathInfo() conserva la barra final (/app/ no debe pasar a /app).
        $qs = $request->getQueryString();
        $url = 'https://'.$canonical.$request->getPathInfo().($qs !== null && $qs !== '' ? '?'.$qs : '');

        return redirect()->away($url, (int) $flag)->header('Cache-Control', 'no-store');
    }

    private function isAppClient(Request $request): bool
    {
        if ($request->headers->has('X-App-Token')
            || $request->query->has('t')
            || $request->headers->has('X-Requested-With')
            || $request->headers->has('X-Forwarded-Host')) {
            return true;
        }

        $ua = strtolower((string) $request->userAgent());
        foreach (self::APP_UA as $needle) {
            if ($ua !== '' && str_contains($ua, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** PWA instalada en iOS: WebKit móvil sin `Safari/` en el UA (Safari normal sí lo manda). */
    private function isIosStandalone(Request $request): bool
    {
        $ua = (string) $request->userAgent();

        return (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad'))
            && str_contains($ua, 'Mobile/')
            && ! str_contains($ua, 'Safari/');
    }

    private function isBrowserRoute(Request $request): bool
    {
        $path = trim($request->path(), '/');
        $path = $path === '' ? '/' : $path;

        foreach (self::NEVER as $never) {
            if ($path === $never || str_starts_with($path.'/', $never)) {
                return false;
            }
        }

        if (in_array($path, self::EXACT, true)) {
            return true;
        }

        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
