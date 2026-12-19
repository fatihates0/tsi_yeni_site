<?php

namespace Tests\Feature;

use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\ExternalStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class MediaDiskScanTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_imports_audio_and_subtitles_once_and_queues_analysis(): void
    {
        Storage::fake('local');
        Queue::fake([ScanAudioTrackMetadataJob::class]);
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create(['title' => 'Test Series', 'slug' => 'test-series', 'type' => 'series', 'imdb_id' => 'tt1234567']);
        $server = StorageServer::create(['name' => 'Disk', 'driver' => 's3', 'host' => 'https://example.test', 'bucket' => 'media', 'is_active' => true]);
        $storage = $this->partialMock(ExternalStorageService::class);
        $storage->shouldReceive('filesUnder')->twice()->withArgs(fn (StorageServer $candidate, string $directory) => $candidate->id === $server->id && $directory === 'files/tt1234567')->andReturn([
            ['path' => 'files/tt1234567/Test.S01E01.Forced.srt', 'size' => 123],
            ['path' => 'files/tt1234567/Test.S01E01.ac3', 'size' => 456],
            ['path' => 'files/tt1234567/notes.txt', 'size' => 10],
        ]);
        $storage->shouldReceive('filesUnder')->twice()->withArgs(fn (StorageServer $candidate, string $directory) => $candidate->id === $server->id && $directory === 'compress/tt1234567')->andReturn([
            ['path' => 'compress/tt1234567/test-series_S01_TR_Pack.zip', 'size' => 789],
        ]);

        $url = "/api/admin/media/{$media->id}/scan-disk";
        $this->actingAs($admin)->postJson($url)->assertOk()->assertJsonPath('data.audio', 1)->assertJsonPath('data.subtitles', 1)->assertJsonPath('data.zips', 1)->assertJsonPath('data.skipped', 1);
        $track = AudioTrack::where('media_item_id', $media->id)->firstOrFail();
        $this->assertSame('files/tt1234567/Test.S01E01.ac3', $track->file_path);
        $this->assertSame('pending', $track->probe_status);
        $this->assertDatabaseHas('track_subtitles', ['audio_track_id' => $track->id, 'file_path' => 'files/tt1234567/Test.S01E01.Forced.srt', 'is_forced' => true]);
        $archive = SeasonArchive::where('media_item_id', $media->id)->firstOrFail();
        $this->assertSame(1, $archive->season);
        $this->assertSame('ready', $archive->status);
        $this->assertSame('compress/tt1234567/test-series_S01_TR_Pack.zip', $archive->file_path);
        $this->assertSame('compress/tt1234567/test-series_S01_TR_Pack.zip', $archive->destination_key);
        $this->assertSame([$track->id], $archive->track_ids);
        $this->assertTrue($archive->expires_at->isFuture());
        Queue::assertPushed(ScanAudioTrackMetadataJob::class, fn ($job) => $job->audioTrackId === $track->id && $job->fileSizeBytes === 456 && $job->preserveFilePath && $job->queue === 'analiz');

        $this->postJson($url)->assertOk()->assertJsonPath('data.audio', 0)->assertJsonPath('data.subtitles', 0)->assertJsonPath('data.zips', 0);
        $this->assertDatabaseCount('audio_tracks', 1);
        $this->assertDatabaseCount('track_subtitles', 1);
        $this->assertDatabaseCount('season_archives', 1);
        Queue::assertPushed(ScanAudioTrackMetadataJob::class, 1);
    }

    public function test_subtitles_without_audio_are_queued_for_the_matching_episode(): void
    {
        Storage::fake('local');
        $media = MediaItem::create(['title' => 'Series', 'slug' => 'series', 'type' => 'series', 'imdb_id' => 'tt1234567']);
        StorageServer::create(['name' => 'Disk', 'driver' => 's3', 'host' => 'https://example.test', 'bucket' => 'media', 'is_active' => true]);
        $storage = $this->partialMock(ExternalStorageService::class);
        $storage->shouldReceive('filesUnder')->once()->withArgs(fn (StorageServer $candidate, string $directory) => $directory === 'files/tt1234567')->andReturn([
            ['path' => 'files/tt1234567/Series.S02E03.srt', 'size' => 20],
            ['path' => 'files/tt1234567/Unknown.srt', 'size' => 20],
        ]);
        $storage->shouldReceive('filesUnder')->once()->withArgs(fn (StorageServer $candidate, string $directory) => $directory === 'compress/tt1234567')->andReturn([]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson("/api/admin/media/{$media->id}/scan-disk")
            ->assertOk()->assertJsonPath('data.subtitles', 1)->assertJsonPath('data.skipped', 1);

        $this->assertDatabaseHas('track_subtitles', ['media_item_id' => $media->id, 'audio_track_id' => null, 'season_number' => 2, 'episode_number' => 3]);
        $this->assertSame(1, TrackSubtitle::count());
    }

    public function test_scan_requires_admin_and_valid_imdb_id(): void
    {
        $media = MediaItem::create(['title' => 'Series', 'slug' => 'series', 'type' => 'series']);
        $url = "/api/admin/media/{$media->id}/scan-disk";

        $this->postJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson($url)->assertUnprocessable()
            ->assertJsonPath('message', 'Bu içerik için geçerli bir IMDb ID gerekli.');
        $this->assertDatabaseCount('audio_tracks', 0);
    }

    public function test_a_storage_failure_does_not_import_partial_inventory(): void
    {
        Storage::fake('local');
        $media = MediaItem::create(['title' => 'Series', 'slug' => 'series', 'type' => 'series', 'imdb_id' => 'tt1234567']);
        StorageServer::create(['name' => 'One', 'driver' => 's3', 'host' => 'https://one.test', 'bucket' => 'media', 'is_active' => true]);
        StorageServer::create(['name' => 'Two', 'driver' => 's3', 'host' => 'https://two.test', 'bucket' => 'media', 'is_active' => true]);
        $mock = $this->partialMock(ExternalStorageService::class);
        $mock->shouldReceive('filesUnder')->once()->ordered()->andReturn([['path' => 'files/tt1234567/Series.S01E01.ac3', 'size' => 10]]);
        $mock->shouldReceive('filesUnder')->once()->ordered()->andReturn([]);
        $mock->shouldReceive('filesUnder')->once()->ordered()->andThrow(new RuntimeException('Depolama klasörü listelenemedi.'));

        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson("/api/admin/media/{$media->id}/scan-disk")
            ->assertUnprocessable()->assertJsonPath('message', 'Depolama klasörü listelenemedi.');

        $this->assertDatabaseCount('audio_tracks', 0);
    }

    public function test_skips_invalid_zip_files_when_scanning_series_archives(): void
    {
        Storage::fake('local');
        $media = MediaItem::create(['title' => 'Series', 'slug' => 'series', 'type' => 'series', 'imdb_id' => 'tt1234567']);
        $server = StorageServer::create(['name' => 'Disk', 'driver' => 's3', 'host' => 'https://example.test', 'bucket' => 'media', 'is_active' => true]);
        $storage = $this->partialMock(ExternalStorageService::class);
        $storage->shouldReceive('filesUnder')->once()->withArgs(fn (StorageServer $candidate, string $directory) => $candidate->id === $server->id && $directory === 'files/tt1234567')->andReturn([]);
        $storage->shouldReceive('filesUnder')->once()->withArgs(fn (StorageServer $candidate, string $directory) => $candidate->id === $server->id && $directory === 'compress/tt1234567')->andReturn([
            ['path' => 'compress/tt1234567/no-season.zip', 'size' => 100],
            ['path' => 'compress/tt1234567/series_S02_TR_Pack.zip', 'size' => 200],
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson("/api/admin/media/{$media->id}/scan-disk")
            ->assertOk()
            ->assertJsonPath('data.zips', 1)
            ->assertJsonPath('data.skipped', 1);

        $this->assertDatabaseHas('season_archives', [
            'media_item_id' => $media->id,
            'season' => 2,
            'archive_name' => 'series_S02_TR_Pack.zip',
            'status' => 'ready',
        ]);
    }
}
