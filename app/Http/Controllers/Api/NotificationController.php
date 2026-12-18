<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        return response()->json([
            'data' => $user->notifications()->limit(20)->get(['id', 'data', 'read_at', 'created_at']),
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);
        $user->notifications()->findOrFail($id)->markAsRead();

        return response()->json(['message' => 'Bildirim okundu.']);
    }

    public function readAll(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);
        $user->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['message' => 'Tüm bildirimler okundu.']);
    }
}
