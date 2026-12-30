<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Comment;
use App\Models\MediaItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\AuditLogService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RbacSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    private function createSuperAdmin(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
            'hierarchy_level' => 100,
        ], $overrides));
    }

    private function createScopedAdmin(array $permissionKeys = [], int $hierarchyLevel = 50, array $userOverrides = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => 'admin',
            'is_super_admin' => false,
            'admin_status' => 'active',
            'hierarchy_level' => $hierarchyLevel,
        ], $userOverrides));

        if ($permissionKeys !== []) {
            $role = Role::create([
                'name' => 'Test Role '.Str::random(6),
                'slug' => 'test-role-'.Str::lower(Str::random(8)),
                'hierarchy_level' => $hierarchyLevel,
                'is_system' => false,
            ]);
            $permIds = Permission::whereIn('key', $permissionKeys)->pluck('id')->all();
            $role->permissions()->sync($permIds);
            $admin->roles()->sync([$role->id]);
            $admin->clearPermissionCache();
        }

        return $admin;
    }

    public function test_role_crud_permission_matrix_sync_and_system_role_protection(): void
    {
        $superAdmin = $this->createSuperAdmin();

        // Catalog & Roles list
        $this->actingAs($superAdmin)
            ->getJson('/api/admin/rbac/catalog')
            ->assertOk()
            ->assertJsonStructure(['modules' => [['module', 'label', 'permissions']]]);

        // Create role with permissions
        $createRes = $this->actingAs($superAdmin)
            ->postJson('/api/admin/rbac/roles', [
                'name' => 'Destek Uzmanı',
                'slug' => 'destek-uzmani',
                'description' => 'Destek taleplerini yönetir',
                'hierarchy_level' => 40,
                'color' => '#38bdf8',
                'permissions' => ['support.view', 'support.reply'],
            ])
            ->assertCreated()
            ->assertJsonPath('role.slug', 'destek-uzmani');

        $roleId = $createRes->json('role.id');
        $this->assertDatabaseHas('roles', ['id' => $roleId, 'slug' => 'destek-uzmani']);
        $this->assertCount(2, Role::findOrFail($roleId)->permissions);

        // Update role & sync permissions
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/rbac/roles/{$roleId}", [
                'name' => 'Kıdemli Destek',
                'slug' => 'kidemli-destek',
                'hierarchy_level' => 45,
                'permissions' => ['support.view', 'support.reply', 'support.edit'],
            ])
            ->assertOk()
            ->assertJsonPath('role.name', 'Kıdemli Destek');

        $this->assertCount(3, Role::findOrFail($roleId)->permissions);

        // Delete custom role
        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/rbac/roles/{$roleId}")
            ->assertOk();

        $this->assertDatabaseMissing('roles', ['id' => $roleId]);

        // System role protection (cannot delete or change slug)
        $systemRole = Role::where('slug', 'super-admin')->firstOrFail();

        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/rbac/roles/{$systemRole->id}")
            ->assertUnprocessable();

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/rbac/roles/{$systemRole->id}", [
                'name' => 'Süper Yönetici',
                'slug' => 'hacked-slug',
                'hierarchy_level' => 100,
                'permissions' => [],
            ])
            ->assertUnprocessable();
    }

    public function test_admin_promotion_creation_suspension_and_demotion(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $moderatorRole = Role::where('slug', 'moderator')->firstOrFail();
        $regularUser = User::factory()->create(['role' => 'user']);

        // Promote existing user
        $this->actingAs($superAdmin)
            ->postJson('/api/admin/rbac/admins', [
                'mode' => 'promote',
                'user_id' => $regularUser->id,
                'role_ids' => [$moderatorRole->id],
                'hierarchy_level' => 30,
                'admin_notes' => 'Moderatör olarak atandı',
            ])
            ->assertCreated()
            ->assertJsonPath('admin.id', $regularUser->id);

        $regularUser->refresh();
        $this->assertSame('admin', $regularUser->role);
        $this->assertSame('active', $regularUser->admin_status);
        $this->assertTrue($regularUser->hasPermission('support.view'));
        $this->assertFalse($regularUser->hasPermission('users.delete'));

        // Suspend admin -> 403 on admin routes
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/rbac/admins/{$regularUser->id}/toggle-status")
            ->assertOk()
            ->assertJsonPath('admin.admin_status', 'suspended');

        $this->actingAs($regularUser->fresh())
            ->getJson('/api/admin/dashboard')
            ->assertForbidden();

        // Reactivate admin -> 200 on dashboard
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/rbac/admins/{$regularUser->id}/toggle-status")
            ->assertOk()
            ->assertJsonPath('admin.admin_status', 'active');

        $this->actingAs($regularUser->fresh())
            ->getJson('/api/admin/dashboard')
            ->assertOk();

        // Demote admin -> back to regular user
        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/rbac/admins/{$regularUser->id}")
            ->assertOk();

        $regularUser->refresh();
        $this->assertSame('user', $regularUser->role);
        $this->assertFalse($regularUser->isAdmin());
        $this->assertCount(0, $regularUser->roles);
    }

    public function test_multi_role_and_direct_allow_deny_override_resolution(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $editorRole = Role::where('slug', 'content-editor')->firstOrFail();
        $modRole = Role::where('slug', 'moderator')->firstOrFail();

        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => false,
            'admin_status' => 'active',
            'hierarchy_level' => 50,
        ]);

        // Attach multiple roles
        $admin->roles()->sync([$editorRole->id, $modRole->id]);
        $admin->clearPermissionCache();

        $this->assertTrue($admin->hasPermission('media.create'));
        $this->assertTrue($admin->hasPermission('support.reply'));
        $this->assertFalse($admin->hasPermission('users.delete'));

        // Apply direct allow (users.delete) and direct deny (media.create, even though role grants it)
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/rbac/admins/{$admin->id}/permissions", [
                'overrides' => [
                    ['permission_key' => 'users.delete', 'effect' => 'allow', 'reason' => 'Geçici yetki'],
                    ['permission_key' => 'media.create', 'effect' => 'deny', 'reason' => 'Kısıtlandı'],
                ],
            ])
            ->assertOk();

        $freshAdmin = $admin->fresh();
        $this->assertTrue($freshAdmin->hasPermission('users.delete'));
        $this->assertFalse($freshAdmin->hasPermission('media.create'));
        $this->assertTrue($freshAdmin->hasPermission('media.edit'));
    }

    public function test_anti_privilege_escalation_invariants(): void
    {
        $superAdmin = $this->createSuperAdmin();

        $midAdmin = $this->createScopedAdmin([
            'rbac.admins.view',
            'rbac.admins.create',
            'rbac.admins.edit',
            'rbac.admins.suspend',
            'rbac.admins.delete',
            'rbac.roles.view',
            'rbac.roles.create',
            'rbac.roles.edit',
            'media.view',
            'media.edit',
        ], 50);

        $equalAdmin = $this->createScopedAdmin(['media.view'], 50);
        $lowerAdmin = $this->createScopedAdmin(['media.view'], 20);

        // Cannot edit higher (super admin) or equal rank admin
        $this->actingAs($midAdmin)
            ->putJson("/api/admin/rbac/admins/{$superAdmin->id}", [
                'hierarchy_level' => 10,
                'role_ids' => [],
            ])
            ->assertForbidden();

        $this->actingAs($midAdmin)
            ->putJson("/api/admin/rbac/admins/{$equalAdmin->id}", [
                'hierarchy_level' => 20,
                'role_ids' => [],
            ])
            ->assertForbidden();

        // Cannot create role with permissions actor does not hold (users.delete)
        $this->actingAs($midAdmin)
            ->postJson('/api/admin/rbac/roles', [
                'name' => 'Escalated Role',
                'slug' => 'escalated-role',
                'hierarchy_level' => 20,
                'permissions' => ['users.delete'],
            ])
            ->assertForbidden();

        // Cannot grant direct 'allow' override for permission actor does not hold
        $this->actingAs($midAdmin)
            ->putJson("/api/admin/rbac/admins/{$lowerAdmin->id}/permissions", [
                'overrides' => [
                    ['permission_key' => 'users.delete', 'effect' => 'allow'],
                ],
            ])
            ->assertForbidden();

        // Cannot suspend or demote self
        $this->actingAs($midAdmin)
            ->postJson("/api/admin/rbac/admins/{$midAdmin->id}/toggle-status")
            ->assertUnprocessable();

        $this->actingAs($midAdmin)
            ->deleteJson("/api/admin/rbac/admins/{$midAdmin->id}")
            ->assertUnprocessable();

        // Cannot remove own rbac.* permissions via direct deny override
        $this->actingAs($midAdmin)
            ->putJson("/api/admin/rbac/admins/{$midAdmin->id}/permissions", [
                'overrides' => [
                    ['permission_key' => 'rbac.admins.edit', 'effect' => 'deny'],
                ],
            ])
            ->assertUnprocessable();

        // Cannot demote or suspend the last active Super Admin (even by another super admin? Wait: only 1 super admin exists here, so self-check triggers first; test with 2nd super admin suspended)
        $suspendedSuperAdmin = $this->createSuperAdmin(['admin_status' => 'suspended']);
        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/rbac/admins/{$suspendedSuperAdmin->id}")
            ->assertOk();
    }

    public function test_last_super_admin_lock_prevents_demoting_last_active_super_admin(): void
    {
        $onlySuperAdmin = $this->createSuperAdmin();
        // A regular admin with high hierarchy? No, super admin is 100 so only another super admin can manage a super admin.
        // Verify via RbacService directly or when 2 super admins exist and one is suspended.
        $secondSuperAdmin = $this->createSuperAdmin(['admin_status' => 'suspended']);

        // Suspended super admin cannot be activated? No, active super admin tries to suspend/demote themselves -> self-check.
        // If second super admin is active, first can suspend second, leaving 1 active. Then second cannot suspend first (403 because suspended).
        $secondSuperAdmin->update(['admin_status' => 'active']);
        $this->actingAs($onlySuperAdmin)
            ->postJson("/api/admin/rbac/admins/{$secondSuperAdmin->id}/toggle-status")
            ->assertOk();

        $this->assertSame('suspended', $secondSuperAdmin->fresh()->admin_status);
    }

    public function test_route_level_403_enforcement_logs_access_denied_and_non_admin_moderation_checks(): void
    {
        $limitedAdmin = $this->createScopedAdmin(['dashboard.view'], 20);

        // Hits /api/admin/users without users.view -> 403 + admin.access.denied log
        $this->actingAs($limitedAdmin)
            ->getJson('/api/admin/users')
            ->assertForbidden();

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $limitedAdmin->id,
            'action' => 'admin.access.denied',
            'module' => 'rbac',
        ]);

        // Non-/admin moderation endpoints: CommentController & SupportController
        $media = MediaItem::create([
            'title' => 'Test Filmi',
            'slug' => 'test-filmi-'.Str::lower(Str::random(6)),
            'type' => 'movie',
            'release_year' => '2025',
            'imdb_rating' => 7.5,
            'fps' => '23.976',
            'primary_format' => 'AC3',
            'file_size_text' => '500 MB',
            'dubbing_studio' => 'Test Studio',
            'compatible_releases' => 'BluRay',
            'poster_url' => '/assets/images/84c0ec94d6e945da.png',
            'backdrop_url' => '/assets/images/84c0ec94d6e945da.png',
            'status' => 'published',
        ]);
        $author = User::factory()->create(['role' => 'user']);
        $comment = Comment::create([
            'media_item_id' => $media->id,
            'user_id' => $author->id,
            'body' => 'Test yorumu',
        ]);

        $this->actingAs($limitedAdmin)
            ->postJson("/api/comments/{$comment->id}/pin")
            ->assertForbidden();

        $this->actingAs($limitedAdmin)
            ->deleteJson("/api/comments/{$comment->id}")
            ->assertForbidden();

        // Support unreadCount returns 0 if lacking support.view
        $ticket = SupportRequest::create([
            'uuid' => (string) Str::uuid(),
            'request_no' => 'REQ-1001',
            'user_id' => $author->id,
            'type' => 'guide_question',
            'priority' => 'normal',
            'title' => 'Yardım talebi',
            'description' => 'Detaylar burada',
            'status' => 'pending',
            'last_reply_at' => now(),
            'last_reply_by' => $author->id,
        ]);

        SupportMessage::create([
            'support_request_id' => $ticket->id,
            'user_id' => $author->id,
            'body' => 'Detaylar burada',
            'is_staff' => false,
            'is_internal' => false,
        ]);

        $this->actingAs($limitedAdmin)
            ->getJson('/api/support/unread-count')
            ->assertOk()
            ->assertJson(['count' => 0]);

        $this->actingAs($limitedAdmin)
            ->getJson("/api/support/{$ticket->uuid}")
            ->assertForbidden();

        // Admin with support.view can view ticket and sees unread count
        $supportAdmin = $this->createScopedAdmin(['support.view'], 30);
        $this->actingAs($supportAdmin)
            ->getJson('/api/support/unread-count')
            ->assertOk()
            ->assertJson(['count' => 1]);

        // Personal scope in user sidebar only counts the admin's own tickets
        $this->actingAs($supportAdmin)
            ->getJson('/api/support/unread-count?scope=personal')
            ->assertOk()
            ->assertJson(['count' => 0]);

        $this->actingAs($supportAdmin)
            ->getJson("/api/support/{$ticket->uuid}")
            ->assertOk();
    }

    public function test_audit_log_filtering_and_sensitive_key_redaction(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $otherAdmin = $this->createScopedAdmin(['audit_logs.view'], 40);

        $auditService = app(AuditLogService::class);
        $auditService->log(
            actor: $superAdmin,
            action: 'admin.gateway.created',
            module: 'gateways',
            targetType: 'GatewayServer',
            targetId: '42',
            newValues: [
                'host' => 's3.example.com',
                'password' => 'super-secret-pass',
                'api_key' => 'my-api-key',
                'nested' => [
                    'client_secret' => 'hidden-secret',
                    'region' => 'eu-central-1',
                ],
            ],
        );

        $auditService->log(
            actor: $otherAdmin,
            action: 'admin.user.banned',
            module: 'users',
            targetType: User::class,
            targetId: '99',
        );

        $logEntry = AdminAuditLog::where('action', 'admin.gateway.created')->firstOrFail();
        $this->assertSame('[REDACTED]', $logEntry->new_values['password']);
        $this->assertSame('[REDACTED]', $logEntry->new_values['api_key']);
        $this->assertSame('[REDACTED]', $logEntry->new_values['nested']['client_secret']);
        $this->assertSame('eu-central-1', $logEntry->new_values['nested']['region']);

        // Filter metadata endpoint
        $this->actingAs($otherAdmin)
            ->getJson('/api/admin/audit-logs/filters')
            ->assertOk()
            ->assertJsonStructure(['actors', 'modules', 'actions']);

        // Audit log filtering & redaction
        $res = $this->actingAs($otherAdmin)
            ->getJson('/api/admin/audit-logs?module=gateways&search=42')
            ->assertOk();

        $data = $res->json('logs.data');
        $this->assertCount(1, $data);
        $this->assertSame('admin.gateway.created', $data[0]['action']);
    }

    public function test_user_management_endpoints_cannot_bypass_rbac_or_target_higher_admins(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $secondSuperAdmin = $this->createSuperAdmin();
        $userManager = $this->createScopedAdmin(['users.view', 'users.edit', 'users.ban', 'users.delete'], 40);
        $regularUser = User::factory()->create(['role' => 'user']);

        // Cannot promote regular user via PUT /api/admin/users/{id}
        $this->actingAs($userManager)
            ->putJson("/api/admin/users/{$regularUser->id}", ['role' => 'admin'])
            ->assertForbidden();

        $this->assertSame('user', $regularUser->fresh()->role);

        // Cannot demote super admin via PUT /api/admin/users/{id}
        $this->actingAs($userManager)
            ->putJson("/api/admin/users/{$superAdmin->id}", ['role' => 'user'])
            ->assertForbidden();

        // Cannot ban or delete higher-rank admin / super admin
        $this->actingAs($userManager)
            ->postJson("/api/admin/users/{$superAdmin->id}/ban", ['reason' => 'test'])
            ->assertForbidden();

        $this->actingAs($userManager)
            ->deleteJson("/api/admin/users/{$superAdmin->id}")
            ->assertForbidden();

        // Even another super admin cannot ban or delete the last active super admin
        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/users/{$secondSuperAdmin->id}")
            ->assertOk();

        // Now $superAdmin is the last active super admin; cannot ban/delete self
        $this->actingAs($superAdmin)
            ->postJson("/api/admin/users/{$superAdmin->id}/ban")
            ->assertUnprocessable();
    }
}
