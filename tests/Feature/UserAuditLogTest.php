<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\InvitationSetting;
use App\Models\User;
use App\Notifications\Auth\ConfirmEmailChangeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class UserAuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_password_avatar_and_preferences_updates_are_logged(): void
    {
        Storage::fake('public');

        $user = User::factory()->create([
            'name' => 'EskiKullanici',
            'email' => 'eski@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'user',
        ]);

        Notification::fake();

        // Unchanged profile update should not create an audit log
        $this->actingAs($user)
            ->putJson('/api/profile', [
                'email' => 'eski@example.com',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.profile.updated',
        ]);

        // Username change by user is forbidden (admin-only)
        $this->actingAs($user)
            ->putJson('/api/profile', [
                'name' => 'YeniKullanici',
                'email' => 'eski@example.com',
            ])
            ->assertStatus(403);

        $this->assertSame('EskiKullanici', $user->fresh()->name);

        // Email change requests confirmation on the old email before updating
        $this->actingAs($user)
            ->putJson('/api/profile', [
                'email' => 'yeni@example.com',
            ])
            ->assertOk();

        $this->assertSame('eski@example.com', $user->fresh()->email);
        $this->assertSame('yeni@example.com', $user->fresh()->pending_email);

        $sentToken = null;
        $sentExpiresAt = null;
        Notification::assertSentTo($user, ConfirmEmailChangeNotification::class, function (ConfirmEmailChangeNotification $notification) use (&$sentToken, &$sentExpiresAt): bool {
            $sentToken = $notification->plainToken;
            $sentExpiresAt = $notification->expiresAt;

            return $notification->newEmail === 'yeni@example.com';
        });

        $confirmUrl = URL::temporarySignedRoute('profile.email-change.confirm', $sentExpiresAt, [
            'id' => $user->id,
            'token' => $sentToken,
        ]);

        $this->get($confirmUrl)->assertRedirect('/profil?email_change=confirmed');

        $this->assertSame('yeni@example.com', $user->fresh()->email);
        $this->assertNull($user->fresh()->pending_email);

        $profileLog = AdminAuditLog::where('actor_id', $user->id)
            ->where('action', 'user.profile.updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($profileLog);
        $this->assertSame('users', $profileLog->module);
        $this->assertSame(['email' => 'eski@example.com'], $profileLog->old_values);
        $this->assertSame(['email' => 'yeni@example.com'], $profileLog->new_values);

        // Password update should log user.password.updated without exposing password
        $this->actingAs($user->fresh())
            ->putJson('/api/profile/password', [
                'current_password' => 'secret123',
                'password' => 'newsecret123',
                'password_confirmation' => 'newsecret123',
            ])
            ->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.password.updated',
            'module' => 'users',
            'target_id' => (string) $user->id,
        ]);

        // Avatar update should log user.avatar.updated
        $avatarResponse = $this->actingAs($user->fresh())
            ->post('/api/profile/avatar', [
                'avatar' => UploadedFile::fake()->image('avatar.png', 100, 100),
            ])
            ->assertOk();

        $avatarUrl = $avatarResponse->json('data.avatar_url');
        $this->assertStringStartsWith('/storage/avatars/', $avatarUrl);
        $this->get($avatarUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->get('/storage/avatars/nonexistent.png')->assertNotFound();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.avatar.updated',
            'module' => 'users',
        ]);

        // Preferences update should log user.preferences.updated
        $freshUser = $user->fresh();
        $this->actingAs($freshUser)
            ->putJson('/api/profile/preferences', [
                'auto_extract' => ! (bool) $freshUser->auto_extract,
            ])
            ->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.preferences.updated',
            'module' => 'users',
        ]);
    }

    public function test_auth_login_logout_and_register_are_logged(): void
    {
        InvitationSetting::query()->updateOrCreate(
            ['id' => 1],
            [
                'registration_mode' => InvitationSetting::MODE_OPEN,
                'require_admin_approval' => false,
            ]
        );

        $this->postJson('/api/auth/register', [
            'name' => 'YeniUyeDenetim',
            'email' => 'yeniuyedenetim@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'terms' => true,
        ])->assertCreated();

        $registeredUser = User::where('email', 'yeniuyedenetim@example.com')->firstOrFail();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $registeredUser->id,
            'action' => 'user.auth.registered',
            'module' => 'auth',
        ]);

        $this->postJson('/api/auth/logout')->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $registeredUser->id,
            'action' => 'user.auth.logout',
            'module' => 'auth',
        ]);

        $this->postJson('/api/auth/login', [
            'login' => 'YeniUyeDenetim',
            'password' => 'password123',
        ])->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $registeredUser->id,
            'action' => 'user.auth.login',
            'module' => 'auth',
        ]);
    }

    public function test_support_create_and_close_are_logged(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $createResponse = $this->actingAs($user)
            ->postJson('/api/support', [
                'category' => 'general',
                'title' => 'Test Destek Talebi',
                'description' => 'Hesabımla ilgili destek talebi açıklaması.',
            ])
            ->assertCreated();

        $uuid = $createResponse->json('data.uuid');
        $this->assertNotEmpty($uuid);
        $this->assertSame('in_progress', $createResponse->json('data.status'));

        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        // Admin replies -> status becomes 'pending' (Açık)
        $this->actingAs($admin)
            ->postJson("/api/admin/requests/{$uuid}/reply", [
                'body' => 'Talebiniz incelendi, yanıtımız budur.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('support_requests', [
            'uuid' => $uuid,
            'status' => 'pending',
        ]);

        // User replies again -> status returns to 'in_progress' (İnceleniyor)
        $this->actingAs($user)
            ->postJson("/api/support/{$uuid}/reply", [
                'body' => 'Ek bilgi paylaşıyorum.',
            ])
            ->assertCreated()
            ->assertJsonPath('request.status', 'in_progress');

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.support.created',
            'module' => 'support',
        ]);

        $this->actingAs($user)
            ->postJson("/api/support/{$uuid}/close")
            ->assertForbidden();

        $this->actingAs($admin)
            ->postJson("/api/support/{$uuid}/close")
            ->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'admin.support.closed',
            'module' => 'support',
        ]);
    }

    public function test_forgot_password_failed_login_and_verification_email_are_logged(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'name' => 'ResetTestUser',
            'email' => 'reset-test@example.com',
            'password' => Hash::make('correct-pass'),
            'email_verified_at' => null,
            'role' => 'user',
        ]);

        // Failed login attempt
        $this->postJson('/api/auth/login', [
            'login' => 'reset-test@example.com',
            'password' => 'wrong-pass',
        ])->assertStatus(422);

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.auth.login_failed',
            'module' => 'auth',
            'target_id' => (string) $user->id,
        ]);

        // Password reset request for existing user
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'reset-test@example.com',
        ])->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.password_reset.requested',
            'module' => 'auth',
            'target_id' => (string) $user->id,
        ]);

        // Password reset request for unknown email
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'unknown-person@example.com',
        ])->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => null,
            'action' => 'user.password_reset.requested_unknown',
            'module' => 'auth',
        ]);

        // Sending verification email
        $this->actingAs($user)
            ->postJson('/api/auth/email/verification-notification')
            ->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.email.verification_sent',
            'module' => 'auth',
            'target_id' => (string) $user->id,
        ]);
    }

    public function test_admin_can_view_user_logs_and_search_by_email_in_audit_logs(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        $user = User::factory()->create([
            'name' => 'HedefUye',
            'email' => 'hedef@example.com',
            'role' => 'user',
        ]);

        // User requests password reset
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'hedef@example.com',
        ])->assertOk();

        // Admin updates user email
        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$user->id}", [
                'email' => 'hedef-yeni@example.com',
            ])
            ->assertOk();

        // User-scoped endpoint returns both the user's own action and the admin action targeting the user
        $userLogsResponse = $this->actingAs($admin)
            ->getJson("/api/admin/users/{$user->id}/audit-logs")
            ->assertOk();

        $actions = collect($userLogsResponse->json('logs.data'))->pluck('action')->all();
        $this->assertContains('user.password_reset.requested', $actions);
        $this->assertContains('admin.user.updated', $actions);

        // Global audit logs endpoint supports user_id filter and searching inside old_values/new_values/metadata
        $searchResponse = $this->actingAs($admin)
            ->getJson("/api/admin/audit-logs?user_id={$user->id}&search=hedef-yeni@example.com")
            ->assertOk();

        $searchActions = collect($searchResponse->json('logs.data'))->pluck('action')->all();
        $this->assertContains('admin.user.updated', $searchActions);
        $this->assertNotContains('user.password_reset.requested', $searchActions);
    }
}
