<?php

namespace App\Console\Commands;

use App\Services\ComxService;
use App\Services\SearchIndex;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Construye (y refresca) el índice de búsqueda del addon CO-MX: para cada id del
 * repo pide a TMDB todos sus nombres (es-MX, original, traducciones, alternativos)
 * y su reparto principal, y los guarda en SearchIndex. Solo pide lo que falta o
 * lo que tiene más de --refresh-days días, así que la pasada diaria es corta.
 */
class BuildSearchIndex extends Command
{
    protected $signature = 'yambo:search-index
        {--refresh-days=90 : Vuelve a pedir a TMDB lo indexado hace más de N días}
        {--max=0 : Máximo de títulos a pedir a TMDB (0 = todos)}
        {--only=* : Solo estos ids, p. ej. "movie:238" o "series:1396"}
        {--index= : Ruta de otro fichero de índice (pruebas; no toca el de producción)}';

    protected $description = 'Construye el índice de búsqueda del addon CO-MX con los datos de TMDB';

    private const BATCH = 20;
    // TMDB admite ~50 req/s por IP; con 35 queda margen para la ficha y la búsqueda en vivo.
    private const MAX_PER_SECOND = 35;
    private const BASE = 'https://api.themoviedb.org/3';
    private const CAST_LIMIT = 15;

    public function handle(ComxService $comx): int
    {
        $customPath = $this->option('index') ?: null;
        $index = new SearchIndex($customPath);

        $refreshBefore = time() - max(0, (int) $this->option('refresh-days')) * 86400;
        $max = max(0, (int) $this->option('max'));
        $only = array_filter((array) $this->option('only'));
        $partial = $max > 0 || $only !== [];

        $started = microtime(true);
        $titles = [];
        $pending = [];
        $stale = [];
        $known = [];
        foreach (['movie', 'series'] as $kind) {
            $titles[$kind] = $comx->repoTitles($kind);
            $fetched = $index->fetchedAt($kind);
            $known[$kind] = $fetched;
            foreach ($titles[$kind] as $id => $_) {
                $id = (int) $id;
                if ($only !== [] && ! in_array("{$kind}:{$id}", $only, true)) {
                    continue;
                }
                if (! isset($fetched[$id])) {
                    $pending[] = [$kind, $id];
                } elseif ($fetched[$id] < $refreshBefore) {
                    $stale[] = [$kind, $id, $fetched[$id]];
                }
            }
            $this->line(sprintf('  %s: %d en el repo, %d ya indexados', $kind, count($titles[$kind]), count($fetched)));
        }
        // Los nuevos primero; luego los caducados, el más antiguo antes.
        usort($stale, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
        foreach ($stale as [$kind, $id]) {
            $pending[] = [$kind, $id];
        }
        if ($max > 0) {
            $pending = array_slice($pending, 0, $max);
        }

        $stats = ['requested' => 0, 'ok' => 0, 'not_found' => 0, 'errors' => 0];
        $total = count($pending);
        $this->info("Pendientes: {$total}");

        $nextReport = 500;
        foreach (array_chunk($pending, self::BATCH) as $batch) {
            $batchStart = microtime(true);
            $responses = $this->fetchBatch($batch);

            foreach ($batch as [$kind, $id]) {
                $stats['requested']++;
                $res = $responses["{$kind}:{$id}"] ?? null;
                try {
                    if ($res instanceof Response && $res->successful()) {
                        $this->store($index, $kind, $id, $titles[$kind][(string) $id] ?? [], $res->json() ?? []);
                        $stats['ok']++;
                    } elseif ($res instanceof Response && $res->status() === 404) {
                        // TMDB no lo conoce: se indexa con los títulos del repo (sin reparto).
                        $this->store($index, $kind, $id, $titles[$kind][(string) $id] ?? [], null);
                        $stats['not_found']++;
                    } else {
                        // Sin la URL ni el mensaje: llevan la clave de TMDB. Se reintenta en la próxima pasada.
                        $stats['errors']++;
                        // Un título nuevo entra ya con los nombres del repo (fetched_at 0 = el
                        // primero en reintentarse): con el índice activo la búsqueda ya no mira
                        // el repo, y si no quedaría invisible hasta la próxima pasada.
                        if (! isset($known[$kind][$id])) {
                            $index->upsertItem($kind, $id, array_map(static fn ($t): array => [$t, 1.0], $titles[$kind][(string) $id] ?? []), [], 0, 0.0, null, 0);
                        }
                    }
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    $this->line("  error   {$kind} {$id}: " . get_class($e));
                }
            }

            if ($stats['requested'] >= $nextReport) {
                $this->line(sprintf('  %d/%d (ok %d, 404 %d, errores %d)', $stats['requested'], $total, $stats['ok'], $stats['not_found'], $stats['errors']));
                $nextReport += 500;
            }

            // Ritmo máximo: un lote de 20 tarda al menos 20/35 s.
            $wait = count($batch) / self::MAX_PER_SECOND - (microtime(true) - $batchStart);
            if ($wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
        }

        // Lo que ya no está en el repo sale del índice (solo en pasadas completas:
        // con --only/--max la lista de pendientes no representa el repo).
        if (! $partial) {
            foreach (['movie', 'series'] as $kind) {
                $removed = $index->removeMissing($kind, array_keys($titles[$kind]));
                if ($removed > 0) {
                    $this->line("  {$kind}: {$removed} fuera del repo, quitados del índice");
                }
            }
        }

        $index->rebuildVocab();
        // Con un índice de pruebas no se invalida la caché de búsqueda de producción.
        if ($customPath === null) {
            Cache::put('comx:search:index-version', time());
        }

        $this->info(sprintf(
            'Pedidos: %d | ok: %d | 404: %d | errores: %d | %.1f s',
            $stats['requested'], $stats['ok'], $stats['not_found'], $stats['errors'], microtime(true) - $started
        ));

        return self::SUCCESS;
    }

    /**
     * Pide un lote a TMDB en paralelo. Los que fallan por límite (429), por error
     * del servidor o de conexión se reintentan una vez, esperando lo que pida
     * Retry-After.
     *
     * @param  list<array{0:string,1:int}>  $batch
     * @return array<string,mixed> "kind:id" => Response (o excepción si no hubo respuesta)
     */
    private function fetchBatch(array $batch): array
    {
        $responses = $this->pool($batch);

        $retry = [];
        $wait = 1;
        foreach ($batch as [$kind, $id]) {
            $res = $responses["{$kind}:{$id}"] ?? null;
            if (! $res instanceof Response) {
                $retry[] = [$kind, $id];
            } elseif ($res->status() === 429 || $res->serverError()) {
                $retry[] = [$kind, $id];
                $wait = max($wait, min(10, (int) $res->header('Retry-After')));
            }
        }

        if ($retry !== []) {
            sleep($wait);
            foreach ($this->pool($retry) as $key => $res) {
                $responses[$key] = $res;
            }
        }

        return $responses;
    }

    /** @param list<array{0:string,1:int}> $batch */
    private function pool(array $batch): array
    {
        return Http::pool(fn ($pool) => array_map(function (array $item) use ($pool) {
            [$kind, $id] = $item;
            $media = $kind === 'series' ? 'tv' : 'movie';
            $credits = $kind === 'series' ? 'aggregate_credits' : 'credits';

            return $pool->as("{$kind}:{$id}")
                ->timeout(15)
                ->get(self::BASE . "/{$media}/{$id}", [
                    'api_key' => config('services.tmdb.key'),
                    'language' => 'es-MX',
                    'append_to_response' => "alternative_titles,translations,{$credits}",
                ]);
        }, $batch), self::BATCH);
    }

    /**
     * Convierte la ficha de TMDB en nombres con peso y reparto, y la indexa.
     * `$data` null = TMDB no tiene el id: solo los títulos del repo.
     *
     * @param  list<string>  $repoTitles
     */
    private function store(SearchIndex $index, string $kind, int $id, array $repoTitles, ?array $data): void
    {
        $names = [];
        foreach ($repoTitles as $title) {
            $names[] = [$title, 1.0];
        }
        $cast = [];
        $votes = 0;
        $popularity = 0.0;
        $year = null;

        if ($data !== null) {
            $isTv = $kind === 'series';
            foreach ([($isTv ? 'name' : 'title') => 1.0, ($isTv ? 'original_name' : 'original_title') => 0.95] as $field => $weight) {
                if (! empty($data[$field])) {
                    $names[] = [(string) $data[$field], $weight];
                }
            }

            foreach ($data['translations']['translations'] ?? [] as $tr) {
                $name = (string) ($tr['data'][$isTv ? 'name' : 'title'] ?? '');
                if ($name === '') {
                    continue;
                }
                $lang = $tr['iso_639_1'] ?? '';
                $names[] = [$name, $lang === 'en' ? 0.9 : ($lang === 'es' ? 0.95 : 0.8)];
            }

            $alternatives = $isTv ? ($data['alternative_titles']['results'] ?? []) : ($data['alternative_titles']['titles'] ?? []);
            foreach ($alternatives as $alt) {
                if (! empty($alt['title'])) {
                    $names[] = [(string) $alt['title'], 0.75];
                }
            }

            // Reparto principal por orden de aparición; director/creador al final (ord 50).
            $credits = $isTv ? ($data['aggregate_credits'] ?? []) : ($data['credits'] ?? []);
            $actors = array_filter($credits['cast'] ?? [], 'is_array');
            usort($actors, static fn (array $a, array $b): int => ($a['order'] ?? 999) <=> ($b['order'] ?? 999));
            foreach (array_slice($actors, 0, self::CAST_LIMIT) as $actor) {
                if (isset($actor['id'], $actor['name'])) {
                    $cast[] = [(int) $actor['id'], (string) $actor['name'], (float) ($actor['popularity'] ?? 0), (int) ($actor['order'] ?? 0)];
                }
            }
            $directors = $isTv
                ? ($data['created_by'] ?? [])
                : array_filter($credits['crew'] ?? [], static fn ($c): bool => is_array($c) && ($c['job'] ?? '') === 'Director');
            foreach ($directors as $person) {
                if (isset($person['id'], $person['name'])) {
                    $cast[] = [(int) $person['id'], (string) $person['name'], (float) ($person['popularity'] ?? 0), 50];
                }
            }

            $votes = (int) ($data['vote_count'] ?? 0);
            $popularity = (float) ($data['popularity'] ?? 0);
            $date = (string) ($data[$isTv ? 'first_air_date' : 'release_date'] ?? '');
            $year = preg_match('/^(\d{4})/', $date, $m) ? (int) $m[1] : null;
        }

        $index->upsertItem($kind, $id, $names, $cast, $votes, $popularity, $year);
    }
}
