<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\MediaItem;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\ImdbScraperService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function dashboard(): JsonResponse
    {
        $totalDownloads = (int) MediaItem::sum('download_count');

        return response()->json([
            'stats' => [
                'total_media' => MediaItem::count(),
                'published_media' => MediaItem::where('status', 'published')->count(),
                'coming_soon_media' => MediaItem::where('status', 'coming_soon')->count(),
                'total_tracks' => AudioTrack::count(),
                'total_downloads' => $totalDownloads,
                'active_ffmpeg_jobs' => ConversionJob::where('status', 'processing')->count(),
                'total_ffmpeg_jobs' => ConversionJob::count(),
                'pending_requests' => SupportRequest::whereIn('status', ['pending', 'in_progress'])->count(),
                'total_users' => User::count(),
                'vip_users' => User::where('vip_plan', '!=', 'Standart Üye')->count(),
            ],
            'top_media' => MediaItem::where('status', 'published')
                ->orderByDesc('download_count')
                ->limit(5)
                ->get(),
            'recent_requests' => SupportRequest::with('user:id,name,email,vip_plan')
                ->latest()
                ->limit(5)
                ->get(),
            'recent_jobs' => ConversionJob::latest()->limit(5)->get(),
            'recent_downloads' => DownloadLog::latest()->limit(5)->get(),
        ]);
    }

    public function mediaIndex(Request $request): JsonResponse
    {
        $query = MediaItem::with('tracks')->latest();

        if ($request->filled('search')) {
            $s = $request->string('search')->toString();
            $query->where('title', 'like', "%{$s}%");
        }
        if ($request->filled('type') && $request->string('type')->toString() !== 'all') {
            $query->where('type', $request->string('type')->toString());
        }
        if ($request->filled('status') && $request->string('status')->toString() !== 'all') {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function mediaStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:movie,series'],
            'release_year' => ['required', 'string', 'max:20'],
            'duration_text' => ['nullable', 'string', 'max:60'],
            'runtime_minutes' => ['nullable', 'integer', 'min:1'],
            'genres' => ['nullable', 'array'],
            'imdb_rating' => ['required', 'numeric', 'min:0', 'max:10'],
            'imdb_id' => ['nullable', 'string', 'max:20'],
            'director_or_creators' => ['nullable', 'string', 'max:255'],
            'writers' => ['nullable', 'string', 'max:255'],
            'cast_list' => ['nullable', 'array'],
            'fps' => ['required', 'string', 'max:30'],
            'primary_format' => ['required', 'string', 'max:30'],
            'file_size_text' => ['required', 'string', 'max:30'],
            'poster_url' => ['nullable', 'string', 'max:500'],
            'backdrop_url' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'dubbing_studio' => ['nullable', 'string', 'max:120'],
            'compatible_releases' => ['nullable', 'string', 'max:255'],
            'status' => ['required', 'in:published,coming_soon,draft'],
            'is_featured' => ['boolean'],
            'is_trending' => ['boolean'],
            'release_badge' => ['nullable', 'string', 'max:120'],
        ]);

        $slug = Str::slug($validated['title']) . '-' . Str::random(4);

        $item = MediaItem::create(array_merge($validated, [
            'slug' => $slug,
            'poster_url' => $validated['poster_url'] ?: '/assets/figma/84c0ec94d6e945da.png',
            'backdrop_url' => $validated['backdrop_url'] ?: '/assets/figma/84c0ec94d6e945da.png',
        ]));

        return response()->json(['message' => 'Ses paketi eklendi.', 'data' => $item], 201);
    }

    public function mediaUpdate(Request $request, int $id): JsonResponse
    {
        $item = MediaItem::findOrFail($id);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'in:movie,series'],
            'release_year' => ['sometimes', 'string', 'max:20'],
            'duration_text' => ['nullable', 'string', 'max:60'],
            'runtime_minutes' => ['nullable', 'integer', 'min:1'],
            'genres' => ['nullable', 'array'],
            'imdb_rating' => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'imdb_id' => ['nullable', 'string', 'max:20'],
            'director_or_creators' => ['nullable', 'string', 'max:255'],
            'writers' => ['nullable', 'string', 'max:255'],
            'cast_list' => ['nullable', 'array'],
            'fps' => ['sometimes', 'string', 'max:30'],
            'primary_format' => ['sometimes', 'string', 'max:30'],
            'file_size_text' => ['sometimes', 'string', 'max:30'],
            'poster_url' => ['nullable', 'string', 'max:500'],
            'backdrop_url' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'dubbing_studio' => ['nullable', 'string', 'max:120'],
            'compatible_releases' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:published,coming_soon,draft'],
            'is_featured' => ['boolean'],
            'is_trending' => ['boolean'],
            'release_badge' => ['nullable', 'string', 'max:120'],
        ]);

        $item->update($validated);

        return response()->json(['message' => 'Ses paketi güncellendi.', 'data' => $item->fresh('tracks')]);
    }

    public function mediaDestroy(int $id): JsonResponse
    {
        MediaItem::findOrFail($id)->delete();

        return response()->json(['message' => 'Ses paketi silindi.']);
    }

    public function trackStore(Request $request, int $mediaId): JsonResponse
    {
        MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'codec' => ['required', 'string', 'max:30'],
            'channels' => ['required', 'string', 'max:30'],
            'bitrate' => ['required', 'string', 'max:30'],
            'sample_rate' => ['required', 'string', 'max:30'],
            'fps' => ['required', 'string', 'max:30'],
            'source_release' => ['required', 'string', 'max:80'],
            'file_size_text' => ['required', 'string', 'max:30'],
            'file_name' => ['required', 'string', 'max:120'],
            'season_number' => ['nullable', 'integer'],
            'episode_number' => ['nullable', 'integer'],
            'episode_code' => ['nullable', 'string', 'max:20'],
            'duration_minutes' => ['nullable', 'integer'],
        ]);

        $track = AudioTrack::create(array_merge($validated, ['media_item_id' => $mediaId]));

        return response()->json(['message' => 'Ses sürümü eklendi.', 'data' => $track], 201);
    }

    public function trackDestroy(int $trackId): JsonResponse
    {
        AudioTrack::findOrFail($trackId)->delete();

        return response()->json(['message' => 'Ses sürümü silindi.']);
    }

    public function usersIndex(): JsonResponse
    {
        return response()->json([
            'data' => User::orderByDesc('id')->get(),
        ]);
    }

    public function userUpdate(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'role' => ['sometimes', 'in:user,admin'],
            'vip_plan' => ['sometimes', 'string', 'max:60'],
        ]);

        $user->update($validated);

        return response()->json(['message' => 'Kullanıcı güncellendi.', 'data' => $user->fresh()]);
    }

    public function requestsIndex(): JsonResponse
    {
        return response()->json([
            'data' => SupportRequest::with('user:id,name,email,vip_plan')->latest()->get(),
        ]);
    }

    public function requestUpdate(Request $request, int $id): JsonResponse
    {
        $req = SupportRequest::findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'in:pending,in_progress,resolved,rejected'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $req->update($validated);

        return response()->json(['message' => 'Talep durumu güncellendi.', 'data' => $req->fresh('user:id,name,email,vip_plan')]);
    }

    public function jobsIndex(): JsonResponse
    {
        return response()->json([
            'data' => ConversionJob::with('user:id,name')->latest()->get(),
        ]);
    }

    public function fetchImdb(Request $request, ImdbScraperService $imdb): JsonResponse
    {
        $validated = $request->validate([
            'imdb_id' => ['required', 'string', 'max:255'],
        ]);

        try {
            $data = $imdb->fetchById($validated['imdb_id']);

            return response()->json([
                'message' => 'IMDb.com verileri başarıyla çekildi.',
                'data' => $data,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
