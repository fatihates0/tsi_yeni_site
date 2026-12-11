<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Favorite;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    private function currentUser(Request $request): User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->firstOrFail();
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $filter = $request->string('filter', 'all')->toString();

        $favIds = Favorite::where('user_id', $user->id)->pluck('media_item_id');
        $allItems = MediaItem::whereIn('id', $favIds)->get();

        $filtered = $allItems->filter(function (MediaItem $item) use ($filter) {
            if ($filter === 'movie') {
                return $item->type === 'movie';
            }
            if ($filter === 'series') {
                return $item->type === 'series';
            }
            if ($filter === 'hires') {
                return str_contains($item->primary_format, 'DTS') || str_contains($item->primary_format, 'EAC3');
            }
            return true;
        })->values();

        return response()->json([
            'data' => $filtered,
            'counts' => [
                'all' => $allItems->count(),
                'movie' => $allItems->where('type', 'movie')->count(),
                'series' => $allItems->where('type', 'series')->count(),
            ],
        ]);
    }

    public function toggle(Request $request, int $mediaId): JsonResponse
    {
        $user = $this->currentUser($request);
        MediaItem::findOrFail($mediaId);

        $existing = Favorite::where('user_id', $user->id)
            ->where('media_item_id', $mediaId)
            ->first();

        if ($existing) {
            $existing->delete();
            return response()->json(['favorited' => false, 'message' => 'Favorilerden çıkarıldı.']);
        }

        Favorite::create([
            'user_id' => $user->id,
            'media_item_id' => $mediaId,
        ]);

        return response()->json(['favorited' => true, 'message' => 'Favorilere eklendi.']);
    }
}
