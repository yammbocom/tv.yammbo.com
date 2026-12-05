<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Support\DeviceGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/app-tv/telemetry   (X-App-Token / ?t= o sesion web; ver ResolveAppTvAccount)
 * {"device": {"id": "...", "platform": "tv|movil|web", ...}, "events": [{"type": "app_open"}, ...]}
 *
 * Instalaciones en app_installs, eventos en app_events y, para que el top de titulos del
 * panel funcione en todas las plataformas, el agregado diario en tv_plays. No toca
 * tv_devices: eso es el control de dispositivos (limite del plan y expulsiones).
 */
class TelemetryController extends Controller
{
    private const MAX_EVENTS = 50;
    private const PLATFORMS = ['tv', 'movil', 'web'];
    private const OS = ['android', 'ios', 'ipados', 'windows', 'macos', 'linux', 'other'];
    private const KINDS = ['movie', 'series', 'live', 'podcast'];
    private const TYPES = [
        'app_open', 'screen', 'play_start', 'play_heartbeat', 'play_end', 'search', 'view_meta',
        'ad_impression', 'ad_complete', 'ad_skip', 'error',
    ];
    private const AD_EVENTS = ['ad_impression' => 'impression', 'ad_complete' => 'complete', 'ad_skip' => 'skip'];

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->attributes->get('app_user');
        $in = $request->json()->all() ?: $request->all();

        $device = is_array($in['device'] ?? null) ? $in['device'] : [];
        $installId = is_string($device['id'] ?? null) ? $device['id'] : '';
        $platform = $device['platform'] ?? null;
        if (! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $installId) || ! in_array($platform, self::PLATFORMS, true)) {
            return response()->json(['ok' => false, 'error' => 'invalid_device'], 422);
        }
        $events = $in['events'] ?? [];
        if (! is_array($events) || ! array_is_list($events)) {
            return response()->json(['ok' => false, 'error' => 'invalid_events'], 422);
        }
        if (count($events) > self::MAX_EVENTS) {
            return response()->json(['ok' => false, 'error' => 'too_many_events', 'max' => self::MAX_EVENTS], 422);
        }

        $country = $this->touchInstall($user->id, $installId, $platform, $device);

        $now = now();
        $rows = [];
        $plays = [];
        $ads = [];
        $ignored = 0;
        foreach ($events as $e) {
            $ev = is_array($e) ? $this->normalize($e, $now) : null;
            if (! $ev) {
                $ignored++;

                continue;
            }
            $rows[] = [
                'user_id' => $user->id,
                'install_id' => $installId,
                'platform' => $platform,
                'type' => $ev['type'],
                'content_id' => $ev['content_id'],
                'content_title' => $ev['title'],
                'content_kind' => $ev['kind'],
                'secs' => $ev['secs'],
                'props' => $ev['props'] ? json_encode($ev['props'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                'country' => $country,
                'created_at' => $ev['at']->format('Y-m-d H:i:s'),
            ];
            if (in_array($ev['type'], ['play_start', 'play_heartbeat', 'play_end'], true)) {
                $plays[] = $ev;
            } elseif (isset(self::AD_EVENTS[$ev['type']])) {
                $ads[] = $ev;
            }
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('app_events')->insert($chunk);
        }

        // Los agregados no deben tumbar la respuesta: los eventos ya estan guardados.
        foreach ($plays as $ev) {
            try {
                $this->aggregatePlay($user->id, $installId, $platform, $ev);
            } catch (\Throwable $e) {
                Log::warning('telemetry: tv_plays '.$e->getMessage());
            }
        }
        foreach ($ads as $ev) {
            try {
                TvAdsController::count($user, (int) $ev['props']['ad_id'], self::AD_EVENTS[$ev['type']]);
            } catch (\Throwable $e) {
                Log::warning('telemetry: tv_ads '.$e->getMessage());
            }
        }

        return response()->json(['ok' => true, 'accepted' => count($rows), 'ignored' => $ignored]);
    }

    /** Alta o refresco de la instalacion. Devuelve el pais guardado para esa instalacion. */
    private function touchInstall(int $userId, string $installId, string $platform, array $d): ?string
    {
        $os = strtolower((string) $this->clean($d['os'] ?? null, 16));
        $mode = strtolower((string) $this->clean($d['display_mode'] ?? null, 16));
        $build = is_numeric($d['build'] ?? null) ? max(0, min(2147483647, (int) $d['build'])) : null;

        // Por una fachada (proxy) el pais que ve Cloudflare es el de la fachada, no el del cliente
        // (misma regla que Pricing::countryFor): en ese caso no se pisa pais/ciudad.
        $fwd = strtolower(trim((string) request()->header('X-Forwarded-Host', '')));
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $ownHosts = array_map('strtolower', array_merge((array) config('tv.own_hosts', []), [$appHost]));
        $origin = ($fwd !== '' && ! in_array($fwd, $ownHosts, true)) ? ['country' => null, 'city' => null] : DeviceGuard::origin();

        $now = now();
        $vals = [
            $userId, $installId, $platform,
            $this->clean($d['app_version'] ?? null, 32), $build,
            $os === '' ? null : (in_array($os, self::OS, true) ? $os : 'other'),
            $this->clean($d['os_version'] ?? null, 16),
            $this->clean($d['manufacturer'] ?? null, 40), $this->clean($d['model'] ?? null, 60),
            $this->clean($d['locale'] ?? null, 16), $this->clean($d['screen'] ?? null, 16),
            in_array($mode, ['standalone', 'browser'], true) ? $mode : null,
            ($b = strtolower((string) $this->clean($d['browser'] ?? null, 16))) === '' ? null : $b,
            $origin['country'] ?? null, $origin['city'] ?? null,
            $now, $now, $now, $now,
        ];

        // Los campos que no llegan (o no se pueden saber) conservan lo ya guardado.
        // Dos envíos simultáneos del mismo aparato pueden chocar (deadlock de InnoDB en
        // la clave única): se reintenta una vez y, si no, se siguen guardando los eventos.
        for ($try = 1; ; $try++) {
            try {
                DB::statement(
                    'INSERT INTO app_installs (user_id, install_id, platform, app_version, build, os, os_version, manufacturer, model,
                        locale, screen, display_mode, browser, country, city, first_seen_at, last_seen_at, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE platform = VALUES(platform),
                        app_version = COALESCE(VALUES(app_version), app_version), build = COALESCE(VALUES(build), build),
                        os = COALESCE(VALUES(os), os), os_version = COALESCE(VALUES(os_version), os_version),
                        manufacturer = COALESCE(VALUES(manufacturer), manufacturer), model = COALESCE(VALUES(model), model),
                        locale = COALESCE(VALUES(locale), locale), screen = COALESCE(VALUES(screen), screen),
                        display_mode = COALESCE(VALUES(display_mode), display_mode), browser = COALESCE(VALUES(browser), browser),
                        country = COALESCE(VALUES(country), country), city = COALESCE(VALUES(city), city),
                        last_seen_at = VALUES(last_seen_at), updated_at = VALUES(updated_at)',
                    $vals
                );
                break;
            } catch (\Illuminate\Database\QueryException $e) {
                if ($try >= 2 || ! in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    \Log::error('telemetry install: '.$e->getMessage());

                    return $origin['country'] ?? null;
                }
                usleep(50000);
            }
        }

        if ($origin['country'] ?? null) {
            return $origin['country'];
        }

        return DB::table('app_installs')->where('user_id', $userId)->where('install_id', $installId)->value('country');
    }

    /** Evento valido ya saneado, o null si es de un tipo desconocido o le falta lo imprescindible. */
    private function normalize(array $e, Carbon $now): ?array
    {
        $type = is_string($e['type'] ?? null) ? $e['type'] : '';
        if (! in_array($type, self::TYPES, true)) {
            return null;
        }

        $at = $now->copy();
        if (is_string($e['at'] ?? null)) {
            try {
                $t = Carbon::parse($e['at'])->setTimezone(config('app.timezone'));
                if ($t->gte($now->copy()->subDays(7)) && $t->lte($now->copy()->addMinutes(5))) {
                    $at = $t;
                }
            } catch (\Throwable $ex) {
            }
        }

        $c = is_array($e['content'] ?? null) ? $e['content'] : [];
        $contentId = $this->clean($c['id'] ?? null, 64);
        $title = $this->clean($c['title'] ?? null, 191);
        $kind = in_array($c['kind'] ?? null, self::KINDS, true) ? $c['kind'] : null;
        $secs = null;
        $props = [];

        switch ($type) {
            case 'app_open':
                break;
            case 'screen':
                $props['name'] = $this->clean($e['name'] ?? null, 32);
                break;
            case 'play_start':
            case 'play_heartbeat':
            case 'play_end':
                if ($contentId === null) {
                    return null;
                }
                $secs = $type === 'play_start' ? null : $this->secs($e['secs'] ?? null);
                $props['episode'] = $this->clean($c['episode'] ?? null, 120);
                if ($type === 'play_end') {
                    $props['reason'] = $this->clean($e['reason'] ?? null, 16);
                }
                break;
            case 'view_meta':
                if ($contentId === null) {
                    return null;
                }
                break;
            case 'search':
                $props['q'] = $this->clean($e['q'] ?? null, 100);
                $props['results'] = is_numeric($e['results'] ?? null) ? max(0, min(1000000, (int) $e['results'])) : null;
                break;
            case 'error':
                $props['code'] = $this->clean($e['code'] ?? null, 40);
                $props['message'] = $this->clean($e['message'] ?? null, 200);
                break;
            default: // ad_*
                $adId = is_numeric($e['ad_id'] ?? null) ? (int) $e['ad_id'] : 0;
                if ($adId <= 0) {
                    return null;
                }
                $props['ad_id'] = $adId;
        }

        return [
            'type' => $type, 'at' => $at, 'content_id' => $contentId, 'title' => $title, 'kind' => $kind,
            'secs' => $secs, 'props' => array_filter($props, fn ($v) => $v !== null),
        ];
    }

    /** Mismo UPSERT que PlayController: una fila por usuario, titulo y dia. */
    private function aggregatePlay(int $userId, string $installId, string $platform, array $ev): void
    {
        $start = $ev['type'] === 'play_start';
        $secs = $start ? 0 : (int) $ev['secs'];
        $episode = $ev['props']['episode'] ?? null;
        $day = $ev['at']->toDateString();
        $at = $ev['at']->format('Y-m-d H:i:s');
        $now = now();

        // En alta, sin titulo (heartbeat/end suelto) se usa el id; al actualizar solo se pisa lo que llega.
        DB::statement(
            'INSERT INTO tv_plays (user_id, device_id, platform, content_id, title, kind, episode, seconds, plays, day, last_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE seconds = seconds + VALUES(seconds), plays = plays + VALUES(plays),
                title = COALESCE(?, title), kind = COALESCE(?, kind), episode = COALESCE(?, episode),
                device_id = VALUES(device_id), platform = VALUES(platform), last_at = VALUES(last_at), updated_at = VALUES(updated_at)',
            [$userId, $installId, $platform, $ev['content_id'], $ev['title'] ?? $ev['content_id'], $ev['kind'] ?? 'movie', $episode,
                $secs, $start ? 1 : 0, $day, $at, $now, $now,
                $ev['title'], $ev['kind'], $episode]
        );
    }

    private function secs(mixed $v): int
    {
        return is_numeric($v) ? max(0, min(3600, (int) $v)) : 0;
    }

    /** Texto corto y sin etiquetas ni caracteres de control; null si queda vacio. */
    private function clean(mixed $v, int $max): ?string
    {
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            return null;
        }
        $s = trim(strip_tags(mb_scrub((string) $v)));
        $s = trim((string) preg_replace('/[[:cntrl:]]/u', '', $s));

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
