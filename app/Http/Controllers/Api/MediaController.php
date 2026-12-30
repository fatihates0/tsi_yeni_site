<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\DownloadLog;
use App\Models\Favorite;
use App\Models\MediaItem;
use App\Models\MediaLike;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\CatalogReadiness;
use App\Services\MediaDownloadService;
use App\Services\UserListAudioWatcherService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaController extends Controller
{
    private function trackQualityScore(AudioTrack $track): int
    {
        return $track->qualityScore();
    }

    private function channelScore(?string $channels): float
    {
        $raw = strtoupper(trim((string) $channels));
        if ($raw === '') {
            return 0.0;
        }

        if (preg_match('/(\d+)\.(\d+)/', $raw, $m)) {
            return (float) $m[1] + ((float) $m[2] * 0.1);
        }

        if (preg_match('/(\d+)/', $raw, $m)) {
            return (float) $m[1];
        }

        return 0.0;
    }

    private function bitrateKbps(?string $bitrate): float
    {
        $raw = strtolower(trim((string) $bitrate));
        if ($raw === '' || ! preg_match('/(\d+(?:[.,]\d+)?)/', $raw, $m)) {
            return 0.0;
        }

        $value = (float) str_replace(',', '.', $m[1]);
        if (str_contains($raw, 'mbps') || str_contains($raw, 'mb/s')) {
            return $value * 1000;
        }

        return $value;
    }

    private function applyStrongestCodec(iterable $items): void
    {
        foreach ($items as $item) {
            if (! $item->relationLoaded('tracks') || $item->tracks->isEmpty()) {
                continue;
            }

            $best = $item->tracks->sortByDesc(fn (AudioTrack $track) => $this->trackQualityScore($track))->first();

            $sourceGroups = [];
            foreach ($item->tracks as $track) {
                $sourceName = trim((string) ($track->audioSourceRef?->name ?: $track->audio_source));
                if ($sourceName === '' || $sourceName === '-') {
                    continue;
                }
                $key = $track->audio_source_id
                    ? 'id:'.$track->audio_source_id
                    : 'name:'.mb_strtolower($sourceName);
                $quality = $this->trackQualityScore($track);

                if (! isset($sourceGroups[$key])) {
                    $sourceGroups[$key] = [
                        'audio_source' => $sourceName,
                        'audio_source_image_url' => $track->audioSourceRef?->image_url,
                        'audio_source_bg_color' => $track->audioSourceRef?->bg_color,
                        'count' => 0,
                        'best_quality' => $quality,
                    ];
                }
                $sourceGroups[$key]['count']++;
                if ($quality > $sourceGroups[$key]['best_quality']) {
                    $sourceGroups[$key]['best_quality'] = $quality;
                }
            }

            usort($sourceGroups, static function (array $a, array $b): int {
                return $b['count'] <=> $a['count']
                    ?: $b['best_quality'] <=> $a['best_quality'];
            });

            $audioSources = array_map(static fn (array $g): array => [
                'audio_source' => $g['audio_source'],
                'audio_source_image_url' => $g['audio_source_image_url'],
                'audio_source_bg_color' => $g['audio_source_bg_color'],
                'count' => $g['count'],
            ], $sourceGroups);

            if ($best && ! empty($best->codec)) {
                $item->setAttribute('primary_format', trim($best->codec));
                $item->setAttribute('best_track_badge', [
                    'audio_source' => trim((string) ($best->audioSourceRef?->name ?: $best->audio_source)),
                    'audio_source_image_url' => $best->audioSourceRef?->image_url,
                    'audio_source_bg_color' => $best->audioSourceRef?->bg_color,
                    'audio_sources' => $audioSources,
                    'codec' => trim((string) $best->codec),
                    'channels' => trim((string) $best->channels),
                ]);
            }

            $highestChannelTrack = $item->tracks
                ->filter(fn (AudioTrack $track) => $this->channelScore($track->channels) > 0)
                ->sortByDesc(fn (AudioTrack $track) => $this->channelScore($track->channels))
                ->first();

            $highestBitrateTrack = $item->tracks
                ->filter(fn (AudioTrack $track) => $this->bitrateKbps($track->bitrate) > 0)
                ->sortByDesc(fn (AudioTrack $track) => $this->bitrateKbps($track->bitrate))
                ->first();

            if ($highestChannelTrack) {
                $item->setAttribute('highest_channels', trim((string) $highestChannelTrack->channels));
            }
            if ($highestBitrateTrack) {
                $item->setAttribute('highest_bitrate', trim((string) $highestBitrateTrack->bitrate));
            }
        }
    }

    private function currentUser(Request $request): ?User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->first();
    }

    public function index(Request $request): JsonResponse
    {
        $query = MediaItem::query()
            ->withCount([
                'tracks' => fn ($q) => $q->where('probe_status', 'done'),
                'likes',
            ])
            ->with([
                'tracks' => fn ($q) => $q->select('id', 'media_item_id', 'codec', 'channels', 'bitrate', 'audio_source', 'audio_source_id')->where('probe_status', 'done'),
                'tracks.audioSourceRef:id,name,image_path,bg_color',
            ]);

        $status = $request->string('status', 'published')->toString();
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->filled('type') && $request->string('type')->toString() !== 'all') {
            $query->where('type', $request->string('type')->toString());
        }

        if ($request->filled('genre')) {
            $genre = $request->string('genre')->toString();
            if (! in_array($genre, ['Popüler', 'Karışık'], true)) {
                $query->whereJsonContains('genres', $genre);
            }
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('original_title', 'like', "%{$search}%")
                    ->orWhere('imdb_id', 'like', "%{$search}%");
            });
        }

        $trackFilters = $request->validate([
            'codec' => ['sometimes', 'string', 'max:60'],
            'channels' => ['sometimes', 'string', 'max:60'],
            'source' => ['sometimes', 'string', 'max:100'],
            'fps' => ['sometimes', 'string', 'max:60'],
        ]);
        if ($trackFilters) {
            $query->whereHas('tracks', function ($tracks) use ($trackFilters) {
                $tracks->where('probe_status', 'done');
                foreach ($trackFilters as $filter => $value) {
                    if ($filter === 'source') {
                        $tracks->whereRaw("COALESCE(NULLIF(audio_source, ''), source_release) = ?", [$value]);
                    } else {
                        $tracks->where($filter, $value);
                    }
                }
            });
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if ($status === 'coming_soon') {
            $query->orderBy('sort_order')->orderByDesc('id');
        } elseif ($request->boolean('featured')) {
            $query->orderByDesc('created_at')->orderByDesc('id')->limit(10);
        } elseif ($request->string('sort')->toString() === 'latest') {
            $query->orderByRaw('COALESCE(bumped_at, created_at) DESC')->orderByDesc('id');
        } else {
            $query->orderByDesc('is_featured')->orderByDesc('download_count');
        }

        if ($request->filled('limit') && ! $request->boolean('featured') && $status !== 'coming_soon') {
            $limit = max(1, min(100, (int) $request->integer('limit')));
            $query->limit($limit);
        }

        $items = $query->get();

        $user = $this->currentUser($request);
        $favIds = $user ? Favorite::where('user_id', $user->id)->pluck('media_item_id')->all() : [];
        $authUser = $request->user();
        $likedIds = $authUser ? MediaLike::where('user_id', $authUser->id)->pluck('media_item_id')->all() : [];

        $this->applyStrongestCodec($items);

        $items->transform(function (MediaItem $item) use ($favIds, $likedIds) {
            $item->setAttribute('is_favorited', in_array($item->id, $favIds, true));
            $item->setAttribute('is_liked', in_array($item->id, $likedIds, true));
            $item->setAttribute('likes_count', (int) ($item->likes_count ?? 0));
            $item->unsetRelation('tracks');

            return $item;
        });

        return response()->json([
            'data' => $items,
        ]);
    }

    public function toggleLike(Request $request, int $mediaId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Beğenmek için giriş yapmalısınız.'], 401);
        }

        MediaItem::findOrFail($mediaId);

        $existing = MediaLike::where('user_id', $user->id)
            ->where('media_item_id', $mediaId)
            ->first();

        if ($existing) {
            $existing->delete();
            $liked = false;
            $message = 'Beğeni kaldırıldı.';
        } else {
            MediaLike::create([
                'user_id' => $user->id,
                'media_item_id' => $mediaId,
            ]);
            $liked = true;
            $message = 'İçerik beğenildi.';
        }

        $likesCount = MediaLike::where('media_item_id', $mediaId)->count();

        return response()->json([
            'liked' => $liked,
            'likes_count' => $likesCount,
            'message' => $message,
        ]);
    }

    public function trackFilters(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => ['required', 'in:movie,series,documentary']])['type'];
        $tracks = AudioTrack::where('probe_status', 'done')->whereHas('mediaItem',
            fn ($media) => $media->where('status', 'published')->where('type', $type));

        $options = [];
        foreach (['codec', 'channels', 'fps'] as $column) {
            $options[$column] = (clone $tracks)->whereNotNull($column)->where($column, '<>', '')
                ->distinct()->orderBy($column)->pluck($column);
        }
        $options['source'] = (clone $tracks)->selectRaw("COALESCE(NULLIF(audio_source, ''), source_release) AS source")
            ->distinct()->orderBy('source')->get()->pluck('source')->filter()->values();

        return response()->json(['data' => $options]);
    }

    public function genres(): JsonResponse
    {
        $set = [];
        MediaItem::where('status', 'published')
            ->pluck('genres')
            ->each(function ($list) use (&$set) {
                if (! is_array($list)) {
                    return;
                }
                foreach ($list as $g) {
                    $trimmed = trim((string) $g);
                    if ($trimmed !== '' && ! in_array($trimmed, ['Popüler', 'Karışık'], true)) {
                        $set[$trimmed] = true;
                    }
                }
            });

        $genres = array_keys($set);
        sort($genres, SORT_LOCALE_STRING);

        return response()->json(['data' => $genres]);
    }

    public function show(Request $request, string $slugOrId, CatalogReadiness $readiness): JsonResponse
    {
        $item = MediaItem::with([
            'tracks' => fn ($q) => $q->whereIn('probe_status', ['done', 'pending', 'scanning']),
            'tracks.audioSourceRef:id,name,image_path,bg_color',
            'tracks.fpsProfileRef:id,name,image_path',
            'tracks.audioEditionRef:id,name,image_path',
            'tracks.subtitles',
        ])
            ->where('slug', $slugOrId)
            ->orWhere('id', is_numeric($slugOrId) ? (int) $slugOrId : 0)
            ->firstOrFail();

        if ($item->relationLoaded('tracks') && $item->tracks->isNotEmpty()) {
            $item->setRelation(
                'tracks',
                $item->tracks->sortByDesc(fn (AudioTrack $track) => $this->trackQualityScore($track))->values(),
            );
        }

        foreach ($item->tracks as $track) {
            $track->makeHidden(['public_url', 'file_path', 'gateway_server_id']);
            foreach ($track->subtitles as $subtitle) {
                $subtitle->makeHidden(['public_url', 'file_path', 'gateway_server_id']);
            }
        }

        $user = $this->currentUser($request);
        if ($user) {
            app(UserListAudioWatcherService::class)->acknowledgeMediaForUser(
                $user,
                $item->id,
                $item->tracks->where('probe_status', 'done')->pluck('id')->all(),
            );
        }
        $isFav = $user
            ? Favorite::where('user_id', $user->id)->where('media_item_id', $item->id)->exists()
            : false;
        $item->setAttribute('is_favorited', $isFav);

        $authUser = $request->user();
        $isLiked = $authUser
            ? MediaLike::where('user_id', $authUser->id)->where('media_item_id', $item->id)->exists()
            : false;
        $item->setAttribute('is_liked', $isLiked);
        $item->setAttribute('likes_count', MediaLike::where('media_item_id', $item->id)->count());

        if ($item->relationLoaded('tracks') && $item->tracks->isNotEmpty()) {
            $vip = $user ? app(VipAccessService::class) : null;
            $codecIds = $user ? $item->tracks->pluck('audio_codec_id')->filter()->unique()->values() : collect();
            $codecs = ($user && $codecIds->isNotEmpty())
                ? AudioCodec::whereIn('id', $codecIds)->get()->keyBy('id')
                : collect();
            $subjectToDelay = $user ? $vip->isSubjectToDownloadDelay($user) : false;

            $item->tracks->each(function (AudioTrack $track) use ($user, $vip, $codecs, $subjectToDelay) {
                $availableAt = $track->downloadAvailableAt();
                $delayActive = $track->isDownloadDelayActive();
                $track->setAttribute('download_available_at', $availableAt?->toIso8601String());
                $track->setAttribute('is_download_delayed', $delayActive);

                if (! $user) {
                    return;
                }

                if ($track->probe_status !== 'done') {
                    $track->setAttribute('can_download', false);
                    $track->setAttribute('download_block_reason', 'not_ready');

                    return;
                }
                if ($user->role === 'admin') {
                    $track->setAttribute('can_download', true);
                    $track->setAttribute('download_block_reason', null);

                    return;
                }
                $codecRef = $track->audio_codec_id
                    ? $codecs->get($track->audio_codec_id)
                    : (string) $track->codec;
                if (! $vip->canAccessCodec($user, $codecRef)) {
                    $track->setAttribute('can_download', false);
                    $track->setAttribute('download_block_reason', 'codec_not_allowed');

                    return;
                }
                if ($delayActive && $subjectToDelay) {
                    $track->setAttribute('can_download', false);
                    $track->setAttribute('download_block_reason', 'download_delay');

                    return;
                }
                $track->setAttribute('can_download', true);
                $track->setAttribute('download_block_reason', null);
            });
        }

        $similar = MediaItem::with([
            'tracks' => fn ($q) => $q->select('id', 'media_item_id', 'codec', 'channels', 'bitrate', 'audio_source', 'audio_source_id')->where('probe_status', 'done'),
            'tracks.audioSourceRef:id,name,image_path,bg_color',
        ])
            ->where('id', '!=', $item->id)
            ->where('status', 'published')
            ->orderByDesc('download_count')
            ->limit(8)
            ->get();
        $this->applyStrongestCodec($similar);
        $similar->each->unsetRelation('tracks');

        return response()->json([
            'data' => $item,
            'similar' => $similar,
            'seasons' => $readiness->archiveSeasons($item),
            'season_archives' => [],
        ]);
    }

    public function recentDownloads(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $logs = DownloadLog::query()
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->latest()
            ->limit(3)
            ->get();

        return response()->json(['data' => $logs]);
    }

    private function recordDownload(Request $request, AudioTrack $track): void
    {
        $track->increment('download_count');
        $track->mediaItem->increment('download_count');

        $user = $this->currentUser($request);
        DownloadLog::create([
            'user_id' => $user?->id,
            'media_item_id' => $track->media_item_id,
            'audio_track_id' => $track->id,
            'title' => $track->episode_code
                ? "{$track->mediaItem->title}: {$track->episode_code}"
                : $track->mediaItem->title,
            'format_label' => "{$track->codec} • {$track->file_size_text}",
            'progress' => 100,
            'poster_url' => $track->mediaItem->poster_url,
        ]);
    }

    public function downloadTrack(Request $request, int $trackId, MediaDownloadService $downloads): JsonResponse
    {
        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->findOrFail($trackId);
        $user = $request->user();
        $downloads->authorize($user, $track, $request->ip());

        $gatewayDownload = $downloads->issueTrackGatewayDownload($user, $track, $request->ip());
        if ($gatewayDownload !== null) {
            $downloads->record($user, [$track], $request->ip(), fn () => $this->recordDownload($request, $track));

            return response()->json([
                'message' => "{$track->file_name} indiriliyor...",
                'file_name' => $track->file_name,
                'file_size' => $track->file_size_text,
                'cdn_url' => $gatewayDownload['url'],
                'expires_at' => $gatewayDownload['expires_at'],
                'is_direct' => true,
            ]);
        }

        $downloads->assertFileExists($track->file_path, $track->public_url);

        return response()->json([
            'message' => "{$track->file_name} indiriliyor...",
            'file_name' => $track->file_name,
            'file_size' => $track->file_size_text,
            'cdn_url' => route('tracks.stream', ['trackId' => $trackId], false),
            'is_direct' => false,
        ]);
    }

    public function streamTrack(Request $request, int $trackId, MediaDownloadService $downloads): mixed
    {
        $track = AudioTrack::with(['mediaItem', 'gatewayServer'])->findOrFail($trackId);
        $user = $request->user();
        $key = "audio_download.{$user?->id}.{$trackId}";
        $range = $request->header('Range');
        $continuation = $range !== null
            && ! str_starts_with($range, 'bytes=0-')
            && $request->session()->get($key, 0) > now()->timestamp;

        $downloads->authorize($user, $track, $request->ip(), ! $continuation);

        $gatewayDownload = $downloads->issueTrackGatewayDownload($user, $track, $request->ip());
        if ($gatewayDownload !== null) {
            if (! $continuation && ($request->isMethod('GET') || $request->isMethod('HEAD'))) {
                $headDedupeKey = "track_head_charged:{$user?->id}:{$trackId}";
                $alreadyChargedByHead = $request->isMethod('GET') && Cache::pull($headDedupeKey);

                if (! $alreadyChargedByHead) {
                    $downloads->record($user, [$track], $request->ip(), fn () => $this->recordDownload($request, $track));
                    if ($request->isMethod('HEAD') && $user) {
                        Cache::put($headDedupeKey, true, now()->addSeconds(15));
                    }
                }
                $request->session()->put($key, now()->addMinutes(15)->timestamp);
            }

            return redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'private, no-store');
        }

        $downloads->assertFileExists($track->file_path, $track->public_url);

        $response = $track->file_path
            ? response()->download(Storage::disk('local')->path($track->file_path), $track->file_name)
            : redirect()->away($track->public_url);

        if ($request->isMethod('GET') && ! $continuation) {
            $downloads->record($user, [$track], $request->ip(), fn () => $this->recordDownload($request, $track));
            $request->session()->put($key, now()->addMinutes(15)->timestamp);
        }

        return $response;
    }

    public function streamSubtitle(Request $request, int $subtitleId, MediaDownloadService $downloads): mixed
    {
        $subtitle = TrackSubtitle::with(['audioTrack.mediaItem', 'gatewayServer'])
            ->whereNotNull('audio_track_id')
            ->findOrFail($subtitleId);
        $user = $request->user();
        $downloads->authorize($user, $subtitle->audioTrack, $request->ip(), false, false);

        $gatewayDownload = $downloads->issueSubtitleGatewayDownload($user, $subtitle, $request->ip());
        if ($gatewayDownload !== null) {
            return redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'private, no-store');
        }

        $downloads->assertFileExists($subtitle->file_path);

        return response()->download(Storage::disk('local')->path($subtitle->file_path), $subtitle->file_name);
    }

    /**
     * @return array{0: User, 1: MediaItem, 2: string, 3: Collection<int, AudioTrack>, 4: string, 5: ?string}
     */
    private function resolveSeasonZipContext(
        Request $request,
        int $mediaId,
        int $season,
        MediaDownloadService $downloads,
        CatalogReadiness $readiness,
    ): array {
        $user = $request->user();
        abort_unless($user, 401, 'Sezon paketi indirmek için giriş yapın.');
        $media = MediaItem::where('status', 'published')->findOrFail($mediaId);
        $imdbId = strtolower(trim((string) $media->imdb_id));
        abort_unless(preg_match('/^tt\d{6,10}$/D', $imdbId), 422, 'ZIP hazırlamak için geçerli bir IMDb kimliği gerekli.');

        $preview = $request->validate([
            'track_ids' => ['sometimes', 'array'],
            'track_ids.*' => ['integer'],
            'audio_source' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $audioSource = isset($preview['audio_source']) ? trim((string) $preview['audio_source']) : null;
        $audioSource = $audioSource !== '' ? $audioSource : null;

        $tracks = $readiness->archiveTracks($media, $season, $audioSource);
        if (isset($preview['track_ids'])) {
            $expected = collect($preview['track_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
            abort_unless($expected === $tracks->pluck('id')->sort()->values()->all(), 409,
                'Sezon dosyaları güncellendi. Önizlemeyi yeniden yükleyin.');
        }
        abort_if($tracks->isEmpty(), 404, 'Bu sezon için paketlenebilir ses dosyası bulunamadı.');

        foreach ($tracks as $track) {
            $track->setRelation('mediaItem', $media);
            $downloads->authorize($user, $track, $request->ip(), false);
        }

        $sourceSuffix = $audioSource && $audioSource !== '__other__'
            ? '_'.Str::slug($audioSource, '_')
            : '';
        $archiveName = sprintf('%s_S%02d%s_TR_Pack.zip', $media->slug, $season, $sourceSuffix !== '_' ? $sourceSuffix : '');

        return [$user, $media, $imdbId, $tracks, $archiveName, $audioSource];
    }

    private function recordSeasonZipStreamDownload(
        User $user,
        MediaItem $media,
        int $season,
        Collection $tracks,
        ?string $ip,
        VipAccessService $vip,
        ?string $audioSource = null,
    ): void {
        DB::transaction(function () use ($user, $media, $season, $tracks, $ip, $vip, $audioSource): void {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($denial = $vip->checkCanDownloadSeasonArchive($account, $ip)) {
                abort(429, $denial);
            }
            if ($account->role !== 'admin') {
                $vip->incrementUsageAtomic($account, 'zip_download');
            }
            $media->increment('download_count');
            $sourceLabel = $audioSource && $audioSource !== '__other__' ? " - {$audioSource}" : '';
            DownloadLog::create([
                'user_id' => $account->id,
                'media_item_id' => $media->id,
                'title' => "{$media->title} (Sezon {$season}{$sourceLabel} ZIP)",
                'format_label' => "ZIP • {$tracks->count()} Ses",
                'progress' => 100,
                'poster_url' => $media->poster_url,
            ]);
        }, 3);
    }

    public function streamSeasonZip(
        Request $request,
        int $mediaId,
        int $season,
        MediaDownloadService $downloads,
        CatalogReadiness $readiness,
        VipAccessService $vip,
    ): mixed {
        [$user, $media, $imdbId, $tracks, $archiveName, $audioSource] = $this->resolveSeasonZipContext(
            $request,
            $mediaId,
            $season,
            $downloads,
            $readiness
        );

        $streamDownload = $downloads->issueSeasonZipStreamGatewayDownload($user, $tracks, $archiveName, $request->ip());
        if ($streamDownload === null) {
            abort(422, 'Bu sezon için anlık ZIP akışı şu anda kullanılamıyor.');
        }

        if ($request->isMethod('GET')) {
            $this->recordSeasonZipStreamDownload($user, $media, $season, $tracks, $request->ip(), $vip, $audioSource);
        }

        return redirect()->away($streamDownload['url'])->header('Cache-Control', 'private, no-store');
    }

    public function downloadSeasonZip(
        Request $request,
        int $mediaId,
        int $season,
        MediaDownloadService $downloads,
        CatalogReadiness $readiness,
        VipAccessService $vip,
    ): JsonResponse {
        [$user, $media, $imdbId, $tracks, $archiveName, $audioSource] = $this->resolveSeasonZipContext(
            $request,
            $mediaId,
            $season,
            $downloads,
            $readiness
        );

        $streamDownload = $downloads->issueSeasonZipStreamGatewayDownload($user, $tracks, $archiveName, $request->ip());
        if ($streamDownload === null) {
            abort(422, 'Bu sezon için anlık ZIP akışı şu anda kullanılamıyor.');
        }

        $this->recordSeasonZipStreamDownload($user, $media, $season, $tracks, $request->ip(), $vip, $audioSource);

        return response()->json([
            'status' => 'ready',
            'progress' => 100,
            'stage' => 'Anlık ZIP akışı hazır',
            'archive_name' => $archiveName,
            'download_url' => $streamDownload['url'],
            'stream' => true,
        ]);
    }

    public function actorProfile(string $name): JsonResponse
    {
        $decodedName = trim(urldecode($name));
        $needle = mb_strtolower($decodedName);

        $allPublished = MediaItem::with([
            'tracks' => fn ($q) => $q->select('id', 'media_item_id', 'codec', 'channels', 'bitrate', 'audio_source', 'audio_source_id')->where('probe_status', 'done'),
            'tracks.audioSourceRef:id,name,image_path,bg_color',
        ])
            ->where('status', 'published')
            ->orderByDesc('download_count')
            ->get();
        $this->applyStrongestCodec($allPublished);
        $allPublished->each->unsetRelation('tracks');

        $matchedItems = [];
        $actorPhoto = null;
        $imdbPersonId = null;

        foreach ($allPublished as $item) {
            $cast = is_array($item->cast_list) ? $item->cast_list : [];
            foreach ($cast as $member) {
                $memberName = mb_strtolower(trim((string) ($member['name'] ?? '')));
                if ($memberName === $needle) {
                    if (! $actorPhoto && ! empty($member['photo'])) {
                        $actorPhoto = $member['photo'];
                    }
                    if (! $imdbPersonId && ! empty($member['imdb_person_id'])) {
                        $imdbPersonId = $member['imdb_person_id'];
                    }
                    $item->setAttribute('actor_character', $member['character'] ?? null);
                    $matchedItems[] = $item;
                    break;
                }
            }
        }

        return response()->json([
            'actor' => [
                'name' => $decodedName,
                'photo' => $actorPhoto,
                'imdb_person_id' => $imdbPersonId,
            ],
            'items' => $matchedItems,
        ]);
    }
}
