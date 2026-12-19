<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable([
    'name',
    'email',
    'password',
    'role',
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
])]
#[Hidden(['password', 'remember_token', 'default_format', 'default_fps'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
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
        ];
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
}
