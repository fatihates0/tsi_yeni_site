<?php

namespace App\Jobs;

use App\Models\ConversionJob;
use App\Services\AudioConversionRules;
use App\Services\ExternalStorageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ConvertAudioTrackJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $conversionJobId) {}

    public function handle(
        AudioConversionRules $rules,
        ExternalStorageService $storage,
    ): void {
        @set_time_limit(0);

        $job = ConversionJob::with(['audioTrack.storageServer'])->find($this->conversionJobId);
        if (! $job || $job->status === 'completed' || $job->status === 'failed' || \Illuminate\Support\Facades\Cache::get("conversion_cancel:{$this->conversionJobId}")) {
            \Illuminate\Support\Facades\Cache::forget("conversion_cancel:{$this->conversionJobId}");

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

        $targetServer = $storage->pickRandomActive();
        if (! $targetServer) {
            $this->failJob($job, 'Dönüştürülen dosyanın yükleneceği aktif bir depolama sunucusu tanımlı değil.');

            return;
        }

        $job->update([
            'status' => 'processing',
            'stage' => 'Kaynak dosya hazırlanıyor...',
            'progress' => 2,
            'started_at' => now(),
            'error_message' => null,
        ]);

        $tmpInput = null;
        $tmpOutput = null;

        try {
            $sourceServer = $track->storageServer;
            if ($sourceServer && $sourceServer->driver === 's3') {
                // Read directly from presigned GET URL so the original object is never modified.
                $inputTarget = $storage->presignGetUrl($sourceServer, $track->file_path, 3600);
            } elseif ($sourceServer) {
                $job->update(['stage' => "Kaynak dosya indiriliyor ({$sourceServer->name})..."]);
                $tmpInput = $storage->downloadToTemp($sourceServer, $track->file_path);
                $inputTarget = $tmpInput;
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
            $tmpOutput = $tmpOutputBase . '.' . $cfg['ext'];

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
                    if (\Illuminate\Support\Facades\Cache::get("conversion_cancel:{$job->id}") || ! ConversionJob::whereKey($job->id)->exists()) {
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

            if ($cancelled || \Illuminate\Support\Facades\Cache::get("conversion_cancel:{$job->id}") || ! ConversionJob::whereKey($job->id)->exists()) {
                return;
            }

            if (! $process->isSuccessful() || ! is_file($tmpOutput) || filesize($tmpOutput) === 0) {
                $errOut = trim($process->getErrorOutput());
                throw new RuntimeException('FFmpeg dönüştürme hatası: ' . ($errOut !== '' ? mb_substr($errOut, 0, 500) : 'Çıktı oluşturulamadı.'));
            }

            $outputSize = (int) filesize($tmpOutput);
            $remoteKey = 'convert/' . $job->output_file;

            $job->update([
                'stage' => "Depolama sunucusuna yükleniyor ({$targetServer->name})...",
                'progress' => 92,
            ]);

            if (\Illuminate\Support\Facades\Cache::get("conversion_cancel:{$job->id}") || ! ConversionJob::whereKey($job->id)->exists()) {
                return;
            }

            $uploadResult = $storage->upload($targetServer, $tmpOutput, $remoteKey, 'application/octet-stream');

            $job->update([
                'storage_server_id' => $targetServer->id,
                'output_path' => $uploadResult['path'],
                'output_public_url' => $uploadResult['public_url'],
                'output_size_bytes' => $outputSize,
                'estimated_size' => $this->formatBytes($outputSize),
                'status' => 'completed',
                'stage' => 'Tamamlandı',
                'progress' => 100,
                'completed_at' => now(),
                'expires_at' => now()->addDays(7),
            ]);

            // Deduct VIP conversion usage ONLY on successful completion, atomically once.
            if ($job->user_id && ! $job->usage_counted) {
                \Illuminate\Support\Facades\DB::transaction(function () use ($job) {
                    $locked = ConversionJob::where('id', $job->id)->lockForUpdate()->first();
                    if ($locked && ! $locked->usage_counted && $locked->user_id) {
                        $user = \App\Models\User::find($locked->user_id);
                        if ($user && $user->role !== 'admin') {
                            app(\App\Services\VipAccessService::class)->incrementUsageAtomic($user, 'convert');
                        }
                        $locked->update(['usage_counted' => true]);
                    }
                });
            }
        } catch (Throwable $e) {
            $this->failJob($job, $e->getMessage());
            report($e);
        } finally {
            \Illuminate\Support\Facades\Cache::forget("conversion_cancel:{$this->conversionJobId}");
            if ($tmpInput && is_file($tmpInput)) {
                @unlink($tmpInput);
            }
            if ($tmpOutput && is_file($tmpOutput)) {
                @unlink($tmpOutput);
            }
        }
    }

    private function failJob(ConversionJob $job, string $message): void
    {
        $job->update([
            'status' => 'failed',
            'stage' => 'Hata oluştu',
            'error_message' => mb_substr($message, 0, 1000),
        ]);
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024) . ' KB';
        }

        return $bytes . ' B';
    }
}
