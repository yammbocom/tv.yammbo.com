<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AudiencePlatform;
use App\Support\PanelStats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Audiencia: quien usa Yammbo Tv, desde donde, con que aparato y que ve.
 *
 * Fuentes: app_installs/app_events (telemetria de las apps nuevas), tv_plays (agregado diario,
 * lo alimentan la TV y la telemetria) y tv_devices (control de aparatos: de momento es lo unico
 * que traen las apps ya publicadas, asi que respalda usuarios, paises y ciudades).
 * La autorizacion la da el middleware del grupo /panel.
 */
class AudienceController extends Controller
{
    private const RANGES = [7, 30, 90];

    private const OS = [
        'android' => 'Android', 'ios' => 'iOS', 'ipados' => 'iPadOS', 'windows' => 'Windows',
        'macos' => 'macOS', 'linux' => 'Linux', 'other' => 'Otro',
    ];

    public function index(Request $request): View
    {
        $range = (int) $request->query('range', 30);
        $range = in_array($range, self::RANGES, true) ? $range : 30;
        $filter = AudiencePlatform::filter($request->query('platform'));

        $t0 = microtime(true);
        $d = Cache::remember("panel_audience_v1:$range:$filter", 300, fn () => $this->compute($range, $filter));
        $d['ms'] = (int) round((microtime(true) - $t0) * 1000);

        return view('admin.audience.index', [
            'd' => $d,
            'range' => $range,
            'filter' => $filter,
            'ranges' => self::RANGES,
            'filters' => AudiencePlatform::FILTERS,
        ]);
    }

    /** Uso de una cuenta para la ficha de usuario: instalaciones, ultimos eventos y titulos. */
    public static function usageOf(int $userId): array
    {
        $installs = DB::table('app_installs')->where('user_id', $userId)->orderByDesc('last_seen_at')->limit(30)->get();
        $byInstall = [];
        foreach ($installs as $i) {
            $i->vis = AudiencePlatform::of($i);
            $byInstall[$i->install_id] = $i->vis;
        }

        $events = DB::table('app_events')->where('user_id', $userId)->orderByDesc('id')->limit(20)
            ->get(['install_id', 'platform', 'type', 'content_title', 'content_kind', 'props', 'created_at']);
        foreach ($events as $e) {
            $e->vis = $byInstall[$e->install_id] ?? ($e->platform === 'web' ? 'web' : $e->platform);
            $p = $e->props ? (json_decode($e->props, true) ?: []) : [];
            $e->detail = match ($e->type) {
                'search' => isset($p['q']) ? '«'.$p['q'].'»'.(isset($p['results']) ? ' · '.$p['results'].' resultados' : '') : null,
                'error' => trim(($p['code'] ?? '').' '.($p['message'] ?? '')) ?: null,
                'screen' => $p['name'] ?? null,
                default => $e->content_title,
            };
        }

        $titles = DB::table('tv_plays')->where('user_id', $userId)
            ->selectRaw('content_id, max(title) title, max(kind) kind, sum(seconds) secs, sum(plays) plays')
            ->groupBy('content_id')->orderByDesc('secs')->limit(10)->get();

        return compact('installs', 'events', 'titles');
    }

    /** Todo el trabajo pesado de la pagina (se cachea 5 min por rango y plataforma). */
    private function compute(int $range, string $f): array
    {
        $today = now()->startOfDay();
        $from = $today->copy()->subDays($range - 1);
        $prevFrom = $from->copy()->subDays($range);
        $fromD = $from->toDateString();
        $prevD = $prevFrom->toDateString();
        $todayD = $today->toDateString();
        $useDevices = in_array($f, ['all', 'tv', 'movil'], true);

        // Instalaciones vistas en el periodo y aparatos (tv_devices) activos en el periodo.
        $iq = DB::table('app_installs')->where('last_seen_at', '>=', $from);
        AudiencePlatform::scopeInstalls($iq, $f);
        $installs = $iq->get(['user_id', 'platform', 'display_mode', 'os', 'os_version', 'manufacturer', 'model', 'locale',
            'screen', 'country', 'city', 'app_version', 'build', 'last_seen_at']);
        foreach ($installs as $i) {
            $i->vis = AudiencePlatform::of($i);
        }

        $devices = collect();
        if ($useDevices) {
            $devices = DB::table('tv_devices')->whereNull('revoked_at')->where('last_seen_at', '>=', $from)
                ->when($f !== 'all', fn ($q) => $q->where('platform', $f))
                ->whereIn('platform', ['tv', 'movil'])
                ->get(['user_id', 'platform', 'country', 'city', 'last_seen_at']);
        }

        // Usuarios por actividad registrada (dia, usuario): tv_plays + app_events, periodo y el anterior.
        $pq = DB::table('tv_plays')->where('day', '>=', $prevD)->where('day', '<=', $todayD);
        AudiencePlatform::scopeEvents($pq, $f, 'tv_plays', 'device_id');
        // Sin play_heartbeat: ya estan en tv_plays y son el grueso; asi usa el indice (type, created_at).
        $eq = DB::table('app_events')->where('created_at', '>=', $prevFrom)
            ->whereIn('type', ['app_open', 'screen', 'view_meta', 'search', 'play_start', 'play_end', 'error', 'ad_impression', 'ad_complete', 'ad_skip']);
        AudiencePlatform::scopeEvents($eq, $f, 'app_events', 'install_id');
        $perDay = [];
        $cur = [];
        $prev = [];
        $mark = function ($day, $uid) use (&$perDay, &$cur, &$prev, $fromD) {
            if ($day >= $fromD) {
                $perDay[$day][$uid] = true;
                $cur[$uid] = true;
            } else {
                $prev[$uid] = true;
            }
        };
        foreach ($pq->select('day', 'user_id')->distinct()->get() as $r) {
            $mark(substr((string) $r->day, 0, 10), $r->user_id);
        }
        foreach ($eq->selectRaw('distinct date(created_at) day, user_id')->get() as $r) {
            $mark($r->day, $r->user_id);
        }

        $series = [];
        for ($k = 0; $k < $range; $k++) {
            $day = $from->copy()->addDays($k)->toDateString();
            $series[] = ['day' => $day, 'n' => count($perDay[$day] ?? [])];
        }

        // Usuarios activos = actividad registrada ∪ instalaciones ∪ aparatos vistos en el periodo.
        $active = $cur;
        foreach ($installs as $i) {
            $active[$i->user_id] = true;
        }
        foreach ($devices as $v) {
            $active[$v->user_id] = true;
        }

        // Horas y reproducciones (tv_plays), periodo y anterior.
        $q = DB::table('tv_plays')->where('day', '>=', $prevD)->where('day', '<=', $todayD);
        AudiencePlatform::scopeEvents($q, $f, 'tv_plays', 'device_id');
        $tot = $q->selectRaw('coalesce(sum(case when day >= ? then seconds end),0) secs, coalesce(sum(case when day >= ? then plays end),0) plays,
            coalesce(sum(case when day < ? then seconds end),0) psecs, coalesce(sum(case when day < ? then plays end),0) pplays', [$fromD, $fromD, $fromD, $fromD])->first();

        // Sesiones (app_open), periodo y anterior.
        $q = DB::table('app_events')->where('type', 'app_open')->where('created_at', '>=', $prevFrom);
        AudiencePlatform::scopeEvents($q, $f, 'app_events', 'install_id');
        $ses = $q->selectRaw('coalesce(sum(created_at >= ?),0) cur, coalesce(sum(created_at < ?),0) prev', [$from, $from])->first();

        // Horas del dia (zona del panel). Los tv_plays que ya vienen de la telemetria no se cuentan dos veces.
        $off = now('America/Managua')->offset;
        $hours = array_fill(0, 24, 0);
        $q = DB::table('app_events')->where('type', 'play_start')->where('created_at', '>=', $from);
        AudiencePlatform::scopeEvents($q, $f, 'app_events', 'install_id');
        foreach ($q->selectRaw('hour(date_add(created_at, interval ? second)) h, count(*) n', [$off])->groupBy('h')->get() as $r) {
            $hours[(int) $r->h] += (int) $r->n;
        }
        $q = DB::table('tv_plays')->where('day', '>=', $fromD)->where('last_at', '>=', $from)
            ->whereRaw('not exists (select 1 from app_installs ti where ti.user_id = tv_plays.user_id and ti.install_id = tv_plays.device_id)');
        AudiencePlatform::scopeEvents($q, $f, 'tv_plays', 'device_id');
        foreach ($q->selectRaw('hour(date_add(last_at, interval ? second)) h, count(*) n', [$off])->groupBy('h')->get() as $r) {
            $hours[(int) $r->h] += (int) $r->n;
        }

        // Usuarios distintos por dimension (instalaciones ∪ aparatos de respaldo).
        $set = function (iterable $rows, callable $key) {
            $out = [];
            foreach ($rows as $r) {
                $k = $key($r);
                if ($k !== null) {
                    $out[$k][$r->user_id] = true;
                }
            }

            return $out;
        };
        $merge = function (array ...$sets) {
            $out = [];
            foreach ($sets as $s) {
                foreach ($s as $k => $users) {
                    $out[$k] = ($out[$k] ?? []) + $users;
                }
            }

            return $out;
        };
        $top = fn (array $s, int $n) => collect($s)->map(fn ($u) => count($u))->sortDesc()->take($n)->all();

        $platforms = $top($merge($set($installs, fn ($r) => $r->vis), $set($devices, fn ($r) => $r->platform)), 10);
        $usersWithCountry = [];
        $countries = $merge($set($installs, fn ($r) => $r->country ?: null), $set($devices, fn ($r) => $r->country ?: null));
        foreach ($countries as $users) {
            $usersWithCountry += $users;
        }
        $cities = $merge(
            $set($installs, fn ($r) => $r->city ? $r->city.'|'.$r->country : null),
            $set($devices, fn ($r) => $r->city ? $r->city.'|'.$r->country : null)
        );
        $os = $top($set($installs, fn ($r) => ($r->os ?: '-').'|'.($r->os_version ?: '')), 12);
        $models = $top($set($installs, fn ($r) => trim($r->manufacturer.' '.$r->model) ?: null), 15);
        $locales = $top($set($installs, fn ($r) => $r->locale ?: null), 10);
        $screens = $top($set($installs, fn ($r) => $r->screen ?: null), 10);

        // Versiones de la app por plataforma visible.
        $versions = [];
        foreach ($installs as $i) {
            $k = $i->vis.'|'.($i->app_version ?: '').'|'.($i->build ?: 0);
            $v = $versions[$k] ??= ['vis' => $i->vis, 'version' => $i->app_version, 'build' => $i->build, 'n' => 0, 'last' => null];
            $v['n']++;
            $v['last'] = max((string) $v['last'], (string) $i->last_seen_at);
            $versions[$k] = $v;
        }
        $order = array_keys(AudiencePlatform::LABELS);
        usort($versions, fn ($a, $b) => [array_search($a['vis'], $order), $b['build']] <=> [array_search($b['vis'], $order), $a['build']]);

        // Usuarios con aparato activo y sin ninguna instalacion de esa plataforma: version antigua, sin datos.
        $old = [];
        if ($useDevices) {
            $old = DB::table('tv_devices as d')->whereNull('d.revoked_at')->where('d.last_seen_at', '>=', $from)
                ->whereIn('d.platform', $f === 'all' ? ['tv', 'movil'] : [$f])
                ->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('app_installs as i')
                    ->whereColumn('i.user_id', 'd.user_id')->whereColumn('i.platform', 'd.platform'))
                ->groupBy('d.platform')
                ->selectRaw('d.platform, count(distinct d.user_id) n, max(d.last_seen_at) last')
                ->get()->map(fn ($r) => ['vis' => $r->platform, 'n' => (int) $r->n, 'last' => $r->last])->all();
        }

        // Que ven.
        $q = DB::table('tv_plays')->where('day', '>=', $fromD)->where('day', '<=', $todayD);
        AudiencePlatform::scopeEvents($q, $f, 'tv_plays', 'device_id');
        $titles = (clone $q)->selectRaw('content_id, max(title) title, max(kind) kind, sum(plays) plays, sum(seconds) secs, count(distinct user_id) users, group_concat(distinct platform) plats')
            ->groupBy('content_id')->orderByDesc('secs')->orderByDesc('plays')->limit(20)->get();
        $kinds = (clone $q)->selectRaw('kind, sum(seconds) secs, sum(plays) plays')->groupBy('kind')->orderByDesc('secs')->get();

        // Busquedas.
        $q = DB::table('app_events')->where('type', 'search')->where('created_at', '>=', $from);
        AudiencePlatform::scopeEvents($q, $f, 'app_events', 'install_id');
        $searches = $q->selectRaw('lower(trim(json_value(props, \'$.q\'))) q, count(*) n, avg(cast(json_value(props, \'$.results\') as signed)) avg_r,
            sum(coalesce(cast(json_value(props, \'$.results\') as signed), 1) = 0) zero')
            ->groupBy('q')->havingRaw("q is not null and q <> ''")->orderByDesc('n')->orderBy('q')->limit(20)->get();

        // Anuncios (eventos del periodo + contadores historicos de tv_ads) y errores.
        $q = DB::table('app_events')->whereIn('type', ['ad_impression', 'ad_complete', 'ad_skip'])->where('created_at', '>=', $from);
        AudiencePlatform::scopeEvents($q, $f, 'app_events', 'install_id');
        $adEvents = $q->selectRaw('cast(json_value(props, \'$.ad_id\') as unsigned) ad_id, sum(type = \'ad_impression\') imp, sum(type = \'ad_complete\') comp, sum(type = \'ad_skip\') skp')
            ->groupBy('ad_id')->get()->keyBy('ad_id');
        $ads = [];
        foreach (DB::table('tv_ads')->orderByDesc('impressions')->orderByDesc('id')->limit(30)->get(['id', 'name', 'impressions', 'completions', 'skips']) as $a) {
            $e = $adEvents->get($a->id);
            $ads[$a->id] = ['name' => $a->name, 'imp' => (int) ($e->imp ?? 0), 'comp' => (int) ($e->comp ?? 0), 'skp' => (int) ($e->skp ?? 0),
                'all_imp' => (int) $a->impressions, 'all_comp' => (int) $a->completions, 'all_skp' => (int) $a->skips];
        }
        foreach ($adEvents as $id => $e) {
            $ads[$id] ??= ['name' => 'Anuncio #'.$id, 'imp' => (int) $e->imp, 'comp' => (int) $e->comp, 'skp' => (int) $e->skp, 'all_imp' => 0, 'all_comp' => 0, 'all_skp' => 0];
        }
        $q = DB::table('app_events')->where('type', 'error')->where('created_at', '>=', $from);
        AudiencePlatform::scopeEvents($q, $f, 'app_events', 'install_id');
        $errors = $q->selectRaw('coalesce(json_value(props, \'$.code\'), \'sin código\') code, count(*) n, max(created_at) last')
            ->groupBy('code')->orderByDesc('n')->limit(10)->get();

        return [
            'from' => $fromD, 'to' => $todayD,
            'active' => count($active), 'viewers' => count($cur), 'viewers_prev' => count($prev),
            'secs' => (int) $tot->secs, 'psecs' => (int) $tot->psecs, 'plays' => (int) $tot->plays, 'pplays' => (int) $tot->pplays,
            'sessions' => (int) $ses->cur, 'psessions' => (int) $ses->prev,
            'series' => $series, 'hours' => array_values($hours),
            'platforms' => $platforms, 'os' => $os,
            'countries' => $top($countries, 15), 'country_users' => count($usersWithCountry), 'cities' => $top($cities, 15),
            'models' => $models, 'versions' => array_values($versions), 'old' => $old,
            'titles' => $titles->map(fn ($r) => (array) $r)->all(), 'kinds' => $kinds->map(fn ($r) => (array) $r)->all(),
            'searches' => $searches->map(fn ($r) => (array) $r)->all(),
            'ads' => $ads, 'errors' => $errors->map(fn ($r) => (array) $r)->all(),
            'locales' => $locales, 'screens' => $screens,
            'has_installs' => $installs->isNotEmpty(),
        ];
    }
}
