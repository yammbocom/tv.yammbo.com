<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * "En cines y próximamente" de la portada: estrenos de TMDB para un país, solo
 * con su tráiler oficial, la fecha y dónde se pueden ver. No enlaza a ninguna
 * ficha del catálogo: aquí no se reproduce la película.
 */
class CinemaService
{
    private const BASE = 'https://api.themoviedb.org/3';
    private const IMG = 'https://image.tmdb.org/t/p';
    private const FRESH = 43200;       // 12 h: después se sirve lo guardado y se rehace al terminar
    private const KEEP = 604800;
    private const MAX_ITEMS = 20;
    private const MAX_DETAILS = 20;     // de cada lista
    private const IN_CINEMAS_DAYS = 75;
    private const COMING_DAYS = 90;
    private const FEW = 8;

    public const REGIONS = [
        'US', 'MX', 'ES', 'AR', 'CO', 'CL', 'PE', 'VE', 'EC', 'GT', 'CR', 'PA', 'DO', 'UY', 'PY',
        'BO', 'SV', 'HN', 'NI', 'PR', 'BR', 'PT', 'FR', 'CA', 'GB', 'DE', 'IT',
    ];

    private const LANGUAGES = ['es' => 'es-MX', 'en' => 'en-US', 'pt' => 'pt-BR', 'fr' => 'fr-FR'];

    /** null = no hay nada guardado y TMDB no responde (o ya lo está pidiendo otro proceso). */
    public function list(?string $country, string $lang): ?array
    {
        $lang = isset(self::LANGUAGES[$lang]) ? $lang : 'en';
        $region = in_array($country, self::REGIONS, true) ? $country : 'US';
        $key = "tv_cinema_v1:{$region}:{$lang}";
        $saved = Cache::get($key);

        if (is_array($saved)) {
            if (time() - $saved['at'] > self::FRESH && Cache::add("{$key}:busy", 1, 120)) {
                app()->terminating(fn () => $this->refresh($key, $region, $lang));
            }

            return $saved['items'];
        }

        return Cache::add("{$key}:busy", 1, 120) ? $this->refresh($key, $region, $lang) : null;
    }

    private function refresh(string $key, string $region, string $lang): ?array
    {
        // El mensaje de una excepción de TMDB lleva la URL con la clave: no se propaga.
        try {
            $items = $this->build($region, $lang);
            // De los países pequeños TMDB casi no tiene estrenos: se enseñan los del mercado vecino.
            $market = $lang === 'es' ? 'MX' : 'US';
            if (count($items ?? []) < self::FEW && $region !== $market) {
                $items = $this->build($market, $lang);
            }
        } catch (\Throwable) {
            $items = null;
        }
        if (! $items) {
            return null;    // «busy» sigue puesto hasta caducar: no se insiste en cada visita
        }
        Cache::put($key, ['at' => time(), 'items' => $items], self::KEEP);
        Cache::forget("{$key}:busy");

        return $items;
    }

    private function build(string $region, string $lang): ?array
    {
        $language = self::LANGUAGES[$lang];
        $common = ['api_key' => config('services.tmdb.key'), 'language' => $language, 'region' => $region];
        $coming = $common + [
            'release_date.gte' => now()->addDay()->toDateString(),
            'release_date.lte' => now()->addDays(self::COMING_DAYS)->toDateString(),
            'with_release_type' => '2|3',
            'sort_by' => 'popularity.desc',
        ];
        $lists = Http::pool(fn ($pool) => [
            $pool->as('now1')->timeout(5)->get(self::BASE . '/movie/now_playing', $common + ['page' => 1]),
            $pool->as('now2')->timeout(5)->get(self::BASE . '/movie/now_playing', $common + ['page' => 2]),
            $pool->as('soon')->timeout(5)->get(self::BASE . '/discover/movie', $coming),
        ]);

        $found = ['now' => [], 'soon' => []];
        foreach ($lists as $name => $res) {
            foreach ($res instanceof Response && $res->successful() ? ($res->json('results') ?? []) : [] as $m) {
                if (empty($m['adult']) && ! empty($m['poster_path']) && ! empty($m['backdrop_path'])) {
                    $found[$name === 'soon' ? 'soon' : 'now'][(int) $m['id']] = (float) ($m['popularity'] ?? 0);
                }
            }
        }
        if (! $found['now'] && ! $found['soon']) {
            return null;
        }
        arsort($found['now']);
        arsort($found['soon']);
        $ids = array_values(array_unique([
            ...array_slice(array_keys($found['now']), 0, self::MAX_DETAILS),
            ...array_slice(array_keys($found['soon']), 0, self::MAX_DETAILS),
        ]));

        $details = Http::pool(fn ($pool) => array_map(
            fn ($id) => $pool->as((string) $id)->timeout(5)->get(self::BASE . "/movie/{$id}", [
                'api_key' => config('services.tmdb.key'),
                'language' => $language,
                'append_to_response' => 'videos,watch/providers,release_dates',
                'include_video_language' => $lang === 'en' ? 'en' : "{$lang},en",
            ]),
            $ids
        ), 20);

        $items = [];
        $failed = 0;
        foreach ($ids as $id) {
            $res = $details[(string) $id] ?? null;
            $ok = $res instanceof Response && $res->successful();
            $failed += $ok ? 0 : 1;
            $item = $ok ? $this->item($res->json(), $region, $lang) : null;
            if ($item !== null) {
                $items[] = $item;
            }
        }
        // Con TMDB a medias saldría una lista pobre que taparía la buena durante horas.
        if ($failed * 4 > count($ids)) {
            return null;
        }
        $items = $this->withPlayableTrailer($items);

        // Primero lo que ya está en cines (lo más visto delante) y luego lo que viene, por fecha.
        $now = array_values(array_filter($items, fn ($i) => $i['status'] === 'cinema'));
        $soon = array_values(array_filter($items, fn ($i) => $i['status'] === 'soon'));
        usort($soon, fn ($a, $b) => $a['date'] <=> $b['date']);
        $half = intdiv(self::MAX_ITEMS, 2);
        $now = array_slice($now, 0, max($half, self::MAX_ITEMS - count($soon)));

        return array_slice([...$now, ...$soon], 0, self::MAX_ITEMS);
    }

    private function item(array $m, string $region, string $lang): ?array
    {
        $date = $this->cinemaDate($m, $region);
        $overview = trim((string) ($m['overview'] ?? ''));
        $trailers = $this->officialTrailers($m['videos']['results'] ?? [], $lang);
        if ($date === null || $overview === '' || ! $trailers) {
            return null;
        }
        $today = now()->toDateString();
        if ($date < now()->subDays(self::IN_CINEMAS_DAYS)->toDateString()) {
            return null;
        }
        $offers = $m['watch/providers']['results'][$region] ?? [];
        $providers = [];
        foreach (['flatrate', 'free', 'ads', 'rent', 'buy'] as $kind) {
            foreach ($offers[$kind] ?? [] as $p) {
                $providers[$p['provider_id']] ??= [
                    'name' => (string) $p['provider_name'],
                    'logo' => empty($p['logo_path']) ? null : self::IMG . '/w92' . $p['logo_path'],
                ];
            }
        }

        return [
            'id' => (int) $m['id'],
            'title' => (string) $m['title'],
            'overview' => $overview,
            'poster' => self::IMG . '/w342' . $m['poster_path'],
            'backdrop' => self::IMG . '/w1280' . $m['backdrop_path'],
            'date' => $date,
            'status' => $date <= $today ? 'cinema' : 'soon',
            'streaming' => $offers['flatrate'][0]['provider_name'] ?? null,
            'runtime' => (int) ($m['runtime'] ?? 0),
            'genres' => array_slice(array_column($m['genres'] ?? [], 'name'), 0, 3),
            'trailers' => $trailers,
            'providers' => array_slice(array_values($providers), 0, 6),
            'watchUrl' => $providers && str_starts_with((string) ($offers['link'] ?? ''), 'https://www.themoviedb.org/') ? $offers['link'] : null,
        ];
    }

    /** Estreno en salas de ese país (tipos 2 y 3 de TMDB); sin dato propio, la fecha general. */
    private function cinemaDate(array $m, string $region): ?string
    {
        foreach ($m['release_dates']['results'] ?? [] as $r) {
            if (($r['iso_3166_1'] ?? '') !== $region) {
                continue;
            }
            $dates = [];
            foreach ($r['release_dates'] ?? [] as $d) {
                if (in_array($d['type'] ?? 0, [2, 3], true) && ! empty($d['release_date'])) {
                    $dates[] = substr($d['release_date'], 0, 10);
                }
            }
            if ($dates) {
                return min($dates);
            }
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($m['release_date'] ?? '')) ? $m['release_date'] : null;
    }

    /** Solo vídeos que TMDB marca como oficiales: tráiler antes que avance, y en el idioma de la app. */
    private function officialTrailers(array $videos, string $lang): array
    {
        $out = [];
        foreach ($videos as $v) {
            $kind = ['Trailer' => 2, 'Teaser' => 1][$v['type'] ?? ''] ?? 0;
            if ($kind && ! empty($v['official']) && ($v['site'] ?? '') === 'YouTube' && preg_match('/^[\w-]{11}$/', (string) ($v['key'] ?? ''))) {
                $out[$v['key']] = (($v['iso_639_1'] ?? '') === $lang ? 10 : 0) + $kind;
            }
        }
        arsort($out);

        return array_slice(array_map('strval', array_keys($out)), 0, 3);
    }

    /** Deja en cada título el primer tráiler que se puede ver fuera de YouTube; sin ninguno, no sale. */
    private function withPlayableTrailer(array $items): array
    {
        $keys = array_values(array_unique(array_merge([], ...array_column($items, 'trailers'))));
        $checks = Http::pool(fn ($pool) => array_map(
            fn ($k) => $pool->as("k{$k}")->timeout(4)->get('https://www.youtube.com/oembed', [
                'url' => "https://www.youtube.com/watch?v={$k}",
                'format' => 'json',
            ]),
            $keys
        ), 30);

        $out = [];
        foreach ($items as $item) {
            foreach ($item['trailers'] as $k) {
                $res = $checks["k{$k}"] ?? null;
                // 4xx = borrado, privado o sin permiso para incrustarlo; un fallo de red no lo descarta.
                if ($res instanceof Response && $res->clientError() && $res->status() !== 429) {
                    continue;
                }
                $item['trailer'] = $k;
                unset($item['trailers']);
                $out[] = $item;
                break;
            }
        }

        return $out;
    }
}
