<?php

namespace App\Console\Commands;

use App\Models\SubtitleConversionJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class CleanExpiredSubtitleConversionsCommand extends Command
{
    protected $signature = 'subtitle-converter:clean-expired';

    protected $description = 'Delete converted subtitle files older than 3 days (retention period) from local storage and database';

    public function handle(): int
    {
        $expired = SubtitleConversionJob::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        $deleted = 0;

        foreach ($expired as $job) {
            if (! empty($job->output_path)) {
                Storage::disk('local')->delete($job->output_path);
                $dir = dirname(Storage::disk('local')->path($job->output_path));
                if (is_dir($dir) && count(File::files($dir)) === 0) {
                    File::deleteDirectory($dir);
                }
            }
            $job->delete();
            $deleted++;
        }

        $this->info("Süresi dolan ve silinen altyazı dönüştürme kaydı: {$deleted}");

        return self::SUCCESS;
    }
}
