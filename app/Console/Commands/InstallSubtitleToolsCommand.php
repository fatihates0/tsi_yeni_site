<?php

namespace App\Console\Commands;

use App\Services\SystemDiagnosticsService;
use Illuminate\Console\Command;
use RuntimeException;

class InstallSubtitleToolsCommand extends Command
{
    protected $signature = 'system:install-subtitle-tools';

    protected $description = 'Download headless Subtitle Edit CLI (seconv) into storage/app/bin/subtitleedit/';

    public function handle(SystemDiagnosticsService $diagnostics): int
    {
        $this->info('Subtitle Edit CLI (seconv) indiriliyor (storage/app/bin/subtitleedit/)...');

        try {
            $result = $diagnostics->installSubtitleBinaries();
            $this->info($result['message']);
            $this->line('seconv: '.($result['status']['subtitle_edit']['path'] ?? 'yok'));

            return self::SUCCESS;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
