<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\DownloadLog;
use App\Models\Favorite;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\ExternalStorageService;
use App\Services\ImdbScraperService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MediaController extends Controller
{
    private function currentUser(Request $request): ?User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->first();
    }

    public function index(Request $request): JsonResponse
    {
        $query = MediaItem::query()->withCount('tracks');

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
                  ->orWhere('primary_format', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if ($request->string('sort')->toString() === 'latest') {
            $query->orderByDesc('created_at')->orderByDesc('id');
        } elseif ($request->boolean('trending')) {
            $query->where('is_trending', true)->orderByDesc('download_count');
        } else {
            $query->orderByDesc('is_featured')->orderByDesc('download_count');
        }

        $items = $query->get();

        $user = $this->currentUser($request);
        $favIds = $user ? Favorite::where('user_id', $user->id)->pluck('media_item_id')->all() : [];

        $items->transform(function (MediaItem $item) use ($favIds) {
            $item->setAttribute('is_favorited', in_array($item->id, $favIds, true));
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
            'tracks.audioSourceRef:id,name,image_path',
            'tracks.fpsProfileRef:id,name,image_path',
        ])
            ->where('slug', $slugOrId)
            ->orWhere('id', is_numeric($slugOrId) ? (int) $slugOrId : 0)
            ->firstOrFail();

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

        $similar = MediaItem::where('id', '!=', $item->id)
            ->where('status', 'published')
            ->orderByDesc('download_count')
            ->limit(5)
            ->get();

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
            . "Title: {$track->mediaItem->title}\n"
            . "Track: {$track->title}\n"
            . "Codec: {$track->codec} ({$track->channels}, {$track->bitrate}, {$track->sample_rate})\n"
            . "FPS: {$track->fps}\n"
            . "Source: {$track->source_release}\n"
            . "Verification: {$track->mediaItem->verification_status}\n";

        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => "attachment; filename=\"{$track->file_name}.txt\"",
        ]);
    }

    public function downloadSeasonZip(Request $request, int $mediaId, int $season): JsonResponse
    {
        $media = MediaItem::findOrFail($mediaId);
        $tracks = AudioTrack::where('media_item_id', $mediaId)
            ->where('season_number', $season)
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

        $allPublished = MediaItem::where('status', 'published')
            ->orderByDesc('download_count')
            ->get();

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
