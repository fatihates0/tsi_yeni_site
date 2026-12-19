<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VipInstallment extends Model
{
    protected $fillable = [
        'user_id',
        'vip_plan_id',
        'target_plan_id',
        'installment_number',
        'amount',
        'currency',
        'due_date',
        'status',
        'paid_at',
        'paid_by',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'installment_number' => 'integer',
            'amount' => 'integer',
            'due_date' => 'date',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vipPlan(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class, 'vip_plan_id');
    }

    public function targetPlan(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class, 'target_plan_id');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'pending'
            && $this->due_date !== null
            && $this->due_date->lt(now()->startOfDay());
    }

    /**
     * Format this installment row for API schedule payloads.
     *
     * @return array{
     *     id: int,
     *     installment_number: int,
     *     amount: int|null,
     *     currency: string,
     *     due_date: string|null,
     *     is_overdue: bool,
     *     status: string,
     *     paid_at: string|null,
     *     note: string|null
     * }
     */
    public function toScheduleArray(): array
    {
        return [
            'id' => (int) $this->id,
            'installment_number' => (int) $this->installment_number,
            'amount' => $this->amount !== null ? (int) $this->amount : null,
            'currency' => $this->currency ?: 'TRY',
            'due_date' => $this->due_date?->format('Y-m-d'),
            'is_overdue' => $this->isOverdue(),
            'status' => $this->status,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'note' => $this->note,
        ];
    }
}
