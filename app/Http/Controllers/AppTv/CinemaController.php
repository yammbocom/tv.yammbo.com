<?php

namespace App\Http\Controllers\AppTv;

use App\Http\Controllers\Controller;
use App\Services\CinemaService;
use App\Support\DeviceGuard;
use Illuminate\Http\Request;

/**
 * GET /api/app-tv/cinema?lang=es -> { items: [{id,title,overview,poster,backdrop,date,
 *     status:cinema|soon,streaming,runtime,genres,trailer,providers:[{name,logo}],watchUrl}] }
 *
 * Estrenos en cines del país del visitante, con su tráiler oficial (ver CinemaService).
 */
class CinemaController extends Controller
{
    public function __invoke(Request $request, CinemaService $cinema)
    {
        $lang = $request->query('lang');
        $items = $cinema->list(DeviceGuard::origin()['country'], is_string($lang) ? $lang : 'es');

        return $items === null
            ? response()->json(['items' => []], 503)->header('Retry-After', '60')
            : response()->json(['items' => $items])->header('Cache-Control', 'private, max-age=1800');
    }
}
