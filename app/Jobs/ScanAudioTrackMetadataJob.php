<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Services\AudioFileNamer;
use App\Services\AudioProbeService;
use App\Services\GatewayClientService;
use App\Services\SiteSettingsService;
use App\Services\TrackTaxonomyMatcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ScanAudioTrackMetadataJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const LARGE_FILE_THRESHOLD_BYTES = 1073741824; // 1 GB

    public const QUEUE_SMALL = 'kucuk_analiz';

    public const QUEUE_LARGE = 'buyuk_analiz';

    public int $timeout = 1800;

    public static function queueForSize(?int $fileSizeBytes): string
    {
        return ($fileSizeBytes !== null && $fileSizeBytes > self::LARGE_FILE_THRESHOLD_BYTES)
            ? self::QUEUE_LARGE
            : self::QUEUE_SMALL;
    }

    public static function queueForTrack(AudioTrack $track): string
    {
        $size = $track->relationLoaded('replicas')
            ? $track->replicas->first(fn ($r) => $r->file_size_bytes !== null)?->file_size_bytes
            : $track->replicas()->whereNotNull('file_size_bytes')->value('file_size_bytes');
        if ($size === null && $track->file_path && ! $track->gatewayServer) {
            $localPath = Storage::disk('local')->path($track->file_path);
            if (is_file($localPath)) {
                $size = @filesize($localPath) ?: null;
            }
        }

        return self::queueForSize($size !== null ? (int) $size : null);
    }

    public static function gatewayPriorityForSize(?int $fileSizeBytes): int
    {
        return self::queueForSize($fileSizeBytes) === self::QUEUE_LARGE ? 1 : 10;
    }

    public int $tries = 120;

    public int $maxExceptions = 3;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $audioTrackId,
        public ?int $fileSizeBytes = null,
        public bool $preserveFilePath = false,
    ) {}

    public function failed(?Throwable $error): void
    {
        Cache::forget("track_probe_started_at:{$this->audioTrackId}");
        AudioTrack::whereKey($this->audioTrackId)->whereIn('probe_status', ['pending', 'scanning'])->update([
            'probe_status' => 'failed',
            'probe_stage' => $error ? 'Analiz hatası: '.mb_substr($error->getMessage(), 0, 64) : 'Kaynak dosya bulunamadı',
        ]);
    }

    public function uniqueId(): string
    {
        return "audio-track-{$this->audioTrackId}";
    }

    public function handle(
        AudioProbeService $probe,
        TrackTaxonomyMatcher $matcher,
        SiteSettingsService $siteSettings,
    ): void {
        @set_time_limit(0);

        $cancelKey = "track_probe_cancel:{$this->audioTrackId}";
        if (Cache::pull($cancelKey)) {
            return;
        }

        // Atomic claim guard prevents duplicate concurrent scans of the same track.
        $claimed = AudioTrack::where('id', $this->audioTrackId)
            ->where(function ($q) {
                $q->whereIn('probe_status', ['pending', 'failed'])
                    ->orWhere(function ($sq) {
                        $sq->where('probe_status', 'scanning')
                            ->where('updated_at', '<', now()->subMinutes(35));
                    });
            })
            ->update([
                'probe_status' => 'scanning',
                'probe_progress' => 2,
                'probe_stage' => 'Başlık okunuyor...',
            ]);
        Cache::add("track_probe_started_at:{$this->audioTrackId}", now()->toIso8601String(), 86400);

        if ($claimed === 0) {
            return;
        }

        $track = AudioTrack::with(['gatewayServer', 'mediaItem'])->find($this->audioTrackId);
        if (! $track || empty($track->file_path)) {
            $this->failed(null);

            return;
        }

        if ($track->gatewayServer && $track->gatewayServer->effectiveBaseUrl() && $track->gatewayServer->api_secret) {
            if ($this->preserveFilePath) {
                Cache::put("track_probe_preserve_path:{$track->id}", true, 3600);
            } else {
                Cache::forget("track_probe_preserve_path:{$track->id}");
            }

            try {
                $effectiveSize = $this->fileSizeBytes
                    ?? $track->replicas()->whereNotNull('file_size_bytes')->value('file_size_bytes');
                $effectiveSizeInt = $effectiveSize !== null ? (int) $effectiveSize : null;

                app(GatewayClientService::class)->submitAnalysis($track->gatewayServer, [
                    'track_id' => (int) $track->id,
                    'path' => (string) $track->file_path,
                    'file_name' => (string) $track->file_name,
                    'file_size_bytes' => $effectiveSizeInt,
                    'priority' => self::gatewayPriorityForSize($effectiveSizeInt),
                    'callback_url' => url('/api/gateway/v1/callbacks/analysis'),
                ]);

                AudioTrack::whereKey($track->id)
                    ->where('probe_status', 'scanning')
                    ->where('probe_progress', '<=', 2)
                    ->update(['probe_stage' => 'Gateway analiz kuyruğuna gönderildi']);

                return;
            } catch (Throwable $gatewayError) {
                if ($this->isGatewayQueueFullError($gatewayError) && $this->job && $this->attempts() < $this->tries) {
                    Cache::forget("track_probe_started_at:{$this->audioTrackId}");
                    $delay = min(300, 30 * max(1, $this->attempts()));
                    $track->update([
                        'probe_status' => 'pending',
                        'probe_stage' => "Gateway kuyruğu dolu, {$delay} sn bekleniyor...",
                    ]);
                    $this->release($delay);

                    return;
                }

                report($gatewayError);
                $this->failed($gatewayError);

                return;
            }
        }

        if (! $siteSettings->shouldRunFfprobeForExtension((string) $track->file_name)) {
            $track->update([
                'bitrate' => $track->bitrate === 'Analiz bekleniyor' ? '-' : $track->bitrate,
                'probe_status' => 'done',
                'probe_progress' => 100,
                'probe_stage' => 'Tamamlandı',
            ]);

            return;
        }

        $tmpFile = null;

        try {
            $target = Storage::disk('local')->path($track->file_path);
            $knownSize = @filesize($target) ?: $this->fileSizeBytes;

            if (Cache::get($cancelKey)) {
                return;
            }

            // Stage 1: Fast header probe when track was queued immediately without probing
            $needsHeader = ($track->channels === '-' || $track->sample_rate === '-' || $track->bitrate === 'Analiz bekleniyor');
            if ($needsHeader) {
                $header = $probe->probe($target, $track->file_name, $knownSize);
                if (Cache::get($cancelKey)) {
                    return;
                }
                $track->update([
                    'title' => $header['title'],
                    'codec' => $header['codec'],
                    'channels' => $header['channels'],
                    'bitrate' => $header['bitrate'],
                    'sample_rate' => $header['sample_rate'],
                    'duration_minutes' => $header['duration_minutes'],
                    'duration_text' => $header['duration_text'] ?? null,
                    'file_size_text' => $header['file_size_text'],
                    'probe_progress' => 10,
                ]);
                $track->refresh();
            }

            // Stage 2: Full packet scan only for VBR / raw elementary streams lacking header bitrate/duration
            $ext = strtolower(pathinfo($track->file_name, PATHINFO_EXTENSION));
            $isVbrOrMissing = in_array($ext, ['mlp', 'thd', 'truehd', 'dtshd'], true)
                || str_contains(strtoupper((string) $track->codec), 'TRUEHD')
                || str_contains(strtoupper((string) $track->codec), 'DTS-HD')
                || str_starts_with((string) $track->bitrate, '~')
                || strtoupper((string) $track->bitrate) === 'VBR'
                || $track->duration_minutes === null;

            if ($isVbrOrMissing) {
                $track->update(['probe_stage' => 'Tam paket analizi']);
                $exact = $probe->probeFullExact(
                    $target,
                    $knownSize,
                    function (int $pct) use ($track, $cancelKey) {
                        if (! Cache::get($cancelKey)) {
                            $track->update(['probe_progress' => max(10, $pct)]);
                        }
                    },
                    fn () => (bool) Cache::get($cancelKey),
                );

                if (Cache::get($cancelKey)) {
                    return;
                }

                $track->update([
                    'bitrate' => $exact['bitrate'],
                    'duration_minutes' => $exact['duration_minutes'],
                    'duration_text' => $exact['duration_text'],
                    'title' => trim("{$track->channels} {$track->codec} ({$exact['bitrate']})"),
                ]);
            }

            if (Cache::pull($cancelKey) || $track->fresh()?->probe_status === 'cancelled') {
                return;
            }

            $matchText = trim("{$track->file_name} {$track->title} {$track->codec} {$track->source_release}");
            $taxonomyUpdates = [];
            if (empty($track->audio_source_id) && empty($track->audio_source)) {
                if ($matchedSource = $matcher->matchAudioSource($matchText)) {
                    $taxonomyUpdates['audio_source_id'] = $matchedSource->id;
                    $taxonomyUpdates['audio_source'] = $matchedSource->name;
                    $taxonomyUpdates['audio_sub_source'] = $matcher->matchAudioSubSource($matchedSource, $matchText);
                }
            }
            if (empty($track->fps_profile_id)) {
                if ($matchedFps = $matcher->matchFpsProfile($matchText)) {
                    $taxonomyUpdates['fps_profile_id'] = $matchedFps->id;
                    $taxonomyUpdates['fps'] = $matchedFps->name;
                }
            }
            if (empty($track->audio_edition_id) && empty($track->audio_edition_ids) && empty($track->edition)) {
                $matchedEditions = $matcher->matchAudioEditions($matchText);
                if ($matchedEditions !== []) {
                    $taxonomyUpdates['audio_edition_ids'] = array_map(fn ($e) => $e->id, $matchedEditions);
                    $taxonomyUpdates['audio_edition_id'] = $matchedEditions[0]->id;
                    $taxonomyUpdates['edition'] = implode(' + ', array_map(fn ($e) => $e->name, $matchedEditions));
                }
            }
            if (empty($track->audio_codec_id) && ! empty($track->codec) && $track->codec !== '-') {
                if ($matchedCodec = $matcher->findOrCreateAudioCodec($track->codec)) {
                    $taxonomyUpdates['audio_codec_id'] = $matchedCodec->id;
                    $taxonomyUpdates['codec'] = $matchedCodec->name;
                }
            }

            $track->update(array_merge($taxonomyUpdates, [
                'probe_stage' => 'Dosya ismi güncelleniyor...',
                'probe_progress' => 98,
            ]));

            // Rename stored file to the canonical TSI naming standard under files/ BEFORE marking done.
            $track->refresh();
            $finalStage = 'Tamamlandı';
            if (! $this->preserveFilePath && $track->mediaItem && ! empty($track->file_path)) {
                $extOverride = strtolower(pathinfo((string) $track->file_path, PATHINFO_EXTENSION) ?: pathinfo((string) $track->file_name, PATHINFO_EXTENSION));
                $namer = app(AudioFileNamer::class);
                $filesDir = $namer->filesDir($track->mediaItem);
                $canonical = $namer->makeUniqueFileName(
                    $filesDir,
                    $namer->buildForTrack($track, $track->mediaItem, $extOverride),
                    $track->id,
                );
                $newRelKey = $filesDir.'/'.$canonical;

                try {
                    if (Storage::disk('local')->exists($track->file_path) && $track->file_path !== $newRelKey) {
                        Storage::disk('local')->move($track->file_path, $newRelKey);
                        $track->update([
                            'file_name' => $canonical,
                            'file_path' => $newRelKey,
                        ]);
                    }
                } catch (Throwable $renameError) {
                    $finalStage = 'İsim güncellenemedi: '.mb_substr($renameError->getMessage(), 0, 80);
                    report($renameError);
                }
            }

            $track->update([
                'probe_status' => 'done',
                'probe_progress' => 100,
                'probe_stage' => $finalStage,
            ]);
            Cache::forget("track_probe_started_at:{$this->audioTrackId}");

            $track->mediaItem?->syncPrimaryFormatFromTracks();
        } catch (Throwable $e) {
            if ($e->getMessage() === '__PROBE_CANCELLED__' || Cache::pull($cancelKey)) {
                $track->update([
                    'probe_status' => 'cancelled',
                    'probe_progress' => 0,
                    'probe_stage' => 'İptal edildi',
                ]);
                Cache::forget("track_probe_started_at:{$this->audioTrackId}");

                return;
            }
            $errMsg = trim($e->getMessage()) !== '' ? $e->getMessage() : (string) $track->probe_stage;
            $track->update([
                'probe_status' => 'failed',
                'probe_stage' => 'Hata: '.mb_substr($errMsg, 0, 72),
            ]);
            Cache::forget("track_probe_started_at:{$this->audioTrackId}");
            report($e);
        } finally {
            if ($tmpFile && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private function isGatewayQueueFullError(Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'analysis queue is full')
            || str_contains($msg, 'http 429')
            || str_contains($msg, 'http 503');
    }
}
