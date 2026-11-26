<?php

namespace App\Support;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Limite de dispositivos y permisos por plan.
 *
 * Vive en el SERVIDOR a proposito: aunque alguien modifique la app, no puede
 * darse mas dispositivos ni desbloquear lo que su plan no incluye, porque la
 * decision no se toma en el aparato.
 *
 * Limites: Basic 1 · Standard 2 · Premium 3 (y el texto de los planes se
 * actualizo para que coincida con lo que se entrega).
 */
class DeviceGuard
{
    private const DEFAULT_DEVICES = 1;

    /** Device limit per user id that overrides the plan (the owner tests on many devices). */
    private const DEVICE_OVERRIDES = [1 => 10];

    /** Lookups already done in this request (ip => [country, city]). */
    private static array $geoMemo = [];

    /**
     * Where the current request comes from: real client IP behind Cloudflare, country from
     * CF-IPCountry (DB-IP as fallback) and city from DB-IP City Lite (storage/app/geoip.mmdb,
     * refreshed monthly by /usr/local/bin/update-music-geoip.sh).
     *
     * @return array{ip:?string, country:?string, city:?string}
     */
    public static function origin(): array
    {
        $req = request();
        if (! $req) {
            return ['ip' => null, 'country' => null, 'city' => null];
        }
        $ip = (string) ($req->header('CF-Connecting-IP') ?: $req->ip());
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ip' => null, 'country' => null, 'city' => null];
        }
        $cc = strtoupper((string) $req->header('CF-IPCountry', ''));
        if (! preg_match('/^[A-Z]{2}$/', $cc) || in_array($cc, ['XX', 'T1'], true)) {
            $cc = null;
        }
        if (! array_key_exists($ip, self::$geoMemo)) {
            $geoCc = null;
            $city = null;
            try {
                $db = storage_path('app/geoip.mmdb');
                if (is_file($db) && class_exists(\MaxMind\Db\Reader::class)) {
                    $reader = new \MaxMind\Db\Reader($db);
                    $rec = $reader->get($ip) ?: [];
                    $reader->close();
                    $geoCc = $rec['country']['iso_code'] ?? null;
                    $city = $rec['city']['names']['es'] ?? ($rec['city']['names']['en'] ?? null);
                }
            } catch (\Throwable $e) {
            }
            self::$geoMemo[$ip] = [$geoCc, $city ? mb_substr($city, 0, 120) : null];
        }
        [$geoCc, $city] = self::$geoMemo[$ip];

        return ['ip' => $ip, 'country' => $cc ?: $geoCc, 'city' => $city];
    }

    /** "Managua, Nicaragua" (country in Spanish), or null when unknown. */
    public static function placeOf(?string $city, ?string $country): ?string
    {
        $name = null;
        if ($country) {
            $name = (class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$country, 'es') : '') ?: $country;
        }
        $parts = array_filter([$city, $name]);

        return $parts ? implode(', ', $parts) : null;
    }

    /** Plan activo del usuario (o null si solo tiene prueba/nada). */
    public static function planOf(User $user): ?Plan
    {
        $now = Carbon::now();
        $sub = Subscription::where('billable_type', 'user')
            ->where('billable_id', $user->id)
            ->whereIn('status', ['active', 'trialing'])
            ->where(function ($q) use ($now) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            })
            ->orderByDesc('id')
            ->get();

        // Si conviven varias (p. ej. Stripe + acceso manual), manda la de más
        // aparatos: así un acceso manual menor no expulsa aparatos de quien paga.
        $best = null;
        $bestDevices = -1;
        foreach ($sub as $row) {
            $plan = Plan::find($row->plan_id);
            if (! $plan) {
                continue;
            }
            $limits = is_array($plan->limits) ? $plan->limits : (json_decode((string) $plan->limits, true) ?: []);
            $devices = (int) ($limits['devices'] ?? self::DEFAULT_DEVICES);
            if ($devices > $bestDevices) {
                $best = $plan;
                $bestDevices = $devices;
            }
        }

        return $best;
    }

    /** Limites efectivos: del plan, o los de prueba si no hay plan de pago. */
    public static function limitsOf(User $user): array
    {
        $plan = self::planOf($user);
        $limits = [];

        if ($plan) {
            // El modelo puede devolver limits ya como array (cast) o como texto JSON
            $raw = $plan->limits;
            if (is_array($raw)) {
                $limits = $raw;
            } elseif (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $limits = $decoded;
                }
            }
        }

        $devices = (int) ($limits['devices'] ?? self::DEFAULT_DEVICES);
        if ($plan && isset(self::DEVICE_OVERRIDES[(int) $user->id])) {
            $devices = max($devices, self::DEVICE_OVERRIDES[(int) $user->id]);
        }

        return [
            'plan'    => $plan ? $plan->name : 'Prueba',
            'devices' => $devices,
            'live_tv' => (bool) ($limits['live_tv'] ?? true),   // en prueba se ve todo
        ];
    }

    /**
     * Registra el dispositivo y aplica el limite.
     *
     * Si se supera, se expulsa al mas antiguo (mejor experiencia que rechazar:
     * el usuario que acaba de vincular su TV nueva entra, y el aparato que no
     * usaba desde hace meses se cae).
     *
     * @return array{allowed:bool, limit:int, active:int, kicked:?string}
     */
    public static function register(User $user, string $deviceId, string $platform = 'tv', ?string $name = null): array
    {
        $limits = self::limitsOf($user);
        $max = max(1, (int) $limits['devices']);
        $deviceId = substr(trim($deviceId), 0, 191);

        if ($deviceId === '') {
            return ['allowed' => true, 'limit' => $max, 'active' => 0, 'kicked' => null];
        }

        $existe = DB::table('tv_devices')
            ->where('user_id', $user->id)->where('device_id', $deviceId)->exists();

        $from = self::origin();
        if ($existe) {
            $upd = [
                    'platform'     => $platform,
                    'ip'           => $from['ip'],
                    'country'      => $from['country'],
                    'city'         => $from['city'],
                    'last_seen_at' => now(),
                    'updated_at'   => now(),
                    // Si estaba expulsado y el usuario lo vuelve a vincular, revive
                    'revoked_at'   => null,
                    'revoked_by'   => null,
                    'revoked_by_id' => null,
            ];
            if ($name) {
                $upd['name'] = substr($name, 0, 191);
            }
            DB::table('tv_devices')
                ->where('user_id', $user->id)->where('device_id', $deviceId)
                ->update($upd);
        } else {
            DB::table('tv_devices')->insert([
                'user_id'      => $user->id,
                'device_id'    => $deviceId,
                'platform'     => $platform,
                'name'         => $name ? substr($name, 0, 191) : null,
                'ip'           => $from['ip'],
                'country'      => $from['country'],
                'city'         => $from['city'],
                'last_seen_at' => now(),
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
        }

        // El aparato que acaba de vincularse SIEMPRE se queda; se expulsa al mas
        // antiguo de los demas (si no, con marcas de tiempo iguales se echaba al nuevo).
        $kicked = null;
        $selfId = DB::table('tv_devices')
            ->where('user_id', $user->id)->where('device_id', $deviceId)->value('id');
        $kickerName = $name ?: ($platform === 'movil' ? 'un teléfono' : 'un televisor');
        $otros = DB::table('tv_devices')
            ->where('user_id', $user->id)
            ->where("device_id", "!=", $deviceId)
            ->whereNull("revoked_at")
            ->orderByDesc("last_seen_at")->orderByDesc("id")
            ->get();

        $sitiosLibres = $max - 1;   // uno lo ocupa el actual
        if ($otros->count() > $sitiosLibres) {
            foreach ($otros->slice(max(0, $sitiosLibres)) as $old) {
                // Se marca, no se borra: asi el aparato expulsado puede
                // explicarle al usuario por que se cerro su sesion.
                DB::table("tv_devices")->where("id", $old->id)->update([
                    "revoked_at" => now(),
                    "revoked_by" => $kickerName,
                    "revoked_by_id" => $selfId,
                    "updated_at" => now(),
                ]);
                $kicked = $old->name ?: $old->device_id;
            }
        }

        $devices = DB::table('tv_devices')->where('user_id', $user->id)->get();

        return [
            'allowed' => true,
            'limit'   => $max,
            'active'  => min($devices->count(), $max),
            'kicked'  => $kicked,
        ];
    }

    /** ¿Este aparato sigue autorizado? (lo llama la app en cada arranque) */
    public static function isAllowed(User $user, string $deviceId): bool
    {
        if (trim($deviceId) === '') {
            return true;   // clientes viejos sin identificador: no romperlos
        }
        return DB::table("tv_devices")
            ->where("user_id", $user->id)
            ->where("device_id", $deviceId)
            ->whereNull("revoked_at")
            ->exists();
    }

    /**
     * Por que se cerro la sesion de este aparato (para el aviso al usuario).
     *
     * @return array{revoked:bool, by:?string, at:?string, place:?string, ip:?string, platform:?string}
     */
    public static function revokedInfo(User $user, string $deviceId): array
    {
        $none = ['revoked' => false, 'by' => null, 'at' => null, 'place' => null, 'ip' => null, 'platform' => null];
        if (trim($deviceId) === '') {
            return $none;
        }
        $row = DB::table('tv_devices')
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->first();

        if ($row && $row->revoked_at) {
            $kicker = $row->revoked_by_id ? DB::table('tv_devices')->where('id', $row->revoked_by_id)->first() : null;

            return [
                'revoked'  => true,
                'by'       => $row->revoked_by,
                'at'       => \Carbon\Carbon::parse($row->revoked_at)->toIso8601String(),
                'place'    => $kicker ? self::placeOf($kicker->city, $kicker->country) : null,
                'ip'       => $kicker->ip ?? null,
                'platform' => $kicker->platform ?? null,
            ];
        }
        return $none;
    }

    /** Marca actividad (para que el "mas antiguo" sea el realmente inactivo). */
    public static function touch(User $user, string $deviceId): void
    {
        if (trim($deviceId) === '') return;
        $q = DB::table('tv_devices')->where('user_id', $user->id)->where('device_id', $deviceId);
        $upd = ['last_seen_at' => now()];
        $ip = request() ? (string) (request()->header('CF-Connecting-IP') ?: request()->ip()) : '';
        if ($ip !== '' && (clone $q)->value('ip') !== $ip) {
            $from = self::origin();
            $upd += ['ip' => $from['ip'], 'country' => $from['country'], 'city' => $from['city']];
        }
        $q->update($upd);
    }
}
