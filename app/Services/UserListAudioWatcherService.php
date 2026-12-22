<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\UserListItem;
use App\Notifications\ListMediaAudioAddedNotification;
use Illuminate\Support\Facades\DB;

class UserListAudioWatcherService
{
    /**
     * Get the current ready audio track snapshot for a media item.
     *
     * @return array{count: int, ids: list<int>}
     */
    public function snapshotForMedia(int $mediaItemId): array
    {
        $ids = AudioTrack::query()
            ->where('media_item_id', $mediaItemId)
            ->where('probe_status', 'done')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        return [
            'count' => count($ids),
            'ids' => $ids,
        ];
    }

    /**
     * Synchronize tracked audio IDs for all list items watching the given media
     * and dispatch a single deduplicated notification per user when new tracks appear.
     */
    public function syncMediaAndNotify(int $mediaItemId): void
    {
        $media = MediaItem::query()->find($mediaItemId);
        if (! $media) {
            return;
        }

        $snapshot = $this->snapshotForMedia($mediaItemId);
        $currentIds = $snapshot['ids'];
        $currentCount = $snapshot['count'];

        /** @var list<array{user: User, count: int}> $notificationsToSend */
        $notificationsToSend = [];

        DB::transaction(function () use ($mediaItemId, $currentIds, $currentCount, &$notificationsToSend): void {
            $items = UserListItem::query()
                ->where('media_item_id', $mediaItemId)
                ->with(['userList.user'])
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                return;
            }

            $groupedByUser = $items->groupBy(fn (UserListItem $item): int => (int) ($item->userList?->user_id ?? 0));

            foreach ($groupedByUser as $userId => $userItems) {
                if ($userId <= 0) {
                    continue;
                }

                $user = $userItems->first()?->userList?->user;
                if (! $user) {
                    continue;
                }

                $newTrackIdsForUser = [];

                foreach ($userItems as $listItem) {
                    $list = $listItem->userList;
                    if ($list && $list->notifications_enabled) {
                        $knownIds = array_map('intval', $listItem->known_audio_track_ids ?? []);
                        $diff = array_diff($currentIds, $knownIds);
                        foreach ($diff as $trackId) {
                            $newTrackIdsForUser[$trackId] = true;
                        }
                    }

                    $existingKnownIds = array_map('intval', $listItem->known_audio_track_ids ?? []);
                    if ($listItem->known_audio_track_count !== $currentCount || $existingKnownIds !== $currentIds) {
                        $listItem->update([
                            'known_audio_track_count' => $currentCount,
                            'known_audio_track_ids' => $currentIds,
                        ]);
                    }
                }

                $newCount = count($newTrackIdsForUser);
                if ($newCount > 0) {
                    $notificationsToSend[] = [
                        'user' => $user,
                        'count' => $newCount,
                    ];
                }
            }
        });

        foreach ($notificationsToSend as $entry) {
            $this->sendOrCoalesceNotification($entry['user'], $media, $entry['count']);
        }
    }

    private function sendOrCoalesceNotification(User $user, MediaItem $media, int $newCount): void
    {
        $existingUnread = $user->unreadNotifications()
            ->where('type', ListMediaAudioAddedNotification::class)
            ->latest()
            ->get()
            ->first(fn ($notification): bool => (int) ($notification->data['media_item_id'] ?? 0) === $media->id);

        if ($existingUnread) {
            $previousCount = max(1, (int) ($existingUnread->data['new_tracks_count'] ?? 1));
            $totalCount = $previousCount + $newCount;
            $data = $existingUnread->data;
            $data['new_tracks_count'] = $totalCount;
            $data['message'] = ListMediaAudioAddedNotification::formatMessage($media->title, $totalCount);

            $existingUnread->forceFill([
                'data' => $data,
                'created_at' => now(),
            ])->save();

            return;
        }

        $user->notify(new ListMediaAudioAddedNotification($media, $newCount));
    }

    /**
     * Acknowledge that the user has viewed or re-added a media item:
     * sync all of their list snapshots for this media and mark its unread
     * list-audio notifications as read.
     *
     * @param  list<int>|null  $readyTrackIds
     */
    public function acknowledgeMediaForUser(User $user, int $mediaItemId, ?array $readyTrackIds = null): void
    {
        $userListIds = $user->userLists()->pluck('id');

        if ($userListIds->isNotEmpty()) {
            $items = UserListItem::query()
                ->whereIn('user_list_id', $userListIds)
                ->where('media_item_id', $mediaItemId)
                ->get();

            if ($items->isNotEmpty()) {
                $currentIds = $readyTrackIds !== null
                    ? array_values(array_map('intval', $readyTrackIds))
                    : $this->snapshotForMedia($mediaItemId)['ids'];
                sort($currentIds);
                $currentCount = count($currentIds);

                foreach ($items as $listItem) {
                    $existingIds = array_map('intval', $listItem->known_audio_track_ids ?? []);
                    sort($existingIds);
                    if ($listItem->known_audio_track_count !== $currentCount || $existingIds !== $currentIds) {
                        $listItem->update([
                            'known_audio_track_count' => $currentCount,
                            'known_audio_track_ids' => $currentIds,
                        ]);
                    }
                }
            }
        }

        $this->markMediaNotificationsRead($user, $mediaItemId);
    }

    public function markMediaNotificationsRead(User $user, int $mediaItemId): void
    {
        $unread = $user->unreadNotifications()
            ->where('type', ListMediaAudioAddedNotification::class)
            ->get();

        foreach ($unread as $notification) {
            if ((int) ($notification->data['media_item_id'] ?? 0) === $mediaItemId) {
                $notification->markAsRead();
            }
        }
    }
}
