<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Models\MediaLike;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaLikeTest extends TestCase
{
    use RefreshDatabase;

    private function createMedia(): MediaItem
    {
        return MediaItem::create([
            'title' => 'Test Movie',
            'slug' => 'test-movie-2026',
            'type' => 'movie',
            'release_year' => '2026',
            'status' => 'published',
        ]);
    }

    public function test_guest_cannot_toggle_like(): void
    {
        $media = $this->createMedia();

        $this->postJson("/api/media/{$media->id}/like")
            ->assertUnauthorized();
    }

    public function test_user_can_like_and_unlike_media_via_single_toggle_endpoint(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $media = $this->createMedia();

        $this->actingAs($user)
            ->getJson("/api/media/{$media->slug}")
            ->assertOk()
            ->assertJsonPath('data.likes_count', 0)
            ->assertJsonPath('data.is_liked', false);

        // Like by first user
        $this->actingAs($user)
            ->postJson("/api/media/{$media->id}/like")
            ->assertOk()
            ->assertJson([
                'liked' => true,
                'likes_count' => 1,
            ]);

        $this->assertDatabaseHas('media_likes', [
            'user_id' => $user->id,
            'media_item_id' => $media->id,
        ]);

        // Like by second user
        $this->actingAs($otherUser)
            ->postJson("/api/media/{$media->id}/like")
            ->assertOk()
            ->assertJson([
                'liked' => true,
                'likes_count' => 2,
            ]);

        // Show reflects count and per-user liked status
        $this->actingAs($user)
            ->getJson("/api/media/{$media->slug}")
            ->assertOk()
            ->assertJsonPath('data.likes_count', 2)
            ->assertJsonPath('data.is_liked', true);

        // Index also includes likes_count and is_liked
        $this->actingAs($user)
            ->getJson('/api/media')
            ->assertOk()
            ->assertJsonPath('data.0.likes_count', 2)
            ->assertJsonPath('data.0.is_liked', true);

        // Unlike by first user via same toggle endpoint
        $this->actingAs($user)
            ->postJson("/api/media/{$media->id}/like")
            ->assertOk()
            ->assertJson([
                'liked' => false,
                'likes_count' => 1,
            ]);

        $this->assertSame(1, MediaLike::where('media_item_id', $media->id)->count());

        // Unlike by second user -> count returns to 0
        $this->actingAs($otherUser)
            ->postJson("/api/media/{$media->id}/like")
            ->assertOk()
            ->assertJson([
                'liked' => false,
                'likes_count' => 0,
            ]);
    }
}
