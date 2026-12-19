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

        $query = $user->notifications()->latest();

        if ($request->input('filter') === 'unread') {
            $query->whereNull('read_at');
        }

        if ($request->filled('page') || $request->filled('per_page')) {
            $perPage = min(50, max(5, (int) $request->input('per_page', 20)));
            $paginator = $query->paginate($perPage, ['id', 'data', 'read_at', 'created_at']);

            return response()->json([
                'data' => $paginator->items(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
                'unread_count' => $user->unreadNotifications()->count(),
                'total_count' => $user->notifications()->count(),
            ]);
        }

        return response()->json([
            'data' => $query->limit(20)->get(['id', 'data', 'read_at', 'created_at']),
            'unread_count' => $user->unreadNotifications()->count(),
            'total_count' => $user->notifications()->count(),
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

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);
        $user->notifications()->findOrFail($id)->delete();

        return response()->json(['message' => 'Bildirim silindi.']);
    }

    public function destroyAll(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        if ($request->input('scope') === 'read') {
            $deleted = $user->readNotifications()->delete();

            return response()->json([
                'message' => 'Okunmuş bildirimler temizlendi.',
                'deleted_count' => $deleted,
            ]);
        }

        $deleted = $user->notifications()->delete();

        return response()->json([
            'message' => 'Tüm bildirimler temizlendi.',
            'deleted_count' => $deleted,
        ]);
    }
}
