<?php

namespace Tests\Feature;

use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\VipAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VipDownloadDelayTest extends TestCase
{
    use RefreshDatabase;

    public function test_delayed_track_blocks_included_vip_and_allows_exempt_vip_and_admin(): void
    {
        AudioCodec::firstOrCreate(['name' => 'AC3'], ['is_active' => true, 'sort_order' => 1]);

        $delayedPlan = VipPlan::create([
            'name' => 'Delayed VIP',
            'slug' => 'delayed-vip',
            'description' => 'Delayed',
            'features' => [],
            'monthly_price' => 50,
            'yearly_price' => 500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'include_in_download_delay' => true,
            'monthly_download_limit' => 50,
        ]);

        $exemptPlan = VipPlan::create([
            'name' => 'Instant VIP',
            'slug' => 'instant-vip',
            'description' => 'Exempt',
            'features' => [],
            'monthly_price' => 150,
            'yearly_price' => 1500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'include_in_download_delay' => false,
            'monthly_download_limit' => 50,
        ]);

        $delayedUser = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $delayedPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        $exemptUser = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $exemptPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        $adminUser = User::factory()->create([
            'role' => 'admin',
        ]);

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Delay Test Film',
            'slug' => 'delay-test-film',
            'status' => 'published',
        ]);

        $delayedTrack = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR AC3',
            'file_name' => 'delayed.ac3',
            'file_path' => 'files/delayed.ac3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_size_text' => '100 MB',
            'probe_status' => 'done',
            'download_delay_days' => 7,
        ]);
        $delayedTrack->forceFill(['created_at' => now()->subDays(2)])->saveQuietly();

        $noDelayTrack = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR AC3 Instant',
            'file_name' => 'instant.ac3',
            'file_path' => 'files/instant.ac3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_size_text' => '100 MB',
            'probe_status' => 'done',
            'download_delay_days' => null,
        ]);

        $vip = app(VipAccessService::class);

        $this->assertNotNull($vip->checkCanDownload($delayedUser, $delayedTrack));
        $this->assertNull($vip->checkCanDownload($exemptUser, $delayedTrack));
        $this->assertNull($vip->checkCanDownload($adminUser, $delayedTrack));
        $this->assertNull($vip->checkCanDownload($delayedUser, $noDelayTrack));

        // After 7 days pass from upload date, delayed user can download
        $delayedTrack->forceFill(['created_at' => now()->subDays(8)])->saveQuietly();
        $this->assertFalse($delayedTrack->fresh()->isDownloadDelayActive());
        $this->assertNull($vip->checkCanDownload($delayedUser, $delayedTrack->fresh()));
    }

    public function test_media_show_exposes_countdown_and_block_reason_per_user(): void
    {
        AudioCodec::firstOrCreate(['name' => 'AC3'], ['is_active' => true, 'sort_order' => 1]);

        $delayedPlan = VipPlan::create([
            'name' => 'Delayed VIP',
            'slug' => 'delayed-vip',
            'description' => 'Delayed',
            'features' => [],
            'monthly_price' => 50,
            'yearly_price' => 500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'include_in_download_delay' => true,
        ]);

        $exemptPlan = VipPlan::create([
            'name' => 'Instant VIP',
            'slug' => 'instant-vip',
            'description' => 'Exempt',
            'features' => [],
            'monthly_price' => 150,
            'yearly_price' => 1500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'include_in_download_delay' => false,
        ]);

        $delayedUser = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $delayedPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        $exemptUser = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $exemptPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Show Delay Film',
            'slug' => 'show-delay-film',
            'status' => 'published',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR AC3',
            'file_name' => 'show-delay.ac3',
            'file_path' => 'files/show-delay.ac3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_size_text' => '100 MB',
            'probe_status' => 'done',
            'download_delay_days' => 10,
        ]);

        $resDelayed = $this->actingAs($delayedUser)->getJson("/api/media/{$media->slug}");
        $resDelayed->assertOk();
        $trackData = $resDelayed->json('data.tracks.0');
        $this->assertTrue($trackData['is_download_delayed']);
        $this->assertNotNull($trackData['download_available_at']);
        $this->assertFalse($trackData['can_download']);
        $this->assertSame('download_delay', $trackData['download_block_reason']);

        $resExempt = $this->actingAs($exemptUser)->getJson("/api/media/{$media->slug}");
        $resExempt->assertOk();
        $exemptTrackData = $resExempt->json('data.tracks.0');
        $this->assertTrue($exemptTrackData['is_download_delayed']);
        $this->assertTrue($exemptTrackData['can_download']);
        $this->assertNull($exemptTrackData['download_block_reason']);
    }

    public function test_download_endpoint_blocks_delayed_vip_and_allows_exempt_vip(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('files/dl-test.ac3', 'dummy-audio');
        AudioCodec::firstOrCreate(['name' => 'AC3'], ['is_active' => true, 'sort_order' => 1]);

        $delayedPlan = VipPlan::create([
            'name' => 'Delayed VIP',
            'slug' => 'delayed-vip',
            'description' => 'Delayed',
            'features' => [],
            'monthly_price' => 50,
            'yearly_price' => 500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'include_in_download_delay' => true,
            'monthly_download_limit' => 50,
        ]);

        $exemptPlan = VipPlan::create([
            'name' => 'Instant VIP',
            'slug' => 'instant-vip',
            'description' => 'Exempt',
            'features' => [],
            'monthly_price' => 150,
            'yearly_price' => 1500,
            'is_active' => true,
            'all_codecs_allowed' => true,
            'include_in_download_delay' => false,
            'monthly_download_limit' => 50,
        ]);

        $delayedUser = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $delayedPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        $exemptUser = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $exemptPlan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->addMonth(),
        ]);

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Download Block Film',
            'slug' => 'download-block-film',
            'status' => 'published',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR AC3',
            'file_name' => 'dl-test.ac3',
            'file_path' => 'files/dl-test.ac3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_size_text' => '100 MB',
            'probe_status' => 'done',
            'download_delay_days' => 7,
        ]);

        $this->actingAs($delayedUser)
            ->postJson("/api/tracks/{$track->id}/download")
            ->assertStatus(403);

        $this->actingAs($exemptUser)
            ->postJson("/api/tracks/{$track->id}/download")
            ->assertOk();
    }

    public function test_admin_can_toggle_vip_plan_delay_and_set_track_delay_days(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $planRes = $this->actingAs($admin)->postJson('/api/admin/vip-plans', [
            'name' => 'Test Delay Plan',
            'slug' => 'test-delay-plan',
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'include_in_download_delay' => true,
            'is_active' => true,
        ]);
        $planRes->assertStatus(201);
        $this->assertTrue((bool) $planRes->json('data.include_in_download_delay'));

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Admin Delay Film',
            'slug' => 'admin-delay-film',
            'status' => 'published',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'TR AC3',
            'file_name' => 'admin-delay.ac3',
            'file_path' => 'files/admin-delay.ac3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_size_text' => '100 MB',
            'probe_status' => 'done',
        ]);

        $updateRes = $this->actingAs($admin)->putJson("/api/admin/tracks/{$track->id}", [
            'title' => 'TR AC3',
            'download_delay_days' => 14,
        ]);
        $updateRes->assertOk();
        $this->assertSame(14, $updateRes->json('data.download_delay_days'));
        $this->assertSame(14, $track->fresh()->download_delay_days);

        $clearRes = $this->actingAs($admin)->putJson("/api/admin/tracks/{$track->id}", [
            'title' => 'TR AC3',
            'download_delay_days' => null,
        ]);
        $clearRes->assertOk();
        $this->assertNull($track->fresh()->download_delay_days);
    }
}
