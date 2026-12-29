<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Services\PodcastService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Podcasts para las apps (web, movil y TV).
 *
 *   GET /api/app-tv/podcasts/home             -> { rows: [{key,title,items:[{id,title,author,cover,description,count,updated}]}],
 *                                                  featured:[...], episodes:[{id,title,date,duration,thumb,show:{id,title,cover}}] }
 *   GET /api/app-tv/podcasts/search?q=        -> { items: [{id,title,author,cover}] }
 *   GET /api/app-tv/podcasts/show/{browseId}  -> { podcast: {id,title,author,description,cover,count,
 *                                                  episodes:[{id,title,date,duration,description,thumb}]} }
 *
 * La portada la construye `yambo:podcasts-build` (ver config/podcasts.php). El video se
 * reproduce en el dispositivo directo desde YouTube (cero ancho de banda del VPS).
 */
class PodcastController extends Controller
{
    public function __construct(private PodcastService $podcasts)
    {
    }

    public function home()
    {
        $home = Cache::get(PodcastService::HOME_KEY);
        if (empty($home['rows'])) {
            // Cache vacia (cache:clear): una sola construccion, sin comprobar episodios nuevos,
            // y mientras tanto la app ofrece reintentar.
            if (Cache::add(PodcastService::HOME_KEY . ':busy', 1, 300)) {
                app()->terminating(function () {
                    $this->podcasts->buildHome(0);
                    Cache::forget(PodcastService::HOME_KEY . ':busy');
                });
            }
            return response()->json(['rows' => [], 'building' => true], 503)->header('Retry-After', '15');
        }
        return response()->json([
            'rows'     => $home['rows'],
            'featured' => $home['featured'] ?? [],
            'episodes' => $home['episodes'] ?? [],
        ]);
    }

    public function search(Request $r)
    {
        $q = $r->query('q', '');
        $q = is_string($q) ? mb_substr(trim($q), 0, 80) : '';
        if (mb_strlen($q) < 2) {
            return response()->json(['items' => []]);
        }
        $items = $this->podcasts->search($q);
        return response()->json(['items' => $items ?? []], $items === null ? 502 : 200);
    }

    public function show(string $browseId)
    {
        $show = $this->podcasts->show($browseId);
        if ($show === null) {
            return response()->json(['message' => 'unavailable'], 502);
        }
        if ($show === false) {
            return response()->json(['message' => 'not found'], 404);
        }
        $res = response()->json(['podcast' => array_diff_key($show, ['pending' => 1, 'thumbnail' => 1])]);
        if ($show['pending']) {
            // Quedan episodios por comprobar: se hace tras responder y el edge apenas guarda esta version.
            app()->terminating(fn () => $this->podcasts->finish($browseId));
            $res->header('X-Edge-Ttl', '60');
        }
        return $res;
    }
}
