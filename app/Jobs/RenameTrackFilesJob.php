<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Models\GatewayFileReplica;
use App\Services\AudioFileNamer;
use App\Services\ExternalStorageService;
use App\Services\GatewayClientService;
use App\Services\SiteSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RenameTrackFilesJob implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'dosya_guncelle';

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(public int $trackId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(
        ExternalStorageService $storage,
        AudioFileNamer $namer,
        SiteSettingsService $siteSettings,
    ): void {
        try {
            $track = AudioTrack::with(['mediaItem', 'storageServer', 'gatewayServer', 'audioSourceRef'])->find($this->trackId);
            if (! $track || ! $track->mediaItem || empty($track->file_path)) {
                return;
            }

            $originalFilePath = $track->file_path;
            $ext = strtolower(pathinfo($originalFilePath, PATHINFO_EXTENSION) ?: pathinfo((string) $track->file_name, PATHINFO_EXTENSION));
            if ($siteSettings->isSubtitleExtension($ext)) {
                return;
            }

            $filesDir = $namer->filesDir($track->mediaItem);
            $canonical = $namer->makeUniqueFileName(
                $filesDir,
                $namer->buildForTrack($track, $track->mediaItem, $ext),
                $track->id,
            );
            $newRelKey = $filesDir.'/'.$canonical;
            $expectedPath = $track->storageServer
                ? trim(trim((string) $track->storageServer->base_path, '/').'/'.$newRelKey, '/')
                : $newRelKey;

            if ($originalFilePath === $expectedPath) {
                return;
            }

            if ($track->gatewayServer && $track->gatewayServer->effectiveBaseUrl() && $track->gatewayServer->api_secret) {
                app(GatewayClientService::class)->renameFile($track->gatewayServer, [
                    'old_path' => $originalFilePath,
                    'new_path' => $newRelKey,
                ]);
                $track->update([
                    'file_name' => $canonical,
                    'file_path' => $newRelKey,
                ]);
                GatewayFileReplica::where('gateway_server_id', $track->gatewayServer->id)
                    ->where('fileable_type', $track->getMorphClass())
                    ->where('fileable_id', $track->id)
                    ->where('file_path', $originalFilePath)
                    ->update(['file_path' => $newRelKey]);
            } elseif ($track->storageServer) {
                $moved = $storage->rename($track->storageServer, $originalFilePath, $newRelKey);
                $track->update([
                    'file_name' => $canonical,
                    'file_path' => $moved['path'],
                    'public_url' => $moved['public_url'],
                ]);
            } elseif (Storage::disk('local')->exists($originalFilePath)) {
                Storage::disk('local')->move($originalFilePath, $newRelKey);
                $track->update([
                    'file_name' => $canonical,
                    'file_path' => $newRelKey,
                ]);
            }
        } finally {
            Cache::forget(AudioTrack::renamingCacheKey($this->trackId));
        }
    }

    public function failed(?Throwable $error = null): void
    {
        Cache::forget(AudioTrack::renamingCacheKey($this->trackId));
    }
}
