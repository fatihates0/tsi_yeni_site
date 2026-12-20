<?php

namespace App\Console\Commands;

use App\Models\ConversionJob;
use App\Services\GatewayClientService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanExpiredConversionsCommand extends Command
{
    protected $signature = 'converter:clean-expired';

    protected $description = 'Delete converted audio files older than 7 days from storage and database';

    public function handle(GatewayClientService $gateways): int
    {
        $expired = ConversionJob::with('gatewayServer')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        $deleted = 0;

        foreach ($expired as $job) {
            if (! empty($job->output_path)) {
                if ($job->gatewayServer && $job->gatewayServer->effectiveBaseUrl() && $job->gatewayServer->api_secret) {
                    try {
                        $gateways->deleteFile($job->gatewayServer, ['path' => $job->output_path]);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                } else {
                    Storage::disk('local')->delete($job->output_path);
                }
            }
            $job->delete();
            $deleted++;
        }

        $this->info("Süresi dolan ve silinen dönüştürme kaydı: {$deleted}");

        return self::SUCCESS;
    }
}
