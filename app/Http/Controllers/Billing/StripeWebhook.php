<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Pricing;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Stripe;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Webhook de Stripe. Copia de Wave\Http\Controllers\Billing\Webhooks\StripeWebhook
 * para poder retirar el paquete, con el mismo comportamiento observable.
 *
 * Es el único punto que activa suscripciones, y lo alimentan TRES flujos de
 * checkout distintos (el de /pricing, el de la app y el que quedaba de Wave),
 * todos construyendo la misma metadata: billable_id, billable_type, plan_id y
 * billing_cycle. Ese contrato no se puede tocar sin romper los tres a la vez.
 *
 * Única diferencia con el original: devuelve respuestas de Laravel en vez de
 * `http_response_code()` + `exit()`. Los códigos que ve Stripe son los mismos.
 */
class StripeWebhook extends Controller
{
    /** Importe (en céntimos) y moneda de la última sesión pagada que confirmó el navegador. */
    public ?array $paid = null;

    public function handler(Request $request): Response
    {
        $payload = $request->getContent();
        $sig_header = $request->server('HTTP_STRIPE_SIGNATURE');

        try {
            $event = Webhook::constructEvent(
                $payload,
                $sig_header,
                config('yammbo.stripe.webhook_secret')
            );
        } catch (UnexpectedValueException|SignatureVerificationException $e) {
            // Antes el 400 no dejaba rastro: 14 entregas rechazadas en noviembre
            // sin forma de saber de dónde venían. El cuerpo sin verificar solo se
            // usa para el log (livemode=false = endpoint del modo de prueba).
            $raw = json_decode($payload, true) ?: [];
            self::log()->warning('rechazado', [
                'motivo' => class_basename($e).': '.$e->getMessage(),
                'evento' => $raw['id'] ?? null,
                'tipo' => $raw['type'] ?? null,
                'livemode' => $raw['livemode'] ?? null,
                'api_version' => $raw['api_version'] ?? null,
            ]);

            return response('', 400);
        }

        self::log()->info('recibido', ['evento' => $event->id, 'tipo' => $event->type, 'livemode' => $event->livemode]);
        if ($event->livemode) {
            Cache::forever('stripe_webhook_last_ok', ['at' => now()->toIso8601String(), 'type' => $event->type, 'id' => $event->id]);
        }

        if ($event->type == 'checkout.session.completed'
            || $event->type == 'checkout.session.async_payment_succeeded') {
            // 'busy' = otra vía (otra entrega o la vuelta del navegador) tiene el
            // cerrojo. Si esa vía falla después, nadie más lo reintentaría: se
            // contesta 409 para que Stripe reintente (caerá en la rama "ya activada").
            if ($this->fulfill_checkout($event->data->object->id, $event) === 'busy') {
                return response('', 409);
            }
        }

        // Alguien tocó algo en su portal de cliente: cambio de plan o cancelación.
        if ($event->type == 'customer.subscription.updated') {
            $stripeSubscription = $event->data->object;

            $subscription = Subscription::where('vendor_subscription_id', $stripeSubscription->id)->first();
            if (isset($subscription)) {
                // El intervalo es 'year' o 'month'. `plan` existe con la versión
                // de API de la cuenta (2024-12-18.acacia); el precio del primer
                // item vale para cualquier versión.
                $price = $stripeSubscription->items->data[0]->price ?? null;
                $subscriptionCycle = $price->recurring->interval ?? ($stripeSubscription->plan->interval ?? null);
                $priceId = $price->id ?? ($stripeSubscription->plan->id ?? null);
                $plan_price_column = ($subscriptionCycle == 'year') ? 'yearly_price_id' : 'monthly_price_id';
                // Primero plan_prices (precios por país); si no, el lookup de siempre.
                $fromTable = $priceId ? Pricing::planFromPriceId($priceId) : null;
                $updatedPlan = $fromTable
                    ? Plan::find($fromTable['plan_id'])
                    : ($priceId ? Plan::where($plan_price_column, $priceId)->first() : null);

                if ($updatedPlan && $subscription->user) {
                    // Lo que hacía Wave\User::switchPlans(), en línea: ese método
                    // exige un Wave\Plan y aquí llega un App\Models\Plan, así que
                    // llamarlo lanzaba TypeError y el webhook devolvía 500.
                    $subscription->user->syncRoles([]);
                    $subscription->user->assignRole($updatedPlan->role->name);
                    $subscription->cycle = $subscriptionCycle;
                    $subscription->plan_id = $updatedPlan->id;
                    if ($fromTable) {
                        $subscription->tier = $fromTable['tier'];
                    }
                } else {
                    // Precio que no es de ningún plan: se conserva el plan y se
                    // sigue con la fecha de fin (antes: 500 y Stripe reintentando).
                    self::log()->warning('precio sin plan', ['evento' => $event->id, 'price' => $priceId]);
                }

                // Si Stripe la da por viva y aquí quedó cancelada (p. ej. la tarea
                // horaria cortó por una fecha de fin antigua), se reactiva.
                // Se pregunta a Stripe el estado de AHORA: un updated viejo que
                // llega tras el .deleted (Stripe no garantiza orden) no revive nada.
                if (in_array($stripeSubscription->status ?? '', ['active', 'trialing'], true) && $subscription->status !== 'active') {
                    $live = (new \Stripe\StripeClient(config('yammbo.stripe.secret_key')))->subscriptions->retrieve($stripeSubscription->id)->status;
                    if (in_array($live, ['active', 'trialing'], true)) {
                        self::log()->warning('reactivada', ['evento' => $event->id, 'sub' => $subscription->id, 'antes' => $subscription->status]);
                        $subscription->status = 'active';
                    } else {
                        // Terminada de verdad: no tocar nada más de la fila.
                        return response('', 200);
                    }
                }

                // cancel_at con valor = el usuario canceló y sigue hasta esa fecha.
                if (is_null($stripeSubscription->cancel_at)) {
                    $subscription->ends_at = null;
                } else {
                    $subscription->ends_at = Carbon::createFromTimestamp($stripeSubscription->cancel_at)->toDateTimeString();
                }

                $subscription->save();
                $subscription->user?->clearUserCache();
            }
        }

        if ($event->type == 'customer.subscription.deleted') {
            $stripeSubscription = $event->data->object;

            $subscription = Subscription::where('vendor_subscription_id', $stripeSubscription->id)->first();
            if (isset($subscription)) {
                $subscription->cancel();
                $subscription->user->clearUserCache();

                // Aviso al usuario de que su acceso quedo pausado
                try {
                    $plan = \App\Models\Plan::find($subscription->plan_id);
                    \App\Support\YamboMail::subscriptionExpired($subscription->user, array_filter([
                        'Plan' => $plan ? $plan->name : null,
                        'Vencio el' => now()->format('d/m/Y'),
                    ]));
                } catch (\Throwable $e) { \Log::warning('mail vencida: '.$e->getMessage()); }
            }
        }

        // Cobro rechazado: avisar para que actualice la tarjeta
        if ($event->type == 'invoice.payment_failed') {
            try {
                $inv = $event->data->object;
                $subId = self::invoiceSubscription($inv);
                // Sin suscripción (factura suelta): where(col, null) sería
                // whereNull y casaría con las filas de promoción.
                $sub = $subId ? Subscription::where('vendor_slug', 'stripe')->where('vendor_subscription_id', $subId)->first() : null;
                if ($sub && $sub->user) {
                    $plan = \App\Models\Plan::find($sub->plan_id);
                    // Marca para que la TV pueda avisarlo al abrir
                    \Illuminate\Support\Facades\Cache::put('pago_fallido_'.$sub->user->id, [
                        'importe' => isset($inv->amount_due) ? ('$'.number_format($inv->amount_due/100, 2)) : null,
                    ], now()->addDays(14));

                    \App\Support\YamboMail::paymentFailed($sub->user, array_filter([
                        'Plan' => $plan ? $plan->name : null,
                        'Importe' => isset($inv->amount_due) ? ('$'.number_format($inv->amount_due/100, 2)) : null,
                        'Intento' => now()->format('d/m/Y'),
                    ]));
                }
            } catch (\Throwable $e) { \Log::warning('mail pago fallido: '.$e->getMessage()); }
        }

        // Pago correcto de una renovacion: recibo
        if ($event->type == 'invoice.paid') {
            try {
                $inv = $event->data->object;
                $subId = self::invoiceSubscription($inv);
                $sub = $subId ? Subscription::where('vendor_slug', 'stripe')->where('vendor_subscription_id', $subId)->first() : null;
                if ($sub && $sub->user && ($inv->billing_reason ?? '') === 'subscription_cycle') {
                    $plan = \App\Models\Plan::find($sub->plan_id);
                    \Illuminate\Support\Facades\Cache::forget('pago_fallido_'.$sub->user->id);
                    \App\Support\YamboMail::receipt($sub->user, array_filter([
                        'Plan' => $plan ? $plan->name : null,
                        'Importe' => isset($inv->amount_paid) ? ('$'.number_format($inv->amount_paid/100, 2)) : null,
                        'Fecha' => now()->format('d/m/Y'),
                        'Metodo' => 'Stripe',
                    ]));
                }
            } catch (\Throwable $e) { \Log::warning('mail recibo: '.$e->getMessage()); }
        }

        return response('', 200);
    }

    /**
     * Vuelta del navegador desde Stripe (/precios-tv/listo?session_id=...). Solo
     * actúa sobre sesiones completadas y recientes; si ya está activada no toca
     * nada (ni cerrojo ni recibo). Si no, activa con el mismo camino que el webhook.
     */
    public function confirm_from_browser(string $session_id): string
    {
        Stripe::setApiKey(config('yammbo.stripe.secret_key'));
        try {
            $session = Session::retrieve($session_id);
        } catch (\Stripe\Exception\InvalidRequestException) {
            self::log()->info('vuelta con sesión desconocida', ['session' => substr($session_id, 0, 24)]);

            return 'invalid';
        }
        // Una sesión abierta no está pagada aunque diga no_payment_required, y un
        // enlace viejo no debe reactivar ni reenviar nada.
        if ($session->status !== 'complete' || empty($session->subscription) || $session->created < now()->subDays(2)->timestamp) {
            return 'invalid';
        }
        if ($session->payment_status === 'unpaid') {
            return 'unpaid';
        }
        $this->paid = ['amount' => (int) $session->amount_total, 'currency' => strtoupper((string) $session->currency)];
        $subId = is_object($session->subscription) ? $session->subscription->id : (string) $session->subscription;
        if (Subscription::where('vendor_slug', 'stripe')->where('vendor_subscription_id', $subId)->exists()) {
            return 'active';
        }

        return $this->fulfill_checkout($session_id);
    }

    public function fulfill_checkout($session_id, $event = null): string
    {
        Stripe::setApiKey(config('yammbo.stripe.secret_key'));

        // Stripe reintenta y puede entregar el mismo evento varias veces, incluso
        // a la vez. Cache::add es atómico: solo una entrega procesa la sesión.
        // Si algo falla se suelta el cerrojo y se relanza (500), para que el
        // reintento de Stripe la active. Antes el cerrojo se ponía 24 h ANTES
        // de procesar y un fallo a medias dejaba el pago sin activar.
        // La red de verdad es el UNIQUE (vendor_slug, vendor_subscription_id).
        $cacheKey = 'stripe_checkout_session_'.$session_id;
        if (! Cache::add($cacheKey, true, now()->addMinutes(10))) {
            return 'busy';
        }

        try {
            try {
                $checkout_session = Session::retrieve($session_id);
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                if ($event !== null) {
                    throw $e;
                }
                // Vuelta del navegador con una sesión inexistente o ajena: no es un fallo.
                Cache::forget($cacheKey);
                self::log()->info('vuelta con sesión desconocida', ['session' => substr($session_id, 0, 24)]);

                return 'invalid';
            }

            if ($checkout_session->payment_status == 'unpaid') {
                // Pago asíncrono aún sin cobrar: se suelta el cerrojo para que
                // checkout.session.async_payment_succeeded la active al llegar.
                Cache::forget($cacheKey);

                return 'unpaid';
            }

            $existing = Subscription::where('vendor_subscription_id', $checkout_session->subscription)->first();
            if ($existing) {
                // Ya activada (otra entrega o la confirmación de la app). Si la
                // activó la app, aquí aún falta el recibo.
                $existingTier = self::tierOf($checkout_session);
                if ($existingTier && ! $existing->tier) {
                    $existing->tier = $existingTier;
                    $existing->save();
                }
                self::markAttemptsCompleted((int) $existing->billable_id);
                if ($existing->user) {
                    self::sendFirstReceipt($existing->user, $checkout_session->subscription, Plan::find($existing->plan_id), $existing->cycle);
                }
                // Con la fila creada el UNIQUE basta: el cerrojo solo dura lo que dura el alta.
                Cache::forget($cacheKey);

                return 'active';
            }

            $billable_id = $checkout_session->metadata->billable_id ?? null;
            $billable_type = $checkout_session->metadata->billable_type ?? 'user';
            $plan_id = $checkout_session->metadata->plan_id ?? null;
            // Los tres checkouts mandan 'monthly'/'yearly' o 'month'/'year'; en
            // la BD y en la app el ciclo es 'month'/'year'.
            $billing_cycle = in_array($checkout_session->metadata->billing_cycle ?? '', ['yearly', 'year'], true) ? 'year' : 'month';

            $user = $billable_id ? User::find($billable_id) : null;
            $plan = $plan_id ? Plan::find($plan_id) : null;
            if (! $user || ! $plan) {
                // Cobrado pero sin a quién activar: reintentar no lo arregla.
                self::log()->error('pago sin usuario o plan', [
                    'evento' => $event?->id ?? 'vuelta-navegador', 'session' => $session_id,
                    'billable_id' => $billable_id, 'plan_id' => $plan_id,
                ]);

                return 'orphan';
            }

            try {
                Subscription::create([
                'billable_type' => $billable_type,
                'billable_id' => $billable_id,
                'plan_id' => $plan_id,
                'vendor_slug' => 'stripe',
                'vendor_customer_id' => $checkout_session->customer,
                'vendor_subscription_id' => $checkout_session->subscription,
                'cycle' => $billing_cycle,
                'tier' => self::tierOf($checkout_session),
                'status' => 'active',
                'seats' => 1,
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // La confirmación de la app la creó a la vez: ya tiene rol; falta el recibo.
                Cache::forget($cacheKey);
                self::sendFirstReceipt($user, $checkout_session->subscription, $plan, $billing_cycle);

                return 'active';
            }

            $user->syncRoles([]);
            $user->assignRole($plan->role->name);
            $user->clearUserCache();
            self::markAttemptsCompleted((int) $user->id);
            self::log()->info('activada', ['evento' => $event?->id ?? 'vuelta-navegador', 'user' => $user->id, 'plan' => $plan->id, 'ciclo' => $billing_cycle]);
            Cache::forget($cacheKey);
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);
            if ($event === null) {
                // Vuelta del navegador: el webhook sigue activándola; no es un pago perdido.
                self::log()->warning('vuelta: no se pudo confirmar', ['session' => substr($session_id, 0, 24), 'error' => $e->getMessage()]);
            } else {
                self::log()->error('fallo al activar', ['evento' => $event->id, 'session' => $session_id, 'error' => $e->getMessage()]);
            }
            throw $e;
        }

        // Recibo de la primera compra, ya con el acceso activado.
        self::sendFirstReceipt($user, $checkout_session->subscription, $plan, $billing_cycle);

        return 'active';
    }

    /** Nivel de precio con el que se pagó (metadata.tier de la sesión), o null si no viene. */
    private static function tierOf($checkout_session): ?string
    {
        $tier = $checkout_session->metadata->tier ?? null;

        return in_array($tier, ['full', 'medio', 'bajo'], true) ? $tier : null;
    }

    /** Ya pagó: sus intentos de checkout abiertos pasan a completados (sin romper la activación si falla). */
    private static function markAttemptsCompleted(int $userId): void
    {
        try {
            CheckoutAttempt::markCompletedForUser($userId);
        } catch (\Throwable $e) { Log::warning('marcar intentos de checkout: '.$e->getMessage()); }
    }

    /** Recibo de alta, una sola vez por suscripción aunque Stripe reintente. */
    private static function sendFirstReceipt(User $user, ?string $vendorSubscriptionId, ?Plan $plan, ?string $cycle): void
    {
        if (! $vendorSubscriptionId || ! Cache::add('stripe_first_receipt_'.$vendorSubscriptionId, true, now()->addDays(30))) {
            return;
        }
        try {
            \App\Support\YamboMail::receipt($user, array_filter([
                'Plan' => $plan?->name,
                'Ciclo' => $cycle === 'year' ? 'Anual' : 'Mensual',
                'Fecha' => now()->format('d/m/Y'),
                'Metodo' => 'Stripe',
            ]));
        } catch (\Throwable $e) { Log::warning('mail recibo compra: '.$e->getMessage()); }
    }

    /** `invoice.subscription` en acacia (la versión de la cuenta); desde basil va en `parent`. */
    private static function invoiceSubscription($inv): ?string
    {
        $id = $inv->subscription ?? ($inv->parent->subscription_details->subscription ?? null);

        return is_object($id) ? $id->id : $id;
    }

    /** Log propio: los rechazos de prueba no deben contar como avisos de laravel.log. */
    private static function log(): \Psr\Log\LoggerInterface
    {
        return Log::build(['driver' => 'daily', 'path' => storage_path('logs/stripe-webhook.log'), 'days' => 90]);
    }
}
