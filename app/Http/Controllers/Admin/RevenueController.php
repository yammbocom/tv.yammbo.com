<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\PanelStats;
use App\Support\PanelStripeData;
use App\Support\PanelWebhook;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Ingresos: MRR, cobros reales de Stripe, estado del webhook y checkouts sin
 * terminar. Stripe se consulta como mucho 2 veces por carga y con caché de 5 min.
 */
class RevenueController extends Controller
{
    public function index(Request $request): View
    {
        $stripe = PanelStripeData::summary(PanelStripeData::load($request->boolean('fresh')));
        $webhook = PanelWebhook::status();

        $plans = Plan::orderBy('sort_order')->get();

        // Misma regla que la app: activa o en prueba y sin caducar.
        $live = fn () => Subscription::whereIn('status', ['active', 'trialing'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));

        // Solo filas con id de suscripción de Stripe: una fila "stripe" sin él no la cobra nadie.
        $paid = $live()->where('vendor_slug', 'stripe')->whereNotNull('vendor_subscription_id')->get();
        $tierPrices = PanelStats::tierPrices();
        $mrr = 0.0;
        foreach ($paid as $sub) {
            $plan = $plans->firstWhere('id', $sub->plan_id);
            if (! $plan) {
                continue;
            }
            // Con nivel de precio cuenta el importe real; igual que el Resumen (PanelStats).
            $mrr += PanelStats::monthlyValue($sub->cycle, (int) $sub->plan_id, $sub->tier, $plan->monthly_price, $plan->yearly_price, $tierPrices);
        }
        $orphanStripeRows = $live()->where('vendor_slug', 'stripe')->whereNull('vendor_subscription_id')->count();

        // Suscriptores activos por plan y origen.
        $counts = $live()->selectRaw('plan_id, vendor_slug, count(*) as n')->groupBy('plan_id', 'vendor_slug')->get();
        $vendors = $counts->pluck('vendor_slug')->unique()->sortBy(fn ($v) => $v === 'stripe' ? 0 : 1)->values();
        $matrix = [];
        foreach ($counts as $row) {
            $matrix[$row->plan_id][$row->vendor_slug] = (int) $row->n;
        }

        // Intentos de pago propios (checkout_attempts), 30 días, por nivel de precio. Tres
        // grupos que suman el total: en curso (abiertos de menos de 24 h), completados y
        // sin terminar (abiertos de más de 24 h, parados, agotados o saltados).
        $attemptRows = CheckoutAttempt::where('created_at', '>=', now()->subDays(30))
            ->selectRaw('tier, status, (created_at < ?) stale, count(*) n', [now()->subDay()])
            ->groupBy('tier', 'status', 'stale')->get();
        $attempts = ['open' => 0, 'completed' => 0, 'unfinished' => 0, 'tiers' => []];
        foreach (['full', 'medio', 'bajo'] as $t) {
            $attempts['tiers'][$t] = ['open' => 0, 'completed' => 0, 'unfinished' => 0];
        }
        foreach ($attemptRows as $r) {
            $k = $r->status === 'completed' ? 'completed' : (($r->status === 'open' && ! $r->stale) ? 'open' : 'unfinished');
            $tier = isset($attempts['tiers'][$r->tier]) ? $r->tier : 'full';
            $attempts[$k] += (int) $r->n;
            $attempts['tiers'][$tier][$k] += (int) $r->n;
        }

        // Recordatorios de checkout abandonado: correos enviados por paso (30 días), recuperados y bajas.
        $recovery = [
            'steps' => [],
            'recovered' => CheckoutAttempt::where('created_at', '>=', now()->subDays(30))
                ->where('status', 'completed')->where('emails_sent', '>', 0)->count(),
            'optOut' => \App\Models\User::whereNotNull('marketing_opt_out_at')->count(),
        ];
        foreach ([1, 2, 3] as $step) {
            $recovery['steps'][$step] = CheckoutAttempt::where('created_at', '>=', now()->subDays(30))
                ->where('emails_sent', '>=', $step)->count();
        }

        return view('admin.revenue.index', [
            'recovery' => $recovery,
            'attempts' => $attempts,
            'stripe' => $stripe,
            'webhook' => $webhook,
            'plans' => $plans,
            'vendors' => $vendors,
            'matrix' => $matrix,
            'mrr' => $mrr,
            'payingCustomers' => $paid->pluck('billable_id')->unique()->count(),
            'orphanStripeRows' => $orphanStripeRows,
        ]);
    }
}
