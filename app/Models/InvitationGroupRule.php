<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvitationGroupRule extends Model
{
    protected $fillable = [
        'name',
        'target_type',
        'vip_plan_id',
        'role_id',
        'priority',
        'initial_grant',
        'periodic_grant',
        'period_days',
        'balance_cap',
        'active_limit',
        'reclaim_on_expire',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'initial_grant' => 'integer',
            'periodic_grant' => 'integer',
            'period_days' => 'integer',
            'balance_cap' => 'integer',
            'active_limit' => 'integer',
            'reclaim_on_expire' => 'boolean',
            'enabled' => 'boolean',
        ];
    }

    public function vipPlan(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
