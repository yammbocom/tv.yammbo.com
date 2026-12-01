<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Lectura barata del final de un log de Laravel/Monolog para el panel.
 * Solo lee los últimos bytes (fseek): los logs pueden pesar cientos de MB.
 */
class PanelLogTail
{
    /**
     * Entradas "[fecha] entorno.NIVEL: mensaje" del final del fichero.
     *
     * @return array{entries: list<array{at: Carbon, level: string, message: string, raw: string}>, complete: bool}
     *         complete=false si el fichero era más grande que $maxBytes (solo se vio el final).
     */
    public static function read(string $path, int $maxBytes = 2097152): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return ['entries' => [], 'complete' => true];
        }

        $size = filesize($path);
        $fh = fopen($path, 'rb');
        if ($fh === false || $size === 0) {
            return ['entries' => [], 'complete' => true];
        }

        $complete = $size <= $maxBytes;
        if (! $complete) {
            fseek($fh, -$maxBytes, SEEK_END);
        }
        $chunk = (string) stream_get_contents($fh);
        fclose($fh);

        $entries = [];
        // Solo líneas que abren una entrada; las de stacktrace se descartan (y la primera, si quedó cortada).
        foreach (preg_split('/\R/', $chunk) ?: [] as $line) {
            if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})[^\]]*\] \w+\.([A-Z]+): (.*)$/s', $line, $m)) {
                continue;
            }
            $entries[] = [
                'at' => Carbon::parse($m[1], 'UTC')->setTimezone(config('app.timezone')),
                'level' => $m[2],
                'message' => $m[3],
                'raw' => $m[3],
            ];
        }

        return ['entries' => $entries, 'complete' => $complete];
    }

    /** Mensaje sin contexto JSON ni stacktrace y sin claves, recortado. */
    public static function clean(string $message, int $max = 160): string
    {
        $cut = $message;
        foreach (['{', '[stacktrace]'] as $needle) {
            $pos = strpos($cut, $needle);
            if ($pos !== false) {
                $cut = substr($cut, 0, $pos);
            }
        }
        $cut = trim($cut);
        // Nunca dejar pasar claves o tokens que se hayan colado en un mensaje.
        $cut = preg_replace('/\b(?:sk|rk|pk|whsec)_[A-Za-z0-9_]+/', '[oculto]', $cut) ?? $cut;
        $cut = preg_replace('/\b(Bearer)\s+[A-Za-z0-9._\-]+/i', '$1 [oculto]', $cut) ?? $cut;

        return mb_strlen($cut) > $max ? rtrim(mb_substr($cut, 0, $max - 1)).'…' : $cut;
    }
}
