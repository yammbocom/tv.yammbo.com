<?php

namespace App\Support;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Datos de Stripe para /panel/revenue: 2 llamadas (cobros y checkouts),
 * cacheadas 5 min con clave propia. Un fallo NUNCA se cachea como "sin datos":
 * se devuelve ok=false para que la página avise.
 */
class PanelStripeData
{
    private const CACHE_KEY = 'panel_revenue_stripe_v1';

    private const ERR_KEY = 'panel_revenue_stripe_v1_err';

    private const TTL = 300;

    public static function load(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::ERR_KEY);
        }

        $key = (string) config('yammbo.stripe.secret_key');
        if ($key === '') {
            return ['ok' => false, 'error' => 'No hay clave de Stripe configurada.'];
        }

        // Si Stripe falló hace un momento no se reintenta en cada recarga (cada intento puede tardar segundos).
        if ($err = Cache::get(self::ERR_KEY)) {
            return ['ok' => false, 'error' => $err];
        }

        try {
            return Cache::remember(self::CACHE_KEY, self::TTL, fn () => self::fetch($key));
        } catch (\Throwable $e) {
            // Solo la clase y el código HTTP: el mensaje de Stripe puede citar fragmentos de la clave.
            $status = method_exists($e, 'getHttpStatus') ? $e->getHttpStatus() : null;
            $msg = 'Stripe respondió con un error ('.class_basename($e).($status ? ", HTTP {$status}" : '').').';
            Cache::put(self::ERR_KEY, $msg, 60);

            return ['ok' => false, 'error' => $msg];
        }
    }

    private static function fetch(string $key): array
    {
        // Tiempos cortos: si Stripe no contesta la página no puede colgarse 80 s.
        \Stripe\ApiRequestor::setHttpClient(\Stripe\HttpClient\CurlClient::instance()->setTimeout(8)->setConnectTimeout(4));
        $client = new \Stripe\StripeClient($key);

        $since = now()->subDays(30)->getTimestamp();

        $charges = [];
        foreach ($client->charges->all(['limit' => 100])->data as $c) {
            $charges[] = [
                'id' => $c->id,
                'created' => (int) $c->created,
                'amount' => (int) ($c->amount_captured ?: $c->amount),
                'refunded' => (int) $c->amount_refunded,
                'currency' => strtoupper((string) $c->currency),
                'status' => (string) $c->status,
                'customer' => is_string($c->customer) ? $c->customer : ($c->customer->id ?? null),
                'email' => strtolower((string) ($c->billing_details->email ?? $c->receipt_email ?? '')),
            ];
        }

        $sessions = [];
        foreach ($client->checkout->sessions->all(['limit' => 100, 'created' => ['gte' => $since]])->data as $s) {
            $meta = $s->metadata ?? null;
            $sessions[] = [
                'id' => $s->id,
                'created' => (int) $s->created,
                'status' => (string) $s->status,
                'payment_status' => (string) $s->payment_status,
                'email' => strtolower((string) ($s->customer_details->email ?? $s->customer_email ?? '')),
                'billable_id' => (int) ($meta->billable_id ?? 0),
                'plan_id' => (int) ($meta->plan_id ?? 0),
                'cycle' => (string) ($meta->billing_cycle ?? ''),
            ];
        }

        return [
            'ok' => true,
            'fetched_at' => now()->toIso8601String(),
            'charges' => $charges,
            'charges_full' => count($charges) >= 100,
            'sessions' => $sessions,
            'sessions_full' => count($sessions) >= 100,
        ];
    }

    /** Resumen listo para la vista (usuarios, planes y KPI ya resueltos). */
    public static function summary(array $data): array
    {
        $tz = config('app.timezone');
        $since = now()->subDays(30)->getTimestamp();
        $plans = Plan::orderBy('sort_order')->get();
        $planNames = $plans->pluck('name', 'id');

        $out = ['ok' => $data['ok'], 'error' => $data['error'] ?? null];
        if (! $data['ok']) {
            return $out + ['charges' => [], 'abandoned' => [], 'collected' => [], 'abandoned_count' => 0];
        }

        // Clientes: por email del cobro y, si no casa, por customer id guardado en la suscripción.
        $emails = collect($data['charges'])->pluck('email')->merge(collect($data['sessions'])->pluck('email'))->filter()->unique()->values();
        $usersByEmail = $emails->isEmpty() ? collect() : User::whereIn('email', $emails)->get(['id', 'email', 'name'])->keyBy(fn ($u) => strtolower($u->email));
        $customers = collect($data['charges'])->pluck('customer')->filter()->unique()->values();
        $billableByCustomer = $customers->isEmpty() ? collect() : Subscription::whereIn('vendor_customer_id', $customers)->pluck('billable_id', 'vendor_customer_id');
        $usersById = User::whereIn('id', $billableByCustomer->values())->get(['id', 'email', 'name'])->keyBy('id');

        $charges = [];
        $collected = [];
        foreach ($data['charges'] as $c) {
            $user = $usersByEmail[$c['email']] ?? null;
            if (! $user && $c['customer'] && isset($billableByCustomer[$c['customer']])) {
                $user = $usersById[$billableByCustomer[$c['customer']]] ?? null;
            }
            $charges[] = $c + ['user' => $user, 'at' => Carbon::createFromTimestamp($c['created'], $tz)];
            if ($c['status'] === 'succeeded' && $c['created'] >= $since) {
                $collected[$c['currency']] = ($collected[$c['currency']] ?? 0) + $c['amount'] - $c['refunded'];
            }
        }

        // Checkouts sin terminar: expirados o aún abiertos.
        $abandoned = [];
        foreach ($data['sessions'] as $s) {
            if (! in_array($s['status'], ['expired', 'open'], true)) {
                continue;
            }
            $user = $s['billable_id'] ? User::find($s['billable_id'], ['id', 'email', 'name']) : ($usersByEmail[$s['email']] ?? null);
            $abandoned[] = $s + [
                'user' => $user,
                'plan' => $planNames[$s['plan_id']] ?? null,
                'at' => Carbon::createFromTimestamp($s['created'], $tz),
            ];
        }

        return $out + [
            'charges' => $charges,
            'collected' => $collected,
            'abandoned' => $abandoned,
            'abandoned_count' => count($abandoned),
            'charges_full' => $data['charges_full'],
            'sessions_full' => $data['sessions_full'],
            'fetched_at' => Carbon::parse($data['fetched_at'])->setTimezone($tz),
        ];
    }

    /** Importe en unidades de moneda con la moneda detrás: «12,99 USD». */
    public static function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', '.').' '.$currency;
    }
}
