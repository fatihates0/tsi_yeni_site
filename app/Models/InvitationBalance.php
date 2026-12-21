<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvitationBalance extends Model
{
    protected $fillable = [
        'user_id',
        'available',
        'reserved',
        'consumed',
        'is_blocked',
        'blocked_reason',
        'blocked_at',
        'blocked_by',
    ];

    protected function casts(): array
    {
        return [
            'available' => 'integer',
            'reserved' => 'integer',
            'consumed' => 'integer',
            'is_blocked' => 'boolean',
            'blocked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    public function totalGranted(): int
    {
        return $this->available + $this->reserved + $this->consumed;
    }
}
