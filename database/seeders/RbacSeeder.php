<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RbacSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $modules = config('rbac.modules', []);
            $permissionIdsByKey = [];

            foreach ($modules as $moduleKey => $moduleData) {
                $permissions = $moduleData['permissions'] ?? [];

                foreach ($permissions as $key => $meta) {
                    $permission = Permission::updateOrCreate(
                        ['key' => $key],
                        [
                            'module' => $moduleKey,
                            'page' => (string) ($meta['page'] ?? $moduleKey),
                            'action' => (string) ($meta['action'] ?? 'view'),
                            'label' => (string) ($meta['label'] ?? $key),
                            'description' => $meta['description'] ?? null,
                            'is_sensitive' => (bool) ($meta['is_sensitive'] ?? false),
                        ]
                    );

                    $permissionIdsByKey[$key] = $permission->id;
                }
            }

            $allPermissionIds = array_values($permissionIdsByKey);

            foreach (config('rbac.roles', []) as $roleData) {
                $slug = (string) $roleData['slug'];
                $isSystem = (bool) ($roleData['is_system'] ?? false);

                $role = Role::firstOrCreate(
                    ['slug' => $slug],
                    [
                        'name' => (string) $roleData['name'],
                        'description' => $roleData['description'] ?? null,
                        'hierarchy_level' => (int) ($roleData['hierarchy_level'] ?? 10),
                        'is_system' => $isSystem,
                        'color' => $roleData['color'] ?? null,
                    ]
                );

                if ($isSystem) {
                    $role->update([
                        'is_system' => true,
                        'hierarchy_level' => (int) ($roleData['hierarchy_level'] ?? 100),
                    ]);
                }

                $configuredPermissions = $roleData['permissions'] ?? [];

                if (in_array('*', $configuredPermissions, true)) {
                    $role->permissions()->sync($allPermissionIds);
                } elseif ($role->wasRecentlyCreated) {
                    $ids = [];
                    foreach ($configuredPermissions as $permKey) {
                        if (isset($permissionIdsByKey[$permKey])) {
                            $ids[] = $permissionIdsByKey[$permKey];
                        }
                    }
                    $role->permissions()->sync($ids);
                }
            }
        });
    }
}
