<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PDO;

/**
 * Refresca las bases SQLite de CO-MX desde el repo publico.
 *
 * Descarga a un directorio temporal, valida integridad y contenido, y solo si
 * todo esta bien sustituye los ficheros en uso (con copia de seguridad). Si no
 * cambio nada, no toca las bases ni reinstala el indice de busqueda.
 */
class RefreshComx extends Command
{
    protected $signature = 'yambo:refresh-comx';

    protected $description = 'Actualiza las bases SQLite de CO-MX desde el repo y reindexa si cambiaron';

    private const FILES = [
        'cuevana_peliculas.db' => 'peliculas',
        'cuevana_series.db' => 'series',
        'pelispedia_peliculas.db' => 'peliculas',
        'pelispedia_series.db' => 'series',
        'pelisjuanita_peliculas.db' => 'peliculas',
        'pelisjuanita_series.db' => 'series',
    ];

    private const KEEP_BACKUPS = 2;

    public function handle(): int
    {
        $dataDir = rtrim((string) config('comx.data_dir'), '/');
        $base = rtrim((string) config('comx.refresh_base'), '/');
        if (! is_dir($dataDir) || ! is_writable($dataDir)) {
            $this->error('data_dir no existe o no es escribible: '.$dataDir);

            return self::FAILURE;
        }

        $tmp = $dataDir.'/.refresh-'.getmypid();
        try {
            if (! @mkdir($tmp, 0775, true) && ! is_dir($tmp)) {
                throw new \RuntimeException('no se pudo crear '.$tmp);
            }

            $changed = [];
            foreach (self::FILES as $file => $table) {
                $dest = $tmp.'/'.$file;
                $res = Http::timeout(300)->withOptions(['sink' => $dest])->get($base.'/'.$file);
                if (! $res->successful() || ! is_file($dest) || filesize($dest) < 100000) {
                    throw new \RuntimeException('descarga fallida: '.$file.' (HTTP '.$res->status().')');
                }
                if (! $this->sqliteOk($dest, $table)) {
                    throw new \RuntimeException('SQLite invalido o vacio: '.$file);
                }
                $live = $dataDir.'/'.$file;
                if (! is_file($live) || sha1_file($dest) !== sha1_file($live)) {
                    $changed[] = $file;
                }
            }

            if ($changed === []) {
                $this->removeDir($tmp);
                $this->writeMarker([]);
                Log::info('[comx-refresh] sin cambios');
                $this->info('Sin cambios');

                return self::SUCCESS;
            }

            $backup = $dataDir.'/backup-'.date('Ymd-His');
            if (! @mkdir($backup, 0775, true) && ! is_dir($backup)) {
                throw new \RuntimeException('no se pudo crear la copia '.$backup);
            }
            foreach (array_keys(self::FILES) as $file) {
                $live = $dataDir.'/'.$file;
                if (is_file($live) && ! @rename($live, $backup.'/'.$file)) {
                    throw new \RuntimeException('no se pudo apartar '.$file);
                }
                if (! @rename($tmp.'/'.$file, $live)) {
                    throw new \RuntimeException('no se pudo colocar '.$file);
                }
            }
            $this->removeDir($tmp);
            $this->pruneBackups($dataDir);
            $this->writeMarker($changed);

            Log::info('[comx-refresh] actualizadas: '.implode(', ', $changed));
            $this->info('Actualizadas: '.implode(', ', $changed));

            $code = $this->call('yambo:search-index');
            if ($code !== self::SUCCESS) {
                Log::warning('[comx-refresh] yambo:search-index devolvio '.$code);
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[comx-refresh] fallo: '.$e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $this->removeDir($tmp);
        }
    }

    private function sqliteOk(string $path, string $table): bool
    {
        try {
            $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            if ($pdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                return false;
            }

            return (int) $pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function writeMarker(array $changed): void
    {
        $marker = storage_path('app/comx-refresh.json');
        $payload = json_encode([
            'last_success' => now()->toIso8601String(),
            'changed' => $changed,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        @file_put_contents($marker, (string) $payload, LOCK_EX);
    }

    private function pruneBackups(string $dataDir): void
    {
        $dirs = glob($dataDir.'/backup-*', GLOB_ONLYDIR) ?: [];
        $dirs = array_values(array_filter(
            $dirs,
            static fn (string $d): bool => (bool) preg_match('#/backup-\d{8}-\d{6}$#', $d)
        ));
        sort($dirs);
        while (count($dirs) > self::KEEP_BACKUPS) {
            $old = array_shift($dirs);
            if (is_string($old)) {
                $this->removeDir($old);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir) || is_link($dir)) {
            return;
        }
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                if ($item->isDir() && ! $item->isLink()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
            @rmdir($dir);
        } catch (\Throwable) {
            // Limpieza best-effort: no debe tumbar el refresco.
        }
    }
}
