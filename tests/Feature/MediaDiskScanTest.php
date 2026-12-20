<?php

namespace Tests\Feature;

use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioTrack;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\User;
use App\Services\GatewayClientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MediaDiskScanTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_imports_audio_subtitles_and_zips_from_gateway_once_and_queues_analysis(): void
    {
        Queue::fake([ScanAudioTrackMetadataJob::class]);
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create(['title' => 'Test Series', 'slug' => 'test-series', 'type' => 'series', 'imdb_id' => 'tt1234567']);
        $gateway = GatewayServer::create([
            'name' => 'GW Disk',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
            'last_heartbeat_at' => now(),
        ]);

        $gateways = $this->partialMock(GatewayClientService::class);
        $gateways->shouldReceive('listFiles')->twice()->withArgs(fn (GatewayServer $candidate, string $prefix) => $candidate->id === $gateway->id && $prefix === 'files/tt1234567')->andReturn([
            'files' => [
                ['path' => 'files/tt1234567/Test.S01E01.Forced.srt', 'size' => 123],
                ['path' => 'files/tt1234567/Test.S01E01.ac3', 'size' => 456],
                ['path' => 'files/tt1234567/notes.txt', 'size' => 10],
            ],
        ]);
        $gateways->shouldReceive('listFiles')->twice()->withArgs(fn (GatewayServer $candidate, string $prefix) => $candidate->id === $gateway->id && $prefix === 'compress/tt1234567')->andReturn([
            'files' => [
                ['path' => 'compress/tt1234567/test-series_S01_TR_Pack.zip', 'size' => 789],
            ],
        ]);

        $url = "/api/admin/media/{$media->id}/scan-disk";
        $this->actingAs($admin)->postJson($url)->assertOk()
            ->assertJsonPath('data.audio', 1)
            ->assertJsonPath('data.subtitles', 1)
            ->assertJsonPath('data.zips', 1)
            ->assertJsonPath('data.skipped', 1);

        $track = AudioTrack::where('media_item_id', $media->id)->firstOrFail();
        $this->assertSame($gateway->id, $track->gateway_server_id);
        $this->assertSame('files/tt1234567/Test.S01E01.ac3', $track->file_path);
        $this->assertSame('pending', $track->probe_status);
        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $gateway->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'file_path' => 'files/tt1234567/Test.S01E01.ac3',
            'status' => GatewayFileReplica::STATUS_READY,
        ]);
        $this->assertDatabaseHas('track_subtitles', [
            'audio_track_id' => $track->id,
            'gateway_server_id' => $gateway->id,
            'file_path' => 'files/tt1234567/Test.S01E01.Forced.srt',
            'is_forced' => true,
        ]);
        $archive = SeasonArchive::where('media_item_id', $media->id)->firstOrFail();
        $this->assertSame(1, $archive->season);
        $this->assertSame($gateway->id, $archive->gateway_server_id);
        $this->assertSame('ready', $archive->status);
        $this->assertSame('compress/tt1234567/test-series_S01_TR_Pack.zip', $archive->file_path);
        $this->assertSame([$track->id], $archive->track_ids);
        Queue::assertPushed(ScanAudioTrackMetadataJob::class, fn ($job) => $job->audioTrackId === $track->id && $job->fileSizeBytes === 456 && $job->preserveFilePath && $job->queue === 'analiz');

        $this->postJson($url)->assertOk()
            ->assertJsonPath('data.audio', 0)
            ->assertJsonPath('data.subtitles', 0)
            ->assertJsonPath('data.zips', 0);
        $this->assertDatabaseCount('audio_tracks', 1);
        $this->assertDatabaseCount('track_subtitles', 1);
        $this->assertDatabaseCount('season_archives', 1);
        Queue::assertPushed(ScanAudioTrackMetadataJob::class, 1);
    }
}
