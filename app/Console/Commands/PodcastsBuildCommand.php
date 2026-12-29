<?php

namespace App\Console\Commands;

use App\Services\PodcastService;
use Illuminate\Console\Command;

/**
 * Rebuilds the podcasts home: refreshes the curated shows, stores their covers and asks
 * YouTube about the episodes nobody has checked yet, so that only playable ones are listed.
 */
class PodcastsBuildCommand extends Command
{
    protected $signature = 'yambo:podcasts-build
        {--limit=1200 : Maximum number of episodes to check in this run}';

    protected $description = 'Rebuilds the podcasts home with playable episodes only';

    public function handle(PodcastService $podcasts): int
    {
        $home = $podcasts->buildHome(max(0, (int) $this->option('limit')), fn (string $s) => $this->line($s));
        if (! $home) {
            $this->error('Too few shows answered: the previous home stays');
            return self::FAILURE;
        }
        foreach ($home['rows'] as $row) {
            $this->line(str_pad($row['key'], 10) . count($row['items']));
        }
        $this->info('episodes ' . count($home['episodes']) . ' · featured ' . count($home['featured']));
        return self::SUCCESS;
    }
}
