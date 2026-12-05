<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * www.yammbo.tv → yammbo.tv (301), siempre. Es global y corre antes de la sesión:
 * aquí no hay nada de tv.yammbo.com (eso vive en LegacyHostRedirect, dentro de `web`).
 */
class CanonicalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $next($request);
        }

        if (strtolower($request->getHost()) !== 'www.yammbo.tv') {
            return $next($request);
        }

        // getPathInfo() conserva la barra final (/app/ no debe pasar a /app).
        $qs = $request->getQueryString();
        $url = 'https://yammbo.tv'.$request->getPathInfo().($qs !== null && $qs !== '' ? '?'.$qs : '');

        return redirect()->away($url, 301)->header('Cache-Control', 'no-store');
    }
}
