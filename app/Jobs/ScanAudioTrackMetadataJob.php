<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Services\AudioProbeService;
use App\Services\ExternalStorageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ScanAudioTrackMetadataJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 2;

    public function __construct(public int $audioTrackId) {}

    public function handle(AudioProbeService $probe, ExternalStorageService $storage): void
    {
        @set_time_limit(0);

        $track = AudioTrack::with('storageServer')->find($this->audioTrackId);
        if (! $track || empty($track->file_path)) {
            return;
        }

        $track->update(['probe_status' => 'scanning']);
        $tmpFile = null;

        try {
            $server = $track->storageServer;
            if ($server && $server->driver === 's3') {
                $target = $storage->presignGetUrl($server, $track->file_path, 3600);
            } elseif ($server) {
                $tmpFile = $storage->downloadToTemp($server, $track->file_path);
                $target = $tmpFile;
            } else {
                $target = Storage::disk('local')->path($track->file_path);
            }

            $exact = $probe->probeFullExact($target);
            $track->update([
                'bitrate' => $exact['bitrate'],
                'duration_minutes' => $exact['duration_minutes'],
                'duration_text' => $exact['duration_text'],
                'title' => trim("{$track->channels} {$track->codec} ({$exact['bitrate']})"),
                'probe_status' => 'done',
            ]);
        } catch (Throwable $e) {
            $track->update(['probe_status' => 'failed']);
            report($e);
        } finally {
            if ($tmpFile && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }
}
