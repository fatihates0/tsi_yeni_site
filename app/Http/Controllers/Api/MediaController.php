<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\BuildSeasonArchive;
use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\DownloadLog;
use App\Models\Favorite;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\CatalogReadiness;
use App\Services\ExternalStorageService;
use App\Services\MediaDownloadService;
use App\Services\VipAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class MediaController extends Controller
{
    private function trackQualityScore(AudioTrack $track): int
    {
        $codec = strtoupper(trim((string) $track->codec));
        $codecScore = match (true) {
            str_contains($codec, 'TRUEHD') && str_contains($codec, 'ATMOS') => 100,
            str_contains($codec, 'TRUEHD') => 95,
            str_contains($codec, 'DTS-HD') && str_contains($codec, 'MA') => 90,
            str_contains($codec, 'DTS-HD') || str_contains($codec, 'DTSHD') => 85,
            str_contains($codec, 'FLAC') => 80,
            str_contains($codec, 'PCM') => 75,
            str_contains($codec, 'DTS') => 70,
            (str_contains($codec, 'E-AC3') || str_contains($codec, 'EAC3')) && str_contains($codec, 'ATMOS') => 65,
            str_contains($codec, 'E-AC3') || str_contains($codec, 'EAC3') || str_contains($codec, 'DDP') => 60,
            str_contains($codec, 'AC3') || str_contains($codec, 'AC-3') => 50,
            str_contains($codec, 'AAC') => 40,
            str_contains($codec, 'OPUS') => 35,
            str_contains($codec, 'MP3') => 20,
            default => 10,
        };

        $ch = (string) $track->channels;
        $chScore = str_contains($ch, '7.1') || str_contains($ch, '8') ? 8
            : (str_contains($ch, '5.1') || str_contains($ch, '6') ? 6
            : (str_contains($ch, '2.0') || str_contains($ch, '2') ? 2 : 1));

        preg_match('/(\d+(?:\.\d+)?)/', (string) $track->bitrate, $m);
        $brScore = isset($m[1]) ? (int) round((float) $m[1]) : 0;

        return ($codecScore * 1_000_000) + ($chScore * 10_000) + min(9999, $brScore);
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

            if ($best && ! empty($best->codec)) {
                $item->setAttribute('primary_format', trim($best->codec));
                $item->setAttribute('best_track_badge', [
                    'audio_source' => $best->audio_source,
                    'audio_source_image_url' => $best->audioSourceRef?->image_url,
                    'audio_source_bg_color' => $best->audioSourceRef?->bg_color,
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
            ->withCount(['tracks' => fn ($q) => $q->where('probe_status', 'done')])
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
            $query->orderByDesc('created_at')->orderByDesc('id');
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

        $this->applyStrongestCodec($items);

        $items->transform(function (MediaItem $item) use ($favIds) {
            $item->setAttribute('is_favorited', in_array($item->id, $favIds, true));
            $item->unsetRelation('tracks');

            return $item;
        });

        return response()->json([
            'data' => $items,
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
            'tracks' => fn ($q) => $q->where('probe_status', 'done'),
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
            $track->makeHidden(['public_url', 'file_path', 'storage_server_id']);
            foreach ($track->subtitles as $subtitle) {
                $subtitle->makeHidden(['public_url', 'file_path', 'storage_server_id']);
            }
        }

        $user = $this->currentUser($request);
        $isFav = $user
            ? Favorite::where('user_id', $user->id)->where('media_item_id', $item->id)->exists()
            : false;
        $item->setAttribute('is_favorited', $isFav);

        if ($user && $item->relationLoaded('tracks') && $item->tracks->isNotEmpty()) {
            $vip = app(VipAccessService::class);
            $codecIds = $item->tracks->pluck('audio_codec_id')->filter()->unique()->values();
            $codecs = $codecIds->isNotEmpty()
                ? AudioCodec::whereIn('id', $codecIds)->get()->keyBy('id')
                : collect();

            $item->tracks->each(function (AudioTrack $track) use ($user, $vip, $codecs) {
                if ($user->role === 'admin') {
                    $track->setAttribute('can_download', true);

                    return;
                }
                $codecRef = $track->audio_codec_id
                    ? $codecs->get($track->audio_codec_id)
                    : (string) $track->codec;
                $track->setAttribute('can_download', $vip->canAccessCodec($user, $codecRef));
            });
        }

        $similar = MediaItem::with([
            'tracks' => fn ($q) => $q->select('id', 'media_item_id', 'codec', 'channels', 'bitrate', 'audio_source', 'audio_source_id')->where('probe_status', 'done'),
            'tracks.audioSourceRef:id,name,image_path,bg_color',
        ])
            ->where('id', '!=', $item->id)
            ->where('status', 'published')
            ->orderByDesc('download_count')
            ->limit(5)
            ->get();
        $this->applyStrongestCodec($similar);
        $similar->each->unsetRelation('tracks');

        return response()->json([
            'data' => $item,
            'similar' => $similar,
            'seasons' => $readiness->archiveSeasons($item),
            'season_archives' => $user && $item->type !== 'movie'
                ? SeasonArchive::availableTo($user->id)->where('media_item_id', $item->id)
                    ->whereIn('status', ['queued', 'processing', 'ready'])->unexpired()->latest('id')
                    ->get()->unique('season')->map(fn (SeasonArchive $archive) => [
                        'season' => $archive->season,
                        'track_ids' => $archive->track_ids,
                        ...$archive->clientStatus(),
                    ])->values()
                : [],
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
        $track = AudioTrack::with(['mediaItem', 'storageServer', 'gatewayServer'])->findOrFail($trackId);
        $user = $request->user();
        $downloads->authorize($user, $track, $request->ip());

        $gatewayDownload = $downloads->issueTrackGatewayDownload($user, $track, $request->ip());
        if ($gatewayDownload !== null) {
            return response()->json([
                'message' => "{$track->file_name} indiriliyor...",
                'file_name' => $track->file_name,
                'file_size' => $track->file_size_text,
                'cdn_url' => $gatewayDownload['url'],
                'expires_at' => $gatewayDownload['expires_at'],
                'is_direct' => true,
            ]);
        }

        $downloads->assertFileExists($track->storageServer, $track->file_path, $track->public_url);

        return response()->json([
            'message' => "{$track->file_name} indiriliyor...",
            'file_name' => $track->file_name,
            'file_size' => $track->file_size_text,
            'cdn_url' => route('tracks.stream', ['trackId' => $trackId], false),
            'is_direct' => false,
        ]);
    }

    public function streamTrack(Request $request, int $trackId, ExternalStorageService $storage, MediaDownloadService $downloads): mixed
    {
        $track = AudioTrack::with(['mediaItem', 'storageServer', 'gatewayServer'])->findOrFail($trackId);
        $user = $request->user();
        $key = "audio_download.{$user?->id}.{$trackId}";
        $range = $request->header('Range');
        $continuation = $range !== null
            && ! str_starts_with($range, 'bytes=0-')
            && $request->session()->get($key, 0) > now()->timestamp;

        $downloads->authorize($user, $track, $request->ip(), ! $continuation);

        $gatewayDownload = $downloads->issueTrackGatewayDownload($user, $track, $request->ip());
        if ($gatewayDownload !== null) {
            if ($request->isMethod('GET') && ! $continuation) {
                $downloads->record($user, [$track], $request->ip(), fn () => $this->recordDownload($request, $track));
                $request->session()->put($key, now()->addMinutes(15)->timestamp);
            }

            return redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'private, no-store');
        }

        $server = $track->storageServer;
        $downloads->assertFileExists($server, $track->file_path, $track->public_url);

        if ($server?->driver === 's3' && $track->file_path) {
            $response = redirect()->away($storage->presignGetUrl($server, $track->file_path, 900, $track->file_name));
        } elseif ($server && $track->file_path) {
            $response = response()->streamDownload(function () use ($storage, $server, $track) {
                $storage->streamToOutput($server, $track->file_path);
            }, $track->file_name, ['Content-Type' => 'application/octet-stream']);
        } elseif ($track->file_path) {
            $response = response()->download(Storage::disk('local')->path($track->file_path), $track->file_name);
        } else {
            $response = redirect()->away($track->public_url);
        }

        if ($request->isMethod('GET') && ! $continuation) {
            $downloads->record($user, [$track], $request->ip(), fn () => $this->recordDownload($request, $track));
            $request->session()->put($key, now()->addMinutes(15)->timestamp);
        }

        return $response;
    }

    public function streamSubtitle(Request $request, int $subtitleId, ExternalStorageService $storage, MediaDownloadService $downloads): mixed
    {
        $subtitle = TrackSubtitle::with(['audioTrack.mediaItem', 'storageServer', 'gatewayServer'])
            ->whereNotNull('audio_track_id')
            ->findOrFail($subtitleId);
        $user = $request->user();
        $downloads->authorize($user, $subtitle->audioTrack, $request->ip(), false);

        $gatewayDownload = $downloads->issueSubtitleGatewayDownload($user, $subtitle, $request->ip());
        if ($gatewayDownload !== null) {
            return redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'private, no-store');
        }

        $server = $subtitle->storageServer;
        $downloads->assertFileExists($server, $subtitle->file_path);
        if ($server?->driver === 's3') {
            return redirect()->away($storage->presignGetUrl($server, $subtitle->file_path, 900, $subtitle->file_name));
        }
        if ($server) {
            $tmp = $storage->downloadToTemp($server, $subtitle->file_path);

            return response()->download($tmp, $subtitle->file_name)->deleteFileAfterSend(true);
        }

        return response()->download(Storage::disk('local')->path($subtitle->file_path), $subtitle->file_name);
    }

    /**
     * @return array{0: User, 1: MediaItem, 2: string, 3: Collection<int, AudioTrack>, 4: string}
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

        $tracks = $readiness->archiveTracks($media, $season);
        $preview = $request->validate(['track_ids' => ['sometimes', 'array'], 'track_ids.*' => ['integer']]);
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

        $archiveName = sprintf('%s_S%02d_TR_Pack.zip', $media->slug, $season);

        return [$user, $media, $imdbId, $tracks, $archiveName];
    }

    private function recordSeasonZipStreamDownload(
        User $user,
        MediaItem $media,
        int $season,
        Collection $tracks,
        ?string $ip,
        VipAccessService $vip,
    ): void {
        DB::transaction(function () use ($user, $media, $season, $tracks, $ip, $vip): void {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($denial = $vip->checkCanCreateSeasonArchive($account, $ip)) {
                abort(429, $denial);
            }
            if ($denial = $vip->checkCanDownloadSeasonArchive($account, $ip)) {
                abort(429, $denial);
            }
            if ($account->role !== 'admin') {
                $vip->incrementUsageAtomic($account, 'zip');
                $vip->incrementUsageAtomic($account, 'zip_download');
            }
            $media->increment('download_count');
            DownloadLog::create([
                'user_id' => $account->id,
                'media_item_id' => $media->id,
                'title' => "{$media->title} (Sezon {$season} ZIP)",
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
        [$user, $media, $imdbId, $tracks, $archiveName] = $this->resolveSeasonZipContext(
            $request,
            $mediaId,
            $season,
            $downloads,
            $readiness
        );

        $streamDownload = $downloads->issueSeasonZipStreamGatewayDownload($user, $tracks, $archiveName, $request->ip());
        if ($streamDownload !== null) {
            if ($request->isMethod('GET')) {
                $this->recordSeasonZipStreamDownload($user, $media, $season, $tracks, $request->ip(), $vip);
            }

            return redirect()->away($streamDownload['url'])->header('Cache-Control', 'private, no-store');
        }

        $destination = SeasonArchive::destinationPath($imdbId, $archiveName);
        $archive = SeasonArchive::where('destination_key', $destination)->first();
        if ($archive && $archive->status === 'ready' && $archive->expires_at?->isFuture() && $archive->track_ids === $tracks->modelKeys()) {
            return redirect()->to(route('season-archives.download', ['uuid' => $archive->uuid], false))
                ->header('Cache-Control', 'private, no-store');
        }

        abort(409, 'Bu sezon paketi için önce hazırlama başlatılmalıdır.');
    }

    public function downloadSeasonZip(
        Request $request,
        int $mediaId,
        int $season,
        MediaDownloadService $downloads,
        CatalogReadiness $readiness,
        ExternalStorageService $storage,
        VipAccessService $vip,
    ): JsonResponse {
        [$user, $media, $imdbId, $tracks, $archiveName] = $this->resolveSeasonZipContext(
            $request,
            $mediaId,
            $season,
            $downloads,
            $readiness
        );
        $trackIds = $tracks->modelKeys();

        // Prefer instant on-the-fly ZIP streaming when all season tracks are served by an active Go Gateway.
        $streamDownload = $downloads->issueSeasonZipStreamGatewayDownload($user, $tracks, $archiveName, $request->ip());
        if ($streamDownload !== null) {
            $this->recordSeasonZipStreamDownload($user, $media, $season, $tracks, $request->ip(), $vip);

            return response()->json([
                'status' => 'ready',
                'progress' => 100,
                'stage' => 'Anlık ZIP akışı hazır',
                'archive_name' => $archiveName,
                'download_url' => $streamDownload['url'],
                'stream' => true,
            ]);
        }

        $destination = SeasonArchive::destinationPath($imdbId, $archiveName);
        $sourceServerIds = $tracks->pluck('storage_server_id')->filter()->countBy()->sortDesc()->keys()->all();
        $gatewayServerId = $tracks->pluck('gateway_server_id')->filter()->countBy()->sortDesc()->keys()->first();

        [$archive, $enqueue] = DB::transaction(function () use ($request, $user, $media, $imdbId, $season, $trackIds, $storage, $archiveName, $destination, $sourceServerIds, $gatewayServerId, $vip): array {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $archive = SeasonArchive::where('destination_key', $destination)->lockForUpdate()->first();
            $active = $archive && in_array($archive->status, ['queued', 'processing'], true);
            $ready = $archive?->status === 'ready' && $archive->expires_at?->isFuture();

            if (($active || $ready) && $archive->track_ids === $trackIds) {
                if ($denial = $vip->checkCanDownloadSeasonArchive($account, $request->ip())) {
                    abort(429, $denial);
                }
                $archive->requesters()->syncWithoutDetaching([$account->id]);

                return [$archive, false];
            }

            abort_if($active, 409, 'Sezonun önceki paketi hazırlanıyor. Tamamlandığında tekrar deneyin.');

            if ($denial = $vip->checkCanCreateSeasonArchive($account, $request->ip())) {
                abort(429, $denial);
            }
            if ($denial = $vip->checkCanDownloadSeasonArchive($account, $request->ip())) {
                abort(429, $denial);
            }

            $server = $gatewayServerId
                ? null
                : ($archive?->file_path ? $archive->storageServer : $storage->pickArchiveServer($sourceServerIds));

            $expired = $archive?->expires_at?->isPast() || in_array($archive?->status, ['failed', 'cancelled'], true);
            $archive ??= new SeasonArchive(['uuid' => (string) Str::uuid(), 'destination_key' => $destination]);
            $archive->fill([
                'media_item_id' => $media->id,
                'storage_server_id' => $server?->id,
                'gateway_server_id' => $gatewayServerId,
                'imdb_id' => $imdbId,
                'season' => $season,
                'track_ids' => $trackIds,
                'archive_name' => $archiveName,
                'status' => 'queued',
                'progress' => 0,
                'stage' => 'Kuyrukta bekliyor',
                'last_download_at' => null,
                'expires_at' => null,
            ])->save();
            if ($expired) {
                $archive->requesters()->detach();
            }
            $archive->requesters()->syncWithoutDetaching([$user->id]);

            return [$archive, true];
        }, 3);

        if ($enqueue) {
            Cache::forget(BuildSeasonArchive::cancelCacheKey($archive->uuid));
            $job = new BuildSeasonArchive($archive->uuid);
            try {
                dispatch($job);
            } catch (\Throwable $error) {
                $job->failed($error);
                throw $error;
            }
            if ($user->role !== 'admin') {
                $vip->incrementUsageAtomic($user, 'zip');
            }
            $archive->refresh();
        }

        return response()->json($archive->clientStatus(), 202);
    }

    public function showSeasonArchive(Request $request, string $uuid): JsonResponse
    {
        $archive = $this->ownedSeasonArchive($request, $uuid)->first();
        abort_unless($archive !== null, 404, 'Bu paketlenmiş ZIP dosyası süresi dolmuş veya silinmiş.');

        return response()->json($archive->clientStatus());
    }

    public function downloadSeasonArchive(Request $request, string $uuid, MediaDownloadService $downloads, VipAccessService $vip): Response
    {
        abort_unless($request->isMethod('GET'), 405);

        // Step 1: Resolve archive & validate without holding DB locks across network calls.
        $archive = $this->ownedSeasonArchive($request, $uuid)
            ->with(['storageServer', 'gatewayServer'])
            ->first();
        abort_unless($archive !== null, 404, 'Bu paketlenmiş ZIP dosyası süresi dolmuş veya silinmiş.');
        abort_unless($archive->status === 'ready', 409, 'Sezon paketi henüz hazır değil.');
        abort_unless($archive->file_path, 404, 'Sezon paketi depolamada bulunamadı.');

        $tracks = AudioTrack::with('mediaItem')->where('media_item_id', $archive->media_item_id)
            ->whereIn('id', $archive->track_ids)->get();
        abort_unless($tracks->isNotEmpty() && $tracks->count() === count($archive->track_ids), 404, 'Sezon paketindeki ses dosyaları değişti.');

        // Step 2: Prepare response outside DB transaction (zero locks during remote storage/gateway calls).
        $gatewayDownload = $downloads->issueSeasonArchiveGatewayDownload($request->user(), $archive, $request->ip());
        $response = $gatewayDownload !== null
            ? redirect()->away($gatewayDownload['url'])->header('Cache-Control', 'private, no-store')
            : $downloads->seasonArchiveResponse($archive);

        // Step 3: Atomically check/increment VIP quota and record download metadata.
        DB::transaction(function () use ($request, $archive, $tracks, $downloads, $vip): void {
            $account = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if ($denial = $vip->checkCanDownloadSeasonArchive($account, $request->ip())) {
                abort(429, $denial);
            }
            foreach ($tracks as $track) {
                $downloads->authorize($account, $track, $request->ip(), false);
            }

            if ($account->role !== 'admin') {
                $vip->incrementUsageAtomic($account, 'zip_download');
            }
            $downloadedAt = now();
            $archive->update(['last_download_at' => $downloadedAt, 'expires_at' => $downloadedAt->copy()->addDays(3)]);
            $media = $tracks->first()->mediaItem;
            $media->increment('download_count');
            DownloadLog::create([
                'user_id' => $account->id,
                'media_item_id' => $media->id,
                'title' => "{$media->title} (Sezon {$archive->season} ZIP)",
                'format_label' => "ZIP • {$tracks->count()} Ses",
                'progress' => 100,
                'poster_url' => $media->poster_url,
            ]);
        }, 3);

        return $response;
    }

    private function ownedSeasonArchive(Request $request, string $uuid): Builder
    {
        $user = $request->user();
        abort_unless($user, 401, 'Sezon paketi indirmek için giriş yapın.');

        return SeasonArchive::where('uuid', $uuid)->availableTo($user->id)->unexpired();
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
