<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CleanStaleUploadsCommand extends Command
{
    protected $signature = 'uploads:clean-stale {--hours=2 : Minimum age in hours before a partial upload file is removed}';

    protected $description = 'Remove abandoned partial chunk uploads and temporary scan files without touching active uploads';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = time() - ($hours * 3600);

        $deleted = 0;
        $freedBytes = 0;

        $targets = [
            [storage_path('app/private/chunks'), '*.part'],
            [storage_path('app/private/season-archives'), '*.zip*'],
            [sys_get_temp_dir(), 'tsi_scan_*'],
            [sys_get_temp_dir(), 'tsi_probe_*'],
            [sys_get_temp_dir(), 'tsi_conv_*'],
        ];

        foreach ($targets as [$dir, $pattern]) {
            if (! is_dir($dir)) {
                continue;
            }

            foreach (glob($dir.DIRECTORY_SEPARATOR.$pattern) ?: [] as $file) {
                if (! is_file($file)) {
                    continue;
                }

                clearstatcache(true, $file);
                $mtime = @filemtime($file);
                // Only remove files untouched past the cutoff so active uploads/scans are never deleted.
                if ($mtime === false || $mtime >= $cutoff) {
                    continue;
                }

                $size = (int) (@filesize($file) ?: 0);
                if (@unlink($file)) {
                    $deleted++;
                    $freedBytes += $size;
                }
            }
        }

        $freedMb = number_format($freedBytes / (1024 * 1024), 2);
        $this->info("Temizlenen yarım kalmış dosya: {$deleted} ({$freedMb} MB) [eşik: {$hours} sa]");

        return self::SUCCESS;
    }
}
