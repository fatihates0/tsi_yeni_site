<?php

namespace App\Services\Invitation;

use App\Models\Invitation;
use App\Models\InvitationTransaction;
use App\Models\User;
use App\Notifications\Invitation\TargetedInvitationNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class InvitationService
{
    public function __construct(
        private readonly InvitationSettingsService $settingsService,
        private readonly InvitationValidationService $validationService,
        private readonly InvitationBalanceService $balanceService,
        private readonly InvitationAuditService $audit,
    ) {}

    /**
     * @return array{raw: string, hash: string, masked: string}
     */
    public function generateCode(): array
    {
        $raw = 'TSI-'.strtoupper(bin2hex(random_bytes(16)));

        return [
            'raw' => $raw,
            'hash' => $this->validationService->hashCode($raw),
            'masked' => $this->validationService->maskCode($raw),
        ];
    }

    /**
     * @return array{invitation: Invitation, raw_code: string}
     */
    public function createForUser(
        User $user,
        ?int $maxUses = null,
        ?int $validityDays = null,
        ?string $emailConstraint = null,
        ?int $activeLimitOverride = null,
    ): array {
        $settings = $this->settingsService->get();

        if (! $settings->generation_enabled) {
            throw ValidationException::withMessages([
                'invitation' => ['Davetiye üretimi şu anda sistem genelinde devre dışı bırakılmıştır.'],
            ]);
        }

        $uses = $maxUses ?? $settings->default_max_uses;
        $days = $validityDays ?? $settings->default_validity_days;
        $activeLimit = $activeLimitOverride ?? $settings->max_active_invitations_per_user;

        if ($uses < 1) {
            throw ValidationException::withMessages([
                'max_uses' => ['Kullanım kapasitesi en az 1 olmalıdır.'],
            ]);
        }

        return DB::transaction(function () use ($user, $uses, $days, $emailConstraint, $activeLimit): array {
            $balance = $this->balanceService->lockBalanceForUser($user);

            if ($balance->is_blocked) {
                throw ValidationException::withMessages([
                    'invitation' => ['Davetiye oluşturma yetkiniz yönetici tarafından engellenmiştir.'],
                ]);
            }

            if ($balance->available < $uses) {
                throw ValidationException::withMessages([
                    'balance' => ["Yeterli davetiye hakkınız bulunmuyor. Kullanılabilir hak: {$balance->available}."],
                ]);
            }

            $activeCount = Invitation::query()
                ->where('inviter_id', $user->id)
                ->whereIn('status', [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED])
                ->where(function ($q): void {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->count();

            if ($activeLimit > 0 && $activeCount >= $activeLimit) {
                throw ValidationException::withMessages([
                    'limit' => ["Maksimum aktif davetiye limitine ({$activeLimit}) ulaştınız."],
                ]);
            }

            $generated = $this->generateCode();

            $invitation = Invitation::create([
                'code_hash' => $generated['hash'],
                'code_masked' => $generated['masked'],
                'inviter_id' => $user->id,
                'created_by' => $user->id,
                'source' => Invitation::SOURCE_USER,
                'status' => Invitation::STATUS_ACTIVE,
                'expires_at' => $days > 0 ? now()->addDays($days) : null,
                'max_uses' => $uses,
                'used_count' => 0,
                'email_constraint' => $emailConstraint !== null ? strtolower(trim($emailConstraint)) : null,
            ]);

            $balance->available -= $uses;
            $balance->reserved += $uses;
            $balance->save();

            InvitationTransaction::create([
                'user_id' => $user->id,
                'invitation_id' => $invitation->id,
                'actor_id' => $user->id,
                'type' => InvitationTransaction::TYPE_RESERVE,
                'delta_available' => -$uses,
                'delta_reserved' => $uses,
                'delta_consumed' => 0,
                'balance_available_after' => $balance->available,
                'balance_reserved_after' => $balance->reserved,
                'balance_consumed_after' => $balance->consumed,
                'reason' => "Davetiye oluşturuldu ({$invitation->code_masked})",
                'idempotency_key' => "reserve:{$invitation->id}",
                'created_at' => now(),
            ]);

            $result = [
                'invitation' => $invitation,
                'raw_code' => $generated['raw'],
            ];

            if ($invitation->email_constraint !== null && $this->settingsService->isNotificationEnabled('on_create')) {
                DB::afterCommit(function () use ($invitation, $generated, $user): void {
                    try {
                        Notification::route('mail', $invitation->email_constraint)
                            ->notify(new TargetedInvitationNotification(
                                inviteCode: $generated['raw'],
                                inviterName: $user->name,
                                expiresAtFormatted: $invitation->expires_at?->format('d.m.Y H:i'),
                            ));
                    } catch (\Throwable) {
                        // Do not fail invitation creation if mail queue dispatch fails.
                    }
                });
            }

            return $result;
        }, 3);
    }

    /**
     * @param  array{
     *     max_uses?: int,
     *     validity_days?: ?int,
     *     expires_at?: ?string,
     *     email_constraint?: ?string,
     *     note?: ?string
     * }  $options
     * @return array{invitation: Invitation, raw_code: string}
     */
    public function createForAdmin(User $actor, array $options = []): array
    {
        $settings = $this->settingsService->get();
        $uses = max(1, (int) ($options['max_uses'] ?? $settings->default_max_uses));
        $expiresAt = null;

        if (! empty($options['expires_at'])) {
            $expiresAt = Carbon::parse($options['expires_at']);
        } elseif (array_key_exists('validity_days', $options)) {
            $days = $options['validity_days'];
            $expiresAt = ($days !== null && (int) $days > 0) ? now()->addDays((int) $days) : null;
        } else {
            $expiresAt = $settings->default_validity_days > 0 ? now()->addDays($settings->default_validity_days) : null;
        }

        $generated = $this->generateCode();

        $invitation = Invitation::create([
            'code_hash' => $generated['hash'],
            'code_masked' => $generated['masked'],
            'inviter_id' => null,
            'created_by' => $actor->id,
            'source' => Invitation::SOURCE_ADMIN,
            'status' => Invitation::STATUS_ACTIVE,
            'expires_at' => $expiresAt,
            'max_uses' => $uses,
            'used_count' => 0,
            'email_constraint' => ! empty($options['email_constraint']) ? strtolower(trim((string) $options['email_constraint'])) : null,
            'note' => $options['note'] ?? null,
        ]);

        $this->audit->log(
            actor: $actor,
            action: 'invitation.admin_created',
            targetType: 'invitation',
            targetId: $invitation->id,
            beforeValues: null,
            afterValues: [
                'code_masked' => $invitation->code_masked,
                'max_uses' => $invitation->max_uses,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'email_constraint' => $invitation->email_constraint,
            ],
            reason: $options['note'] ?? 'Yönetici davetiyesi oluşturuldu',
        );

        if ($invitation->email_constraint !== null && $this->settingsService->isNotificationEnabled('on_create')) {
            try {
                Notification::route('mail', $invitation->email_constraint)
                    ->notify(new TargetedInvitationNotification(
                        inviteCode: $generated['raw'],
                        inviterName: $actor->name,
                        expiresAtFormatted: $invitation->expires_at?->format('d.m.Y H:i'),
                    ));
            } catch (\Throwable) {
                // Do not fail admin invitation creation if mail queue dispatch fails.
            }
        }

        return [
            'invitation' => $invitation,
            'raw_code' => $generated['raw'],
        ];
    }

    public function revoke(
        Invitation $invitation,
        User $actor,
        string $reason,
        ?bool $refundOverride = null,
        bool $block = false,
    ): Invitation {
        $settings = $this->settingsService->get();

        return DB::transaction(function () use ($invitation, $actor, $reason, $refundOverride, $block, $settings): Invitation {
            /** @var Invitation $locked */
            $locked = Invitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [Invitation::STATUS_USED, Invitation::STATUS_REVOKED, Invitation::STATUS_BLOCKED, Invitation::STATUS_EXPIRED], true)) {
                throw ValidationException::withMessages([
                    'invitation' => ['Bu davetiye zaten sonlandırılmış durumda olduğu için işlem yapılamaz.'],
                ]);
            }

            $beforeStatus = $locked->status;
            $newStatus = $block ? Invitation::STATUS_BLOCKED : Invitation::STATUS_REVOKED;

            $locked->status = $newStatus;
            $locked->revoked_at = now();
            $locked->revoked_by = $actor->id;
            $locked->revoke_reason = $reason;

            $shouldRefund = $refundOverride ?? $settings->refund_on_revoke;
            $this->releaseUnusedReservedQuota($locked, $actor, $shouldRefund, 'revoke', $reason);

            $locked->save();

            $this->audit->log(
                actor: $actor,
                action: $block ? 'invitation.blocked' : 'invitation.revoked',
                targetType: 'invitation',
                targetId: $locked->id,
                beforeValues: ['status' => $beforeStatus],
                afterValues: ['status' => $newStatus, 'refunded' => $locked->refunded_at !== null],
                reason: $reason,
            );

            return $locked->fresh();
        }, 3);
    }

    public function expireDueInvitations(int $chunkSize = 100): int
    {
        $settings = $this->settingsService->get();
        $expiredCount = 0;

        Invitation::query()
            ->whereIn('status', [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById($chunkSize, function ($invitations) use ($settings, &$expiredCount): void {
                foreach ($invitations as $invitation) {
                    $didExpire = DB::transaction(function () use ($invitation, $settings): bool {
                        /** @var Invitation|null $locked */
                        $locked = Invitation::query()->whereKey($invitation->id)->lockForUpdate()->first();
                        if ($locked === null) {
                            return false;
                        }

                        if (! in_array($locked->status, [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED], true)) {
                            return false;
                        }

                        if ($locked->expires_at === null || $locked->expires_at->isFuture()) {
                            return false;
                        }

                        $locked->status = Invitation::STATUS_EXPIRED;
                        $this->releaseUnusedReservedQuota(
                            $locked,
                            null,
                            $settings->refund_on_expire,
                            'expire',
                            "Davetiye süresi doldu ({$locked->code_masked})",
                        );
                        $locked->save();

                        return true;
                    }, 3);

                    if ($didExpire) {
                        $expiredCount++;
                    }
                }
            });

        return $expiredCount;
    }

    private function releaseUnusedReservedQuota(
        Invitation $locked,
        ?User $actor,
        bool $shouldRefund,
        string $trigger,
        string $reason,
    ): void {
        if ($locked->source !== Invitation::SOURCE_USER || $locked->inviter_id === null || $locked->refunded_at !== null) {
            return;
        }

        $unused = max(0, $locked->max_uses - $locked->used_count);
        if ($unused === 0) {
            $locked->refunded_at = now();

            return;
        }

        $idempotencyKey = "release:{$trigger}:{$locked->id}";
        $existingTx = InvitationTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existingTx !== null) {
            $locked->refunded_at = now();

            return;
        }

        $inviter = User::find($locked->inviter_id);
        if ($inviter === null) {
            $locked->refunded_at = now();

            return;
        }

        $balance = $this->balanceService->lockBalanceForUser($inviter);
        $releaseAmount = min($unused, $balance->reserved);

        if ($releaseAmount > 0) {
            $balance->reserved -= $releaseAmount;
            if ($shouldRefund) {
                $balance->available += $releaseAmount;
            }
            $balance->save();

            InvitationTransaction::create([
                'user_id' => $inviter->id,
                'invitation_id' => $locked->id,
                'actor_id' => $actor?->id,
                'type' => $shouldRefund ? InvitationTransaction::TYPE_RELEASE_REFUND : InvitationTransaction::TYPE_RELEASE_FORFEIT,
                'delta_available' => $shouldRefund ? $releaseAmount : 0,
                'delta_reserved' => -$releaseAmount,
                'delta_consumed' => 0,
                'balance_available_after' => $balance->available,
                'balance_reserved_after' => $balance->reserved,
                'balance_consumed_after' => $balance->consumed,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey,
                'created_at' => now(),
            ]);
        }

        $locked->refunded_at = now();
    }
}
