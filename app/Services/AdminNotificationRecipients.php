<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class AdminNotificationRecipients
{
    /**
     * Resolve active, unbanned admin users who hold the given RBAC permission.
     *
     * @return Collection<int, User>
     */
    public static function forPermission(string $permission, ?int $excludeUserId = null): Collection
    {
        return User::query()
            ->where('role', 'admin')
            ->whereNull('banned_at')
            ->whereNotNull('email')
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->get()
            ->filter(fn (User $admin): bool => $admin->isAdmin() && $admin->hasPermission($permission))
            ->values();
    }
}
