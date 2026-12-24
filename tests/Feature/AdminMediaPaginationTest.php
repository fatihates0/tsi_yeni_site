<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminMediaPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_media_index_supports_pagination_without_loading_tracks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        for ($i = 1; $i <= 18; $i++) {
            $media = MediaItem::create([
                'slug' => "movie-{$i}",
                'type' => 'movie',
                'title' => "Movie {$i}",
                'status' => 'published',
            ]);
            AudioTrack::create([
                'media_item_id' => $media->id,
                'title' => "Track {$i}",
                'file_name' => "movie-{$i}.ac3",
                'probe_status' => 'done',
            ]);
        }

        $res = $this->actingAs($admin)
            ->getJson('/api/admin/media?include_tracks=0&page=2&per_page=15')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('per_page', 15)
            ->assertJsonPath('total', 18)
            ->assertJsonCount(3, 'data');

        $this->assertArrayNotHasKey('tracks', $res->json('data.0'));
    }

    public function test_admin_media_show_returns_single_item_with_tracks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create([
            'slug' => 'single-movie',
            'type' => 'movie',
            'title' => 'Single Movie',
            'status' => 'published',
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR Dublaj',
            'file_name' => 'single.ac3',
            'probe_status' => 'done',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/admin/media/{$media->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $media->id)
            ->assertJsonPath('data.tracks.0.id', $track->id);
    }

    public function test_admin_media_index_filters_by_probe_status_and_returns_failed_counts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $okMedia = MediaItem::create([
            'slug' => 'ok-movie',
            'type' => 'movie',
            'title' => 'OK Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $okMedia->id,
            'title' => 'OK Track',
            'file_name' => 'ok.ac3',
            'probe_status' => 'done',
        ]);

        $failedMedia = MediaItem::create([
            'slug' => 'failed-movie',
            'type' => 'movie',
            'title' => 'Failed Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $failedMedia->id,
            'title' => 'Failed Track 1',
            'file_name' => 'failed1.ac3',
            'probe_status' => 'failed',
            'probe_stage' => 'Gateway hatası: dosya bulunamadı',
        ]);
        AudioTrack::create([
            'media_item_id' => $failedMedia->id,
            'title' => 'Failed Track 2',
            'file_name' => 'failed2.ac3',
            'probe_status' => 'failed',
            'probe_stage' => 'ffprobe timeout',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/media?include_tracks=0&probe_status=failed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('failed_media_count', 1)
            ->assertJsonPath('data.0.id', $failedMedia->id)
            ->assertJsonPath('data.0.failed_tracks_count', 2);
    }
}
