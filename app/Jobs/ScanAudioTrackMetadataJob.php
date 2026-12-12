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

    public function __construct(
        public int $audioTrackId,
        public ?int $fileSizeBytes = null,
    ) {}

    public function handle(AudioProbeService $probe, ExternalStorageService $storage): void
    {
        @set_time_limit(0);

        $track = AudioTrack::with('storageServer')->find($this->audioTrackId);
        if (! $track || empty($track->file_path)) {
            return;
        }

        $track->update([
            'probe_status' => 'scanning',
            'probe_progress' => 1,
            'probe_stage' => 'Tam paket analizi',
        ]);
        $tmpFile = null;

        try {
            $server = $track->storageServer;
            if ($server && $server->driver === 's3') {
                $target = $storage->presignGetUrl($server, $track->file_path, 3600);
                $knownSize = $this->fileSizeBytes;
            } elseif ($server) {
                $track->update(['probe_stage' => "Dosya indiriliyor ({$server->name})"]);
                $tmpFile = $storage->downloadToTemp($server, $track->file_path);
                $target = $tmpFile;
                $knownSize = @filesize($tmpFile) ?: $this->fileSizeBytes;
                $track->update(['probe_stage' => 'Tam paket analizi']);
            } else {
                $target = Storage::disk('local')->path($track->file_path);
                $knownSize = @filesize($target) ?: $this->fileSizeBytes;
            }

            $exact = $probe->probeFullExact($target, $knownSize, function (int $pct) use ($track) {
                $track->update(['probe_progress' => $pct]);
            });

            $track->update([
                'bitrate' => $exact['bitrate'],
                'duration_minutes' => $exact['duration_minutes'],
                'duration_text' => $exact['duration_text'],
                'title' => trim("{$track->channels} {$track->codec} ({$exact['bitrate']})"),
                'probe_status' => 'done',
                'probe_progress' => 100,
                'probe_stage' => 'Tamamlandı',
            ]);
        } catch (Throwable $e) {
            $track->update([
                'probe_status' => 'failed',
                'probe_stage' => 'Tarama hatası',
            ]);
            report($e);
        } finally {
            if ($tmpFile && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }
}
