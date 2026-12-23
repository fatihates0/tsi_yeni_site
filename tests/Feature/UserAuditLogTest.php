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
        $this->actingAs($user->fresh())
            ->post('/api/profile/avatar', [
                'avatar' => UploadedFile::fake()->image('avatar.png', 100, 100),
            ])
            ->assertOk();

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

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.support.created',
            'module' => 'support',
        ]);

        $this->actingAs($user)
            ->postJson("/api/support/{$uuid}/close")
            ->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.support.closed',
            'module' => 'support',
        ]);
    }
}
