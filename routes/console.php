<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule::command('inspire')->hourly();
Schedule::command('subscriptions:cancel-expired')->hourly();
Schedule::command('accounts:process-deletions')->daily();
Schedule::command('activity:clean')->daily();
Schedule::command('yambo:prune-app-events')->daily();

// Aviso de proxima renovacion: una vez al dia, 5 dias antes del cobro.
Illuminate\Support\Facades\Schedule::command('yambo:avisos-renovacion')->dailyAt('09:00');

// Calienta la caché de tráilers de los catálogos CO-MX para que la ficha no espere a TMDB/YouTube.
Schedule::command('yambo:warm-trailers')->dailyAt('04:20')->withoutOverlapping();

// Índice de búsqueda del addon CO-MX (nombres y reparto de TMDB): solo pide lo nuevo o caducado.
Schedule::command('yambo:search-index')->dailyAt('05:10')->withoutOverlapping();

// Refresca las bases SQLite de CO-MX desde el repo (y reindexa si cambiaron).
Schedule::command('yambo:refresh-comx')->dailyAt('04:40')->withoutOverlapping(180);

// Vigila que el reproductor tenga contenido y el proveedor responda; avisa a Telegram.
Schedule::command('yambo:monitor-playback')->everyFiveMinutes()->withoutOverlapping(10);

// Correos de checkout abandonado (+1 h, +24 h, +3 días del intento).
Schedule::command('yambo:checkout-recovery')->everyFifteenMinutes()->withoutOverlapping();

// Portada de podcasts: novedades, portadas propias y comprobación de que cada episodio se reproduce.
Schedule::command('yambo:podcasts-build --limit=2500')->cron('25 */3 * * *')->withoutOverlapping(120)->runInBackground();
