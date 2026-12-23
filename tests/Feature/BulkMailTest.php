<?php

namespace Tests\Feature;

use App\Jobs\SendBulkMailRecipientJob;
use App\Mail\BulkAnnouncementMail;
use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Models\Role;
use App\Models\User;
use App\Models\VipPlan;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BulkMailTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        $this->seed(RbacSeeder::class);

        return User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    public function test_non_admin_cannot_access_bulk_mail_endpoints(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
            'account_status' => 'active',
        ]);

        $this->actingAs($user)
            ->getJson('/api/admin/bulk-mail/meta')
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson('/api/admin/bulk-mail/campaigns', [
                'target_type' => 'all_users',
                'subject' => 'Test',
                'body' => 'Body',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_preview_member_groups_and_excludes_banned_or_pending_users(): void
    {
        $admin = $this->createSuperAdmin();

        $vipPlan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'description' => 'Gold VIP plan',
            'features' => [],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $role = Role::create([
            'name' => 'Test Grubu',
            'slug' => 'test-grubu',
            'hierarchy_level' => 20,
        ]);

        $activeStandard = User::factory()->create(['account_status' => 'active', 'vip_status' => 'none', 'email_verified_at' => now()]);
        $activeVip = User::factory()->create([
            'account_status' => 'active',
            'vip_status' => 'active',
            'vip_plan_id' => $vipPlan->id,
            'vip_plan' => $vipPlan->name,
            'email_verified_at' => null,
        ]);
        $activeVip->roles()->attach($role->id);

        // Excluded users
        User::factory()->create(['account_status' => 'pending_approval']);
        User::factory()->create(['account_status' => 'active', 'banned_at' => now()]);

        // All active users = admin + activeStandard + activeVip = 3
        $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/preview', ['target_type' => 'all_users'])
            ->assertOk()
            ->assertJsonPath('count', 3);

        // Only verified = admin + activeStandard = 2
        $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/preview', ['target_type' => 'all_users', 'only_verified' => true])
            ->assertOk()
            ->assertJsonPath('count', 2);

        // VIP plan = activeVip = 1
        $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/preview', ['target_type' => 'vip_plan', 'target_id' => $vipPlan->id])
            ->assertOk()
            ->assertJsonPath('count', 1);

        // Role = activeVip = 1
        $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/preview', ['target_type' => 'role', 'target_id' => $role->id])
            ->assertOk()
            ->assertJsonPath('count', 1);

        // Standard users = admin + activeStandard = 2
        $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/preview', ['target_type' => 'standard_users'])
            ->assertOk()
            ->assertJsonPath('count', 2);

        $this->assertNotNull($activeStandard->id);
    }

    public function test_creating_campaign_queues_jobs_sequentially_and_sends_mail(): void
    {
        Queue::fake();
        Mail::fake();

        $admin = $this->createSuperAdmin();
        $member1 = User::factory()->create(['account_status' => 'active', 'email' => 'member1@example.com']);
        $member2 = User::factory()->create(['account_status' => 'active', 'email' => 'member2@example.com']);

        $response = $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/campaigns', [
                'target_type' => 'all_users',
                'subject' => 'Sistem Duyurusu',
                'body' => "İlk paragraf.\nİkinci paragraf.",
                'tone' => 'info',
            ]);

        $response->assertCreated()
            ->assertJsonPath('campaign.total_recipients', 3)
            ->assertJsonPath('campaign.status', BulkMailCampaign::STATUS_QUEUED);

        $campaignId = $response->json('campaign.id');

        Queue::assertPushedOn('mail_gonderimi', SendBulkMailRecipientJob::class);
        Queue::assertPushed(SendBulkMailRecipientJob::class, 3);

        // Execute queued jobs manually in order
        $recipients = BulkMailRecipient::query()
            ->where('campaign_id', $campaignId)
            ->orderBy('id')
            ->get();

        foreach ($recipients as $recipient) {
            (new SendBulkMailRecipientJob($recipient->id))->handle();
        }

        Mail::assertSent(BulkAnnouncementMail::class, 3);
        Mail::assertSent(BulkAnnouncementMail::class, fn (BulkAnnouncementMail $mail) => $mail->hasTo($member1->email));
        Mail::assertSent(BulkAnnouncementMail::class, fn (BulkAnnouncementMail $mail) => $mail->hasTo($member2->email));

        $campaign = BulkMailCampaign::findOrFail($campaignId);
        $this->assertSame(BulkMailCampaign::STATUS_COMPLETED, $campaign->status);
        $this->assertSame(3, $campaign->sent_count);
        $this->assertSame(0, $campaign->failed_count);
        $this->assertNotNull($campaign->completed_at);
    }

    public function test_admin_can_view_queue_history_cancel_and_retry_failed(): void
    {
        Queue::fake();

        $admin = $this->createSuperAdmin();
        User::factory()->create(['account_status' => 'active']);

        $createRes = $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/campaigns', [
                'target_type' => 'all_users',
                'subject' => 'Kuyruk Testi',
                'body' => 'Deneme mesajı',
            ])
            ->assertCreated();

        $campaignId = $createRes->json('campaign.id');

        // Queue endpoint shows active campaign and pending recipients
        $this->actingAs($admin)
            ->getJson('/api/admin/bulk-mail/queue')
            ->assertOk()
            ->assertJsonCount(1, 'active_campaigns')
            ->assertJsonPath('pending_recipients.total', 2);

        // Cancel campaign
        $this->actingAs($admin)
            ->postJson("/api/admin/bulk-mail/campaigns/{$campaignId}/cancel")
            ->assertOk()
            ->assertJsonPath('campaign.status', BulkMailCampaign::STATUS_CANCELLED)
            ->assertJsonPath('campaign.skipped_count', 2);

        // History endpoint lists campaign
        $this->actingAs($admin)
            ->getJson('/api/admin/bulk-mail/campaigns?scope=history')
            ->assertOk()
            ->assertJsonPath('total', 1);

        // Simulate a failed recipient and test retry-failed
        $recipient = BulkMailRecipient::query()->where('campaign_id', $campaignId)->firstOrFail();
        $recipient->update([
            'status' => BulkMailRecipient::STATUS_FAILED,
            'error_message' => 'SMTP timeout',
            'failed_at' => now(),
        ]);
        BulkMailCampaign::whereKey($campaignId)->update([
            'status' => BulkMailCampaign::STATUS_COMPLETED,
            'failed_count' => 1,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/bulk-mail/campaigns/{$campaignId}/retry-failed")
            ->assertOk()
            ->assertJsonPath('retried_count', 1)
            ->assertJsonPath('campaign.status', BulkMailCampaign::STATUS_QUEUED);

        Queue::assertPushed(SendBulkMailRecipientJob::class, 3);
    }

    public function test_admin_can_send_bulk_in_app_notification_and_both_channels(): void
    {
        Queue::fake();
        Mail::fake();

        $admin = $this->createSuperAdmin();
        $member = User::factory()->create(['account_status' => 'active', 'email' => 'notif@example.com']);

        // 1. Notification-only campaign
        $notifRes = $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/campaigns', [
                'channel' => 'notification',
                'target_type' => 'all_users',
                'subject' => 'Site İçi Duyuru',
                'body' => 'Yeni özellik yayında!',
                'action_url' => '/vip',
            ])
            ->assertCreated()
            ->assertJsonPath('campaign.channel', 'notification');

        $notifCampaignId = $notifRes->json('campaign.id');
        foreach (BulkMailRecipient::where('campaign_id', $notifCampaignId)->get() as $recipient) {
            (new SendBulkMailRecipientJob($recipient->id))->handle();
        }

        Mail::assertNothingSent();
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $member->id,
            'notifiable_type' => User::class,
        ]);

        // 2. Both mail + notification campaign
        $bothRes = $this->actingAs($admin)
            ->postJson('/api/admin/bulk-mail/campaigns', [
                'channel' => 'both',
                'target_type' => 'all_users',
                'subject' => 'Çift Kanallı Duyuru',
                'body' => 'Hem mail hem bildirim.',
                'action_text' => 'Görüntüle',
                'action_url' => '/catalog',
            ])
            ->assertCreated()
            ->assertJsonPath('campaign.channel', 'both');

        $bothCampaignId = $bothRes->json('campaign.id');
        foreach (BulkMailRecipient::where('campaign_id', $bothCampaignId)->get() as $recipient) {
            (new SendBulkMailRecipientJob($recipient->id))->handle();
        }

        Mail::assertSent(BulkAnnouncementMail::class, 2);
        $this->assertSame(2, $member->notifications()->count());
    }
}
