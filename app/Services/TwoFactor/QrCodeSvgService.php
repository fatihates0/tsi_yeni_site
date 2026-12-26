<?php

namespace App\Services\TwoFactor;

/**
 * Pure-PHP ISO/IEC 18004 QR Code SVG generator (Byte mode, Error Correction Level M, Versions 1-10).
 */
class QrCodeSvgService
{
    /**
     * Version capacities & EC block specs for Error Correction Level M (Versions 1..10).
     * Each entry: [totalDataCodewords, ecCodewordsPerBlock, numBlocksGroup1, dataCodewordsGroup1, numBlocksGroup2, dataCodewordsGroup2]
     *
     * @var array<int, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}>
     */
    private const array EC_M_SPECS = [
        1 => [16, 10, 1, 16, 0, 0],
        2 => [28, 16, 1, 28, 0, 0],
        3 => [44, 26, 1, 44, 0, 0],
        4 => [64, 18, 2, 32, 0, 0],
        5 => [86, 24, 2, 43, 0, 0],
        6 => [108, 16, 4, 27, 0, 0],
        7 => [124, 18, 4, 31, 0, 0],
        8 => [154, 22, 2, 38, 2, 39],
        9 => [182, 22, 3, 36, 2, 37],
        10 => [216, 26, 4, 43, 1, 44],
    ];

    /**
     * Alignment pattern center coordinates per version (Versions 1..10).
     *
     * @var array<int, list<int>>
     */
    private const array ALIGNMENT_POSITIONS = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
        4 => [6, 26],
        5 => [6, 30],
        6 => [6, 34],
        7 => [6, 22, 38],
        8 => [6, 24, 42],
        9 => [6, 26, 46],
        10 => [6, 28, 50],
    ];

    /**
     * Precomputed 15-bit format information strings for EC Level M (00) and masks 0..7.
     *
     * @var array<int, int>
     */
    private const array FORMAT_INFO_M = [
        0 => 0x5412,
        1 => 0x5125,
        2 => 0x5E7C,
        3 => 0x5B4B,
        4 => 0x45F9,
        5 => 0x40CE,
        6 => 0x4F97,
        7 => 0x4AA0,
    ];

    /**
     * Precomputed 18-bit version information strings for Versions 7..10.
     *
     * @var array<int, int>
     */
    private const array VERSION_INFO = [
        7 => 0x07C94,
        8 => 0x085BC,
        9 => 0x09A99,
        10 => 0x0A4D3,
    ];

    public function generateSvg(string $payload, int $size = 220, int $quietZone = 3): string
    {
        $matrix = $this->encodeMatrix($payload);
        $modules = count($matrix);
        $viewSize = $modules + ($quietZone * 2);

        $pathParts = [];
        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix[$y][$x] === 1) {
                    $px = $x + $quietZone;
                    $py = $y + $quietZone;
                    $pathParts[] = "M{$px},{$py}h1v1h-1z";
                }
            }
        }

        $pathData = implode('', $pathParts);

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" shape-rendering="crispEdges" role="img" aria-label="2FA QR Kodu"><rect width="100%%" height="100%%" fill="#ffffff"/><path d="%s" fill="#0e1518"/></svg>',
            $viewSize,
            $viewSize,
            $size,
            $size,
            $pathData
        );
    }

    /**
     * @return list<list<int>>
     */
    public function encodeMatrix(string $payload): array
    {
        $bytes = array_values(unpack('C*', $payload) ?: []);
        $byteLen = count($bytes);
        $version = $this->selectVersion($byteLen);
        $spec = self::EC_M_SPECS[$version];

        $dataCodewords = $this->buildDataCodewords($bytes, $version, $spec[0]);
        $finalCodewords = $this->interleaveBlocks($dataCodewords, $spec);

        $size = ($version * 4) + 17;
        $matrix = array_fill(0, $size, array_fill(0, $size, -1));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        $this->placeFinderPatterns($matrix, $reserved, $size);
        $this->placeAlignmentPatterns($matrix, $reserved, $version);
        $this->placeTimingPatterns($matrix, $reserved, $size);
        $this->placeDarkModule($matrix, $reserved, $version);
        $this->reserveFormatAndVersionAreas($reserved, $size, $version);
        $this->placeDataBits($matrix, $reserved, $size, $finalCodewords);

        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestMatrix = $matrix;

        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $this->applyMask($matrix, $reserved, $size, $mask);
            $this->placeFormatInfo($candidate, $size, $mask);
            if ($version >= 7) {
                $this->placeVersionInfo($candidate, $size, $version);
            }

            $penalty = $this->evaluatePenalty($candidate, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMask = $mask;
                $bestMatrix = $candidate;
            }
        }

        unset($bestMask);

        return $bestMatrix;
    }

    private function selectVersion(int $byteLen): int
    {
        for ($v = 1; $v <= 10; $v++) {
            $charCountBits = $v >= 10 ? 16 : 8;
            $capacityBits = self::EC_M_SPECS[$v][0] * 8;
            $neededBits = 4 + $charCountBits + ($byteLen * 8);
            if ($neededBits <= $capacityBits) {
                return $v;
            }
        }

        throw new \InvalidArgumentException('QR payload exceeds supported length.');
    }

    /**
     * @param  list<int>  $bytes
     * @return list<int>
     */
    private function buildDataCodewords(array $bytes, int $version, int $totalDataCodewords): array
    {
        $bits = '0100'; // Byte mode indicator
        $countBits = $version >= 10 ? 16 : 8;
        $bits .= str_pad(decbin(count($bytes)), $countBits, '0', STR_PAD_LEFT);

        foreach ($bytes as $byte) {
            $bits .= str_pad(decbin($byte), 8, '0', STR_PAD_LEFT);
        }

        $maxBits = $totalDataCodewords * 8;
        $terminatorLen = min(4, $maxBits - strlen($bits));
        $bits .= str_repeat('0', $terminatorLen);

        $remainder = strlen($bits) % 8;
        if ($remainder !== 0) {
            $bits .= str_repeat('0', 8 - $remainder);
        }

        $codewords = [];
        foreach (str_split($bits, 8) as $byteStr) {
            $codewords[] = (int) bindec($byteStr);
        }

        $padBytes = [0xEC, 0x11];
        $padIndex = 0;
        while (count($codewords) < $totalDataCodewords) {
            $codewords[] = $padBytes[$padIndex % 2];
            $padIndex++;
        }

        return $codewords;
    }

    /**
     * @param  list<int>  $dataCodewords
     * @param  array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}  $spec
     * @return list<int>
     */
    private function interleaveBlocks(array $dataCodewords, array $spec): array
    {
        [, $ecPerBlock, $g1Count, $g1Data, $g2Count, $g2Data] = $spec;

        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;

        for ($i = 0; $i < $g1Count; $i++) {
            $block = array_slice($dataCodewords, $offset, $g1Data);
            $offset += $g1Data;
            $dataBlocks[] = $block;
            $ecBlocks[] = $this->rsCompute($block, $ecPerBlock);
        }

        for ($i = 0; $i < $g2Count; $i++) {
            $block = array_slice($dataCodewords, $offset, $g2Data);
            $offset += $g2Data;
            $dataBlocks[] = $block;
            $ecBlocks[] = $this->rsCompute($block, $ecPerBlock);
        }

        $result = [];
        $maxDataLen = max($g1Data, $g2Data);
        for ($col = 0; $col < $maxDataLen; $col++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$col])) {
                    $result[] = $block[$col];
                }
            }
        }

        for ($col = 0; $col < $ecPerBlock; $col++) {
            foreach ($ecBlocks as $block) {
                if (isset($block[$col])) {
                    $result[] = $block[$col];
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private function rsCompute(array $data, int $ecLen): array
    {
        $gen = $this->rsGeneratorPoly($ecLen);
        $msg = array_merge($data, array_fill(0, $ecLen, 0));
        $dataLen = count($data);

        for ($i = 0; $i < $dataLen; $i++) {
            $coef = $msg[$i];
            if ($coef !== 0) {
                for ($j = 0; $j <= $ecLen; $j++) {
                    $msg[$i + $j] ^= $this->gfMul($gen[$j], $coef);
                }
            }
        }

        return array_slice($msg, $dataLen);
    }

    /**
     * @return list<int>
     */
    private function rsGeneratorPoly(int $degree): array
    {
        $poly = [1];
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($poly) + 1, 0);
            $root = $this->gfPow2($i);
            foreach ($poly as $idx => $coef) {
                $next[$idx] ^= $coef;
                $next[$idx + 1] ^= $this->gfMul($coef, $root);
            }
            $poly = $next;
        }

        return $poly;
    }

    private function gfPow2(int $exp): int
    {
        $val = 1;
        for ($i = 0; $i < $exp; $i++) {
            $val <<= 1;
            if ($val & 0x100) {
                $val ^= 0x11D;
            }
        }

        return $val;
    }

    private function gfMul(int $a, int $b): int
    {
        $res = 0;
        for ($i = 0; $i < 8; $i++) {
            if ($b & 1) {
                $res ^= $a;
            }
            $hi = $a & 0x80;
            $a = ($a << 1) & 0xFF;
            if ($hi) {
                $a ^= 0x1D;
            }
            $b >>= 1;
        }

        return $res;
    }

    private function placeFinderPatterns(array &$matrix, array &$reserved, int $size): void
    {
        $origins = [
            [0, 0],
            [$size - 7, 0],
            [0, $size - 7],
        ];

        foreach ($origins as [$ox, $oy]) {
            for ($dy = -1; $dy <= 7; $dy++) {
                for ($dx = -1; $dx <= 7; $dx++) {
                    $x = $ox + $dx;
                    $y = $oy + $dy;
                    if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) {
                        continue;
                    }
                    $isDark = ($dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6)
                        && (
                            $dx === 0 || $dx === 6 || $dy === 0 || $dy === 6
                            || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4)
                        );
                    $matrix[$y][$x] = $isDark ? 1 : 0;
                    $reserved[$y][$x] = true;
                }
            }
        }
    }

    private function placeAlignmentPatterns(array &$matrix, array &$reserved, int $version): void
    {
        $coords = self::ALIGNMENT_POSITIONS[$version] ?? [];
        foreach ($coords as $cy) {
            foreach ($coords as $cx) {
                if ($reserved[$cy][$cx]) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $x = $cx + $dx;
                        $y = $cy + $dy;
                        $isDark = abs($dx) === 2 || abs($dy) === 2 || ($dx === 0 && $dy === 0);
                        $matrix[$y][$x] = $isDark ? 1 : 0;
                        $reserved[$y][$x] = true;
                    }
                }
            }
        }
    }

    private function placeTimingPatterns(array &$matrix, array &$reserved, int $size): void
    {
        for ($i = 8; $i < $size - 8; $i++) {
            $bit = ($i % 2 === 0) ? 1 : 0;
            if (! $reserved[6][$i]) {
                $matrix[6][$i] = $bit;
                $reserved[6][$i] = true;
            }
            if (! $reserved[$i][6]) {
                $matrix[$i][6] = $bit;
                $reserved[$i][6] = true;
            }
        }
    }

    private function placeDarkModule(array &$matrix, array &$reserved, int $version): void
    {
        $y = (4 * $version) + 9;
        $matrix[$y][8] = 1;
        $reserved[$y][8] = true;
    }

    private function reserveFormatAndVersionAreas(array &$reserved, int $size, int $version): void
    {
        for ($i = 0; $i <= 8; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }

        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = $size - 11; $j < $size - 8; $j++) {
                    $reserved[$i][$j] = true;
                    $reserved[$j][$i] = true;
                }
            }
        }
    }

    /**
     * @param  list<int>  $codewords
     */
    private function placeDataBits(array &$matrix, array $reserved, int $size, array $codewords): void
    {
        $bitIndex = 0;
        $totalBits = count($codewords) * 8;
        $upward = true;

        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }

            for ($step = 0; $step < $size; $step++) {
                $y = $upward ? ($size - 1 - $step) : $step;
                for ($colOffset = 0; $colOffset < 2; $colOffset++) {
                    $x = $right - $colOffset;
                    if ($reserved[$y][$x]) {
                        continue;
                    }

                    $bit = 0;
                    if ($bitIndex < $totalBits) {
                        $byte = $codewords[intdiv($bitIndex, 8)];
                        $bit = ($byte >> (7 - ($bitIndex % 8))) & 1;
                        $bitIndex++;
                    }
                    $matrix[$y][$x] = $bit;
                }
            }

            $upward = ! $upward;
        }
    }

    private function applyMask(array $matrix, array $reserved, int $size, int $mask): array
    {
        $result = $matrix;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($reserved[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($y + $x) % 2) === 0,
                    1 => ($y % 2) === 0,
                    2 => ($x % 3) === 0,
                    3 => (($y + $x) % 3) === 0,
                    4 => ((intdiv($y, 2) + intdiv($x, 3)) % 2) === 0,
                    5 => ((($y * $x) % 2) + (($y * $x) % 3)) === 0,
                    6 => (((($y * $x) % 2) + (($y * $x) % 3)) % 2) === 0,
                    7 => (((($y + $x) % 2) + (($y * $x) % 3)) % 2) === 0,
                    default => false,
                };

                if ($invert) {
                    $result[$y][$x] ^= 1;
                }
            }
        }

        return $result;
    }

    private function placeFormatInfo(array &$matrix, int $size, int $mask): void
    {
        $info = self::FORMAT_INFO_M[$mask];

        for ($i = 0; $i < 15; $i++) {
            $bit = ($info >> $i) & 1;

            if ($i < 6) {
                $matrix[$i][8] = $bit;
            } elseif ($i < 8) {
                $matrix[$i + 1][8] = $bit;
            } else {
                $matrix[$size - 15 + $i][8] = $bit;
            }

            if ($i < 8) {
                $matrix[8][$size - 1 - $i] = $bit;
            } elseif ($i < 9) {
                $matrix[8][15 - $i] = $bit;
            } else {
                $matrix[8][14 - $i] = $bit;
            }
        }
    }

    private function placeVersionInfo(array &$matrix, int $size, int $version): void
    {
        $info = self::VERSION_INFO[$version] ?? null;
        if ($info === null) {
            return;
        }

        for ($i = 0; $i < 18; $i++) {
            $bit = ($info >> $i) & 1;
            $row = intdiv($i, 3);
            $col = $size - 11 + ($i % 3);
            $matrix[$row][$col] = $bit;
            $matrix[$col][$row] = $bit;
        }
    }

    private function evaluatePenalty(array $matrix, int $size): int
    {
        $penalty = 0;

        for ($y = 0; $y < $size; $y++) {
            $runColor = $matrix[$y][0];
            $runLen = 1;
            for ($x = 1; $x < $size; $x++) {
                if ($matrix[$y][$x] === $runColor) {
                    $runLen++;
                } else {
                    if ($runLen >= 5) {
                        $penalty += 3 + ($runLen - 5);
                    }
                    $runColor = $matrix[$y][$x];
                    $runLen = 1;
                }
            }
            if ($runLen >= 5) {
                $penalty += 3 + ($runLen - 5);
            }
        }

        for ($x = 0; $x < $size; $x++) {
            $runColor = $matrix[0][$x];
            $runLen = 1;
            for ($y = 1; $y < $size; $y++) {
                if ($matrix[$y][$x] === $runColor) {
                    $runLen++;
                } else {
                    if ($runLen >= 5) {
                        $penalty += 3 + ($runLen - 5);
                    }
                    $runColor = $matrix[$y][$x];
                    $runLen = 1;
                }
            }
            if ($runLen >= 5) {
                $penalty += 3 + ($runLen - 5);
            }
        }

        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $c = $matrix[$y][$x];
                if ($c === $matrix[$y][$x + 1] && $c === $matrix[$y + 1][$x] && $c === $matrix[$y + 1][$x + 1]) {
                    $penalty += 3;
                }
            }
        }

        return $penalty;
    }
}
