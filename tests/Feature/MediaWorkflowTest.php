<?php

namespace Tests\Feature;

use App\Jobs\BuildSeasonArchive;
use App\Jobs\ConvertAudioTrackJob;
use App\Models\AudioRequest;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\GatewayClientService;
use App\Services\VipAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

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

        $job->handle();
        Storage::disk('local')->assertMissing("season-archives/{$job->uuid}.zip.part");
        Storage::disk('local')->assertExists($expectedPath);

        $downloadUrl = $this->getJson($statusUrl)->assertJsonPath('status', 'ready')->assertJsonPath('progress', 100)->json('download_url');
        $this->getJson('/api/notifications')
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.data.url', $downloadUrl);
        $this->actingAs($user)->getJson('/api/notifications')
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.data.url', $downloadUrl);
        $this->actingAs($outsider)->getJson($downloadUrl)->assertNotFound();
        $this->travel(2)->days();
        $this->actingAs($user)->get($downloadUrl)->assertDownload('test-yapimi_S01_TR_Pack.zip');
        $this->assertSame(now()->toDateTimeString(), $archive->fresh()->last_download_at->toDateTimeString());
        $this->assertSame(now()->addDays(3)->toDateTimeString(), $archive->fresh()->expires_at->toDateTimeString());
        $this->assertDatabaseCount('download_logs', 1);
    }

    public function test_season_archive_uses_the_existing_gateway_server(): void
    {
        Storage::fake('local');
        Queue::fake();
        $gateway = GatewayServer::create([
            'name' => 'Ses GW',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
            'last_heartbeat_at' => now(),
        ]);
        $track = $this->createTrack();
        $track->update(['gateway_server_id' => $gateway->id]);
        $user = $this->createUserWithActivePlan();

        $res = $this->actingAs($user)->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")->assertOk();
        $res->assertJsonPath('status', 'ready')
            ->assertJsonPath('stream', true);
        $this->assertStringStartsWith('http://127.0.0.1:18080/dl/', $res->json('download_url'));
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
        $gateway = GatewayServer::create([
            'name' => 'ZIP GW',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
        ]);
        $expired = SeasonArchive::factory()->ready()->create(['gateway_server_id' => $gateway->id, 'expires_at' => now()->subMinute()]);
        $unavailable = SeasonArchive::factory()->ready()->create(['gateway_server_id' => $gateway->id, 'expires_at' => now()->subMinute()]);
        $recent = SeasonArchive::factory()->ready()->create(['gateway_server_id' => $gateway->id, 'last_download_at' => now()->subDays(2)]);
        $gateways = $this->mock(GatewayClientService::class);
        $gateways->shouldReceive('deleteFile')->once()->withArgs(
            fn (GatewayServer $target, array $payload) => ($payload['path'] ?? null) === $expired->file_path
        )->andReturn(['ok' => true]);
        $gateways->shouldReceive('deleteFile')->once()->withArgs(
            fn (GatewayServer $target, array $payload) => ($payload['path'] ?? null) === $unavailable->file_path
        )->andThrow(new \RuntimeException('Gateway unreachable'));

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

    public function test_admin_can_bulk_delete_media_items(): void
    {
        $first = MediaItem::create(['title' => 'Bulk One', 'slug' => 'bulk-one', 'type' => 'movie', 'status' => 'published']);
        $second = MediaItem::create(['title' => 'Bulk Two', 'slug' => 'bulk-two', 'type' => 'movie', 'status' => 'published']);
        $keep = MediaItem::create(['title' => 'Keep Me', 'slug' => 'keep-me', 'type' => 'movie', 'status' => 'published']);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/admin/media/bulk-delete', ['ids' => [$first->id]])
            ->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->postJson('/api/admin/media/bulk-delete', ['ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('deleted_ids', [$first->id, $second->id]);

        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
        $this->assertModelExists($keep);
    }

    public function test_admin_can_delete_media_with_or_without_files(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);

        $keepFilesMedia = MediaItem::create(['title' => 'Keep Files', 'slug' => 'keep-files', 'type' => 'movie', 'status' => 'published']);
        $keepTrack = $keepFilesMedia->tracks()->create([
            'title' => 'Track 1',
            'file_name' => 'keep.ac3',
            'file_path' => 'files/keep-files/keep.ac3',
            'probe_status' => 'done',
        ]);
        Storage::disk('local')->put($keepTrack->file_path, 'audio');

        $this->actingAs($admin)
            ->deleteJson("/api/admin/media/{$keepFilesMedia->id}?delete_files=0")
            ->assertOk();

        $this->assertModelMissing($keepFilesMedia);
        Storage::disk('local')->assertExists($keepTrack->file_path);

        $deleteFilesMedia = MediaItem::create(['title' => 'Delete Files', 'slug' => 'delete-files', 'type' => 'movie', 'status' => 'published']);
        $deleteTrack = $deleteFilesMedia->tracks()->create([
            'title' => 'Track 2',
            'file_name' => 'del.ac3',
            'file_path' => 'files/delete-files/del.ac3',
            'probe_status' => 'done',
        ]);
        Storage::disk('local')->put($deleteTrack->file_path, 'audio');

        $this->actingAs($admin)
            ->deleteJson("/api/admin/media/{$deleteFilesMedia->id}?delete_files=1")
            ->assertOk();

        $this->assertModelMissing($deleteFilesMedia);
        Storage::disk('local')->assertMissing($deleteTrack->file_path);
    }

    public function test_admin_can_bulk_delete_media_without_deleting_files(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);

        $media = MediaItem::create(['title' => 'Bulk Keep Files', 'slug' => 'bulk-keep-files', 'type' => 'movie', 'status' => 'published']);
        $track = $media->tracks()->create([
            'title' => 'Track 1',
            'file_name' => 'bulk-keep.ac3',
            'file_path' => 'files/bulk-keep-files/bulk-keep.ac3',
            'probe_status' => 'done',
        ]);
        Storage::disk('local')->put($track->file_path, 'audio');

        $this->actingAs($admin)
            ->postJson('/api/admin/media/bulk-delete', [
                'ids' => [$media->id],
                'delete_files' => false,
            ])
            ->assertOk()
            ->assertJsonPath('deleted_ids', [$media->id]);

        $this->assertModelMissing($media);
        Storage::disk('local')->assertExists($track->file_path);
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
