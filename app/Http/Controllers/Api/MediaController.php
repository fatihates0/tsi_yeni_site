<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\DownloadLog;
use App\Models\Favorite;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\ExternalStorageService;
use App\Services\ImdbScraperService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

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
                    ->orWhere('imdb_id', 'like', "%{$search}%");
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

    public function show(Request $request, string $slugOrId, ImdbScraperService $imdb): JsonResponse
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

        if (empty($item->trailer_url) && ! empty($item->imdb_id)) {
            $trailerUrl = $imdb->fetchTrailerUrl($item->imdb_id, $item->type);
            if ($trailerUrl) {
                $item->update(['trailer_url' => $trailerUrl]);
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

    private function resolveDirectDownloadUrl(AudioTrack $track, ExternalStorageService $storage): ?string
    {
        $server = $track->storageServer;

        if ($server && $server->driver === 's3' && ! empty($track->file_path)) {
            if (! empty($server->public_url)) {
                return $track->public_url ?: $storage->buildPublicUrl($server, $track->file_path);
            }

            return $storage->presignGetUrl($server, $track->file_path, 14400, $track->file_name);
        }

        if (! empty($track->public_url)) {
            return $track->public_url;
        }

        if ($server && ! empty($server->public_url) && ! empty($track->file_path)) {
            return $storage->buildPublicUrl($server, $track->file_path);
        }

        return null;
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

    public function downloadTrack(Request $request, int $trackId, ExternalStorageService $storage): JsonResponse
    {
        $track = AudioTrack::with(['mediaItem', 'storageServer'])->findOrFail($trackId);
        $user = $request->user();
        if ($user && $user->role !== 'admin') {
            $vipError = app(VipAccessService::class)->checkCanDownload($user, $track, $request->ip());
            if ($vipError !== null) {
                return response()->json(['message' => $vipError], 403);
            }
            app(VipAccessService::class)->incrementUsageAtomic($user, 'download');
        }
        $this->recordDownload($request, $track);

        $directUrl = $this->resolveDirectDownloadUrl($track, $storage);

        return response()->json([
            'message' => "{$track->file_name} indiriliyor...",
            'file_name' => $track->file_name,
            'file_size' => $track->file_size_text,
            'cdn_url' => $directUrl ?: "/api/tracks/{$track->id}/stream",
            'is_direct' => $directUrl !== null,
        ]);
    }

    public function streamTrack(Request $request, int $trackId, ExternalStorageService $storage)
    {
        $track = AudioTrack::with(['mediaItem', 'storageServer'])->findOrFail($trackId);

        // Skip HEAD probes and non-initial Range chunks so IDM multi-part downloads count once.
        $range = $request->header('Range');
        $isInitialRequest = $request->isMethod('GET') && ($range === null || str_starts_with($range, 'bytes=0-'));
        if ($isInitialRequest) {
            $user = $request->user();
            if ($user && $user->role !== 'admin') {
                $vipError = app(VipAccessService::class)->checkCanDownload($user, $track, $request->ip());
                if ($vipError !== null) {
                    abort(403, $vipError);
                }
                app(VipAccessService::class)->incrementUsageAtomic($user, 'download');
            }
            $this->recordDownload($request, $track);
        }

        $directUrl = $this->resolveDirectDownloadUrl($track, $storage);
        if ($directUrl !== null) {
            return redirect()->away($directUrl);
        }

        if ($track->storageServer && ! empty($track->file_path)) {
            $safeName = str_replace(['"', "\r", "\n"], '', $track->file_name);

            return response()->streamDownload(function () use ($storage, $track) {
                $storage->streamToOutput($track->storageServer, $track->file_path);
            }, $safeName, [
                'Content-Type' => 'application/octet-stream',
            ]);
        }

        if ($track->file_path && Storage::disk('local')->exists($track->file_path)) {
            return Storage::disk('local')->download($track->file_path, $track->file_name);
        }

        $content = "TSI (TürkçeSesİndir.com) Audio Package Manifest\n"
            ."Title: {$track->mediaItem->title}\n"
            ."Track: {$track->title}\n"
            ."Codec: {$track->codec} ({$track->channels}, {$track->bitrate}, {$track->sample_rate})\n"
            ."FPS: {$track->fps}\n"
            ."Source: {$track->source_release}\n"
            ."Verification: {$track->mediaItem->verification_status}\n";

        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"{$track->file_name}.txt\"",
        ]);
    }

    public function streamSubtitle(Request $request, int $subtitleId, ExternalStorageService $storage)
    {
        $subtitle = TrackSubtitle::with(['audioTrack.mediaItem', 'storageServer'])->findOrFail($subtitleId);

        $user = $request->user();
        if ($user && $user->role !== 'admin' && $subtitle->audioTrack) {
            $vipError = app(VipAccessService::class)->checkCanDownload($user, $subtitle->audioTrack, $request->ip());
            if ($vipError !== null) {
                abort(403, $vipError);
            }
        }

        $server = $subtitle->storageServer;
        if ($server && $subtitle->file_path) {
            if ($server->driver === 's3') {
                return redirect()->away($storage->presignGetUrl($server, $subtitle->file_path, 3600, $subtitle->file_name));
            }

            $tmp = $storage->downloadToTemp($server, $subtitle->file_path);

            return response()->download($tmp, $subtitle->file_name)->deleteFileAfterSend(true);
        }

        if (! $subtitle->file_path || ! Storage::disk('local')->exists($subtitle->file_path)) {
            abort(404, 'Altyazı dosyası sunucuda bulunamadı.');
        }

        return Storage::disk('local')->download($subtitle->file_path, $subtitle->file_name);
    }

    public function downloadSeasonZip(Request $request, int $mediaId, int $season): JsonResponse
    {
        $media = MediaItem::findOrFail($mediaId);
        $tracks = AudioTrack::where('media_item_id', $mediaId)
            ->where('season_number', $season)
            ->where('probe_status', 'done')
            ->get();

        $media->increment('download_count');
        $user = $this->currentUser($request);

        DownloadLog::create([
            'user_id' => $user?->id,
            'media_item_id' => $media->id,
            'title' => "{$media->title} (Sezon {$season} ZIP)",
            'format_label' => "ZIP • {$tracks->count()} Bölüm",
            'progress' => 100,
            'poster_url' => $media->poster_url,
        ]);

        return response()->json([
            'message' => "Sezon {$season} toplu ZIP paketi hazırlanıyor ({$tracks->count()} bölüm).",
            'archive_name' => "{$media->slug}_S0{$season}_TR_Pack.zip",
            'tracks_count' => $tracks->count(),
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
