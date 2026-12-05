<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Support\AppTvToken;
use App\Support\DeviceGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/app-tv/play?t=TOKEN&d=DEVICE[&platform=movil]
 * {"id": "...", "title": "...", "kind": "movie|series|live", "episode": "T1 E3", "secs": 1520}
 *
 * The apps report what was watched when the player closes. Feeds "Lo más visto" and each
 * user's top titles in /panel. Only devices that still hold a place in the plan count.
 */
class PlayController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) ($request->header('X-App-Token') ?: $request->query('t', ''));
        [$user] = $token !== '' ? AppTvToken::resolve($token) : [null];
        if (! $user) {
            return response()->json(['ok' => false], 401);
        }
        $deviceId = substr(trim((string) $request->query('d', '')), 0, 191);
        if ($deviceId === '' || ! DeviceGuard::isAllowed($user, $deviceId)) {
            return response()->json(['ok' => false], 403);
        }

        $in = $request->json()->all() ?: $request->all();
        $id = substr(trim((string) ($in['id'] ?? '')), 0, 64);
        $title = mb_substr(trim(strip_tags((string) ($in['title'] ?? ''))), 0, 191);
        if ($id === '' || $title === '') {
            return response()->json(['ok' => false], 422);
        }
        $kind = in_array($in['kind'] ?? '', ['movie', 'series', 'live'], true) ? $in['kind'] : 'movie';
        $episode = mb_substr(trim(strip_tags((string) ($in['episode'] ?? ''))), 0, 120);
        $secs = max(0, min(4 * 3600, (int) ($in['secs'] ?? 0)));
        $reported = $request->query('platform') ?: ($in['platform'] ?? null);
        $platform = in_array($reported, ['movil', 'web'], true) ? $reported : 'tv';
        $now = now();

        DB::statement(
            'INSERT INTO tv_plays (user_id, device_id, platform, content_id, title, kind, episode, seconds, plays, day, last_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE seconds = seconds + VALUES(seconds), plays = plays + 1, title = VALUES(title),
                episode = VALUES(episode), kind = VALUES(kind), device_id = VALUES(device_id),
                platform = VALUES(platform), last_at = VALUES(last_at), updated_at = VALUES(updated_at)',
            [$user->id, $deviceId ?: null, $platform, $id, $title, $kind, $episode !== '' ? $episode : null,
                $secs, $now->toDateString(), $now, $now, $now]
        );

        return response()->json(['ok' => true]);
    }
}
