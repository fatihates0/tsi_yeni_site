<?php

namespace App\Console\Commands;

use App\Models\TorrentCache;
use App\Models\TorrentDownload;
use App\Services\GatewayClientService;
use Illuminate\Console\Command;
use Throwable;

class CleanExpiredTorrentsCommand extends Command
{
    protected $signature = 'torrents:clean-expired';

    protected $description = 'Delete cached torrent files from Gateway if not downloaded within 3 days.';

    public function handle(GatewayClientService $client): int
    {
        TorrentDownload::where('status', 'completed')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);

        $caches = TorrentCache::with('gatewayServer')
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->whereDoesntHave('downloads', function ($q) {
                $q->whereIn('status', ['queued', 'downloading', 'completed'])
                    ->where(function ($sub) {
                        $sub->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    });
            })
            ->get();

        $deleted = 0;
        foreach ($caches as $cache) {
            if ($cache->gatewayServer) {
                try {
                    $client->deleteTorrent($cache->gatewayServer, $cache->info_hash);
                } catch (Throwable $e) {
                    $this->warn("Gateway delete failed for {$cache->info_hash}: {$e->getMessage()}");
                }
            }
            $cache->update([
                'status' => 'expired',
                'deleted_at' => now(),
            ]);
            $deleted++;
        }

        $this->info("Cleaned {$deleted} expired torrent cache(s).");

        return self::SUCCESS;
    }
}
