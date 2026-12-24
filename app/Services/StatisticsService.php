<?php

namespace App\Services;

use App\Models\AudioRequest;
use App\Models\AudioTrack;
use App\Models\Comment;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StatisticsService
{
    public const string CACHE_KEY = 'site:statistics:v1';

    public function __construct(
        private readonly SiteSettingsService $siteSettings,
    ) {}

    /**
     * Return cached statistics without hitting the database on every request.
     * Only computes on a cold cache (e.g., first boot before the hourly cron runs).
     *
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        return Cache::lock(self::CACHE_KEY.':lock', 30)->block(10, function (): array {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }

            return $this->refresh();
        });
    }

    /**
     * Recompute all statistics from the database and store them in the cache.
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $data = $this->computeStatistics();
        Cache::forever(self::CACHE_KEY, $data);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function computeStatistics(): array
    {
        // 1. Media statistics (published & coming_soon)
        $mediaCounts = MediaItem::query()
            ->selectRaw("
                COUNT(CASE WHEN status = 'published' THEN 1 END) as total_published,
                COUNT(CASE WHEN status = 'published' AND type = 'movie' THEN 1 END) as movies,
                COUNT(CASE WHEN status = 'published' AND type = 'series' THEN 1 END) as series,
                COUNT(CASE WHEN status = 'published' AND type = 'documentary' THEN 1 END) as documentaries,
                COUNT(CASE WHEN status = 'coming_soon' THEN 1 END) as coming_soon,
                COALESCE(SUM(CASE WHEN status = 'published' THEN download_count ELSE 0 END), 0) as total_media_downloads
            ")
            ->first();

        $genreCounts = [];
        $imdbRatingsSum = 0.0;
        $imdbRatingsCount = 0;

        MediaItem::query()
            ->where('status', 'published')
            ->select(['id', 'genres', 'imdb_rating'])
            ->chunkById(1000, function ($items) use (&$genreCounts, &$imdbRatingsSum, &$imdbRatingsCount): void {
                foreach ($items as $item) {
                    if ($item->imdb_rating !== null && (float) $item->imdb_rating > 0) {
                        $imdbRatingsSum += (float) $item->imdb_rating;
                        $imdbRatingsCount++;
                    }
                    if (! is_array($item->genres)) {
                        continue;
                    }
                    foreach ($item->genres as $genre) {
                        $name = trim((string) $genre);
                        if ($name === '' || in_array($name, ['Popüler', 'Karışık'], true)) {
                            continue;
                        }
                        $genreCounts[$name] = ($genreCounts[$name] ?? 0) + 1;
                    }
                }
            });

        arsort($genreCounts);
        $topGenres = [];
        foreach (array_slice($genreCounts, 0, 14, true) as $name => $count) {
            $topGenres[] = ['name' => $name, 'count' => $count];
        }

        // 2. Audio track statistics (probe_status = 'done' on published media)
        $tracksByTypeRaw = AudioTrack::query()
            ->join('media_items', 'media_items.id', '=', 'audio_tracks.media_item_id')
            ->where('media_items.status', 'published')
            ->where('audio_tracks.probe_status', 'done')
            ->selectRaw('media_items.type, COUNT(*) as cnt')
            ->groupBy('media_items.type')
            ->pluck('cnt', 'type');

        $extensionCounts = [];
        $codecCounts = [];
        $channelCounts = [];
        $fpsCounts = [];
        $sourceCounts = [];
        $editionCounts = [];
        $totalAudioBytes = 0;
        $totalAudioMinutes = 0;
        $totalAudioTracks = 0;
        $totalTrackDownloads = 0;

        AudioTrack::query()
            ->join('media_items', 'media_items.id', '=', 'audio_tracks.media_item_id')
            ->leftJoin('audio_sources', 'audio_sources.id', '=', 'audio_tracks.audio_source_id')
            ->leftJoin('audio_editions', 'audio_editions.id', '=', 'audio_tracks.audio_edition_id')
            ->where('media_items.status', 'published')
            ->where('audio_tracks.probe_status', 'done')
            ->select([
                'audio_tracks.id',
                'audio_tracks.file_name',
                'audio_tracks.file_path',
                'audio_tracks.codec',
                'audio_tracks.channels',
                'audio_tracks.fps',
                'audio_tracks.audio_source',
                'audio_tracks.source_release',
                'audio_tracks.edition',
                'audio_tracks.file_size_text',
                'audio_tracks.duration_minutes',
                'audio_tracks.download_count',
                'audio_sources.name as source_ref_name',
                'audio_editions.name as edition_ref_name',
            ])
            ->chunkById(2000, function ($tracks) use (
                &$extensionCounts,
                &$codecCounts,
                &$channelCounts,
                &$fpsCounts,
                &$sourceCounts,
                &$editionCounts,
                &$totalAudioBytes,
                &$totalAudioMinutes,
                &$totalAudioTracks,
                &$totalTrackDownloads
            ): void {
                foreach ($tracks as $track) {
                    $fileName = trim((string) ($track->file_name ?: $track->file_path));
                    if ($fileName !== '' && $this->siteSettings->isSubtitleExtension($fileName)) {
                        continue;
                    }

                    $totalAudioTracks++;
                    $totalTrackDownloads += (int) ($track->download_count ?? 0);
                    $totalAudioMinutes += max(0, (int) ($track->duration_minutes ?? 0));
                    $totalAudioBytes += $this->parseSizeTextToBytes((string) ($track->file_size_text ?? ''));

                    if ($fileName !== '') {
                        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                        if ($ext !== '') {
                            $extensionCounts[$ext] = ($extensionCounts[$ext] ?? 0) + 1;
                        }
                    }

                    $codec = trim((string) ($track->codec ?? ''));
                    if ($codec !== '' && $codec !== '-') {
                        $codecCounts[$codec] = ($codecCounts[$codec] ?? 0) + 1;
                    }

                    $channels = trim((string) ($track->channels ?? ''));
                    if ($channels !== '' && $channels !== '-') {
                        $channelCounts[$channels] = ($channelCounts[$channels] ?? 0) + 1;
                    }

                    $fps = trim((string) ($track->fps ?? ''));
                    if ($fps !== '' && $fps !== '-') {
                        $fpsCounts[$fps] = ($fpsCounts[$fps] ?? 0) + 1;
                    }

                    $source = trim((string) ($track->source_ref_name ?: $track->audio_source ?: $track->source_release));
                    if ($source !== '' && $source !== '-') {
                        $sourceCounts[$source] = ($sourceCounts[$source] ?? 0) + 1;
                    }

                    $edition = trim((string) ($track->edition_ref_name ?: $track->edition));
                    if ($edition !== '' && $edition !== '-') {
                        $editionCounts[$edition] = ($editionCounts[$edition] ?? 0) + 1;
                    }
                }
            }, 'audio_tracks.id', 'id');

        // 3. Subtitle statistics (track_subtitles linked to published media)
        $subtitleTotal = 0;
        $subtitleForced = 0;
        $subtitleNormal = 0;
        $subtitleBytes = 0;
        $subtitleExtensions = [];
        $subtitleByType = ['movie' => 0, 'series' => 0, 'documentary' => 0];

        TrackSubtitle::query()
            ->leftJoin('audio_tracks', 'audio_tracks.id', '=', 'track_subtitles.audio_track_id')
            ->leftJoin('media_items', 'media_items.id', '=', DB::raw('COALESCE(track_subtitles.media_item_id, audio_tracks.media_item_id)'))
            ->where(function ($q): void {
                $q->where('media_items.status', 'published')
                    ->orWhereNull('media_items.id');
            })
            ->select([
                'track_subtitles.id',
                'track_subtitles.extension',
                'track_subtitles.file_name',
                'track_subtitles.is_forced',
                'track_subtitles.file_size_text',
                'media_items.type as media_type',
            ])
            ->chunkById(2000, function ($subs) use (
                &$subtitleTotal,
                &$subtitleForced,
                &$subtitleNormal,
                &$subtitleBytes,
                &$subtitleExtensions,
                &$subtitleByType
            ): void {
                foreach ($subs as $sub) {
                    $subtitleTotal++;
                    $isForced = (bool) $sub->is_forced;
                    if ($isForced) {
                        $subtitleForced++;
                    } else {
                        $subtitleNormal++;
                    }

                    $subtitleBytes += $this->parseSizeTextToBytes((string) ($sub->file_size_text ?? ''));

                    $ext = strtolower(trim((string) $sub->extension));
                    if ($ext === '' && $sub->file_name) {
                        $ext = strtolower(pathinfo((string) $sub->file_name, PATHINFO_EXTENSION));
                    }
                    if ($ext !== '') {
                        if (! isset($subtitleExtensions[$ext])) {
                            $subtitleExtensions[$ext] = ['extension' => $ext, 'total' => 0, 'forced' => 0];
                        }
                        $subtitleExtensions[$ext]['total']++;
                        if ($isForced) {
                            $subtitleExtensions[$ext]['forced']++;
                        }
                    }

                    $mType = (string) ($sub->media_type ?? '');
                    if (isset($subtitleByType[$mType])) {
                        $subtitleByType[$mType]++;
                    }
                }
            }, 'track_subtitles.id', 'id');

        uasort($subtitleExtensions, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        // 4. Community & platform activity
        $totalUsers = User::count();
        $totalComments = Comment::count();
        $totalAudioRequests = AudioRequest::count();
        $completedAudioRequests = AudioRequest::where('status', 'completed')->count();
        $totalConversions = ConversionJob::where('status', 'completed')->count();
        $totalDownloadLogs = DownloadLog::count();

        return [
            'media' => [
                'total_published' => (int) ($mediaCounts->total_published ?? 0),
                'movies' => (int) ($mediaCounts->movies ?? 0),
                'series' => (int) ($mediaCounts->series ?? 0),
                'documentaries' => (int) ($mediaCounts->documentaries ?? 0),
                'coming_soon' => (int) ($mediaCounts->coming_soon ?? 0),
                'avg_imdb_rating' => $imdbRatingsCount > 0 ? round($imdbRatingsSum / $imdbRatingsCount, 2) : null,
                'total_genres' => count($genreCounts),
                'top_genres' => $topGenres,
            ],
            'audio' => [
                'total_tracks' => $totalAudioTracks,
                'by_media_type' => [
                    'movie' => (int) ($tracksByTypeRaw['movie'] ?? 0),
                    'series' => (int) ($tracksByTypeRaw['series'] ?? 0),
                    'documentary' => (int) ($tracksByTypeRaw['documentary'] ?? 0),
                ],
                'distinct_extensions_count' => count($extensionCounts),
                'extensions' => $this->toSortedList($extensionCounts, 'extension'),
                'distinct_codecs_count' => count($codecCounts),
                'codecs' => $this->toSortedList($codecCounts, 'name'),
                'channels' => $this->toSortedList($channelCounts, 'name'),
                'sources' => $this->toSortedList($sourceCounts, 'name'),
                'fps_profiles' => $this->toSortedList($fpsCounts, 'name'),
                'editions' => $this->toSortedList($editionCounts, 'name'),
                'total_size_bytes' => $totalAudioBytes,
                'total_size_text' => $this->formatBytes($totalAudioBytes),
                'total_duration_minutes' => $totalAudioMinutes,
                'total_track_downloads' => $totalTrackDownloads,
            ],
            'subtitles' => [
                'total' => $subtitleTotal,
                'forced' => $subtitleForced,
                'normal' => $subtitleNormal,
                'forced_ratio' => $subtitleTotal > 0 ? round(($subtitleForced / $subtitleTotal) * 100, 1) : 0,
                'distinct_extensions_count' => count($subtitleExtensions),
                'extensions' => array_values($subtitleExtensions),
                'by_media_type' => $subtitleByType,
                'total_size_bytes' => $subtitleBytes,
                'total_size_text' => $this->formatBytes($subtitleBytes),
            ],
            'community' => [
                'total_users' => $totalUsers,
                'total_comments' => $totalComments,
                'total_audio_requests' => $totalAudioRequests,
                'completed_audio_requests' => $completedAudioRequests,
                'total_conversions' => $totalConversions,
                'total_downloads' => max((int) ($mediaCounts->total_media_downloads ?? 0), $totalDownloadLogs),
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array<string, int|string>>
     */
    private function toSortedList(array $counts, string $labelKey): array
    {
        arsort($counts);
        $result = [];
        foreach ($counts as $label => $count) {
            $result[] = [
                $labelKey => $label,
                'count' => $count,
            ];
        }

        return $result;
    }

    private function parseSizeTextToBytes(string $text): int
    {
        $normalized = strtoupper(trim($text));
        if ($normalized === '' || ! preg_match('/^([\d.,]+)\s*(B|KB|MB|GB|TB)$/i', $normalized, $m)) {
            return 0;
        }
        $num = (float) str_replace(',', '.', $m[1]);
        $unit = strtoupper($m[2]);

        return (int) round(match ($unit) {
            'TB' => $num * 1024 * 1024 * 1024 * 1024,
            'GB' => $num * 1024 * 1024 * 1024,
            'MB' => $num * 1024 * 1024,
            'KB' => $num * 1024,
            default => $num,
        });
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        if ($bytes >= 1024 * 1024 * 1024 * 1024) {
            return number_format($bytes / (1024 * 1024 * 1024 * 1024), 2, '.', '').' TB';
        }
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / (1024 * 1024 * 1024), 2, '.', '').' GB';
        }
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, '.', '').' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1, '.', '').' KB';
        }

        return $bytes.' B';
    }
}
