<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\MediaItem;
use App\Notifications\CommentReplyNotification;
use App\Notifications\MediaCommentNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    public function recent(Request $request): JsonResponse
    {
        if (! $request->user()) {
            return response()->json(['message' => 'Yorumları görüntülemek için giriş yapmalısınız.'], 401);
        }

        $comments = Comment::with([
            'user:id,name,avatar_url,role',
            'mediaItem:id,title,slug,type,poster_url',
            'parent.user:id,name',
        ])
            ->whereHas('mediaItem')
            ->latest()
            ->paginate(10);

        return response()->json([
            'data' => $comments->items(),
            'meta' => [
                'current_page' => $comments->currentPage(),
                'last_page' => $comments->lastPage(),
                'total' => $comments->total(),
                'per_page' => $comments->perPage(),
            ],
        ]);
    }

    public function index(Request $request, int $mediaId): JsonResponse
    {
        if (! $request->user()) {
            return response()->json(['message' => 'Yorumları görüntülemek için giriş yapmalısınız.'], 401);
        }

        MediaItem::findOrFail($mediaId);

        $comments = Comment::with('user:id,name,avatar_url,role')
            ->where('media_item_id', $mediaId)
            ->orderByDesc('is_pinned')
            ->latest()
            ->get();

        return response()->json([
            'data' => $comments,
        ]);
    }

    public function store(Request $request, int $mediaId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Yorum yapmak için giriş yapmalısınız.'], 401);
        }

        if ($user->isBanned()) {
            return response()->json(['message' => $user->banMessage()], 403);
        }

        $media = MediaItem::findOrFail($mediaId);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:1000'],
            'parent_id' => ['nullable', 'integer', 'exists:comments,id'],
        ], [
            'body.required' => 'Yorum boş bırakılamaz.',
            'body.min' => 'Yorum en az 2 karakter olmalıdır.',
            'body.max' => 'Yorum en fazla 1000 karakter olabilir.',
        ]);

        $parent = null;
        $parentId = $validated['parent_id'] ?? null;
        if ($parentId !== null) {
            $parent = Comment::with('user')
                ->where('id', $parentId)
                ->where('media_item_id', $mediaId)
                ->first();
            if (! $parent) {
                return response()->json(['message' => 'Cevap verilen yorum bulunamadı.'], 422);
            }
            if ($parent->is_pinned) {
                return response()->json(['message' => 'Sabitlenmiş yorumlara cevap yazılamaz.'], 422);
            }
        }

        $comment = Comment::create([
            'media_item_id' => $mediaId,
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'body' => trim($validated['body']),
        ]);

        if ($parent && $parent->user && $parent->user_id !== $user->id) {
            $parent->user->notify(new CommentReplyNotification($media, $user, $comment));
        } elseif (! $parent) {
            $creator = $media->creator;
            if ($creator && $creator->isAdmin() && ! $creator->isBanned() && (int) $creator->id !== (int) $user->id) {
                $creator->notify(new MediaCommentNotification($media, $user, $comment));
            }
        }

        $comment->load('user:id,name,avatar_url,role');

        return response()->json([
            'data' => $comment,
            'message' => 'Yorumunuz eklendi.',
        ], 201);
    }

    public function togglePin(Request $request, int $commentId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        if (! $user->isAdmin() || ! $user->hasPermission('comments.pin')) {
            return response()->json(['message' => 'Bu işlem için yetkiniz yok.'], 403);
        }

        $comment = Comment::findOrFail($commentId);
        if ($comment->parent_id !== null) {
            return response()->json(['message' => 'Yalnızca ana yorumlar sabitlenebilir.'], 422);
        }

        $comment->update(['is_pinned' => ! $comment->is_pinned]);

        return response()->json([
            'data' => $comment->fresh()->load('user:id,name,avatar_url,role'),
            'message' => $comment->is_pinned ? 'Yorum en üste sabitlendi.' : 'Yorum sabitlemesi kaldırıldı.',
        ]);
    }

    public function update(Request $request, int $commentId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        if ($user->isBanned()) {
            return response()->json(['message' => $user->banMessage()], 403);
        }

        $comment = Comment::findOrFail($commentId);
        $isAdmin = $user->isAdmin();
        $isOwnComment = (int) $comment->user_id === (int) $user->id;

        if (! $isAdmin && ! $isOwnComment) {
            return response()->json(['message' => 'Bu yorumu düzenleme yetkiniz yok.'], 403);
        }

        if (! $isAdmin && (! $comment->created_at || $comment->created_at->lt(now()->subMinutes(15)))) {
            return response()->json(['message' => 'Yorum düzenleme süresi (15 dakika) dolduğu için bu yorumu düzenleyemezsiniz.'], 403);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:1000'],
        ], [
            'body.required' => 'Yorum boş bırakılamaz.',
            'body.min' => 'Yorum en az 2 karakter olmalıdır.',
            'body.max' => 'Yorum en fazla 1000 karakter olabilir.',
        ]);

        $comment->update([
            'body' => trim($validated['body']),
        ]);

        return response()->json([
            'data' => $comment->fresh()->load('user:id,name,avatar_url,role'),
            'message' => 'Yorum güncellendi.',
        ]);
    }

    public function destroy(Request $request, int $commentId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        $comment = Comment::findOrFail($commentId);
        $canAdminDeleteAny = $user->isAdmin() && $user->hasPermission('comments.delete');
        $isOwnComment = (int) $comment->user_id === (int) $user->id;

        if (! $isOwnComment && ! $canAdminDeleteAny) {
            return response()->json(['message' => 'Bu yorumu silme yetkiniz yok.'], 403);
        }

        if (! $user->isAdmin() && (! $comment->created_at || $comment->created_at->lt(now()->subMinutes(10)))) {
            return response()->json(['message' => 'Yorum silme süresi (10 dakika) dolduğu için bu yorumu silemezsiniz.'], 403);
        }

        $comment->delete();

        return response()->json([
            'message' => 'Yorum silindi.',
        ]);
    }
}
