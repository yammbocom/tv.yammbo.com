<?php

namespace App\Support;

/**
 * Textos y colores de insignia del panel (/panel) para los valores crudos de
 * la BD (status, vendor_slug, cycle, platform). Un solo sitio para que todas
 * las páginas digan lo mismo.
 *
 * Uso en Blade: {!! \App\Support\PanelLabels::badge('status', $sub->status) !!}
 */
class PanelLabels
{
    private const MAP = [
        'status' => [
            'active' => ['Activa', 'ok'],
            'trialing' => ['Prueba', 'accent'],
            'cancelled' => ['Cancelada', ''],
            'canceled' => ['Cancelada', ''],
            'past_due' => ['Pago pendiente', 'warn'],
            'unpaid' => ['Impagada', 'bad'],
            'incomplete' => ['Incompleta', 'warn'],
            'expired' => ['Vencida', ''],
        ],
        'vendor' => [
            'stripe' => ['Stripe', 'ok'],
            'promo' => ['Promoción', 'accent'],
            'manual' => ['Manual', ''],
            'trial' => ['Prueba', 'accent'],
            'paypal' => ['PayPal', 'ok'],
        ],
        'cycle' => [
            'month' => ['Mensual', ''],
            'monthly' => ['Mensual', ''],
            'year' => ['Anual', ''],
            'yearly' => ['Anual', ''],
        ],
        'platform' => [
            'tv' => ['TV', ''],
            'mobile' => ['Móvil', ''],
            'movil' => ['Móvil', ''],
            'web' => ['Web', ''],
            'pwa_ios' => ['PWA iPhone', ''],
            'pwa_android' => ['PWA Android', ''],
        ],
        // Tipo de contenido (tv_plays.kind / app_events.content_kind).
        'kind' => [
            'movie' => ['Película', ''],
            'series' => ['Serie', 'accent'],
            'live' => ['En vivo', 'ok'],
            'podcast' => ['Podcast', ''],
        ],
        // Eventos de telemetria de las apps (app_events.type).
        'event' => [
            'app_open' => ['Abrió la app', ''],
            'screen' => ['Pantalla', ''],
            'play_start' => ['Empezó a ver', 'accent'],
            'play_heartbeat' => ['Viendo', ''],
            'play_end' => ['Dejó de ver', ''],
            'search' => ['Búsqueda', ''],
            'view_meta' => ['Vio la ficha', ''],
            'ad_impression' => ['Anuncio visto', ''],
            'ad_complete' => ['Anuncio completo', 'ok'],
            'ad_skip' => ['Anuncio saltado', 'warn'],
            'error' => ['Error', 'bad'],
        ],
    ];

    public static function text(string $kind, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return self::MAP[$kind][$value][0] ?? ucfirst($value);
    }

    public static function tone(string $kind, ?string $value): string
    {
        return self::MAP[$kind][$value ?? ''][1] ?? '';
    }

    /** Insignia HTML ya escapada. */
    public static function badge(string $kind, ?string $value): string
    {
        return '<span class="badge '.e(self::tone($kind, $value)).'">'.e(self::text($kind, $value)).'</span>';
    }
}
