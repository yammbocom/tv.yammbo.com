<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\Plan;
use App\Models\User;
use App\Support\TvCheckout;
use App\Support\YamboMail;
use Illuminate\Http\Request;

/**
 * Enlaces de los correos de checkout abandonado.
 *  - resume: enlace firmado que abre un Stripe Checkout nuevo del intento
 *    (con el 50 % del primer mes si la oferta sigue vigente).
 *  - unsubscribe: baja de estos recordatorios (GET muestra el botón, POST confirma).
 */
class CheckoutRecoveryController extends Controller
{
    private const COUPON = 'tv_recovery_50_once';

    public function resume(CheckoutAttempt $attempt)
    {
        $user = User::find($attempt->user_id);
        if (! $user) {
            return redirect('/precios-tv');
        }
        // Pagado, cerrado o ya con plan: a la página de planes, ya identificado.
        if ($attempt->status !== 'open' || TvCheckout::hasPaidSubscription($user)) {
            return redirect(YamboMail::plansUrl($user));
        }
        $plan = Plan::where('id', $attempt->plan_id)->where('active', true)->first();
        if (! $plan) {
            return redirect(YamboMail::plansUrl($user));
        }

        $cycle = $attempt->cycle;
        $opts = [
            'tier' => $attempt->tier,          // el del intento: el clic llega desde cualquier sitio
            'country' => $attempt->country,
            'attempt' => $attempt,
            'metadata_cycle' => $cycle === 'year' ? 'yearly' : 'monthly',
            'success_url' => url('/precios-tv/listo?session_id={CHECKOUT_SESSION_ID}'),
            'cancel_url' => YamboMail::plansUrl($user),
        ];

        // Oferta vigente: siempre el plan mensual con el 50 % del primer mes.
        if ($attempt->coupon_until && $attempt->coupon_until->isFuture()) {
            // Stripe exige que la sesión dure entre 30 min y 24 h; con menos de 30 min no se ofrece cupón.
            $expires = min($attempt->coupon_until->timestamp, now()->addHours(24)->timestamp);
            if ($expires - time() >= 31 * 60) {
                $cycle = 'month';
                $opts['metadata_cycle'] = 'monthly';
                $opts['coupon'] = self::COUPON;
                $opts['expires_at'] = $expires;
            }
        }

        // La sesión anterior del intento se cierra: si no, un escáner de enlaces o una
        // pestaña vieja dejan dos checkouts vivos y se podrían pagar los dos.
        if ($attempt->stripe_session_id) {
            try {
                $stripe = new \Stripe\StripeClient(config('yammbo.stripe.secret_key'));
                if ($stripe->checkout->sessions->retrieve($attempt->stripe_session_id)->status === 'open') {
                    $stripe->checkout->sessions->expire($attempt->stripe_session_id);
                }
            } catch (\Throwable $e) {
                CheckoutAttempt::log()->warning('checkout.resume: no se pudo cerrar la sesión anterior', ['attempt_id' => $attempt->id, 'error' => $e->getMessage()]);
            }
        }

        try {
            $session = TvCheckout::start($user, $plan, $cycle, 'recovery', $opts);
        } catch (\Throwable $e) {
            CheckoutAttempt::log()->error('checkout.resume: no se pudo crear la sesión', ['attempt_id' => $attempt->id, 'error' => $e->getMessage()]);

            return redirect(YamboMail::plansUrl($user));
        }

        CheckoutAttempt::log()->info('checkout.resume: enlace del correo abierto', ['attempt_id' => $attempt->id, 'user_id' => $user->id, 'cupon' => ! empty($opts['coupon'])]);

        return redirect()->away($session->url);
    }

    public function unsubscribeForm(User $user)
    {
        return view('marketing-baja', ['done' => (bool) $user->marketing_opt_out_at]);
    }

    public function unsubscribe(Request $request, User $user)
    {
        if (! $user->marketing_opt_out_at) {
            $user->forceFill(['marketing_opt_out_at' => now()])->save();
        }

        return view('marketing-baja', ['done' => true]);
    }
}
