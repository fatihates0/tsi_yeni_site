<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaAndTrackNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_set_update_and_clear_media_and_track_notes_and_public_api_exposes_them(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $createRes = $this->postJson('/api/admin/media', [
            'title' => 'Notlu Film',
            'type' => 'movie',
            'release_year' => '2025',
            'status' => 'published',
            'poster_url' => null,
            'backdrop_url' => null,
            'note' => 'Bu içerikte sansürlü sahneler mevcuttur.',
        ])->assertCreated();

        $mediaId = $createRes->json('data.id');
        $slug = $createRes->json('data.slug');

        $this->assertDatabaseHas('media_items', [
            'id' => $mediaId,
            'note' => 'Bu içerikte sansürlü sahneler mevcuttur.',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $mediaId,
            'title' => 'Notlu Film - EAC3 5.1',
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'source_release' => 'BluRay',
            'file_size_text' => '500 MB',
            'file_name' => 'notlu-film.eac3',
            'probe_status' => 'done',
        ]);

        $this->putJson("/api/admin/tracks/{$track->id}", [
            'title' => $track->title,
            'note' => '01:12:00 sonrasında +200ms senkron kayması vardır.',
        ])->assertOk()
            ->assertJsonPath('data.note', '01:12:00 sonrasında +200ms senkron kayması vardır.');

        $this->getJson("/api/media/{$slug}")
            ->assertOk()
            ->assertJsonPath('data.note', 'Bu içerikte sansürlü sahneler mevcuttur.')
            ->assertJsonPath('data.tracks.0.note', '01:12:00 sonrasında +200ms senkron kayması vardır.');

        // Admin can update/clear both notes
        $this->putJson("/api/admin/media/{$mediaId}", [
            'note' => null,
        ])->assertOk()
            ->assertJsonPath('data.note', null);

        $this->putJson("/api/admin/tracks/{$track->id}", [
            'title' => $track->title,
            'note' => null,
        ])->assertOk()
            ->assertJsonPath('data.note', null);

        $this->assertDatabaseHas('media_items', ['id' => $mediaId, 'note' => null]);
        $this->assertDatabaseHas('audio_tracks', ['id' => $track->id, 'note' => null]);
    }

    public function test_note_exceeding_max_length_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $media = MediaItem::create([
            'title' => 'Test Film',
            'slug' => 'test-film-2025',
            'type' => 'movie',
            'release_year' => '2025',
            'status' => 'published',
        ]);

        $tooLong = str_repeat('a', 2001);

        $this->putJson("/api/admin/media/{$media->id}", ['note' => $tooLong])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['note']);
    }
}
