<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Estado del webhook de Stripe para el panel (Ingresos y Salud).
 * Fuentes: Cache 'stripe_webhook_last_ok' (solo eventos LIVE) y los logs
 * storage/logs/stripe-webhook-YYYY-MM-DD.log que escribe StripeWebhook.
 */
class PanelWebhook
{
    private const DAYS = 7;

    /** Errores que dejan un pago sin activar. */
    private const ERRORS = ['fallo al activar', 'pago sin usuario o plan'];

    public static function status(): array
    {
        $key = (string) config('yammbo.stripe.secret_key');
        $mode = match (true) {
            str_contains($key, '_live_') => 'LIVE',
            str_contains($key, '_test_') => 'TEST',
            default => null,
        };

        $last = Cache::get('stripe_webhook_last_ok');
        $lastAt = is_array($last) && ! empty($last['at']) ? Carbon::parse($last['at'])->setTimezone(config('app.timezone')) : null;

        $rejected = $rejectedLive = $errors = $noPlan = $activated = 0;
        $lastError = null;
        $lastRejected = null;
        $receivedLive = [];  // evento => bool livemode, según las líneas «recibido» del log
        $since = now()->subDays(self::DAYS)->startOfDay();

        for ($i = 0; $i < self::DAYS + 1; $i++) {
            $day = now()->subDays($i)->format('Y-m-d');
            $read = PanelLogTail::read(storage_path("logs/stripe-webhook-{$day}.log"), 2097152);
            foreach ($read['entries'] as $e) {
                if ($e['at']->lt($since)) {
                    continue;
                }
                $msg = $e['message'];
                if (str_starts_with($msg, 'recibido') && preg_match('/"evento":"([^"]+)".*"livemode":(true|false)/', $msg, $m)) {
                    $receivedLive[$m[1]] = $m[2] === 'true';
                } elseif (str_starts_with($msg, 'rechazado')) {
                    $rejected++;
                    if (str_contains($msg, '"livemode":true')) {
                        $rejectedLive++;
                    }
                    $lastRejected = max($lastRejected ?? $e['at'], $e['at']);
                } elseif (self::startsWithAny($msg, self::ERRORS)) {
                    $errors++;
                    $lastError = max($lastError ?? $e['at'], $e['at']);
                } elseif (str_starts_with($msg, 'precio sin plan')) {
                    $noPlan++;
                } elseif (str_starts_with($msg, 'activada')) {
                    $activated++;
                }
            }
        }

        $hasSecret = (string) config('yammbo.stripe.webhook_secret') !== '';

        if ($errors > 0) {
            [$tone, $text] = ['bad', 'Hay pagos sin activar: revisa'];
        } elseif (! $hasSecret) {
            [$tone, $text] = ['bad', 'Falta el secreto del webhook: los cobros no se activarán solos'];
        } elseif ($rejectedLive > 0 || $noPlan > 0) {
            [$tone, $text] = ['warn', 'Hay avisos en el webhook: revisa'];
        } elseif ($lastAt !== null && ($receivedLive[$last['id'] ?? ''] ?? true) === false) {
            // La caché dice LIVE pero el log de ese mismo evento dice modo de prueba: no es un cobro real.
            [$tone, $text] = ['warn', 'El último evento «LIVE» de la caché figura como de prueba en el log: aún no hay confirmación de un evento real'];
        } elseif ($lastAt === null) {
            [$tone, $text] = ['warn', 'Aún no ha llegado ningún evento real de Stripe: no se puede confirmar'];
        } elseif ($mode !== 'LIVE') {
            [$tone, $text] = ['warn', 'La clave de Stripe no es de producción'];
        } else {
            [$tone, $text] = ['ok', 'Los cobros se activan solos'];
        }

        return [
            'tone' => $tone,
            'text' => $text,
            'mode' => $mode,
            'has_secret' => $hasSecret,
            'last_at' => $lastAt,
            'last_type' => is_array($last) ? ($last['type'] ?? null) : null,
            'rejected' => $rejected,
            'rejected_live' => $rejectedLive,
            'last_rejected' => $lastRejected,
            'errors' => $errors,
            'last_error' => $lastError,
            'no_plan' => $noPlan,
            'activated' => $activated,
            'days' => self::DAYS,
        ];
    }

    private static function startsWithAny(string $msg, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (str_starts_with($msg, $p)) {
                return true;
            }
        }

        return false;
    }
}
