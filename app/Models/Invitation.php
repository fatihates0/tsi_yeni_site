<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invitation extends Model
{
    public const string STATUS_ACTIVE = 'active';

    public const string STATUS_PARTIALLY_USED = 'partially_used';

    public const string STATUS_USED = 'used';

    public const string STATUS_EXPIRED = 'expired';

    public const string STATUS_REVOKED = 'revoked';

    public const string STATUS_BLOCKED = 'blocked';

    public const string SOURCE_USER = 'user';

    public const string SOURCE_ADMIN = 'admin';

    public const string SOURCE_SYSTEM = 'system';

    protected $fillable = [
        'code_hash',
        'code_masked',
        'inviter_id',
        'created_by',
        'source',
        'status',
        'expires_at',
        'max_uses',
        'used_count',
        'email_constraint',
        'note',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
        'refunded_at',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'refunded_at' => 'datetime',
            'max_uses' => 'integer',
            'used_count' => 'integer',
        ];
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(InvitationRedemption::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InvitationTransaction::class);
    }

    public function remainingUses(): int
    {
        return max(0, $this->max_uses - $this->used_count);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isUsable(): bool
    {
        if (! in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_PARTIALLY_USED], true)) {
            return false;
        }

        if ($this->isExpired()) {
            return false;
        }

        return $this->used_count < $this->max_uses;
    }
}
