<?php

namespace App\Support;

use App\Models\PlanPrice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Precio por país. Tres niveles (full|medio|bajo); cada uno es un Price de
 * Stripe distinto por plan y ciclo, guardado en plan_prices. El nivel sale del
 * país de la conexión y el servidor es quien elige el price: nunca uno del cliente.
 */
class Pricing
{
    /** Países con precio intermedio (ISO-2). */
    public const MEDIO = ['MX', 'CL', 'AR', 'UY', 'CR', 'PA', 'BR'];

    /** Países con precio bajo (ISO-2). */
    public const BAJO = ['CO', 'PE', 'EC', 'GT', 'HN', 'NI', 'SV', 'BO', 'VE', 'CU', 'DO', 'PY'];

    /** plan_prices de esta petición, por "plan|tier|cycle" (son 18 filas; sin Cache). */
    private static ?Collection $rows = null;

    public static function tierFor(?string $cc): string
    {
        $cc = strtoupper(trim((string) $cc));
        if (in_array($cc, self::MEDIO, true)) {
            return 'medio';
        }

        return in_array($cc, self::BAJO, true) ? 'bajo' : 'full';
    }

    /**
     * País del cliente. Lee DeviceGuard::origin(), que usa la petición actual
     * (request()): si pasas otra $req, que sea la que está enlazada como request().
     */
    public static function countryFor(?User $user, ?Request $req = null): ?string
    {
        $req ??= request();

        // Por una fachada (proxy) el país que ve Cloudflare es el de la fachada, no el del cliente.
        $fwd = strtolower(trim((string) ($req?->header('X-Forwarded-Host') ?? '')));
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $ownHosts = array_map('strtolower', array_merge((array) config('tv.own_hosts', []), [$appHost]));
        $viaFacade = $fwd !== '' && ! in_array($fwd, $ownHosts, true);

        if (! $viaFacade) {
            $cc = DeviceGuard::origin()['country'] ?? null;
            if ($cc) {
                return $cc;
            }
        }

        if ($user) {
            $cc = DB::table('tv_devices')->where('user_id', $user->id)->whereNotNull('country')
                ->orderByDesc('last_seen_at')->orderByDesc('id')->value('country');
            if ($cc) {
                return $cc;
            }
        }

        return null;
    }

    public static function normalizeCycle(string $cycle): string
    {
        return in_array($cycle, ['year', 'yearly', 'annual'], true) ? 'year' : 'month';
    }

    private static function rows(): Collection
    {
        return self::$rows ??= PlanPrice::all()->keyBy(fn ($r) => $r->plan_id.'|'.$r->tier.'|'.$r->cycle);
    }

    /** Fila del plan para ese nivel y ciclo; si el nivel no la tiene, la de 'full'. */
    public static function priceFor(int $planId, string $tier, string $cycle): ?PlanPrice
    {
        $cycle = self::normalizeCycle($cycle);
        $rows = self::rows();

        return $rows->get($planId.'|'.$tier.'|'.$cycle) ?? $rows->get($planId.'|full|'.$cycle);
    }

    /** @return array{plan_id:int, tier:string, cycle:string}|null */
    public static function planFromPriceId(string $priceId): ?array
    {
        if ($priceId === '') {
            return null;
        }
        $row = self::rows()->firstWhere('stripe_price_id', $priceId);

        return $row ? ['plan_id' => (int) $row->plan_id, 'tier' => $row->tier, 'cycle' => $row->cycle] : null;
    }

    /**
     * Precios para pintar, por id de plan: m/y (importe del nivel), m_id/y_id
     * (price de Stripe), full_m/full_y (precio de lista, para tacharlo).
     *
     * @return array<int, array{m:?float, y:?float, m_id:?string, y_id:?string, full_m:?float, full_y:?float}>
     */
    public static function forView(Collection $plans, string $tier): array
    {
        $out = [];
        foreach ($plans as $plan) {
            $m = self::priceFor($plan->id, $tier, 'month');
            $y = self::priceFor($plan->id, $tier, 'year');
            $fm = self::priceFor($plan->id, 'full', 'month');
            $fy = self::priceFor($plan->id, 'full', 'year');
            // Un plan sin filas en plan_prices (alta nueva) cae a las columnas de plans.
            $listM = is_numeric($plan->monthly_price) ? (float) $plan->monthly_price : null;
            $listY = is_numeric($plan->yearly_price) ? (float) $plan->yearly_price : null;
            $out[$plan->id] = [
                'm' => $m?->amount ?? $listM, 'y' => $y?->amount ?? $listY,
                'm_id' => $m?->stripe_price_id ?? $plan->monthly_price_id, 'y_id' => $y?->stripe_price_id ?? $plan->yearly_price_id,
                'full_m' => $fm?->amount ?? $listM, 'full_y' => $fy?->amount ?? $listY,
            ];
        }

        return $out;
    }

    /** Nombre del país en español ("Colombia"), o null si no se conoce. */
    public static function countryName(?string $cc): ?string
    {
        $cc = strtoupper(trim((string) $cc));
        if (! preg_match('/^[A-Z]{2}$/', $cc)) {
            return null;
        }

        return DeviceGuard::placeOf(null, $cc);
    }
}
