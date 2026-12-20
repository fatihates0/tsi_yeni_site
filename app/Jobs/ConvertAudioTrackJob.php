<?php

namespace App\Jobs;

use App\Models\ConversionJob;
use App\Services\AudioConversionRules;
use App\Services\GatewayClientService;
use App\Services\GatewaySelectorService;
use App\Services\GatewayTokenService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class ConvertAudioTrackJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $conversionJobId) {}

    public function handle(
        AudioConversionRules $rules,
        GatewaySelectorService $gatewaySelector,
        GatewayTokenService $gatewayTokens,
        GatewayClientService $gateways,
    ): void {
        Cache::lock(self::lockKey($this->conversionJobId), $this->timeout + 60)->get(
            fn () => $this->convert($rules, $gatewaySelector, $gatewayTokens, $gateways)
        );
    }

    public static function lockKey(int $id): string
    {
        return "conversion_worker:{$id}";
    }

    private function convert(
        AudioConversionRules $rules,
        GatewaySelectorService $gatewaySelector,
        GatewayTokenService $gatewayTokens,
        GatewayClientService $gateways,
    ): void {
        $job = ConversionJob::with(['audioTrack.gatewayServer'])->find($this->conversionJobId);
        if (! $job || $job->status === 'completed' || $job->status === 'failed' || Cache::get("conversion_cancel:{$this->conversionJobId}")) {
            Cache::forget("conversion_cancel:{$this->conversionJobId}");

            return;
        }

        $track = $job->audioTrack;
        if (! $track || empty($track->file_path)) {
            $this->failJob($job, 'Kaynak ses dosyası bulunamadı.');

            return;
        }

        $selectedSource = $gatewaySelector->selectForModel($track);
        $targetGateway = $selectedSource['gateway'] ?? $gatewaySelector->selectForUpload();
        if (! $targetGateway) {
            $this->failJob($job, 'Dönüştürme işlemini yürütecek aktif bir Gateway sunucusu tanımlı değil.');

            return;
        }

        $claimed = ConversionJob::whereKey($job->id)->where(function ($query) {
            $query->where('status', 'queued')
                ->orWhere(fn ($processing) => $processing->where('status', 'processing')
                    ->where('started_at', '<=', now()->subSeconds($this->timeout)));
        })->update([
            'gateway_server_id' => $targetGateway->id,
            'status' => 'processing',
            'stage' => "Gateway kuyruğuna gönderiliyor ({$targetGateway->name})...",
            'progress' => 2,
            'started_at' => now(),
            'error_message' => null,
        ]);

        if (! $claimed) {
            return;
        }

        try {
            $cfg = AudioConversionRules::TARGET_CODECS[$job->target_codec] ?? null;
            if (! $cfg) {
                throw new RuntimeException("Desteklenmeyen hedef format: {$job->target_codec}");
            }

            $sourceSpecs = $rules->parseSourceSpecs($track);
            $bitrateKbps = $rules->parseBitrateKbps((string) $job->bitrate) ?? 192;
            $channelCount = $rules->parseChannelCount((string) $job->channels);
            $sourceFps = $rules->parseFps((string) ($job->source_fps ?: $sourceSpecs['fps_label']));
            $targetFps = $rules->parseFps((string) $job->fps_sync);
            $sampleRateHz = $rules->parseSampleRateHz((string) ($job->sample_rate ?: $sourceSpecs['sample_rate_label']));
            $remoteKey = 'convert/'.$job->output_file;

            $sourcePath = $selectedSource['file_path'] ?? $track->file_path;
            $sourceUrl = '';
            if ($selectedSource && $selectedSource['gateway']->id !== $targetGateway->id) {
                $issued = $gatewayTokens->issueDownloadUrl($selectedSource['gateway'], [
                    'uid' => (int) ($job->user_id ?? 0),
                    'kind' => 'track',
                    'path' => $selectedSource['file_path'],
                    'name' => $track->file_name ?: basename($selectedSource['file_path']),
                    'max_bps' => 0,
                    'max_conns' => 4,
                    'prio' => 100,
                    'exp' => now()->addHours(2)->timestamp,
                    'track_id' => (int) $track->id,
                ]);
                $sourceUrl = $issued['url'];
            }

            $priority = match ($job->queue_name) {
                'admin_convert' => 200,
                'vip_convert' => 150,
                default => 100,
            };

            $gateways->submitConvert($targetGateway, [
                'job_id' => (int) $job->id,
                'job_uuid' => (string) $job->uuid,
                'source_path' => (string) $sourcePath,
                'source_url' => $sourceUrl,
                'output_path' => $remoteKey,
                'callback_url' => url('/api/gateway/v1/callbacks/convert'),
                'priority' => $priority,
                'ffmpeg_codec' => (string) $cfg['ffmpeg_codec'],
                'ffmpeg_format' => (string) $cfg['ffmpeg_format'],
                'strict' => ! empty($cfg['strict']),
                'bitrate_kbps' => (int) $bitrateKbps,
                'channels' => (int) $channelCount,
                'sample_rate_hz' => (int) $sampleRateHz,
                'source_fps' => (float) $sourceFps,
                'target_fps' => (float) $targetFps,
                'delay_ms' => (int) $job->delay_ms,
                'duration_seconds' => (float) ($sourceSpecs['duration_seconds'] ?? 0),
            ]);

            $job->update([
                'stage' => "Gateway kuyruğunda ({$targetGateway->name})...",
                'progress' => 3,
            ]);
        } catch (Throwable $e) {
            Cache::forget("conversion_cancel:{$this->conversionJobId}");
            $this->failJob($job, $e->getMessage());
            report($e);
        }
    }

    public function failed(?Throwable $error): void
    {
        ConversionJob::whereKey($this->conversionJobId)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'stage' => 'Başarısız',
            'error_message' => 'Dönüştürme işi tamamlanamadı.',
        ]);
    }

    private function failJob(ConversionJob $job, string $message): void
    {
        ConversionJob::whereKey($job->id)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'stage' => 'Hata oluştu',
            'error_message' => mb_substr($message, 0, 1000),
        ]);
    }
}
