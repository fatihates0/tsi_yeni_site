<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AdminTrackReplaceService
{
    public function __construct(
        private readonly AudioFileNamer $namer,
        private readonly AudioProbeService $probe,
        private readonly GatewayClientService $gateways,
        private readonly SubtitleStorageService $subtitleStorage,
        private readonly TrackTaxonomyMatcher $matcher,
    ) {}

    /**
     * Moves the converted output into the track's canonical media path, updates
     * track metadata & replicas, deletes the old source file, and renames subtitles.
     */
    public function applyReplacement(
        ConversionJob $job,
        GatewayServer $gateway,
        string $outputPath,
        int $outputSize,
        ?string $sha256,
        string $ffmpegCommand = '',
    ): void {
        $track = AudioTrack::with([
            'mediaItem',
            'gatewayServer',
            'audioSourceRef',
            'audioEditionRef',
            'subtitles.gatewayServer',
        ])->find($job->audio_track_id);

        if (! $track || ! $track->mediaItem) {
            throw new RuntimeException('Hedef ses kaydı veya medya içeriği bulunamadı.');
        }

        $cfg = AudioConversionRules::TARGET_CODECS[$job->target_codec] ?? null;
        if (! $cfg) {
            throw new RuntimeException("Desteklenmeyen hedef ses formatı: {$job->target_codec}");
        }

        $oldFilePath = (string) $track->file_path;
        $oldGateway = $track->gatewayServer;

        $codecModel = $this->matcher->findOrCreateAudioCodec($cfg['label']);
        $newCodec = $codecModel?->name ?: $cfg['label'];
        $newChannels = (string) ($job->channels ?: $track->channels);
        $newBitrate = (string) ($job->bitrate ?: $track->bitrate);
        $newSampleRate = (string) ($job->sample_rate ?: $track->sample_rate);

        $fpsProfile = $job->fps_sync ? $this->matcher->matchFpsProfile($job->fps_sync.' FPS') : null;
        $newFps = $fpsProfile?->name
            ?: ($job->fps_sync ? rtrim(rtrim((string) $job->fps_sync, '0'), '.').' FPS' : $track->fps);

        // Populate attributes in-memory first so AudioFileNamer builds the canonical new filename.
        $track->codec = $newCodec;
        $track->audio_codec_id = $codecModel?->id;
        $track->channels = $newChannels;
        $track->bitrate = $newBitrate;
        $track->sample_rate = $newSampleRate;
        $track->fps = $newFps;
        $track->fps_profile_id = $fpsProfile?->id ?? $track->fps_profile_id;
        $track->title = trim("{$newChannels} {$newCodec} ({$newBitrate})");
        if ($outputSize > 0) {
            $track->file_size_text = $this->probe->formatBytes($outputSize);
        }

        $filesDir = $this->namer->filesDir($track->mediaItem);
        $canonical = $this->namer->makeUniqueFileName(
            $filesDir,
            $this->namer->buildForTrack($track, $track->mediaItem, $cfg['ext']),
            $track->id,
        );
        $newRelKey = $filesDir.'/'.$canonical;

        // Move converted file from convert/... to media/... before mutating DB records.
        if ($gateway->effectiveBaseUrl() && $gateway->api_secret) {
            $this->gateways->renameFile($gateway, [
                'old_path' => $outputPath,
                'new_path' => $newRelKey,
            ]);
        } else {
            if (! Storage::disk('local')->makeDirectory(dirname($newRelKey))
                || ! Storage::disk('local')->move($outputPath, $newRelKey)) {
                throw new RuntimeException('Dönüştürülen ses dosyası hedef dizine taşınamadı.');
            }
        }

        DB::transaction(function () use ($job, $track, $gateway, $canonical, $newRelKey, $outputSize, $sha256, $ffmpegCommand): void {
            $lockedJob = ConversionJob::whereKey($job->id)->lockForUpdate()->first();
            if (! $lockedJob || in_array($lockedJob->status, ['completed', 'failed'], true)) {
                return;
            }

            $track->gateway_server_id = $gateway->id;
            $track->file_name = $canonical;
            $track->file_path = $newRelKey;
            $track->public_url = null;
            $track->save();

            if ($track->gateway_server_id) {
                GatewayFileReplica::where('fileable_type', $track->getMorphClass())
                    ->where('fileable_id', $track->id)
                    ->where('gateway_server_id', '!=', $gateway->id)
                    ->delete();

                GatewayFileReplica::updateOrCreate(
                    [
                        'gateway_server_id' => $gateway->id,
                        'fileable_type' => $track->getMorphClass(),
                        'fileable_id' => $track->id,
                    ],
                    [
                        'file_path' => $newRelKey,
                        'file_size_bytes' => $outputSize > 0 ? $outputSize : null,
                        'sha256' => $sha256,
                        'status' => GatewayFileReplica::STATUS_READY,
                        'verified_at' => now(),
                    ],
                );
            }

            $lockedJob->update([
                'gateway_server_id' => $gateway->id,
                'output_path' => $newRelKey,
                'output_public_url' => null,
                'output_size_bytes' => $outputSize,
                'estimated_size' => $this->probe->formatBytes($outputSize),
                'ffmpeg_command' => $ffmpegCommand ?: $lockedJob->ffmpeg_command,
                'status' => 'completed',
                'stage' => 'Ses güncellendi',
                'progress' => 100,
                'completed_at' => now(),
                'expires_at' => null,
                'usage_counted' => true,
            ]);
        }, 3);

        Cache::forget(AudioTrack::renamingCacheKey($track->id));

        // Delete the old source file if it differs from the new path and isn't shared by another track.
        if ($oldFilePath !== '' && $oldFilePath !== $newRelKey) {
            $sharedElsewhere = AudioTrack::where('file_path', $oldFilePath)
                ->where('gateway_server_id', $oldGateway?->id)
                ->whereKeyNot($track->id)
                ->exists();

            if (! $sharedElsewhere) {
                try {
                    if ($oldGateway && $oldGateway->effectiveBaseUrl() && $oldGateway->api_secret) {
                        $this->gateways->deleteFile($oldGateway, ['path' => $oldFilePath]);
                    } elseif (Storage::disk('local')->exists($oldFilePath)) {
                        Storage::disk('local')->delete($oldFilePath);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        // Rename attached subtitles so their filenames stay in sync with the converted audio track.
        $freshTrack = $track->fresh(['mediaItem', 'audioSourceRef', 'audioEditionRef', 'subtitles.gatewayServer']);
        if ($freshTrack && $freshTrack->mediaItem) {
            foreach ($freshTrack->subtitles as $subtitle) {
                try {
                    $targetSubName = $this->namer->buildSubtitleNameForTrack(
                        $freshTrack,
                        $freshTrack->mediaItem,
                        $subtitle->original_file_name ?: $subtitle->file_name,
                    );
                    $this->subtitleStorage->rename($subtitle, $freshTrack->mediaItem, $targetSubName);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            $freshTrack->mediaItem->syncPrimaryFormatFromTracks();
        }
    }
}
