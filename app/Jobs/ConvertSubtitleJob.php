<?php

namespace App\Jobs;

use App\Models\SubtitleConversionJob;
use App\Models\TrackSubtitle;
use App\Services\MediaDownloadService;
use App\Services\Subtitles\SubtitleSupEngine;
use App\Services\Subtitles\SubtitleTextProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ConvertSubtitleJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $subtitleConversionJobId) {}

    public function handle(
        SubtitleTextProcessor $processor,
        SubtitleSupEngine $supEngine,
        MediaDownloadService $downloads,
    ): void {
        Cache::lock(self::lockKey($this->subtitleConversionJobId), $this->timeout + 60)->get(
            fn () => $this->process($processor, $supEngine, $downloads)
        );
    }

    public static function lockKey(int $id): string
    {
        return "subtitle_conversion_worker:{$id}";
    }

    public static function cancelKey(int $id): string
    {
        return "subtitle_conversion_cancel:{$id}";
    }

    private function process(
        SubtitleTextProcessor $processor,
        SubtitleSupEngine $supEngine,
        MediaDownloadService $downloads,
    ): void {
        $job = SubtitleConversionJob::with(['trackSubtitle.gatewayServer', 'trackSubtitle.audioTrack', 'user'])
            ->find($this->subtitleConversionJobId);

        if (! $job || in_array($job->status, ['completed', 'failed'], true) || Cache::get(self::cancelKey($this->subtitleConversionJobId))) {
            Cache::forget(self::cancelKey($this->subtitleConversionJobId));

            return;
        }

        $claimed = SubtitleConversionJob::whereKey($job->id)
            ->where('status', 'queued')
            ->update([
                'status' => 'processing',
                'stage' => 'Altyazı kaynağı hazırlanıyor...',
                'progress' => 10,
                'started_at' => now(),
                'error_message' => null,
            ]);

        if (! $claimed) {
            return;
        }

        $workDir = Storage::disk('local')->path("tmp/subtitle-jobs/{$job->uuid}");
        File::ensureDirectoryExists($workDir);

        try {
            $localSourcePath = $this->resolveSourceFile($job, $workDir, $downloads);

            $sourceFormat = strtolower($job->source_format);
            $targetFormat = strtolower($job->target_format);
            $sourceFpsNum = $processor->resolveFps($job->source_fps);
            $targetFpsNum = $processor->resolveFps($job->target_fps);
            $resolution = $job->sup_resolution ?: '1920x1080';
            $ocrLang = $job->ocr_language ?: 'tur';

            $finalLocalRelative = "subtitle-conversions/{$job->uuid}/{$job->output_file}";
            $finalLocalAbsolute = Storage::disk('local')->path($finalLocalRelative);
            File::ensureDirectoryExists(dirname($finalLocalAbsolute));

            if ($sourceFormat === 'sup' && $targetFormat === 'sup') {
                $job->update(['stage' => 'SUP zamanlaması ve FPS güncelleniyor...', 'progress' => 45]);
                $supEngine->retimeSup(
                    $localSourcePath,
                    $finalLocalAbsolute,
                    $job->source_fps,
                    $job->target_fps,
                    (int) $job->delay_ms,
                    $resolution,
                    $ocrLang,
                );
            } elseif ($sourceFormat === 'sup') {
                $job->update(['stage' => 'SUP altyazı OCR ile metne dönüştürülüyor...', 'progress' => 35]);
                $ocrSrtPath = $workDir.'/ocr_extracted.srt';
                $supEngine->extractSupToSrt($localSourcePath, $ocrSrtPath, $ocrLang);

                $job->update(['stage' => 'FPS ve gecikme uygulanıyor...', 'progress' => 75]);
                $cues = $processor->parse((string) file_get_contents($ocrSrtPath), 'srt');
                $transformed = $processor->transform($cues, $sourceFpsNum, $targetFpsNum, (int) $job->delay_ms);
                $outputContent = $processor->export($transformed, $targetFormat, [
                    'resolution' => $resolution,
                    'title' => $job->source_title,
                ]);
                file_put_contents($finalLocalAbsolute, $outputContent);
            } elseif ($targetFormat === 'sup') {
                $job->update(['stage' => 'Zamanlama ve stil (ASS) hazırlanıyor...', 'progress' => 35]);
                $cues = $processor->parse((string) file_get_contents($localSourcePath), $sourceFormat);
                $transformed = $processor->transform($cues, $sourceFpsNum, $targetFpsNum, (int) $job->delay_ms);
                $styledAss = $processor->export($transformed, 'ass', [
                    'resolution' => $resolution,
                    'title' => $job->source_title,
                ]);

                $assPath = $workDir.'/styled_input.ass';
                file_put_contents($assPath, $styledAss);

                $job->update(['stage' => 'Blu-ray SUP (PGS) render ediliyor...', 'progress' => 65]);
                $supEngine->convertAssToSup($assPath, $finalLocalAbsolute, $resolution, $job->target_fps);
            } else {
                $job->update(['stage' => 'Altyazı işleniyor (FPS & Delay & Format)...', 'progress' => 50]);
                $cues = $processor->parse((string) file_get_contents($localSourcePath), $sourceFormat);
                $transformed = $processor->transform($cues, $sourceFpsNum, $targetFpsNum, (int) $job->delay_ms);
                $outputContent = $processor->export($transformed, $targetFormat, [
                    'resolution' => $resolution,
                    'title' => $job->source_title,
                ]);
                file_put_contents($finalLocalAbsolute, $outputContent);
            }

            if (Cache::get(self::cancelKey($job->id))) {
                Cache::forget(self::cancelKey($job->id));
                if (is_file($finalLocalAbsolute)) {
                    @unlink($finalLocalAbsolute);
                }

                return;
            }

            if (! is_file($finalLocalAbsolute) || filesize($finalLocalAbsolute) === 0) {
                throw new RuntimeException('Dönüştürülmüş altyazı dosyası oluşturulamadı.');
            }

            $retentionDays = max(1, (int) config('subtitle_converter.retention_days', 7));

            $job->update([
                'status' => 'completed',
                'stage' => 'Tamamlandı',
                'progress' => 100,
                'output_path' => $finalLocalRelative,
                'output_size_bytes' => (int) filesize($finalLocalAbsolute),
                'completed_at' => now(),
                'expires_at' => now()->addDays($retentionDays),
            ]);
        } catch (Throwable $e) {
            $this->failJob($job, $e->getMessage());
            report($e);
        } finally {
            File::deleteDirectory($workDir);
            if (! empty($job->source_temp_path)) {
                Storage::disk('local')->delete($job->source_temp_path);
                $job->update(['source_temp_path' => null]);
            }
        }
    }

    private function resolveSourceFile(
        SubtitleConversionJob $job,
        string $workDir,
        MediaDownloadService $downloads,
    ): string {
        if (! empty($job->source_temp_path) && Storage::disk('local')->exists($job->source_temp_path)) {
            return Storage::disk('local')->path($job->source_temp_path);
        }

        $subtitle = $job->trackSubtitle;
        if (! $subtitle instanceof TrackSubtitle || empty($subtitle->file_path)) {
            throw new RuntimeException('Kaynak altyazı dosyası bulunamadı.');
        }

        if ($job->user) {
            $gatewayDownload = $downloads->issueSubtitleGatewayDownload($job->user, $subtitle);
            if ($gatewayDownload !== null) {
                $localPath = $workDir.'/source.'.$job->source_format;
                $response = Http::timeout(120)->sink($localPath)->get($gatewayDownload['url']);
                if ($response->failed() || ! is_file($localPath)) {
                    throw new RuntimeException('Gateway sunucusundan altyazı dosyası indirilemedi.');
                }

                return $localPath;
            }
        }

        if (Storage::disk('local')->exists($subtitle->file_path)) {
            return Storage::disk('local')->path($subtitle->file_path);
        }

        throw new RuntimeException('Kaynak altyazı dosyasına erişilemedi.');
    }

    public function failed(?Throwable $error): void
    {
        SubtitleConversionJob::whereKey($this->subtitleConversionJobId)
            ->whereIn('status', ['queued', 'processing'])
            ->update([
                'status' => 'failed',
                'stage' => 'Başarısız',
                'error_message' => mb_substr($error?->getMessage() ?? 'Altyazı dönüştürme işi tamamlanamadı.', 0, 1000),
            ]);
    }

    private function failJob(SubtitleConversionJob $job, string $message): void
    {
        SubtitleConversionJob::whereKey($job->id)
            ->whereIn('status', ['queued', 'processing'])
            ->update([
                'status' => 'failed',
                'stage' => 'Hata oluştu',
                'error_message' => mb_substr($message, 0, 1000),
            ]);
    }
}
