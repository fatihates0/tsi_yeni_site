<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class AdminNotificationRecipients
{
    /**
     * Send an admin notification to the configured platform contact email.
     * Does nothing if no valid platform contact email is configured.
     */
    public static function notifyPlatformContact(Notification $notification): void
    {
        $email = app(SiteSettingsService::class)->contactEmail();
        if ($email === null) {
            return;
        }

        NotificationFacade::route('mail', $email)->notify($notification);
    }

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
