<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Envia avisos al Worker yammbo-alerts (Telegram @yammbo_alerts_bot).
 *
 * La URL lleva al final la ruta secreta del webhook (YAMBO_ALERTS_PATH). Por eso
 * nunca se registra la URL completa ni el mensaje de una excepcion de red, que
 * podria incluirla.
 */
class YamboAlerts
{
    public static function send(array $payload): bool
    {
        $base = rtrim((string) config('yammbo.alerts.url'), '/');
        $path = trim((string) config('yammbo.alerts.path'), '/');
        if ($base === '' || $path === '') {
            Log::warning('[yammbo-alerts] sin configurar (falta YAMBO_ALERTS_PATH)');

            return false;
        }

        try {
            $res = Http::timeout(10)->acceptJson()->asJson()->post($base.'/'.$path, $payload);
            if (! $res->successful()) {
                Log::warning('[yammbo-alerts] respondio HTTP '.$res->status());

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[yammbo-alerts] fallo de red: '.get_class($e));

            return false;
        }
    }
}
