<?php

namespace App\Services;

use App\Models\AudioTrack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TorrentioService
{
    private const VIDEO_EXTENSIONS = ['mkv', 'mp4', 'avi', 'mov', 'm4v', 'wmv', 'ts', 'm2ts', 'webm', 'flv'];

    /**
     * Search Torrentio streams by IMDb ID (and optional season/episode for series).
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(
        string $imdbId,
        string $type = 'movie',
        ?int $season = null,
        ?int $episode = null,
        ?AudioTrack $track = null,
    ): array {
        $imdbId = trim($imdbId);
        if (! preg_match('/^tt\d{5,}$/i', $imdbId)) {
            throw new RuntimeException('Geçerli bir IMDb ID bulunamadı.');
        }

        $isSeries = $type === 'series' && $season !== null && $season > 0 && $episode !== null && $episode > 0;
        $cacheKey = $isSeries
            ? "torrentio:series:{$imdbId}:{$season}:{$episode}"
            : "torrentio:movie:{$imdbId}";

        $streams = Cache::remember($cacheKey, now()->addHours(6), function () use ($imdbId, $isSeries, $season, $episode): array {
            $baseUrl = rtrim((string) config('services.torrentio.base_url', 'https://torrentio.strem.fun'), '/');
            $endpoint = $isSeries
                ? "{$baseUrl}/stream/series/{$imdbId}:{$season}:{$episode}.json"
                : "{$baseUrl}/stream/movie/{$imdbId}.json";

            $response = Http::timeout(12)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (compatible; TSI-Media/1.0)',
                    'Accept' => 'application/json',
                ])
                ->get($endpoint);

            if (! $response->successful()) {
                throw new RuntimeException("Torrentio API yanıt vermedi (HTTP {$response->status()}).");
            }

            $data = $response->json();

            return is_array($data['streams'] ?? null) ? $data['streams'] : [];
        });

        $results = [];
        $seen = [];

        foreach ($streams as $stream) {
            if (! is_array($stream)) {
                continue;
            }
            $infoHash = strtolower(trim((string) ($stream['infoHash'] ?? '')));
            if (! preg_match('/^[a-f0-9]{40}$/', $infoHash)) {
                continue;
            }

            $fileIdx = isset($stream['fileIdx']) && is_numeric($stream['fileIdx']) ? (int) $stream['fileIdx'] : -1;
            $dedupeKey = "{$infoHash}:{$fileIdx}";
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $rawTitle = (string) ($stream['title'] ?? '');
            $rawName = (string) ($stream['name'] ?? '');
            $filename = (string) ($stream['behaviorHints']['filename'] ?? '');

            $firstLine = trim(strtok($rawTitle, "\n") ?: $rawName);
            $displayTitle = $filename !== '' ? $filename : $firstLine;

            if (! $this->looksLikeVideo($displayTitle)) {
                continue;
            }

            $sizeBytes = $this->parseSizeBytes($rawTitle);
            $seeders = $this->parseSeeders($rawTitle);
            $quality = $this->detectQuality($rawName.' '.$displayTitle);

            $compat = $this->scoreCompatibility($displayTitle, $rawName, $track);

            $results[] = [
                'info_hash' => $infoHash,
                'file_index' => $fileIdx,
                'title' => $displayTitle,
                'quality' => $quality,
                'size_bytes' => $sizeBytes,
                'seeders' => $seeders,
                'compatibility_score' => $compat['score'],
                'compatibility_label' => $compat['label'],
            ];
        }

        usort($results, static function (array $a, array $b): int {
            $sizeA = $a['size_bytes'] ?? PHP_INT_MAX;
            $sizeB = $b['size_bytes'] ?? PHP_INT_MAX;
            $cmp = $sizeA <=> $sizeB;
            if ($cmp !== 0) {
                return $cmp;
            }

            return $b['seeders'] <=> $a['seeders'];
        });

        return $results;
    }

    private function looksLikeVideo(string $name): bool
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '') {
            return in_array($ext, self::VIDEO_EXTENSIONS, true);
        }

        // If no extension in title, exclude obvious archive/executable tokens.
        return preg_match('/\.(exe|zip|rar|7z|iso|nfo|txt|srt|ass|mp3|flac)$/i', $name) !== 1;
    }

    public function parseSizeBytes(string $text): ?int
    {
        if (preg_match('/💾\s*([0-9]+(?:[.,][0-9]+)?)\s*(TB|GB|MB|KB|B)\b/iu', $text, $m) === 1
            || preg_match('/\b([0-9]+(?:[.,][0-9]+)?)\s*(TB|GB|MB)\b/i', $text, $m) === 1) {
            $num = (float) str_replace(',', '.', $m[1]);
            $unit = strtoupper($m[2]);

            return match ($unit) {
                'TB' => (int) round($num * 1024 * 1024 * 1024 * 1024),
                'GB' => (int) round($num * 1024 * 1024 * 1024),
                'MB' => (int) round($num * 1024 * 1024),
                'KB' => (int) round($num * 1024),
                default => (int) round($num),
            };
        }

        return null;
    }

    public function parseSeeders(string $text): int
    {
        if (preg_match('/👤\s*(\d+)/u', $text, $m) === 1) {
            return (int) $m[1];
        }

        return 0;
    }

    private function detectQuality(string $text): string
    {
        foreach (['2160p', '4K', '1080p', '720p', '480p'] as $res) {
            if (stripos($text, $res) !== false) {
                return $res;
            }
        }

        return 'Bilinmiyor';
    }

    /**
     * @return array{score: int, label: string|null}
     */
    private function scoreCompatibility(string $title, string $providerName, ?AudioTrack $track): array
    {
        if (! $track) {
            return ['score' => 0, 'label' => null];
        }

        $score = 0;
        $haystack = strtolower($title.' '.$providerName);
        $trackMeta = strtolower(implode(' ', array_filter([
            (string) ($track->audio_source ?? ''),
            (string) ($track->file_name ?? ''),
            (string) ($track->original_file_name ?? ''),
            (string) ($track->note ?? ''),
        ])));

        $sources = [
            'web-dl' => ['web-dl', 'webdl', 'webrip', 'amzn', 'nf', 'dsnp', 'atvp', 'hmax'],
            'bluray' => ['bluray', 'bdrip', 'brrip', 'remux'],
            'hdtv' => ['hdtv', 'pdtv'],
        ];

        foreach ($sources as $group => $tokens) {
            $trackHas = false;
            $torrentHas = false;
            foreach ($tokens as $token) {
                if (str_contains($trackMeta, $token)) {
                    $trackHas = true;
                }
                if (str_contains($haystack, $token)) {
                    $torrentHas = true;
                }
            }
            if ($trackHas && $torrentHas) {
                $score += 50;
                break;
            }
        }

        if ($score >= 50) {
            return ['score' => $score, 'label' => 'Sesle Uyumlu'];
        }

        return ['score' => $score, 'label' => null];
    }
}
