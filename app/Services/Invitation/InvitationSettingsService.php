<?php

namespace App\Services\Invitation;

use App\Models\InvitationSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class InvitationSettingsService
{
    public const string CACHE_KEY = 'invitation_settings:v2';

    public function __construct(
        private readonly InvitationAuditService $audit,
    ) {}

    public function get(): InvitationSetting
    {
        /** @var array<string, mixed> $attributes */
        $attributes = Cache::remember(self::CACHE_KEY, 300, function (): array {
            $setting = InvitationSetting::find(1);

            if ($setting !== null) {
                return $setting->getAttributes();
            }

            $created = InvitationSetting::create([
                'id' => 1,
                'registration_mode' => InvitationSetting::MODE_OPEN,
                'generation_enabled' => false,
                'code_prefix' => 'TSI-',
                'default_max_uses' => 1,
                'default_validity_days' => 7,
                'new_user_initial_quota' => 0,
                'max_active_invitations_per_user' => 5,
                'allow_user_revoke' => true,
                'refund_on_revoke' => true,
                'refund_on_expire' => true,
                'require_email_verification' => true,
                'require_admin_approval' => false,
                'auto_vip_grant_enabled' => false,
                'notifications_config' => [
                    'on_create' => false,
                    'on_redeem' => true,
                    'on_expire' => true,
                    'on_balance_change' => true,
                ],
            ]);

            return $created->getAttributes();
        });

        $setting = new InvitationSetting;
        $setting->setRawAttributes($attributes, true);
        $setting->exists = true;

        return $setting;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(array $attributes, User $actor, ?string $reason = null): InvitationSetting
    {
        $setting = InvitationSetting::find(1) ?? $this->get();
        $before = $setting->only([
            'registration_mode',
            'generation_enabled',
            'default_max_uses',
            'default_validity_days',
            'new_user_initial_quota',
            'max_active_invitations_per_user',
            'allow_user_revoke',
            'refund_on_revoke',
            'refund_on_expire',
            'require_email_verification',
            'require_admin_approval',
            'auto_vip_grant_enabled',
            'notifications_config',
        ]);

        $setting->fill($attributes);
        $setting->updated_by = $actor->id;
        $setting->save();

        $this->invalidateCache();

        $after = $setting->only(array_keys($before));

        $this->audit->log(
            actor: $actor,
            action: 'settings.updated',
            targetType: 'invitation_settings',
            targetId: $setting->id,
            beforeValues: $before,
            afterValues: $after,
            reason: $reason,
        );

        return $setting->fresh();
    }

    public function invalidateCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function isNotificationEnabled(string $event): bool
    {
        $config = $this->get()->notifications_config ?? [];

        return (bool) ($config[$event] ?? false);
    }
}
