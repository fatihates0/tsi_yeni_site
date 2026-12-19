<?php

namespace Tests\Feature;

use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipUsageCounter;
use App\Services\VipAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VipEndpointsEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_season_archive_download_charges_only_zip_download_quota_not_download_quota(): void
    {
        Storage::fake('local');
        Queue::fake();

        $plan = $this->createUnlimitedActivePlan();
        $user = $this->createUserWithPlan($plan, [
            'vip_custom_limits' => [
                'monthly_zip_limit' => 1,
                'daily_zip_download_limit' => 1,
                'monthly_zip_download_limit' => 1,
                'daily_download_limit' => 1,
                'monthly_download_limit' => 1,
            ],
        ]);
        $track = $this->createTrack();
        Storage::disk('local')->put($track->file_path, 'audio');

        $queued = $this->actingAs($user)
            ->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")
            ->assertAccepted();

        $vip = app(VipAccessService::class);
        $this->assertSame(1, $vip->getUsageSnapshot($user)['zip']['monthly']['used']);
        $this->assertSame(0, $vip->getUsageSnapshot($user)['download']['daily']['used']);
        $this->assertSame(0, $vip->getUsageSnapshot($user)['zip_download']['daily']['used']);

        $archive = SeasonArchive::latest('id')->firstOrFail();
        $zipPath = 'season-archives/test-pack.zip';
        Storage::disk('local')->put($zipPath, 'ZIP-CONTENT');
        $archive->update([
            'status' => 'ready',
            'progress' => 100,
            'file_path' => $zipPath,
            'expires_at' => now()->addDays(3),
        ]);

        $downloadUrl = "/api/season-archives/{$archive->uuid}/download";
        $this->actingAs($user)->get($downloadUrl)->assertDownload($archive->archive_name);

        $snapshot = $vip->getUsageSnapshot($user);
        $this->assertSame(1, $snapshot['zip_download']['daily']['used']);
        $this->assertSame(1, $snapshot['zip_download']['monthly']['used']);
        $this->assertSame(0, $snapshot['download']['daily']['used']);
        $this->assertSame(0, $snapshot['download']['monthly']['used']);

        $this->actingAs($user)->getJson($downloadUrl)->assertStatus(429);
        $this->actingAs($user)->get("/api/tracks/{$track->id}/stream")->assertDownload($track->file_name);
    }

    public function test_season_zip_creation_and_download_do_not_charge_admin_usage(): void
    {
        Storage::fake('local');
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->assertSame('admin', $admin->fresh()->role);
        $track = $this->createTrack();
        Storage::disk('local')->put($track->file_path, 'audio');

        $queued = $this->actingAs($admin)
            ->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")
            ->assertAccepted();

        $this->assertSame(0, VipUsageCounter::where('user_id', $admin->id)->count());

        $archive = SeasonArchive::latest('id')->firstOrFail();
        $zipPath = 'season-archives/admin-pack.zip';
        Storage::disk('local')->put($zipPath, 'ZIP-CONTENT');
        $archive->update([
            'status' => 'ready',
            'progress' => 100,
            'file_path' => $zipPath,
            'expires_at' => now()->addDays(3),
        ]);

        $this->actingAs($admin)->get("/api/season-archives/{$archive->uuid}/download")->assertDownload($archive->archive_name);
        $this->assertSame(0, VipUsageCounter::where('user_id', $admin->id)->count());
    }

    public function test_season_zip_early_return_blocks_user_without_zip_download_or_codec_access(): void
    {
        Storage::fake('local');
        Queue::fake();

        $ac3 = AudioCodec::where('name', 'AC3')->firstOrFail();
        $dtsHd = AudioCodec::where('name', 'DTS-HD')->firstOrFail();

        $restrictedPlan = VipPlan::create([
            'name' => 'Basic',
            'slug' => 'basic-plan',
            'description' => 'Basic test plan',
            'features' => [],
            'is_active' => true,
            'all_codecs_allowed' => false,
            'monthly_zip_limit' => 5,
            'daily_zip_download_limit' => 5,
            'monthly_zip_download_limit' => 5,
        ]);
        $restrictedPlan->audioCodecs()->sync([$ac3->id]);

        $unlimitedPlan = $this->createUnlimitedActivePlan('unlimited-zip-plan');
        $owner = $this->createUserWithPlan($unlimitedPlan, [
            'vip_custom_limits' => [
                'monthly_zip_limit' => 5,
                'daily_zip_download_limit' => 5,
                'monthly_zip_download_limit' => 5,
            ],
        ]);
        $noZipDownloadUser = $this->createUserWithPlan($unlimitedPlan, [
            'vip_custom_limits' => [
                'monthly_zip_limit' => 5,
                'daily_zip_download_limit' => 0,
                'monthly_zip_download_limit' => 0,
            ],
        ]);
        $wrongCodecUser = User::factory()->create([
            'vip_plan_id' => $restrictedPlan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDay(),
            'vip_expires_at' => now()->addMonth(),
        ]);

        $track = $this->createTrack([
            'codec' => 'DTS-HD',
            'audio_codec_id' => $dtsHd->id,
            'file_name' => 'bolum-1.dtshd',
        ]);
        Storage::disk('local')->put($track->file_path, 'audio');

        $queued = $this->actingAs($owner)
            ->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")
            ->assertAccepted();

        $archive = SeasonArchive::latest('id')->firstOrFail();

        $this->actingAs($noZipDownloadUser)
            ->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")
            ->assertStatus(429);

        $this->actingAs($wrongCodecUser)
            ->postJson("/api/media/{$track->media_item_id}/seasons/1/zip")
            ->assertForbidden();

        $this->assertDatabaseMissing('season_archive_user', [
            'season_archive_id' => $archive->id,
            'user_id' => $noZipDownloadUser->id,
        ]);
        $this->assertDatabaseMissing('season_archive_user', [
            'season_archive_id' => $archive->id,
            'user_id' => $wrongCodecUser->id,
        ]);
    }

    public function test_audio_request_enforces_quota_atomically_and_allows_admin_and_shared_requests(): void
    {
        Queue::fake();

        $plan = $this->createUnlimitedActivePlan('unlimited-request-plan');
        $user = $this->createUserWithPlan($plan, [
            'vip_custom_limits' => [
                'daily_request_limit' => 1,
                'weekly_request_limit' => 5,
                'monthly_request_limit' => 5,
            ],
        ]);
        $zeroQuotaUser = $this->createUserWithPlan($plan, [
            'vip_custom_limits' => [
                'daily_request_limit' => 0,
                'weekly_request_limit' => 0,
                'monthly_request_limit' => 0,
            ],
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->assertSame('admin', $admin->fresh()->role);

        $this->actingAs($user)
            ->postJson('/api/audio-requests', ['imdb_id' => 'tt1111111'])
            ->assertCreated()
            ->assertJsonPath('charged_quota', true);

        $this->actingAs($user)
            ->postJson('/api/audio-requests', ['imdb_id' => 'tt2222222'])
            ->assertForbidden();

        $this->actingAs($zeroQuotaUser)
            ->postJson('/api/audio-requests', ['imdb_id' => 'tt1111111'])
            ->assertCreated()
            ->assertJsonPath('charged_quota', false);

        $this->assertSame(0, VipUsageCounter::where('user_id', $zeroQuotaUser->id)->count());

        $this->actingAs($admin)
            ->postJson('/api/audio-requests', ['imdb_id' => 'tt3333333'])
            ->assertCreated()
            ->assertJsonPath('charged_quota', true);

        $this->assertSame(0, VipUsageCounter::where('user_id', $admin->id)->count());
    }

    public function test_converter_show_session_exposes_vip_allowed_on_codecs_and_store_enforces_limits(): void
    {
        Storage::fake('local');
        Queue::fake();

        $ac3 = AudioCodec::where('name', 'AC3')->firstOrFail();
        AudioCodec::where('name', 'E-AC3')->firstOrFail();

        $plan = VipPlan::create([
            'name' => 'Limited',
            'slug' => 'limited-conv',
            'description' => 'Limited test plan',
            'features' => [],
            'is_active' => true,
            'all_codecs_allowed' => false,
            'allowed_channels' => ['2.0'],
            'min_bitrate_kbps' => 192,
            'max_bitrate_kbps' => 384,
            'max_file_size_mb' => 50,
            'daily_convert_limit' => 5,
            'weekly_convert_limit' => 10,
            'monthly_convert_limit' => 20,
            'concurrent_convert_limit' => 2,
        ]);
        $plan->audioCodecs()->sync([$ac3->id]);

        $user = User::factory()->create([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDay(),
            'vip_expires_at' => now()->addMonth(),
        ]);

        $track = $this->createTrack([
            'codec' => 'AC3',
            'audio_codec_id' => $ac3->id,
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_size_text' => '10 MB',
        ]);
        Storage::disk('local')->put($track->file_path, 'audio');

        $session = $this->actingAs($user)
            ->postJson('/api/converter/session', ['audio_track_id' => $track->id])
            ->assertCreated();
        $uuid = $session->json('uuid');

        $sessionData = $this->actingAs($user)
            ->getJson("/api/converter/session/{$uuid}")
            ->assertOk()
            ->assertJsonPath('vip_summary.limits.allowed_channels', ['2.0'])
            ->assertJsonPath('vip_summary.limits.min_bitrate_kbps', 192)
            ->assertJsonPath('vip_summary.limits.max_bitrate_kbps', 384)
            ->assertJsonPath('vip_summary.limits.max_file_size_mb', 50);

        $codecs = collect($sessionData->json('rules.codecs'))->keyBy('codec');
        $this->assertTrue($codecs['AC3']['vip_allowed']);
        $this->assertFalse($codecs['E-AC3']['vip_allowed']);

        $this->actingAs($user)->postJson('/api/converter', [
            'session_uuid' => $uuid,
            'target_codec' => 'E-AC3',
            'channels' => '2.0',
            'bitrate' => 256,
            'sample_rate_hz' => 48000,
            'fps_sync' => '23.976',
            'delay_ms' => 0,
        ])->assertForbidden();

        $this->actingAs($user)->postJson('/api/converter', [
            'session_uuid' => $uuid,
            'target_codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => 256,
            'sample_rate_hz' => 48000,
            'fps_sync' => '23.976',
            'delay_ms' => 0,
        ])->assertForbidden();

        $this->actingAs($user)->postJson('/api/converter', [
            'session_uuid' => $uuid,
            'target_codec' => 'AC3',
            'channels' => '2.0',
            'bitrate' => 448,
            'sample_rate_hz' => 48000,
            'fps_sync' => '23.976',
            'delay_ms' => 0,
        ])->assertForbidden();

        $this->actingAs($user)->postJson('/api/converter', [
            'session_uuid' => $uuid,
            'target_codec' => 'AC3',
            'channels' => '2.0',
            'bitrate' => 256,
            'sample_rate_hz' => 48000,
            'fps_sync' => '23.976',
            'delay_ms' => 0,
        ])->assertCreated();
    }

    private function createUnlimitedActivePlan(string $slug = 'test-unlimited-plan'): VipPlan
    {
        return VipPlan::create([
            'name' => 'Test Unlimited',
            'slug' => $slug,
            'description' => 'Active unlimited baseline plan for tests',
            'features' => [],
            'is_active' => true,
            'all_codecs_allowed' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createUserWithPlan(VipPlan $plan, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDay(),
            'vip_expires_at' => now()->addMonth(),
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createTrack(array $overrides = []): AudioTrack
    {
        $media = MediaItem::create([
            'title' => 'Test yapımı',
            'slug' => 'test-yapimi-'.uniqid(),
            'imdb_id' => 'tt1234567',
            'type' => 'series',
            'status' => 'published',
        ]);

        return $media->tracks()->create(array_merge([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Bölüm 1',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => 'bolum-1.ac3',
            'file_path' => 'files/bolum-1-'.uniqid().'.ac3',
            'probe_status' => 'done',
        ], $overrides));
    }
}
