<?php

namespace App\Services;

use RuntimeException;

/**
 * Zero-dependency pure-PHP parser for raw elementary audio streams (AC3, E-AC3, TrueHD/MLP, DTS).
 * Used automatically whenever ffprobe is not available on a fresh server.
 */
class PurePhpAudioParser
{
    private const AC3_SAMPLE_RATES = [0 => 48000, 1 => 44100, 2 => 32000];

    private const AC3_BITRATES_KBPS = [
        32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384, 448, 512, 576, 640,
    ];

    // Word (16-bit) frame sizes per ETSI TS 102 366 Table 5.13 for [48kHz, 44.1kHz, 32kHz]
    private const AC3_FRAME_SIZES_WORDS = [
        [64, 69, 96], [64, 70, 96], [80, 87, 120], [80, 88, 120],
        [96, 104, 144], [96, 105, 144], [112, 121, 168], [112, 122, 168],
        [128, 139, 192], [128, 140, 192], [160, 174, 240], [160, 175, 240],
        [192, 208, 288], [192, 209, 288], [224, 243, 336], [224, 244, 336],
        [256, 278, 384], [256, 279, 384], [320, 348, 480], [320, 349, 480],
        [384, 417, 576], [384, 418, 576], [448, 487, 672], [448, 488, 672],
        [512, 557, 768], [512, 558, 768], [640, 696, 960], [640, 697, 960],
        [768, 835, 1152], [768, 836, 1152], [896, 975, 1344], [896, 976, 1344],
        [1024, 1114, 1536], [1024, 1115, 1536], [1152, 1253, 1728], [1152, 1254, 1728],
        [1280, 1393, 1920], [1280, 1394, 1920],
    ];

    private const ACMOD_CHANNELS = [
        0 => '2.0', 1 => '1.0', 2 => '2.0', 3 => '3.0',
        4 => '3.0', 5 => '4.0', 6 => '4.0', 7 => '5.0',
    ];

    private const TRUEHD_SAMPLE_RATES = [
        0 => 48000, 1 => 96000, 2 => 192000,
        8 => 44100, 9 => 88200, 10 => 176400,
    ];

    private const DTS_SAMPLE_RATES = [
        1 => 8000, 2 => 16000, 3 => 32000,
        6 => 11025, 7 => 22050, 8 => 44100,
        11 => 12000, 12 => 24000, 13 => 48000,
    ];

    private const DTS_BITRATES_KBPS = [
        0 => 32, 1 => 56, 2 => 64, 3 => 96, 4 => 112, 5 => 128, 6 => 192, 7 => 224,
        8 => 256, 9 => 320, 10 => 384, 11 => 448, 12 => 512, 13 => 576, 14 => 640,
        15 => 768, 16 => 960, 17 => 1024, 18 => 1152, 19 => 1280, 20 => 1344,
        21 => 1408, 22 => 1411, 23 => 1472, 24 => 1536, 25 => 1920, 26 => 2048,
        27 => 3072, 28 => 3840,
    ];

    /**
     * @return array{codec: string, channels: string, bitrate_bps: int, sample_rate: int, duration_sec: float, size_bytes: int}|null
     */
    public function parse(string $path, bool $fullScan = false): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $size = (int) (filesize($path) ?: 0);
        if ($size < 16) {
            return null;
        }

        $fh = fopen($path, 'rb');
        if (! $fh) {
            return null;
        }

        try {
            $head = fread($fh, 16384);
            if ($head === false || strlen($head) < 16) {
                return null;
            }

            // 1. AC3 / E-AC3 sync word: 0x0B 0x77
            $ac3Pos = strpos($head, "\x0B\x77");
            if ($ac3Pos !== false && $ac3Pos <= 64) {
                return $this->parseAc3OrEac3($fh, $size, $ac3Pos);
            }

            // 2. TrueHD / MLP major sync word: 0xF8 0x72 0x6F 0xBA (TrueHD) or 0xBB (MLP)
            $thdPos = strpos($head, "\xF8\x72\x6F\xBA");
            $mlpPos = strpos($head, "\xF8\x72\x6F\xBB");
            if ($thdPos !== false && $thdPos <= 128) {
                return $this->parseTrueHd($fh, $size, $thdPos, $fullScan, true);
            }
            if ($mlpPos !== false && $mlpPos <= 128) {
                return $this->parseTrueHd($fh, $size, $mlpPos, $fullScan, false);
            }

            // 3. DTS core sync word: 0x7F 0xFE 0x80 0x01
            $dtsPos = strpos($head, "\x7F\xFE\x80\x01");
            if ($dtsPos !== false && $dtsPos <= 128) {
                return $this->parseDts($fh, $size, $dtsPos);
            }

            return null;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Exact full-file packet scan for TrueHD/MLP in pure PHP using O(1) memory.
     *
     * @return array{bitrate_bps: int, duration_sec: float}
     */
    public function scanFullTrueHd(string $path): array
    {
        $parsed = $this->parse($path, true);
        if (! $parsed || $parsed['bitrate_bps'] <= 0 || $parsed['duration_sec'] <= 0) {
            throw new RuntimeException('Saf PHP TrueHD/MLP taraması başarısız oldu.');
        }

        return [
            'bitrate_bps' => $parsed['bitrate_bps'],
            'duration_sec' => $parsed['duration_sec'],
        ];
    }

    private function parseAc3OrEac3($fh, int $fileSize, int $startOffset): ?array
    {
        fseek($fh, $startOffset);
        $hdr = fread($fh, 16);
        if ($hdr === false || strlen($hdr) < 8) {
            return null;
        }

        $b2 = ord($hdr[2]);
        $b3 = ord($hdr[3]);
        $b4 = ord($hdr[4]);
        $b5 = ord($hdr[5]);
        $b6 = ord($hdr[6]);

        $bsid = ($b5 >> 3) & 0x1F;

        // E-AC3 (bsid 11..16)
        if ($bsid > 10 && $bsid <= 16) {
            $frmsiz = (($b2 & 0x07) << 8) | $b3;
            $frameBytes = ($frmsiz + 1) * 2;
            $fscod = ($b4 >> 6) & 0x03;
            $numblkscod = ($b4 >> 4) & 0x03;

            if ($fscod === 3) {
                $fscod2 = $numblkscod;
                $sampleRate = [0 => 24000, 1 => 22050, 2 => 16000][$fscod2] ?? 48000;
                $blocks = 6;
            } else {
                $sampleRate = self::AC3_SAMPLE_RATES[$fscod] ?? 48000;
                $blocks = [0 => 1, 1 => 2, 2 => 3, 3 => 6][$numblkscod] ?? 6;
            }

            $acmod = ($b4 >> 1) & 0x07;
            $lfeon = $b4 & 0x01;
            $channels = $this->formatAcmodChannels($acmod, $lfeon);
            $frameDuration = ($blocks * 256) / $sampleRate;
            $bitrateBps = $frameDuration > 0 ? (int) round(($frameBytes * 8) / $frameDuration) : 0;
            $durationSec = $bitrateBps > 0 ? ($fileSize * 8) / $bitrateBps : 0.0;

            fseek($fh, $startOffset);
            $sampleData = fread($fh, min(max($frameBytes, 16384), max(0, $fileSize - $startOffset)));
            $isAtmos = $sampleData !== false && $this->hasEac3Joc($sampleData);

            return [
                'codec' => $isAtmos ? 'E-AC3 Atmos' : 'E-AC3',
                'channels' => $channels,
                'bitrate_bps' => $bitrateBps,
                'sample_rate' => $sampleRate,
                'duration_sec' => $durationSec,
                'size_bytes' => $fileSize,
            ];
        }

        // Standard AC3 (bsid <= 10)
        $fscod = ($b4 >> 6) & 0x03;
        $frmsizecod = $b4 & 0x3F;
        if (! isset(self::AC3_SAMPLE_RATES[$fscod], self::AC3_FRAME_SIZES_WORDS[$frmsizecod])) {
            return null;
        }

        $sampleRate = self::AC3_SAMPLE_RATES[$fscod];
        $bitrateKbps = self::AC3_BITRATES_KBPS[intdiv($frmsizecod, 2)] ?? 0;
        $bitrateBps = $bitrateKbps * 1000;

        $acmod = ($b6 >> 5) & 0x07;
        $bitPos = 3; // offset inside b6..b7
        if (($acmod & 0x01) && $acmod !== 1) {
            $bitPos += 2; // cmixlev
        }
        if ($acmod & 0x04) {
            $bitPos += 2; // surmixlev
        }
        if ($acmod === 2) {
            $bitPos += 2; // dsurmod
        }
        $bits16 = ($b6 << 8) | ord($hdr[7]);
        $lfeon = ($bits16 >> (15 - $bitPos)) & 0x01;
        $channels = $this->formatAcmodChannels($acmod, $lfeon);
        $ac3FrameBytes = self::AC3_FRAME_SIZES_WORDS[$frmsizecod][$fscod] * 2;
        $ac3FrameDuration = (6 * 256) / $sampleRate;

        // Blu-ray Disc E-AC-3 / Atmos interleaves an AC3 core frame (bsid<=8) with a dependent E-AC-3 frame (bsid 11..16).
        $nextOffset = $startOffset + $ac3FrameBytes;
        if ($nextOffset + 8 <= $fileSize) {
            fseek($fh, $nextOffset);
            $nextHdr = fread($fh, 16);
            if ($nextHdr !== false && strlen($nextHdr) >= 8 && $nextHdr[0] === "\x0B" && $nextHdr[1] === "\x77") {
                $nb2 = ord($nextHdr[2]);
                $nb3 = ord($nextHdr[3]);
                $nb5 = ord($nextHdr[5]);
                $nbsid = ($nb5 >> 3) & 0x1F;
                $nstrmtyp = ($nb2 >> 6) & 0x03;

                if ($nbsid > 10 && $nbsid <= 16 && $nstrmtyp === 1) {
                    $depFrameBytes = (((($nb2 & 0x07) << 8) | $nb3) + 1) * 2;
                    $combinedBps = $ac3FrameDuration > 0
                        ? (int) round((($ac3FrameBytes + $depFrameBytes) * 8) / $ac3FrameDuration)
                        : $bitrateBps;
                    $combinedDuration = $combinedBps > 0 ? ($fileSize * 8) / $combinedBps : 0.0;

                    fseek($fh, $nextOffset);
                    $depData = fread($fh, min(max($depFrameBytes, 16384), max(0, $fileSize - $nextOffset)));
                    $isAtmos = $depData !== false && $this->hasEac3Joc($depData);

                    return [
                        'codec' => $isAtmos ? 'E-AC3 Atmos' : 'E-AC3',
                        'channels' => $channels === '5.1' ? '7.1' : $channels,
                        'bitrate_bps' => $combinedBps,
                        'sample_rate' => $sampleRate,
                        'duration_sec' => $combinedDuration,
                        'size_bytes' => $fileSize,
                    ];
                }
            }
        }

        $durationSec = $bitrateBps > 0 ? ($fileSize * 8) / $bitrateBps : 0.0;

        return [
            'codec' => 'AC3',
            'channels' => $channels,
            'bitrate_bps' => $bitrateBps,
            'sample_rate' => $sampleRate,
            'duration_sec' => $durationSec,
            'size_bytes' => $fileSize,
        ];
    }

    private function parseTrueHd($fh, int $fileSize, int $syncPos, bool $fullScan, bool $isTrueHd): ?array
    {
        $auStart = max(0, $syncPos - 4);
        fseek($fh, $syncPos);
        $major = fread($fh, 24);
        if ($major === false || strlen($major) < 16) {
            return null;
        }

        $rateByte = ord($major[4]);
        $rateCode = ($rateByte >> 4) & 0x0F;
        $sampleRate = self::TRUEHD_SAMPLE_RATES[$rateCode] ?? 48000;

        // 40 samples per access unit at 44.1/48 kHz, scaled for 88.2/96/176.4/192 kHz
        $multiplier = $sampleRate >= 176400 ? 4 : ($sampleRate >= 88200 ? 2 : 1);
        $auDuration = (40 * $multiplier) / $sampleRate;

        // Substream count & Atmos detection
        $numSubstreams = (ord($major[16] ?? "\x00") >> 4) & 0x0F;
        $channels = $this->detectTrueHdChannels($major);
        $isAtmos = $isTrueHd && $numSubstreams >= 4;
        $codec = $isTrueHd ? ($isAtmos ? 'TrueHD Atmos' : 'TrueHD') : 'MLP';

        $bitrateBps = 0;
        $durationSec = 0.0;

        if ($fullScan) {
            fseek($fh, $auStart);
            $pos = $auStart;
            $auCount = 0;
            $totalBytes = 0;
            while ($pos + 2 <= $fileSize) {
                $prefix = fread($fh, 2);
                if ($prefix === false || strlen($prefix) < 2) {
                    break;
                }
                $word = (ord($prefix[0]) << 8) | ord($prefix[1]);
                $auLen = ($word & 0x0FFF) * 2;
                if ($auLen < 4 || $auLen > 8192 || $pos + $auLen > $fileSize) {
                    break;
                }
                $totalBytes += $auLen;
                $auCount++;
                $pos += $auLen;
                fseek($fh, $pos);
            }

            if ($auCount > 0) {
                $durationSec = $auCount * $auDuration;
                $bitrateBps = $durationSec > 0 ? (int) round(($totalBytes * 8) / $durationSec) : 0;
            }
        }

        return [
            'codec' => $codec,
            'channels' => $channels,
            'bitrate_bps' => $bitrateBps,
            'sample_rate' => $sampleRate,
            'duration_sec' => $durationSec,
            'size_bytes' => $fileSize,
        ];
    }

    private function detectTrueHdChannels(string $major): string
    {
        // Bytes 6..7 contain the 13-bit 8ch channel assignment mask
        $mask8 = ((ord($major[6] ?? "\x00") & 0x1F) << 8) | ord($major[7] ?? "\x00");
        if ($mask8 & 0x10 || $mask8 & 0x08) {
            return '7.1';
        }
        if ($mask8 & 0x04) {
            return '5.1';
        }

        $mask6 = ord($major[5] ?? "\x00") & 0x1F;
        if ($mask6 & 0x0F) {
            return '5.1';
        }

        return '2.0';
    }

    private function parseDts($fh, int $fileSize, int $syncPos): ?array
    {
        fseek($fh, $syncPos);
        $hdr = fread($fh, 16);
        if ($hdr === false || strlen($hdr) < 12) {
            return null;
        }

        // Exact bit offsets after 32-bit sync (ETSI TS 102 114 Table 5-1)
        $bits = '';
        for ($i = 4; $i < 12; $i++) {
            $bits .= sprintf('%08b', ord($hdr[$i]));
        }

        $amode = bindec(substr($bits, 28, 6));
        $sfreq = bindec(substr($bits, 34, 4));
        $rate = bindec(substr($bits, 38, 5));

        $sampleRate = self::DTS_SAMPLE_RATES[$sfreq] ?? 48000;
        $bitrateKbps = self::DTS_BITRATES_KBPS[$rate] ?? 0;
        $bitrateBps = $bitrateKbps * 1000;
        $durationSec = $bitrateBps > 0 ? ($fileSize * 8) / $bitrateBps : 0.0;

        $channels = match ($amode) {
            0 => '1.0',
            1, 2, 3, 4 => '2.0',
            5, 6 => '3.0',
            7, 8 => '4.0',
            9 => '5.1',
            default => '5.1',
        };

        $codec = 'DTS';
        $rest = fread($fh, 8192);
        if ($rest !== false && str_contains($rest, "\x64\x58\x20\x25")) {
            // 0x41A29547 = DTS XLL (Lossless Extension) sync word → DTS-HD Master Audio
            $codec = str_contains($rest, "\x41\xA2\x95\x47") ? 'DTS-HD MA' : 'DTS-HD';
        }

        return [
            'codec' => $codec,
            'channels' => $channels,
            'bitrate_bps' => $bitrateBps,
            'sample_rate' => $sampleRate,
            'duration_sec' => $durationSec,
            'size_bytes' => $fileSize,
        ];
    }

    /**
     * Detects Dolby Digital Plus with Dolby Atmos (E-AC-3 JOC) via bit-aligned EMDF container
     * (ETSI TS 102 366 Annex H / TS 103 420): 16-bit sync 0x5838, 16-bit container_length,
     * 2-bit emdf_version (0), 3-bit key_id, 5-bit emdf_payload_id (14 = JOC).
     */
    private function hasEac3Joc(string $data): bool
    {
        $len = strlen($data);
        if ($len < 7) {
            return false;
        }

        for ($i = 0; $i <= $len - 7; $i++) {
            $w = (ord($data[$i]) << 48)
                | (ord($data[$i + 1]) << 40)
                | (ord($data[$i + 2]) << 32)
                | (ord($data[$i + 3]) << 24)
                | (ord($data[$i + 4]) << 16)
                | (ord($data[$i + 5]) << 8)
                | ord($data[$i + 6]);

            for ($shift = 0; $shift < 8; $shift++) {
                $v = ($w >> (14 - $shift)) & 0x3FFFFFFFFFF;
                if ((($v >> 26) & 0xFFFF) !== 0x5838) {
                    continue;
                }
                $containerLen = ($v >> 10) & 0xFFFF;
                if ($containerLen < 4 || $containerLen > 4096) {
                    continue;
                }
                $version = ($v >> 8) & 0x03;
                $payloadId = $v & 0x1F;
                // 11 = OAMD (Object Audio Metadata), 14 = JOC (Joint Object Coding) — both carry Dolby Atmos in EMDF
                if ($version === 0 && ($payloadId === 11 || $payloadId === 14)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function formatAcmodChannels(int $acmod, int $lfeon): string
    {
        $base = self::ACMOD_CHANNELS[$acmod] ?? '2.0';
        if ($lfeon === 1) {
            [$front] = explode('.', $base);

            return "{$front}.1";
        }

        return $base;
    }
}
