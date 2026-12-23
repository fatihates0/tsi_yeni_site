<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\GatewayTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SeasonZipSourceFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_season_zip_filters_tracks_by_audio_source(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $gw = GatewayServer::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'gw1',
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'https://gw1.example.com',
            'status' => GatewayServer::STATUS_ACTIVE,
            'priority' => 10,
            'api_secret' => 'test-api-secret-0123456789abcdef0123456789abcdef',
            'signing_secret' => 'test-signing-secret-0123456789abcdef0123456789ab',
            'ssl_enabled' => true,
            'last_heartbeat_at' => now(),
        ]);

        $media = MediaItem::create([
            'title' => 'Dual Source Series',
            'slug' => 'dual-source-series',
            'type' => 'series',
            'status' => 'published',
            'imdb_id' => 'tt8887776',
        ]);

        $netflix = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 EAC3',
            'codec' => 'EAC3',
            'audio_source' => 'Netflix',
            'file_name' => 'ep1_nf.eac3',
            'file_path' => 'files/tt8887776/ep1_nf.eac3',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $tvPlus = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => '2.0 AAC',
            'codec' => 'AAC',
            'audio_source' => 'TV+',
            'file_name' => 'ep1_tvplus.aac',
            'file_path' => 'files/tt8887776/ep1_tvplus.aac',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $res = $this->actingAs($admin)->postJson("/api/media/{$media->id}/seasons/1/zip", [
            'track_ids' => [$netflix->id],
            'audio_source' => 'Netflix',
        ]);

        $res->assertOk()
            ->assertJsonPath('archive_name', 'dual-source-series_S01_netflix_TR_Pack.zip');

        $decoded = app(GatewayTokenService::class)->verify($gw, Str::after((string) $res->json('download_url'), '/dl/'));
        $this->assertCount(1, $decoded['zip_items']);
        $this->assertSame('files/tt8887776/ep1_nf.eac3', $decoded['zip_items'][0]['path']);

        // Unfiltered still packages both sources.
        $allRes = $this->actingAs($admin)->postJson("/api/media/{$media->id}/seasons/1/zip", [
            'track_ids' => [$netflix->id, $tvPlus->id],
        ])->assertOk();
        $this->assertSame('dual-source-series_S01_TR_Pack.zip', $allRes->json('archive_name'));
    }

    public function test_movie_cannot_add_season_to_download_list(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $movie = MediaItem::create([
            'title' => 'Single Movie',
            'slug' => 'single-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt28756878',
        ]);

        $this->actingAs($admin)
            ->postJson('/api/download-list/items', [
                'item_type' => 'season',
                'media_item_id' => $movie->id,
                'season_number' => 1,
            ])
            ->assertStatus(422);
    }

    public function test_download_list_season_filters_by_audio_source(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create([
            'title' => 'Dual Source List Series',
            'slug' => 'dual-source-list-series',
            'type' => 'series',
            'status' => 'published',
            'imdb_id' => 'tt7776665',
        ]);

        AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '5.1 EAC3',
            'codec' => 'EAC3',
            'audio_source' => 'Netflix',
            'file_name' => 'ep1_nf.eac3',
            'file_path' => 'files/tt7776665/ep1_nf.eac3',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '2.0 AAC',
            'codec' => 'AAC',
            'audio_source' => 'TV+',
            'file_name' => 'ep1_tv.aac',
            'file_path' => 'files/tt7776665/ep1_tv.aac',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $res = $this->actingAs($admin)->postJson('/api/download-list/items', [
            'item_type' => 'season',
            'media_item_id' => $media->id,
            'season_number' => 1,
            'audio_source' => 'Netflix',
        ]);

        $res->assertCreated()
            ->assertJsonPath('summary.total_audio_files', 1)
            ->assertJsonPath('items.0.audio_source', 'Netflix')
            ->assertJsonPath('items.0.audio_count', 1);

        // Adding TV+ of the same season is allowed as a separate entry.
        $res2 = $this->actingAs($admin)->postJson('/api/download-list/items', [
            'item_type' => 'season',
            'media_item_id' => $media->id,
            'season_number' => 1,
            'audio_source' => 'TV+',
        ]);

        $res2->assertCreated()
            ->assertJsonPath('summary.total_items', 2)
            ->assertJsonPath('summary.total_audio_files', 2);
    }
}
