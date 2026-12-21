<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvitationSetting extends Model
{
    public const string MODE_OPEN = 'open';

    public const string MODE_INVITE_ONLY = 'invite_only';

    public const string MODE_CLOSED = 'closed';

    protected $fillable = [
        'registration_mode',
        'generation_enabled',
        'code_prefix',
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
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'generation_enabled' => 'boolean',
            'default_max_uses' => 'integer',
            'default_validity_days' => 'integer',
            'new_user_initial_quota' => 'integer',
            'max_active_invitations_per_user' => 'integer',
            'allow_user_revoke' => 'boolean',
            'refund_on_revoke' => 'boolean',
            'refund_on_expire' => 'boolean',
            'require_email_verification' => 'boolean',
            'require_admin_approval' => 'boolean',
            'auto_vip_grant_enabled' => 'boolean',
            'notifications_config' => 'array',
        ];
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
