<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class RbacService
{
    /**
     * Ensure the actor can manage the target user based on hierarchy level.
     *
     * @throws AuthorizationException
     */
    public function assertCanManageUser(User $actor, User $target): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        $actorLevel = $actor->effectiveHierarchyLevel();
        $targetLevel = $target->effectiveHierarchyLevel();

        if ($target->is_super_admin || $targetLevel >= $actorLevel) {
            throw new AuthorizationException('Kendi yetki seviyenizde veya üzerindeki bir yöneticiyi yönetemezsiniz.');
        }
    }

    /**
     * Ensure the actor is not performing a destructive/demoting action on themselves.
     *
     * @throws ValidationException
     */
    public function assertNotSelf(User $actor, User $target, string $message = 'Kendi hesabınız üzerinde bu işlemi gerçekleştiremezsiniz.'): void
    {
        if ($actor->id === $target->id) {
            throw ValidationException::withMessages([
                'user' => [$message],
            ]);
        }
    }

    /**
     * Ensure the target is not the last active Super Admin in the system.
     *
     * @throws ValidationException
     */
    public function assertNotLastSuperAdmin(User $target): void
    {
        if (! $target->is_super_admin) {
            return;
        }

        $otherActiveSuperAdmins = User::query()
            ->where('role', 'admin')
            ->where('is_super_admin', true)
            ->where('admin_status', 'active')
            ->where('id', '!=', $target->id)
            ->count();

        if ($otherActiveSuperAdmins === 0) {
            throw ValidationException::withMessages([
                'user' => ['Sistemdeki son aktif Süper Yönetici devre dışı bırakılamaz, düşürülemez veya silinemez.'],
            ]);
        }
    }

    /**
     * Ensure the actor can assign the requested hierarchy level and super-admin flag.
     *
     * @throws AuthorizationException
     */
    public function assertCanAssignHierarchyLevel(User $actor, int $targetLevel, bool $isSuperAdminFlag = false): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if ($isSuperAdminFlag) {
            throw new AuthorizationException('Sadece Süper Yönetici başka bir Süper Yönetici atayabilir.');
        }

        if ($targetLevel >= $actor->effectiveHierarchyLevel()) {
            throw new AuthorizationException('Kendi yetki seviyenize eşit veya daha yüksek bir hiyerarşi seviyesi atayamazsınız.');
        }
    }

    /**
     * Ensure the actor can manage the given role.
     *
     * @throws AuthorizationException
     */
    public function assertCanManageRole(User $actor, Role $role): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if ($role->hierarchy_level >= $actor->effectiveHierarchyLevel()) {
            throw new AuthorizationException('Kendi yetki seviyenizde veya üzerindeki bir rolü yönetemezsiniz.');
        }
    }

    /**
     * Ensure the actor can assign all specified roles (hierarchy + permission subset).
     *
     * @param  array<int, int|string>  $roleIds
     *
     * @throws AuthorizationException
     */
    public function assertCanGrantRoles(User $actor, array $roleIds): void
    {
        if ($actor->isSuperAdmin() || $roleIds === []) {
            return;
        }

        $actorLevel = $actor->effectiveHierarchyLevel();
        $roles = Role::query()
            ->with('permissions:id,key')
            ->whereIn('id', $roleIds)
            ->get();

        foreach ($roles as $role) {
            if ($role->hierarchy_level >= $actorLevel) {
                throw new AuthorizationException("'{$role->name}' rolü yetki seviyenizin üzerinde olduğu için atanamaz.");
            }

            foreach ($role->permissions as $permission) {
                if (! $actor->hasPermission($permission->key)) {
                    throw new AuthorizationException("Sahip olmadığınız '{$permission->key}' iznini içeren '{$role->name}' rolünü atayamazsınız.");
                }
            }
        }
    }

    /**
     * Ensure the actor possesses every permission key they are trying to grant.
     *
     * @param  array<int, string>  $permissionKeys
     *
     * @throws AuthorizationException
     */
    public function assertCanGrantPermissions(User $actor, array $permissionKeys): void
    {
        if ($actor->isSuperAdmin() || $permissionKeys === []) {
            return;
        }

        foreach ($permissionKeys as $key) {
            if (! $actor->hasPermission($key)) {
                throw new AuthorizationException("Sahip olmadığınız '{$key}' iznini başkasına veremezsiniz.");
            }
        }
    }

    /**
     * Ensure a system role cannot be deleted.
     *
     * @throws ValidationException
     */
    public function assertRoleDeletable(Role $role): void
    {
        if ($role->is_system) {
            throw ValidationException::withMessages([
                'role' => ['Sistem rolleri silinemez.'],
            ]);
        }
    }

    /**
     * Ensure a system role's slug cannot be changed.
     *
     * @throws ValidationException
     */
    public function assertRoleSlugChangeable(Role $role, string $newSlug): void
    {
        if ($role->is_system && $role->slug !== $newSlug) {
            throw ValidationException::withMessages([
                'slug' => ['Sistem rollerinin kısa adı (slug) değiştirilemez.'],
            ]);
        }
    }

    /**
     * Ensure an admin cannot remove their own rbac.* permissions via overrides or role changes.
     *
     * @param  array<int, int|string>|null  $newRoleIds
     * @param  array<int, array{permission_id?: int, key?: string, effect: string}>|null  $newDirectOverrides
     *
     * @throws ValidationException
     */
    public function assertNotRemovingOwnRbacAccess(
        User $actor,
        User $target,
        ?array $newRoleIds = null,
        ?array $newDirectOverrides = null,
    ): void {
        if ($actor->id !== $target->id || $actor->isSuperAdmin()) {
            return;
        }

        $currentRbacKeys = array_values(array_filter(
            $actor->resolvedPermissions(),
            fn (string $key): bool => str_starts_with($key, 'rbac.')
        ));

        if ($currentRbacKeys === []) {
            return;
        }

        $roleIds = $newRoleIds ?? $target->roles()->pluck('roles.id')->all();
        $rolePermKeys = Role::query()
            ->whereIn('id', $roleIds)
            ->with('permissions:id,key')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
            ->all();

        $allowed = array_fill_keys($rolePermKeys, true);

        if ($newDirectOverrides !== null) {
            $permMap = Permission::query()->pluck('key', 'id')->all();

            foreach ($newDirectOverrides as $override) {
                $key = $override['key'] ?? ($permMap[$override['permission_id'] ?? 0] ?? null);
                if (! $key) {
                    continue;
                }

                if ($override['effect'] === 'allow') {
                    $allowed[$key] = true;
                } elseif ($override['effect'] === 'deny') {
                    unset($allowed[$key]);
                }
            }
        } else {
            foreach ($target->directPermissions()->with('permission:id,key')->get() as $override) {
                $key = $override->permission?->key;
                if (! $key) {
                    continue;
                }

                if ($override->effect === 'allow') {
                    $allowed[$key] = true;
                } elseif ($override->effect === 'deny') {
                    unset($allowed[$key]);
                }
            }
        }

        foreach ($currentRbacKeys as $rbacKey) {
            if (! isset($allowed[$rbacKey])) {
                throw ValidationException::withMessages([
                    'permissions' => ['Kendi RBAC yönetim yetkilerinizi kaldıramazsınız.'],
                ]);
            }
        }
    }
}
