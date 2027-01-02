<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

class AudioProbeService
{
    public function __construct(private readonly PurePhpAudioParser $pureParser = new PurePhpAudioParser) {}

    public function resolveFfprobe(): ?string
    {
        $binName = PHP_OS_FAMILY === 'Windows' ? 'ffprobe.exe' : 'ffprobe';
        $localBin = storage_path('app/bin/'.$binName);
        if (is_file($localBin) && (PHP_OS_FAMILY === 'Windows' || is_executable($localBin))) {
            return $localBin;
        }

        if (! function_exists('proc_open')) {
            return null;
        }

        $check = PHP_OS_FAMILY === 'Windows' ? ['where', 'ffprobe'] : ['which', 'ffprobe'];
        try {
            $proc = new Process($check);
            $proc->setTimeout(5);
            $proc->run();
            if ($proc->isSuccessful()) {
                $path = trim(strtok($proc->getOutput(), "\r\n"));
                if ($path !== '' && is_file($path)) {
                    return $path;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    public function probe(string $absolutePathOrUrl, string $originalFileName, ?int $knownFileSizeBytes = null): array
    {
        $isRemote = (bool) preg_match('#^https?://#i', $absolutePathOrUrl);
        if (! $isRemote && ! is_file($absolutePathOrUrl)) {
            throw new RuntimeException('Yüklenen ses dosyası okunamadı.');
        }

        $ffprobe = $this->resolveFfprobe();
        if ($ffprobe !== null) {
            try {
                return $this->probeWithFfprobe($ffprobe, $absolutePathOrUrl, $originalFileName, $knownFileSizeBytes, $isRemote);
            } catch (RuntimeException $e) {
                if ($isRemote) {
                    throw $e;
                }
                // Fall through to pure-PHP parser for local elementary streams
            }
        }

        if (! $isRemote) {
            $parsed = $this->pureParser->parse($absolutePathOrUrl, false);
            if ($parsed !== null) {
                return $this->buildResultFromPureParser($parsed, $originalFileName, $knownFileSizeBytes);
            }
        }

        throw new RuntimeException("'{$originalFileName}' dosyası analiz edilemedi. ffprobe bulunamadı ve bu dosya biçimi saf PHP ayrıştırıcıyla desteklenmiyor.");
    }

    private function buildResultFromPureParser(array $parsed, string $originalFileName, ?int $knownFileSizeBytes): array
    {
        $fileSizeBytes = ($knownFileSizeBytes && $knownFileSizeBytes > 0)
            ? $knownFileSizeBytes
            : (int) $parsed['size_bytes'];
        $bitrateBps = (int) $parsed['bitrate_bps'];
        $bitrateText = $bitrateBps > 0 ? ((int) round($bitrateBps / 1000)).' kbps' : 'VBR';
        $durationSec = (float) $parsed['duration_sec'];
        $durationMinutes = $durationSec > 0 ? max(1, (int) round($durationSec / 60)) : null;

        $sampleRateKhz = ((int) $parsed['sample_rate']) / 1000;
        $sampleRateText = (fmod($sampleRateKhz, 1.0) === 0.0 ? (int) $sampleRateKhz : round($sampleRateKhz, 1)).' kHz';
        $hints = $this->parseFileNameHints($originalFileName);

        return [
            'title' => "{$parsed['channels']} {$parsed['codec']}".($bitrateBps > 0 ? " ({$bitrateText})" : ''),
            'codec' => $parsed['codec'],
            'channels' => $parsed['channels'],
            'bitrate' => $bitrateText,
            'sample_rate' => $sampleRateText,
            'duration_minutes' => $durationMinutes,
            'duration_text' => $durationSec > 0 ? $this->formatDuration($durationSec) : null,
            'file_size_text' => $this->formatBytes($fileSizeBytes),
            'fps' => $hints['fps'],
            'source_release' => $hints['source_release'],
            'season_number' => $hints['season_number'],
            'episode_number' => $hints['episode_number'],
            'episode_code' => $hints['episode_code'],
        ];
    }

    private function probeWithFfprobe(
        string $ffprobe,
        string $absolutePathOrUrl,
        string $originalFileName,
        ?int $knownFileSizeBytes,
        bool $isRemote
    ): array {
        $args = [
            $ffprobe,
            '-v', 'quiet',
            '-print_format', 'json',
        ];
        if (! $isRemote) {
            $args[] = '-analyzeduration';
            $args[] = '2147483647';
            $args[] = '-probesize';
            $args[] = '2147483647';
        }
        $args[] = '-show_format';
        $args[] = '-show_streams';
        $args[] = $absolutePathOrUrl;
        $process = new Process($args);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Ses dosyası analiz edilemedi (ffprobe hatası). Geçerli bir ses dosyası yükleyin.');
        }

        $json = json_decode($process->getOutput(), true);
        if (! is_array($json)) {
            throw new RuntimeException('Ses dosyası meta verisi çözümlenemedi.');
        }

        $streams = $json['streams'] ?? [];
        $audioStream = null;
        foreach ($streams as $stream) {
            if (($stream['codec_type'] ?? '') === 'audio') {
                $audioStream = $stream;
                break;
            }
        }

        if (! $audioStream || empty($audioStream['sample_rate']) || (int) ($audioStream['channels'] ?? 0) <= 0) {
            throw new RuntimeException("'{$originalFileName}' dosyasında geçerli bir ses akışı bulunamadı.");
        }

        $format = $json['format'] ?? [];
        $probeSizeBytes = (int) ($format['size'] ?? 0);
        if ($probeSizeBytes <= 0 && ! $isRemote) {
            $probeSizeBytes = (int) (filesize($absolutePathOrUrl) ?: 0);
        }
        $fileSizeBytes = ($knownFileSizeBytes && $knownFileSizeBytes > 0)
            ? $knownFileSizeBytes
            : $probeSizeBytes;

        $codec = $this->detectCodec($audioStream);
        $channels = $this->detectChannels($audioStream);
        $probeDurationSec = (float) ($audioStream['duration'] ?? $format['duration'] ?? 0);

        // Blu-ray Disc E-AC-3 JOC/Atmos streams pair a 640k AC3 core with a dependent E-AC-3 substream;
        // ffprobe often inspects only the AC3 core frame and underreports codec/bitrate/channels/duration.
        if (($codec === 'AC3' || $codec === 'E-AC3') && ! $isRemote) {
            $parsed = $this->pureParser->parse($absolutePathOrUrl, false);
            if ($parsed !== null && str_starts_with($parsed['codec'], 'E-AC3')) {
                if ($codec === 'AC3' || $parsed['codec'] === 'E-AC3 Atmos') {
                    return $this->buildResultFromPureParser($parsed, $originalFileName, $knownFileSizeBytes);
                }
            }
        }

        $bitrateBps = (int) ($audioStream['bit_rate'] ?? $format['bit_rate'] ?? 0);
        $measuredVbr = false;
        if ($bitrateBps <= 0 && $probeDurationSec > 0 && $probeSizeBytes > 0) {
            $bitrateBps = (int) round(($probeSizeBytes * 8) / $probeDurationSec);
        }
        if ($bitrateBps <= 0 && ! $isRemote) {
            $measured = $this->measureBitrateFromPackets($absolutePathOrUrl);
            if ($measured > 0) {
                $bitrateBps = $measured;
                $measuredVbr = true;
            }
        }
        $bitrateText = $bitrateBps > 0
            ? (($measuredVbr ? '~' : '').((int) round($bitrateBps / 1000)).' kbps')
            : 'VBR';

        $isPartialSample = $knownFileSizeBytes && $probeSizeBytes > 0 && $knownFileSizeBytes > ($probeSizeBytes * 1.1);
        $durationSec = ($isPartialSample && $bitrateBps > 0)
            ? (($knownFileSizeBytes * 8) / $bitrateBps)
            : $probeDurationSec;
        $durationMinutes = $durationSec > 0 ? max(1, (int) round($durationSec / 60)) : null;

        $sampleRateHz = (int) ($audioStream['sample_rate'] ?? 48000);
        $sampleRateKhz = $sampleRateHz / 1000;
        $sampleRateText = (fmod($sampleRateKhz, 1.0) === 0.0 ? (int) $sampleRateKhz : round($sampleRateKhz, 1)).' kHz';

        $fileSizeText = $this->formatBytes($fileSizeBytes);
        $title = "{$channels} {$codec}".($bitrateBps > 0 ? " ({$bitrateText})" : '');

        $hints = $this->parseFileNameHints($originalFileName);

        return [
            'title' => $title,
            'codec' => $codec,
            'channels' => $channels,
            'bitrate' => $bitrateText,
            'sample_rate' => $sampleRateText,
            'duration_minutes' => $durationMinutes,
            'duration_text' => $durationSec > 0 ? $this->formatDuration($durationSec) : null,
            'file_size_text' => $fileSizeText,
            'fps' => $hints['fps'],
            'source_release' => $hints['source_release'],
            'season_number' => $hints['season_number'],
            'episode_number' => $hints['episode_number'],
            'episode_code' => $hints['episode_code'],
        ];
    }

    /**
     * Scans every packet in the entire file/URL using O(1) streaming memory
     * to compute exact average bitrate and exact duration for VBR streams (TrueHD/MLP/DTS-HD).
     *
     * @return array{bitrate: string, duration_minutes: int, duration_text: string}
     */
    public function probeFullExact(
        string $pathOrUrl,
        ?int $knownFileSizeBytes = null,
        ?callable $onProgress = null,
        ?callable $shouldCancel = null,
    ): array {
        $isRemote = (bool) preg_match('#^https?://#i', $pathOrUrl);
        if (! $isRemote && ! is_file($pathOrUrl)) {
            throw new RuntimeException('Tam tarama için dosya bulunamadı.');
        }

        $expectedBytes = ($knownFileSizeBytes && $knownFileSizeBytes > 0)
            ? $knownFileSizeBytes
            : (! $isRemote ? (@filesize($pathOrUrl) ?: null) : null);

        $ffprobe = $this->resolveFfprobe();
        if ($ffprobe !== null && function_exists('popen')) {
            $cmd = implode(' ', [
                escapeshellarg($ffprobe),
                '-v', 'quiet',
                '-select_streams', 'a:0',
                '-show_entries', 'packet=duration_time,size',
                '-of', 'compact=p=0:nk=0',
                escapeshellarg($pathOrUrl),
            ]);

            $handle = @popen($cmd, 'r');
            if ($handle) {
                $totalBytes = 0;
                $totalSec = 0.0;
                $lastPct = -1;
                $lastReportAt = 0.0;
                $lastCancelCheck = 0.0;
                try {
                    while (($line = fgets($handle)) !== false) {
                        if ($shouldCancel !== null) {
                            $nowCheck = microtime(true);
                            if (($nowCheck - $lastCancelCheck) >= 0.5) {
                                $lastCancelCheck = $nowCheck;
                                if ($shouldCancel()) {
                                    throw new RuntimeException('__PROBE_CANCELLED__');
                                }
                            }
                        }
                        $size = 0;
                        $dur = 0.0;
                        if (preg_match('/size=(\d+)/', $line, $sm)) {
                            $size = (int) $sm[1];
                        }
                        if (preg_match('/duration_time=([0-9.]+)/', $line, $dm)) {
                            $dur = (float) $dm[1];
                        }
                        if ($size > 0 && $dur > 0) {
                            $totalBytes += $size;
                            $totalSec += $dur;

                            if ($onProgress !== null && $expectedBytes !== null) {
                                $pct = min(99, (int) floor(($totalBytes / $expectedBytes) * 100));
                                $now = microtime(true);
                                if ($pct > $lastPct && (($pct - $lastPct) >= 2 || ($now - $lastReportAt) >= 0.5)) {
                                    $lastPct = $pct;
                                    $lastReportAt = $now;
                                    $onProgress($pct);
                                }
                            }
                        }
                    }
                } finally {
                    pclose($handle);
                }

                if ($totalBytes > 0 && $totalSec > 0.0) {
                    $bitrateBps = (int) round(($totalBytes * 8) / $totalSec);

                    return [
                        'bitrate' => ((int) round($bitrateBps / 1000)).' kbps',
                        'duration_minutes' => max(1, (int) round($totalSec / 60)),
                        'duration_text' => $this->formatDuration($totalSec),
                    ];
                }
            }
        }

        if (! $isRemote) {
            if ($onProgress !== null) {
                $onProgress(10);
            }
            $parsed = $this->pureParser->parse($pathOrUrl, true);
            if ($parsed && $parsed['bitrate_bps'] > 0 && $parsed['duration_sec'] > 0) {
                return [
                    'bitrate' => ((int) round($parsed['bitrate_bps'] / 1000)).' kbps',
                    'duration_minutes' => max(1, (int) round($parsed['duration_sec'] / 60)),
                    'duration_text' => $this->formatDuration($parsed['duration_sec']),
                ];
            }
        }

        throw new RuntimeException('Tam taramadan geçerli paket verisi okunamadı.');
    }

    private function formatDuration(float $seconds): string
    {
        $total = (int) round($seconds);
        $h = intdiv($total, 3600);
        $m = intdiv($total % 3600, 60);
        $s = $total % 60;

        if ($h > 0) {
            return "{$h}s {$m}dk {$s}sn";
        }
        if ($m > 0) {
            return "{$m}dk {$s}sn";
        }

        return "{$s}sn";
    }

    /**
     * Raw VBR streams (TrueHD/MLP/DTS-HD) omit header bit_rate and duration;
     * summing packet sizes and durations over a short window yields a measured bitrate.
     */
    private function measureBitrateFromPackets(string $path): int
    {
        $ffprobe = $this->resolveFfprobe();
        if ($ffprobe === null) {
            return 0;
        }

        $process = new Process([
            $ffprobe,
            '-v', 'quiet',
            '-select_streams', 'a:0',
            '-read_intervals', '%+30',
            '-show_entries', 'packet=duration_time,size',
            '-print_format', 'json',
            $path,
        ]);
        $process->setTimeout(15);
        $process->run();

        if (! $process->isSuccessful()) {
            return 0;
        }

        $json = json_decode($process->getOutput(), true);
        $packets = $json['packets'] ?? [];
        if (! is_array($packets)) {
            return 0;
        }

        $totalBytes = 0;
        $totalSec = 0.0;
        foreach ($packets as $pkt) {
            $size = isset($pkt['size']) && is_numeric($pkt['size']) ? (int) $pkt['size'] : 0;
            $dur = isset($pkt['duration_time']) && is_numeric($pkt['duration_time']) ? (float) $pkt['duration_time'] : 0.0;
            if ($size > 0 && $dur > 0) {
                $totalBytes += $size;
                $totalSec += $dur;
            }
        }

        if ($totalBytes <= 0 || $totalSec <= 0.0) {
            return 0;
        }

        return (int) round(($totalBytes * 8) / $totalSec);
    }

    private function detectCodec(array $stream): string
    {
        $name = strtolower((string) ($stream['codec_name'] ?? ''));
        $profile = strtolower((string) ($stream['profile'] ?? ''));
        $longName = strtolower((string) ($stream['codec_long_name'] ?? ''));
        $combined = "{$profile} {$longName}";

        return match (true) {
            $name === 'ac3' => 'AC3',
            $name === 'eac3' => (str_contains($combined, 'atmos') || str_contains($combined, 'joc')) ? 'E-AC3 Atmos' : 'E-AC3',
            $name === 'truehd' => str_contains($combined, 'atmos') ? 'TrueHD Atmos' : 'TrueHD',
            $name === 'dts' => match (true) {
                str_contains($combined, 'dts:x') => 'DTS:X',
                str_contains($combined, 'ma') => 'DTS-HD MA',
                str_contains($combined, 'hra') || str_contains($combined, 'dts-hd') => 'DTS-HD',
                str_contains($combined, 'es') => 'DTS-ES',
                default => 'DTS',
            },
            $name === 'aac' => 'AAC',
            $name === 'flac' => 'FLAC',
            $name === 'mp3' => 'MP3',
            $name === 'opus' => 'OPUS',
            str_starts_with($name, 'pcm_') => 'PCM',
            default => strtoupper($name ?: 'AUDIO'),
        };
    }

    private function detectChannels(array $stream): string
    {
        $layout = strtolower((string) ($stream['channel_layout'] ?? ''));
        $count = (int) ($stream['channels'] ?? 0);

        if (str_contains($layout, '7.1') || $count === 8) {
            return '7.1';
        }
        if (str_contains($layout, '5.1') || $count === 6) {
            return '5.1';
        }
        if (str_contains($layout, 'stereo') || $count === 2) {
            return '2.0';
        }
        if (str_contains($layout, 'mono') || $count === 1) {
            return '1.0';
        }
        if (preg_match('/(\d+\.\d+)/', $layout, $m)) {
            return $m[1];
        }

        return $count > 0 ? "{$count}.0" : '2.0';
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024).' KB';
        }

        return "{$bytes} B";
    }

    public function parseFileNameHints(string $fileName): array
    {
        $fps = '23.976 FPS';
        if (preg_match('/(23\.976|23\.98|24\.000|24|25|29\.97|30)\s*fps/i', $fileName, $m)) {
            $fps = $m[1].' FPS';
        }

        $source = 'WEB-DL';
        if (preg_match('/(BluRay|Blu-Ray|BDRip|Remux)/i', $fileName)) {
            $source = 'BluRay';
        } elseif (preg_match('/(WEBRip)/i', $fileName)) {
            $source = 'WEBRip';
        } elseif (preg_match('/(DVDRip|DVD)/i', $fileName)) {
            $source = 'DVD';
        } elseif (preg_match('/(HDTV)/i', $fileName)) {
            $source = 'HDTV';
        }

        $season = null;
        $episode = null;
        $episodeCode = null;
        if (preg_match('/S(\d{1,2})E(\d{1,2})/i', $fileName, $em)
            || preg_match('/\b(\d{1,2})x(\d{1,2})\b/i', $fileName, $em)) {
            $season = (int) $em[1];
            $episode = (int) $em[2];
            $episodeCode = sprintf('S%02dE%02d', $season, $episode);
        }

        return [
            'fps' => $fps,
            'source_release' => $source,
            'season_number' => $season,
            'episode_number' => $episode,
            'episode_code' => $episodeCode,
        ];
    }
}
