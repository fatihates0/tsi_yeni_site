<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\InvitationSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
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

        // Unchanged profile update should not create an audit log
        $this->actingAs($user)
            ->putJson('/api/profile', [
                'name' => 'EskiKullanici',
                'email' => 'eski@example.com',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('admin_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'user.profile.updated',
        ]);

        // Username and email change should log old and new values
        $this->actingAs($user)
            ->putJson('/api/profile', [
                'name' => 'YeniKullanici',
                'email' => 'yeni@example.com',
            ])
            ->assertOk();

        $profileLog = AdminAuditLog::where('actor_id', $user->id)
            ->where('action', 'user.profile.updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($profileLog);
        $this->assertSame('users', $profileLog->module);
        $this->assertSame(['name' => 'EskiKullanici', 'email' => 'eski@example.com'], $profileLog->old_values);
        $this->assertSame(['name' => 'YeniKullanici', 'email' => 'yeni@example.com'], $profileLog->new_values);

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
