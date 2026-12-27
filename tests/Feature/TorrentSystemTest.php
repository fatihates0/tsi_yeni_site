<?php

namespace Tests\Feature;

use App\Models\GatewayServer;
use App\Models\TorrentCache;
use App\Models\TorrentDownload;
use App\Models\User;
use App\Models\VipPlan;
use App\Notifications\TorrentReadyNotification;
use App\Services\GatewaySignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class TorrentSystemTest extends TestCase
{
    use RefreshDatabase;

    private function createActiveGateway(): GatewayServer
    {
        return GatewayServer::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'gw-test',
            'base_url' => 'http://127.0.0.1:8080',
            'public_url' => 'http://127.0.0.1:8080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
            'status' => GatewayServer::STATUS_ACTIVE,
            'ssl_enabled' => false,
            'last_heartbeat_at' => now(),
        ]);
    }

    private function createVipUser(array $planAttrs = []): User
    {
        $plan = VipPlan::create(array_merge([
            'name' => 'VIP Test',
            'slug' => 'vip-test-'.Str::random(6),
            'description' => 'Test plan',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
            'daily_torrent_limit' => 2,
            'max_torrent_size_gb' => 10,
        ], $planAttrs));

        return User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);
    }

    public function test_enforces_vip_max_torrent_size_gb(): void
    {
        $this->createActiveGateway();
        $user = $this->createVipUser(['max_torrent_size_gb' => 10]);

        $res = $this->actingAs($user)->postJson('/api/torrents/request', [
            'info_hash' => str_repeat('a', 40),
            'file_index' => 0,
            'title' => 'Huge.Remux.2160p.mkv',
            'size_bytes' => 15 * 1024 * 1024 * 1024,
        ]);

        $res->assertStatus(403);
        $this->assertStringContainsString('10 GB', $res->json('message'));
    }

    public function test_deduplicates_same_torrent_across_users_and_enforces_quota(): void
    {
        Http::fake([
            'http://127.0.0.1:8080/internal/v1/torrents/submit' => Http::response(['ok' => true], 202),
        ]);

        $gateway = $this->createActiveGateway();
        $user1 = $this->createVipUser(['daily_torrent_limit' => 1, 'max_torrent_size_gb' => 25]);
        $user2 = $this->createVipUser(['daily_torrent_limit' => 2, 'max_torrent_size_gb' => 25]);

        $hash = str_repeat('1', 40);

        $r1 = $this->actingAs($user1)->postJson('/api/torrents/request', [
            'info_hash' => $hash,
            'file_index' => 0,
            'title' => 'Movie.1080p.WEB-DL.mkv',
            'size_bytes' => 4 * 1024 * 1024 * 1024,
        ]);
        $r1->assertStatus(201);
        $this->assertFalse($r1->json('deduplicated'));

        $r2 = $this->actingAs($user2)->postJson('/api/torrents/request', [
            'info_hash' => $hash,
            'file_index' => 0,
            'title' => 'Movie.1080p.WEB-DL.mkv',
            'size_bytes' => 4 * 1024 * 1024 * 1024,
        ]);
        $r2->assertStatus(201);
        $this->assertTrue($r2->json('deduplicated'));

        $this->assertEquals(1, TorrentCache::count());
        $this->assertEquals(2, TorrentDownload::count());
        Http::assertSentCount(1);

        // Simulate Gateway completion callback
        Notification::fake();
        $sig = app(GatewaySignatureService::class);
        $data = [
            'info_hash' => $hash,
            'file_index' => 0,
            'status' => 'completed',
            'progress' => 100,
            'file_path' => "{$hash}/Movie.1080p.WEB-DL.mkv",
            'file_name' => 'Movie.1080p.WEB-DL.mkv',
            'file_size_bytes' => 4 * 1024 * 1024 * 1024,
            'video_fps' => 23.976,
            'duration_seconds' => 5400,
        ];
        $payload = json_encode($data);
        $headers = $sig->buildHeaders((string) $gateway->uuid, (string) $gateway->api_secret, 'POST', '/api/gateway/v1/callbacks/torrent', $payload);

        $cb = $this->postJson('/api/gateway/v1/callbacks/torrent', $data, $headers);
        $cb->assertOk();

        Notification::assertSentTo($user1, TorrentReadyNotification::class);
        Notification::assertSentTo($user2, TorrentReadyNotification::class);

        // user1's daily_torrent_limit = 1 is now exhausted
        $r3 = $this->actingAs($user1)->postJson('/api/torrents/request', [
            'info_hash' => str_repeat('2', 40),
            'file_index' => 0,
            'title' => 'Another.Movie.mkv',
            'size_bytes' => 2 * 1024 * 1024 * 1024,
        ]);
        $r3->assertStatus(403);
    }

    public function test_clean_expired_command_deletes_after_three_days(): void
    {
        Http::fake([
            'http://127.0.0.1:8080/internal/v1/torrents/*/delete' => Http::response(['ok' => true], 200),
        ]);

        $gateway = $this->createActiveGateway();
        $user = $this->createVipUser();

        $cache = TorrentCache::create([
            'gateway_server_id' => $gateway->id,
            'info_hash' => str_repeat('c', 40),
            'file_index' => 0,
            'file_path' => 'cccc/video.mkv',
            'file_name' => 'video.mkv',
            'status' => 'completed',
            'completed_at' => now()->subDays(4),
        ]);

        TorrentDownload::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'torrent_cache_id' => $cache->id,
            'title' => 'Old Movie',
            'status' => 'completed',
            'expires_at' => now()->subHour(),
        ]);

        $this->artisan('torrents:clean-expired')->assertExitCode(0);

        $cache->refresh();
        $this->assertEquals('expired', $cache->status);
        $this->assertNotNull($cache->deleted_at);
        Http::assertSentCount(1);
    }
}
