<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvitationTransaction extends Model
{
    public $timestamps = false;

    public const string TYPE_GRANT = 'grant';

    public const string TYPE_REVOKE_BALANCE = 'revoke_balance';

    public const string TYPE_RESERVE = 'reserve';

    public const string TYPE_CONSUME = 'consume';

    public const string TYPE_RELEASE_REFUND = 'release_refund';

    public const string TYPE_RELEASE_FORFEIT = 'release_forfeit';

    public const string TYPE_VIP_GRANT = 'vip_grant';

    public const string TYPE_VIP_EXPIRE_RECLAIM = 'vip_expire_reclaim';

    public const string TYPE_RESET = 'reset';

    public const string TYPE_BULK_GRANT = 'bulk_grant';

    protected $fillable = [
        'user_id',
        'invitation_id',
        'actor_id',
        'type',
        'delta_available',
        'delta_reserved',
        'delta_consumed',
        'balance_available_after',
        'balance_reserved_after',
        'balance_consumed_after',
        'reason',
        'idempotency_key',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'delta_available' => 'integer',
            'delta_reserved' => 'integer',
            'delta_consumed' => 'integer',
            'balance_available_after' => 'integer',
            'balance_reserved_after' => 'integer',
            'balance_consumed_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
