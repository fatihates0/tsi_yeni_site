<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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

    public function test_admin_media_index_filters_by_probe_status_and_returns_failed_counts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $okMedia = MediaItem::create([
            'slug' => 'ok-movie',
            'type' => 'movie',
            'title' => 'OK Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $okMedia->id,
            'title' => 'OK Track',
            'file_name' => 'ok.ac3',
            'probe_status' => 'done',
        ]);

        $failedMedia = MediaItem::create([
            'slug' => 'failed-movie',
            'type' => 'movie',
            'title' => 'Failed Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $failedMedia->id,
            'title' => 'Failed Track 1',
            'file_name' => 'failed1.ac3',
            'probe_status' => 'failed',
            'probe_stage' => 'Gateway hatası: dosya bulunamadı',
        ]);
        AudioTrack::create([
            'media_item_id' => $failedMedia->id,
            'title' => 'Failed Track 2',
            'file_name' => 'failed2.ac3',
            'probe_status' => 'failed',
            'probe_stage' => 'ffprobe timeout',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/media?include_tracks=0&probe_status=failed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('failed_media_count', 1)
            ->assertJsonPath('data.0.id', $failedMedia->id)
            ->assertJsonPath('data.0.failed_tracks_count', 2);
    }

    public function test_admin_jobs_returns_probe_queue_name_and_started_at_and_allows_cancel(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create([
            'slug' => 'thd-movie',
            'type' => 'movie',
            'title' => 'THD Movie',
            'status' => 'published',
        ]);
        $gateway = GatewayServer::create([
            'name' => 'GW-1',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'title' => 'TrueHD',
            'file_name' => 'movie.thd',
            'file_path' => 'files/tt1/movie.thd',
            'probe_status' => 'scanning',
            'probe_progress' => 25,
            'probe_stage' => 'Tam paket taraması',
        ]);
        GatewayFileReplica::create([
            'gateway_server_id' => $gateway->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'file_path' => 'files/tt1/movie.thd',
            'file_size_bytes' => 2 * 1024 * 1024 * 1024,
            'status' => GatewayFileReplica::STATUS_READY,
        ]);
        Cache::put("track_probe_started_at:{$track->id}", '2026-12-24T12:00:00+03:00', 3600);

        $this->actingAs($admin)
            ->getJson('/api/admin/jobs')
            ->assertOk()
            ->assertJsonPath('probes.0.id', $track->id)
            ->assertJsonPath('probes.0.queue_name', 'buyuk_analiz')
            ->assertJsonPath('probes.0.probe_started_at', '2026-12-24T12:00:00+03:00');

        $this->actingAs($admin)
            ->postJson("/api/admin/tracks/{$track->id}/cancel-analysis")
            ->assertOk()
            ->assertJsonPath('data.probe_status', 'cancelled');

        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\ScanAudioTrackMetadataJob::class]);

        $this->actingAs($admin)
            ->postJson('/api/admin/tracks/bulk-retry-analysis', ['ids' => [$track->id]])
            ->assertStatus(202)
            ->assertJsonPath('queued_count', 1);

        \Illuminate\Support\Facades\Queue::assertPushedOn('buyuk_analiz', \App\Jobs\ScanAudioTrackMetadataJob::class);
    }

    public function test_admin_media_index_filters_unanalyzed_contents(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $doneMedia = MediaItem::create([
            'slug' => 'done-movie',
            'type' => 'movie',
            'title' => 'Done Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $doneMedia->id,
            'title' => '5.1 AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'done.ac3',
            'probe_status' => 'done',
        ]);

        $unanalyzedMedia = MediaItem::create([
            'slug' => 'unanalyzed-movie',
            'type' => 'movie',
            'title' => 'Unanalyzed Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $unanalyzedMedia->id,
            'title' => 'Raw MLP',
            'channels' => '-',
            'bitrate' => 'Analiz bekleniyor',
            'file_name' => 'raw.mlp',
            'probe_status' => 'cancelled',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/media?include_tracks=0&probe_status=unanalyzed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('unanalyzed_media_count', 1)
            ->assertJsonPath('data.0.id', $unanalyzedMedia->id)
            ->assertJsonPath('data.0.unanalyzed_tracks_count', 1);
    }

    public function test_admin_media_and_tracks_record_and_return_uploader_info(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Fatih Admin']);
        $this->actingAs($admin);

        $media = MediaItem::create([
            'slug' => 'uploader-test-movie',
            'type' => 'movie',
            'title' => 'Uploader Test Movie',
            'status' => 'published',
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '5.1 AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'uploader.ac3',
            'probe_status' => 'done',
        ]);

        $this->assertSame($admin->id, $media->created_by);
        $this->assertSame($admin->id, $track->uploaded_by);

        $this->getJson('/api/admin/media?include_tracks=1')
            ->assertOk()
            ->assertJsonPath('data.0.creator.name', 'Fatih Admin')
            ->assertJsonPath('data.0.tracks.0.uploader.name', 'Fatih Admin');

        $this->getJson("/api/admin/media/{$media->id}")
            ->assertOk()
            ->assertJsonPath('data.creator.name', 'Fatih Admin')
            ->assertJsonPath('data.tracks.0.uploader.name', 'Fatih Admin');
    }

    public function test_admin_media_index_supports_audio_specific_filters_and_filter_options(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $gateway = GatewayServer::create([
            'name' => 'EU-1',
            'base_url' => 'https://eu1.example.com',
            'status' => 'online',
        ]);

        $matchMedia = MediaItem::create([
            'slug' => 'match-movie',
            'type' => 'movie',
            'title' => 'Match Movie',
            'status' => 'published',
        ]);
        AudioTrack::create([
            'media_item_id' => $matchMedia->id,
            'title' => 'Match Track',
            'codec' => 'E-AC3 Atmos',
            'channels' => '5.1',
            'bitrate' => '768 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'audio_source' => 'Netflix',
            'source_release' => 'WEB-DL',
            'rip_group' => 'BigDVD',
            'download_delay_days' => 5,
            'gateway_server_id' => $gateway->id,
            'file_name' => 'match.eac3',
            'probe_status' => 'done',
        ]);

        $otherMedia = MediaItem::create([
            'slug' => 'other-series',
            'type' => 'series',
            'title' => 'Other Series',
            'status' => 'draft',
        ]);
        AudioTrack::create([
            'media_item_id' => $otherMedia->id,
            'title' => 'Other Track',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '192 kbps',
            'sample_rate' => '44.1 kHz',
            'fps' => '25 FPS',
            'audio_source' => 'BluRay',
            'source_release' => 'BluRay',
            'rip_group' => 'OtherGrp',
            'download_delay_days' => 0,
            'file_name' => 'other.aac',
            'probe_status' => 'done',
        ]);

        $emptyMedia = MediaItem::create([
            'slug' => 'empty-movie',
            'type' => 'movie',
            'title' => 'Empty Movie',
            'status' => 'coming_soon',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/media?audio_codec=E-AC3+Atmos&channels=5.1&fps=23.976+FPS&audio_source=Netflix&source_release=WEB-DL&sample_rate=48+kHz&rip_group=BigDVD&delay_status=delayed&gateway_server_id='.$gateway->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $matchMedia->id);

        $this->actingAs($admin)
            ->getJson('/api/admin/media?has_tracks=without')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $emptyMedia->id);

        $this->actingAs($admin)
            ->getJson('/api/admin/media/filter-options')
            ->assertOk()
            ->assertJsonFragment(['5.1'])
            ->assertJsonFragment(['48 kHz'])
            ->assertJsonFragment(['BigDVD'])
            ->assertJsonFragment(['name' => 'EU-1']);
    }
}
