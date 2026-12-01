<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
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
        $mrr = 0.0;
        foreach ($paid as $sub) {
            $plan = $plans->firstWhere('id', $sub->plan_id);
            if (! $plan) {
                continue;
            }
            $mrr += in_array($sub->cycle, ['year', 'yearly', 'annual'], true)
                ? ((float) $plan->yearly_price) / 12
                : ((float) $plan->monthly_price);
        }
        $orphanStripeRows = $live()->where('vendor_slug', 'stripe')->whereNull('vendor_subscription_id')->count();

        // Suscriptores activos por plan y origen.
        $counts = $live()->selectRaw('plan_id, vendor_slug, count(*) as n')->groupBy('plan_id', 'vendor_slug')->get();
        $vendors = $counts->pluck('vendor_slug')->unique()->sortBy(fn ($v) => $v === 'stripe' ? 0 : 1)->values();
        $matrix = [];
        foreach ($counts as $row) {
            $matrix[$row->plan_id][$row->vendor_slug] = (int) $row->n;
        }

        return view('admin.revenue.index', [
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
