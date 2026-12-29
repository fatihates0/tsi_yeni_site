<?php

namespace Tests\Feature;

use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\MediaDownloadService;
use App\Services\VipAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class VipDownloadBitrateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_max_download_bitrate_kbps_allows_within_limit_and_blocks_above_limit(): void
    {
        $codec = AudioCodec::create([
            'name' => 'E-AC-3',
            'sort_order' => 1,
        ]);

        $plan = VipPlan::create([
            'name' => 'Standart VIP',
            'slug' => 'standart-vip',
            'description' => 'Test VIP',
            'features' => [],
            'monthly_price' => 100,
            'duration_days' => 30,
            'all_codecs_allowed' => true,
            'max_download_bitrate_kbps' => 640,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => 'user',
            'vip_plan_id' => $plan->id,
            'vip_expires_at' => now()->addDays(29),
            'vip_status' => 'active',
        ]);

        $media = MediaItem::create([
            'title' => 'Test Movie',
            'slug' => 'test-movie',
            'type' => 'movie',
            'imdb_id' => 'tt1234567',
            'status' => 'published',
        ]);

        $track640 = AudioTrack::create([
            'media_item_id' => $media->id,
            'audio_codec_id' => $codec->id,
            'title' => 'TR 640',
            'codec' => 'E-AC-3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'fps' => '23.976',
            'probe_status' => 'done',
            'file_path' => 'files/tt1234567/test640.eac3',
            'file_name' => 'test640.eac3',
        ]);

        $track1536 = AudioTrack::create([
            'media_item_id' => $media->id,
            'audio_codec_id' => $codec->id,
            'title' => 'TR 1536',
            'codec' => 'DTS',
            'channels' => '5.1',
            'bitrate' => '~1536 kbps',
            'fps' => '23.976',
            'probe_status' => 'done',
            'file_path' => 'files/tt1234567/test1536.dts',
            'file_name' => 'test1536.dts',
        ]);

        $vip = app(VipAccessService::class);
        $downloads = app(MediaDownloadService::class);

        $this->assertNull($vip->checkCanDownload($user, $track640));

        $error = $vip->checkCanDownload($user, $track1536);
        $this->assertNotNull($error);
        $this->assertStringContainsString('640 kbps', $error);
        $this->assertStringContainsString('1536 kbps', $error);

        // Conversion / subtitle paths pass checkDownloadBitrate = false and should still pass
        $downloads->authorize($user, $track1536, '127.0.0.1', false, false);

        // Direct download path enforces max_download_bitrate_kbps
        $this->expectException(HttpException::class);
        $downloads->authorize($user, $track1536, '127.0.0.1');
    }

    public function test_admin_can_update_max_download_bitrate_kbps_and_cycle_override(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'description' => 'Test VIP',
            'features' => [],
            'monthly_price' => 200,
            'duration_days' => 30,
            'all_codecs_allowed' => true,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->putJson("/api/admin/vip-plans/{$plan->id}", [
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'monthly_price' => 200,
            'yearly_price' => 2000,
            'duration_days' => 30,
            'all_codecs_allowed' => true,
            'is_active' => true,
            'max_download_bitrate_kbps' => 640,
            'cycle_overrides' => [
                '12' => [
                    'max_download_bitrate_kbps' => 1536,
                ],
            ],
        ]);

        $response->assertOk();
        $plan->refresh();
        $this->assertSame(640, $plan->max_download_bitrate_kbps);
        $this->assertSame(1536, $plan->cycle_overrides['12']['max_download_bitrate_kbps']);
    }
}
