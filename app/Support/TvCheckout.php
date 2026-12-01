<?php

namespace App\Support;

use App\Models\CheckoutAttempt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Stripe\StripeClient;

/**
 * Crea la sesión de Stripe Checkout de los tres orígenes (web, QR de la TV y
 * APK). El precio lo decide el servidor según el país: nunca llega del cliente.
 * Cada llamada deja (o reutiliza) un CheckoutAttempt para medir lo que no se paga.
 */
class TvCheckout
{
    /**
     * Suscripción vigente que NO es prueba (de pago o acceso manual). Si existe,
     * no se ofrece otro checkout: crearía una segunda suscripción en Stripe que
     * cobra aparte y el webhook reasignaría el rol al plan nuevo. Los cambios de
     * plan se hacen desde Mi suscripción.
     */
    public static function paidSubscription(User $user): ?array
    {
        $sub = Subscription::where('billable_type', 'user')
            ->where('billable_id', $user->id)
            ->where('status', 'active')
            // The signup promo is not a paid plan: whoever has it can pay.
            ->where(fn ($q) => $q->whereNull('vendor_slug')->orWhereNotIn('vendor_slug', ['trial', 'promo']))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByRaw("vendor_slug = 'stripe' desc")
            ->orderByDesc('id')
            ->first();
        if (! $sub) {
            return null;
        }
        $plan = Plan::find($sub->plan_id);

        return [
            'plan'   => $plan->name ?? 'Premium',
            'ends'   => $sub->ends_at ? \Carbon\Carbon::parse($sub->ends_at)->format('d/m/Y') : null,
            'stripe' => $sub->vendor_slug === 'stripe',
        ];
    }

    public static function hasPaidSubscription(User $user): bool
    {
        return self::paidSubscription($user) !== null;
    }

    /**
     * @param  string  $source  web | tv | apk | recovery
     * @param  array{
     *   success_url:string, cancel_url:string, tier?:string, country?:?string, coupon?:?string,
     *   metadata_cycle?:string, extra_metadata?:array, subscription_metadata?:bool, locale?:string,
     *   attempt?:CheckoutAttempt, expires_at?:int
     * }  $opts
     */
    public static function start(User $user, Plan $plan, string $cycle, string $source, array $opts = []): \Stripe\Checkout\Session
    {
        $secretKey = config('yammbo.stripe.secret_key');
        if (! $secretKey) {
            abort(500, 'Stripe no configurado');
        }

        $cycle = Pricing::normalizeCycle($cycle);
        $country = array_key_exists('country', $opts) ? $opts['country'] : Pricing::countryFor($user, request());
        $tier = $opts['tier'] ?? Pricing::tierFor($country);

        // Precio del nivel (o el de lista si el nivel no existe). Un plan sin filas en
        // plan_prices usa los price de la propia tabla plans; nunca uno del cliente.
        $row = Pricing::priceFor($plan->id, $tier, $cycle);
        if ($row) {
            $priceId = $row->stripe_price_id;
            $tier = $row->tier;
        } else {
            $priceId = $cycle === 'year' ? $plan->yearly_price_id : $plan->monthly_price_id;
            $tier = 'full';
        }
        if (! $priceId) {
            abort(422, 'El plan no tiene precio configurado para ese ciclo');
        }

        // Un intento abierto y reciente se reutiliza (no se toca created_at ni emails_sent).
        $attempt = $opts['attempt'] ?? CheckoutAttempt::open()
            ->where('user_id', $user->id)->where('created_at', '>=', now()->subDays(7))
            ->orderByDesc('id')->first();
        $isNew = ! $attempt;
        if ($isNew) {
            $attempt = CheckoutAttempt::create([
                'user_id' => $user->id, 'plan_id' => $plan->id, 'cycle' => $cycle,
                'tier' => $tier, 'country' => $country, 'source' => $source,
            ]);
        } else {
            // Se guarda junto con la sesión nueva: si Stripe falla, el intento queda como estaba.
            $attempt->fill(['plan_id' => $plan->id, 'cycle' => $cycle, 'tier' => $tier, 'country' => $country]);
        }

        $metadata = array_merge([
            'billable_type' => 'user',
            'billable_id' => $user->id,
            'plan_id' => $plan->id,
            'billing_cycle' => $opts['metadata_cycle'] ?? $cycle,
        ], $opts['extra_metadata'] ?? [], [
            'yambo_price_id' => $priceId,   // el price realmente cobrado (lo lee la confirmación de la APK)
            'tier' => $tier,
            'attempt_id' => $attempt->id,
            'source' => $source,
        ]);

        $params = [
            'mode' => 'subscription',
            'line_items' => [['price' => $priceId, 'quantity' => 1]],
            'metadata' => $metadata,
            'client_reference_id' => (string) $user->id,
            'customer_email' => $user->email,
            'success_url' => $opts['success_url'],
            'cancel_url' => $opts['cancel_url'],
        ];
        if (! empty($opts['subscription_metadata'])) {
            $params['subscription_data'] = ['metadata' => $metadata];
        }
        if (! empty($opts['coupon'])) {
            $params['discounts'] = [['coupon' => $opts['coupon']]];
        }
        if (! empty($opts['locale'])) {
            $params['locale'] = $opts['locale'];
        }
        if (! empty($opts['expires_at'])) {
            $params['expires_at'] = (int) $opts['expires_at'];   // Stripe: entre 30 min y 24 h desde ahora
        }

        try {
            $session = (new StripeClient($secretKey))->checkout->sessions->create($params);
        } catch (\Throwable $e) {
            // Sin sesión no hay intento: el recién creado se retira.
            if ($isNew) {
                $attempt->delete();
            }
            throw $e;
        }

        $attempt->forceFill(['stripe_session_id' => $session->id])->save();

        return $session;
    }
}
