<?php

namespace Tests\Feature;

use App\Models\InvitationSetting;
use App\Models\SupportRequest;
use App\Models\User;
use App\Models\VipInstallment;
use App\Models\VipPlan;
use App\Notifications\Account\AccountStatusChangedNotification;
use App\Notifications\Auth\AccountSecurityUpdatedNotification;
use App\Notifications\Auth\QueuedResetPasswordNotification;
use App\Notifications\Auth\QueuedVerifyEmailNotification;
use App\Notifications\BaseQueuedMailNotification;
use App\Notifications\Invitation\TargetedInvitationNotification;
use App\Notifications\InvitationRedeemedNotification;
use App\Notifications\MediaReadyNotification;
use App\Notifications\Support\SupportRequestUpdatedNotification;
use App\Notifications\System\GatewayAlertNotification;
use App\Notifications\Vip\VipInstallmentNotification;
use App\Notifications\Vip\VipMembershipNotification;
use App\Services\Invitation\InvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MailAutomationSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_verification_and_reset_notifications_use_mail_gonderimi_queue_and_unified_template(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'name' => 'DenemeKullanici',
            'email' => 'deneme@example.com',
        ]);

        $user->sendEmailVerificationNotification();
        $user->sendPasswordResetNotification('test-token-123');

        Notification::assertSentTo($user, QueuedVerifyEmailNotification::class, function ($notification) use ($user) {
            $queues = $notification->viaQueues();
            $mail = $notification->toMail($user);
            $html = $mail->render();

            return ($queues['mail'] ?? null) === BaseQueuedMailNotification::MAIL_QUEUE
                && $mail->view === 'emails.standard'
                && str_contains($html, 'E-posta Adresimi Doğrula')
                && str_contains($html, 'DenemeKullanici');
        });

        Notification::assertSentTo($user, QueuedResetPasswordNotification::class, function ($notification) use ($user) {
            $queues = $notification->viaQueues();
            $mail = $notification->toMail($user);
            $html = $mail->render();

            return ($queues['mail'] ?? null) === BaseQueuedMailNotification::MAIL_QUEUE
                && $mail->view === 'emails.standard'
                && str_contains($html, 'test-token-123')
                && str_contains($html, 'Şifremi Sıfırla');
        });
    }

    public function test_security_update_mails_are_queued_on_mail_gonderimi(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'name' => 'GuvenlikTest',
            'email' => 'guvenlik@example.com',
        ]);

        $this->actingAs($user)->putJson('/api/profile/password', [
            'current_password' => 'password',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertOk();

        Notification::assertSentTo($user, AccountSecurityUpdatedNotification::class, function ($notification) use ($user) {
            $html = $notification->toMail($user)->render();

            return $notification->queue === 'mail_gonderimi'
                && $notification->changeType === 'password'
                && str_contains($html, 'Şifreniz Başarıyla Güncellendi');
        });
    }

    public function test_admin_ban_unban_and_support_reply_dispatch_queued_mails(): void
    {
        Notification::fake();

        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
        ]);

        $member = User::factory()->create([
            'name' => 'UyeTest',
            'email' => 'uye@example.com',
        ]);

        $this->actingAs($admin)->postJson("/api/admin/users/{$member->id}/ban", [
            'reason' => 'Kural ihlali',
        ])->assertOk();

        $this->actingAs($admin)->postJson("/api/admin/users/{$member->id}/unban")->assertOk();

        Notification::assertSentTo($member, AccountStatusChangedNotification::class, function ($notification) use ($member) {
            $html = $notification->toMail($member)->render();

            return $notification->queue === 'mail_gonderimi'
                && $notification->event === 'banned'
                && str_contains($html, 'Kural ihlali');
        });

        Notification::assertSentTo($member, AccountStatusChangedNotification::class, function ($notification) {
            return $notification->queue === 'mail_gonderimi' && $notification->event === 'unbanned';
        });

        $ticket = SupportRequest::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $member->id,
            'type' => 'general',
            'title' => 'İndirme Sorunu',
            'description' => 'Dosya inmiyor.',
            'status' => 'pending',
        ]);

        $this->actingAs($admin)->postJson("/api/admin/requests/{$ticket->uuid}/reply", [
            'body' => 'Dahili not',
            'is_internal' => true,
        ])->assertCreated();

        Notification::assertNotSentTo($member, SupportRequestUpdatedNotification::class);

        $this->actingAs($admin)->postJson("/api/admin/requests/{$ticket->uuid}/reply", [
            'body' => 'Sorun çözüldü, tekrar deneyebilirsiniz.',
            'is_internal' => false,
        ])->assertCreated();

        Notification::assertSentTo($member, SupportRequestUpdatedNotification::class, function ($notification) use ($member) {
            $html = $notification->toMail($member)->render();

            return $notification->queue === 'mail_gonderimi'
                && $notification->event === 'replied'
                && str_contains($html, 'İndirme Sorunu');
        });
    }

    public function test_vip_reminders_command_queues_expiring_and_installment_mails_idempotently(): void
    {
        Notification::fake();

        $plan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'description' => 'Test VIP plan',
            'features' => [],
            'monthly_price' => 100,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'email' => 'vip@example.com',
            'vip_status' => 'active',
            'vip_plan' => $plan->name,
            'vip_plan_id' => $plan->id,
            'vip_expires_at' => now()->addDays(3)->setTime(14, 0),
            'vip_is_installment' => true,
            'vip_installment_remaining' => 2,
        ]);

        VipInstallment::create([
            'user_id' => $user->id,
            'vip_plan_id' => $plan->id,
            'installment_number' => 2,
            'amount' => 150,
            'currency' => 'TRY',
            'due_date' => now()->addDays(3)->toDateString(),
            'status' => 'pending',
        ]);

        $this->artisan('vip:send-reminders')->assertSuccessful();

        Notification::assertSentTo($user, VipMembershipNotification::class, function ($notification) {
            return $notification->queue === 'mail_gonderimi' && $notification->event === 'expiring_soon';
        });

        Notification::assertSentTo($user, VipInstallmentNotification::class, function ($notification) {
            return $notification->queue === 'mail_gonderimi' && $notification->event === 'due_soon';
        });

        // Running again on the same day should not duplicate notifications.
        $this->artisan('vip:send-reminders')->assertSuccessful();
        Notification::assertSentToTimes($user, VipMembershipNotification::class, 1);
        Notification::assertSentToTimes($user, VipInstallmentNotification::class, 1);
    }

    public function test_targeted_invitation_and_existing_notifications_render_unified_template(): void
    {
        Notification::fake();

        InvitationSetting::updateOrCreate(['id' => 1], [
            'registration_mode' => InvitationSetting::MODE_OPEN,
            'notifications_config' => [
                'on_create' => true,
                'on_redeem' => true,
                'on_expire' => true,
                'on_balance_change' => true,
            ],
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        app(InvitationService::class)->createForAdmin($admin, [
            'email_constraint' => 'ozel@example.com',
            'validity_days' => 5,
        ]);

        Notification::assertSentOnDemand(TargetedInvitationNotification::class, function ($notification, $channels, $notifiable) {
            $html = $notification->toMail($notifiable)->render();

            return ($notifiable instanceof AnonymousNotifiable)
                && $notification->queue === 'mail_gonderimi'
                && str_contains($html, 'Davetiye Kodunuz');
        });

        $user = User::factory()->create(['email' => 'bildirim@example.com']);

        $mediaMail = (new MediaReadyNotification('Ses talebiniz tamamlandı', 'Matrix (1999)', '/movie/matrix-1999'))->toMail($user)->render();
        $redeemMail = (new InvitationRedeemedNotification('YeniUye', 'TSI-****'))->toMail($user)->render();
        $gatewayMail = (new GatewayAlertNotification('GW-1: Kritik disk doluluk oranı', 'Mevcut değer: %96.0', 'critical', 'GW-1', 'disk_percent'))->toMail($user)->render();

        $this->assertStringContainsString('Matrix (1999)', $mediaMail);
        $this->assertStringContainsString('YeniUye', $redeemMail);
        $this->assertStringContainsString('GW-1', $gatewayMail);
    }

    public function test_resend_mailer_transport_resolves_when_api_key_is_configured(): void
    {
        config(['services.resend.key' => 're_test_123456789']);

        $mailer = Mail::mailer('resend');
        $transport = $mailer->getSymfonyTransport();

        $this->assertInstanceOf(ResendTransport::class, $transport);
    }

    public function test_user_can_update_mail_preferences_and_opt_out_of_optional_emails(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'tercih@example.com',
        ]);

        $this->actingAs($user)
            ->putJson('/api/profile/preferences', [
                'mail_preferences' => [
                    'vip_updates' => false,
                    'media_ready' => false,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('mail_preferences.vip_updates', false)
            ->assertJsonPath('mail_preferences.media_ready', false)
            ->assertJsonPath('mail_preferences.support_updates', true);

        $freshUser = $user->fresh();

        $vipNotification = new VipMembershipNotification('assigned', 'Gold VIP');
        $this->assertSame([], $vipNotification->via($freshUser));

        // MediaReadyNotification should still keep the database channel even when mail is opted out.
        $mediaNotification = new MediaReadyNotification('Ses talebiniz tamamlandı', 'Matrix', '/movie/matrix');
        $this->assertSame(['database'], $mediaNotification->via($freshUser));

        // Support updates remain enabled, and mandatory verification mail always uses mail.
        $supportNotification = new SupportRequestUpdatedNotification('replied', 'uuid-1', 'Yardım', 'in_progress');
        $this->assertSame(['mail'], $supportNotification->via($freshUser));
        $this->assertSame(['mail'], (new QueuedVerifyEmailNotification)->via($freshUser));
    }
}
