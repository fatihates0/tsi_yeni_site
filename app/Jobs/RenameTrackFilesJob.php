<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Services\AudioFileNamer;
use App\Services\ExternalStorageService;
use App\Services\SiteSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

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
        $track = AudioTrack::with(['mediaItem', 'storageServer', 'audioSourceRef'])->find($this->trackId);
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

        if ($track->storageServer) {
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
    }
}
