<?php

namespace Tests\Feature;

use App\Models\AudioRequest;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use App\Notifications\AudioRequestStatusNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AudioRequestLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_media_request_moves_to_in_progress_when_media_created_and_completed_when_track_ready(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('audio/test.ac3', 'dummy');

        $user = User::factory()->create();

        $req = AudioRequest::create([
            'user_id' => $user->id,
            'imdb_id' => 'tt7654321',
            'request_kind' => 'missing_media',
            'status' => 'pending',
        ]);

        $media = MediaItem::create([
            'title' => 'Test Film',
            'slug' => 'test-film',
            'type' => 'movie',
            'imdb_id' => 'TT7654321',
            'status' => 'published',
        ]);

        $req->refresh();
        $this->assertSame($media->id, $req->media_item_id);
        $this->assertSame('in_progress', $req->status);
        $this->assertSame('Test Film', $req->title);

        AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Turkish 5.1',
            'file_name' => 'test.ac3',
            'file_path' => 'audio/test.ac3',
            'bitrate' => '640 kbps',
            'probe_status' => 'done',
        ]);

        $req->refresh();
        $this->assertSame('completed', $req->status);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $user->id,
        ]);
    }

    public function test_high_bitrate_request_moves_to_in_progress_on_track_upload_and_completes_only_on_high_bitrate_done(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('audio/low.ac3', 'dummy');
        Storage::disk('local')->put('audio/high.dts', 'dummy');

        $user = User::factory()->create();

        $media = MediaItem::create([
            'title' => 'Bitrate Film',
            'slug' => 'bitrate-film',
            'type' => 'movie',
            'imdb_id' => 'tt9988776',
            'status' => 'published',
        ]);

        $req = AudioRequest::create([
            'user_id' => $user->id,
            'media_item_id' => $media->id,
            'imdb_id' => 'tt9988776',
            'request_kind' => 'high_bitrate',
            'status' => 'pending',
        ]);

        // Pending track moves request to in_progress
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Pending DTS',
            'file_name' => 'high.dts',
            'file_path' => 'audio/high.dts',
            'bitrate' => '—',
            'probe_status' => 'pending',
        ]);

        $this->assertSame('in_progress', $req->fresh()->status);

        // Low-bitrate track does NOT complete high_bitrate request
        AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Standard AC3',
            'file_name' => 'low.ac3',
            'file_path' => 'audio/low.ac3',
            'bitrate' => '448 kbps',
            'probe_status' => 'done',
        ]);

        $this->assertSame('in_progress', $req->fresh()->status);

        // High-bitrate probe finishes -> completes request
        $track->update([
            'bitrate' => '1536 kbps',
            'probe_status' => 'done',
        ]);

        $this->assertSame('completed', $req->fresh()->status);
    }

    public function test_admin_status_changes_send_in_app_notifications(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
        ]);
        $user = User::factory()->create();

        $req = AudioRequest::create([
            'user_id' => $user->id,
            'imdb_id' => 'tt1122334',
            'title' => 'Status Test Film',
            'request_kind' => 'missing_media',
            'status' => 'pending',
        ]);

        // Single status update -> reviewing
        $this->actingAs($admin)
            ->putJson("/api/admin/audio-requests/{$req->id}", ['status' => 'reviewing'])
            ->assertOk();

        $this->assertSame('reviewing', $req->fresh()->status);
        $this->assertSame(1, $user->notifications()->where('type', AudioRequestStatusNotification::class)->count());

        // Same status again -> no duplicate notification
        $this->actingAs($admin)
            ->putJson("/api/admin/audio-requests/{$req->id}", ['status' => 'reviewing'])
            ->assertOk();

        $this->assertSame(1, $user->notifications()->where('type', AudioRequestStatusNotification::class)->count());

        // Bulk status update -> rejected
        $this->actingAs($admin)
            ->postJson('/api/admin/audio-requests/bulk-status', [
                'ids' => [$req->id],
                'status' => 'rejected',
            ])
            ->assertOk();

        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertSame(2, $user->notifications()->where('type', AudioRequestStatusNotification::class)->count());
        $this->assertTrue(
            $user->notifications()
                ->where('type', AudioRequestStatusNotification::class)
                ->get()
                ->contains(fn ($n) => ($n->data['status'] ?? null) === 'rejected' && ($n->data['url'] ?? null) === '/audio-requests')
        );
    }
}
