<?php

namespace Tests\Feature;

use App\Jobs\BuildSeasonArchive;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\User;
use App\Services\ExternalStorageService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminSeasonArchiveCancelTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_view_or_cancel_media_season_archives(): void
    {
        $media = $this->createMedia();
        $archive = SeasonArchive::factory()->create(['media_item_id' => $media->id]);
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user)
            ->getJson("/api/admin/media/{$media->id}/season-archives")
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson("/api/admin/season-archives/{$archive->uuid}/cancel")
            ->assertForbidden();
    }

    public function test_admin_can_view_active_and_stuck_season_archives_for_media_item(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $media = $this->createMedia();
        $server = StorageServer::create([
            'name' => 'Archive S3',
            'driver' => 's3',
            'host' => 'https://objects.example.test',
            'bucket' => 'media',
        ]);

        $queued = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'season' => 1,
            'status' => 'queued',
            'progress' => 0,
            'stage' => 'Kuyrukta bekliyor',
        ]);
        $processing = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'storage_server_id' => $server->id,
            'season' => 2,
            'status' => 'processing',
            'progress' => 78,
            'stage' => 'Depolama sunucusuna aktarılıyor',
        ]);
        $stuck = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'season' => 3,
            'status' => 'processing',
            'progress' => 30,
            'stage' => 'Ses dosyaları hazırlanıyor',
        ]);
        SeasonArchive::whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(45)]);

        $ready = SeasonArchive::factory()->ready()->create([
            'media_item_id' => $media->id,
            'season' => 4,
        ]);

        $response = $this->actingAs($admin)
            ->getJson("/api/admin/media/{$media->id}/season-archives")
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $items = collect($response->json('data'))->keyBy('uuid');
        $this->assertFalse($items[$queued->uuid]['is_stuck']);
        $this->assertFalse($items[$processing->uuid]['is_stuck']);
        $this->assertSame('Archive S3', $items[$processing->uuid]['storage_server']['name']);
        $this->assertTrue($items[$stuck->uuid]['is_stuck']);
        $this->assertFalse($items[$ready->uuid]['is_stuck']);
        $this->assertSame("/api/admin/season-archives/{$ready->uuid}/download", $items[$ready->uuid]['download_url']);

        $this->getJson('/api/admin/media')
            ->assertOk()
            ->assertJsonCount(1, 'data.0.season_archives')
            ->assertJsonCount(3, 'data.0.active_season_archives');
    }

    public function test_admin_can_cancel_queued_season_archive_and_delete_pending_queue_job(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $requester = User::factory()->create();
        $media = $this->createMedia();
        $archive = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'status' => 'queued',
            'destination_key' => 'compress/tt1234567/dizi_S01_TR_Pack.zip',
        ]);
        $archive->requesters()->attach($requester->id);

        DB::table('jobs')->insert([
            'queue' => BuildSeasonArchive::QUEUE,
            'payload' => json_encode(['displayName' => BuildSeasonArchive::class, 'data' => ['uuid' => $archive->uuid]]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/season-archives/{$archive->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.progress', 0)
            ->assertJsonPath('data.stage', 'İptal edildi');

        $this->assertTrue((bool) Cache::get(BuildSeasonArchive::cancelCacheKey($archive->uuid)));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('season_archive_user', 0);

        (new BuildSeasonArchive($archive->uuid))->handle(app(ExternalStorageService::class));
        $this->assertSame('cancelled', $archive->fresh()->status);
    }

    public function test_admin_can_cancel_processing_season_archive_and_cleanup_local_and_remote_files(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $media = $this->createMedia();
        $server = StorageServer::create([
            'name' => 'Archive S3',
            'driver' => 's3',
            'host' => 'https://objects.example.test',
            'bucket' => 'media',
            'base_path' => 'archive-root',
        ]);
        $archive = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'storage_server_id' => $server->id,
            'status' => 'processing',
            'progress' => 82,
            'stage' => 'Depolama sunucusuna aktarılıyor',
            'destination_key' => 'compress/tt1234567/dizi_S01_TR_Pack.zip',
            'file_path' => 'archive-root/compress/tt1234567/dizi_S01_TR_Pack.zip',
        ]);

        Storage::disk('local')->put("season-archives/{$archive->uuid}.zip.part", 'partial zip');

        $storage = $this->mock(ExternalStorageService::class);
        $storage->shouldReceive('delete')
            ->once()
            ->withArgs(fn (StorageServer $target, string $path): bool => $target->is($server)
                && $path === 'archive-root/compress/tt1234567/dizi_S01_TR_Pack.zip');

        $this->actingAs($admin)
            ->postJson("/api/admin/season-archives/{$archive->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.progress', 0);

        Storage::disk('local')->assertMissing("season-archives/{$archive->uuid}.zip.part");
        $this->assertNull($archive->fresh()->file_path);
    }

    public function test_running_build_season_archive_aborts_and_cleans_up_when_cancelled_mid_upload(): void
    {
        Storage::fake('local');
        Notification::fake();

        $user = User::factory()->create();
        $media = $this->createMedia();
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '1. Bölüm',
            'file_name' => 'ep1.mka',
            'file_path' => 'audio/ep1.mka',
            'season_number' => 1,
            'probe_status' => 'done',
        ]);
        Storage::disk('local')->put('audio/ep1.mka', 'audio-bytes');

        $server = StorageServer::create([
            'name' => 'Archive S3',
            'driver' => 's3',
            'host' => 'https://objects.example.test',
            'bucket' => 'media',
        ]);
        $archive = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'storage_server_id' => $server->id,
            'track_ids' => [$track->id],
            'status' => 'queued',
            'destination_key' => 'compress/tt1234567/dizi_S01_TR_Pack.zip',
        ]);
        $archive->requesters()->attach($user->id);

        $storage = $this->mock(ExternalStorageService::class);
        $storage->shouldReceive('storedPath')
            ->once()
            ->andReturn('compress/tt1234567/dizi_S01_TR_Pack.zip');
        $storage->shouldReceive('upload')
            ->once()
            ->andReturnUsing(function (StorageServer $target, string $localPath, string $remoteKey, ?string $mime, ?Closure $onProgress, ?Closure $shouldCancel) use ($archive): array {
                Cache::put(BuildSeasonArchive::cancelCacheKey($archive->uuid), true, now()->addHours(2));
                $archive->update(['status' => 'cancelled', 'progress' => 0, 'stage' => 'İptal edildi', 'file_path' => null]);
                $this->assertNotNull($shouldCancel);
                $this->assertTrue($shouldCancel());

                throw new \RuntimeException('Aborted by callback');
            });
        $storage->shouldReceive('delete')
            ->once()
            ->withArgs(fn (StorageServer $target, string $path): bool => $target->is($server)
                && $path === 'compress/tt1234567/dizi_S01_TR_Pack.zip');

        (new BuildSeasonArchive($archive->uuid))->handle($storage);

        $this->assertSame('cancelled', $archive->fresh()->status);
        Storage::disk('local')->assertMissing("season-archives/{$archive->uuid}.zip.part");
        Notification::assertNothingSent();
    }

    public function test_cannot_cancel_ready_or_already_cancelled_season_archive(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $media = $this->createMedia();

        $ready = SeasonArchive::factory()->ready()->create(['media_item_id' => $media->id]);
        $cancelled = SeasonArchive::factory()->create([
            'media_item_id' => $media->id,
            'status' => 'cancelled',
            'stage' => 'İptal edildi',
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/season-archives/{$ready->uuid}/cancel")
            ->assertStatus(422);

        $this->postJson("/api/admin/season-archives/{$cancelled->uuid}/cancel")
            ->assertStatus(422);
    }

    public function test_cancelled_season_can_be_re_zipped_cleanly(): void
    {
        Storage::fake('local');
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'admin']);
        $media = $this->createMedia([
            'imdb_id' => 'tt7654321',
            'slug' => 'yeniden-dizi',
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '1. Bölüm',
            'file_name' => 'ep1.mka',
            'file_path' => 'audio/ep1.mka',
            'season_number' => 1,
            'probe_status' => 'done',
        ]);
        Storage::disk('local')->put('audio/ep1.mka', 'audio-bytes');

        $first = $this->actingAs($user)
            ->postJson("/api/media/{$media->id}/seasons/1/zip", ['track_ids' => [$track->id]])
            ->assertAccepted();
        $job = Queue::pushed(BuildSeasonArchive::class)->sole();

        $this->actingAs($admin)
            ->postJson("/api/admin/season-archives/{$job->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->actingAs($user)
            ->postJson("/api/media/{$media->id}/seasons/1/zip", ['track_ids' => [$track->id]])
            ->assertAccepted()
            ->assertJsonPath('status', 'queued');

        $this->assertNull(Cache::get(BuildSeasonArchive::cancelCacheKey($job->uuid)));

        (new BuildSeasonArchive($job->uuid))->handle(app(ExternalStorageService::class));

        $archive = SeasonArchive::where('uuid', $job->uuid)->firstOrFail();
        $this->assertSame('ready', $archive->status);
        $this->assertSame(100, $archive->progress);
        Storage::disk('local')->assertExists($archive->file_path);
        $this->assertSame($first->json('status_url'), $archive->clientStatus()['status_url']);
    }

    /** @param array<string, mixed> $attributes */
    private function createMedia(array $attributes = []): MediaItem
    {
        return MediaItem::create(array_merge([
            'title' => 'Test Dizisi',
            'slug' => 'test-dizisi',
            'imdb_id' => 'tt1234567',
            'type' => 'series',
            'status' => 'published',
        ], $attributes));
    }
}
