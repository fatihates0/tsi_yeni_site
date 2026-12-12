<?php

namespace App\Services;

use App\Models\AudioTrack;

class AudioConversionRules
{
    /**
     * Exact supported target formats in the required UI display order.
     */
    public const TARGET_CODECS = [
        'AC3' => [
            'label' => 'AC3',
            'ffmpeg_codec' => 'ac3',
            'ffmpeg_format' => 'ac3',
            'ext' => 'ac3',
            'strict' => false,
            'max_bitrate' => 640,
            'max_channels' => 6,
            'sample_rates' => [32000, 44100, 48000],
            'bitrates' => [96, 128, 160, 192, 224, 256, 320, 384, 448, 640],
        ],
        'E-AC3' => [
            'label' => 'E-AC3',
            'ffmpeg_codec' => 'eac3',
            'ffmpeg_format' => 'eac3',
            'ext' => 'eac3',
            'strict' => false,
            'max_bitrate' => 1536,
            'max_channels' => 8,
            'sample_rates' => [32000, 44100, 48000],
            'bitrates' => [96, 128, 160, 192, 224, 256, 320, 384, 448, 640, 768, 1024, 1536],
        ],
        'AAC' => [
            'label' => 'AAC',
            'ffmpeg_codec' => 'aac',
            'ffmpeg_format' => 'adts',
            'ext' => 'aac',
            'strict' => false,
            'max_bitrate' => 576,
            'max_channels' => 8,
            'sample_rates' => [32000, 44100, 48000, 96000],
            'bitrates' => [64, 96, 128, 160, 192, 224, 256, 320, 384, 448, 576],
        ],
        'DTS' => [
            'label' => 'DTS',
            'ffmpeg_codec' => 'dca',
            'ffmpeg_format' => 'dts',
            'ext' => 'dts',
            'strict' => true,
            'max_bitrate' => 1536,
            'max_channels' => 6,
            'sample_rates' => [44100, 48000],
            'bitrates' => [384, 448, 640, 768, 1536],
        ],
        'DTS-HD' => [
            'label' => 'DTS-HD',
            'ffmpeg_codec' => 'dca',
            'ffmpeg_format' => 'dts',
            'ext' => 'dtshd',
            'strict' => true,
            'max_bitrate' => 4096,
            'max_channels' => 8,
            'sample_rates' => [44100, 48000],
            'bitrates' => [768, 1536, 2048, 3072, 4096],
        ],
        'TrueHD' => [
            'label' => 'TrueHD',
            'ffmpeg_codec' => 'truehd',
            'ffmpeg_format' => 'truehd',
            'ext' => 'thd',
            'strict' => true,
            'max_bitrate' => 6000,
            'max_channels' => 8,
            'sample_rates' => [44100, 48000, 96000],
            'bitrates' => [1024, 1536, 2048, 3072, 4096, 5120, 6000],
        ],
    ];

    public const CHANNEL_OPTIONS = [
        ['label' => '1.0 Mono', 'value' => '1.0', 'count' => 1],
        ['label' => '2.0 Stereo', 'value' => '2.0', 'count' => 2],
        ['label' => '5.1 Surround', 'value' => '5.1', 'count' => 6],
        ['label' => '7.1 Surround', 'value' => '7.1', 'count' => 8],
    ];

    public const FPS_OPTIONS = [
        '23.976',
        '24.000',
        '25.000',
        '29.970',
        '30.000',
    ];

    public function parseSourceSpecs(AudioTrack $track): array
    {
        $codec = $this->normalizeCodec((string) $track->codec, (string) $track->file_name);
        $channelCount = $this->parseChannelCount((string) $track->channels);
        $bitrateKbps = $this->parseBitrateKbps((string) $track->bitrate);
        $sampleRateHz = $this->parseSampleRateHz((string) $track->sample_rate);
        $fps = $this->parseFps((string) $track->fps);
        $isLossless = in_array($codec, ['TRUEHD', 'DTS-HD', 'FLAC', 'PCM'], true);

        return [
            'codec' => $codec,
            'channel_count' => $channelCount,
            'bitrate_kbps' => $bitrateKbps,
            'sample_rate_hz' => $sampleRateHz,
            'sample_rate_label' => $track->sample_rate ?: '48 kHz',
            'fps' => $fps,
            'fps_label' => $this->formatFps($fps),
            'duration_seconds' => $track->duration_minutes ? ((int) $track->duration_minutes) * 60 : null,
            'is_lossless' => $isLossless,
        ];
    }

    /**
     * Builds the exact allowed options for a source track. Single source of truth for UI and API validation.
     */
    public function buildOptionsForTrack(AudioTrack $track): array
    {
        $source = $this->parseSourceSpecs($track);
        $codecs = [];

        foreach (self::TARGET_CODECS as $key => $cfg) {
            $compatible = $this->isCodecCompatible($source, $key);
            if (! $compatible) {
                continue;
            }

            $maxBr = $source['bitrate_kbps'] !== null
                ? min($source['bitrate_kbps'], $cfg['max_bitrate'])
                : $cfg['max_bitrate'];

            $allowedBitrates = array_values(array_filter(
                $cfg['bitrates'],
                fn (int $br) => $br <= $maxBr
            ));

            // If source bitrate is lower than the smallest preset (e.g. 128 kbps AC3/AAC), allow the source bitrate itself if positive.
            if (empty($allowedBitrates) && $source['bitrate_kbps'] !== null && $source['bitrate_kbps'] > 0) {
                $allowedBitrates = [$maxBr];
            }

            $maxCh = min($source['channel_count'], $cfg['max_channels']);
            $allowedChannels = array_values(array_filter(
                self::CHANNEL_OPTIONS,
                fn (array $ch) => $ch['count'] <= $maxCh
            ));

            if (empty($allowedBitrates) || empty($allowedChannels)) {
                continue;
            }

            $codecs[] = [
                'codec' => $key,
                'label' => $cfg['label'],
                'ext' => $cfg['ext'],
                'bitrates' => $allowedBitrates,
                'channels' => $allowedChannels,
                'sample_rates' => array_map(fn (int $hz) => [
                    'hz' => $hz,
                    'label' => $this->formatSampleRate($hz),
                ], $cfg['sample_rates']),
            ];
        }

        $fpsOptions = array_map(fn (string $v) => [
            'value' => $v,
            'label' => "{$v} FPS" . ($v === $source['fps_label'] ? ' (Orijinal)' : ''),
            'is_original' => $v === $source['fps_label'],
        ], self::FPS_OPTIONS);

        if (! in_array($source['fps_label'], self::FPS_OPTIONS, true)) {
            array_unshift($fpsOptions, [
                'value' => $source['fps_label'],
                'label' => "{$source['fps_label']} FPS (Orijinal)",
                'is_original' => true,
            ]);
        }

        return [
            'source' => $source,
            'codecs' => $codecs,
            'fps_options' => $fpsOptions,
            'sample_rate_locked' => false,
            'sample_rate_label' => $source['sample_rate_label'],
        ];
    }

    public function isCodecCompatible(array $source, string $targetCodec): bool
    {
        if (! isset(self::TARGET_CODECS[$targetCodec])) {
            return false;
        }

        $br = $source['bitrate_kbps'];
        $ch = $source['channel_count'];
        $isLossless = $source['is_lossless'];

        return match ($targetCodec) {
            'AC3', 'E-AC3', 'AAC' => true,
            'DTS' => $isLossless
                || in_array($source['codec'], ['DTS', 'E-AC3', 'AC3'], true) && ($br === null || $br >= 384),
            'DTS-HD' => $isLossless && ($ch >= 6 || ($br !== null && $br >= 1000)),
            'TrueHD' => $isLossless && ($br === null || $br >= 1000),
            default => false,
        };
    }

    /**
     * Validates user conversion parameters against the source track limits.
     *
     * @return array{error?: string, bitrate_kbps?: int, channel_count?: int, channel_label?: string, target_fps?: string, codec_config?: array, source?: array}
     */
    public function validateSelection(
        AudioTrack $track,
        string $targetCodec,
        int $targetBitrateKbps,
        string $targetChannelValue,
        string $targetFpsValue,
        ?int $targetSampleRateHz = null,
    ): array {
        $source = $this->parseSourceSpecs($track);

        if (! isset(self::TARGET_CODECS[$targetCodec])) {
            return ['error' => 'Desteklenmeyen hedef ses formatı.'];
        }

        if (! $this->isCodecCompatible($source, $targetCodec)) {
            return ['error' => "Kaynak ses ({$source['codec']}) {$targetCodec} formatına dönüştürülemez."];
        }

        $cfg = self::TARGET_CODECS[$targetCodec];

        if ($targetBitrateKbps <= 0) {
            return ['error' => 'Geçersiz bitrate değeri.'];
        }

        if ($source['bitrate_kbps'] !== null && $targetBitrateKbps > $source['bitrate_kbps']) {
            return ['error' => "Hedef bitrate, orijinal sesin bitrate değerini ({$source['bitrate_kbps']} kbps) aşamaz."];
        }

        if ($targetBitrateKbps > $cfg['max_bitrate']) {
            return ['error' => "{$targetCodec} için maksimum bitrate {$cfg['max_bitrate']} kbps olabilir."];
        }

        $matchedChannel = null;
        foreach (self::CHANNEL_OPTIONS as $ch) {
            if ($ch['value'] === $targetChannelValue || $ch['label'] === $targetChannelValue) {
                $matchedChannel = $ch;
                break;
            }
        }

        if (! $matchedChannel) {
            return ['error' => 'Geçersiz kanal sayısı seçimi.'];
        }

        if ($matchedChannel['count'] > $source['channel_count']) {
            return ['error' => "Hedef kanal sayısı orijinal sesin kanal sayısını ({$track->channels}) aşamaz."];
        }

        if ($matchedChannel['count'] > $cfg['max_channels']) {
            return ['error' => "{$targetCodec} bu kanal düzenini desteklemiyor."];
        }

        $targetFps = $this->formatFps($this->parseFps($targetFpsValue));
        $sampleRateHz = $targetSampleRateHz ?: $source['sample_rate_hz'];
        if (! in_array($sampleRateHz, $cfg['sample_rates'], true)) {
            return ['error' => "{$targetCodec} seçilen örnekleme frekansını ({$this->formatSampleRate($sampleRateHz)}) desteklemiyor."];
        }

        return [
            'source' => $source,
            'codec_config' => $cfg,
            'bitrate_kbps' => $targetBitrateKbps,
            'channel_count' => $matchedChannel['count'],
            'channel_label' => $matchedChannel['value'],
            'sample_rate_hz' => $sampleRateHz,
            'sample_rate_label' => $this->formatSampleRate($sampleRateHz),
            'target_fps' => $targetFps,
        ];
    }

    /**
     * Builds the safe FFmpeg argument array (never shell-interpolated).
     *
     * @return list<string>
     */
    public function buildFfmpegArgs(
        string $ffmpegBin,
        string $input,
        string $output,
        array $codecConfig,
        int $bitrateKbps,
        int $channelCount,
        int $sampleRateHz,
        float $sourceFps,
        float $targetFps,
        int $delayMs,
    ): array {
        $args = [
            $ffmpegBin,
            '-y',
            '-hide_banner',
            '-loglevel', 'error',
            '-progress', 'pipe:1',
            '-nostats',
            '-i', $input,
            '-vn',
            '-sn',
            '-dn',
        ];

        $filters = [];

        if ($sourceFps > 0 && $targetFps > 0 && abs($targetFps - $sourceFps) > 0.001) {
            $ratio = $targetFps / $sourceFps;
            // Chain atempo filters if ratio ever falls outside [0.5, 2.0].
            while ($ratio > 2.0) {
                $filters[] = 'atempo=2.0';
                $ratio /= 2.0;
            }
            while ($ratio < 0.5) {
                $filters[] = 'atempo=0.5';
                $ratio /= 0.5;
            }
            $filters[] = 'atempo=' . number_format($ratio, 6, '.', '');
        }

        if ($delayMs > 0) {
            $filters[] = "adelay={$delayMs}:all=1";
        } elseif ($delayMs < 0) {
            $trimSec = number_format(abs($delayMs) / 1000, 3, '.', '');
            $filters[] = "atrim=start={$trimSec},asetpts=PTS-STARTPTS";
        }

        if (! empty($filters)) {
            $args[] = '-af';
            $args[] = implode(',', $filters);
        }

        $args[] = '-c:a';
        $args[] = $codecConfig['ffmpeg_codec'];

        if (! empty($codecConfig['strict'])) {
            $args[] = '-strict';
            $args[] = '-2';
        }

        // TrueHD is lossless; bitrate flag is ignored/unsupported by native truehd encoder, so only pass -b:a for lossy encoders.
        if ($codecConfig['ffmpeg_codec'] !== 'truehd') {
            $args[] = '-b:a';
            $args[] = "{$bitrateKbps}k";
        }

        $args[] = '-ac';
        $args[] = (string) $channelCount;

        // Sample rate is always locked to the original track.
        $args[] = '-ar';
        $args[] = (string) $sampleRateHz;

        $args[] = '-f';
        $args[] = $codecConfig['ffmpeg_format'];
        $args[] = $output;

        return $args;
    }

    public function normalizeCodec(string $codec, string $fileName = ''): string
    {
        $raw = strtoupper(trim($codec));
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (str_contains($raw, 'TRUEHD') || in_array($ext, ['thd', 'truehd', 'mlp'], true)) {
            return 'TRUEHD';
        }
        if (str_contains($raw, 'DTS-HD') || str_contains($raw, 'DTSHD') || $ext === 'dtshd') {
            return 'DTS-HD';
        }
        if (str_contains($raw, 'DTS') || str_contains($raw, 'DCA') || $ext === 'dts') {
            return 'DTS';
        }
        if (str_contains($raw, 'E-AC3') || str_contains($raw, 'EAC3') || str_contains($raw, 'DDP') || $ext === 'eac3') {
            return 'E-AC3';
        }
        if (str_contains($raw, 'AC3') || str_contains($raw, 'AC-3') || $ext === 'ac3') {
            return 'AC3';
        }
        if (str_contains($raw, 'AAC') || $ext === 'aac') {
            return 'AAC';
        }
        if (str_contains($raw, 'FLAC') || $ext === 'flac') {
            return 'FLAC';
        }
        if (str_contains($raw, 'PCM') || $ext === 'wav') {
            return 'PCM';
        }

        return $raw ?: 'UNKNOWN';
    }

    public function parseChannelCount(string $channels): int
    {
        if (str_contains($channels, '7.1') || str_contains($channels, '8')) {
            return 8;
        }
        if (str_contains($channels, '5.1') || str_contains($channels, '6')) {
            return 6;
        }
        if (str_contains($channels, '2.0') || stripos($channels, 'stereo') !== false || str_contains($channels, '2')) {
            return 2;
        }
        if (str_contains($channels, '1.0') || stripos($channels, 'mono') !== false || str_contains($channels, '1')) {
            return 1;
        }

        return 2;
    }

    public function parseBitrateKbps(string $bitrate): ?int
    {
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', $bitrate, $m)) {
            $val = (int) round((float) $m[1]);

            return $val > 0 ? $val : null;
        }

        return null;
    }

    public function parseSampleRateHz(string $sampleRate): int
    {
        if (str_contains($sampleRate, '96')) {
            return 96000;
        }
        if (str_contains($sampleRate, '44.1') || str_contains($sampleRate, '44100')) {
            return 44100;
        }
        if (str_contains($sampleRate, '32')) {
            return 32000;
        }

        return 48000;
    }

    public function formatSampleRate(int $hz): string
    {
        $khz = $hz / 1000;

        return (fmod($khz, 1.0) === 0.0 ? (int) $khz : round($khz, 1)) . ' kHz';
    }

    public function parseFps(string $fps): float
    {
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', $fps, $m)) {
            $val = (float) $m[1];
            if ($val >= 20 && $val <= 120) {
                return $val;
            }
        }

        return 23.976;
    }

    public function formatFps(float $fps): string
    {
        if (abs($fps - 23.976) < 0.01) {
            return '23.976';
        }
        if (abs($fps - 24.0) < 0.01) {
            return '24.000';
        }
        if (abs($fps - 25.0) < 0.01) {
            return '25.000';
        }
        if (abs($fps - 29.97) < 0.01) {
            return '29.970';
        }
        if (abs($fps - 30.0) < 0.01) {
            return '30.000';
        }

        return number_format($fps, 3, '.', '');
    }

    public function resolveFfmpeg(): ?string
    {
        $binName = PHP_OS_FAMILY === 'Windows' ? 'ffmpeg.exe' : 'ffmpeg';
        $localBin = storage_path('app/bin/' . $binName);
        if (is_file($localBin) && (PHP_OS_FAMILY === 'Windows' || is_executable($localBin))) {
            return $localBin;
        }

        $check = PHP_OS_FAMILY === 'Windows' ? ['where', 'ffmpeg'] : ['which', 'ffmpeg'];
        try {
            $proc = new \Symfony\Component\Process\Process($check);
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
}
