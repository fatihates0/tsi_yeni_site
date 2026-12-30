<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComingSoonIndependenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_coming_soon_is_independent_from_published_media_imdb_check(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        MediaItem::create([
            'title' => 'Tuner',
            'slug' => 'tuner-2025',
            'type' => 'movie',
            'release_year' => '2025',
            'imdb_id' => 'tt33296751',
            'status' => 'published',
        ]);

        // Can add the same IMDb ID as coming_soon (e.g. upcoming 5.1 audio)
        $created = $this->actingAs($admin)
            ->postJson('/api/admin/media', [
                'title' => 'Tuner',
                'type' => 'movie',
                'release_year' => '2025',
                'imdb_id' => 'tt33296751',
                'poster_url' => '',
                'backdrop_url' => '',
                'status' => 'coming_soon',
            ])
            ->assertCreated();

        $comingSoonId = $created->json('data.id');

        // Normal admin media list (status=all or omitted) must NOT include coming_soon items
        $this->actingAs($admin)
            ->getJson('/api/admin/media?status=all')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'published');

        // Coming soon list must ONLY include coming_soon items
        $this->actingAs($admin)
            ->getJson('/api/admin/media?status=coming_soon')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $comingSoonId)
            ->assertJsonPath('data.0.status', 'coming_soon');

        // Cannot add the same IMDb ID twice to coming_soon
        $this->actingAs($admin)
            ->postJson('/api/admin/media', [
                'title' => 'Tuner',
                'type' => 'movie',
                'release_year' => '2025',
                'imdb_id' => 'tt33296751',
                'poster_url' => '',
                'backdrop_url' => '',
                'status' => 'coming_soon',
            ])
            ->assertStatus(422);

        // Publishing coming_soon when the same IMDb ID is already published merges/bumps existing & removes coming_soon
        $this->actingAs($admin)
            ->putJson("/api/admin/media/{$comingSoonId}", [
                'status' => 'published',
            ])
            ->assertOk()
            ->assertJsonPath('merged_into_existing', true);

        $this->assertDatabaseMissing('media_items', ['id' => $comingSoonId]);
        $this->assertSame(1, MediaItem::where('imdb_id', 'tt33296751')->count());

        // A unique coming_soon item can be published normally
        $uniqueComingSoon = MediaItem::create([
            'title' => 'Unique Upcoming',
            'slug' => 'unique-upcoming-2026',
            'type' => 'movie',
            'release_year' => '2026',
            'imdb_id' => 'tt99999999',
            'status' => 'coming_soon',
        ]);

        $this->actingAs($admin)
            ->putJson("/api/admin/media/{$uniqueComingSoon->id}", [
                'status' => 'published',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
    }
}
