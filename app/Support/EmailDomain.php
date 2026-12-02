<?php

namespace App\Support;

/**
 * Filtro de correos en el registro: dominios mal escritos (hmail.com → gmail.com),
 * desechables (yopmail…) y dominios que no reciben correo. Esas cuentas nunca
 * confirman y los correos que se les mandan rebotan (y estropean la entrega del resto).
 *
 * Uso: if ($msg = EmailDomain::problem($email)) { ...rechazar con $msg... }
 */
class EmailDomain
{
    /** Proveedores grandes: no se consulta DNS (si el DNS falla, no se bloquea a casi nadie). */
    private const KNOWN = [
        'gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.es', 'outlook.com', 'outlook.es', 'live.com',
        'yahoo.com', 'yahoo.es', 'yahoo.com.mx', 'yahoo.com.ar', 'icloud.com', 'me.com', 'aol.com',
        'privaterelay.appleid.com', 'yammbo.com',
    ];

    /** Errores de tecleo frecuentes → dominio correcto. */
    private const TYPOS = [
        'hmail.com' => 'gmail.com', 'gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gmal.com' => 'gmail.com',
        'gamil.com' => 'gmail.com', 'gnail.com' => 'gmail.com', 'gmaill.com' => 'gmail.com', 'gmail.co' => 'gmail.com',
        'gmail.con' => 'gmail.com', 'gmail.cm' => 'gmail.com', 'gmail.om' => 'gmail.com', 'gmail.cpm' => 'gmail.com',
        'gmail.comm' => 'gmail.com', 'gmeil.com' => 'gmail.com', 'gimail.com' => 'gmail.com', 'gmali.com' => 'gmail.com',
        'hotmal.com' => 'hotmail.com', 'hotmial.com' => 'hotmail.com', 'hotmai.com' => 'hotmail.com', 'homail.com' => 'hotmail.com',
        'hotmail.co' => 'hotmail.com', 'hotmail.con' => 'hotmail.com', 'hotmil.com' => 'hotmail.com', 'hotamil.com' => 'hotmail.com',
        'outlok.com' => 'outlook.com', 'outllok.com' => 'outlook.com', 'outlook.con' => 'outlook.com', 'otlook.com' => 'outlook.com',
        'yahooo.com' => 'yahoo.com', 'yaho.com' => 'yahoo.com', 'yahoo.con' => 'yahoo.com', 'yahoo.co' => 'yahoo.com',
        'icloud.con' => 'icloud.com', 'iclod.com' => 'icloud.com', 'iclud.com' => 'icloud.com',
    ];

    /** Correos temporales/desechables. */
    private const DISPOSABLE = [
        'yopmail.com', 'yopmail.fr', 'mailinator.com', 'guerrillamail.com', 'guerrillamail.info', 'sharklasers.com',
        'grr.la', '10minutemail.com', 'temp-mail.org', 'tempmail.com', 'tempmail.net', 'tempail.com', 'trashmail.com',
        'getnada.com', 'dispostable.com', 'maildrop.cc', 'throwawaymail.com', 'fakeinbox.com', 'mohmal.com',
        'emailondeck.com', 'mintemail.com', 'moakt.com', 'mailnesia.com', 'mytemp.email', 'tempr.email',
        'discard.email', 'spamgourmet.com', 'mailcatch.com', 'inboxkitten.com', 'emailfake.com', '1secmail.com',
    ];

    /** Mensaje para el usuario si el correo no sirve; null si está bien. */
    public static function problem(mixed $email): ?string
    {
        if (! is_string($email)) {
            return null;   // array u otro tipo: lo rechaza la regla `email`/`string` de cada sitio
        }
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;   // el formato lo valida la regla `email` de cada sitio
        }
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);

        if (isset(self::TYPOS[$domain])) {
            return __('app-tv.auth.email_typo', ['suggestion' => $local.'@'.self::TYPOS[$domain]]);
        }
        if (in_array($domain, self::DISPOSABLE, true)) {
            return __('app-tv.auth.email_disposable');
        }
        if (in_array($domain, self::KNOWN, true)) {
            return null;
        }
        if (! self::receivesMail($domain)) {
            return __('app-tv.auth.email_no_domain', ['domain' => $domain]);
        }

        return null;
    }

    /** Resultado por dominio dentro de la petición (el controlador y User::creating preguntan los dos). */
    private static array $memo = [];

    /**
     * ¿El dominio recibe correo? No si declara «Null MX» (RFC 7505: un único MX a «.») o si
     * no tiene ni MX ni A. Si el DNS del servidor está caído (tampoco resuelve gmail.com)
     * se da por bueno: mejor dejar pasar un correo malo que bloquear a todos.
     */
    private static function receivesMail(string $domain): bool
    {
        if (array_key_exists($domain, self::$memo)) {
            return self::$memo[$domain];
        }
        $mx = @dns_get_record($domain.'.', DNS_MX);
        if (is_array($mx) && count($mx) === 1 && in_array($mx[0]['target'] ?? null, ['', '.'], true)) {
            return self::$memo[$domain] = false;
        }
        if (checkdnsrr($domain.'.', 'MX') || checkdnsrr($domain.'.', 'A')) {
            return self::$memo[$domain] = true;
        }

        return self::$memo[$domain] = ! checkdnsrr('gmail.com.', 'MX');
    }
}
