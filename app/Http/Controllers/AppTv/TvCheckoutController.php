<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Support\Pricing;
use App\Support\TvCheckout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Flujo de suscripcion iniciado desde la app de TV (QR del paywall).
 *
 * El QR lleva /precios-tv?t=<jwt>. El token identifica al usuario, asi que el
 * telefono NO tiene que iniciar sesion: elige plan -> Stripe -> pantalla de
 * "vuelve a tu TV" (la TV entra sola porque el paywall consulta cada 5s).
 */
class TvCheckoutController extends Controller
{
    /** Resuelve el usuario del magic-link, sin tocar la sesion web. */
    private function userFromToken(Request $request)
    {
        $t = (string) $request->query('t', $request->input('t', ''));
        if ($t === '') {
            return null;
        }
        // El QR de la TV lleva el token que guarda la app, que no se renueva: si se
        // exige vigente, al caducar nadie puede suscribirse ni renovar desde la TV
        // (reescanear da el mismo token). Aceptarlo caducado solo permite pagar
        // para esa cuenta, lo que no perjudica a su titular.
        return \App\Support\AppTvToken::userForReadOnly($t);
    }

    public function plans(Request $request)
    {
        $user = $this->userFromToken($request);
        $plans = Plan::where('active', true)->orderBy('id')->get();

        // Precio del país del visitante (el teléfono que escanea el QR) o, si no se sabe, el de sus aparatos.
        $country = Pricing::countryFor($user, $request);
        $tier = Pricing::tierFor($country);

        return view('precios-tv', [
            'user'    => $user,
            'plans'   => $plans,
            'tier'    => $tier,
            'prices'  => Pricing::forView($plans, $tier),
            'country' => Pricing::countryName($country),
            't'       => (string) $request->query('t', ''),
            'current' => $user ? TvCheckout::paidSubscription($user) : null,
        ]);
    }

    public function checkout(Request $request)
    {
        $user = $this->userFromToken($request);
        if (! $user) {
            return redirect('/precios-tv');
        }
        if (TvCheckout::hasPaidSubscription($user)) {
            // Ya tiene plan: sin segundo checkout (ver TvCheckout::paidSubscription()).
            return redirect('/precios-tv?t='.urlencode((string) $request->input('t', '')));
        }

        $planId = (int) $request->input('plan_id');
        $cycle  = $request->input('cycle') === 'yearly' ? 'yearly' : 'monthly';

        $plan = Plan::where('id', $planId)->where('active', true)->first();
        if (! $plan) {
            abort(404, 'Plan no encontrado');
        }

        $t = (string) $request->input('t', '');

        // Fachada (proxy) permitida: Stripe devuelve a la MISMA URL neutra.
        $allowedProxies = ['edge-x7q2m9.pages.dev'];
        $fwdHost = (string) $request->header('X-Forwarded-Host', '');
        $proxyBase = in_array($fwdHost, $allowedProxies, true) ? ('https://' . $fwdHost) : rtrim(url('/'), '/');
        // El precio lo elige el servidor según el país (ver TvCheckout::start).
        $session = TvCheckout::start($user, $plan, $cycle, 'tv', [
            'metadata_cycle' => $cycle,
            'success_url' => $proxyBase . '/precios-tv/listo',
            'cancel_url' => $proxyBase . '/precios-tv' . ($t !== '' ? ('?t=' . urlencode($t)) : ''),
        ]);

        return redirect()->away($session->url);
    }

    public function done(Request $request)
    {
        // ?src=web cuando el pago viene del landing; sin el, viene de una app.
        return view('precios-tv-listo', ['src' => (string) $request->query('src', '')]);
    }
}
