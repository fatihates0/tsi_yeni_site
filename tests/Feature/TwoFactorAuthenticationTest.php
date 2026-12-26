<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\VipPlan;
use App\Notifications\Auth\TwoFactorCodeNotification;
use App\Services\SiteSettingsService;
use App\Services\TwoFactor\QrCodeSvgService;
use App\Services\TwoFactor\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_totp_service_verifies_codes_and_prevents_replay(): void
    {
        $totp = app(TotpService::class);
        $secret = $totp->generateSecret();
        $timestamp = 1_700_000_000;

        $code = $totp->codeAt($secret, $timestamp);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $slice = $totp->verifyCode($secret, $code, null, 1, $timestamp);
        $this->assertNotNull($slice);

        // Replaying the same code in the same slice must fail.
        $replayed = $totp->verifyCode($secret, $code, $slice, 1, $timestamp);
        $this->assertNull($replayed);

        // Invalid code must fail.
        $this->assertNull($totp->verifyCode($secret, '000000', null, 1, $timestamp));
    }

    public function test_qr_code_svg_service_generates_valid_svg(): void
    {
        $qr = app(QrCodeSvgService::class);
        $svg = $qr->generateSvg('otpauth://totp/TSI:test%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=TSI');

        $this->assertStringStartsWith('<svg ', $svg);
        $this->assertStringContainsString('viewBox="0 0 ', $svg);
        $this->assertStringContainsString('<path d="', $svg);
        $this->assertStringEndsWith('</svg>', $svg);
    }

    public function test_user_can_enable_login_with_totp_and_recovery_codes_and_disable_2fa(): void
    {
        $user = User::factory()->create([
            'password' => 'SecretPass123!',
            'role' => 'user',
        ]);

        // 1. Start setup
        $setupResponse = $this->actingAs($user)
            ->postJson('/api/profile/two-factor/setup');

        $setupResponse->assertOk()
            ->assertJsonStructure(['secret', 'formatted_secret', 'otpauth_uri', 'qr_svg']);

        $secret = $setupResponse->json('secret');

        // 2. Confirm with invalid code fails
        $this->actingAs($user)
            ->postJson('/api/profile/two-factor/confirm', ['code' => '000000'])
            ->assertStatus(422);

        // 3. Confirm with valid TOTP code succeeds and returns 8 recovery codes
        $totp = app(TotpService::class);
        $validCode = $totp->codeAt($secret, time());

        $confirmResponse = $this->actingAs($user)
            ->postJson('/api/profile/two-factor/confirm', ['code' => $validCode]);

        $confirmResponse->assertOk()
            ->assertJsonPath('two_factor_enabled', true);

        $recoveryCodes = $confirmResponse->json('recovery_codes');
        $this->assertCount(8, $recoveryCodes);

        // Secret and recovery codes must never leak on /auth/me or /profile
        $me = $this->actingAs($user)->getJson('/api/auth/me')->assertOk();
        $this->assertArrayNotHasKey('two_factor_secret', $me->json('user'));
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $me->json('user'));
        $this->assertTrue($me->json('user.two_factor_enabled'));

        // 4. Logout and test 2FA login challenge with recovery code
        $this->actingAs($user)->postJson('/api/auth/logout')->assertOk();

        $loginResponse = $this->postJson('/api/auth/login', [
            'login' => $user->email,
            'password' => 'SecretPass123!',
        ]);

        $loginResponse->assertOk()
            ->assertJsonPath('two_factor_required', true);

        $this->assertGuest();

        // Challenge with recovery code
        $firstRecovery = $recoveryCodes[0];
        $this->postJson('/api/auth/two-factor-challenge', [
            'recovery_code' => $firstRecovery,
        ])->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this->assertAuthenticatedAs($user);

        // Reusing the same recovery code must fail
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', [
            'login' => $user->email,
            'password' => 'SecretPass123!',
        ])->assertOk()->assertJsonPath('two_factor_required', true);

        $this->postJson('/api/auth/two-factor-challenge', [
            'recovery_code' => $firstRecovery,
        ])->assertStatus(422);

        // Complete login with second recovery code
        $this->postJson('/api/auth/two-factor-challenge', [
            'recovery_code' => $recoveryCodes[1],
        ])->assertOk();

        // 5. Regenerate recovery codes
        $regen = $this->actingAs($user)
            ->postJson('/api/profile/two-factor/recovery-codes/regenerate', [
                'password' => 'SecretPass123!',
            ])
            ->assertOk();

        $newCodes = $regen->json('recovery_codes');
        $this->assertCount(8, $newCodes);
        $this->assertNotEquals($recoveryCodes, $newCodes);

        // 6. Disable 2FA using password + recovery code
        $this->actingAs($user)
            ->deleteJson('/api/profile/two-factor', [
                'password' => 'SecretPass123!',
                'code' => $newCodes[0],
            ])
            ->assertOk()
            ->assertJsonPath('two_factor_enabled', false);

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_admin_can_enforce_mandatory_2fa_for_all_users_and_specific_groups(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        $vipPlan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip',
            'description' => 'Gold VIP plan',
            'features' => [],
            'monthly_price' => 100,
            'yearly_price' => 1000,
            'is_active' => true,
        ]);

        $vipUser = User::factory()->create([
            'role' => 'user',
            'vip_status' => 'active',
            'vip_plan_id' => $vipPlan->id,
            'vip_expires_at' => now()->addMonth(),
        ]);

        $standardUser = User::factory()->create([
            'role' => 'user',
            'vip_status' => 'none',
        ]);

        $editorRole = Role::create([
            'name' => 'Editör',
            'slug' => 'editor',
            'hierarchy_level' => 50,
            'is_system' => false,
        ]);
        $editorUser = User::factory()->create(['role' => 'admin', 'admin_status' => 'active']);
        $editorUser->roles()->attach($editorRole->id);

        // 1. Admin enables mandatory 2FA only for specific VIP plan & Role
        $this->actingAs($admin)
            ->putJson('/api/admin/system/site-settings', [
                'two_factor_policy' => [
                    'mode' => 'groups',
                    'all_vip' => false,
                    'standard_users' => false,
                    'vip_plan_ids' => [$vipPlan->id],
                    'role_ids' => [$editorRole->id],
                ],
            ])
            ->assertOk();

        // Standard user is NOT forced
        $this->actingAs($standardUser)
            ->getJson('/api/favorites')
            ->assertOk();

        // VIP user IS forced (423 Locked until 2FA setup)
        $this->actingAs($vipUser)
            ->getJson('/api/favorites')
            ->assertStatus(423)
            ->assertJsonPath('two_factor_setup_required', true);

        // Editor role user IS forced
        $this->actingAs($editorUser)
            ->getJson('/api/favorites')
            ->assertStatus(423)
            ->assertJsonPath('two_factor_setup_required', true);

        // VIP user can still access 2FA setup endpoints!
        $setup = $this->actingAs($vipUser)
            ->postJson('/api/profile/two-factor/setup')
            ->assertOk();

        $totp = app(TotpService::class);
        $code = $totp->codeAt($setup->json('secret'), time());

        $this->actingAs($vipUser)
            ->postJson('/api/profile/two-factor/confirm', ['code' => $code])
            ->assertOk();

        // Now VIP user can access /api/favorites
        $this->actingAs($vipUser)
            ->getJson('/api/favorites')
            ->assertOk();

        // VIP user CANNOT disable 2FA while policy requires it
        $this->actingAs($vipUser)
            ->deleteJson('/api/profile/two-factor', [
                'password' => 'password',
                'code' => '123456',
            ])
            ->assertStatus(403)
            ->assertJsonPath('required_by_policy', true);

        // 2. Admin can reset a user's 2FA
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$vipUser->id}/reset-two-factor")
            ->assertOk();

        $this->assertFalse($vipUser->fresh()->hasTwoFactorEnabled());

        // 3. Admin can also enforce for all_users
        app(SiteSettingsService::class)->update([
            'two_factor_policy' => [
                'mode' => 'all_users',
                'all_vip' => false,
                'standard_users' => false,
                'vip_plan_ids' => [],
                'role_ids' => [],
            ],
        ]);

        $this->actingAs($standardUser)
            ->getJson('/api/favorites')
            ->assertStatus(423);
    }

    public function test_artisan_command_resets_user_2fa_by_id_email_or_username(): void
    {
        $user = User::factory()->create([
            'name' => 'TestMember',
            'email' => 'member@example.com',
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['AAAAA-BBBBB'],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_slice' => 123456,
        ]);

        $this->assertTrue($user->hasTwoFactorEnabled());

        $this->artisan('users:reset-2fa', ['user' => 'member@example.com'])
            ->assertSuccessful();

        $fresh = $user->fresh();
        $this->assertFalse($fresh->hasTwoFactorEnabled());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertNull($fresh->two_factor_last_used_slice);

        // User can re-enable 2FA afterwards
        $this->actingAs($fresh)
            ->postJson('/api/profile/two-factor/setup')
            ->assertOk()
            ->assertJsonStructure(['secret', 'qr_svg']);

        // Missing user fails gracefully
        $this->artisan('users:reset-2fa', ['user' => 'nonexistent@example.com'])
            ->assertFailed();
    }

    public function test_user_can_enable_login_and_disable_email_2fa(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'password' => 'SecretPass123!',
            'role' => 'user',
        ]);

        // 1. Setup email 2FA
        $this->actingAs($user)
            ->postJson('/api/profile/two-factor/setup', ['method' => 'email'])
            ->assertOk()
            ->assertJsonPath('method', 'email');

        $setupCode = null;
        Notification::assertSentTo($user, TwoFactorCodeNotification::class, function (TwoFactorCodeNotification $notification) use (&$setupCode): bool {
            if ($notification->purpose === 'setup') {
                $setupCode = $notification->code;

                return true;
            }

            return false;
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $setupCode);

        // 2. Confirm email 2FA
        $this->actingAs($user)
            ->postJson('/api/profile/two-factor/confirm', ['code' => $setupCode])
            ->assertOk()
            ->assertJsonPath('two_factor_enabled', true)
            ->assertJsonPath('method', 'email');

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertSame('email', $user->fresh()->resolvedTwoFactorMethod());

        // 3. Logout and login triggers email OTP
        $this->actingAs($user)->postJson('/api/auth/logout')->assertOk();

        Notification::fake();

        $this->postJson('/api/auth/login', [
            'login' => $user->email,
            'password' => 'SecretPass123!',
        ])->assertOk()
            ->assertJsonPath('two_factor_required', true)
            ->assertJsonPath('method', 'email');

        $loginCode = null;
        Notification::assertSentTo($user, TwoFactorCodeNotification::class, function (TwoFactorCodeNotification $notification) use (&$loginCode): bool {
            if ($notification->purpose === 'login') {
                $loginCode = $notification->code;

                return true;
            }

            return false;
        });

        $this->postJson('/api/auth/two-factor-challenge', [
            'code' => $loginCode,
        ])->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.two_factor_method', 'email');

        // 4. Request disable code & disable email 2FA
        Notification::fake();
        $user->forceFill(['two_factor_email_sent_at' => now()->subMinutes(2)])->saveQuietly();

        $this->actingAs($user)
            ->postJson('/api/profile/two-factor/disable-code')
            ->assertOk();

        $disableCode = null;
        Notification::assertSentTo($user, TwoFactorCodeNotification::class, function (TwoFactorCodeNotification $notification) use (&$disableCode): bool {
            if ($notification->purpose === 'disable') {
                $disableCode = $notification->code;

                return true;
            }

            return false;
        });

        $this->actingAs($user)
            ->deleteJson('/api/profile/two-factor', [
                'password' => 'SecretPass123!',
                'code' => $disableCode,
            ])
            ->assertOk()
            ->assertJsonPath('two_factor_enabled', false);

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }
}
