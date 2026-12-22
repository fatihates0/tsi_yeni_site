<?php

namespace Tests\Feature;

use App\Events\MediaAudioTracksUpdated;
use App\Jobs\ProcessListMediaAudioNotificationJob;
use App\Models\AudioTrack;
use App\Models\DownloadListItem;
use App\Models\DownloadLog;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\UserList;
use App\Models\UserListItem;
use App\Notifications\ListMediaAudioAddedNotification;
use App\Services\UserListAudioWatcherService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UserListFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createMedia(string $title = 'Örnek Film', string $type = 'movie'): MediaItem
    {
        return MediaItem::create([
            'type' => $type,
            'title' => $title,
            'slug' => MediaItem::generateSlug($title, 2024),
            'release_year' => 2024,
            'status' => 'published',
        ]);
    }

    private function createTrack(MediaItem $media, string $probeStatus = 'done', string $suffix = '1'): AudioTrack
    {
        return AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => "Türkçe Ses {$suffix}",
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => "track_{$suffix}.eac3",
            'file_path' => "tracks/{$media->id}/track_{$suffix}.eac3",
            'probe_status' => $probeStatus,
        ]);
    }

    public function test_user_can_create_rename_toggle_notifications_and_delete_lists(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/lists', ['name' => 'Takip Ettiğim Diziler'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Takip Ettiğim Diziler')
            ->assertJsonPath('data.notifications_enabled', true);

        // Duplicate name for same user is rejected
        $this->actingAs($user)
            ->postJson('/api/lists', ['name' => 'takip ettiğim diziler'])
            ->assertStatus(422);

        $list = UserList::where('user_id', $user->id)->firstOrFail();

        // Another user cannot rename or delete this list
        $this->actingAs($otherUser)
            ->putJson("/api/lists/{$list->id}", ['name' => 'Hack'])
            ->assertNotFound();

        $this->actingAs($otherUser)
            ->deleteJson("/api/lists/{$list->id}")
            ->assertNotFound();

        // Rename & toggle notifications
        $this->actingAs($user)
            ->putJson("/api/lists/{$list->id}", [
                'name' => 'Favori Dizilerim',
                'notifications_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Favori Dizilerim')
            ->assertJsonPath('data.notifications_enabled', false);

        // Delete
        $this->actingAs($user)
            ->deleteJson("/api/lists/{$list->id}")
            ->assertOk();

        $this->assertDatabaseMissing('user_lists', ['id' => $list->id]);
    }

    public function test_media_can_be_added_to_multiple_lists_and_is_independent_from_download_list(): void
    {
        $user = User::factory()->create();
        $media = $this->createMedia('Interstellar');
        $track1 = $this->createTrack($media, 'done', '1');
        $track2 = $this->createTrack($media, 'pending', '2'); // Not ready yet, shouldn't be counted

        $listA = UserList::create(['user_id' => $user->id, 'name' => 'Bilim Kurgu']);
        $listB = UserList::create(['user_id' => $user->id, 'name' => 'Yılbaşı Filmleri']);

        $this->actingAs($user)
            ->putJson("/api/media/{$media->id}/lists", [
                'list_ids' => [$listA->id, $listB->id],
            ])
            ->assertOk()
            ->assertJsonPath('list_ids', [$listA->id, $listB->id]);

        $itemA = UserListItem::where('user_list_id', $listA->id)->where('media_item_id', $media->id)->firstOrFail();
        $itemB = UserListItem::where('user_list_id', $listB->id)->where('media_item_id', $media->id)->firstOrFail();

        $this->assertSame(1, $itemA->known_audio_track_count);
        $this->assertSame([$track1->id], $itemA->known_audio_track_ids);
        $this->assertSame(1, $itemB->known_audio_track_count);
        $this->assertSame([$track1->id], $itemB->known_audio_track_ids);

        // Completely independent from DownloadListItem & DownloadLog
        $this->assertSame(0, DownloadListItem::where('user_id', $user->id)->count());
        $this->assertSame(0, DownloadLog::where('user_id', $user->id)->count());

        // Remove from List A only
        $this->actingAs($user)
            ->deleteJson("/api/lists/{$listA->id}/items/{$media->id}")
            ->assertOk();

        $this->assertDatabaseMissing('user_list_items', ['user_list_id' => $listA->id, 'media_item_id' => $media->id]);
        $this->assertDatabaseHas('user_list_items', ['user_list_id' => $listB->id, 'media_item_id' => $media->id]);
        unset($track2);
    }

    public function test_new_audio_track_dispatches_event_and_sends_single_deduplicated_notification(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $media = $this->createMedia('Breaking Bad', 'series');
        $initialTrack = $this->createTrack($media, 'done', '1');

        $listA = UserList::create(['user_id' => $user->id, 'name' => 'Takip Ettiğim Diziler', 'notifications_enabled' => true]);
        $listB = UserList::create(['user_id' => $user->id, 'name' => 'En İyiler', 'notifications_enabled' => true]);

        UserListItem::create([
            'user_list_id' => $listA->id,
            'media_item_id' => $media->id,
            'known_audio_track_count' => 1,
            'known_audio_track_ids' => [$initialTrack->id],
        ]);
        UserListItem::create([
            'user_list_id' => $listB->id,
            'media_item_id' => $media->id,
            'known_audio_track_count' => 1,
            'known_audio_track_ids' => [$initialTrack->id],
        ]);

        // Queued job must implement ShouldQueue
        $this->assertContains(ShouldQueue::class, class_implements(ProcessListMediaAudioNotificationJob::class));

        // Add 1 new ready track (runs synchronously in testing queue)
        $newTrack = $this->createTrack($media, 'done', '2');

        Notification::assertSentToTimes($user, ListMediaAudioAddedNotification::class, 1);
        Notification::assertSentTo($user, ListMediaAudioAddedNotification::class, function (ListMediaAudioAddedNotification $notification) use ($user): bool {
            $db = $notification->toDatabase($user);

            return $db['message'] === 'Listenizdeki ‘Breaking Bad’ içeriğine yeni ses dosyası eklendi.'
                && $db['new_tracks_count'] === 1;
        });

        // Known count and IDs must be updated on both list items
        $this->assertSame(2, UserListItem::where('user_list_id', $listA->id)->first()->known_audio_track_count);
        $this->assertSame([$initialTrack->id, $newTrack->id], UserListItem::where('user_list_id', $listB->id)->first()->known_audio_track_ids);
    }

    public function test_multiple_new_tracks_report_exact_count_in_notification(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $media = $this->createMedia('Dune');
        $track1 = $this->createTrack($media, 'done', '1');

        $list = UserList::create(['user_id' => $user->id, 'name' => 'İzleyeceklerim', 'notifications_enabled' => true]);
        UserListItem::create([
            'user_list_id' => $list->id,
            'media_item_id' => $media->id,
            'known_audio_track_count' => 1,
            'known_audio_track_ids' => [$track1->id],
        ]);

        // Simulate 2 tracks becoming ready before queued job processes
        Event::fake([MediaAudioTracksUpdated::class]);
        $track2 = $this->createTrack($media, 'done', '2');
        $track3 = $this->createTrack($media, 'done', '3');

        Event::assertDispatched(MediaAudioTracksUpdated::class, 2);

        app(UserListAudioWatcherService::class)->syncMediaAndNotify($media->id);

        Notification::assertSentToTimes($user, ListMediaAudioAddedNotification::class, 1);
        Notification::assertSentTo($user, ListMediaAudioAddedNotification::class, function (ListMediaAudioAddedNotification $notification) use ($user): bool {
            $db = $notification->toDatabase($user);

            return $db['message'] === 'Listenizdeki ‘Dune’ içeriğine 2 yeni ses dosyası eklendi.'
                && $db['new_tracks_count'] === 2;
        });

        $updated = UserListItem::where('user_list_id', $list->id)->firstOrFail();
        $this->assertSame(3, $updated->known_audio_track_count);
        $this->assertSame([$track1->id, $track2->id, $track3->id], $updated->known_audio_track_ids);
    }

    public function test_disabled_notifications_suppresses_notification_and_track_deletion_does_not_false_trigger(): void
    {
        Notification::fake();

        $userMuted = User::factory()->create();
        $userActive = User::factory()->create();
        $media = $this->createMedia('The Matrix');
        $track1 = $this->createTrack($media, 'done', '1');
        $track2 = $this->createTrack($media, 'done', '2');

        $mutedList = UserList::create(['user_id' => $userMuted->id, 'name' => 'Sessiz Liste', 'notifications_enabled' => false]);
        $activeList = UserList::create(['user_id' => $userActive->id, 'name' => 'Aktif Liste', 'notifications_enabled' => true]);

        UserListItem::create([
            'user_list_id' => $mutedList->id,
            'media_item_id' => $media->id,
            'known_audio_track_count' => 2,
            'known_audio_track_ids' => [$track1->id, $track2->id],
        ]);
        UserListItem::create([
            'user_list_id' => $activeList->id,
            'media_item_id' => $media->id,
            'known_audio_track_count' => 2,
            'known_audio_track_ids' => [$track1->id, $track2->id],
        ]);

        // Deleting a track must NOT trigger any notification
        $track2->delete();
        Notification::assertNothingSent();
        $this->assertSame(1, UserListItem::where('user_list_id', $activeList->id)->first()->known_audio_track_count);
        $this->assertSame([$track1->id], UserListItem::where('user_list_id', $activeList->id)->first()->known_audio_track_ids);

        // Updating metadata on existing done track must NOT trigger notification
        $track1->update(['bitrate' => '768 kbps']);
        Notification::assertNothingSent();

        // Adding a pending track must NOT trigger notification until probe_status becomes done
        $track3 = $this->createTrack($media, 'pending', '3');
        Notification::assertNothingSent();

        // Transitioning track3 to done notifies userActive, NOT userMuted
        $track3->update(['probe_status' => 'done']);
        Notification::assertNotSentTo($userMuted, ListMediaAudioAddedNotification::class);
        Notification::assertSentToTimes($userActive, ListMediaAudioAddedNotification::class, 1);

        // Muted list still gets its snapshot synced so re-enabling notifications later won't trigger stale alerts
        $this->assertSame(2, UserListItem::where('user_list_id', $mutedList->id)->first()->known_audio_track_count);
        $this->assertSame([$track1->id, $track3->id], UserListItem::where('user_list_id', $mutedList->id)->first()->known_audio_track_ids);
    }

    public function test_debounced_job_ignores_stale_tokens_and_coalesces_unread_notifications(): void
    {
        $user = User::factory()->create(['mail_preferences' => ['media_ready' => false]]);
        $media = $this->createMedia('The Boys', 'series');
        $initialTracks = [];
        for ($i = 1; $i <= 10; $i++) {
            $initialTracks[] = $this->createTrack($media, 'done', (string) $i);
        }

        $list = UserList::create([
            'user_id' => $user->id,
            'name' => 'Takip Ettiğim Diziler',
            'notifications_enabled' => true,
        ]);

        UserListItem::create([
            'user_list_id' => $list->id,
            'media_item_id' => $media->id,
            'known_audio_track_count' => 10,
            'known_audio_track_ids' => array_map(fn (AudioTrack $t): int => $t->id, $initialTracks),
        ]);

        // Simulate 10 more episodes uploaded in a batch (events silenced to simulate delayed queue)
        Event::fake([MediaAudioTracksUpdated::class]);
        for ($i = 11; $i <= 20; $i++) {
            $this->createTrack($media, 'done', (string) $i);
        }

        // Set debounce token to latest; stale job must be ignored
        Cache::put(ProcessListMediaAudioNotificationJob::debounceCacheKey($media->id), 'latest-token', now()->addMinutes(5));

        (new ProcessListMediaAudioNotificationJob($media->id, 'stale-token'))
            ->handle(app(UserListAudioWatcherService::class));

        $this->assertSame(0, $user->unreadNotifications()->count());

        // Latest token processes all 10 new episodes in ONE notification
        (new ProcessListMediaAudioNotificationJob($media->id, 'latest-token'))
            ->handle(app(UserListAudioWatcherService::class));

        $this->assertSame(1, $user->unreadNotifications()->count());
        $firstNotif = $user->unreadNotifications()->first();
        $this->assertSame(10, $firstNotif->data['new_tracks_count']);
        $this->assertSame('Listenizdeki ‘The Boys’ içeriğine 10 yeni ses dosyası eklendi.', $firstNotif->data['message']);

        // If 2 more episodes arrive before user reads the notification, it coalesces into the same unread row
        $this->createTrack($media, 'done', '21');
        $this->createTrack($media, 'done', '22');
        app(UserListAudioWatcherService::class)->syncMediaAndNotify($media->id);

        $this->assertSame(1, $user->unreadNotifications()->count());
        $coalesced = $user->unreadNotifications()->first();
        $this->assertSame(12, $coalesced->data['new_tracks_count']);
        $this->assertSame('Listenizdeki ‘The Boys’ içeriğine 12 yeni ses dosyası eklendi.', $coalesced->data['message']);

        // List endpoints expose the new audio indicator for UI badges
        $this->actingAs($user)
            ->getJson('/api/lists')
            ->assertOk()
            ->assertJsonPath('data.0.new_audio_count', 1);

        $this->actingAs($user)
            ->getJson("/api/lists/{$list->id}")
            ->assertOk()
            ->assertJsonPath('items.0.unread_new_tracks_count', 12);

        // Visiting the media detail page acknowledges the update, clears the badge, and syncs count
        $this->actingAs($user)
            ->getJson("/api/media/{$media->slug}")
            ->assertOk();

        $this->assertSame(0, $user->unreadNotifications()->count());

        $this->actingAs($user)
            ->getJson("/api/lists/{$list->id}")
            ->assertOk()
            ->assertJsonPath('items.0.unread_new_tracks_count', 0);

        // Removing and re-adding records the latest track count (22) with 0 unread badge
        $this->actingAs($user)
            ->deleteJson("/api/lists/{$list->id}/items/{$media->id}")
            ->assertOk();

        $this->actingAs($user)
            ->postJson("/api/lists/{$list->id}/items", ['media_item_id' => $media->id])
            ->assertCreated();

        $readded = UserListItem::where('user_list_id', $list->id)->where('media_item_id', $media->id)->firstOrFail();
        $this->assertSame(22, $readded->known_audio_track_count);
        $this->assertCount(22, $readded->known_audio_track_ids);
    }
}
