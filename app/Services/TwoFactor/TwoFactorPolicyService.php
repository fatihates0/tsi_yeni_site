<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use App\Services\SiteSettingsService;

class TwoFactorPolicyService
{
    public const string MODE_DISABLED = 'disabled';

    public const string MODE_ALL_USERS = 'all_users';

    public const string MODE_GROUPS = 'groups';

    /** @var list<string> */
    public const array ALLOWED_MODES = [
        self::MODE_DISABLED,
        self::MODE_ALL_USERS,
        self::MODE_GROUPS,
    ];

    public function __construct(
        private readonly SiteSettingsService $siteSettings,
    ) {}

    /**
     * @return array{mode: string, all_vip: bool, standard_users: bool, vip_plan_ids: list<int>, role_ids: list<int>}
     */
    public function getPolicy(): array
    {
        return $this->siteSettings->twoFactorPolicy();
    }

    public function isRequiredForUser(User $user): bool
    {
        return $this->describeRequirementReason($user) !== null;
    }

    public function requiresSetupForUser(User $user): bool
    {
        return $this->isRequiredForUser($user) && ! $user->hasTwoFactorEnabled();
    }

    public function describeRequirementReason(User $user): ?string
    {
        $policy = $this->getPolicy();
        $mode = $policy['mode'] ?? self::MODE_DISABLED;

        if ($mode === self::MODE_DISABLED) {
            return null;
        }

        if ($mode === self::MODE_ALL_USERS) {
            return 'Yönetici politikası gereği tüm kullanıcılar için iki faktörlü doğrulama (2FA) zorunludur.';
        }

        if ($mode !== self::MODE_GROUPS) {
            return null;
        }

        $isVipActive = $this->isUserVipActive($user);

        if (($policy['all_vip'] ?? false) && $isVipActive) {
            return 'VIP üyelik grubu için iki faktörlü doğrulama (2FA) zorunludur.';
        }

        if (($policy['standard_users'] ?? false) && ! $isVipActive) {
            return 'Standart üyeler için iki faktörlü doğrulama (2FA) zorunludur.';
        }

        $vipPlanIds = $policy['vip_plan_ids'] ?? [];
        if ($vipPlanIds !== [] && $isVipActive && $user->vip_plan_id !== null && in_array((int) $user->vip_plan_id, $vipPlanIds, true)) {
            return 'Sahip olduğunuz VIP paketi için iki faktörlü doğrulama (2FA) zorunludur.';
        }

        $roleIds = $policy['role_ids'] ?? [];
        if ($roleIds !== []) {
            $user->loadMissing('roles:id');
            $userRoleIds = $user->roles->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            if (array_intersect($userRoleIds, $roleIds) !== []) {
                return 'Bulunduğunuz üye/yetki grubu için iki faktörlü doğrulama (2FA) zorunludur.';
            }
        }

        return null;
    }

    private function isUserVipActive(User $user): bool
    {
        if (($user->vip_status ?? 'none') !== 'active') {
            return false;
        }

        if ($user->vip_expires_at !== null && $user->vip_expires_at->isPast()) {
            return false;
        }

        return $user->vip_plan_id !== null;
    }
}
