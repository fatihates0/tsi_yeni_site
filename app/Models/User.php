<?php

namespace App\Models;

use App\Notifications\Auth\QueuedResetPasswordNotification;
use App\Notifications\Auth\QueuedVerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;

#[Fillable([
    'name',
    'email',
    'pending_email',
    'email_change_token',
    'email_change_expires_at',
    'password',
    'must_reset_password',
    'role',
    'account_status',
    'is_super_admin',
    'admin_status',
    'hierarchy_level',
    'admin_notes',
    'last_admin_login_at',
    'vip_plan',
    'vip_plan_id',
    'vip_starts_at',
    'vip_expires_at',
    'vip_status',
    'vip_billing_cycle',
    'vip_is_installment',
    'vip_installment_total',
    'vip_installment_remaining',
    'vip_installment_target_plan_id',
    'vip_installment_target_cycle',
    'vip_custom_limits',
    'vip_bonus_convert',
    'vip_bonus_request',
    'vip_bonus_download',
    'vip_notes',
    'banned_at',
    'ban_reason',
    'banned_until',
    'avatar_url',
    'auto_extract',
    'cdn_server',
    'mail_preferences',
    'two_factor_secret',
    'two_factor_method',
    'two_factor_recovery_codes',
    'two_factor_confirmed_at',
    'two_factor_last_used_slice',
    'two_factor_email_code',
    'two_factor_email_expires_at',
    'two_factor_email_sent_at',
])]
#[Hidden(['password', 'remember_token', 'email_change_token', 'default_format', 'default_fps', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_email_code'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const string DEFAULT_AVATAR_URL = '/assets/images/d504ae5316acbd04.png';

    /**
     * @var array<string, bool>
     */
    public const array DEFAULT_MAIL_PREFERENCES = [
        'vip_updates' => true,
        'support_updates' => true,
        'media_ready' => true,
        'invitation_updates' => true,
        'security_alerts' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_change_expires_at' => 'datetime',
            'password' => 'hashed',
            'must_reset_password' => 'boolean',
            'is_super_admin' => 'boolean',
            'hierarchy_level' => 'integer',
            'last_admin_login_at' => 'datetime',
            'mail_preferences' => 'array',
            'vip_starts_at' => 'datetime',
            'vip_expires_at' => 'datetime',
            'vip_is_installment' => 'boolean',
            'vip_installment_total' => 'integer',
            'vip_installment_remaining' => 'integer',
            'vip_custom_limits' => 'array',
            'vip_bonus_convert' => 'integer',
            'vip_bonus_request' => 'integer',
            'vip_bonus_download' => 'integer',
            'banned_at' => 'datetime',
            'banned_until' => 'datetime',
            'auto_extract' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_used_slice' => 'integer',
            'two_factor_email_expires_at' => 'datetime',
            'two_factor_email_sent_at' => 'datetime',
        ];
    }

    protected function avatarUrl(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): string {
                if (! is_string($value) || trim($value) === '') {
                    return self::DEFAULT_AVATAR_URL;
                }

                if (str_starts_with($value, '/assets/figma/')) {
                    return '/assets/images/'.substr($value, strlen('/assets/figma/'));
                }

                return $value;
            },
        );
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user')
            ->withPivot(['assigned_by'])
            ->withTimestamps();
    }

    public function directPermissions(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }

    public function downloadListItems(): HasMany
    {
        return $this->hasMany(DownloadListItem::class);
    }

    public function userLists(): HasMany
    {
        return $this->hasMany(UserList::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin' && ($this->admin_status ?? 'active') === 'active';
    }

    public function isSuperAdmin(): bool
    {
        return $this->isAdmin() && (bool) $this->is_super_admin;
    }

    public function effectiveHierarchyLevel(): int
    {
        if ($this->role !== 'admin') {
            return 0;
        }

        if ($this->is_super_admin) {
            return 100;
        }

        $roleMax = (int) ($this->roles()->max('hierarchy_level') ?? 0);
        $level = max((int) ($this->hierarchy_level ?? 0), $roleMax);

        return min(99, max(0, $level));
    }

    /**
     * Resolve all effective permission keys for this user.
     *
     * @return list<string>
     */
    public function resolvedPermissions(): array
    {
        if (! $this->isAdmin()) {
            return [];
        }

        if ($this->isSuperAdmin()) {
            $dbKeys = Permission::query()->pluck('key')->all();

            if ($dbKeys !== []) {
                return array_values($dbKeys);
            }

            $configKeys = [];
            foreach (config('rbac.modules', []) as $module) {
                foreach (array_keys($module['permissions'] ?? []) as $key) {
                    $configKeys[] = $key;
                }
            }

            return $configKeys;
        }

        return Cache::remember(
            $this->permissionCacheKey(),
            300,
            function (): array {
                $rolePermissions = $this->roles()
                    ->with('permissions:id,key')
                    ->get()
                    ->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
                    ->all();

                $allowed = array_fill_keys($rolePermissions, true);

                $overrides = $this->directPermissions()
                    ->with('permission:id,key')
                    ->get();

                foreach ($overrides as $override) {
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

                return array_values(array_keys($allowed));
            }
        );
    }

    public function hasPermission(string $key): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($key, $this->resolvedPermissions(), true);
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function hasAnyPermission(array $keys): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($keys === []) {
            return false;
        }

        $resolved = $this->resolvedPermissions();

        foreach ($keys as $key) {
            if (in_array($key, $resolved, true)) {
                return true;
            }
        }

        return false;
    }

    public function clearPermissionCache(): void
    {
        Cache::forget($this->permissionCacheKey());
    }

    private function permissionCacheKey(): string
    {
        return "rbac:user:{$this->id}:permissions";
    }

    public function vipPlanRef(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class, 'vip_plan_id');
    }

    public function installmentTargetPlan(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class, 'vip_installment_target_plan_id');
    }

    public function vipUsageCounters(): HasMany
    {
        return $this->hasMany(VipUsageCounter::class);
    }

    public function vipHistory(): HasMany
    {
        return $this->hasMany(VipSubscriptionHistory::class)->latest();
    }

    public function vipAccessLogs(): HasMany
    {
        return $this->hasMany(VipAccessLog::class)->latest();
    }

    public function vipInstallments(): HasMany
    {
        return $this->hasMany(VipInstallment::class)->orderBy('installment_number')->orderBy('id');
    }

    public function invitationBalance(): HasOne
    {
        return $this->hasOne(InvitationBalance::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class, 'inviter_id');
    }

    public function invitationRedemption(): HasOne
    {
        return $this->hasOne(InvitationRedemption::class, 'invited_user_id');
    }

    public function invitedRedemptions(): HasMany
    {
        return $this->hasMany(InvitationRedemption::class, 'inviter_id');
    }

    public function invitationTransactions(): HasMany
    {
        return $this->hasMany(InvitationTransaction::class);
    }

    public function isBanned(): bool
    {
        return $this->banned_at !== null
            && ($this->banned_until === null || $this->banned_until->isFuture());
    }

    public function banMessage(): string
    {
        $msg = $this->banned_until
            ? 'Hesabınız '.$this->banned_until->format('d.m.Y H:i').' tarihine kadar yasaklanmıştır.'
            : 'Hesabınız süresiz olarak yasaklanmıştır.';

        if ($this->ban_reason) {
            $msg .= ' Sebep: '.$this->ban_reason;
        }

        return $msg;
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new QueuedVerifyEmailNotification);
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new QueuedResetPasswordNotification((string) $token));
    }

    /**
     * @return array<string, bool>
     */
    public function resolvedMailPreferences(): array
    {
        $stored = is_array($this->mail_preferences) ? $this->mail_preferences : [];
        $resolved = [];

        foreach (self::DEFAULT_MAIL_PREFERENCES as $key => $default) {
            $resolved[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : $default;
        }

        return $resolved;
    }

    public function wantsMail(string $category): bool
    {
        $preferences = $this->resolvedMailPreferences();

        return $preferences[$category] ?? true;
    }

    public function resolvedTwoFactorMethod(): string
    {
        return $this->two_factor_method === 'email' ? 'email' : 'app';
    }

    public function hasTwoFactorEnabled(): bool
    {
        if ($this->two_factor_confirmed_at === null) {
            return false;
        }

        if ($this->resolvedTwoFactorMethod() === 'email') {
            return true;
        }

        return filled($this->two_factor_secret);
    }
}
