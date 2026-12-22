<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\UserList;
use App\Models\UserListItem;
use App\Notifications\ListMediaAudioAddedNotification;
use App\Services\UserListAudioWatcherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserListController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Listelerinizi görüntülemek için giriş yapın.');

        $lists = $user->userLists()
            ->withCount('items')
            ->orderBy('created_at')
            ->get();

        $mediaItemId = $request->filled('media_item_id') ? (int) $request->input('media_item_id') : null;
        $containingListIds = [];

        if ($mediaItemId && $lists->isNotEmpty()) {
            $containingListIds = UserListItem::query()
                ->whereIn('user_list_id', $lists->pluck('id'))
                ->where('media_item_id', $mediaItemId)
                ->pluck('user_list_id')
                ->flip()
                ->all();
        }

        $unreadByMedia = $this->unreadNewAudioByMedia($user);
        $listNewAudioCounts = [];
        if ($unreadByMedia !== [] && $lists->isNotEmpty()) {
            $listNewAudioCounts = UserListItem::query()
                ->whereIn('user_list_id', $lists->pluck('id'))
                ->whereIn('media_item_id', array_keys($unreadByMedia))
                ->selectRaw('user_list_id, COUNT(*) as aggregate')
                ->groupBy('user_list_id')
                ->pluck('aggregate', 'user_list_id')
                ->all();
        }

        $data = $lists->map(function (UserList $list) use ($mediaItemId, $containingListIds, $listNewAudioCounts): array {
            $row = [
                'id' => $list->id,
                'name' => $list->name,
                'notifications_enabled' => (bool) $list->notifications_enabled,
                'items_count' => (int) ($list->items_count ?? 0),
                'new_audio_count' => (int) ($listNewAudioCounts[$list->id] ?? 0),
                'created_at' => $list->created_at?->toISOString(),
                'updated_at' => $list->updated_at?->toISOString(),
            ];

            if ($mediaItemId !== null) {
                $row['contains_media'] = isset($containingListIds[$list->id]);
            }

            return $row;
        });

        return response()->json([
            'data' => $data,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Listeyi görüntülemek için giriş yapın.');

        $list = $user->userLists()
            ->withCount('items')
            ->findOrFail($id);

        $listItems = $list->items()
            ->with([
                'mediaItem' => function ($query): void {
                    $query->withCount(['tracks' => fn ($q) => $q->where('probe_status', 'done')]);
                },
            ])
            ->latest()
            ->get()
            ->filter(fn (UserListItem $item): bool => $item->mediaItem !== null)
            ->values();

        $unreadByMedia = $this->unreadNewAudioByMedia($user);

        $media = $listItems->map(function (UserListItem $item) use ($unreadByMedia): array {
            $mediaData = $item->mediaItem->toArray();
            $mediaData['known_audio_track_count'] = $item->known_audio_track_count;
            $mediaData['unread_new_tracks_count'] = (int) ($unreadByMedia[$item->media_item_id] ?? 0);
            $mediaData['added_to_list_at'] = $item->created_at?->toISOString();

            return $mediaData;
        });

        return response()->json([
            'data' => [
                'id' => $list->id,
                'name' => $list->name,
                'notifications_enabled' => (bool) $list->notifications_enabled,
                'items_count' => (int) ($list->items_count ?? $media->count()),
                'created_at' => $list->created_at?->toISOString(),
                'updated_at' => $list->updated_at?->toISOString(),
            ],
            'items' => $media,
        ]);
    }

    public function store(Request $request, UserListAudioWatcherService $watcher): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Liste oluşturmak için giriş yapın.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'notifications_enabled' => ['sometimes', 'boolean'],
            'media_item_id' => ['sometimes', 'nullable', 'integer', 'exists:media_items,id'],
        ], [
            'name.required' => 'Liste adı zorunludur.',
            'name.max' => 'Liste adı en fazla 100 karakter olabilir.',
        ]);

        $name = trim($validated['name']);
        if ($name === '') {
            return response()->json([
                'message' => 'Liste adı boş olamaz.',
                'errors' => ['name' => ['Liste adı boş olamaz.']],
            ], 422);
        }

        $duplicateExists = $user->userLists()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();

        if ($duplicateExists) {
            return response()->json([
                'message' => 'Bu isimde bir listeniz zaten var.',
                'errors' => ['name' => ['Bu isimde bir listeniz zaten var.']],
            ], 422);
        }

        $list = DB::transaction(function () use ($user, $name, $validated, $watcher): UserList {
            $list = $user->userLists()->create([
                'name' => $name,
                'notifications_enabled' => $validated['notifications_enabled'] ?? true,
            ]);

            if (! empty($validated['media_item_id'])) {
                $mediaId = (int) $validated['media_item_id'];
                $snapshot = $watcher->snapshotForMedia($mediaId);

                UserListItem::create([
                    'user_list_id' => $list->id,
                    'media_item_id' => $mediaId,
                    'known_audio_track_count' => $snapshot['count'],
                    'known_audio_track_ids' => $snapshot['ids'],
                ]);
            }

            return $list;
        });

        $list->loadCount('items');

        if (! empty($validated['media_item_id'])) {
            $watcher->markMediaNotificationsRead($user, (int) $validated['media_item_id']);
        }

        return response()->json([
            'message' => 'Liste oluşturuldu.',
            'data' => [
                'id' => $list->id,
                'name' => $list->name,
                'notifications_enabled' => (bool) $list->notifications_enabled,
                'items_count' => (int) ($list->items_count ?? 0),
                'contains_media' => ! empty($validated['media_item_id']),
                'created_at' => $list->created_at?->toISOString(),
                'updated_at' => $list->updated_at?->toISOString(),
            ],
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmanız gerekiyor.');

        $list = $user->userLists()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'notifications_enabled' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'Liste adı zorunludur.',
            'name.max' => 'Liste adı en fazla 100 karakter olabilir.',
        ]);

        $updates = [];

        if (array_key_exists('name', $validated)) {
            $name = trim($validated['name']);
            if ($name === '') {
                return response()->json([
                    'message' => 'Liste adı boş olamaz.',
                    'errors' => ['name' => ['Liste adı boş olamaz.']],
                ], 422);
            }

            $duplicateExists = $user->userLists()
                ->whereKeyNot($list->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($duplicateExists) {
                return response()->json([
                    'message' => 'Bu isimde bir listeniz zaten var.',
                    'errors' => ['name' => ['Bu isimde bir listeniz zaten var.']],
                ], 422);
            }

            $updates['name'] = $name;
        }

        if (array_key_exists('notifications_enabled', $validated)) {
            $updates['notifications_enabled'] = (bool) $validated['notifications_enabled'];
        }

        if ($updates !== []) {
            $list->update($updates);
        }

        $list->refresh()->loadCount('items');

        return response()->json([
            'message' => 'Liste güncellendi.',
            'data' => [
                'id' => $list->id,
                'name' => $list->name,
                'notifications_enabled' => (bool) $list->notifications_enabled,
                'items_count' => (int) ($list->items_count ?? 0),
                'created_at' => $list->created_at?->toISOString(),
                'updated_at' => $list->updated_at?->toISOString(),
            ],
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmanız gerekiyor.');

        $list = $user->userLists()->findOrFail($id);
        $list->delete();

        return response()->json([
            'message' => 'Liste silindi.',
        ]);
    }

    public function addItem(Request $request, int $id, UserListAudioWatcherService $watcher): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Listeye eklemek için giriş yapın.');

        $list = $user->userLists()->findOrFail($id);

        $validated = $request->validate([
            'media_item_id' => ['required', 'integer', 'exists:media_items,id'],
        ]);

        $mediaId = (int) $validated['media_item_id'];

        $existing = UserListItem::query()
            ->where('user_list_id', $list->id)
            ->where('media_item_id', $mediaId)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'İçerik zaten bu listede bulunuyor.',
                'item' => $existing,
            ]);
        }

        $snapshot = $watcher->snapshotForMedia($mediaId);

        $item = UserListItem::create([
            'user_list_id' => $list->id,
            'media_item_id' => $mediaId,
            'known_audio_track_count' => $snapshot['count'],
            'known_audio_track_ids' => $snapshot['ids'],
        ]);

        $watcher->markMediaNotificationsRead($user, $mediaId);

        return response()->json([
            'message' => 'İçerik listeye eklendi.',
            'item' => $item,
        ], 201);
    }

    public function removeItem(Request $request, int $id, int $mediaId, UserListAudioWatcherService $watcher): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Giriş yapmanız gerekiyor.');

        $list = $user->userLists()->findOrFail($id);

        UserListItem::query()
            ->where('user_list_id', $list->id)
            ->where('media_item_id', $mediaId)
            ->delete();

        $watcher->markMediaNotificationsRead($user, $mediaId);

        return response()->json([
            'message' => 'İçerik listeden çıkarıldı.',
        ]);
    }

    public function syncMediaLists(Request $request, int $mediaId, UserListAudioWatcherService $watcher): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401, 'Liste tercihlerini güncellemek için giriş yapın.');

        MediaItem::query()->findOrFail($mediaId);

        $validated = $request->validate([
            'list_ids' => ['present', 'array'],
            'list_ids.*' => ['integer'],
        ]);

        $ownedListIds = $user->userLists()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $requestedIds = array_values(array_unique(array_map('intval', $validated['list_ids'])));

        $unauthorized = array_diff($requestedIds, $ownedListIds);
        abort_if($unauthorized !== [], 403, 'Size ait olmayan bir listeye işlem yapamazsınız.');

        DB::transaction(function () use ($ownedListIds, $requestedIds, $mediaId, $watcher): void {
            $existingListIds = UserListItem::query()
                ->whereIn('user_list_id', $ownedListIds)
                ->where('media_item_id', $mediaId)
                ->pluck('user_list_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $toAdd = array_values(array_diff($requestedIds, $existingListIds));
            $toRemove = array_values(array_diff($existingListIds, $requestedIds));

            if ($toRemove !== []) {
                UserListItem::query()
                    ->whereIn('user_list_id', $toRemove)
                    ->where('media_item_id', $mediaId)
                    ->delete();
            }

            if ($toAdd !== []) {
                $snapshot = $watcher->snapshotForMedia($mediaId);

                foreach ($toAdd as $listId) {
                    UserListItem::create([
                        'user_list_id' => $listId,
                        'media_item_id' => $mediaId,
                        'known_audio_track_count' => $snapshot['count'],
                        'known_audio_track_ids' => $snapshot['ids'],
                    ]);
                }
            }
        });

        $watcher->markMediaNotificationsRead($user, $mediaId);

        return response()->json([
            'message' => 'Liste tercihleriniz güncellendi.',
            'list_ids' => $requestedIds,
        ]);
    }

    /**
     * Map media_item_id => unread new audio tracks count from the user's unread notifications.
     *
     * @return array<int, int>
     */
    private function unreadNewAudioByMedia(User $user): array
    {
        $map = [];

        $notifications = $user->unreadNotifications()
            ->where('type', ListMediaAudioAddedNotification::class)
            ->get(['data']);

        foreach ($notifications as $notification) {
            $mediaId = (int) ($notification->data['media_item_id'] ?? 0);
            $count = (int) ($notification->data['new_tracks_count'] ?? 0);
            if ($mediaId > 0 && $count > 0) {
                $map[$mediaId] = ($map[$mediaId] ?? 0) + $count;
            }
        }

        return $map;
    }
}
