<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\DownloadListItem;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\GatewayTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DownloadListTest extends TestCase
{
    use RefreshDatabase;

    private function createVipPlan(array $overrides = []): VipPlan
    {
        return VipPlan::create(array_merge([
            'name' => 'Test VIP',
            'slug' => 'test-vip-'.uniqid(),
            'description' => 'Test VIP plan',
            'features' => ['Test'],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'duration_days' => 30,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'daily_download_limit' => 5,
            'max_download_speed_kbps' => 2048,
            'max_concurrent_downloads' => 3,
            'max_connections_per_download' => 4,
            'max_download_list_items' => 10,
        ], $overrides));
    }

    private function createVipUser(VipPlan $plan, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'user',
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_starts_at' => now()->subDay(),
            'vip_expires_at' => now()->addDays(29),
            'vip_billing_cycle' => '1',
        ], $overrides));
    }

    private function createMovieWithTrack(string $title, string $fileName, string $sizeText = '100 MB', ?string $localContent = null): array
    {
        $media = MediaItem::create([
            'type' => 'movie',
            'title' => $title,
            'slug' => MediaItem::generateSlug($title, 2024),
            'release_year' => 2024,
            'status' => 'published',
        ]);

        $path = null;
        if ($localContent !== null) {
            Storage::disk('local')->put("tracks/{$fileName}", $localContent);
            $path = "tracks/{$fileName}";
        }

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR Dublaj',
            'codec' => 'EAC3',
            'file_name' => $fileName,
            'file_path' => $path,
            'file_size_text' => $sizeText,
            'probe_status' => 'done',
        ]);

        return [$media, $track];
    }

    public function test_movie_tracks_subtitles_and_deduplicated_series_quota_calculation(): void
    {
        Storage::fake('local');
        $plan = $this->createVipPlan(['daily_download_limit' => 5]);
        $user = $this->createVipUser($plan);

        // Movie 1 with 1 track + 1 subtitle (1 quota, 2 files)
        [$movie, $movieTrack] = $this->createMovieWithTrack('Inception', 'inception.eac3', '500 MB', 'AUDIO1');
        Storage::disk('local')->put('subtitles/inception.srt', 'SUB1');
        TrackSubtitle::create([
            'audio_track_id' => $movieTrack->id,
            'file_name' => 'inception.srt',
            'original_file_name' => 'inception.srt',
            'file_path' => 'subtitles/inception.srt',
            'extension' => 'srt',
            'file_size_text' => '100 KB',
        ]);

        // Series 1 with Season 1 (2 episodes) + Season 2 (1 episode)
        $series = MediaItem::create([
            'type' => 'series',
            'title' => 'Dark',
            'slug' => MediaItem::generateSlug('Dark', 2020),
            'release_year' => 2020,
            'status' => 'published',
        ]);
        Storage::disk('local')->put('tracks/dark_s01e01.eac3', 'S1E1');
        Storage::disk('local')->put('tracks/dark_s01e02.eac3', 'S1E2');
        Storage::disk('local')->put('tracks/dark_s02e01.eac3', 'S2E1');

        $ep1 = AudioTrack::create([
            'media_item_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'title' => 'Bölüm 1',
            'codec' => 'EAC3',
            'file_name' => 'dark_s01e01.eac3',
            'file_path' => 'tracks/dark_s01e01.eac3',
            'file_size_text' => '200 MB',
            'probe_status' => 'done',
        ]);
        AudioTrack::create([
            'media_item_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 2,
            'episode_code' => 'S01E02',
            'title' => 'Bölüm 2',
            'codec' => 'EAC3',
            'file_name' => 'dark_s01e02.eac3',
            'file_path' => 'tracks/dark_s01e02.eac3',
            'file_size_text' => '200 MB',
            'probe_status' => 'done',
        ]);
        $s2ep1 = AudioTrack::create([
            'media_item_id' => $series->id,
            'season_number' => 2,
            'episode_number' => 1,
            'episode_code' => 'S02E01',
            'title' => 'S2 Bölüm 1',
            'codec' => 'EAC3',
            'file_name' => 'dark_s02e01.eac3',
            'file_path' => 'tracks/dark_s02e01.eac3',
            'file_size_text' => '200 MB',
            'probe_status' => 'done',
        ]);

        // Add movie track
        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $movieTrack->id,
        ])->assertCreated();

        // Duplicate movie track rejected
        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $movieTrack->id,
        ])->assertStatus(409);

        // Add Series Season 1 + overlapping S01E01 + S02E01
        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'season',
            'media_item_id' => $series->id,
            'season_number' => 1,
        ])->assertCreated();

        // Duplicate season rejected
        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'season',
            'media_item_id' => $series->id,
            'season_number' => 1,
        ])->assertStatus(409);

        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $ep1->id,
        ])->assertCreated();

        $res = $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $s2ep1->id,
        ])->assertCreated();

        // Deduplicated files: 1 movie track + 1 subtitle + 3 unique series episodes = 5 files (ep1 not counted twice!)
        // Quota: 1 (movie track) + 1 (series total) = 2 (subtitles = 0)
        $res->assertJsonPath('summary.total_items', 4)
            ->assertJsonPath('summary.total_audio_files', 4)
            ->assertJsonPath('summary.total_subtitle_files', 1)
            ->assertJsonPath('summary.total_files', 5)
            ->assertJsonPath('summary.required_quota', 2)
            ->assertJsonPath('summary.remaining_quota', 5)
            ->assertJsonPath('summary.after_quota', 3)
            ->assertJsonPath('summary.has_sufficient_quota', true);

        // Unconfirmed checkout is rejected and deducts 0 quota
        $this->actingAs($user)->postJson('/api/download-list/checkout', [])->assertStatus(422);

        // Confirmed checkout succeeds and deducts 2 quota
        $checkout = $this->actingAs($user)->postJson('/api/download-list/checkout', [
            'confirmed' => true,
        ])->assertOk();

        $checkout->assertJsonPath('required_quota', 2)
            ->assertJsonPath('remaining_quota_after', 3)
            ->assertJsonPath('total_files', 5);

        $downloadUrl = $checkout->json('download_url');
        $this->assertNotEmpty($downloadUrl);

        // Verify local ZIP stream returns 200 application/zip
        $zipResp = $this->actingAs($user)->get($downloadUrl);
        $zipResp->assertOk();
        $this->assertStringContainsString('application/zip', (string) $zipResp->headers->get('Content-Type'));
    }

    public function test_insufficient_quota_and_list_removal_do_not_deduct_quota(): void
    {
        Storage::fake('local');
        $plan = $this->createVipPlan(['daily_download_limit' => 1]);
        $user = $this->createVipUser($plan);

        [, $track1] = $this->createMovieWithTrack('Movie 1', 'm1.eac3', '100 MB', 'M1');
        [, $track2] = $this->createMovieWithTrack('Movie 2', 'm2.eac3', '100 MB', 'M2');

        $this->actingAs($user)->postJson('/api/download-list/items', ['item_type' => 'track', 'audio_track_id' => $track1->id])->assertCreated();
        $add2 = $this->actingAs($user)->postJson('/api/download-list/items', ['item_type' => 'track', 'audio_track_id' => $track2->id])->assertCreated();

        // Required quota = 2, remaining = 1 -> checkout blocked!
        $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])
            ->assertStatus(422)
            ->assertJsonPath('required_quota', 2)
            ->assertJsonPath('remaining_quota', 1);

        // Remove second item -> remaining quota is still 1 (no quota lost)
        $item2Id = $add2->json('added_item_id');
        $this->actingAs($user)->deleteJson("/api/download-list/items/{$item2Id}")
            ->assertOk()
            ->assertJsonPath('summary.required_quota', 1)
            ->assertJsonPath('summary.remaining_quota', 1)
            ->assertJsonPath('summary.has_sufficient_quota', true);

        // Clear list -> 0 quota used
        $this->actingAs($user)->deleteJson('/api/download-list')
            ->assertOk()
            ->assertJsonPath('summary.total_items', 0)
            ->assertJsonPath('summary.remaining_quota', 1);
    }

    public function test_vip_package_max_download_list_items_and_admin_update(): void
    {
        $plan = $this->createVipPlan(['max_download_list_items' => 1]);
        $user = $this->createVipUser($plan);
        $admin = User::factory()->create(['role' => 'admin', 'is_super_admin' => true]);

        [, $track1] = $this->createMovieWithTrack('Movie A', 'ma.eac3');
        [, $track2] = $this->createMovieWithTrack('Movie B', 'mb.eac3');

        $this->actingAs($user)->postJson('/api/download-list/items', ['item_type' => 'track', 'audio_track_id' => $track1->id])->assertCreated();

        // Second item blocked by VIP package limit (1)
        $this->actingAs($user)->postJson('/api/download-list/items', ['item_type' => 'track', 'audio_track_id' => $track2->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'list_limit_reached');

        // Admin updates VIP plan limit to 5
        $this->actingAs($admin)->putJson("/api/admin/vip-plans/{$plan->id}", [
            'name' => $plan->name,
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'duration_days' => 30,
            'max_download_list_items' => 5,
            'is_active' => true,
        ])->assertOk();

        // Now second item succeeds
        $this->actingAs($user)->postJson('/api/download-list/items', ['item_type' => 'track', 'audio_track_id' => $track2->id])->assertCreated();
    }

    public function test_gateway_zip_stream_token_includes_vip_speed_limit_and_failed_start_does_not_deduct_quota(): void
    {
        $plan = $this->createVipPlan([
            'daily_download_limit' => 3,
            'max_download_speed_kbps' => 1024, // 1024 KB/s = 1048576 bps
        ]);
        $user = $this->createVipUser($plan);

        $gateway = GatewayServer::create([
            'uuid' => 'gw-test-1',
            'name' => 'gw-01',
            'public_url' => 'https://gw01.example.com',
            'signing_secret' => 'super-secret-key-123456',
            'status' => GatewayServer::STATUS_ACTIVE,
            'last_heartbeat_at' => now(),
        ]);

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Interstellar',
            'slug' => MediaItem::generateSlug('Interstellar', 2014),
            'release_year' => 2014,
            'status' => 'published',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'title' => 'Atmos',
            'codec' => 'EAC3',
            'file_name' => 'interstellar.eac3',
            'file_path' => 'movies/interstellar.eac3',
            'file_size_text' => '800 MB',
            'probe_status' => 'done',
        ]);

        $missingTrack = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Missing',
            'codec' => 'AC3',
            'file_name' => 'missing.ac3',
            'file_path' => null,
            'file_size_text' => '400 MB',
            'probe_status' => 'done',
        ]);

        // Add missingTrack -> checkout fails cleanly without deducting quota
        $resMissing = $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $missingTrack->id,
        ])->assertCreated();

        $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])
            ->assertStatus(422);

        $this->actingAs($user)->getJson('/api/download-list')
            ->assertOk()
            ->assertJsonPath('summary.remaining_quota', 3);

        // Replace with gateway-backed track
        $this->actingAs($user)->deleteJson('/api/download-list/items/'.$resMissing->json('added_item_id'))->assertOk();
        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $track->id,
        ])->assertCreated();

        $checkout = $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])->assertOk();
        $url = (string) $checkout->json('download_url');
        $this->assertStringStartsWith('https://gw01.example.com/dl/v1.', $url);

        $token = substr($url, strlen('https://gw01.example.com/dl/'));
        $decoded = app(GatewayTokenService::class)->verify($gateway, $token);
        $this->assertSame('zip_stream', $decoded['kind']);
        $this->assertSame(1024 * 1000, $decoded['max_bps']);
        $this->assertCount(1, $decoded['zip_items']);
        $this->assertSame('movies/interstellar.eac3', $decoded['zip_items'][0]['path']);
    }

    public function test_checkout_blocks_user_if_vip_access_revoked_after_adding_to_list(): void
    {
        Storage::fake('local');
        $plan = $this->createVipPlan(['daily_download_limit' => 5]);
        $user = $this->createVipUser($plan);

        [, $track] = $this->createMovieWithTrack('Restricted', 'res.eac3', '100 MB', 'DATA');

        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $track->id,
        ])->assertCreated();

        // Revoke VIP before checkout
        $user->update(['vip_status' => 'revoked']);

        $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])
            ->assertStatus(403);

        $this->assertSame(1, DownloadListItem::where('user_id', $user->id)->count());
    }

    public function test_user_without_zip_permission_can_add_to_list_but_is_blocked_at_checkout(): void
    {
        Storage::fake('local');
        $standartPlan = $this->createVipPlan([
            'name' => 'Standart Üye',
            'slug' => 'standart-uye',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'daily_download_limit' => null,
            'weekly_download_limit' => 5,
            'daily_zip_download_limit' => 0,
            'weekly_zip_download_limit' => 0,
            'monthly_zip_download_limit' => 0,
        ]);

        $user = User::factory()->create([
            'role' => 'user',
            'vip_status' => 'none',
            'vip_plan_id' => $standartPlan->id,
        ]);

        [, $track] = $this->createMovieWithTrack('The Boys', 'the_boys.eac3', '288 MB', 'AUDIO');

        // Adding to list is allowed
        $addRes = $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $track->id,
        ])->assertCreated();

        $addRes->assertJsonPath('summary.can_zip_download', false)
            ->assertJsonPath('summary.zip_denial_reason', 'zip_download_disabled_for_plan')
            ->assertJsonPath('summary.remaining_quota', 5);

        // Checkout is blocked with 403 and does not consume weekly download quota
        $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])
            ->assertStatus(403)
            ->assertJsonPath('code', 'zip_download_disabled');

        $this->actingAs($user)->getJson('/api/download-list')
            ->assertOk()
            ->assertJsonPath('summary.remaining_quota', 5);
    }

    public function test_user_with_exhausted_zip_quota_is_blocked_at_checkout_with_limit_warning(): void
    {
        Storage::fake('local');
        $plan = $this->createVipPlan([
            'daily_download_limit' => 10,
            'weekly_zip_download_limit' => 1,
        ]);
        $user = $this->createVipUser($plan);

        [, $track] = $this->createMovieWithTrack('Breaking Bad', 'bb.eac3', '40 MB', 'BB_AUDIO');

        $this->actingAs($user)->postJson('/api/download-list/items', [
            'item_type' => 'track',
            'audio_track_id' => $track->id,
        ])->assertCreated();

        // First ZIP checkout succeeds and consumes 1 zip_download + 1 download
        $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])
            ->assertOk();

        // Summary now reflects exhausted ZIP quota
        $this->actingAs($user)->getJson('/api/download-list')
            ->assertOk()
            ->assertJsonPath('summary.can_zip_download', false)
            ->assertJsonPath('summary.zip_denial_reason', 'zip_download_limit_reached')
            ->assertJsonPath('summary.zip_remaining_quota', 0)
            ->assertJsonPath('summary.remaining_quota', 9);

        // Second ZIP checkout is blocked with 429 and does not deduct download quota
        $this->actingAs($user)->postJson('/api/download-list/checkout', ['confirmed' => true])
            ->assertStatus(429)
            ->assertJsonPath('code', 'zip_download_limit_reached');

        $this->actingAs($user)->getJson('/api/download-list')
            ->assertOk()
            ->assertJsonPath('summary.remaining_quota', 9);
    }
}
