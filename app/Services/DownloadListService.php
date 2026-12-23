<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\DownloadListItem;
use App\Models\DownloadLog;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class DownloadListService
{
    public function __construct(
        private readonly VipAccessService $vip,
        private readonly MediaDownloadService $downloads,
    ) {}

    /**
     * Add a single audio track (movie track or series episode track) to the user's download list.
     */
    public function addTrack(User $user, int $trackId, ?string $ip = null): DownloadListItem
    {
        $track = AudioTrack::with(['mediaItem', 'subtitles'])->findOrFail($trackId);
        $this->downloads->authorize($user, $track, $ip, false);

        return DB::transaction(function () use ($user, $track): DownloadListItem {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $exists = DownloadListItem::where('user_id', $account->id)
                ->where('item_type', DownloadListItem::TYPE_TRACK)
                ->where('audio_track_id', $track->id)
                ->exists();

            if ($exists) {
                $this->abortJson(409, 'Bu ses dosyası zaten indirme listenizde.');
            }

            $this->assertWithinListLimit($account);

            return DownloadListItem::create([
                'user_id' => $account->id,
                'media_item_id' => $track->media_item_id,
                'item_type' => DownloadListItem::TYPE_TRACK,
                'audio_track_id' => $track->id,
                'season_number' => $track->season_number,
            ]);
        }, 3);
    }

    /**
     * Add an entire series season to the user's download list.
     */
    public function addSeason(User $user, int $mediaId, int $seasonNumber, ?string $ip = null, ?string $audioSource = null): DownloadListItem
    {
        $media = MediaItem::where('status', 'published')->findOrFail($mediaId);
        if (! in_array($media->type, ['series', 'documentary'], true)) {
            $this->abortJson(422, 'Sezon bazlı ekleme yalnızca diziler ve sezonlu belgeseller için kullanılabilir.');
        }

        $normalizedSource = $this->normalizeAudioSource($audioSource);

        $tracks = AudioTrack::with(['subtitles', 'audioSourceRef:id,name'])
            ->where('media_item_id', $media->id)
            ->where('season_number', $seasonNumber)
            ->where('probe_status', 'done')
            ->orderBy('episode_number')
            ->orderBy('id')
            ->get();

        $tracks = $this->filterTracksBySource($tracks, $normalizedSource);

        if ($tracks->isEmpty()) {
            $this->abortJson(404, 'Bu sezon için indirilebilir ses dosyası bulunamadı.');
        }

        foreach ($tracks as $track) {
            $track->setRelation('mediaItem', $media);
            $this->downloads->authorize($user, $track, $ip, false);
        }

        return DB::transaction(function () use ($user, $media, $seasonNumber, $normalizedSource): DownloadListItem {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $exists = DownloadListItem::where('user_id', $account->id)
                ->where('media_item_id', $media->id)
                ->where('item_type', DownloadListItem::TYPE_SEASON)
                ->where('season_number', $seasonNumber)
                ->where('audio_source', $normalizedSource)
                ->exists();

            if ($exists) {
                $label = $this->formatAudioSourceLabel($normalizedSource);
                $suffix = $label !== '' ? " ({$label})" : '';
                $this->abortJson(409, "Sezon {$seasonNumber}{$suffix} zaten indirme listenizde.");
            }

            $this->assertWithinListLimit($account);

            return DownloadListItem::create([
                'user_id' => $account->id,
                'media_item_id' => $media->id,
                'item_type' => DownloadListItem::TYPE_SEASON,
                'audio_track_id' => null,
                'season_number' => $seasonNumber,
                'audio_source' => $normalizedSource,
            ]);
        }, 3);
    }

    public function removeItem(User $user, int $itemId): void
    {
        $item = DownloadListItem::where('user_id', $user->id)->findOrFail($itemId);
        $item->delete();
    }

    public function clear(User $user): void
    {
        DownloadListItem::where('user_id', $user->id)->delete();
    }

    /**
     * Build the full download list payload with deduplicated file counts, sizes, and quota calculations.
     *
     * @return array<string, mixed>
     */
    public function getSummary(User $user): array
    {
        $listItems = DownloadListItem::with([
            'mediaItem',
            'audioTrack.subtitles.gatewayServer',
            'audioTrack.gatewayServer',
            'audioTrack.replicas',
            'audioTrack.audioSourceRef:id,name',
        ])
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $seasonTrackGroups = $this->loadSeasonTrackGroups($listItems);

        $formattedItems = [];
        foreach ($listItems as $entry) {
            $media = $entry->mediaItem;
            if (! $media) {
                continue;
            }

            if ($entry->item_type === DownloadListItem::TYPE_SEASON) {
                $tracks = $this->tracksForSeasonEntry($entry, $seasonTrackGroups);
                $subCount = $tracks->sum(fn (AudioTrack $t): int => $t->subtitles->count());
                $bytes = $this->sumTracksBytes($tracks);
                $sourceLabel = $this->formatAudioSourceLabel((string) ($entry->audio_source ?? ''));

                $formattedItems[] = [
                    'id' => $entry->id,
                    'item_type' => $entry->item_type,
                    'media_item_id' => $media->id,
                    'media_title' => $media->title,
                    'media_type' => $media->type,
                    'media_slug' => $media->slug,
                    'poster_url' => $media->poster_url,
                    'release_year' => $media->release_year,
                    'season_number' => $entry->season_number,
                    'audio_source' => $entry->audio_source ?: null,
                    'audio_track_id' => null,
                    'track_title' => $sourceLabel !== ''
                        ? "Sezon {$entry->season_number} ({$sourceLabel})"
                        : "Sezon {$entry->season_number} (Tüm Bölümler)",
                    'episode_code' => null,
                    'file_name' => $sourceLabel !== ''
                        ? sprintf('%s - Sezon %02d (%s)', $media->title, (int) $entry->season_number, $sourceLabel)
                        : sprintf('%s - Sezon %02d', $media->title, (int) $entry->season_number),
                    'codec' => null,
                    'audio_count' => $tracks->count(),
                    'subtitle_count' => $subCount,
                    'file_count' => $tracks->count() + $subCount,
                    'total_bytes' => $bytes,
                    'total_size_text' => $this->formatBytes($bytes),
                    'created_at' => $entry->created_at?->toIso8601String(),
                ];
            } elseif ($entry->audioTrack) {
                $track = $entry->audioTrack;
                $subCount = $track->subtitles->count();
                $bytes = $this->sumTracksBytes(collect([$track]));

                $formattedItems[] = [
                    'id' => $entry->id,
                    'item_type' => $entry->item_type,
                    'media_item_id' => $media->id,
                    'media_title' => $media->title,
                    'media_type' => $media->type,
                    'media_slug' => $media->slug,
                    'poster_url' => $media->poster_url,
                    'release_year' => $media->release_year,
                    'season_number' => $track->season_number,
                    'audio_track_id' => $track->id,
                    'track_title' => $track->title,
                    'episode_code' => $track->episode_code,
                    'file_name' => $track->file_name,
                    'codec' => $track->codec,
                    'audio_count' => 1,
                    'subtitle_count' => $subCount,
                    'file_count' => 1 + $subCount,
                    'total_bytes' => $bytes,
                    'total_size_text' => $this->formatBytes($bytes),
                    'created_at' => $entry->created_at?->toIso8601String(),
                ];
            }
        }

        $resolved = $this->resolveUniqueTracks($listItems, $seasonTrackGroups);
        $audioCount = $resolved['tracks']->count();
        $subtitleCount = $resolved['subtitles']->count();
        $totalFiles = $audioCount + $subtitleCount;
        $totalBytes = $this->sumTracksBytes($resolved['tracks']);
        $requiredQuota = $this->calculateRequiredQuota($resolved['tracks']);
        $remainingQuota = $this->vip->getRemainingDownloadQuota($user);
        $afterQuota = $remainingQuota === null ? null : max(0, $remainingQuota - $requiredQuota);
        $maxItems = $this->vip->getMaxDownloadListItems($user);
        $zipStatus = $this->vip->getZipDownloadStatus($user, 'toplu ZIP');
        $policy = $this->vip->downloadPolicy($user);

        return [
            'items' => $formattedItems,
            'summary' => [
                'total_items' => count($formattedItems),
                'total_audio_files' => $audioCount,
                'total_subtitle_files' => $subtitleCount,
                'total_files' => $totalFiles,
                'total_bytes' => $totalBytes,
                'total_size_text' => $this->formatBytes($totalBytes),
                'required_quota' => $requiredQuota,
                'remaining_quota' => $remainingQuota,
                'after_quota' => $afterQuota,
                'has_sufficient_quota' => $remainingQuota === null || $remainingQuota >= $requiredQuota,
                'max_items' => $maxItems,
                'can_zip_download' => $zipStatus['allowed'],
                'zip_denial_reason' => $zipStatus['reason'],
                'zip_denial_message' => $zipStatus['message'],
                'zip_limit' => $zipStatus['limit'],
                'zip_remaining_quota' => $zipStatus['remaining'],
                'zip_period_label' => $zipStatus['period_label'],
                'max_zip_size_mb' => $policy['max_zip_size_mb'],
                'max_zip_file_count' => $policy['max_zip_file_count'],
            ],
        ];
    }

    /**
     * Validate permissions & quota atomically, issue ZIP download URL, and deduct quota only on success.
     *
     * @return array<string, mixed>
     */
    public function checkout(User $user, ?string $ip = null): array
    {
        return DB::transaction(function () use ($user, $ip): array {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $listItems = DownloadListItem::with([
                'mediaItem',
                'audioTrack.subtitles.gatewayServer',
                'audioTrack.gatewayServer',
                'audioTrack.replicas.gatewayServer',
            ])
                ->where('user_id', $account->id)
                ->orderBy('id')
                ->get();

            if ($listItems->isEmpty()) {
                $this->abortJson(422, 'İndirme listenizde indirilecek içerik bulunmuyor.');
            }

            $seasonTrackGroups = $this->loadSeasonTrackGroups($listItems);
            $resolved = $this->resolveUniqueTracks($listItems, $seasonTrackGroups);
            /** @var Collection<int, AudioTrack> $tracks */
            $tracks = $resolved['tracks'];
            /** @var Collection<int, TrackSubtitle> $subtitles */
            $subtitles = $resolved['subtitles'];

            if ($tracks->isEmpty()) {
                $this->abortJson(422, 'İndirme listenizdeki içerikler için hazır ses dosyası bulunamadı.');
            }

            foreach ($tracks as $track) {
                $this->downloads->authorize($account, $track, $ip, false);
            }

            $zipStatus = $this->vip->getZipDownloadStatus($account, 'toplu ZIP');
            if (! $zipStatus['allowed']) {
                $denialMessage = $this->vip->checkCanDownloadZip($account, $ip, 'toplu ZIP')
                    ?? ($zipStatus['message'] ?? 'Toplu ZIP indirme yetkiniz bulunmuyor.');
                $statusCode = $zipStatus['reason'] === 'zip_download_limit_reached' ? 429 : 403;
                $this->abortJson($statusCode, $denialMessage, [
                    'code' => $zipStatus['reason'] === 'zip_download_limit_reached'
                        ? 'zip_download_limit_reached'
                        : 'zip_download_disabled',
                    'zip_limit' => $zipStatus['limit'],
                    'zip_remaining_quota' => $zipStatus['remaining'],
                ]);
            }

            $totalFiles = $tracks->count() + $subtitles->count();
            $totalBytes = $this->sumTracksBytes($tracks);
            $policy = $this->vip->downloadPolicy($account);

            if ($account->role !== 'admin' && $policy['max_zip_file_count'] !== null && $totalFiles > $policy['max_zip_file_count']) {
                $this->abortJson(422, "Toplu ZIP paketi en fazla {$policy['max_zip_file_count']} dosya içerebilir (mevcut: {$totalFiles}).", [
                    'code' => 'zip_file_count_exceeded',
                    'max_zip_file_count' => $policy['max_zip_file_count'],
                    'total_files' => $totalFiles,
                ]);
            }

            if ($account->role !== 'admin' && $policy['max_zip_size_mb'] !== null && $totalBytes > ($policy['max_zip_size_mb'] * 1024 * 1024)) {
                $this->abortJson(422, "Toplu ZIP paketi en fazla {$policy['max_zip_size_mb']} MB olabilir.", [
                    'code' => 'zip_size_exceeded',
                    'max_zip_size_mb' => $policy['max_zip_size_mb'],
                    'total_bytes' => $totalBytes,
                ]);
            }

            $requiredQuota = $this->calculateRequiredQuota($tracks);
            $remainingQuota = $this->vip->getRemainingDownloadQuota($account);

            if ($account->role !== 'admin' && $remainingQuota !== null && $remainingQuota < $requiredQuota) {
                $this->abortJson(422, "Yetersiz indirme kotası. Gerekli kota: {$requiredQuota}, mevcut kalan kotanız: {$remainingQuota}.", [
                    'code' => 'insufficient_quota',
                    'required_quota' => $requiredQuota,
                    'remaining_quota' => $remainingQuota,
                ]);
            }

            $archiveName = sprintf('TSI_Indirme_Listesi_%s.zip', now()->format('Ymd_His'));
            $downloadUrl = null;

            $gatewayZip = $this->downloads->issueBulkZipStreamGatewayDownload($account, $tracks, $archiveName, $ip);
            if ($gatewayZip !== null) {
                $downloadUrl = $gatewayZip['url'];
            } else {
                $localItems = $this->buildLocalZipItems($tracks);
                if ($localItems === null) {
                    $this->abortJson(422, 'Toplu ZIP indirme akışı şu anda başlatılamıyor. Dosyalar hazır değil veya gateway erişilemiyor.');
                }

                $streamToken = (string) Str::uuid();
                Cache::put("download_list_stream:{$account->id}:{$streamToken}", [
                    'archive_name' => $archiveName,
                    'items' => $localItems,
                ], now()->addMinutes(30));

                $downloadUrl = URL::temporarySignedRoute(
                    'download-list.stream',
                    now()->addMinutes(30),
                    ['userId' => $account->id, 'token' => $streamToken],
                    false
                );
            }

            // Deduct quota ONLY after the ZIP stream URL has been successfully prepared.
            if ($account->role !== 'admin') {
                if ($requiredQuota > 0) {
                    $this->vip->incrementUsageAtomic($account, 'download', $requiredQuota);
                }
                $this->vip->incrementUsageAtomic($account, 'zip_download');
            }

            $firstMedia = $tracks->first()->mediaItem;
            if ($firstMedia) {
                DownloadLog::create([
                    'user_id' => $account->id,
                    'media_item_id' => $firstMedia->id,
                    'title' => "İndirme Listesi ZIP ({$totalFiles} Dosya)",
                    'format_label' => "ZIP • {$tracks->count()} Ses".($subtitles->count() > 0 ? " / {$subtitles->count()} Altyazı" : ''),
                    'progress' => 100,
                    'poster_url' => $firstMedia->poster_url,
                ]);
            }

            foreach ($tracks->pluck('media_item_id')->unique() as $mediaId) {
                MediaItem::whereKey($mediaId)->increment('download_count');
            }

            $afterQuota = $remainingQuota === null ? null : max(0, $remainingQuota - $requiredQuota);

            return [
                'status' => 'ready',
                'archive_name' => $archiveName,
                'download_url' => $downloadUrl,
                'total_items' => $listItems->count(),
                'total_files' => $totalFiles,
                'total_bytes' => $totalBytes,
                'total_size_text' => $this->formatBytes($totalBytes),
                'required_quota' => $requiredQuota,
                'remaining_quota_after' => $afterQuota,
                'stream' => true,
            ];
        }, 3);
    }

    /**
     * Calculate total download quota required:
     * - 1 quota per unique movie/non-series audio track
     * - 1 quota total per distinct series media_item_id
     * - 0 extra quota for subtitles
     *
     * @param  Collection<int, AudioTrack>  $tracks
     */
    public function calculateRequiredQuota(Collection $tracks): int
    {
        $movieTrackCount = 0;
        $seriesIds = [];

        foreach ($tracks as $track) {
            $media = $track->mediaItem;
            if ($media && ($media->type === 'series' || ($media->type === 'documentary' && $track->season_number))) {
                $seriesIds[(int) $media->id] = true;
            } else {
                $movieTrackCount++;
            }
        }

        return $movieTrackCount + count($seriesIds);
    }

    private function assertWithinListLimit(User $user): void
    {
        $maxItems = $this->vip->getMaxDownloadListItems($user);
        if ($maxItems === null) {
            return;
        }
        if ($maxItems <= 0) {
            $this->abortJson(403, 'Mevcut VIP paketinizde indirme listesi özelliği bulunmuyor.');
        }

        $currentCount = DownloadListItem::where('user_id', $user->id)->count();
        if ($currentCount >= $maxItems) {
            $this->abortJson(
                422,
                "İndirme listesi limitinize ({$maxItems} içerik) ulaştınız. Yeni içerik eklemek için listeden öğe çıkarın veya VIP paketinizi yükseltin.",
                ['code' => 'list_limit_reached', 'max_items' => $maxItems, 'current_count' => $currentCount]
            );
        }
    }

    /**
     * @param  Collection<int, DownloadListItem>  $listItems
     * @return Collection<string, Collection<int, AudioTrack>>
     */
    private function loadSeasonTrackGroups(Collection $listItems): Collection
    {
        $seasonEntries = $listItems->where('item_type', DownloadListItem::TYPE_SEASON);
        if ($seasonEntries->isEmpty()) {
            return collect();
        }

        $mediaIds = $seasonEntries->pluck('media_item_id')->unique()->values()->all();
        $seasonNumbers = $seasonEntries->pluck('season_number')->filter(fn ($v) => $v !== null)->unique()->values()->all();

        $tracks = AudioTrack::with(['mediaItem', 'audioSourceRef:id,name', 'subtitles.gatewayServer', 'gatewayServer', 'replicas.gatewayServer'])
            ->whereIn('media_item_id', $mediaIds)
            ->whereIn('season_number', $seasonNumbers)
            ->where('probe_status', 'done')
            ->orderBy('episode_number')
            ->orderBy('id')
            ->get();

        return $tracks->groupBy(fn (AudioTrack $t): string => $this->seasonGroupKey((int) $t->media_item_id, (int) $t->season_number));
    }

    private function normalizeAudioSource(?string $audioSource): string
    {
        return trim((string) ($audioSource ?? ''));
    }

    private function formatAudioSourceLabel(string $audioSource): string
    {
        if ($audioSource === '') {
            return '';
        }

        return $audioSource === '__other__' ? 'Diğer' : $audioSource;
    }

    /**
     * @param  Collection<int, AudioTrack>  $tracks
     * @return Collection<int, AudioTrack>
     */
    private function filterTracksBySource(Collection $tracks, string $audioSource): Collection
    {
        if ($audioSource === '') {
            return $tracks;
        }

        return $tracks->filter(function (AudioTrack $track) use ($audioSource): bool {
            $label = trim((string) ($track->audioSourceRef?->name ?: $track->audio_source ?: ''));
            if ($audioSource === '__other__') {
                return $label === '';
            }

            return mb_strtolower($label) === mb_strtolower($audioSource);
        })->values();
    }

    /**
     * @param  Collection<string, Collection<int, AudioTrack>>  $seasonTrackGroups
     * @return Collection<int, AudioTrack>
     */
    private function tracksForSeasonEntry(DownloadListItem $entry, Collection $seasonTrackGroups): Collection
    {
        $tracks = $seasonTrackGroups->get(
            $this->seasonGroupKey((int) $entry->media_item_id, (int) $entry->season_number),
            collect()
        );

        return $this->filterTracksBySource($tracks, $this->normalizeAudioSource($entry->audio_source));
    }

    /**
     * @param  Collection<int, DownloadListItem>  $listItems
     * @param  Collection<string, Collection<int, AudioTrack>>  $seasonTrackGroups
     * @return array{tracks: Collection<int, AudioTrack>, subtitles: Collection<int, TrackSubtitle>}
     */
    private function resolveUniqueTracks(Collection $listItems, Collection $seasonTrackGroups): array
    {
        $uniqueTracks = collect();
        $uniqueSubtitles = collect();

        foreach ($listItems as $entry) {
            if ($entry->item_type === DownloadListItem::TYPE_SEASON && $entry->mediaItem) {
                $group = $this->tracksForSeasonEntry($entry, $seasonTrackGroups);
                foreach ($group as $track) {
                    if (! $uniqueTracks->has($track->id)) {
                        $uniqueTracks->put($track->id, $track);
                        foreach ($track->subtitles as $sub) {
                            if (! $uniqueSubtitles->has($sub->id)) {
                                $uniqueSubtitles->put($sub->id, $sub);
                            }
                        }
                    }
                }
            } elseif ($entry->item_type === DownloadListItem::TYPE_TRACK && $entry->audioTrack && $entry->audioTrack->probe_status === 'done') {
                $track = $entry->audioTrack;
                if (! $uniqueTracks->has($track->id)) {
                    $uniqueTracks->put($track->id, $track);
                    foreach ($track->subtitles as $sub) {
                        if (! $uniqueSubtitles->has($sub->id)) {
                            $uniqueSubtitles->put($sub->id, $sub);
                        }
                    }
                }
            }
        }

        return [
            'tracks' => $uniqueTracks->values(),
            'subtitles' => $uniqueSubtitles->values(),
        ];
    }

    /**
     * @param  Collection<int, AudioTrack>  $tracks
     * @return array<int, array{path: string, name: string}>|null
     */
    private function buildLocalZipItems(Collection $tracks): ?array
    {
        $items = [];
        $usedNames = [];

        $uniqueEntry = static function (string $entry) use (&$usedNames): string {
            $lower = strtolower($entry);
            if (! isset($usedNames[$lower])) {
                $usedNames[$lower] = 1;

                return $entry;
            }
            $usedNames[$lower]++;
            $ext = pathinfo($entry, PATHINFO_EXTENSION);
            $dir = pathinfo($entry, PATHINFO_DIRNAME);
            $stem = pathinfo($entry, PATHINFO_FILENAME);
            $prefix = ($dir !== '' && $dir !== '.') ? $dir.'/' : '';

            return $prefix.$stem.' ('.$usedNames[$lower].')'.($ext !== '' ? '.'.$ext : '');
        };

        foreach ($tracks as $track) {
            if (! $track->file_path || ! Storage::disk('local')->exists($track->file_path)) {
                return null;
            }
            $folder = $this->mediaFolderForTrack($track);
            $fileName = basename(str_replace('\\', '/', (string) $track->file_name));
            $items[] = [
                'path' => Storage::disk('local')->path($track->file_path),
                'name' => $uniqueEntry("{$folder}/{$fileName}"),
            ];

            foreach ($track->subtitles as $sub) {
                if ($sub->file_path && Storage::disk('local')->exists($sub->file_path)) {
                    $subName = basename(str_replace('\\', '/', (string) ($sub->file_name ?: $sub->file_path)));
                    $items[] = [
                        'path' => Storage::disk('local')->path($sub->file_path),
                        'name' => $uniqueEntry("{$folder}/subtitles/{$subName}"),
                    ];
                }
            }
        }

        return $items;
    }

    private function mediaFolderForTrack(AudioTrack $track): string
    {
        $media = $track->mediaItem;
        $base = preg_replace('/[\\\\\\/\\:\\*\\?\\"\\<\\>\\|]+/', '', (string) ($media?->title ?? 'Media')) ?: 'Media';
        if ($media?->release_year) {
            $base .= " ({$media->release_year})";
        }
        if (($media?->type === 'series' || $media?->type === 'documentary') && $track->season_number) {
            return sprintf('%s/Sezon %02d', $base, $track->season_number);
        }

        return $base;
    }

    /** @param Collection<int, AudioTrack> $tracks */
    private function sumTracksBytes(Collection $tracks): int
    {
        $total = 0;
        foreach ($tracks as $track) {
            $total += $this->estimateModelBytes($track);
            foreach ($track->subtitles as $sub) {
                $total += $this->estimateModelBytes($sub);
            }
        }

        return $total;
    }

    private function estimateModelBytes(AudioTrack|TrackSubtitle $model): int
    {
        if ($model instanceof AudioTrack) {
            $replicaBytes = $model->relationLoaded('replicas')
                ? $model->replicas->firstWhere('file_size_bytes', '>', 0)?->file_size_bytes
                : null;
            if ($replicaBytes && $replicaBytes > 0) {
                return (int) $replicaBytes;
            }
        }

        return $this->parseSizeTextToBytes((string) ($model->file_size_text ?? ''));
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

    public function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / (1024 * 1024 * 1024), 2, '.', '').' GB';
        }
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, '.', '').' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, '.', '').' KB';
        }

        return $bytes.' B';
    }

    private function seasonGroupKey(int $mediaId, int $seasonNumber): string
    {
        return "{$mediaId}:{$seasonNumber}";
    }

    /** @param array<string, mixed> $extra */
    private function abortJson(int $status, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(array_merge(['message' => $message], $extra), $status));
    }
}
