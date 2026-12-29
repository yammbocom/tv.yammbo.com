<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * «Continuar viendo» de yammbo.tv: una fila por título con el último capítulo y
 * el segundo por el que va, para que la lista sea la misma en todos los dispositivos.
 *
 * Auth: como AppTvLibraryController, el dueño sale de ResolveAppTvUser.
 */
class AppTvWatchingController extends Controller
{
    /** Títulos que se guardan por cuenta: al pasarse, salen los más antiguos. */
    private const MAX_ITEMS = 200;

    private const RULES = [
        'meta_id' => 'required|string|max:191',
        'meta_type' => 'required|in:movie,series,tv',
        'name' => 'required|string|max:1000',
        'poster' => 'nullable|string',
        'video_id' => 'nullable|string|max:191',
        'season' => 'nullable|integer|min:0|max:100000',
        'episode' => 'nullable|integer|min:0|max:100000',
        'episode_title' => 'nullable|string|max:1000',
        'position' => 'nullable|integer|min:0|max:1000000',
        'duration' => 'nullable|integer|min:0|max:1000000',
    ];

    private function userId(Request $request): int
    {
        $id = (int) $request->attributes->get('yambo_user_id');

        abort_if($id <= 0, 401, 'unauthenticated');

        return $id;
    }

    /** GET /api/app-tv/watching — lo último visto primero. */
    public function index(Request $request): JsonResponse
    {
        $items = DB::table('yambo_watching')
            ->where('user_id', $this->userId($request))
            ->orderByDesc('last_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ITEMS)
            ->get()
            ->map(fn ($row) => [
                'meta_id' => $row->meta_id,
                'meta_type' => $row->meta_type,
                'name' => $row->name,
                'poster' => $row->poster,
                'video_id' => $row->video_id,
                'season' => $row->season !== null ? (int) $row->season : null,
                'episode' => $row->episode !== null ? (int) $row->episode : null,
                'episode_title' => $row->episode_title,
                'position' => (int) $row->position,
                'duration' => (int) $row->duration,
                'last_at' => Carbon::parse($row->last_at)->getTimestampMs(),
            ]);

        return response()->json(['items' => $items]);
    }

    /** POST /api/app-tv/watching — guarda por dónde va un título. */
    public function save(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $validator = Validator::make($request->all(), self::RULES);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $now = Carbon::now();
        $row = $this->row($userId, $validator->validated(), $now, $now);

        DB::table('yambo_watching')->upsert(
            [$row],
            ['user_id', 'meta_id', 'meta_type'],
            array_values(array_diff(array_keys($row), ['user_id', 'meta_id', 'meta_type', 'created_at']))
        );
        $this->trim($userId);

        return response()->json(['saved' => true]);
    }

    /**
     * POST /api/app-tv/watching/import — lo que el navegador guardaba antes de que
     * existiera esta lista. Nunca pisa lo que ya haya en la cuenta.
     */
    public function import(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $rules = ['items' => 'required|array|max:100', 'items.*.at' => 'nullable|integer|min:0'];
        foreach (self::RULES as $field => $rule) {
            $rules["items.*.{$field}"] = $rule;
        }
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $now = Carbon::now();
        $rows = array_map(function (array $item) use ($userId, $now) {
            $at = isset($item['at']) ? Carbon::createFromTimestampMs((int) $item['at']) : $now;
            $valid = $at->isBetween(Carbon::create(2020), $now);

            return $this->row($userId, $item, $valid ? $at->setTimezone($now->getTimezone()) : $now, $now);
        }, $validator->validated()['items']);

        $imported = DB::table('yambo_watching')->insertOrIgnore($rows);
        $this->trim($userId);

        return response()->json(['imported' => $imported]);
    }

    /** POST /api/app-tv/watching/remove — quita un título de la lista. */
    public function remove(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $validator = Validator::make($request->all(), [
            'meta_id' => self::RULES['meta_id'],
            'meta_type' => self::RULES['meta_type'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $removed = DB::table('yambo_watching')
            ->where('user_id', $userId)
            ->where($validator->validated())
            ->delete();

        return response()->json(['removed' => $removed > 0]);
    }

    private function row(int $userId, array $data, Carbon $lastAt, Carbon $now): array
    {
        $poster = $data['poster'] ?? null;
        $title = $data['episode_title'] ?? null;

        return [
            'user_id' => $userId,
            'meta_id' => $data['meta_id'],
            'meta_type' => $data['meta_type'],
            'name' => mb_substr($data['name'], 0, 255),
            'poster' => $poster !== null && strlen($poster) <= 512 && str_starts_with($poster, 'https://') ? $poster : null,
            'video_id' => $data['video_id'] ?? null,
            'season' => $data['season'] ?? null,
            'episode' => $data['episode'] ?? null,
            'episode_title' => $title !== null ? mb_substr($title, 0, 255) : null,
            'position' => $data['position'] ?? 0,
            'duration' => $data['duration'] ?? 0,
            'last_at' => $lastAt,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function trim(int $userId): void
    {
        $extra = DB::table('yambo_watching')
            ->where('user_id', $userId)
            ->orderByDesc('last_at')
            ->orderByDesc('id')
            ->skip(self::MAX_ITEMS)
            ->take(self::MAX_ITEMS)
            ->pluck('id');

        if ($extra->isNotEmpty()) {
            DB::table('yambo_watching')->whereIn('id', $extra)->delete();
        }
    }
}
