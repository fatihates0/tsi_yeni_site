<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\AuditLogService;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminRbacController extends Controller
{
    public function __construct(
        private readonly RbacService $rbac,
        private readonly AuditLogService $auditLog,
    ) {}

    public function catalog(): JsonResponse
    {
        $permissionsByModule = Permission::query()
            ->orderBy('id')
            ->get()
            ->groupBy('module');

        $modules = [];

        foreach (config('rbac.modules', []) as $moduleKey => $moduleConfig) {
            $modules[] = [
                'module' => $moduleKey,
                'label' => $moduleConfig['label'] ?? $moduleKey,
                'permissions' => $permissionsByModule->get($moduleKey, collect())->values(),
            ];
        }

        foreach ($permissionsByModule as $moduleKey => $perms) {
            if (! array_key_exists($moduleKey, config('rbac.modules', []))) {
                $modules[] = [
                    'module' => $moduleKey,
                    'label' => $moduleKey,
                    'permissions' => $perms->values(),
                ];
            }
        }

        return response()->json([
            'modules' => $modules,
        ]);
    }

    public function roles(): JsonResponse
    {
        $roles = Role::query()
            ->with('permissions:id,key,module,label,is_sensitive')
            ->withCount('users')
            ->orderByDesc('hierarchy_level')
            ->orderBy('id')
            ->get();

        return response()->json([
            'roles' => $roles,
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/', 'unique:roles,slug'],
            'description' => ['nullable', 'string', 'max:1000'],
            'hierarchy_level' => ['required', 'integer', 'min:1', 'max:100'],
            'color' => ['nullable', 'string', 'max:20'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,key'],
        ]);

        $slug = trim((string) ($validated['slug'] ?? ''));
        if ($slug === '') {
            $slug = Str::slug($validated['name']);
        }

        if ($slug === '' || Role::query()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages([
                'slug' => ['Geçerli ve benzersiz bir rol kısa adı (slug) girin.'],
            ]);
        }

        $permissionKeys = array_values(array_unique($validated['permissions'] ?? []));
        $hierarchyLevel = (int) $validated['hierarchy_level'];

        $this->rbac->assertCanAssignHierarchyLevel($actor, $hierarchyLevel);
        $this->rbac->assertCanGrantPermissions($actor, $permissionKeys);

        $role = DB::transaction(function () use ($validated, $slug, $hierarchyLevel, $permissionKeys): Role {
            $role = Role::create([
                'name' => $validated['name'],
                'slug' => $slug,
                'description' => $validated['description'] ?? null,
                'hierarchy_level' => $hierarchyLevel,
                'is_system' => false,
                'color' => $validated['color'] ?? '#f5c518',
            ]);

            if ($permissionKeys !== []) {
                $permissionIds = Permission::query()
                    ->whereIn('key', $permissionKeys)
                    ->pluck('id')
                    ->all();
                $role->permissions()->sync($permissionIds);
            }

            return $role;
        });

        $this->auditLog->log(
            actor: $actor,
            action: 'rbac.role.created',
            module: 'rbac',
            targetType: Role::class,
            targetId: $role->id,
            newValues: [
                'name' => $role->name,
                'slug' => $role->slug,
                'hierarchy_level' => $role->hierarchy_level,
                'permissions' => $permissionKeys,
            ],
            request: $request,
        );

        return response()->json([
            'role' => $role->load('permissions:id,key,module,label,is_sensitive')->loadCount('users'),
        ], 201);
    }

    public function updateRole(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $role = Role::query()->with('permissions:id,key')->findOrFail($id);

        $this->rbac->assertCanManageRole($actor, $role);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/', 'unique:roles,slug,'.$role->id],
            'description' => ['nullable', 'string', 'max:1000'],
            'hierarchy_level' => ['required', 'integer', 'min:1', 'max:100'],
            'color' => ['nullable', 'string', 'max:20'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,key'],
        ]);

        $newSlug = isset($validated['slug']) && trim((string) $validated['slug']) !== ''
            ? trim((string) $validated['slug'])
            : $role->slug;

        $this->rbac->assertRoleSlugChangeable($role, $newSlug);

        $hierarchyLevel = (int) $validated['hierarchy_level'];
        $this->rbac->assertCanAssignHierarchyLevel($actor, $hierarchyLevel);

        $permissionKeys = array_values(array_unique($validated['permissions'] ?? []));
        $this->rbac->assertCanGrantPermissions($actor, $permissionKeys);

        $oldValues = [
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'hierarchy_level' => $role->hierarchy_level,
            'color' => $role->color,
            'permissions' => $role->permissions->pluck('key')->values()->all(),
        ];

        DB::transaction(function () use ($role, $validated, $newSlug, $hierarchyLevel, $permissionKeys): void {
            $role->update([
                'name' => $validated['name'],
                'slug' => $role->is_system ? $role->slug : $newSlug,
                'description' => $validated['description'] ?? null,
                'hierarchy_level' => $role->is_system ? $role->hierarchy_level : $hierarchyLevel,
                'color' => $validated['color'] ?? $role->color,
            ]);

            $permissionIds = Permission::query()
                ->whereIn('key', $permissionKeys)
                ->pluck('id')
                ->all();
            $role->permissions()->sync($permissionIds);

            $role->users()->each(fn (User $user) => $user->clearPermissionCache());
        });

        $newValues = [
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'hierarchy_level' => $role->hierarchy_level,
            'color' => $role->color,
            'permissions' => $permissionKeys,
        ];

        $this->auditLog->log(
            actor: $actor,
            action: 'rbac.role.updated',
            module: 'rbac',
            targetType: Role::class,
            targetId: $role->id,
            oldValues: $oldValues,
            newValues: $newValues,
            request: $request,
        );

        return response()->json([
            'role' => $role->fresh()->load('permissions:id,key,module,label,is_sensitive')->loadCount('users'),
        ]);
    }

    public function destroyRole(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $role = Role::query()->with('permissions:id,key')->findOrFail($id);

        $this->rbac->assertRoleDeletable($role);
        $this->rbac->assertCanManageRole($actor, $role);

        $oldValues = [
            'name' => $role->name,
            'slug' => $role->slug,
            'hierarchy_level' => $role->hierarchy_level,
            'permissions' => $role->permissions->pluck('key')->values()->all(),
        ];

        DB::transaction(function () use ($role): void {
            $role->users()->each(fn (User $user) => $user->clearPermissionCache());
            $role->delete();
        });

        $this->auditLog->log(
            actor: $actor,
            action: 'rbac.role.deleted',
            module: 'rbac',
            targetType: Role::class,
            targetId: $id,
            oldValues: $oldValues,
            request: $request,
        );

        return response()->json([
            'message' => 'Rol silindi.',
        ]);
    }

    public function admins(Request $request): JsonResponse
    {
        $actor = $request->user();
        $search = trim((string) $request->query('search', ''));

        $adminsQuery = User::query()
            ->where('role', 'admin')
            ->with(['roles:id,name,slug,hierarchy_level,color,is_system'])
            ->withCount('directPermissions')
            ->orderByDesc('is_super_admin')
            ->orderByDesc('hierarchy_level')
            ->orderBy('id');

        if ($search !== '') {
            $adminsQuery->where(function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $admins = $adminsQuery->get()->map(function (User $admin): array {
            return [
                'id' => $admin->id,
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => $admin->role,
                'is_super_admin' => (bool) $admin->is_super_admin,
                'admin_status' => $admin->admin_status ?? 'active',
                'hierarchy_level' => $admin->effectiveHierarchyLevel(),
                'admin_notes' => $admin->admin_notes,
                'last_admin_login_at' => $admin->last_admin_login_at,
                'created_at' => $admin->created_at,
                'roles' => $admin->roles,
                'direct_permissions_count' => $admin->direct_permissions_count,
            ];
        });

        $assignableRoles = $this->getAssignableRolesFor($actor);

        return response()->json([
            'admins' => $admins,
            'assignable_roles' => $assignableRoles,
        ]);
    }

    public function usersLookup(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $users = User::query()
            ->where('role', '!=', 'admin')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($q) use ($search): void {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->select(['id', 'name', 'email', 'role', 'created_at'])
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json([
            'users' => $users,
        ]);
    }

    public function storeAdmin(Request $request): JsonResponse
    {
        $actor = $request->user();
        $mode = $request->input('mode', $request->filled('user_id') ? 'promote' : 'create');

        if ($mode === 'promote') {
            $validated = $request->validate([
                'user_id' => ['required', 'integer', 'exists:users,id'],
                'role_ids' => ['nullable', 'array'],
                'role_ids.*' => ['integer', 'exists:roles,id'],
                'hierarchy_level' => ['nullable', 'integer', 'min:1', 'max:100'],
                'is_super_admin' => ['nullable', 'boolean'],
                'admin_notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $target = User::query()->findOrFail($validated['user_id']);
            if ($target->role === 'admin') {
                throw ValidationException::withMessages([
                    'user_id' => ['Bu kullanıcı zaten yönetici yetkisine sahip.'],
                ]);
            }
        } else {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', 'min:8'],
                'role_ids' => ['nullable', 'array'],
                'role_ids.*' => ['integer', 'exists:roles,id'],
                'hierarchy_level' => ['nullable', 'integer', 'min:1', 'max:100'],
                'is_super_admin' => ['nullable', 'boolean'],
                'admin_notes' => ['nullable', 'string', 'max:1000'],
            ]);
            $target = null;
        }

        $isSuperAdmin = (bool) ($validated['is_super_admin'] ?? false);
        $hierarchyLevel = $isSuperAdmin ? 100 : (int) ($validated['hierarchy_level'] ?? 10);
        $roleIds = array_values(array_unique(array_map('intval', $validated['role_ids'] ?? [])));

        $this->rbac->assertCanAssignHierarchyLevel($actor, $hierarchyLevel, $isSuperAdmin);
        $this->rbac->assertCanGrantRoles($actor, $roleIds);

        $admin = DB::transaction(function () use ($mode, $target, $validated, $isSuperAdmin, $hierarchyLevel, $roleIds, $actor): User {
            if ($mode === 'promote' && $target !== null) {
                $target->update([
                    'role' => 'admin',
                    'is_super_admin' => $isSuperAdmin,
                    'admin_status' => 'active',
                    'hierarchy_level' => $hierarchyLevel,
                    'admin_notes' => $validated['admin_notes'] ?? null,
                ]);
                $admin = $target;
            } else {
                $admin = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                    'role' => 'admin',
                    'is_super_admin' => $isSuperAdmin,
                    'admin_status' => 'active',
                    'hierarchy_level' => $hierarchyLevel,
                    'admin_notes' => $validated['admin_notes'] ?? null,
                ]);
            }

            if ($roleIds !== []) {
                $syncData = [];
                foreach ($roleIds as $roleId) {
                    $syncData[$roleId] = ['assigned_by' => $actor->id];
                }
                $admin->roles()->sync($syncData);
            }

            $admin->clearPermissionCache();

            return $admin;
        });

        $this->auditLog->log(
            actor: $actor,
            action: $mode === 'promote' ? 'rbac.admin.promoted' : 'rbac.admin.created',
            module: 'rbac',
            targetType: User::class,
            targetId: $admin->id,
            newValues: [
                'name' => $admin->name,
                'email' => $admin->email,
                'is_super_admin' => $admin->is_super_admin,
                'hierarchy_level' => $admin->hierarchy_level,
                'role_ids' => $roleIds,
            ],
            request: $request,
        );

        return response()->json([
            'admin' => $admin->fresh()->load('roles:id,name,slug,hierarchy_level,color'),
        ], 201);
    }

    public function updateAdmin(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::query()->where('role', 'admin')->with('roles:id,name,slug')->findOrFail($id);

        if ($actor->id !== $target->id) {
            $this->rbac->assertCanManageUser($actor, $target);
        }

        $validated = $request->validate([
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
            'hierarchy_level' => ['required', 'integer', 'min:1', 'max:100'],
            'is_super_admin' => ['nullable', 'boolean'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $requestedSuperAdmin = array_key_exists('is_super_admin', $validated)
            ? (bool) $validated['is_super_admin']
            : (bool) $target->is_super_admin;

        if (! $actor->isSuperAdmin() && $requestedSuperAdmin !== (bool) $target->is_super_admin) {
            $this->rbac->assertCanAssignHierarchyLevel($actor, (int) $validated['hierarchy_level'], $requestedSuperAdmin);
        }

        if ($target->is_super_admin && ! $requestedSuperAdmin) {
            $this->rbac->assertNotSelf($actor, $target, 'Kendi Süper Yönetici yetkinizi kaldıramazsınız.');
            $this->rbac->assertNotLastSuperAdmin($target);
        }

        $hierarchyLevel = $requestedSuperAdmin ? 100 : (int) $validated['hierarchy_level'];

        if ($actor->id !== $target->id) {
            $this->rbac->assertCanAssignHierarchyLevel($actor, $hierarchyLevel, $requestedSuperAdmin);
        } elseif (! $actor->isSuperAdmin() && $hierarchyLevel > $actor->effectiveHierarchyLevel()) {
            $this->rbac->assertCanAssignHierarchyLevel($actor, $hierarchyLevel, false);
        }

        $roleIds = array_values(array_unique(array_map('intval', $validated['role_ids'] ?? [])));
        $this->rbac->assertCanGrantRoles($actor, $roleIds);
        $this->rbac->assertNotRemovingOwnRbacAccess($actor, $target, $roleIds, null);

        $oldValues = [
            'is_super_admin' => (bool) $target->is_super_admin,
            'hierarchy_level' => $target->hierarchy_level,
            'admin_notes' => $target->admin_notes,
            'role_ids' => $target->roles->pluck('id')->values()->all(),
        ];

        DB::transaction(function () use ($target, $requestedSuperAdmin, $hierarchyLevel, $validated, $roleIds, $actor): void {
            $target->update([
                'is_super_admin' => $requestedSuperAdmin,
                'hierarchy_level' => $hierarchyLevel,
                'admin_notes' => $validated['admin_notes'] ?? null,
            ]);

            $syncData = [];
            foreach ($roleIds as $roleId) {
                $syncData[$roleId] = ['assigned_by' => $actor->id];
            }
            $target->roles()->sync($syncData);
            $target->clearPermissionCache();
        });

        $newValues = [
            'is_super_admin' => $requestedSuperAdmin,
            'hierarchy_level' => $hierarchyLevel,
            'admin_notes' => $validated['admin_notes'] ?? null,
            'role_ids' => $roleIds,
        ];

        $this->auditLog->log(
            actor: $actor,
            action: 'rbac.admin.updated',
            module: 'rbac',
            targetType: User::class,
            targetId: $target->id,
            oldValues: $oldValues,
            newValues: $newValues,
            request: $request,
        );

        return response()->json([
            'admin' => $target->fresh()->load('roles:id,name,slug,hierarchy_level,color'),
        ]);
    }

    public function toggleAdminStatus(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::query()->where('role', 'admin')->findOrFail($id);

        $this->rbac->assertNotSelf($actor, $target, 'Kendi yönetici hesabınızı askıya alamazsınız.');
        $this->rbac->assertCanManageUser($actor, $target);

        $oldStatus = $target->admin_status ?? 'active';
        $nextStatus = $oldStatus === 'suspended' ? 'active' : 'suspended';

        if ($nextStatus === 'suspended') {
            $this->rbac->assertNotLastSuperAdmin($target);
        }

        $target->update(['admin_status' => $nextStatus]);
        $target->clearPermissionCache();

        $this->auditLog->log(
            actor: $actor,
            action: $nextStatus === 'suspended' ? 'rbac.admin.suspended' : 'rbac.admin.activated',
            module: 'rbac',
            targetType: User::class,
            targetId: $target->id,
            oldValues: ['admin_status' => $oldStatus],
            newValues: ['admin_status' => $nextStatus],
            request: $request,
        );

        return response()->json([
            'admin' => $target->fresh()->load('roles:id,name,slug,hierarchy_level,color'),
        ]);
    }

    public function destroyAdmin(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::query()->where('role', 'admin')->with('roles:id,name,slug')->findOrFail($id);

        $this->rbac->assertNotSelf($actor, $target, 'Kendi yönetici yetkinizi kaldıramazsınız.');
        $this->rbac->assertCanManageUser($actor, $target);
        $this->rbac->assertNotLastSuperAdmin($target);

        $oldValues = [
            'role' => $target->role,
            'is_super_admin' => (bool) $target->is_super_admin,
            'hierarchy_level' => $target->hierarchy_level,
            'role_ids' => $target->roles->pluck('id')->values()->all(),
        ];

        DB::transaction(function () use ($target): void {
            $target->roles()->detach();
            $target->directPermissions()->delete();
            $target->update([
                'role' => 'user',
                'is_super_admin' => false,
                'admin_status' => 'active',
                'hierarchy_level' => 0,
                'admin_notes' => null,
            ]);
            $target->clearPermissionCache();
        });

        $this->auditLog->log(
            actor: $actor,
            action: 'rbac.admin.deleted',
            module: 'rbac',
            targetType: User::class,
            targetId: $target->id,
            oldValues: $oldValues,
            newValues: ['role' => 'user'],
            request: $request,
        );

        return response()->json([
            'message' => 'Yönetici yetkisi kaldırıldı.',
        ]);
    }

    public function adminPermissions(int $id): JsonResponse
    {
        $target = User::query()->where('role', 'admin')->findOrFail($id);

        $rolePermissions = $target->roles()
            ->with('permissions:id,key')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
            ->unique()
            ->values()
            ->all();

        $overrides = $target->directPermissions()
            ->with('permission:id,key')
            ->get()
            ->map(fn (UserPermission $override): array => [
                'id' => $override->id,
                'permission_id' => $override->permission_id,
                'permission_key' => $override->permission?->key,
                'effect' => $override->effect,
                'reason' => $override->reason,
                'granted_by' => $override->granted_by,
            ])
            ->values();

        return response()->json([
            'role_permissions' => $rolePermissions,
            'overrides' => $overrides,
            'resolved_permissions' => $target->resolvedPermissions(),
        ]);
    }

    public function updateAdminPermissions(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::query()->where('role', 'admin')->findOrFail($id);

        if ($actor->id !== $target->id) {
            $this->rbac->assertCanManageUser($actor, $target);
        }

        $validated = $request->validate([
            'overrides' => ['present', 'array'],
            'overrides.*.permission_id' => ['nullable', 'integer', 'exists:permissions,id'],
            'overrides.*.permission_key' => ['nullable', 'string', 'exists:permissions,key'],
            'overrides.*.effect' => ['required', 'in:allow,deny'],
            'overrides.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        $permById = Permission::query()->get()->keyBy('id');
        $permByKey = $permById->keyBy('key');

        $normalized = [];
        $allowKeys = [];

        foreach ($validated['overrides'] as $item) {
            $permission = null;
            if (! empty($item['permission_id'])) {
                $permission = $permById->get((int) $item['permission_id']);
            } elseif (! empty($item['permission_key'])) {
                $permission = $permByKey->get((string) $item['permission_key']);
            }

            if (! $permission) {
                continue;
            }

            $normalized[$permission->id] = [
                'permission_id' => $permission->id,
                'key' => $permission->key,
                'effect' => $item['effect'],
                'reason' => $item['reason'] ?? null,
            ];

            if ($item['effect'] === 'allow') {
                $allowKeys[] = $permission->key;
            }
        }

        $this->rbac->assertCanGrantPermissions($actor, array_values(array_unique($allowKeys)));
        $this->rbac->assertNotRemovingOwnRbacAccess($actor, $target, null, array_values($normalized));

        $oldOverrides = $target->directPermissions()
            ->with('permission:id,key')
            ->get()
            ->map(fn (UserPermission $o): array => [
                'key' => $o->permission?->key,
                'effect' => $o->effect,
                'reason' => $o->reason,
            ])
            ->values()
            ->all();

        DB::transaction(function () use ($target, $normalized, $actor): void {
            $target->directPermissions()->delete();

            foreach ($normalized as $item) {
                UserPermission::create([
                    'user_id' => $target->id,
                    'permission_id' => $item['permission_id'],
                    'effect' => $item['effect'],
                    'granted_by' => $actor->id,
                    'reason' => $item['reason'],
                ]);
            }

            $target->clearPermissionCache();
        });

        $newOverrides = array_values(array_map(fn (array $item): array => [
            'key' => $item['key'],
            'effect' => $item['effect'],
            'reason' => $item['reason'],
        ], $normalized));

        $this->auditLog->log(
            actor: $actor,
            action: 'rbac.admin.permissions_overridden',
            module: 'rbac',
            targetType: User::class,
            targetId: $target->id,
            oldValues: ['overrides' => $oldOverrides],
            newValues: ['overrides' => $newOverrides],
            request: $request,
        );

        return response()->json([
            'resolved_permissions' => $target->fresh()->resolvedPermissions(),
            'overrides' => $newOverrides,
        ]);
    }

    /**
     * @return Collection<int, Role>
     */
    private function getAssignableRolesFor(User $actor)
    {
        $roles = Role::query()
            ->with('permissions:id,key')
            ->orderByDesc('hierarchy_level')
            ->get();

        if ($actor->isSuperAdmin()) {
            return $roles->values();
        }

        $actorLevel = $actor->effectiveHierarchyLevel();

        return $roles->filter(function (Role $role) use ($actor, $actorLevel): bool {
            if ($role->hierarchy_level >= $actorLevel) {
                return false;
            }

            foreach ($role->permissions as $permission) {
                if (! $actor->hasPermission($permission->key)) {
                    return false;
                }
            }

            return true;
        })->values();
    }
}
