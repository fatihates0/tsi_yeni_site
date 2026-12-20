<?php

namespace App\Console\Commands;

use App\Models\AudioTrack;
use App\Models\GatewayPendingDeletion;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Services\GatewayClientService;
use Illuminate\Console\Command;
use Throwable;

class CleanPendingGatewayDeletions extends Command
{
    protected $signature = 'gateway:clean-pending-deletions';

    protected $description = 'Delete Gateway files for media items that were deleted more than 48 hours ago and not re-added';

    public function handle(GatewayClientService $gatewayClient): int
    {
        $deletedCount = 0;
        $cancelledCount = 0;
        $failedCount = 0;

        GatewayPendingDeletion::with('gatewayServer')
            ->where('status', 'pending')
            ->where('delete_after', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($rows) use ($gatewayClient, &$deletedCount, &$cancelledCount, &$failedCount): void {
                foreach ($rows as $row) {
                    if ($this->shouldCancel($row)) {
                        $row->update([
                            'status' => 'cancelled',
                            'processed_at' => now(),
                        ]);
                        $cancelledCount++;

                        continue;
                    }

                    $gateway = $row->gatewayServer;
                    if (! $gateway || ! $gateway->effectiveBaseUrl() || ! $gateway->api_secret) {
                        $row->update([
                            'status' => 'failed',
                            'last_error' => 'Gateway server missing credentials or base URL.',
                            'processed_at' => now(),
                        ]);
                        $failedCount++;

                        continue;
                    }

                    try {
                        $gatewayClient->deleteFile($gateway, ['path' => $row->file_path]);
                        $row->update([
                            'status' => 'deleted',
                            'last_error' => null,
                            'processed_at' => now(),
                        ]);
                        $deletedCount++;
                    } catch (Throwable $e) {
                        if (str_contains($e->getMessage(), 'HTTP 404')) {
                            $row->update([
                                'status' => 'deleted',
                                'last_error' => null,
                                'processed_at' => now(),
                            ]);
                            $deletedCount++;

                            continue;
                        }
                        $row->update([
                            'status' => 'failed',
                            'last_error' => $e->getMessage(),
                            'processed_at' => now(),
                        ]);
                        $failedCount++;
                    }
                }
            });

        $this->info("Pending Gateway deletions processed: deleted={$deletedCount}, cancelled={$cancelledCount}, failed={$failedCount}");

        return self::SUCCESS;
    }

    private function shouldCancel(GatewayPendingDeletion $row): bool
    {
        if (AudioTrack::where('gateway_server_id', $row->gateway_server_id)->where('file_path', $row->file_path)->exists()) {
            return true;
        }
        if (TrackSubtitle::where('gateway_server_id', $row->gateway_server_id)->where('file_path', $row->file_path)->exists()) {
            return true;
        }
        if ($row->imdb_id && MediaItem::where('imdb_id', $row->imdb_id)->where('created_at', '>=', $row->created_at)->exists()) {
            return true;
        }

        return false;
    }
}
