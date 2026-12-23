<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\Auth\QueuedResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class ForcePasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_force_password_reset_for_all_members_excluding_admins(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);
        $otherAdmin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => false,
            'admin_status' => 'active',
        ]);
        $member1 = User::factory()->create([
            'role' => 'user',
            'remember_token' => Str::random(20),
        ]);
        $member2 = User::factory()->create([
            'role' => 'user',
            'remember_token' => Str::random(20),
        ]);

        $response = $this->actingAs($admin)
            ->postJson('/api/admin/users/force-password-reset');

        $response->assertOk()
            ->assertJsonPath('affected_count', 2);

        $this->assertFalse($admin->fresh()->must_reset_password);
        $this->assertFalse($otherAdmin->fresh()->must_reset_password);
        $this->assertTrue($member1->fresh()->must_reset_password);
        $this->assertTrue($member2->fresh()->must_reset_password);
        $this->assertNull($member1->fresh()->remember_token);
        $this->assertNull($member2->fresh()->remember_token);
    }

    public function test_forced_user_login_triggers_reset_email_regardless_of_password_and_unlocks_after_reset(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'name' => 'TestMember',
            'email' => 'member@example.com',
            'password' => Hash::make('old-password-123'),
            'must_reset_password' => true,
        ]);

        // Even with a wrong/invalidated password, login triggers the reset mail directly.
        $loginResponse = $this->postJson('/api/auth/login', [
            'login' => 'TestMember',
            'password' => 'completely-invalid-or-old-algo-password',
        ]);

        $loginResponse->assertStatus(423)
            ->assertJsonPath('password_reset_required', true)
            ->assertJsonPath('email_hint', 'm***@example.com');

        $this->assertGuest();

        $token = null;
        Notification::assertSentTo(
            $user,
            QueuedResetPasswordNotification::class,
            function (QueuedResetPasswordNotification $notification) use (&$token): bool {
                $token = $notification->token;

                return $token !== '';
            }
        );

        $this->assertNotNull($token);

        // Resetting password clears must_reset_password and allows normal login.
        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => 'member@example.com',
            'password' => 'new-secure-pass-456',
            'password_confirmation' => 'new-secure-pass-456',
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_reset_password);

        $this->postJson('/api/auth/login', [
            'login' => 'member@example.com',
            'password' => 'new-secure-pass-456',
        ])->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_banned_user_with_must_reset_password_does_not_receive_reset_email(): void
    {
        Notification::fake();

        $banned = User::factory()->create([
            'email' => 'banned@example.com',
            'must_reset_password' => true,
            'banned_at' => now(),
            'ban_reason' => 'Spam',
        ]);

        $this->postJson('/api/auth/login', [
            'login' => 'banned@example.com',
            'password' => 'anything',
        ])->assertStatus(403)
            ->assertJsonPath('banned', true);

        Notification::assertNothingSent();
    }

    public function test_artisan_command_forces_password_reset(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_super_admin' => true]);
        $member = User::factory()->create(['role' => 'user']);

        $this->artisan('users:force-password-reset')
            ->assertExitCode(0);

        $this->assertFalse($admin->fresh()->must_reset_password);
        $this->assertTrue($member->fresh()->must_reset_password);

        $this->artisan('users:force-password-reset', ['--include-admins' => true])
            ->assertExitCode(0);

        $this->assertTrue($admin->fresh()->must_reset_password);
    }
}
