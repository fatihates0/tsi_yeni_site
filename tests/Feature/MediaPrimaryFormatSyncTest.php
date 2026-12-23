<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\GatewayClientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaPrimaryFormatSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_primary_format_syncs_from_best_audio_track_and_clears_on_delete(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $media = MediaItem::create([
            'slug' => 'sync-test',
            'type' => 'movie',
            'title' => 'Sync Test',
            'primary_format' => '- SUP',
            'fps' => '23.976 FPS',
            'file_size_text' => '33.8 MB',
            'status' => 'published',
        ]);

        // Adding a lower-quality AAC track overwrites stale '- SUP'.
        $aac = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '2.0 AAC',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '192 kbps',
            'fps' => '24.000 FPS',
            'file_size_text' => '120 MB',
            'file_name' => 'movie.aac',
            'probe_status' => 'done',
        ]);
        $media->syncPrimaryFormatFromTracks();
        $media->refresh();
        $this->assertSame('2.0 AAC', $media->primary_format);
        $this->assertSame('24.000 FPS', $media->fps);
        $this->assertSame('120 MB', $media->file_size_text);

        // Adding a pending higher-quality track does not overwrite with placeholder.
        $pending = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'movie.ec3',
            'codec' => 'EC3',
            'channels' => '-',
            'bitrate' => 'Analiz bekleniyor',
            'fps' => '23.976 FPS',
            'file_size_text' => '515.5 MB',
            'file_name' => 'movie.ec3',
            'probe_status' => 'pending',
        ]);
        $media->syncPrimaryFormatFromTracks();
        $media->refresh();
        $this->assertSame('2.0 AAC', $media->primary_format);

        // Once analysis finishes, primary_format upgrades to 5.1 E-AC3.
        $pending->update([
            'codec' => 'E-AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'probe_status' => 'done',
        ]);
        $media->syncPrimaryFormatFromTracks();
        $media->refresh();
        $this->assertSame('5.1 E-AC3', $media->primary_format);
        $this->assertSame('23.976 FPS', $media->fps);
        $this->assertSame('515.5 MB', $media->file_size_text);

        // Deleting the best track via admin endpoint falls back to 2.0 AAC.
        $this->deleteJson("/api/admin/tracks/{$pending->id}")->assertOk();
        $media->refresh();
        $this->assertSame('2.0 AAC', $media->primary_format);

        // Deleting the last track clears primary_format, fps, and file_size_text.
        $this->deleteJson("/api/admin/tracks/{$aac->id}")->assertOk();
        $media->refresh();
        $this->assertSame('', $media->primary_format);
        $this->assertSame('', $media->fps);
        $this->assertSame('', $media->file_size_text);
    }

    public function test_disk_scan_syncs_primary_format_even_when_no_new_files_are_found(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $media = MediaItem::create([
            'slug' => 'disk-scan-sync',
            'type' => 'movie',
            'title' => 'Disk Scan Sync',
            'imdb_id' => 'tt9999999',
            'primary_format' => '- SUP',
            'fps' => '23.976 FPS',
            'file_size_text' => '33.8 MB',
            'status' => 'published',
        ]);

        AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '5.1 E-AC3',
            'codec' => 'E-AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'fps' => '23.976 FPS',
            'file_size_text' => '515.5 MB',
            'file_name' => 'movie.ec3',
            'probe_status' => 'done',
        ]);

        $gateway = GatewayServer::create([
            'name' => 'GW Sync',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
            'last_heartbeat_at' => now(),
        ]);

        $gateways = $this->partialMock(GatewayClientService::class);
        $gateways->shouldReceive('listFiles')
            ->once()
            ->withArgs(fn (GatewayServer $candidate) => $candidate->id === $gateway->id)
            ->andReturn(['files' => []]);

        $this->postJson("/api/admin/media/{$media->id}/scan-disk")->assertOk();
        $media->refresh();
        $this->assertSame('5.1 E-AC3', $media->primary_format);
        $this->assertSame('23.976 FPS', $media->fps);
        $this->assertSame('515.5 MB', $media->file_size_text);
    }
}
