<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Services\ExternalStorageService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class FingerprintAudioTrack implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 2;

    public int $uniqueFor = 3600;

    public function __construct(public int $trackId) {}

    public function uniqueId(): string
    {
        return (string) $this->trackId;
    }

    public function handle(ExternalStorageService $storage): void
    {
        $track = AudioTrack::with('storageServer')->find($this->trackId);
        if (! $track?->file_path || $track->content_sha256) {
            return;
        }

        $temporary = $track->storageServer
            ? $storage->downloadToTemp($track->storageServer, $track->file_path)
            : null;
        try {
            $file = $temporary ?? Storage::disk('local')->path($track->file_path);
            $fingerprint = hash_file('sha256', $file);
            if (! $fingerprint) {
                throw new RuntimeException('Ses dosyasının özeti hesaplanamadı.');
            }
            AudioTrack::whereKey($track->id)->whereNull('content_sha256')
                ->where('storage_server_id', $track->storage_server_id)
                ->where('file_path', $track->file_path)
                ->update(['content_sha256' => $fingerprint]);
        } finally {
            if ($temporary) {
                @unlink($temporary);
            }
        }
    }
}
