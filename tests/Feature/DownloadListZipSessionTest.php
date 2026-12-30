<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\MediaDownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DownloadListZipSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_zip_stream_uses_short_session_id_instead_of_inline_items_when_gateway_supports_it(): void
    {
        Http::fake([
            'https://vip.example.test/internal/v1/zip/stream-session' => Http::response([
                'ok' => true,
                'session_id' => '0123456789abcdef0123456789abcdef',
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'admin']);
        $gateway = GatewayServer::create([
            'name' => 'VIP Node',
            'base_url' => 'https://vip.example.test',
            'public_url' => 'https://vip.example.test',
            'api_secret' => 'test-api-secret-0123456789abcdef0123456789abcdef',
            'signing_secret' => 'test-signing-secret-0123456789abcdef0123456789ab',
            'status' => GatewayServer::STATUS_ACTIVE,
            'ssl_enabled' => true,
            'last_heartbeat_at' => now(),
        ]);

        $media = MediaItem::create([
            'title' => 'Big Series',
            'slug' => 'big-series-2026',
            'type' => 'series',
            'release_year' => '2026',
            'status' => 'published',
        ]);

        $tracks = collect();
        for ($i = 1; $i <= 40; $i++) {
            $track = AudioTrack::create([
                'media_item_id' => $media->id,
                'title' => "Episode {$i}",
                'season_number' => 1,
                'episode_number' => $i,
                'file_name' => "Big.Series.S01E{$i}.224Kbps.23Fps.2Ch.E-AC3.TR.Audio.TSI.eac3",
                'file_path' => "files/tt999/Big.Series.S01E{$i}.eac3",
                'gateway_server_id' => $gateway->id,
                'probe_status' => 'done',
            ]);
            GatewayFileReplica::create([
                'gateway_server_id' => $gateway->id,
                'fileable_type' => $track->getMorphClass(),
                'fileable_id' => $track->id,
                'file_path' => $track->file_path,
                'status' => GatewayFileReplica::STATUS_READY,
            ]);
            $tracks->push($track);
        }

        $issued = app(MediaDownloadService::class)->issueBulkZipStreamGatewayDownload(
            $user,
            $tracks,
            collect(),
            'TSI_Indirme_Listesi_Test.zip',
            '127.0.0.1',
        );

        $this->assertNotNull($issued);
        $this->assertLessThan(600, strlen($issued['url']));

        $parts = explode('.', $issued['token']);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

        $this->assertSame('0123456789abcdef0123456789abcdef', $payload['zip_session_id'] ?? null);
        $this->assertArrayNotHasKey('zip_items', $payload);
    }

    public function test_zip_stream_falls_back_to_inline_items_if_gateway_does_not_support_sessions(): void
    {
        Http::fake([
            'https://vip.example.test/internal/v1/zip/stream-session' => Http::response(['error' => 'not found'], 404),
        ]);

        $user = User::factory()->create(['role' => 'admin']);
        $gateway = GatewayServer::create([
            'name' => 'Legacy Node',
            'base_url' => 'https://vip.example.test',
            'public_url' => 'https://vip.example.test',
            'api_secret' => 'test-api-secret-0123456789abcdef0123456789abcdef',
            'signing_secret' => 'test-signing-secret-0123456789abcdef0123456789ab',
            'status' => GatewayServer::STATUS_ACTIVE,
            'ssl_enabled' => true,
            'last_heartbeat_at' => now(),
        ]);

        $media = MediaItem::create([
            'title' => 'Test Movie',
            'slug' => 'test-movie-2026',
            'type' => 'movie',
            'release_year' => '2026',
            'status' => 'published',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Turkish Audio',
            'file_name' => 'Test.Movie.2026.eac3',
            'file_path' => 'files/tt123/Test.Movie.2026.eac3',
            'gateway_server_id' => $gateway->id,
            'probe_status' => 'done',
        ]);
        GatewayFileReplica::create([
            'gateway_server_id' => $gateway->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'file_path' => $track->file_path,
            'status' => GatewayFileReplica::STATUS_READY,
        ]);

        $issued = app(MediaDownloadService::class)->issueBulkZipStreamGatewayDownload(
            $user,
            collect([$track]),
            collect(),
            'Test.zip',
            '127.0.0.1',
        );

        $this->assertNotNull($issued);
        $parts = explode('.', $issued['token']);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

        $this->assertArrayNotHasKey('zip_session_id', $payload);
        $this->assertCount(1, $payload['zip_items'] ?? []);
    }
}
