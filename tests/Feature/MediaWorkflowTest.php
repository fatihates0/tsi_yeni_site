<?php

namespace Tests\Feature;

use App\Jobs\BuildSeasonArchive;
use App\Jobs\ConvertAudioTrackJob;
use App\Models\AudioRequest;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\ExternalStorageService;
use App\Services\VipAccessService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class MediaWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_audio_does_not_consume_quota_and_a_ready_download_counts_once(): void
    {
        Storage::fake('local');
        $user = $this->createUserWithActivePlan(['vip_custom_limits' => ['daily_download_limit' => 1]]);
        $track = $this->createTrack();
        $url = "/api/tracks/{$track->id}";

        $this->getJson($url.'/stream')->assertUnauthorized();
        $this->actingAs($user)->getJson($url.'/stream')->assertNotFound();
        $this->assertDatabaseCount('download_logs', 0);

        Storage::disk('local')->put($track->file_path, 'audio');
        $this->postJson($url.'/download')->assertOk()->assertJsonPath('cdn_url', $url.'/stream');
        $this->assertDatabaseCount('download_logs', 0);
        $this->get($url.'/stream')->assertDownload($track->file_name);
        $this->assertDatabaseCount('download_logs', 1);
        $this->getJson($url.'/stream')->assertForbidden();
    }

    public function test_pending_conversions_reserve_quota_and_a_failed_conversion_releases_it(): void
    {
        Queue::fake();
        $user = $this->createUserWithActivePlan(['vip_custom_limits' => ['daily_convert_limit' => 1]]);
        $track = $this->createTrack();
        $session = $this->actingAs($user)->postJson('/api/converter/session', ['audio_track_id' => $track->id])->assertCreated();
        $parameters = [
            'session_uuid' => $session->json('uuid'),
            'target_codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => 448,
            'sample_rate_hz' => 48000,
            'fps_sync' => '23.976',
            'delay_ms' => 0,
        ];

        $queued = $this->postJson('/api/converter', $parameters)->assertCreated();
        $job = ConversionJob::where('uuid', $queued->json('data.uuid'))->firstOrFail();
        $this->postJson('/api/converter', $parameters)->assertForbidden();
        Queue::assertPushed(ConvertAudioTrackJob::class, 1);
        $vip = app(VipAccessService::class);

        $this->assertSame(0, $vip->getUsageSnapshot($user)['convert']['daily']['remaining']);
        $this->assertSame(0, $vip->getUsageSnapshot($user)['convert']['daily']['used']);
        (new ConvertAudioTrackJob($job->id))->failed(null);
        $this->assertSame(1, $vip->getUsageSnapshot($user)['convert']['daily']['remaining']);
        $this->postJson('/api/converter', $parameters)->assertCreated();
    }

    public function test_fulfilled_high_bitrate_request_waits_for_a_matching_ready_track(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        $track = $this->createTrack();
        $request = AudioRequest::create([
            'user_id' => $user->id,
            'media_item_id' => $track->media_item_id,
            'imdb_id' => $track->mediaItem->imdb_id,
            'request_kind' => 'high_bitrate',
            'status' => 'pending',
        ]);

        $this->actingAs($admin)->postJson("/api/admin/audio-requests/{$request->id}/fulfill")
            ->assertOk()->assertJsonPath('data.status', 'in_progress');

        Storage::disk('local')->put($track->file_path, 'audio');
        $track->update(['bitrate' => '640 kbps']);
        $this->assertSame('in_progress', $request->fresh()->status);
        $track->update(['bitrate' => '1024 kbps']);
        $this->assertSame('completed', $request->fresh()->status);
        $notification = $this->actingAs($user)->getJson('/api/notifications')
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.data.url', '/series/test-yapimi')
            ->json('data.0.id');
        $this->actingAs($admin)->postJson("/api/notifications/{$notification}/read")->assertNotFound();
        $this->actingAs($user)->postJson("/api/notifications/{$notification}/read")->assertOk();
        $this->getJson('/api/notifications')->assertJsonPath('unread_count', 0);
    }

    public function test_season_archive_uses_one_storage_path_and_grants_access_only_to_requesters(): void
    {
        Storage::fake('local');
        Queue::fake();
        $plan = $this->createUnlimitedActivePlan();
        $user = $this->createUserWithActivePlan([], $plan);
        $otherUser = $this->createUserWithActivePlan([], $plan);
        $outsider = $this->createUserWithActivePlan([], $plan);
        $server = StorageServer::create(['name' => 'ZIP', 'driver' => 's3', 'host' => 'https://objects.example.test', 'bucket' => 'media']);
        $track = $this->createTrack();
        Storage::disk('local')->put($track->file_path, 'audio');

        $queued = $this->actingAs($user)->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")->assertAccepted();
        $statusUrl = $queued->json('status_url');
        $this->getJson($statusUrl)->assertOk()
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('progress', 0)
            ->assertJsonPath('stage', 'Kuyrukta bekliyor');
        $this->getJson('/api/media/test-yapimi')->assertJsonPath('season_archives.0.status_url', $statusUrl);
        $this->assertDatabaseCount('download_logs', 0);
        $this->actingAs($otherUser)->getJson($statusUrl)->assertNotFound();
        $this->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")->assertAccepted()
            ->assertJsonPath('status_url', $statusUrl);
        $this->assertDatabaseCount('season_archives', 1);
        $this->assertDatabaseCount('season_archive_user', 2);
        $job = Queue::pushed(BuildSeasonArchive::class)->sole();
        $this->assertSame('zip_hazirla', $job->queue);
        $archive = SeasonArchive::where('uuid', $job->uuid)->firstOrFail();
        $expectedPath = 'compress/tt1234567/test-yapimi_S01_TR_Pack.zip';
        $storage = $this->partialMock(ExternalStorageService::class);
        $storage->shouldReceive('upload')->once()->andReturnUsing(function (StorageServer $target, string $temp, string $key, string $mime, Closure $onProgress) use ($server, $expectedPath, $archive) {
            $this->assertSame($server->id, $target->id);
            $this->assertSame($expectedPath, $key);
            $this->assertSame('application/zip', $mime);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($temp));
            $this->assertSame('audio', $zip->getFromIndex(0));
            $zip->close();

            $onProgress(0.5);
            $this->assertSame(87, $archive->fresh()->progress);
            $this->assertSame('Depolama sunucusuna aktarılıyor', $archive->fresh()->stage);

            return ['path' => $key, 'public_url' => null];
        });
        $storage->shouldReceive('fileExists')->once()->withArgs(
            fn (StorageServer $target, string $key) => $target->id === $server->id && $key === $expectedPath
        )->andReturnTrue();

        $job->handle($storage);
        Storage::disk('local')->assertMissing("season-archives/{$job->uuid}.zip.part");

        $downloadUrl = $this->getJson($statusUrl)->assertJsonPath('status', 'ready')->assertJsonPath('progress', 100)->json('download_url');
        $this->getJson('/api/notifications')
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.data.url', $downloadUrl);
        $this->actingAs($user)->getJson('/api/notifications')
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.data.url', $downloadUrl);
        $this->actingAs($outsider)->getJson($downloadUrl)->assertNotFound();
        $this->travel(2)->days();
        $redirect = $this->actingAs($user)->get($downloadUrl)->assertRedirect();
        $this->assertStringStartsWith('https://objects.example.test/media/'.$expectedPath.'?', $redirect->headers->get('Location'));
        $this->assertSame(now()->toDateTimeString(), $archive->fresh()->last_download_at->toDateTimeString());
        $this->assertSame(now()->addDays(3)->toDateTimeString(), $archive->fresh()->expires_at->toDateTimeString());
        $this->assertDatabaseCount('download_logs', 1);
    }

    public function test_season_archive_uses_the_existing_private_source_server(): void
    {
        Storage::fake('local');
        Queue::fake();
        $existing = StorageServer::create(['name' => 'Ses arşivi', 'driver' => 'ftp', 'host' => 'ftp.example.test']);
        StorageServer::create(['name' => 'Başka sunucu', 'driver' => 's3', 'host' => 'https://objects.example.test', 'bucket' => 'media']);
        $track = $this->createTrack();
        $track->update(['storage_server_id' => $existing->id]);
        $user = $this->createUserWithActivePlan();

        $queued = $this->actingAs($user)->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")->assertAccepted();
        $job = Queue::pushed(BuildSeasonArchive::class)->sole();
        $archive = SeasonArchive::where('uuid', $job->uuid)->firstOrFail();
        $this->assertSame($existing->id, $archive->storage_server_id);

        Storage::disk('local')->put('temporary-source.ac3', 'audio');
        $storage = $this->partialMock(ExternalStorageService::class);
        $storage->shouldReceive('downloadToTemp')->once()->withArgs(
            fn (StorageServer $server, string $path) => $server->id === $existing->id && $path === $track->file_path
        )->andReturn(Storage::disk('local')->path('temporary-source.ac3'));
        $storage->shouldReceive('upload')->once()->andReturnUsing(function (StorageServer $server, string $temp, string $key) use ($existing) {
            $this->assertSame($existing->id, $server->id);
            $this->assertSame('compress/tt1234567/test-yapimi_S01_TR_Pack.zip', $key);

            return ['path' => $key, 'public_url' => null];
        });
        $storage->shouldReceive('fileExists')->once()->andReturnTrue();
        $storage->shouldReceive('streamToOutput')->once()->withArgs(
            fn (StorageServer $server, string $path) => $server->id === $existing->id && $path === $archive->destination_key
        )->andReturnUsing(function () {
            echo 'ZIP bytes';
        });

        $job->handle($storage);
        $downloadUrl = $this->getJson($queued->json('status_url'))->assertJsonPath('status', 'ready')->json('download_url');
        $this->get($downloadUrl)->assertDownload('test-yapimi_S01_TR_Pack.zip')->assertStreamedContent('ZIP bytes');
    }

    public function test_admin_can_list_download_and_delete_ready_season_archives(): void
    {
        Storage::fake('local');
        $track = $this->createTrack();
        $media = $track->mediaItem;
        $archive = SeasonArchive::factory()->ready()->create(['media_item_id' => $media->id]);
        SeasonArchive::factory()->create(['media_item_id' => $media->id]);
        Storage::disk('local')->put($archive->file_path, 'ZIP');
        $url = "/api/admin/season-archives/{$archive->uuid}";

        $this->actingAs(User::factory()->create())->getJson($url.'/download')->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson('/api/admin/media')
            ->assertOk()
            ->assertJsonCount(1, 'data.0.season_archives')
            ->assertJsonPath('data.0.season_archives.0.uuid', $archive->uuid);
        $this->get($url.'/download')->assertOk()->assertDownload($archive->archive_name);
        $this->deleteJson($url)->assertOk();

        Storage::disk('local')->assertMissing($archive->file_path);
        $this->assertModelMissing($archive);
        $this->assertModelExists($track);
        $this->getJson($url.'/download')->assertNotFound();
    }

    public function test_cleanup_removes_only_expired_season_archives_and_retains_failed_deletions(): void
    {
        Storage::fake('local');
        $local = SeasonArchive::factory()->ready()->create(['expires_at' => now()->subMinute()]);
        Storage::disk('local')->put($local->file_path, 'ZIP');
        $server = StorageServer::create(['name' => 'ZIP', 'driver' => 's3', 'host' => 'https://objects.example.test', 'bucket' => 'media']);
        $expired = SeasonArchive::factory()->ready()->create(['storage_server_id' => $server->id, 'expires_at' => now()->subMinute()]);
        $unavailable = SeasonArchive::factory()->ready()->create(['storage_server_id' => $server->id, 'expires_at' => now()->subMinute()]);
        $recent = SeasonArchive::factory()->ready()->create(['storage_server_id' => $server->id, 'last_download_at' => now()->subDays(2)]);
        $storage = $this->mock(ExternalStorageService::class);
        foreach ([$expired, $unavailable] as $archive) {
            $storage->shouldReceive('delete')->once()->withArgs(fn (StorageServer $target, string $path) => $path === $archive->file_path);
        }
        $storage->shouldReceive('fileExists')->once()->withArgs(
            fn (StorageServer $target, string $path) => $path === $expired->file_path
        )->andReturnFalse();
        $storage->shouldReceive('fileExists')->once()->withArgs(
            fn (StorageServer $target, string $path) => $path === $unavailable->file_path
        )->andReturnTrue();

        $this->artisan('season-archives:clean-expired')->assertFailed();
        $this->assertModelMissing($expired);
        $this->assertModelMissing($local);
        Storage::disk('local')->assertMissing($local->file_path);
        $this->assertModelExists($recent);
        $this->assertModelExists($unavailable);
    }

    public function test_media_detail_does_not_fetch_trailers_inline(): void
    {
        Http::fake();
        $track = $this->createTrack();

        $this->getJson('/api/media/'.$track->mediaItem->slug)->assertOk();
        Http::assertNothingSent();
    }

    private function createUnlimitedActivePlan(): VipPlan
    {
        return VipPlan::create([
            'name' => 'Test Unlimited',
            'slug' => 'test-unlimited-'.uniqid(),
            'description' => 'Active unlimited baseline plan for tests',
            'features' => [],
            'is_active' => true,
            'all_codecs_allowed' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createUserWithActivePlan(array $attributes = [], ?VipPlan $plan = null): User
    {
        $plan ??= $this->createUnlimitedActivePlan();

        return User::factory()->create(array_merge([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDay(),
            'vip_expires_at' => now()->addMonth(),
        ], $attributes));
    }

    private function createTrack(): AudioTrack
    {
        $media = MediaItem::create([
            'title' => 'Test yapımı',
            'slug' => 'test-yapimi',
            'imdb_id' => 'tt1234567',
            'type' => 'series',
            'status' => 'published',
        ]);

        return $media->tracks()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Bölüm 1',
            'file_name' => 'bolum-1.ac3',
            'file_path' => 'files/bolum-1.ac3',
            'probe_status' => 'done',
        ]);
    }
}
