<?php

namespace App\Support;

/**
 * Plataforma «visible» de una instalacion (panel /panel/audience): la que entiende el dueno,
 * no la cruda de la telemetria (tv|movil|web). Una PWA instalada y una pestana del navegador
 * son ambas platform=web, pero son publicos distintos.
 *
 *   tv           TV (Android TV)
 *   movil        Movil (app Android)
 *   pwa_ios      web + display_mode standalone + os ios|ipados
 *   pwa_android  web + display_mode standalone, resto de sistemas
 *   web          web en el navegador
 */
class AudiencePlatform
{
    public const LABELS = [
        'tv' => 'TV (Android TV)',
        'movil' => 'Móvil (app Android)',
        'pwa_ios' => 'PWA iPhone/iPad',
        'pwa_android' => 'PWA Android/escritorio',
        'web' => 'Navegador',
    ];

    /** Etiquetas cortas (barras y chips del movil); el nombre largo va en title= y en el pie. */
    public const SHORT = [
        'tv' => 'TV',
        'movil' => 'Móvil',
        'web' => 'Navegador',
        'pwa_ios' => 'PWA iPhone',
        'pwa_android' => 'PWA Android',
    ];

    /** Chips del filtro: clave => etiqueta corta. */
    public const FILTERS = ['all' => 'Todas'] + self::SHORT;

    public static function label(?string $key): string
    {
        return self::LABELS[$key ?? ''] ?? 'Sin dato';
    }

    public static function short(?string $key): string
    {
        return self::SHORT[$key ?? ''] ?? 'Sin dato';
    }

    /** Clave visible de una instalacion (objeto o array con platform, display_mode, os). */
    public static function of(object|array $install): string
    {
        $i = (object) $install;
        $platform = (string) ($i->platform ?? '');
        if ($platform === 'tv' || $platform === 'movil') {
            return $platform;
        }
        if (($i->display_mode ?? null) === 'standalone') {
            return in_array($i->os ?? null, ['ios', 'ipados'], true) ? 'pwa_ios' : 'pwa_android';
        }

        return 'web';
    }

    /** Filtro valido o 'all'. */
    public static function filter(mixed $value): string
    {
        return is_string($value) && array_key_exists($value, self::FILTERS) ? $value : 'all';
    }

    /** Acota una consulta sobre app_installs. */
    public static function scopeInstalls($q, string $filter): void
    {
        switch ($filter) {
            case 'tv':
            case 'movil':
                $q->where('platform', $filter);
                break;
            case 'web':
                $q->where('platform', 'web')->where(fn ($w) => $w->whereNull('display_mode')->orWhere('display_mode', '!=', 'standalone'));
                break;
            case 'pwa_ios':
                $q->where('platform', 'web')->where('display_mode', 'standalone')->whereIn('os', ['ios', 'ipados']);
                break;
            case 'pwa_android':
                $q->where('platform', 'web')->where('display_mode', 'standalone')
                    ->where(fn ($w) => $w->whereNull('os')->orWhereNotIn('os', ['ios', 'ipados']));
                break;
        }
    }

    /**
     * Acota una consulta sobre tv_plays (columna device_id) o app_events (install_id):
     * platform directa y, para PWA/navegador, la instalacion que las emitio.
     */
    public static function scopeEvents($q, string $filter, string $table, string $installCol): void
    {
        if ($filter === 'all') {
            return;
        }
        if ($filter === 'tv' || $filter === 'movil') {
            $q->where("$table.platform", $filter);

            return;
        }
        $q->where("$table.platform", 'web');
        $exists = fn (string $extra) => "exists (select 1 from app_installs i where i.user_id = $table.user_id and i.install_id = $table.$installCol and $extra)";
        match ($filter) {
            'pwa_ios' => $q->whereRaw($exists("i.display_mode = 'standalone' and i.os in ('ios','ipados')")),
            'pwa_android' => $q->whereRaw($exists("i.display_mode = 'standalone' and (i.os is null or i.os not in ('ios','ipados'))")),
            default => $q->whereRaw('not '.$exists("i.display_mode = 'standalone'")),
        };
    }

    /** Bandera emoji desde el codigo ISO de pais. */
    public static function flag(?string $cc): string
    {
        $cc = strtoupper((string) $cc);
        if (! preg_match('/^[A-Z]{2}$/', $cc)) {
            return '';
        }

        return mb_chr(0x1F1E6 + ord($cc[0]) - 65).mb_chr(0x1F1E6 + ord($cc[1]) - 65);
    }
}
