<?php

namespace App\Services\Invitation;

use App\Models\Invitation;
use App\Models\InvitationRedemption;
use App\Models\InvitationTransaction;
use App\Models\User;
use App\Models\VipPlan;
use App\Notifications\InvitationRedeemedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class InvitationRegistrationService
{
    public function __construct(
        private readonly InvitationSettingsService $settingsService,
        private readonly InvitationValidationService $validationService,
        private readonly InvitationBalanceService $balanceService,
    ) {}

    /**
     * Atomically register a new user, validate & consume invitation if applicable,
     * and record redemption + balance ledger.
     *
     * @param  array{name: string, email: string, password: string}  $userData
     */
    public function register(
        array $userData,
        ?string $rawCode,
        string $channel = 'web',
        ?string $ip = null,
    ): User {
        $settings = $this->settingsService->get();
        $email = strtolower(trim($userData['email']));

        $validation = $this->validationService->validateForRegistration($rawCode, $email);
        if (! $validation['valid']) {
            throw ValidationException::withMessages([
                'invite_code' => [$validation['message'] ?? 'Kayıt işlemi gerçekleştirilemedi.'],
            ]);
        }

        $invitationId = $validation['invitation']?->id;

        /** @var User $user */
        $user = DB::transaction(function () use ($userData, $email, $invitationId, $settings, $channel, $ip): User {
            $lockedInvitation = null;
            if ($invitationId !== null) {
                /** @var Invitation|null $lockedInvitation */
                $lockedInvitation = Invitation::query()->whereKey($invitationId)->lockForUpdate()->first();
                if ($lockedInvitation === null) {
                    throw ValidationException::withMessages([
                        'invite_code' => ['Davetiye kodu geçersiz veya kullanılamaz.'],
                    ]);
                }

                $recheck = $this->validationService->checkInvitationEligibility($lockedInvitation, $email);
                if ($recheck !== null) {
                    throw ValidationException::withMessages([
                        'invite_code' => [$recheck['message']],
                    ]);
                }
            }

            $defaultPlan = VipPlan::where('slug', 'standart-uye')
                ->where('is_active', true)
                ->first()
                ?? VipPlan::where('is_active', true)
                    ->where('monthly_price', 0)
                    ->orderBy('sort_order')
                    ->first();

            $newUser = User::create([
                'name' => trim($userData['name']),
                'email' => $email,
                'password' => Hash::make($userData['password']),
                'role' => 'user',
                'account_status' => $settings->require_admin_approval ? 'pending_approval' : 'active',
                'vip_plan' => $defaultPlan?->name ?? 'Standart Üye',
                'vip_plan_id' => $defaultPlan?->id,
                'vip_status' => $defaultPlan ? 'active' : 'none',
                'vip_starts_at' => $defaultPlan ? now() : null,
                'vip_expires_at' => null,
                'avatar_url' => '/assets/figma/d504ae5316acbd04.png',
            ]);

            $this->balanceService->getOrCreateBalance($newUser);

            if ($settings->new_user_initial_quota > 0) {
                $this->balanceService->grant(
                    target: $newUser,
                    amount: $settings->new_user_initial_quota,
                    actor: null,
                    reason: 'Yeni üye başlangıç davetiye hakkı',
                    idempotencyKey: "initial:{$newUser->id}",
                    type: InvitationTransaction::TYPE_GRANT,
                );
            }

            if ($lockedInvitation !== null) {
                $lockedInvitation->used_count += 1;
                $lockedInvitation->status = $lockedInvitation->used_count >= $lockedInvitation->max_uses
                    ? Invitation::STATUS_USED
                    : Invitation::STATUS_PARTIALLY_USED;
                $lockedInvitation->save();

                InvitationRedemption::create([
                    'invitation_id' => $lockedInvitation->id,
                    'invited_user_id' => $newUser->id,
                    'inviter_id' => $lockedInvitation->inviter_id,
                    'channel' => $channel,
                    'ip_address' => $ip,
                    'redeemed_at' => now(),
                ]);

                if ($lockedInvitation->source === Invitation::SOURCE_USER && $lockedInvitation->inviter_id !== null) {
                    $inviter = User::find($lockedInvitation->inviter_id);
                    if ($inviter !== null) {
                        $inviterBalance = $this->balanceService->lockBalanceForUser($inviter);
                        $reservedDelta = $inviterBalance->reserved > 0 ? -1 : 0;
                        $inviterBalance->reserved = max(0, $inviterBalance->reserved - 1);
                        $inviterBalance->consumed += 1;
                        $inviterBalance->save();

                        InvitationTransaction::create([
                            'user_id' => $inviter->id,
                            'invitation_id' => $lockedInvitation->id,
                            'actor_id' => $newUser->id,
                            'type' => InvitationTransaction::TYPE_CONSUME,
                            'delta_available' => 0,
                            'delta_reserved' => $reservedDelta,
                            'delta_consumed' => 1,
                            'balance_available_after' => $inviterBalance->available,
                            'balance_reserved_after' => $inviterBalance->reserved,
                            'balance_consumed_after' => $inviterBalance->consumed,
                            'reason' => "{$newUser->name} davetiye ile kayıt oldu ({$lockedInvitation->code_masked})",
                            'idempotency_key' => "consume:{$lockedInvitation->id}:{$newUser->id}",
                            'created_at' => now(),
                        ]);

                        if ($this->settingsService->isNotificationEnabled('on_redeem')) {
                            $masked = $lockedInvitation->code_masked;
                            $invitedName = $newUser->name;
                            DB::afterCommit(function () use ($inviter, $invitedName, $masked): void {
                                try {
                                    $inviter->notify(new InvitationRedeemedNotification($invitedName, $masked));
                                } catch (\Throwable) {
                                    // Do not fail registration if notification dispatch fails.
                                }
                            });
                        }
                    }
                }
            }

            if ($settings->require_email_verification) {
                DB::afterCommit(function () use ($newUser): void {
                    try {
                        $newUser->sendEmailVerificationNotification();
                    } catch (\Throwable) {
                        // Mail server may not be configured in local/dev environments.
                    }
                });
            }

            return $newUser;
        }, 3);

        return $user;
    }
}
