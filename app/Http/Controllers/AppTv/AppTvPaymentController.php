<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Stripe\StripeClient;
use App\Models\CheckoutAttempt;
use App\Models\Plan;
use App\Support\Pricing;
use App\Models\Subscription;

/**
 * GET /app-tv/payment-success?gateway=stripe&user_id=X&session_id=cs_xxx
 *
 * Landing page post-pago. Confirma la suscripción en DB (idempotente),
 * y auto-redirige al deep link yambotvapp://continue que WebViewAty$j
 * intercepta para marcar subscription_active=true en SharedPrefs.
 */
class AppTvPaymentController extends Controller
{
    public function success(Request $request)
    {
        $userId = (int) $request->attributes->get('yambo_user_id');
        $gateway = $request->query('gateway', 'stripe');
        $sessionId = $request->query('session_id');
        $user = $userId > 0 ? User::find($userId) : null;

        $confirmed = false;

        // Best-effort subscription activation si Stripe ya nos dice que está pagado.
        // El webhook también lo hace (idempotente), así que esto es un "fast path" UX.
        if ($user && $gateway === 'stripe' && $sessionId) {
            $confirmed = $this->confirmStripeSession($user, $sessionId);
        }

        return View::make('app-tv.payment-success', [
            'user' => $user,
            'gateway' => $gateway,
            'session_id' => $sessionId,
            'confirmed' => $confirmed,
        ]);
    }

    /** Ya pagó: sus intentos de checkout abiertos pasan a completados (sin afectar a la confirmación si falla). */
    private function markAttemptsCompleted(int $userId): void
    {
        try {
            CheckoutAttempt::markCompletedForUser($userId);
        } catch (\Throwable $e) {
            \Log::warning('marcar intentos de checkout: '.$e->getMessage());
        }
    }

    private function confirmStripeSession(User $user, string $sessionId): bool
    {
        // wave.stripe.secret_key es la única que resuelve de verdad:
        // services.stripe.secret está vacío y env() devuelve null en cuanto la
        // config está cacheada, así que el fallback dejaba el cliente sin clave.
        $secret = config('yammbo.stripe.secret_key') ?: config('services.stripe.secret');
        if (empty($secret)) {
            return false;
        }

        try {
            $stripe = new StripeClient($secret);
            $session = $stripe->checkout->sessions->retrieve($sessionId, [
                'expand' => ['subscription'],
            ]);

            // Solo con el dinero dentro: una sesión 'complete' con pago asíncrono
            // aún sin cobrar ('unpaid') no activa nada; ya lo hará el webhook.
            if (! in_array($session->payment_status, ['paid', 'no_payment_required'], true)) {
                return false;
            }

            // La sesión tiene que ser de este usuario: si no, cualquiera con un
            // cs_ ajeno se quedaba la suscripción de otro.
            $owner = $session->metadata->billable_id ?? null;
            if ($owner === null || (int) $owner !== (int) $user->id) {
                \Log::warning('confirmStripeSession: sesión de otro usuario', ['session' => $session->id, 'user' => $user->id]);

                return false;
            }

            $vendorSubscriptionId = is_object($session->subscription)
                ? $session->subscription->id
                : (string) $session->subscription;

            $planId = (int) ($session->metadata->plan_id ?? $session->metadata->yambo_plan_id ?? 0);
            $priceId = (string) ($session->metadata->yambo_price_id ?? '');
            $cycle = (string) ($session->metadata->billing_cycle ?? $session->metadata->yambo_cycle ?? 'month');
            $cycle = in_array($cycle, ['year', 'yearly'], true) ? 'year' : 'month';

            if ($planId <= 0) {
                // Primero plan_prices (precios por país); si no, las columnas de plans.
                $fromTable = Pricing::planFromPriceId($priceId);
                $plan = $fromTable
                    ? Plan::find($fromTable['plan_id'])
                    : Plan::where('monthly_price_id', $priceId)
                        ->orWhere('yearly_price_id', $priceId)
                        ->first();
                if ($plan) {
                    $planId = $plan->id;
                }
            }
            $tier = in_array($session->metadata->tier ?? null, ['full', 'medio', 'bajo'], true) ? $session->metadata->tier : null;

            // Si el webhook ya la activó, no se toca (antes se pisaba su fila).
            $existing = Subscription::where('vendor_slug', 'stripe')->where('vendor_subscription_id', $vendorSubscriptionId)->first();
            if ($existing) {
                if ((int) $existing->billable_id !== (int) $user->id) {
                    return false;
                }
                $this->markAttemptsCompleted($user->id);

                return true;
            }

            // ends_at NULL, igual que el webhook: una suscripción de Stripe dura
            // hasta que Stripe diga que se acabó (customer.subscription.updated con
            // cancel_at, o .deleted). Con una fecha de fin a un mes, la tarea
            // horaria subscriptions:cancel-expired podía cancelar a un cliente que
            // sigue pagando si el aviso de renovación llegaba tarde.
            try {
                Subscription::create(
                [
                    'vendor_slug' => 'stripe',
                    'vendor_subscription_id' => $vendorSubscriptionId,
                    'billable_type' => 'user',
                    'billable_id' => $user->id,
                    'plan_id' => $planId ?: 1,
                    'vendor_customer_id' => is_object($session->customer) ? $session->customer->id : (string) $session->customer,
                    'vendor_transaction_id' => $session->id,
                    'cycle' => $cycle,
                    'tier' => $tier,
                    'status' => 'active',
                    'seats' => 1,
                    // Sin last_payment_at/next_payment_at: esas columnas no existen
                    // en la tabla y el INSERT fallaba (el pago nunca se confirmaba).
                    'ends_at' => null,
                ]
                );
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // El webhook la creó entre el first() y el create().
                return (int) Subscription::where('vendor_slug', 'stripe')->where('vendor_subscription_id', $vendorSubscriptionId)->value('billable_id') === (int) $user->id;
            }
            // Igual que el webhook: rol del plan (cancel() lo devuelve a
            // 'registered' al acabar). El recibo lo manda el webhook.
            $plan = Plan::find($planId ?: 1);
            if ($plan && $plan->role) {
                $user->syncRoles([]);
                $user->assignRole($plan->role->name);
            }
            $user->clearUserCache();
            $this->markAttemptsCompleted($user->id);

            return true;
        } catch (\Throwable $e) {
            \Log::error('confirmStripeSession error', ['ex' => $e->getMessage()]);

            return false;
        }
    }
}
