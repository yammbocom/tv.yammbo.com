<?php

namespace App\Http\Middleware;

use App\Support\AppTvToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dueño de los endpoints de cuenta/telemetría de las apps (/api/app-tv/telemetry,
 * me, verification/resend, push-token).
 *
 * - Apps nativas: token manage en X-App-Token o ?t= (como acceso-check y play;
 *   se acepta caducado con firma válida, ver AppTvToken). Sin cookies ni sesión.
 * - SPA web: sin token, sesión web (solo entonces se arranca la sesión).
 *
 * El usuario queda en el atributo `app_user` y como resolver de $request->user(),
 * así el throttle de la ruta cuenta por cuenta y no por IP (varias TV en un NAT).
 */
class ResolveAppTvAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) ($request->header('X-App-Token') ?: $request->query('t', ''));

        if ($token !== '') {
            [$user, $expired] = AppTvToken::resolve($token);
            if (! $user) {
                return $this->unauthenticated();
            }
            $this->publish($request, $user);
            // Caducado vale para leer y medir; lo que ata algo a la cuenta lo mira (push-token).
            $request->attributes->set('app_token_expired', (bool) $expired);

            return $next($request);
        }

        // Con cookie, un POST desde otra web (o desde un subdominio, que SameSite=Lax
        // no frena) actuaría en nombre de quien tenga sesión: solo desde nuestro origen.
        if (! $request->isMethodSafe() && ! $this->sameOrigin($request)) {
            return response()->json(['ok' => false, 'error' => 'bad_origin'], 403);
        }

        return (new Pipeline(app()))
            ->send($request)
            ->through([
                \Illuminate\Cookie\Middleware\EncryptCookies::class,
                \Illuminate\Session\Middleware\StartSession::class,
            ])
            ->then(function (Request $request) use ($next) {
                $user = Auth::guard('web')->user();
                if (! $user) {
                    return $this->unauthenticated();
                }
                $this->publish($request, $user);

                // Igual que ResolveAppTvUser: un fetch de la SPA no debe quedar como "página anterior".
                $previous = $request->hasSession() ? $request->session()->previousUrl() : null;
                $response = $next($request);
                if ($previous !== null && $request->hasSession()) {
                    $request->session()->setPreviousUrl($previous);
                }

                return $response;
            });
    }

    private function publish(Request $request, $user): void
    {
        $request->attributes->set('app_user', $user);
        $request->setUserResolver(fn () => $user);
    }

    private function sameOrigin(Request $request): bool
    {
        $from = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        $host = $from ? parse_url($from, PHP_URL_HOST) : null;
        if (! is_string($host) || $host === '') {
            return false;
        }
        $allowed = array_filter([
            $request->getHost(),
            parse_url((string) config('app.url'), PHP_URL_HOST),
            // Fachada que reenvía a este origen: el navegador no puede fijar esta cabecera.
            $request->headers->get('X-Forwarded-Host'),
        ]);

        return in_array(strtolower($host), array_map('strtolower', $allowed), true);
    }

    private function unauthenticated(): Response
    {
        return response()->json(['ok' => false, 'error' => 'unauthenticated'], 401);
    }
}
