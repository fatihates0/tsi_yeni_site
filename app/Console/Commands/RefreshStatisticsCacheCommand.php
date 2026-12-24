<?php

namespace App\Console\Commands;

use App\Services\StatisticsService;
use Illuminate\Console\Command;

class RefreshStatisticsCacheCommand extends Command
{
    protected $signature = 'statistics:refresh';

    protected $description = 'Recompute and cache archive statistics.';

    public function handle(StatisticsService $statistics): int
    {
        $data = $statistics->refresh();

        $this->info('Statistics cache refreshed at '.$data['generated_at']);

        return self::SUCCESS;
    }
}
