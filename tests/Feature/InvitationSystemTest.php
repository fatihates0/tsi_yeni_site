<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\InvitationAuditLog;
use App\Models\InvitationGroupRule;
use App\Models\InvitationRedemption;
use App\Models\InvitationSetting;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\Invitation\InvitationBalanceService;
use App\Services\Invitation\InvitationService;
use App\Services\Invitation\InvitationSettingsService;
use App\Services\Invitation\InvitationVipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InvitationSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function createUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'user_'.uniqid(),
            'email' => uniqid('u_').'@example.com',
            'password' => Hash::make('password123'),
            'role' => 'user',
            'account_status' => 'active',
        ], $overrides));
    }

    private function createSuperAdmin(): User
    {
        return $this->createUser([
            'name' => 'superadmin_'.uniqid(),
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);
    }

    public function test_open_invite_only_and_closed_registration_modes_work_as_specified(): void
    {
        $admin = $this->createSuperAdmin();
        $settingsService = app(InvitationSettingsService::class);
        $invitationService = app(InvitationService::class);

        // 1. Open mode: allows registration without code, rejects invalid code
        $settingsService->update(['registration_mode' => InvitationSetting::MODE_OPEN], $admin, 'test open');

        $this->postJson('/api/auth/register', [
            'name' => 'OpenUserOne',
            'email' => 'open1@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
        ])->assertStatus(201);

        $this->postJson('/api/auth/register', [
            'name' => 'OpenUserBadCode',
            'email' => 'openbad@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => 'TSI-INVALID',
        ])->assertStatus(422);

        // 2. Invite-only mode: rejects missing code, accepts valid TSI- code
        $settingsService->update(['registration_mode' => InvitationSetting::MODE_INVITE_ONLY], $admin, 'test invite only');

        $this->postJson('/api/auth/register', [
            'name' => 'NoInviteUser',
            'email' => 'noinv@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
        ])->assertStatus(422);

        $created = $invitationService->createForAdmin($admin, ['max_uses' => 1]);
        $rawCode = $created['raw_code'];
        $this->assertMatchesRegularExpression('/^TSI-[A-F0-9]{32}$/', $rawCode);

        // Normalized lowercase + spaces should succeed
        $this->postJson('/api/auth/register', [
            'name' => 'InvitedUserOne',
            'email' => 'invited1@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => '  '.strtolower($rawCode).'  ',
        ])->assertStatus(201);

        $invitedUser = User::where('email', 'invited1@example.com')->firstOrFail();
        $this->assertDatabaseHas('invitation_redemptions', [
            'invitation_id' => $created['invitation']->id,
            'invited_user_id' => $invitedUser->id,
        ]);

        // Re-using single-use code fails
        $this->postJson('/api/auth/register', [
            'name' => 'InvitedUserTwo',
            'email' => 'invited2@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $rawCode,
        ])->assertStatus(422);

        // 3. Closed mode: rejects even valid code, existing login still works
        $settingsService->update(['registration_mode' => InvitationSetting::MODE_CLOSED], $admin, 'test closed');
        $freshAdminInvite = $invitationService->createForAdmin($admin, ['max_uses' => 1]);

        $this->postJson('/api/auth/register', [
            'name' => 'ClosedUser',
            'email' => 'closed@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $freshAdminInvite['raw_code'],
        ])->assertStatus(422);

        $this->postJson('/api/auth/login', [
            'login' => 'invited1@example.com',
            'password' => 'secret123',
        ])->assertStatus(200);
    }

    public function test_user_balance_limits_and_multi_use_capacity_are_enforced(): void
    {
        $admin = $this->createSuperAdmin();
        $user = $this->createUser(['name' => 'InviterAlpha']);
        $settingsService = app(InvitationSettingsService::class);
        $balanceService = app(InvitationBalanceService::class);
        $invitationService = app(InvitationService::class);

        $settingsService->update([
            'generation_enabled' => true,
            'registration_mode' => InvitationSetting::MODE_INVITE_ONLY,
            'max_active_invitations_per_user' => 2,
        ], $admin, 'enable generation');

        // Zero balance -> cannot generate
        $this->actingAs($user)->postJson('/api/invitations')->assertStatus(422);

        // Grant 3 quota
        $balanceService->grant($user, 3, $admin, 'Test hak tanımlama');
        $balance = $balanceService->getOrCreateBalance($user);
        $this->assertSame(3, $balance->available);

        // Generate 2 invitations (reaches max_active_invitations_per_user = 2)
        $res1 = $this->actingAs($user)->postJson('/api/invitations')->assertStatus(201)->json();
        $res2 = $this->actingAs($user)->postJson('/api/invitations')->assertStatus(201)->json();
        $this->assertMatchesRegularExpression('/^TSI-[A-F0-9]{32}$/', $res1['raw_code']);

        // 3rd active invitation blocked by active limit
        $this->actingAs($user)->postJson('/api/invitations')->assertStatus(422);

        $balance->refresh();
        $this->assertSame(1, $balance->available);
        $this->assertSame(2, $balance->reserved);
        $this->assertSame(0, $balance->consumed);

        // Register using first invitation -> reserved becomes 1, consumed becomes 1
        $this->postJson('/api/auth/register', [
            'name' => 'ChainMemberOne',
            'email' => 'chain1@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $res1['raw_code'],
        ])->assertStatus(201);

        $balance->refresh();
        $this->assertSame(1, $balance->available);
        $this->assertSame(1, $balance->reserved);
        $this->assertSame(1, $balance->consumed);

        // Multi-use admin invite (max_uses = 2)
        $multi = $invitationService->createForAdmin($admin, ['max_uses' => 2]);
        $this->postJson('/api/auth/register', [
            'name' => 'MultiOne',
            'email' => 'multi1@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $multi['raw_code'],
        ])->assertStatus(201);

        $multiInv = Invitation::findOrFail($multi['invitation']->id);
        $this->assertSame(Invitation::STATUS_PARTIALLY_USED, $multiInv->status);

        $this->postJson('/api/auth/register', [
            'name' => 'MultiTwo',
            'email' => 'multi2@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $multi['raw_code'],
        ])->assertStatus(201);

        $multiInv->refresh();
        $this->assertSame(Invitation::STATUS_USED, $multiInv->status);

        // 3rd attempt fails
        $this->postJson('/api/auth/register', [
            'name' => 'MultiThree',
            'email' => 'multi3@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $multi['raw_code'],
        ])->assertStatus(422);
    }

    public function test_revoke_and_expiry_refund_only_once_and_block_registration(): void
    {
        $admin = $this->createSuperAdmin();
        $user = $this->createUser(['name' => 'RefundTester']);
        $settingsService = app(InvitationSettingsService::class);
        $balanceService = app(InvitationBalanceService::class);
        $invitationService = app(InvitationService::class);

        $settingsService->update([
            'generation_enabled' => true,
            'registration_mode' => InvitationSetting::MODE_INVITE_ONLY,
            'refund_on_revoke' => true,
            'refund_on_expire' => true,
        ], $admin, 'enable');

        $balanceService->grant($user, 2, $admin, 'Initial 2');

        $inv1 = $invitationService->createForUser($user);
        $inv2 = $invitationService->createForUser($user);

        // Revoke inv1 via user endpoint
        $this->actingAs($user)->postJson("/api/invitations/{$inv1['invitation']->id}/revoke")->assertStatus(200);

        // Registration with revoked code fails
        $this->postJson('/api/auth/register', [
            'name' => 'RevokedTry',
            'email' => 'revokedtry@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $inv1['raw_code'],
        ])->assertStatus(422);

        // Expire inv2 manually and run expireDueInvitations twice
        $inv2['invitation']->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, $invitationService->expireDueInvitations());
        $this->assertSame(0, $invitationService->expireDueInvitations());

        $balance = $balanceService->getOrCreateBalance($user->fresh());
        $this->assertSame(2, $balance->available);
        $this->assertSame(0, $balance->reserved);
    }

    public function test_authorization_ownership_and_vip_grant_idempotency(): void
    {
        $admin = $this->createSuperAdmin();
        $userA = $this->createUser(['name' => 'OwnerA']);
        $userB = $this->createUser(['name' => 'OtherB']);

        $settingsService = app(InvitationSettingsService::class);
        $balanceService = app(InvitationBalanceService::class);
        $invitationService = app(InvitationService::class);
        $vipService = app(InvitationVipService::class);

        $settingsService->update([
            'generation_enabled' => true,
            'auto_vip_grant_enabled' => true,
        ], $admin, 'vip test');

        $balanceService->grant($userA, 1, $admin, 'Give 1');
        $invA = $invitationService->createForUser($userA);

        // User B cannot revoke User A's invitation
        $this->actingAs($userB)->postJson("/api/invitations/{$invA['invitation']->id}/revoke")->assertStatus(404);

        // Regular user cannot access admin endpoints
        $this->actingAs($userB)->getJson('/api/admin/invitations')->assertStatus(403);

        // VIP rule idempotency
        $plan = VipPlan::create([
            'name' => 'Gold VIP',
            'slug' => 'gold-vip-test',
            'description' => 'Gold VIP test plan',
            'features' => [],
            'monthly_price' => 100,
            'is_active' => true,
        ]);

        InvitationGroupRule::create([
            'name' => 'Gold Rule',
            'target_type' => 'vip_plan',
            'vip_plan_id' => $plan->id,
            'priority' => 10,
            'initial_grant' => 3,
            'periodic_grant' => 0,
            'period_days' => 30,
            'enabled' => true,
        ]);

        $vipService->handlePlanAssigned($userB, $plan, 'assigned', '2026-12-21');
        $vipService->handlePlanAssigned($userB, $plan, 'assigned', '2026-12-21');

        $balanceB = $balanceService->getOrCreateBalance($userB);
        $this->assertSame(3, $balanceB->available);
        $this->assertGreaterThan(0, InvitationAuditLog::count());
        $this->assertSame(0, InvitationRedemption::count());
    }

    public function test_admin_user_detail_shows_inviter_and_tree_endpoint_is_removed(): void
    {
        $admin = $this->createSuperAdmin();
        $inviter = $this->createUser(['name' => 'InviterUser', 'email' => 'inviter@example.com']);

        app(InvitationSettingsService::class)->update([
            'generation_enabled' => true,
            'registration_mode' => InvitationSetting::MODE_INVITE_ONLY,
        ], $admin, 'enable');

        app(InvitationBalanceService::class)->grant($inviter, 1, $admin, 'Grant 1');
        $inv = app(InvitationService::class)->createForUser($inviter);

        $registerRes = $this->postJson('/api/auth/register', [
            'name' => 'InvitedMember',
            'email' => 'invited@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'terms' => true,
            'invite_code' => $inv['raw_code'],
        ])->assertStatus(201)->json();

        $invitedUserId = $registerRes['user']['id'];

        $this->actingAs($admin)
            ->getJson('/api/admin/invitations/tree')
            ->assertStatus(404);

        $detail = $this->actingAs($admin)
            ->getJson("/api/admin/users/{$invitedUserId}")
            ->assertStatus(200)
            ->json('user');

        $this->assertSame('InvitedMember', $detail['name']);
        $this->assertSame($inviter->id, $detail['invited_by']['id']);
        $this->assertSame('InviterUser', $detail['invited_by']['name']);
        $this->assertSame($inv['invitation']->code_masked, $detail['used_invitation']['code_masked']);

        $this->actingAs($admin)
            ->putJson("/api/admin/users/{$invitedUserId}", [
                'name' => 'UpdatedMember',
                'email' => 'updated@example.com',
                'account_status' => 'pending_approval',
                'email_verified' => true,
                'password' => 'newpass123',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'UpdatedMember')
            ->assertJsonPath('data.email', 'updated@example.com')
            ->assertJsonPath('data.account_status', 'pending_approval');

        $updatedUser = User::findOrFail($invitedUserId);
        $this->assertNotNull($updatedUser->email_verified_at);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('newpass123', $updatedUser->password));
    }

    public function test_admin_can_grant_and_manage_single_user_invitation_balance(): void
    {
        $admin = $this->createSuperAdmin();
        $member = $this->createUser(['name' => 'SingleMember']);

        // Regular user cannot manage invitation balance
        $this->actingAs($member)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'grant',
                'amount' => 1,
            ])
            ->assertStatus(403);

        // Admin can grant 1 invitation to 1 member even without an explicit reason
        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'grant',
                'amount' => 1,
            ])
            ->assertStatus(200)
            ->assertJsonPath('balance.available', 1);

        // Admin can deduct, block, unblock, and reset
        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'grant',
                'amount' => 2,
                'reason' => 'Ek davetiye hakkı',
            ])
            ->assertStatus(200)
            ->assertJsonPath('balance.available', 3);

        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'deduct',
                'amount' => 1,
            ])
            ->assertStatus(200)
            ->assertJsonPath('balance.available', 2);

        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'block',
            ])
            ->assertStatus(200)
            ->assertJsonPath('balance.is_blocked', true);

        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'unblock',
            ])
            ->assertStatus(200)
            ->assertJsonPath('balance.is_blocked', false);

        $this->actingAs($admin)
            ->postJson("/api/admin/invitations/users/{$member->id}/balance", [
                'action' => 'reset',
            ])
            ->assertStatus(200)
            ->assertJsonPath('balance.available', 0);
    }

    public function test_admin_can_bulk_reset_all_users_invitation_balances(): void
    {
        $admin = $this->createSuperAdmin();
        $user1 = $this->createUser(['name' => 'BulkResetUser1']);
        $user2 = $this->createUser(['name' => 'BulkResetUser2']);
        $user3 = $this->createUser(['name' => 'BulkResetUser3']);

        $balanceService = app(InvitationBalanceService::class);
        $balanceService->grant($user1, 3, $admin, 'Test 1');
        $balanceService->grant($user2, 5, $admin, 'Test 2');

        $this->actingAs($admin)
            ->postJson('/api/admin/invitations/bulk-reset', [
                'target_type' => 'all_users',
                'reason' => 'Dönem sonu toplu sıfırlama',
                'preview' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('target_count', 2)
            ->assertJsonPath('total_to_reset', 8);

        $this->actingAs($admin)
            ->postJson('/api/admin/invitations/bulk-reset', [
                'target_type' => 'all_users',
                'reason' => 'Dönem sonu toplu sıfırlama',
                'preview' => false,
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.processed', 2)
            ->assertJsonPath('result.total_reset', 8);

        $this->assertSame(0, $balanceService->getOrCreateBalance($user1)->available);
        $this->assertSame(0, $balanceService->getOrCreateBalance($user2)->available);
        $this->assertSame(0, $balanceService->getOrCreateBalance($user3)->available);
    }
}
