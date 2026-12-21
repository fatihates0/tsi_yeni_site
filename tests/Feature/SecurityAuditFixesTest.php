<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\AudioFileNamer;
use App\Services\VipAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_requests_do_not_fall_back_to_yuki_account(): void
    {
        User::factory()->create(['email' => 'yuki@turkcesesindir.com']);

        $this->getJson('/api/profile')->assertUnauthorized();
        $this->putJson('/api/profile/preferences', ['auto_extract' => true])->assertUnauthorized();
        $this->getJson('/api/favorites')->assertUnauthorized();
        $this->postJson('/api/favorites/1/toggle')->assertUnauthorized();
        $this->getJson('/api/downloads/recent')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_non_vip_expired_and_revoked_users_cannot_bypass_vip_controls(): void
    {
        $vip = app(VipAccessService::class);
        $plan = VipPlan::create([
            'name' => 'VIP',
            'slug' => 'vip',
            'description' => 'Test',
            'features' => [],
            'is_active' => true,
            'all_codecs_allowed' => true,
            'daily_download_limit' => 5,
        ]);

        $media = MediaItem::create(['slug' => 'test-film', 'type' => 'movie', 'title' => 'Test Film', 'status' => 'published']);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Test Track',
            'codec' => 'AC3',
            'channels' => '5.1',
            'file_name' => 'test.ac3',
            'file_path' => 'audio/test.ac3',
            'probe_status' => 'done',
        ]);

        $noPlan = User::factory()->create(['vip_plan_id' => null, 'vip_status' => 'none']);
        $this->assertNotNull($vip->checkCanDownload($noPlan, $track));
        $this->assertNotNull($vip->checkCanRequest($noPlan));
        $this->assertSame([], $vip->allowedCodecIds($noPlan));

        $expired = User::factory()->create([
            'vip_plan_id' => $plan->id,
            'vip_status' => 'active',
            'vip_expires_at' => now()->subDay(),
        ]);
        $this->assertNotNull($vip->checkCanDownload($expired, $track));
        $this->assertSame('expired', $expired->fresh()->vip_status);

        $revoked = User::factory()->create([
            'vip_plan_id' => null,
            'vip_status' => 'revoked',
            'vip_custom_limits' => ['daily_download_limit' => 10],
        ]);
        $this->assertNotNull($vip->checkCanDownload($revoked, $track));
        $this->assertSame([], $vip->allowedCodecIds($revoked));
    }

    public function test_head_request_on_track_stream_is_rejected_with_405(): void
    {
        $media = MediaItem::create(['slug' => 'head-film', 'type' => 'movie', 'title' => 'Head Film', 'status' => 'published']);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Head Track',
            'codec' => 'AC3',
            'channels' => '5.1',
            'file_name' => 'head.ac3',
            'file_path' => 'audio/head.ac3',
            'probe_status' => 'done',
        ]);

        $user = User::factory()->create(['vip_custom_limits' => ['daily_download_limit' => 1]]);
        $this->actingAs($user)->head("/api/tracks/{$track->id}/stream")->assertStatus(405);
    }

    public function test_orphaned_conversion_job_is_not_accessible_to_guests_or_other_users(): void
    {
        $media = MediaItem::create(['slug' => 'conv-film', 'type' => 'movie', 'title' => 'Conv Film', 'status' => 'published']);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Conv Track',
            'codec' => 'AC3',
            'channels' => '5.1',
            'file_name' => 'conv.ac3',
            'file_path' => 'audio/conv.ac3',
            'probe_status' => 'done',
        ]);

        $job = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => null,
            'audio_track_id' => $track->id,
            'source_title' => 'Conv Film',
            'source_file' => 'conv.ac3',
            'target_codec' => 'AAC',
            'ffmpeg_command' => 'ffmpeg -i conv.ac3 out.aac',
            'status' => 'completed',
        ]);

        $other = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->getJson("/api/converter/{$job->id}")->assertForbidden();
        $this->get("/api/converter/{$job->id}/download")->assertForbidden();
        $this->actingAs($other)->getJson("/api/converter/{$job->id}")->assertForbidden();
        $this->actingAs($admin)->getJson("/api/converter/{$job->id}")->assertOk();
    }

    public function test_email_change_requires_current_password_and_clears_verification(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->putJson('/api/profile', [
            'name' => $user->name,
            'email' => 'new-email@example.com',
        ])->assertStatus(422);

        $this->actingAs($user)->putJson('/api/profile', [
            'name' => $user->name,
            'email' => 'new-email@example.com',
            'current_password' => 'password',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('new-email@example.com', $fresh->email);
        $this->assertNull($fresh->email_verified_at);
    }

    public function test_admin_cannot_demote_self_and_audio_file_namer_sanitizes_extension(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->putJson("/api/admin/users/{$admin->id}", [
            'role' => 'user',
        ])->assertStatus(422);

        $media = MediaItem::create(['slug' => 'namer-film', 'type' => 'movie', 'title' => 'Namer Film', 'status' => 'published']);
        $name = app(AudioFileNamer::class)->build($media, null, 'AC3', '5.1', null, null, null, '../php');
        $this->assertStringNotContainsString('/', $name);
        $this->assertStringNotContainsString('..', $name);
    }
}
