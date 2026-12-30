<?php

namespace Tests\Feature;

use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\TorrentCache;
use App\Models\TorrentDownload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminTorrentManagementTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function createGateway(): GatewayServer
    {
        return GatewayServer::create([
            'name' => 'Torrent GW',
            'base_url' => 'https://gw.example.test',
            'public_url' => 'https://gw.example.test',
            'api_secret' => 'test-api-secret-0123456789abcdef0123456789abcdef',
            'signing_secret' => 'test-signing-secret-0123456789abcdef0123456789ab',
            'status' => GatewayServer::STATUS_ACTIVE,
            'ssl_enabled' => true,
            'last_heartbeat_at' => now(),
        ]);
    }

    public function test_admin_can_list_torrents_with_users_and_cancel_or_delete_them(): void
    {
        Http::fake([
            'https://gw.example.test/internal/v1/torrents/*/cancel' => Http::response(['ok' => true], 200),
            'https://gw.example.test/internal/v1/torrents/*' => Http::response(['ok' => true], 200),
        ]);

        $admin = $this->createAdmin();
        $user = User::factory()->create(['name' => 'Ahmet Yılmaz', 'email' => 'ahmet@example.com']);
        $gateway = $this->createGateway();
        $media = MediaItem::create([
            'title' => 'Sample Film',
            'slug' => 'sample-film-2026',
            'type' => 'movie',
            'release_year' => '2026',
            'status' => 'published',
        ]);

        $downloadingCache = TorrentCache::create([
            'gateway_server_id' => $gateway->id,
            'info_hash' => str_repeat('a', 40),
            'file_index' => 0,
            'status' => 'downloading',
            'progress' => 45,
            'speed_bps' => 2048000,
        ]);

        $downloading = TorrentDownload::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'torrent_cache_id' => $downloadingCache->id,
            'media_item_id' => $media->id,
            'title' => 'Sample.Film.2026.1080p',
            'imdb_id' => 'tt1234567',
            'quality' => '1080p',
            'status' => 'downloading',
        ]);

        $completedCache = TorrentCache::create([
            'gateway_server_id' => $gateway->id,
            'info_hash' => str_repeat('b', 40),
            'file_index' => 0,
            'file_path' => 'torrents/finished.mkv',
            'file_name' => 'finished.mkv',
            'status' => 'completed',
            'progress' => 100,
        ]);

        $completed = TorrentDownload::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'torrent_cache_id' => $completedCache->id,
            'media_item_id' => $media->id,
            'title' => 'Finished.Film.2026.2160p',
            'status' => 'completed',
            'downloaded_at' => now(),
            'expires_at' => now()->addDays(2),
        ]);

        // List all with user info
        $this->actingAs($admin)
            ->getJson('/api/admin/torrents?search=ahmet')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('summary.active_torrents', 1)
            ->assertJsonPath('summary.completed_torrents', 1)
            ->assertJsonPath('data.0.user.name', 'Ahmet Yılmaz');

        // Cancel downloading torrent
        $this->actingAs($admin)
            ->postJson("/api/admin/torrents/{$downloading->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('cancelled', $downloading->fresh()->status);
        $this->assertSame('cancelled', $downloadingCache->fresh()->status);

        // Cannot cancel an already completed torrent
        $this->actingAs($admin)
            ->postJson("/api/admin/torrents/{$completed->uuid}/cancel")
            ->assertStatus(422);

        // Delete completed torrent
        $this->actingAs($admin)
            ->deleteJson("/api/admin/torrents/{$completed->uuid}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('torrent_downloads', ['id' => $completed->id]);
        $this->assertNotNull($completedCache->fresh()->deleted_at);
    }

    public function test_non_admin_cannot_access_admin_torrents(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)
            ->getJson('/api/admin/torrents')
            ->assertForbidden();
    }
}
