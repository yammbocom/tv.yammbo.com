<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Píxel de Meta (el mismo que Music) con aviso de cookies: decide si una página
 * puede llevarlo. Meta recibe la URL completa, así que las páginas con un token en
 * ella se quedan fuera, igual que las apps. Login y registro tampoco lo llevan:
 * tienen campos de correo y contraseña que el script de Meta podría leer.
 * La vista es partials/meta-pixel y nada se carga sin el "Aceptar" del visitante.
 */
class MetaPixel
{
    private const SIGNUP_KEY = 'meta_pixel_signup';

    /** Un alta anotada hace más de esto ya no se cuenta. */
    private const SIGNUP_TTL = 1800;

    /** Parámetros que identifican a alguien o dan acceso a algo. */
    private const PRIVATE_KEYS = ['t', 'token', 'session_id', 'email', 'signature', 'hash', 'code'];

    public static function id(): string
    {
        return (string) config('tv.meta_pixel_id');
    }

    /** $ownQuery: la página quita ella misma su query antes de cargar el píxel. */
    public static function allowed(Request $request, bool $ownQuery = false): bool
    {
        if (self::id() === '' || strtolower($request->getHost()) !== config('tv.canonical_host')) {
            return false;
        }

        if ($request->headers->has('X-App-Token') || $request->headers->has('X-Forwarded-Host') || self::isApp((string) $request->userAgent())) {
            return false;
        }

        $keys = array_map(fn ($key) => strtolower((string) $key), array_keys($request->query->all()));

        return $ownQuery || array_intersect(self::PRIVATE_KEYS, $keys) === [];
    }

    /** Los navegadores internos de las redes también son WebView, y de ahí llegan los anuncios. */
    private static function isApp(string $ua): bool
    {
        if (preg_match('/FBAN|FBAV|FB_IAB|Instagram|TikTok|musical_ly|Bytedance/i', $ua)) {
            return false;
        }

        // yammbo-crm es quien mira desde el CRM qué webs llevan píxel.
        return (bool) preg_match('/dalvik|okhttp|yammbo(?!-crm)|; wv\)/i', $ua);
    }

    /** Anota el alta hecha en la web; la cuenta la siguiente página que lleve el píxel. */
    public static function rememberSignup(): void
    {
        if (request()->hasSession()) {
            session()->put(self::SIGNUP_KEY, ['id' => 'tv-signup-'.Str::random(20), 'at' => time()]);
        }
    }

    /** Id del alta pendiente de contar (una sola vez), o null. */
    public static function pullSignup(): ?string
    {
        if (! request()->hasSession() || ! session()->has(self::SIGNUP_KEY)) {
            return null;
        }
        $signup = session()->pull(self::SIGNUP_KEY);

        return time() - (int) ($signup['at'] ?? 0) <= self::SIGNUP_TTL ? $signup['id'] : null;
    }
}
