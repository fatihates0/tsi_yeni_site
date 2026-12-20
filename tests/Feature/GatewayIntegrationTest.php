<?php

namespace Tests\Feature;

use App\Jobs\ConvertAudioTrackJob;
use App\Jobs\RenameTrackFilesJob;
use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayActiveDownload;
use App\Models\GatewayAlert;
use App\Models\GatewayFileReplica;
use App\Models\GatewayPendingDeletion;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\AudioConversionRules;
use App\Services\AudioFileNamer;
use App\Services\AudioProbeService;
use App\Services\AudioRequestFulfillment;
use App\Services\CatalogReadiness;
use App\Services\GatewayClientService;
use App\Services\GatewaySelectorService;
use App\Services\GatewaySignatureService;
use App\Services\GatewayTokenService;
use App\Services\SiteSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class GatewayIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
    }

    private function createActiveGateway(array $overrides = []): GatewayServer
    {
        return GatewayServer::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'EU-Edge-1',
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'https://gw1.example.com',
            'status' => GatewayServer::STATUS_ACTIVE,
            'priority' => 10,
            'api_secret' => 'test-api-secret-0123456789abcdef0123456789abcdef',
            'signing_secret' => 'test-signing-secret-0123456789abcdef0123456789ab',
            'ssl_enabled' => true,
            'last_heartbeat_at' => now(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function signedHeaders(GatewayServer $gateway, string $method, string $path, array $payload = []): array
    {
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return app(GatewaySignatureService::class)->buildHeaders(
            (string) $gateway->uuid,
            (string) $gateway->api_secret,
            $method,
            $path,
            $rawBody,
        );
    }

    public function test_admin_can_crud_gateway_and_single_use_registration_succeeds_once(): void
    {
        $admin = $this->createAdmin();

        $createRes = $this->actingAs($admin)->postJson('/api/admin/gateways', [
            'name' => 'Frankfurt-1',
            'base_url' => 'https://gw-de.internal:8443',
            'public_url' => 'https://gw-de.example.com',
            'priority' => 20,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonStructure(['message', 'data' => ['id', 'uuid', 'name', 'has_pending_token'], 'registration_token'])
            ->assertJsonMissing(['api_secret', 'signing_secret', 'registration_token_hash']);

        $token = $createRes->json('registration_token');
        $gatewayId = $createRes->json('data.id');

        // First registration handshake succeeds and returns secrets once.
        $regRes = $this->postJson('/api/gateway/v1/register', [
            'registration_token' => $token,
            'name' => 'Frankfurt-Edge-1',
            'base_url' => 'https://gw-de.internal:8443/',
            'public_url' => 'https://gw-de.example.com/',
            'version' => '1.0.0',
            'ssl_enabled' => true,
        ]);

        $regRes->assertOk()
            ->assertJsonStructure(['gateway_id', 'api_secret', 'signing_secret', 'name', 'heartbeat_interval_seconds']);

        $gateway = GatewayServer::findOrFail($gatewayId);
        $this->assertSame(GatewayServer::STATUS_ACTIVE, $gateway->status);
        $this->assertNull($gateway->registration_token_hash);
        $this->assertSame($regRes->json('api_secret'), $gateway->api_secret);
        $this->assertSame($regRes->json('signing_secret'), $gateway->signing_secret);

        // Second attempt with the same token MUST fail (single-use).
        $this->postJson('/api/gateway/v1/register', [
            'registration_token' => $token,
            'base_url' => 'https://gw-de.internal:8443',
            'public_url' => 'https://gw-de.example.com',
        ])->assertStatus(401);

        // Update & delete
        $this->actingAs($admin)->putJson("/api/admin/gateways/{$gatewayId}", [
            'name' => 'Frankfurt-Edge-1-Renamed',
            'priority' => 5,
        ])->assertOk()->assertJsonPath('data.name', 'Frankfurt-Edge-1-Renamed');

        $this->actingAs($admin)->getJson('/api/admin/gateways')
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.active', 1);

        $this->actingAs($admin)->deleteJson("/api/admin/gateways/{$gatewayId}")->assertOk();
        $this->assertDatabaseMissing('gateway_servers', ['id' => $gatewayId]);
    }

    public function test_hmac_verification_enforces_signature_skew_and_replay_protection(): void
    {
        $gateway = $this->createActiveGateway();
        $payload = [
            'version' => '1.0.0',
            'uptime_seconds' => 120,
            'active_downloads' => 3,
            'active_connections' => 7,
            'zip_active' => 1,
            'analysis_active' => 2,
            'metrics' => [
                'cpu_percent' => 96.5,
                'memory_percent' => 92.3,
                'disk_percent' => 55.0,
                'net_tx_bps' => 4500000,
            ],
        ];
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = app(GatewaySignatureService::class)->buildHeaders(
            (string) $gateway->uuid,
            (string) $gateway->api_secret,
            'POST',
            '/api/gateway/v1/heartbeat',
            $rawBody,
        );

        // Valid signed heartbeat succeeds, merges top-level counts, and triggers CPU + RAM alerts.
        $this->call(
            'POST',
            '/api/gateway/v1/heartbeat',
            [],
            [],
            [],
            $this->transformHeadersToServerVars(array_merge($headers, ['Content-Type' => 'application/json', 'Accept' => 'application/json'])),
            $rawBody,
        )->assertOk()->assertJsonPath('ok', true);

        $snapshot = $gateway->fresh()->metrics_snapshot;
        $this->assertSame(3, $snapshot['active_downloads']);
        $this->assertSame(7, $snapshot['active_connections']);
        $this->assertSame(1, $snapshot['zip_active']);
        $this->assertSame(2, $snapshot['analysis_active']);

        $this->assertDatabaseHas('gateway_alerts', [
            'gateway_server_id' => $gateway->id,
            'type' => 'cpu_high',
            'severity' => 'critical',
        ]);
        $this->assertDatabaseHas('gateway_alerts', [
            'gateway_server_id' => $gateway->id,
            'type' => 'ram_high',
            'severity' => 'warning',
        ]);

        // Invalid nonce charset MUST fail with 401.
        $badNonce = 'invalid!nonce@with#chars';
        $badSig = app(GatewaySignatureService::class)->sign(
            (string) $gateway->api_secret,
            'POST',
            '/api/gateway/v1/heartbeat',
            (string) now()->timestamp,
            $badNonce,
            $rawBody,
        );
        $this->call(
            'POST',
            '/api/gateway/v1/heartbeat',
            [],
            [],
            [],
            $this->transformHeadersToServerVars([
                'X-Gateway-Id' => $gateway->uuid,
                'X-Timestamp' => (string) now()->timestamp,
                'X-Nonce' => $badNonce,
                'X-Signature' => $badSig,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]),
            $rawBody,
        )->assertStatus(401);

        // Replaying the exact same nonce MUST fail with 401.
        $this->call(
            'POST',
            '/api/gateway/v1/heartbeat',
            [],
            [],
            [],
            $this->transformHeadersToServerVars(array_merge($headers, ['Content-Type' => 'application/json', 'Accept' => 'application/json'])),
            $rawBody,
        )->assertStatus(401);

        // Expired timestamp outside ±60s skew MUST fail with 401.
        $staleTimestamp = (string) (now()->timestamp - 120);
        $staleNonce = bin2hex(random_bytes(16));
        $staleSig = app(GatewaySignatureService::class)->sign(
            (string) $gateway->api_secret,
            'POST',
            '/api/gateway/v1/heartbeat',
            $staleTimestamp,
            $staleNonce,
            $rawBody,
        );

        $this->call(
            'POST',
            '/api/gateway/v1/heartbeat',
            [],
            [],
            [],
            $this->transformHeadersToServerVars([
                'X-Gateway-Id' => $gateway->uuid,
                'X-Timestamp' => $staleTimestamp,
                'X-Nonce' => $staleNonce,
                'X-Signature' => $staleSig,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]),
            $rawBody,
        )->assertStatus(401);
    }

    public function test_token_signing_matches_v1_contract_and_verifies_round_trip(): void
    {
        $gateway = $this->createActiveGateway();
        $tokens = app(GatewayTokenService::class);

        $issued = $tokens->issueDownloadUrl($gateway, [
            'uid' => 42,
            'kind' => 'track',
            'path' => 'files/tt1234567/sample.ac3',
            'name' => 'sample.ac3',
            'max_bps' => 5000000,
            'max_conns' => 4,
            'prio' => 10,
            'track_id' => 99,
        ]);

        $this->assertStringStartsWith('https://gw1.example.com/dl/v1.', $issued['url']);
        $parts = explode('.', $issued['token']);
        $this->assertCount(3, $parts);
        $this->assertSame('v1', $parts[0]);
        $this->assertStringNotContainsString('=', $parts[1]);
        $this->assertStringNotContainsString('=', $parts[2]);

        $decoded = $tokens->verify($gateway, $issued['token']);
        $this->assertSame(42, $decoded['uid']);
        $this->assertSame((string) $gateway->uuid, $decoded['gid']);
        $this->assertSame('track', $decoded['kind']);
        $this->assertSame('files/tt1234567/sample.ac3', $decoded['path']);
        $this->assertSame(5000000, $decoded['max_bps']);
        $this->assertSame(4, $decoded['max_conns']);
        $this->assertSame(10, $decoded['prio']);
        $this->assertSame(99, $decoded['track_id']);
    }

    public function test_download_track_issues_signed_gateway_url_with_vip_policy(): void
    {
        $plan = VipPlan::create([
            'name' => 'Pro VIP',
            'slug' => 'pro-vip',
            'description' => 'Test Pro VIP planı',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'max_download_speed_kbps' => 2500,
            'max_concurrent_downloads' => 3,
            'max_connections_per_download' => 4,
            'max_zip_size_mb' => 4096,
            'max_zip_file_count' => 30,
            'download_priority' => 25,
        ]);

        $user = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addDays(30),
        ]);

        $gateway = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Test Movie',
            'slug' => 'test-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt1234567',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'title' => '5.1 AC3 (640 kbps)',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'test.ac3',
            'file_path' => 'files/tt1234567/test.ac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $res = $this->actingAs($user)->postJson("/api/tracks/{$track->id}/download");

        $res->assertOk()
            ->assertJsonPath('is_direct', true)
            ->assertJsonStructure(['cdn_url', 'expires_at']);

        $url = (string) $res->json('cdn_url');
        $this->assertStringStartsWith('https://gw1.example.com/dl/v1.', $url);

        $token = Str::after($url, '/dl/');
        $decoded = app(GatewayTokenService::class)->verify($gateway, $token);
        $this->assertSame(2500000, $decoded['max_bps']);
        $this->assertSame(4, $decoded['max_conns']);
        $this->assertSame(25, $decoded['prio']);
        $this->assertSame($track->id, $decoded['track_id']);
    }

    public function test_telemetry_traffic_summary_and_admin_controls(): void
    {
        $admin = $this->createAdmin();
        $user = User::factory()->create(['role' => 'user']);
        $gateway = $this->createActiveGateway();

        Http::fake([
            'http://127.0.0.1:18080/internal/v1/*' => Http::response(['ok' => true, 'version' => '1.0.0', 'uptime_seconds' => 500], 200),
        ]);

        $telemetryPayload = [
            'active_downloads' => [
                [
                    'download_id' => 'dl-abc-123',
                    'uid' => $user->id,
                    'jti' => 'jti-123',
                    'kind' => 'track',
                    'file_name' => 'movie.ac3',
                    'client_ip' => '203.0.113.10',
                    'bytes_sent' => 1048576,
                    'total_bytes' => 5242880,
                    'current_bps' => 512000,
                    'max_bps' => 1024000,
                    'connections' => 2,
                    'duration_seconds' => 12,
                ],
            ],
            'events' => [
                [
                    'id' => 'evt-1',
                    'jti' => 'jti-1',
                    'uid' => $user->id,
                    'kind' => 'track',
                    'bytes_sent' => 2097152,
                    'duration_ms' => 2000,
                    'status' => 'completed',
                    'finished_at' => now()->toIso8601String(),
                ],
                [
                    'id' => 'evt-2',
                    'jti' => 'jti-2',
                    'uid' => $user->id,
                    'kind' => 'zip_stream',
                    'bytes_sent' => 1048576,
                    'duration_ms' => 1000,
                    'status' => 'error',
                    'finished_at' => now()->toIso8601String(),
                ],
            ],
        ];
        $rawBody = json_encode($telemetryPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = app(GatewaySignatureService::class)->buildHeaders(
            (string) $gateway->uuid,
            (string) $gateway->api_secret,
            'POST',
            '/api/gateway/v1/telemetry',
            $rawBody,
        );

        $this->call(
            'POST',
            '/api/gateway/v1/telemetry',
            [],
            [],
            [],
            $this->transformHeadersToServerVars(array_merge($headers, ['Content-Type' => 'application/json', 'Accept' => 'application/json'])),
            $rawBody,
        )->assertOk();

        $this->actingAs($admin)->getJson('/api/admin/traffic/summary')
            ->assertOk()
            ->assertJsonPath('daily.bytes_sent', 3145728)
            ->assertJsonPath('daily.downloads_count', 1)
            ->assertJsonPath('daily.zip_streams_count', 1)
            ->assertJsonPath('daily.errors_count', 1)
            ->assertJsonPath('live.active_downloads', 1);

        $this->actingAs($admin)->getJson('/api/admin/traffic/stats?period=daily')
            ->assertOk()
            ->assertJsonPath('data.0.bytes_sent', 3145728)
            ->assertJsonPath('data.0.downloads_count', 1)
            ->assertJsonPath('data.0.zip_streams_count', 1)
            ->assertJsonPath('data.0.errors_count', 1);

        $this->actingAs($admin)->getJson('/api/admin/traffic/downloads')
            ->assertOk()
            ->assertJsonPath('data.0.download_id', 'dl-abc-123');

        // Test connection endpoint
        $this->actingAs($admin)->postJson("/api/admin/gateways/{$gateway->id}/test")
            ->assertOk()
            ->assertJsonPath('ok', true);

        // Terminate active download
        $this->actingAs($admin)->postJson('/api/admin/traffic/downloads/dl-abc-123/terminate')
            ->assertOk()
            ->assertJsonPath('sent', true);

        $this->assertSame('terminated', GatewayActiveDownload::where('download_id', 'dl-abc-123')->value('status'));

        // Omitted status filter returns ALL statuses including terminated.
        $this->actingAs($admin)->getJson('/api/admin/traffic/downloads')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'terminated');

        // Speed override: >0 sets cap, 0 sets unlimited, null clears override.
        $this->actingAs($admin)->postJson("/api/admin/traffic/users/{$user->id}/speed-override", [
            'max_speed_kbps' => 1500,
        ])->assertOk();
        $this->assertSame(1500, $user->fresh()->vip_custom_limits['max_download_speed_kbps']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/internal/v1/users/{$user->id}/speed")
            && $req['max_bps'] === 1500000 && $req['unlimited'] === false && $req['clear'] === false);

        $this->actingAs($admin)->postJson("/api/admin/traffic/users/{$user->id}/speed-override", [
            'max_speed_kbps' => 0,
        ])->assertOk();
        $this->assertArrayHasKey('max_download_speed_kbps', $user->fresh()->vip_custom_limits);
        $this->assertNull($user->fresh()->vip_custom_limits['max_download_speed_kbps']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/internal/v1/users/{$user->id}/speed")
            && $req['max_bps'] === 0 && $req['unlimited'] === true && $req['clear'] === false);

        $this->actingAs($admin)->postJson("/api/admin/traffic/users/{$user->id}/speed-override", [
            'max_speed_kbps' => null,
        ])->assertOk();
        $this->assertNull($user->fresh()->vip_custom_limits);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/internal/v1/users/{$user->id}/speed")
            && $req['max_bps'] === 0 && $req['unlimited'] === false && $req['clear'] === true);

        // Rotate keys calls /internal/v1/secrets/rotate (not /internal/v1/config).
        $this->actingAs($admin)->postJson("/api/admin/gateways/{$gateway->id}/rotate-keys")
            ->assertOk()
            ->assertJsonPath('pushed', true);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/secrets/rotate')
            && ! empty($req['api_secret']) && ! empty($req['signing_secret']));

        // Alerts acknowledge
        $alert = GatewayAlert::create([
            'gateway_server_id' => $gateway->id,
            'type' => 'disk_high',
            'severity' => 'warning',
            'title' => 'Disk warning',
        ]);

        $this->actingAs($admin)->postJson("/api/admin/gateways/alerts/{$alert->id}/acknowledge")
            ->assertOk();

        $this->assertNotNull($alert->fresh()->acknowledged_at);

        // Upload token issuance
        $uploadTokenRes = $this->actingAs($admin)->postJson('/api/admin/gateways/upload-token', [
            'gateway_server_id' => $gateway->id,
            'path' => 'files/tt1234567/new.ac3',
            'name' => 'new.ac3',
            'max_size_bytes' => 104857600,
        ])->assertOk()
            ->assertJsonStructure(['url', 'chunk_url', 'complete_url', 'token', 'upload_id']);
        $this->assertStringContainsString('/up/v1.', (string) $uploadTokenRes->json('url'));
        $this->assertStringEndsWith('/chunk', (string) $uploadTokenRes->json('chunk_url'));
        $this->assertStringEndsWith('/complete', (string) $uploadTokenRes->json('complete_url'));
    }

    public function test_analysis_and_zip_callbacks_update_models(): void
    {
        $gateway = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Callback Movie',
            'slug' => 'callback-movie',
            'type' => 'series',
            'status' => 'published',
            'imdb_id' => 'tt7654321',
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'title' => 'Analiz bekleniyor',
            'codec' => '-',
            'channels' => '-',
            'bitrate' => 'Analiz bekleniyor',
            'sample_rate' => '-',
            'file_name' => 'temp.eac3',
            'file_path' => 'files/tt7654321/temp.eac3',
            'probe_status' => 'scanning',
        ]);

        Http::fake([
            'http://127.0.0.1:18080/internal/v1/files/rename' => Http::response(['ok' => true], 200),
        ]);

        $analysisPayload = [
            'track_id' => $track->id,
            'status' => 'done',
            'progress' => 100,
            'stage' => 'Tamamlandı',
            'metadata' => [
                'codec' => 'E-AC3 Atmos',
                'codec_raw' => 'eac3',
                'channels' => '7.1',
                'channel_count' => 8,
                'bitrate_bps' => 1536000,
                'bitrate_approximate' => false,
                'sample_rate_hz' => 48000,
                'duration_seconds' => 3665.2,
                'file_size_bytes' => 524288000,
                'full_scan_performed' => true,
                'is_atmos' => true,
            ],
        ];
        $rawAnalysis = json_encode($analysisPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $analysisHeaders = app(GatewaySignatureService::class)->buildHeaders(
            (string) $gateway->uuid,
            (string) $gateway->api_secret,
            'POST',
            '/api/gateway/v1/callbacks/analysis',
            $rawAnalysis,
        );

        $this->call(
            'POST',
            '/api/gateway/v1/callbacks/analysis',
            [],
            [],
            [],
            $this->transformHeadersToServerVars(array_merge($analysisHeaders, ['Content-Type' => 'application/json', 'Accept' => 'application/json'])),
            $rawAnalysis,
        )->assertOk();

        $track->refresh();
        $this->assertSame('done', $track->probe_status);
        $this->assertSame('E-AC3 Atmos', $track->codec);
        $this->assertSame('7.1', $track->channels);
        $this->assertSame('1536 kbps', $track->bitrate);
        $this->assertSame('48 kHz', $track->sample_rate);
        $this->assertSame('1s 1dk 5sn', $track->duration_text);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/files/rename')
            && $req['old_path'] === 'files/tt7654321/temp.eac3'
            && ! empty($req['new_path']));

        // Transfer initiate + PullResult callback with status=completed
        $admin = $this->createAdmin();
        $targetGateway = $this->createActiveGateway([
            'name' => 'EU-Edge-2',
            'base_url' => 'http://127.0.0.1:18081',
            'public_url' => 'https://gw2.example.com',
        ]);
        Http::fake([
            'http://127.0.0.1:18081/internal/v1/transfer/pull' => Http::response(['ok' => true], 202),
        ]);
        $this->actingAs($admin)->postJson('/api/admin/gateways/transfer', [
            'source_gateway_id' => $gateway->id,
            'target_gateway_id' => $targetGateway->id,
            'file_path' => $track->file_path,
            'track_id' => $track->id,
        ])->assertStatus(202);

        $capturedTransferId = null;
        Http::assertSent(function ($req) use (&$capturedTransferId, $track): bool {
            if (! str_ends_with($req->url(), '/internal/v1/transfer/pull')) {
                return false;
            }
            $capturedTransferId = $req['transfer_id'] ?? null;

            return ! empty($capturedTransferId)
                && ! empty($req['source_url'])
                && $req['dest_path'] === $track->file_path
                && ! empty($req['callback_url']);
        });

        $transferCallbackPayload = [
            'transfer_id' => $capturedTransferId,
            'status' => 'completed',
            'dest_path' => $track->file_path,
            'file_size_bytes' => 524288000,
            'sha256' => str_repeat('b', 64),
        ];
        $rawTransfer = json_encode($transferCallbackPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $transferHeaders = app(GatewaySignatureService::class)->buildHeaders(
            (string) $targetGateway->uuid,
            (string) $targetGateway->api_secret,
            'POST',
            '/api/gateway/v1/callbacks/transfer',
            $rawTransfer,
        );
        $this->call(
            'POST',
            '/api/gateway/v1/callbacks/transfer',
            [],
            [],
            [],
            $this->transformHeadersToServerVars(array_merge($transferHeaders, ['Content-Type' => 'application/json', 'Accept' => 'application/json'])),
            $rawTransfer,
        )->assertOk();

        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $targetGateway->id,
            'fileable_type' => AudioTrack::class,
            'fileable_id' => $track->id,
            'status' => 'ready',
            'sha256' => str_repeat('b', 64),
        ]);

        // ZIP callback
        $archive = SeasonArchive::create([
            'uuid' => (string) Str::uuid(),
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'imdb_id' => 'tt7654321',
            'season' => 1,
            'track_ids' => [$track->id],
            'archive_name' => 'callback-movie_S01_TR_Pack.zip',
            'destination_key' => 'compress/tt7654321/callback-movie_S01_TR_Pack.zip',
            'status' => 'processing',
            'progress' => 20,
            'stage' => 'ZIP hazırlanıyor',
        ]);

        $zipPayload = [
            'archive_uuid' => $archive->uuid,
            'status' => 'ready',
            'progress' => 100,
            'file_path' => 'compress/tt7654321/callback-movie_S01_TR_Pack.zip',
            'file_size_bytes' => 524288000,
            'sha256' => str_repeat('a', 64),
        ];
        $rawZip = json_encode($zipPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $zipHeaders = app(GatewaySignatureService::class)->buildHeaders(
            (string) $gateway->uuid,
            (string) $gateway->api_secret,
            'POST',
            '/api/gateway/v1/callbacks/zip',
            $rawZip,
        );

        $this->call(
            'POST',
            '/api/gateway/v1/callbacks/zip',
            [],
            [],
            [],
            $this->transformHeadersToServerVars(array_merge($zipHeaders, ['Content-Type' => 'application/json', 'Accept' => 'application/json'])),
            $rawZip,
        )->assertOk();

        $this->assertSame('ready', $archive->fresh()->status);
        $this->assertSame(100, $archive->fresh()->progress);
    }

    public function test_admin_can_save_vip_plan_download_policy_fields(): void
    {
        $admin = $this->createAdmin();

        $res = $this->actingAs($admin)->postJson('/api/admin/vip-plans', [
            'name' => 'Ultra Hız',
            'monthly_price' => 250,
            'yearly_price' => 2500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'max_download_speed_kbps' => 10000,
            'max_concurrent_downloads' => 5,
            'max_connections_per_download' => 8,
            'max_zip_size_mb' => 20480,
            'max_zip_file_count' => 100,
            'download_priority' => 50,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.max_download_speed_kbps', 10000)
            ->assertJsonPath('data.max_concurrent_downloads', 5)
            ->assertJsonPath('data.max_connections_per_download', 8)
            ->assertJsonPath('data.max_zip_size_mb', 20480)
            ->assertJsonPath('data.max_zip_file_count', 100)
            ->assertJsonPath('data.download_priority', 50);
    }

    public function test_track_presign_selects_gateway_direct_for_https_and_server_for_http_gateway(): void
    {
        $admin = $this->createAdmin();
        $media = MediaItem::create([
            'title' => 'Upload Test Movie',
            'slug' => 'upload-test-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt9991111',
        ]);

        // HTTPS Gateway -> gateway_direct with signed upload URL.
        $httpsGw = $this->createActiveGateway([
            'name' => 'HTTPS-GW',
            'public_url' => 'https://gw-upload.example.com',
            'base_url' => 'https://gw-upload.example.com',
            'ssl_enabled' => true,
        ]);

        $resDirect = $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/presign", [
            'file_name' => 'sample.ac3',
        ]);
        $resDirect->assertOk()
            ->assertJsonPath('mode', 'gateway_direct')
            ->assertJsonPath('gateway_server_id', $httpsGw->id)
            ->assertJsonPath('server_name', 'HTTPS-GW');
        $this->assertStringStartsWith('https://gw-upload.example.com/up/v1.', (string) $resDirect->json('upload_url'));

        // HTTP-only Gateway under HTTPS app -> server relay mode with gateway_server_id.
        $httpsGw->delete();
        config(['app.url' => 'https://yeni.example.com']);
        $httpGw = $this->createActiveGateway([
            'name' => 'HTTP-GW',
            'public_url' => 'http://5.222.104.218:8080',
            'base_url' => 'http://5.222.104.218:8080',
            'ssl_enabled' => false,
        ]);

        $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/presign", [
            'file_name' => 'sample.ac3',
        ])->assertOk()
            ->assertJsonPath('mode', 'server')
            ->assertJsonPath('gateway_server_id', $httpGw->id)
            ->assertJsonPath('server_name', 'HTTP-GW')
            ->assertJsonMissing(['upload_url']);
    }

    public function test_track_complete_with_gateway_creates_replica_and_dispatches_analysis(): void
    {
        Queue::fake();
        $admin = $this->createAdmin();
        $gateway = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Complete Test Movie',
            'slug' => 'complete-test-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt9992222',
        ]);

        $res = $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/complete", [
            'gateway_server_id' => $gateway->id,
            'path' => 'files/tt9992222/uploaded.ac3',
            'file_name' => 'uploaded.ac3',
            'file_size_bytes' => 1048576,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.gateway_server_id', $gateway->id);

        $trackId = (int) $res->json('data.id');
        $track = AudioTrack::findOrFail($trackId);

        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $gateway->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'file_path' => 'files/tt9992222/uploaded.ac3',
            'status' => GatewayFileReplica::STATUS_READY,
        ]);

        Queue::assertPushed(ScanAudioTrackMetadataJob::class, function ($job) use ($trackId) {
            return $job->audioTrackId === $trackId;
        });
    }

    public function test_track_chunk_finish_streams_to_gateway_and_submits_analysis(): void
    {
        Http::fake([
            'http://127.0.0.1:18080/up/*' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:18080/internal/v1/analysis/submit' => Http::response(['ok' => true], 202),
        ]);

        $admin = $this->createAdmin();
        $gateway = $this->createActiveGateway([
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'ssl_enabled' => false,
        ]);
        $media = MediaItem::create([
            'title' => 'Chunk Test Movie',
            'slug' => 'chunk-test-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt9993333',
        ]);

        $uploadId = 'test_chunk_'.Str::random(10);
        $chunkDir = storage_path('app/private/chunks');
        if (! is_dir($chunkDir)) {
            mkdir($chunkDir, 0755, true);
        }
        $partPath = "{$chunkDir}/{$uploadId}.part";
        file_put_contents($partPath, str_repeat('A', 2048));

        $res = $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/chunk/finish", [
            'upload_id' => $uploadId,
            'file_name' => 'chunked_track.ac3',
            'file_size_bytes' => 2048,
            'gateway_server_id' => $gateway->id,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.gateway_server_id', $gateway->id);

        $track = AudioTrack::findOrFail((int) $res->json('data.id'));

        $this->assertFileDoesNotExist($partPath);
        $this->assertSame('scanning', $track->probe_status);
        $this->assertSame('Gateway analiz kuyruğuna gönderildi', $track->probe_stage);

        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $gateway->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'status' => GatewayFileReplica::STATUS_READY,
        ]);

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_starts_with($request->url(), 'http://127.0.0.1:18080/up/v1.'));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'http://127.0.0.1:18080/internal/v1/analysis/submit');
    }

    public function test_admin_can_import_gateway_via_pairing_token_and_verify_status(): void
    {
        Http::fake([
            'https://gw-pair.example.com/internal/v1/status' => Http::response([
                'version' => '1.0.0',
                'uptime_seconds' => 42,
                'active_downloads' => 0,
                'active_connections' => 0,
                'metrics' => ['cpu_percent' => 12.5, 'memory_percent' => 28.0, 'disk_percent' => 15.0],
            ], 200),
        ]);

        $admin = $this->createAdmin();
        $uuid = (string) Str::uuid();
        $payload = [
            'v' => 1,
            'gid' => $uuid,
            'name' => 'Paired-Node-1',
            'base_url' => 'https://gw-pair.example.com',
            'public_url' => 'https://gw-pair.example.com',
            'api_secret' => bin2hex(random_bytes(32)),
            'signing_secret' => bin2hex(random_bytes(32)),
            'ssl' => true,
        ];
        $b64 = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $pairingToken = 'tsi_gw1.'.$b64;

        $res = $this->actingAs($admin)->postJson('/api/admin/gateways', [
            'pairing_token' => $pairingToken,
            'priority' => 5,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.uuid', $uuid)
            ->assertJsonPath('data.name', 'Paired-Node-1')
            ->assertJsonPath('data.status', GatewayServer::STATUS_ACTIVE)
            ->assertJsonPath('connection_test.ok', true);

        $gw = GatewayServer::where('uuid', $uuid)->firstOrFail();
        $this->assertSame($payload['api_secret'], $gw->api_secret);
        $this->assertSame($payload['signing_secret'], $gw->signing_secret);
        $this->assertNotNull($gw->last_heartbeat_at);

        // Duplicate pairing_token with same UUID is rejected cleanly.
        $this->actingAs($admin)->postJson('/api/admin/gateways', [
            'pairing_token' => $pairingToken,
        ])->assertStatus(422);
    }

    public function test_track_presign_falls_back_to_active_gateway_even_if_heartbeat_is_stale(): void
    {
        $admin = $this->createAdmin();
        $media = MediaItem::create([
            'title' => 'Stale Heartbeat Movie',
            'slug' => 'stale-heartbeat-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt9994444',
        ]);

        $gw = $this->createActiveGateway([
            'name' => 'Active-No-Heartbeat',
            'public_url' => 'https://atmos2.example.com',
            'base_url' => 'https://atmos2.example.com',
            'last_heartbeat_at' => now()->subMinutes(10),
        ]);

        $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/presign", [
            'file_name' => 'movie.eac3',
        ])->assertOk()
            ->assertJsonPath('mode', 'gateway_direct')
            ->assertJsonPath('gateway_server_id', $gw->id);
    }

    public function test_series_seasons_include_gateway_tracks_in_archive_track_ids(): void
    {
        $gw = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Gateway Series',
            'slug' => 'gateway-series',
            'type' => 'series',
            'status' => 'published',
            'imdb_id' => 'tt9995555',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 E-AC3 (640 kbps)',
            'codec' => 'E-AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 's01e01.eac3',
            'file_path' => 'files/tt9995555/s01e01.eac3',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $seasons = app(CatalogReadiness::class)->archiveSeasons($media->fresh('tracks'));
        $this->assertCount(1, $seasons);
        $this->assertSame([$track->id], $seasons[0]['archive_track_ids']);
    }

    public function test_gateway_track_delete_rename_fulfillment_and_stale_download_fallback(): void
    {
        Http::fake([
            'http://127.0.0.1:18080/internal/v1/files/rename' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:18080/internal/v1/files/delete' => Http::response(['ok' => true], 200),
        ]);

        $admin = $this->createAdmin();
        $gw = $this->createActiveGateway([
            'last_heartbeat_at' => now()->subMinutes(10),
        ]);
        $media = MediaItem::create([
            'title' => 'Gateway Lifecycle Movie',
            'slug' => 'gateway-lifecycle-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt9996666',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 AC3 (640 kbps)',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'fps' => '23.976 FPS',
            'file_name' => 'old_name.ac3',
            'file_path' => 'files/tt9996666/old_name.ac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        GatewayFileReplica::create([
            'gateway_server_id' => $gw->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'file_path' => $track->file_path,
            'status' => GatewayFileReplica::STATUS_READY,
        ]);

        // 1. Stale heartbeat fallback still selects active Gateway for downloads.
        $selected = app(GatewaySelectorService::class)->selectForModel($track);
        $this->assertNotNull($selected);
        $this->assertSame($gw->id, $selected['gateway']->id);

        // 2. AudioRequestFulfillment recognizes Gateway tracks.
        $this->assertTrue(app(AudioRequestFulfillment::class)->hasReadyTrack($media, 'any'));

        // 3. RenameTrackFilesJob renames on Gateway and updates replica path.
        (new RenameTrackFilesJob($track->id))->handle(
            app(AudioFileNamer::class),
            app(SiteSettingsService::class),
        );
        $track->refresh();
        $this->assertNotSame('files/tt9996666/old_name.ac3', $track->file_path);
        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $gw->id,
            'fileable_id' => $track->id,
            'file_path' => $track->file_path,
        ]);

        // 4. trackDestroy deletes from Gateway and cleans up replica.
        $this->actingAs($admin)->deleteJson("/api/admin/tracks/{$track->id}")->assertOk();
        $this->assertDatabaseMissing('audio_tracks', ['id' => $track->id]);
        $this->assertDatabaseMissing('gateway_file_replicas', ['fileable_id' => $track->id]);

        Http::assertSent(fn ($req) => $req->url() === 'http://127.0.0.1:18080/internal/v1/files/rename');
        Http::assertSent(fn ($req) => $req->url() === 'http://127.0.0.1:18080/internal/v1/files/delete');

        // 5. AudioProbeService recognizes 1x02 episode naming as S01E02.
        $hints = app(AudioProbeService::class)->parseFileNameHints('Breaking.Bad.1x02.BluRay.ac3');
        $this->assertSame(1, $hints['season_number']);
        $this->assertSame(2, $hints['episode_number']);
        $this->assertSame('S01E02', $hints['episode_code']);
    }

    public function test_season_zip_endpoint_returns_instant_gateway_zip_stream_url(): void
    {
        $admin = $this->createAdmin();
        $gw = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Stream Zip Series',
            'slug' => 'stream-zip-series',
            'type' => 'series',
            'status' => 'published',
            'imdb_id' => 'tt9997777',
        ]);

        $t1 = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 AC3 (640 kbps)',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'ep1.ac3',
            'file_path' => 'files/tt9997777/ep1.ac3',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);
        $t2 = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 AC3 (640 kbps)',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'ep2.ac3',
            'file_path' => 'files/tt9997777/ep2.ac3',
            'season_number' => 1,
            'episode_number' => 2,
            'episode_code' => 'S01E02',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        Http::fake([
            '127.0.0.1:18080/internal/v1/zip/ensure' => Http::sequence()
                ->push(['error' => 'busy'], 503)
                ->push(['error' => 'busy'], 503)
                ->push([
                    'ok' => true,
                    'file_path' => 'season-archives/stream-zip-series_S01_TR_Pack_abc123.zip',
                    'size_bytes' => 1048576,
                ], 200),
        ]);

        $res = $this->actingAs($admin)->postJson("/api/media/{$media->id}/seasons/1/zip", [
            'track_ids' => [$t1->id, $t2->id],
        ]);

        $res->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('stream', true)
            ->assertJsonPath('archive_name', 'stream-zip-series_S01_TR_Pack.zip');

        $url = (string) $res->json('download_url');
        $this->assertStringStartsWith('https://gw1.example.com/dl/v1.', $url);

        $decoded = app(GatewayTokenService::class)->verify($gw, Str::after($url, '/dl/'));
        $this->assertSame('zip_stream', $decoded['kind']);
        $this->assertSame('store', $decoded['zip_mode']);
        $this->assertCount(2, $decoded['zip_items']);
        $this->assertSame('files/tt9997777/ep1.ac3', $decoded['zip_items'][0]['path']);

        // Direct GET & HEAD (used by IDM right-click "Download with IDM") should redirect cleanly.
        $trackHead = $this->actingAs($admin)->head("/api/tracks/{$t1->id}/stream");
        $trackHead->assertRedirect();
        $this->assertStringStartsWith('https://gw1.example.com/dl/v1.', (string) $trackHead->headers->get('Location'));

        $trackGet = $this->actingAs($admin)->get("/api/tracks/{$t1->id}/stream");
        $trackGet->assertRedirect();
        $this->assertStringStartsWith('https://gw1.example.com/dl/v1.', (string) $trackGet->headers->get('Location'));

        $zipGet = $this->actingAs($admin)->get("/api/media/{$media->id}/seasons/1/zip");
        $zipGet->assertRedirect();
        $this->assertStringStartsWith('https://gw1.example.com/dl/v1.', (string) $zipGet->headers->get('Location'));

        // When /internal/v1/zip/ensure succeeds, Laravel issues a Range-capable zip_cached token for multi-connection IDM.
        $cachedRes = $this->actingAs($admin)->postJson("/api/media/{$media->id}/seasons/1/zip", [
            'track_ids' => [$t1->id, $t2->id],
        ]);
        $cachedRes->assertOk()->assertJsonPath('status', 'ready')->assertJsonPath('stream', true);
        $cachedUrl = (string) $cachedRes->json('download_url');
        $cachedDecoded = app(GatewayTokenService::class)->verify($gw, Str::after($cachedUrl, '/dl/'));
        $this->assertSame('zip_cached', $cachedDecoded['kind']);
        $this->assertSame('season-archives/stream-zip-series_S01_TR_Pack_abc123.zip', $cachedDecoded['path']);
    }

    public function test_media_destroy_queues_48h_delayed_gateway_deletion_and_cancels_if_readded(): void
    {
        $admin = $this->createAdmin();
        $gw = $this->createActiveGateway();

        $media1 = MediaItem::create([
            'title' => 'Delete Me',
            'slug' => 'delete-me',
            'type' => 'movie',
            'imdb_id' => 'tt1112223',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $media1->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 AC3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'delete-me.ac3',
            'file_path' => 'files/tt1112223/delete-me.ac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $media2 = MediaItem::create([
            'title' => 'Readd Me',
            'slug' => 'readd-me',
            'type' => 'movie',
            'imdb_id' => 'tt4445556',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $media2->id,
            'gateway_server_id' => $gw->id,
            'title' => '5.1 AC3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'readd-me.ac3',
            'file_path' => 'files/tt4445556/readd-me.ac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        Http::fake([
            '127.0.0.1:18080/internal/v1/files/delete' => Http::response(['ok' => true], 200),
        ]);

        $this->actingAs($admin)->deleteJson("/api/admin/media/{$media1->id}")->assertOk();
        $this->actingAs($admin)->deleteJson("/api/admin/media/{$media2->id}")->assertOk();

        $this->assertDatabaseHas('gateway_pending_deletions', [
            'file_path' => 'files/tt1112223/delete-me.ac3',
            'status' => 'pending',
        ]);

        // Before 48h: running command must not delete anything.
        $this->artisan('gateway:clean-pending-deletions')->assertSuccessful();
        Http::assertNothingSent();

        // Re-add media2 (same imdb_id) within 48h.
        MediaItem::create([
            'title' => 'Readd Me',
            'slug' => 'readd-me-v2',
            'type' => 'movie',
            'imdb_id' => 'tt4445556',
            'status' => 'published',
        ]);

        // Fast-forward delete_after past 48h.
        GatewayPendingDeletion::query()->update([
            'delete_after' => now()->subMinute(),
        ]);

        $this->artisan('gateway:clean-pending-deletions')->assertSuccessful();

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/files/delete')
            && $req['path'] === 'files/tt1112223/delete-me.ac3');
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/files/delete')
            && $req['path'] === 'files/tt4445556/readd-me.ac3');

        $this->assertDatabaseHas('gateway_pending_deletions', [
            'file_path' => 'files/tt1112223/delete-me.ac3',
            'status' => 'deleted',
        ]);
        $this->assertDatabaseHas('gateway_pending_deletions', [
            'file_path' => 'files/tt4445556/readd-me.ac3',
            'status' => 'cancelled',
        ]);
    }

    public function test_convert_job_dispatches_to_gateway_and_completes_via_callback(): void
    {
        $admin = $this->createAdmin();
        $gw = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Convert Test Movie',
            'slug' => 'convert-test-movie',
            'type' => 'movie',
            'status' => 'published',
            'imdb_id' => 'tt8889991',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gw->id,
            'title' => 'E-AC3 5.1',
            'codec' => 'E-AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'fps' => '23.976 FPS',
            'sample_rate' => '48 kHz',
            'file_name' => 'source.eac3',
            'file_path' => 'files/tt8889991/source.eac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $job = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'audio_track_id' => $track->id,
            'source_title' => 'Convert Test Movie',
            'source_file' => 'source.eac3',
            'target_codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '448 kbps',
            'sample_rate' => '48 kHz',
            'source_fps' => '23.976 FPS',
            'fps_sync' => '23.976 FPS',
            'delay_ms' => 0,
            'ffmpeg_command' => '',
            'estimated_size' => '—',
            'status' => 'queued',
            'queue_name' => 'admin_convert',
            'stage' => 'Kuyrukta bekleniyor...',
            'output_file' => 'converted_out.ac3',
        ]);

        Http::fake([
            '127.0.0.1:18080/internal/v1/convert/submit' => Http::response(['ok' => true, 'job_id' => $job->id], 202),
        ]);

        (new ConvertAudioTrackJob($job->id))->handle(
            app(AudioConversionRules::class),
            app(GatewaySelectorService::class),
            app(GatewayTokenService::class),
            app(GatewayClientService::class),
        );

        Http::assertSent(fn ($req) => $req->url() === 'http://127.0.0.1:18080/internal/v1/convert/submit'
            && $req['job_id'] === $job->id
            && $req['priority'] === 200
            && $req['source_path'] === 'files/tt8889991/source.eac3'
            && $req['output_path'] === 'convert/converted_out.ac3'
            && $req['ffmpeg_codec'] === 'ac3');

        $job->refresh();
        $this->assertSame('processing', $job->status);
        $this->assertSame($gw->id, $job->gateway_server_id);

        $progressPayload = [
            'job_id' => $job->id,
            'status' => 'processing',
            'progress' => 52,
            'stage' => 'Dönüştürülüyor...',
        ];
        $progressBody = json_encode($progressPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $progressHeaders = [];
        foreach ($this->signedHeaders($gw, 'POST', '/api/gateway/v1/callbacks/convert', $progressPayload) as $k => $v) {
            $progressHeaders['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->call(
            'POST',
            '/api/gateway/v1/callbacks/convert',
            [],
            [],
            [],
            array_merge(['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $progressHeaders),
            $progressBody,
        )->assertOk();

        $this->assertSame(52, $job->fresh()->progress);

        $donePayload = [
            'job_id' => $job->id,
            'status' => 'completed',
            'progress' => 100,
            'stage' => 'Tamamlandı',
            'output_path' => 'convert/converted_out.ac3',
            'output_size_bytes' => 5242880,
            'sha256' => str_repeat('b', 64),
            'ffmpeg_command' => 'ffmpeg -i source.eac3 converted_out.ac3',
        ];
        $doneBody = json_encode($donePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $doneHeaders = [];
        foreach ($this->signedHeaders($gw, 'POST', '/api/gateway/v1/callbacks/convert', $donePayload) as $k => $v) {
            $doneHeaders['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->call(
            'POST',
            '/api/gateway/v1/callbacks/convert',
            [],
            [],
            [],
            array_merge(['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $doneHeaders),
            $doneBody,
        )->assertOk();

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertSame(100, $job->progress);
        $this->assertSame('convert/converted_out.ac3', $job->output_path);
        $this->assertSame(5242880, $job->output_size_bytes);
        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $gw->id,
            'fileable_type' => $job->getMorphClass(),
            'fileable_id' => $job->id,
            'file_path' => 'convert/converted_out.ac3',
        ]);
    }

    public function test_convert_job_stop_calls_gateway_cancel(): void
    {
        $admin = $this->createAdmin();
        $gw = $this->createActiveGateway();

        $job = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'gateway_server_id' => $gw->id,
            'source_title' => 'Stop Test',
            'source_file' => 'src.eac3',
            'target_codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '448 kbps',
            'sample_rate' => '48 kHz',
            'source_fps' => '23.976 FPS',
            'fps_sync' => '23.976 FPS',
            'delay_ms' => 0,
            'ffmpeg_command' => '',
            'estimated_size' => '—',
            'status' => 'processing',
            'queue_name' => 'convert',
            'stage' => 'Gateway kuyruğunda...',
            'output_file' => 'stop.ac3',
        ]);

        Http::fake([
            "127.0.0.1:18080/internal/v1/convert/{$job->id}/cancel" => Http::response(['ok' => true, 'job_id' => $job->id], 200),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/jobs/{$job->id}/stop")
            ->assertOk();

        Http::assertSent(fn ($req) => $req->url() === "http://127.0.0.1:18080/internal/v1/convert/{$job->id}/cancel");
        $this->assertSame('failed', $job->fresh()->status);
    }
}
