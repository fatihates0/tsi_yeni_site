<?php

namespace App\Console\Commands;

use App\Services\SystemDiagnosticsService;
use Illuminate\Console\Command;
use RuntimeException;

class InstallFfprobeCommand extends Command
{
    protected $signature = 'system:install-ffprobe';

    protected $description = 'Download static ffprobe and ffmpeg binaries into storage/app/bin/';

    public function handle(SystemDiagnosticsService $diagnostics): int
    {
        $this->info('ffprobe ve ffmpeg indiriliyor (storage/app/bin/)...');

        try {
            $result = $diagnostics->installMediaBinaries();
            $this->info($result['message']);
            $this->line('ffprobe: ' . ($result['status']['ffprobe']['path'] ?? 'yok'));
            $this->line('ffmpeg: ' . ($result['status']['ffmpeg']['path'] ?? 'yok'));

            return self::SUCCESS;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
