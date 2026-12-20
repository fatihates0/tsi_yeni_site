<?php

namespace App\Jobs;

use App\Models\ConversionJob;
use App\Models\User;
use App\Services\AudioConversionRules;
use App\Services\GatewayClientService;
use App\Services\GatewaySelectorService;
use App\Services\GatewayTokenService;
use App\Services\VipAccessService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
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
        @set_time_limit(0);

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

        $ffmpeg = $rules->resolveFfmpeg();
        if (! $ffmpeg) {
            $this->failJob($job, 'Sunucuda FFmpeg kurulu değil.');

            return;
        }

        $targetGateway = $gatewaySelector->selectForUpload();
        if (! $targetGateway) {
            $this->failJob($job, 'Dönüştürülen dosyanın yükleneceği aktif bir Gateway sunucusu tanımlı değil.');

            return;
        }

        $claimed = ConversionJob::whereKey($job->id)->where(function ($query) {
            $query->where('status', 'queued')
                ->orWhere(fn ($processing) => $processing->where('status', 'processing')
                    ->where('started_at', '<=', now()->subSeconds($this->timeout)));
        })->update([
            'status' => 'processing',
            'stage' => 'Kaynak dosya hazırlanıyor...',
            'progress' => 2,
            'started_at' => now(),
            'error_message' => null,
        ]);

        if (! $claimed) {
            return;
        }

        $tmpInput = null;
        $tmpOutput = null;
        $uploadedPath = null;

        try {
            $selectedSource = $gatewaySelector->selectForModel($track);
            if ($selectedSource) {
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
                $inputTarget = $issued['url'];
            } else {
                $inputTarget = Storage::disk('local')->path($track->file_path);
                if (! is_file($inputTarget)) {
                    throw new RuntimeException('Yerel kaynak ses dosyası bulunamadı.');
                }
            }

            $cfg = AudioConversionRules::TARGET_CODECS[$job->target_codec] ?? null;
            if (! $cfg) {
                throw new RuntimeException("Desteklenmeyen hedef format: {$job->target_codec}");
            }

            $sourceSpecs = $rules->parseSourceSpecs($track);
            $bitrateKbps = $rules->parseBitrateKbps((string) $job->bitrate) ?? 192;
            $channelCount = $rules->parseChannelCount((string) $job->channels);
            $sourceFps = $rules->parseFps((string) ($job->source_fps ?: $sourceSpecs['fps_label']));
            $targetFps = $rules->parseFps((string) $job->fps_sync);
            $durationUs = ($sourceSpecs['duration_seconds'] ?? 0) > 0
                ? $sourceSpecs['duration_seconds'] * ($sourceFps / max(1.0, $targetFps)) * 1_000_000
                : 0;

            $tmpOutputBase = tempnam(sys_get_temp_dir(), 'tsi_conv_');
            if ($tmpOutputBase === false) {
                throw new RuntimeException('Geçici çıktı dosyası oluşturulamadı.');
            }
            @unlink($tmpOutputBase);
            $tmpOutput = $tmpOutputBase.'.'.$cfg['ext'];

            $args = $rules->buildFfmpegArgs(
                $ffmpeg,
                $inputTarget,
                $tmpOutput,
                $cfg,
                $bitrateKbps,
                $channelCount,
                $rules->parseSampleRateHz((string) ($job->sample_rate ?: $sourceSpecs['sample_rate_label'])),
                $sourceFps,
                $targetFps,
                (int) $job->delay_ms,
            );

            $job->update([
                'stage' => 'Dönüştürülüyor...',
                'progress' => 5,
                'ffmpeg_command' => implode(' ', array_map('escapeshellarg', $args)),
            ]);

            $lastUpdate = 0.0;
            $lastCancelCheck = 0.0;
            $cancelled = false;
            $process = new Process($args);
            $process->setTimeout(1800);
            $process->run(function ($type, $buffer) use ($job, $durationUs, &$lastUpdate, &$lastCancelCheck, &$cancelled, $process) {
                $now = microtime(true);

                if ($now - $lastCancelCheck >= 1.0) {
                    $lastCancelCheck = $now;
                    if (Cache::get("conversion_cancel:{$job->id}") || ! ConversionJob::whereKey($job->id)->exists()) {
                        $cancelled = true;
                        $process->stop(0, 9);

                        return;
                    }
                }

                if ($type === Process::OUT && $durationUs > 0 && preg_match('/out_time_us=(\d+)/', $buffer, $m)) {
                    if ($now - $lastUpdate >= 0.8) {
                        $lastUpdate = $now;
                        $pct = (int) min(88, max(5, round(((float) $m[1] / $durationUs) * 83) + 5));
                        $job->update(['progress' => $pct]);
                    }
                }
            });

            if ($cancelled || Cache::get("conversion_cancel:{$job->id}") || ! ConversionJob::whereKey($job->id)->exists()) {
                return;
            }

            if (! $process->isSuccessful() || ! is_file($tmpOutput) || filesize($tmpOutput) === 0) {
                $errOut = trim($process->getErrorOutput());
                throw new RuntimeException('FFmpeg dönüştürme hatası: '.($errOut !== '' ? mb_substr($errOut, 0, 500) : 'Çıktı oluşturulamadı.'));
            }

            $outputSize = (int) filesize($tmpOutput);
            $remoteKey = 'convert/'.$job->output_file;

            $job->update([
                'stage' => "Gateway sunucusuna yükleniyor ({$targetGateway->name})...",
                'progress' => 92,
            ]);

            if (Cache::get("conversion_cancel:{$job->id}") || ! ConversionJob::whereKey($job->id)->exists()) {
                return;
            }

            $gateways->uploadFile($targetGateway, $tmpOutput, $remoteKey, $job->output_file);
            $uploadedPath = $remoteKey;

            $completed = DB::transaction(function () use ($job, $targetGateway, $remoteKey, $outputSize) {
                $user = $job->user_id ? User::whereKey($job->user_id)->lockForUpdate()->first() : null;
                $locked = ConversionJob::whereKey($job->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'processing') {
                    return false;
                }

                if ($user && $user->role !== 'admin' && ! $locked->usage_counted) {
                    app(VipAccessService::class)->incrementUsageAtomic($user, 'convert');
                }
                $locked->update([
                    'gateway_server_id' => $targetGateway->id,
                    'output_path' => $remoteKey,
                    'output_public_url' => null,
                    'output_size_bytes' => $outputSize,
                    'estimated_size' => $this->formatBytes($outputSize),
                    'status' => 'completed',
                    'stage' => 'Tamamlandı',
                    'progress' => 100,
                    'completed_at' => now(),
                    'expires_at' => now()->addDays(7),
                    'usage_counted' => true,
                ]);

                return true;
            }, 3);

            if (! $completed) {
                $gateways->deleteFile($targetGateway, ['path' => $remoteKey]);
            }
        } catch (Throwable $e) {
            if ($uploadedPath && ! ConversionJob::whereKey($job->id)->where('status', 'completed')->exists()) {
                try {
                    $gateways->deleteFile($targetGateway, ['path' => $uploadedPath]);
                } catch (Throwable) {
                }
            }
            $this->failJob($job, $e->getMessage());
            report($e);
        } finally {
            Cache::forget("conversion_cancel:{$this->conversionJobId}");
            if ($tmpInput && is_file($tmpInput)) {
                @unlink($tmpInput);
            }
            if ($tmpOutput && is_file($tmpOutput)) {
                @unlink($tmpOutput);
            }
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

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024).' KB';
        }

        return $bytes.' B';
    }
}
