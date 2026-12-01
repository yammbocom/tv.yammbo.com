<?php

namespace App\Support;

use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobaciones de salud para /panel/health. Solo lee cosas que existen de
 * verdad en este código y todo es barato (sin red; tail del log con fseek).
 * Cada comprobación: tone (ok|warn|bad|'' neutra), title, detail, at (Carbon|null), link.
 */
class PanelHealth
{
    public static function all(): array
    {
        $log = PanelLogTail::read(storage_path('logs/laravel.log'), 2097152);

        $checks = [
            self::scheduler(),
            self::webhook(),
            self::laravelLog($log),
            self::mail($log),
            self::addons($log),
            self::appVersion('Versión publicada: app móvil', storage_path('app/mobile-version.json')),
            self::appVersion('Versión publicada: app de TV', storage_path('app/tv-version.json')),
        ];
        if ($failed = self::failedJobs()) {
            $checks[] = $failed;
        }
        $checks[] = self::disk();
        $checks[] = self::runtime();

        return ['checks' => $checks, 'recent' => self::recentErrors($log)];
    }

    /**
     * El programador (cron -> schedule:run) no deja marca de última ejecución: ni caché,
     * ni log, ni fichero. La única evidencia es indirecta: suscripciones vencidas que la
     * tarea horaria subscriptions:cancel-expired ya habría debido cancelar.
     */
    private static function scheduler(): array
    {
        $stale = Subscription::whereIn('status', ['active', 'trialing'])
            ->whereNotNull('ends_at')
            ->where('ends_at', '<', now()->subHours(3))
            ->count();

        if ($stale > 0) {
            return self::check('bad', 'Programador de tareas (cron)',
                "Hay {$stale} suscripciones vencidas hace más de 3 h sin cancelar: la tarea horaria no parece estar corriendo.", null);
        }

        return self::check('', 'Programador de tareas (cron)',
            'No deja marca de última ejecución. Indicio indirecto: ninguna suscripción vencida hace más de 3 h sigue sin cancelar (no prueba que el cron corra).', null);
    }

    private static function webhook(): array
    {
        $w = PanelWebhook::status();
        $detail = $w['text'].'. '.($w['last_at']
            ? 'Último evento LIVE: '.$w['last_type'].'.'
            : 'Sin eventos LIVE todavía.')
            ." Rechazos {$w['days']} d: {$w['rejected']} ({$w['rejected_live']} LIVE). Pagos sin activar: {$w['errors']}.";

        return self::check($w['tone'], 'Webhook de Stripe', $detail, $w['last_at'], route('panel.revenue.index'), 'Ver en Ingresos');
    }

    private static function laravelLog(array $log): array
    {
        $today = now()->format('Y-m-d');
        $yesterday = now()->subDay()->format('Y-m-d');
        $n = ['today' => 0, 'yesterday' => 0, 'critical' => 0];
        $last = null;
        foreach ($log['entries'] as $e) {
            if (! in_array($e['level'], ['ERROR', 'CRITICAL'], true)) {
                continue;
            }
            $d = $e['at']->format('Y-m-d');
            if ($d === $today) {
                $n['today']++;
            } elseif ($d === $yesterday) {
                $n['yesterday']++;
            } else {
                continue;
            }
            if ($e['level'] === 'CRITICAL') {
                $n['critical']++;
            }
            $last = $e['at'];
        }

        $tone = match (true) {
            $n['critical'] > 0 || $n['today'] >= 20 => 'bad',
            $n['today'] + $n['yesterday'] > 0 => 'warn',
            default => 'ok',
        };
        $detail = "Hoy: {$n['today']} · ayer: {$n['yesterday']} (ERROR y CRITICAL en laravel.log)"
            .($n['critical'] ? " · {$n['critical']} críticos" : '')
            .($log['complete'] ? '' : '. Solo se leyeron los últimos 2 MB del log.');

        return self::check($tone, 'Errores en laravel.log', $detail, $last);
    }

    private static function mail(array $log): array
    {
        $since = now()->subDays(7);
        $n = 0;
        $last = null;
        foreach ($log['entries'] as $e) {
            if ($e['level'] === 'ERROR' && str_starts_with($e['message'], 'YamboMail fallo') && $e['at']->gte($since)) {
                $n++;
                $last = $e['at'];
            }
        }
        $note = 'Solo cuenta los fallos que registra YamboMail (nivel error); los avisos de otros envíos (nivel warning) no se guardan con LOG_LEVEL=error.';

        return self::check($n > 0 ? 'warn' : 'ok', 'Correos',
            ($n > 0 ? "{$n} ".($n === 1 ? 'fallo' : 'fallos').' de envío en 7 días. ' : 'Sin fallos de envío registrados en 7 días. ').$note, $last);
    }

    /** Catálogo de complementos: la única señal es el error que escribe AddonCatalogController. */
    private static function addons(array $log): array
    {
        $entries = (array) config('yammbo_addons.addons', []);
        $total = count($entries);
        $withCopy = 0;
        foreach ($entries as $entry) {
            if (Cache::has('yambo:addon-manifest:'.$entry['slug'].':lkg')) {
                $withCopy++;
            }
        }

        $since = now()->subDays(7);
        $n = 0;
        $slugs = [];
        $last = null;
        foreach ($log['entries'] as $e) {
            if ($e['level'] === 'ERROR' && str_starts_with($e['message'], '[addon-catalog] complemento fuera del catálogo') && $e['at']->gte($since)) {
                $n++;
                $last = $e['at'];
                if (preg_match('/"slug":"([a-z0-9\-_]+)"/i', $e['message'], $m)) {
                    $slugs[$m[1]] = true;
                }
            }
        }

        $detail = "{$total} complementos configurados, {$withCopy} con última copia buena en caché. "
            .($n > 0
                ? "{$n} caídas en 7 días (".implode(', ', array_keys($slugs)).') que lo dejaron fuera del catálogo.'
                : 'Ninguno se ha caído del catálogo en 7 días.');

        return self::check($n > 0 ? 'warn' : 'ok', 'Catálogo de complementos', $detail, $last);
    }

    private static function appVersion(string $title, string $path): array
    {
        if (! is_file($path)) {
            return self::check('bad', $title, 'No existe el fichero de versión.', null);
        }
        $j = json_decode((string) file_get_contents($path), true);
        $at = Carbon::createFromTimestamp(filemtime($path), config('app.timezone'));
        if (! is_array($j) || empty($j['version_name'])) {
            return self::check('bad', $title, 'El fichero de versión no se puede leer o está incompleto.', $at);
        }

        $detail = 'Versión '.PanelLogTail::clean((string) $j['version_name'], 40)
            .(isset($j['build']) ? ' (build '.(int) $j['build'].')' : '')
            .(! empty($j['mandatory']) ? ' · obligatoria' : '')
            .'. Fecha = última modificación del fichero.';

        return self::check('ok', $title, $detail, $at);
    }

    private static function failedJobs(): ?array
    {
        try {
            if (! Schema::hasTable('failed_jobs')) {
                return null;
            }
            $n = \DB::table('failed_jobs')->where('failed_at', '>=', now()->subDays(7))->count();
        } catch (\Throwable) {
            return null;
        }

        return self::check($n > 0 ? 'warn' : 'ok', 'Trabajos fallidos', $n > 0 ? "{$n} en 7 días." : 'Ninguno en 7 días.', null);
    }

    private static function disk(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if (! $free || ! $total) {
            return self::check('warn', 'Disco (storage)', 'No se pudo medir el espacio libre.', null);
        }
        $pct = $free / $total * 100;
        $gb = fn ($b) => number_format($b / 1073741824, 1, ',', '.');

        return self::check($pct < 5 ? 'bad' : ($pct < 15 ? 'warn' : 'ok'), 'Disco (storage)',
            $gb($free).' GB libres de '.$gb($total).' GB ('.number_format($pct, 0).' %).', null);
    }

    private static function runtime(): array
    {
        return self::check('', 'Versiones', 'PHP '.PHP_VERSION.' · Laravel '.app()->version().' · entorno '.config('app.env').'.', null);
    }

    /** Últimos 5 errores de hoy y ayer, sin contexto ni stacktrace. */
    private static function recentErrors(array $log): array
    {
        $dates = [now()->format('Y-m-d'), now()->subDay()->format('Y-m-d')];
        $rows = array_values(array_filter($log['entries'], fn ($e) => in_array($e['level'], ['ERROR', 'CRITICAL'], true) && in_array($e['at']->format('Y-m-d'), $dates, true)));
        $rows = array_slice(array_reverse($rows), 0, 5);

        return array_map(fn ($e) => ['at' => $e['at'], 'level' => $e['level'], 'message' => PanelLogTail::clean($e['message'])], $rows);
    }

    private static function check(string $tone, string $title, string $detail, ?Carbon $at, ?string $link = null, ?string $linkText = null): array
    {
        return compact('tone', 'title', 'detail', 'at', 'link') + ['link_text' => $linkText];
    }
}
