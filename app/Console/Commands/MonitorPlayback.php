<?php

namespace App\Console\Commands;

use App\Services\ComxService;
use App\Services\SearchIndex;
use App\Support\YamboAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PDO;

/**
 * Vigila que el reproductor web tenga con que reproducir y avisa a Telegram
 * cuando algo falla dos pasadas seguidas (yambo:monitor-playback, cada 5 min).
 *
 * Comprueba: bases CO-MX legibles y refrescadas, indice de busqueda, addon
 * publico (manifest/catalogo/ficha), generacion de streams (ComxService),
 * pagina del proveedor MovieMaster, sus CDNs desde el VPS y cuantos usuarios
 * reportan desde el navegador que su red bloquea el embed.
 */
class MonitorPlayback extends Command
{
    protected $signature = 'yambo:monitor-playback {--test-alert : Envia un aviso de prueba a Telegram y termina}';

    protected $description = 'Comprueba catalogo, proveedor y reproductor; avisa por Telegram si fallan';

    private const THRESHOLD = 2;

    private const REALERT_SECONDS = 21600;

    private const DB_FILES = [
        'cuevana_peliculas.db' => 'peliculas',
        'cuevana_series.db' => 'series',
        'pelispedia_peliculas.db' => 'peliculas',
        'pelispedia_series.db' => 'series',
        'pelisjuanita_peliculas.db' => 'peliculas',
        'pelisjuanita_series.db' => 'series',
    ];

    public function handle(): int
    {
        if ($this->option('test-alert')) {
            $ok = YamboAlerts::send([
                'kind' => 'error',
                'site' => 'yammbo.tv-reproductor',
                'status' => 'PRUEBA',
                'failures' => 1,
                'extra' => 'Aviso de prueba del monitor del reproductor',
                'what' => 'Prueba de yambo:monitor-playback: los avisos de reproduccion llegan a Telegram.',
                'where' => 'yammbo.tv/app (reproductor web)',
                'why' => 'Prueba manual ejecutada desde el VPS.',
                'impact' => 'Ninguno; es una prueba.',
                'action' => 'Nada.',
            ]);
            $this->line($ok ? 'Aviso de prueba enviado' : 'No se pudo enviar el aviso de prueba');

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $failures = $this->runChecks();
        foreach ($failures as $name => $detail) {
            $this->error($name.': '.$detail);
        }
        if ($failures === []) {
            $this->info('OK: catalogo, proveedor y reproductor responden');
        }

        $this->updateState($failures);

        return $failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string,string> nombre de la comprobacion => detalle del fallo */
    private function runChecks(): array
    {
        $fail = [];

        $dataDir = rtrim((string) config('comx.data_dir'), '/');
        foreach (self::DB_FILES as $file => $table) {
            $path = $dataDir.'/'.$file;
            if (! is_file($path) || ! is_readable($path)) {
                $fail['db_'.$file] = 'no existe o no se puede leer';
                continue;
            }
            try {
                $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $count = (int) $pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
                if ($count <= 0) {
                    $fail['db_'.$file] = 'tabla '.$table.' vacia';
                }
            } catch (\Throwable $e) {
                $fail['db_'.$file] = 'SQLite ilegible: '.$e->getMessage();
            }
        }

        $marker = json_decode((string) @file_get_contents(storage_path('app/comx-refresh.json')), true);
        $last = is_array($marker) ? strtotime((string) ($marker['last_success'] ?? '')) : false;
        $maxAge = max(1, (int) config('yammbo.monitor.refresh_max_hours', 48)) * 3600;
        if (! $last || time() - $last > $maxAge) {
            $fail['refresco_bases'] = $last
                ? 'ultimo refresco hace '.round((time() - $last) / 3600, 1).' h'
                : 'sin marcador de refresco correcto';
        }

        try {
            if (! (new SearchIndex())->isReady()) {
                $fail['indice_busqueda'] = 'indice no listo';
            }
        } catch (\Throwable $e) {
            $fail['indice_busqueda'] = 'error leyendo el indice: '.$e->getMessage();
        }

        $base = rtrim((string) config('yammbo.monitor.base_url'), '/');

        try {
            $extras = $this->fetchJson($base.'/extras/manifest.json');
            if (($extras['id'] ?? null) !== 'com.yammbo.extras') {
                $fail['extras_manifest'] = 'manifest de extras invalido';
            }
        } catch (\Throwable $e) {
            $fail['extras_manifest'] = 'fallo: '.$e->getMessage();
        }

        try {
            $yt = $this->fetchJson($base.'/extras/catalog/movie/extra-yt-movies.json');
            if (count((array) ($yt['metas'] ?? [])) === 0) {
                $fail['extras_youtube'] = 'catalogo YouTube vacio';
            }
        } catch (\Throwable $e) {
            $fail['extras_youtube'] = 'fallo: '.$e->getMessage();
        }

        try {
            $arc = $this->fetchJson($base.'/extras/catalog/movie/extra-archive.json');
            if (count((array) ($arc['metas'] ?? [])) === 0) {
                $fail['extras_archive'] = 'catalogo Archive.org vacio';
            }
        } catch (\Throwable $e) {
            $fail['extras_archive'] = 'fallo: '.$e->getMessage();
        }

        try {
            $ex = $this->fetchJson($base.'/extras/stream/movie/comx:550.json', 40);
            if (count((array) ($ex['streams'] ?? [])) === 0) {
                $fail['extras_proveedores'] = 'fuentes alternativas sin streams';
            }
        } catch (\Throwable $e) {
            $fail['extras_proveedores'] = 'fallo: '.$e->getMessage();
        }

        try {
            $manifest = $this->fetchJson($base.'/manifest.json');
            $resources = is_array($manifest['resources'] ?? null) ? $manifest['resources'] : [];
            if (count((array) ($manifest['catalogs'] ?? [])) === 0 || ! in_array('catalog', $resources, true) || ! in_array('meta', $resources, true)) {
                $fail['manifest'] = 'sin catalogos o recursos catalog/meta';
            }
        } catch (\Throwable $e) {
            $fail['manifest'] = 'fallo: '.$e->getMessage();
        }

        try {
            $catalog = $this->fetchJson($base.'/catalog/movie/comx-popular-movies.json');
            $metas = is_array($catalog['metas'] ?? null) ? $catalog['metas'] : [];
            $first = is_array($metas[0] ?? null) ? $metas[0] : null;
            if ($metas === [] || ! $first || ! is_string($first['id'] ?? null) || ! str_starts_with($first['id'], 'comx:')) {
                $fail['catalogo'] = 'catalogo popular vacio o invalido';
            }
        } catch (\Throwable $e) {
            $fail['catalogo'] = 'fallo: '.$e->getMessage();
        }

        try {
            $meta = $this->fetchJson($base.'/meta/movie/comx:550.json');
            $m = is_array($meta['meta'] ?? null) ? $meta['meta'] : [];
            if (($m['id'] ?? null) !== 'comx:550' || empty($m['name'])) {
                $fail['ficha_pelicula'] = 'ficha de pelicula vacia o invalida';
            }
        } catch (\Throwable $e) {
            $fail['ficha_pelicula'] = 'fallo: '.$e->getMessage();
        }

        try {
            $meta = $this->fetchJson($base.'/meta/series/comx:1396.json');
            $m = is_array($meta['meta'] ?? null) ? $meta['meta'] : [];
            if (empty($m['name']) || count((array) ($m['videos'] ?? [])) === 0) {
                $fail['ficha_serie'] = 'ficha de serie sin videos';
            }
        } catch (\Throwable $e) {
            $fail['ficha_serie'] = 'fallo: '.$e->getMessage();
        }

        try {
            $comx = app(ComxService::class);
            $cases = [
                ['movie', 'comx:550', 'https://api.moviemaster.lat/e/movie/550?autoplay=1'],
                ['series', 'comx:1396:1:1', 'https://api.moviemaster.lat/e/tv/1396/1/1?autoplay=1'],
            ];
            foreach ($cases as [$type, $id, $expected]) {
                $streams = $comx->streams($type, $id);
                $first = is_array($streams[0] ?? null) ? $streams[0] : null;
                if (! $first || ($first['url'] ?? null) !== $expected || (($first['behaviorHints']['yammboEmbed'] ?? false) !== true)) {
                    throw new \RuntimeException('stream inesperado para '.$id);
                }
            }
        } catch (\Throwable $e) {
            $fail['streams_comx'] = $e->getMessage();
        }

        try {
            $res = Http::timeout(15)->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Referer' => 'https://yammbo.tv/',
                'Accept' => 'text/html,application/xhtml+xml',
                'Accept-Language' => 'es-MX,es;q=0.9',
            ])->get((string) config('yammbo.monitor.embed_url'));
            if ($res->status() !== 200 || ! str_contains($res->body(), 'Reproductor')) {
                $fail['proveedor_embed'] = 'HTTP '.$res->status().' o pagina sin reproductor';
            }
        } catch (\Throwable $e) {
            $fail['proveedor_embed'] = 'no responde: '.get_class($e);
        }

        $cdns = array_values(array_filter((array) config('yammbo.monitor.cdns', []), 'is_string'));
        if ($cdns !== []) {
            $up = 0;
            $down = [];
            foreach ($cdns as $url) {
                $host = (string) parse_url($url, PHP_URL_HOST);
                try {
                    $res = Http::timeout(8)->connectTimeout(5)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get($url);
                    if ($res->status() > 0) {
                        $up++;
                    } else {
                        $down[] = $host;
                    }
                } catch (\Throwable) {
                    $down[] = $host;
                }
            }
            if ($up === 0) {
                $fail['cdn_proveedor'] = 'ningun CDN responde desde el VPS: '.implode(', ', $down);
            }
        }

        try {
            $window = max(5, (int) config('yammbo.monitor.block_window_minutes', 30));
            $threshold = max(1, (int) config('yammbo.monitor.block_min_installs', 3));
            $blocked = (int) DB::table('app_events')
                ->where('type', 'error')
                ->where('created_at', '>=', now()->subMinutes($window))
                ->where('props', 'like', '%"code":"embed_blocked"%')
                ->distinct()
                ->count('install_id');
            if ($blocked >= $threshold) {
                $fail['red_bloqueada_clientes'] = $blocked.' instalaciones reportaron la red bloqueando el embed en '.$window.' min';
            }
        } catch (\Throwable $e) {
            Log::warning('[playback-monitor] no se pudo consultar app_events: '.$e->getMessage());
        }

        return $fail;
    }

    /** @return array<string,mixed> */
    private function fetchJson(string $url, int $timeout = 20): array
    {
        $res = Http::timeout($timeout)->acceptJson()->withHeaders(['Cache-Control' => 'no-cache'])->get($url);
        if ($res->status() !== 200) {
            throw new \RuntimeException('HTTP '.$res->status());
        }
        $json = $res->json();
        if (! is_array($json)) {
            throw new \RuntimeException('respuesta no JSON');
        }

        return $json;
    }

    /** @param array<string,string> $failures */
    private function updateState(array $failures): void
    {
        $path = storage_path('app/playback-monitor.json');
        $state = [];
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                $state = $decoded;
            }
        }

        $prev = is_array($state['failures'] ?? null) ? $state['failures'] : [];
        $counts = [];
        foreach ($failures as $name => $detail) {
            $counts[$name] = ((int) ($prev[$name] ?? 0)) + 1;
            if ($counts[$name] === 1) {
                Log::warning('[playback-monitor] fallo '.$name.': '.$detail);
            }
        }
        $ready = array_filter($counts, static fn (int $c): bool => $c >= self::THRESHOLD);
        $now = time();

        $state['last_run'] = now()->toIso8601String();
        $state['failures'] = $counts;
        $state['last_details'] = $failures;

        if ($failures === []) {
            if (! empty($state['alerted_at'])) {
                Log::info('[playback-monitor] recuperado: todas las comprobaciones pasan');
            }
            $state['last_ok'] = now()->toIso8601String();
            $state['alerted_at'] = 0;
            $state['alerted_names'] = [];
        } elseif ($ready !== []) {
            $readyNames = array_keys($ready);
            $alertedNames = array_values(array_filter((array) ($state['alerted_names'] ?? []), 'is_string'));
            $newNames = array_values(array_diff($readyNames, $alertedNames));
            $lastAlert = (int) ($state['alerted_at'] ?? 0);
            if ($newNames !== [] || $now - $lastAlert >= self::REALERT_SECONDS) {
                $payload = $this->alertPayload($ready, $readyNames, $failures);
                if (YamboAlerts::send($payload)) {
                    $state['alerted_at'] = $now;
                    $state['alerted_names'] = $readyNames;
                    Log::warning('[playback-monitor] aviso enviado: '.implode(', ', $readyNames));
                }
            }
        }

        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        @file_put_contents($path, (string) $json, LOCK_EX);
    }

    /**
     * @param  array<string,int>  $ready
     * @param  list<string>  $readyNames
     * @param  array<string,string>  $failures
     * @return array<string,mixed>
     */
    private function alertPayload(array $ready, array $readyNames, array $failures): array
    {
        $lines = [];
        foreach ($ready as $name => $count) {
            $lines[] = $name.' x'.$count.': '.($failures[$name] ?? 'fallo');
        }
        $what = 'Monitor del reproductor: '.implode('; ', array_slice($lines, 0, 6));
        if (count($lines) > 6) {
            $what .= ' (+'.(count($lines) - 6).' mas)';
        }

        return [
            'kind' => 'error',
            'site' => 'yammbo.tv-reproductor',
            'status' => 'FALLO',
            'failures' => max($ready),
            'extra' => 'Reproductor/catalogo con problemas: '.implode(', ', $readyNames),
            'what' => $what,
            'where' => 'yammbo.tv/app (reproductor web)',
            'why' => 'Alguna comprobacion del catalogo, del proveedor MovieMaster o del reproductor fallo dos pasadas seguidas (cada 5 min).',
            'impact' => 'Los usuarios pueden ver el reproductor vacio o sin reproducir.',
            'action' => 'Ejecutar php artisan yambo:monitor-playback y revisar logs/estado del proveedor.',
            'detail' => (string) json_encode($failures, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }
}
