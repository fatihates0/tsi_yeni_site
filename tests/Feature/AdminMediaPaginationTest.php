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
}
