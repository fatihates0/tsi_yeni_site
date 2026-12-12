<?php

namespace App\Console\Commands;

use App\Models\ConversionJob;
use App\Services\ExternalStorageService;
use Illuminate\Console\Command;

class CleanExpiredConversionsCommand extends Command
{
    protected $signature = 'converter:clean-expired';

    protected $description = 'Delete converted audio files older than 7 days from external storage and database';

    public function handle(ExternalStorageService $storage): int
    {
        $expired = ConversionJob::with('storageServer')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        $deleted = 0;

        foreach ($expired as $job) {
            if ($job->storageServer && ! empty($job->output_path)) {
                $storage->delete($job->storageServer, $job->output_path);
            }
            $job->delete();
            $deleted++;
        }

        $this->info("Süresi dolan ve silinen dönüştürme kaydı: {$deleted}");

        return self::SUCCESS;
    }
}
