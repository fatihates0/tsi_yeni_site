<?php

namespace App\Services\Invitation;

use App\Models\InvitationBalance;
use App\Models\InvitationTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvitationBalanceService
{
    public function __construct(
        private readonly InvitationAuditService $audit,
    ) {}

    public function getOrCreateBalance(User $user): InvitationBalance
    {
        return InvitationBalance::firstOrCreate(
            ['user_id' => $user->id],
            [
                'available' => 0,
                'reserved' => 0,
                'consumed' => 0,
                'is_blocked' => false,
            ],
        );
    }

    public function lockBalanceForUser(User $user): InvitationBalance
    {
        $this->getOrCreateBalance($user);

        /** @var InvitationBalance $locked */
        $locked = InvitationBalance::query()
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->firstOrFail();

        return $locked;
    }

    public function grant(
        User $target,
        int $amount,
        ?User $actor,
        string $reason,
        ?string $idempotencyKey = null,
        string $type = InvitationTransaction::TYPE_GRANT,
        ?int $cap = null,
    ): ?InvitationTransaction {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Verilecek hak miktarı 0’dan büyük olmalıdır.'],
            ]);
        }

        return DB::transaction(function () use ($target, $amount, $actor, $reason, $idempotencyKey, $type, $cap): ?InvitationTransaction {
            if ($idempotencyKey !== null) {
                $existing = InvitationTransaction::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $balance = $this->lockBalanceForUser($target);
            $before = [
                'available' => $balance->available,
                'reserved' => $balance->reserved,
                'consumed' => $balance->consumed,
            ];

            $effectiveAmount = $amount;
            if ($cap !== null) {
                $headroom = max(0, $cap - $balance->available);
                $effectiveAmount = min($amount, $headroom);
                if ($effectiveAmount <= 0) {
                    return null;
                }
            }

            $balance->available += $effectiveAmount;
            $balance->save();

            $tx = InvitationTransaction::create([
                'user_id' => $target->id,
                'actor_id' => $actor?->id,
                'type' => $type,
                'delta_available' => $effectiveAmount,
                'delta_reserved' => 0,
                'delta_consumed' => 0,
                'balance_available_after' => $balance->available,
                'balance_reserved_after' => $balance->reserved,
                'balance_consumed_after' => $balance->consumed,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey,
                'created_at' => now(),
            ]);

            $this->audit->log(
                actor: $actor,
                action: "balance.{$type}",
                targetType: 'user',
                targetId: $target->id,
                beforeValues: $before,
                afterValues: [
                    'available' => $balance->available,
                    'reserved' => $balance->reserved,
                    'consumed' => $balance->consumed,
                ],
                reason: $reason,
            );

            return $tx;
        }, 3);
    }

    public function deduct(
        User $target,
        int $amount,
        ?User $actor,
        string $reason,
        string $type = InvitationTransaction::TYPE_REVOKE_BALANCE,
        ?string $idempotencyKey = null,
    ): InvitationTransaction {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Azaltılacak hak miktarı 0’dan büyük olmalıdır.'],
            ]);
        }

        return DB::transaction(function () use ($target, $amount, $actor, $reason, $type, $idempotencyKey): InvitationTransaction {
            if ($idempotencyKey !== null) {
                $existing = InvitationTransaction::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $balance = $this->lockBalanceForUser($target);
            if ($balance->available < $amount) {
                throw ValidationException::withMessages([
                    'amount' => ["Kullanıcının kullanılabilir bakiyesi ({$balance->available}) azaltılmak istenen miktardan ({$amount}) az."],
                ]);
            }

            $before = [
                'available' => $balance->available,
                'reserved' => $balance->reserved,
                'consumed' => $balance->consumed,
            ];

            $balance->available -= $amount;
            $balance->save();

            $tx = InvitationTransaction::create([
                'user_id' => $target->id,
                'actor_id' => $actor?->id,
                'type' => $type,
                'delta_available' => -$amount,
                'delta_reserved' => 0,
                'delta_consumed' => 0,
                'balance_available_after' => $balance->available,
                'balance_reserved_after' => $balance->reserved,
                'balance_consumed_after' => $balance->consumed,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey,
                'created_at' => now(),
            ]);

            $this->audit->log(
                actor: $actor,
                action: "balance.{$type}",
                targetType: 'user',
                targetId: $target->id,
                beforeValues: $before,
                afterValues: [
                    'available' => $balance->available,
                    'reserved' => $balance->reserved,
                    'consumed' => $balance->consumed,
                ],
                reason: $reason,
            );

            return $tx;
        }, 3);
    }

    public function reset(User $target, ?User $actor, string $reason): InvitationTransaction
    {
        return DB::transaction(function () use ($target, $actor, $reason): InvitationTransaction {
            $balance = $this->lockBalanceForUser($target);
            $beforeAvailable = $balance->available;
            $before = [
                'available' => $balance->available,
                'reserved' => $balance->reserved,
                'consumed' => $balance->consumed,
            ];

            $balance->available = 0;
            $balance->save();

            $tx = InvitationTransaction::create([
                'user_id' => $target->id,
                'actor_id' => $actor?->id,
                'type' => InvitationTransaction::TYPE_RESET,
                'delta_available' => -$beforeAvailable,
                'delta_reserved' => 0,
                'delta_consumed' => 0,
                'balance_available_after' => 0,
                'balance_reserved_after' => $balance->reserved,
                'balance_consumed_after' => $balance->consumed,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $this->audit->log(
                actor: $actor,
                action: 'balance.reset',
                targetType: 'user',
                targetId: $target->id,
                beforeValues: $before,
                afterValues: [
                    'available' => 0,
                    'reserved' => $balance->reserved,
                    'consumed' => $balance->consumed,
                ],
                reason: $reason,
            );

            return $tx;
        }, 3);
    }

    /**
     * @param  iterable<User>  $users
     * @return array{processed: int, total_granted: int}
     */
    public function bulkGrant(iterable $users, int $amount, ?User $actor, string $reason, string $batchId): array
    {
        $processed = 0;
        $totalGranted = 0;

        foreach ($users as $user) {
            $tx = $this->grant(
                target: $user,
                amount: $amount,
                actor: $actor,
                reason: $reason,
                idempotencyKey: "bulk:{$batchId}:{$user->id}",
                type: InvitationTransaction::TYPE_BULK_GRANT,
            );

            if ($tx !== null) {
                $processed++;
                $totalGranted += $tx->delta_available;
            }
        }

        return [
            'processed' => $processed,
            'total_granted' => $totalGranted,
        ];
    }

    /**
     * @param  iterable<User>  $users
     * @return array{processed: int, total_reset: int}
     */
    public function bulkReset(iterable $users, ?User $actor, string $reason): array
    {
        $processed = 0;
        $totalReset = 0;

        foreach ($users as $user) {
            $tx = $this->reset($user, $actor, $reason);
            $removed = abs((int) $tx->delta_available);
            if ($removed > 0) {
                $processed++;
                $totalReset += $removed;
            }
        }

        return [
            'processed' => $processed,
            'total_reset' => $totalReset,
        ];
    }

    public function setUserBlocked(User $target, bool $blocked, ?User $actor, string $reason): InvitationBalance
    {
        return DB::transaction(function () use ($target, $blocked, $actor, $reason): InvitationBalance {
            $balance = $this->lockBalanceForUser($target);
            $before = ['is_blocked' => $balance->is_blocked];

            $balance->is_blocked = $blocked;
            $balance->blocked_reason = $blocked ? $reason : null;
            $balance->blocked_at = $blocked ? now() : null;
            $balance->blocked_by = $blocked ? $actor?->id : null;
            $balance->save();

            $this->audit->log(
                actor: $actor,
                action: $blocked ? 'user.invite_blocked' : 'user.invite_unblocked',
                targetType: 'user',
                targetId: $target->id,
                beforeValues: $before,
                afterValues: ['is_blocked' => $balance->is_blocked],
                reason: $reason,
            );

            return $balance;
        }, 3);
    }
}
