<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cuenta para las apps (mismo auth que la telemetria; ver ResolveAppTvAccount):
 *   GET  /api/app-tv/me
 *   POST /api/app-tv/verification/resend
 *   POST /api/app-tv/push-token          {"token", "device_id", "platform": "tv|movil"}
 *   POST /api/app-tv/push-token/delete   {"token"}
 */
class AppAccountController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->attributes->get('app_user');

        // Plan y prueba salen de AppTvStatusController: una sola fuente para lo que se muestra.
        $sub = app(AppTvStatusController::class)(
            tap(Request::create('/', 'GET'), fn ($r) => $r->attributes->set('yambo_user_id', $user->id))
        )->getData(true);

        $trialEnds = $sub['trial_ends_at'] ?? null;

        return response()->json([
            'id' => (int) $user->id,
            'name' => (string) ($user->name ?? ''),
            'email' => (string) $user->email,
            'email_verified' => (bool) $user->email_verified_at,
            'subscription_active' => (bool) ($sub['subscription_active'] ?? false),
            'plan' => $sub['plan'] ?? null,
            'trial_ends_at' => $trialEnds ? Carbon::parse($trialEnds)->utc()->toIso8601ZuluString() : null,
        ]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->attributes->get('app_user');
        if ($user->email_verified_at) {
            return response()->json(['ok' => true, 'already_verified' => true]);
        }

        return response()->json(['ok' => true, 'sent' => EmailVerificationController::sendLink($user, 60)]);
    }

    public function pushToken(Request $request): JsonResponse
    {
        $user = $request->attributes->get('app_user');
        // Un token caducado (los ?t= viejos quedan en logs) no sirve para atar un aparato a la cuenta.
        if ($request->attributes->get('app_token_expired')) {
            return response()->json(['ok' => false, 'error' => 'token_expired'], 401);
        }
        $in = $request->json()->all() ?: $request->all();

        $token = is_string($in['token'] ?? null) ? trim($in['token']) : '';
        $platform = $in['platform'] ?? null;
        $deviceId = is_string($in['device_id'] ?? null) ? trim($in['device_id']) : '';
        if (! preg_match('/^[\x21-\x7E]{8,255}$/', $token) || ! in_array($platform, ['tv', 'movil'], true)) {
            return response()->json(['ok' => false, 'error' => 'invalid_token'], 422);
        }
        if ($deviceId !== '' && ! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $deviceId)) {
            return response()->json(['ok' => false, 'error' => 'invalid_device'], 422);
        }

        // Un token pertenece a una sola cuenta: si ya existia con otra, pasa a la actual.
        $now = now();
        DB::statement(
            'INSERT INTO push_tokens (user_id, install_id, platform, token, created_at, updated_at, revoked_at)
             VALUES (?, ?, ?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), install_id = COALESCE(VALUES(install_id), install_id),
                platform = VALUES(platform), revoked_at = NULL, updated_at = VALUES(updated_at)',
            [$user->id, $deviceId !== '' ? $deviceId : null, $platform, $token, $now, $now]
        );

        return response()->json(['ok' => true]);
    }

    public function pushTokenDelete(Request $request): JsonResponse
    {
        $user = $request->attributes->get('app_user');
        $in = $request->json()->all() ?: $request->all();
        $token = is_string($in['token'] ?? null) ? trim($in['token']) : '';
        if ($token === '') {
            return response()->json(['ok' => false, 'error' => 'invalid_token'], 422);
        }

        // Solo se revoca el token de la propia cuenta.
        DB::table('push_tokens')->where('token', $token)->where('user_id', $user->id)
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
