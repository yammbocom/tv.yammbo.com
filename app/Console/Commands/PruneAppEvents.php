<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Borra la telemetria cruda de las apps (app_events) con mas de 400 dias, en lotes. */
class PruneAppEvents extends Command
{
    protected $signature = 'yambo:prune-app-events {--days=400 : Dias de retencion}';

    protected $description = 'Borra los eventos de telemetria de las apps mas antiguos que la retencion';

    public function handle(): int
    {
        $cutoff = now()->subDays(max(1, (int) $this->option('days')));
        $deleted = 0;

        do {
            $n = DB::table('app_events')->where('created_at', '<', $cutoff)->limit(5000)->delete();
            $deleted += $n;
        } while ($n === 5000);

        $this->info("Eventos de app borrados: {$deleted}.");

        return self::SUCCESS;
    }
}
