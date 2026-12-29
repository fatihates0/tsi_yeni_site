<?php

namespace App\Services\Subtitles;

use Illuminate\Support\Facades\Process;
use RuntimeException;

class SubtitleSupEngine
{
    public function capabilities(): array
    {
        $se = $this->resolveSubtitleEditBinary() !== null;
        $pgsrip = $this->resolveBinary((string) config('subtitle_converter.binaries.pgsrip', 'pgsrip')) !== null;
        $bdsup = $this->resolveBinary((string) config('subtitle_converter.binaries.bdsup2sub', 'bdsup2sub++')) !== null;
        $ass2bdn = $this->resolveBinary((string) config('subtitle_converter.binaries.ass2bdnxml', 'ass2bdnxml')) !== null;

        return [
            'sup_encode' => $se || ($ass2bdn && $bdsup),
            'sup_decode' => $pgsrip || $se,
            'sup_retime' => $bdsup || $se,
            'binaries' => [
                'subtitle_edit' => $se,
                'pgsrip' => $pgsrip,
                'bdsup2sub' => $bdsup,
                'ass2bdnxml' => $ass2bdn,
            ],
        ];
    }

    public function convertAssToSup(
        string $assPath,
        string $supOutputPath,
        string $resolution = '1920x1080',
        string $fps = '23.976',
    ): void {
        $timeout = (int) config('subtitle_converter.process_timeout', 300);
        $seBin = $this->resolveSubtitleEditBinary();
        $ass2bdnBin = $this->resolveBinary((string) config('subtitle_converter.binaries.ass2bdnxml', 'ass2bdnxml'));
        $bdsupBin = $this->resolveBinary((string) config('subtitle_converter.binaries.bdsup2sub', 'bdsup2sub++'));

        if ($seBin !== null) {
            $isSeConv = str_contains(strtolower(basename($seBin)), 'seconv');
            $command = $isSeConv
                ? [
                    $seBin,
                    $assPath,
                    'bluraysup',
                    "--resolution:{$resolution}",
                    "--fps:{$fps}",
                    "--output-filename:{$supOutputPath}",
                ]
                : [
                    $seBin,
                    '/convert',
                    $assPath,
                    'Blu-raysup',
                    "/resolution:{$resolution}",
                    "/fps:{$fps}",
                    "/outputfilename:{$supOutputPath}",
                ];

            $result = Process::timeout($timeout)->run($command);

            if ($result->successful() && is_file($supOutputPath) && filesize($supOutputPath) > 0) {
                return;
            }

            throw new RuntimeException('Subtitle Edit SUP dönüştürmesi başarısız oldu: '.trim($result->errorOutput() ?: $result->output()));
        }

        if ($ass2bdnBin !== null && $bdsupBin !== null) {
            $workDir = dirname($supOutputPath);
            $bdnXml = $workDir.'/bdn.xml';
            $videoFormat = match ($resolution) {
                '3840x2160' => '2160p',
                '1280x720' => '720p',
                default => '1080p',
            };

            $r1 = Process::timeout($timeout)->run([
                $ass2bdnBin,
                '-f', $fps,
                '-v', $videoFormat,
                '-o', $bdnXml,
                $assPath,
            ]);

            if (! $r1->successful() || ! is_file($bdnXml)) {
                throw new RuntimeException('ass2bdnxml çalıştırılamadı: '.trim($r1->errorOutput() ?: $r1->output()));
            }

            $r2 = Process::timeout($timeout)->run([
                $bdsupBin,
                '-o', $supOutputPath,
                $bdnXml,
            ]);

            if ($r2->successful() && is_file($supOutputPath) && filesize($supOutputPath) > 0) {
                return;
            }

            throw new RuntimeException('bdsup2sub++ SUP paketlemesi başarısız oldu: '.trim($r2->errorOutput() ?: $r2->output()));
        }

        throw new RuntimeException(
            'Sunucuda .sup (Blu-ray PGS) üretimi için Subtitle Edit CLI (seconv) veya ass2bdnxml + bdsup2sub++ kurulu değil. Yönetim → Ayarlar → Yedekleme & Sunucu Araçları bölümünden otomatik kurabilirsiniz.'
        );
    }

    public function extractSupToSrt(
        string $supPath,
        string $srtOutputPath,
        string $ocrLanguage = 'tur',
    ): void {
        $timeout = (int) config('subtitle_converter.process_timeout', 300);
        $pgsripBin = $this->resolveBinary((string) config('subtitle_converter.binaries.pgsrip', 'pgsrip'));
        $seBin = $this->resolveSubtitleEditBinary();

        if ($pgsripBin !== null) {
            $result = Process::timeout($timeout)->run([
                $pgsripBin,
                '--language', $ocrLanguage,
                '--force',
                $supPath,
            ]);

            if ($result->successful()) {
                $stem = pathinfo($supPath, PATHINFO_FILENAME);
                $dir = dirname($supPath);
                $candidates = [
                    "{$dir}/{$stem}.{$ocrLanguage}.srt",
                    "{$dir}/{$stem}.srt",
                ];

                foreach ($candidates as $candidate) {
                    if (is_file($candidate) && filesize($candidate) > 0) {
                        @rename($candidate, $srtOutputPath);
                        if (is_file($srtOutputPath)) {
                            return;
                        }
                    }
                }
            }
        }

        if ($seBin !== null) {
            $isSeConv = str_contains(strtolower(basename($seBin)), 'seconv');
            $command = $isSeConv
                ? [
                    $seBin,
                    $supPath,
                    'subrip',
                    '--ocr-engine:tesseract',
                    "--output-filename:{$srtOutputPath}",
                ]
                : [
                    $seBin,
                    '/convert',
                    $supPath,
                    'srt',
                    '/ocrengine:Tesseract',
                    "/outputfilename:{$srtOutputPath}",
                ];

            $result = Process::timeout($timeout)->run($command);

            if ($result->successful() && is_file($srtOutputPath) && filesize($srtOutputPath) > 0) {
                return;
            }

            throw new RuntimeException('Subtitle Edit OCR işlemi başarısız oldu: '.trim($result->errorOutput() ?: $result->output()));
        }

        throw new RuntimeException(
            'Sunucuda .sup OCR okuma için pgsrip veya Subtitle Edit CLI (seconv) kurulu değil. Yönetim → Ayarlar → Yedekleme & Sunucu Araçları bölümünden otomatik kurabilirsiniz.'
        );
    }

    public function retimeSup(
        string $supInputPath,
        string $supOutputPath,
        string $sourceFps,
        string $targetFps,
        int $delayMs,
        string $resolution = '1920x1080',
        string $ocrLanguage = 'tur',
    ): void {
        $timeout = (int) config('subtitle_converter.process_timeout', 300);
        $bdsupBin = $this->resolveBinary((string) config('subtitle_converter.binaries.bdsup2sub', 'bdsup2sub++'));

        if ($bdsupBin !== null) {
            $args = [
                $bdsupBin,
                '-o', $supOutputPath,
                '--fps-source', $sourceFps,
                '--fps-target', $targetFps,
            ];

            if ($delayMs !== 0) {
                $args[] = '--delay';
                $args[] = (string) $delayMs;
            }

            $args[] = $supInputPath;

            $result = Process::timeout($timeout)->run($args);
            if ($result->successful() && is_file($supOutputPath) && filesize($supOutputPath) > 0) {
                return;
            }

            throw new RuntimeException('bdsup2sub++ zamanlama güncellemesi başarısız oldu: '.trim($result->errorOutput() ?: $result->output()));
        }

        // Fallback: OCR -> Transform -> Re-encode ASS -> SUP
        $workDir = dirname($supOutputPath);
        $tempSrt = $workDir.'/ocr_temp.srt';
        $tempAss = $workDir.'/retimed_temp.ass';

        $this->extractSupToSrt($supInputPath, $tempSrt, $ocrLanguage);
        $processor = app(SubtitleTextProcessor::class);
        $cues = $processor->parse((string) file_get_contents($tempSrt), 'srt');
        $transformed = $processor->transform(
            $cues,
            $processor->resolveFps($sourceFps),
            $processor->resolveFps($targetFps),
            $delayMs,
        );
        file_put_contents($tempAss, $processor->export($transformed, 'ass', ['resolution' => $resolution]));
        $this->convertAssToSup($tempAss, $supOutputPath, $resolution, $targetFps);
    }

    private function resolveSubtitleEditBinary(): ?string
    {
        $configured = (string) config('subtitle_converter.binaries.subtitle_edit', 'subtitleedit');
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';

        $localCandidates = [
            storage_path("app/bin/subtitleedit/seconv{$ext}"),
            storage_path("app/bin/seconv{$ext}"),
            storage_path("app/bin/subtitleedit/SubtitleEdit{$ext}"),
            storage_path("app/bin/SubtitleEdit{$ext}"),
        ];

        foreach ($localCandidates as $path) {
            if (is_file($path) && (PHP_OS_FAMILY === 'Windows' || is_executable($path))) {
                return $path;
            }
        }

        return $this->resolveBinary('seconv') ?? $this->resolveBinary($configured);
    }

    private function resolveBinary(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        if (str_contains($binary, DIRECTORY_SEPARATOR) || str_contains($binary, '/')) {
            return is_file($binary) ? $binary : null;
        }

        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $localBin = storage_path('app/bin/'.$binary.$ext);
        if (is_file($localBin) && (PHP_OS_FAMILY === 'Windows' || is_executable($localBin))) {
            return $localBin;
        }

        $cmd = PHP_OS_FAMILY === 'Windows' ? ['where', $binary] : ['which', $binary];
        $res = Process::timeout(5)->run($cmd);
        if ($res->successful()) {
            $found = trim(strtok($res->output(), "\r\n"));

            return ($found !== '' && is_file($found)) ? $found : $binary;
        }

        return null;
    }
}
