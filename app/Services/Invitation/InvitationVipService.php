<?php

namespace App\Services\Invitation;

use App\Models\InvitationGroupRule;
use App\Models\InvitationTransaction;
use App\Models\User;
use App\Models\VipPlan;
use Illuminate\Support\Facades\DB;

class InvitationVipService
{
    public function __construct(
        private readonly InvitationSettingsService $settingsService,
        private readonly InvitationBalanceService $balanceService,
    ) {}

    /**
     * Resolve the highest-priority enabled rule matching the user's VIP plan or RBAC roles.
     */
    public function resolveEffectiveRule(User $user): ?InvitationGroupRule
    {
        $roleIds = $user->roles()->pluck('roles.id')->all();

        return InvitationGroupRule::query()
            ->where('enabled', true)
            ->where(function ($q) use ($user, $roleIds): void {
                if ($user->vip_plan_id !== null && $user->vip_status === 'active') {
                    $q->orWhere(function ($sub) use ($user): void {
                        $sub->where('target_type', 'vip_plan')
                            ->where('vip_plan_id', $user->vip_plan_id);
                    });
                }

                if ($roleIds !== []) {
                    $q->orWhere(function ($sub) use ($roleIds): void {
                        $sub->where('target_type', 'role')
                            ->whereIn('role_id', $roleIds);
                    });
                }
            })
            ->orderByDesc('priority')
            ->orderBy('id')
            ->first();
    }

    public function handlePlanAssigned(User $user, ?VipPlan $plan, string $eventType = 'assigned', ?string $periodKey = null): void
    {
        if ($plan === null || ! $this->settingsService->get()->auto_vip_grant_enabled) {
            return;
        }

        $rule = InvitationGroupRule::query()
            ->where('enabled', true)
            ->where('target_type', 'vip_plan')
            ->where('vip_plan_id', $plan->id)
            ->orderByDesc('priority')
            ->first();

        if ($rule === null || $rule->initial_grant <= 0) {
            return;
        }

        $keyPeriod = $periodKey ?? now()->format('Y-m-d');
        $idempotencyKey = "vip:{$eventType}:{$user->id}:{$plan->id}:{$keyPeriod}";

        $this->balanceService->grant(
            target: $user,
            amount: $rule->initial_grant,
            actor: null,
            reason: "VIP kuralı ({$rule->name}) kapsamında otomatik davetiye hakkı",
            idempotencyKey: $idempotencyKey,
            type: InvitationTransaction::TYPE_VIP_GRANT,
            cap: $rule->balance_cap,
        );
    }

    public function handlePlanExpired(User $user, ?VipPlan $plan): void
    {
        if ($plan === null || ! $this->settingsService->get()->auto_vip_grant_enabled) {
            return;
        }

        $rule = InvitationGroupRule::query()
            ->where('enabled', true)
            ->where('target_type', 'vip_plan')
            ->where('vip_plan_id', $plan->id)
            ->orderByDesc('priority')
            ->first();

        if ($rule === null || ! $rule->reclaim_on_expire) {
            return;
        }

        $balance = $this->balanceService->getOrCreateBalance($user);
        if ($balance->available <= 0) {
            return;
        }

        $this->balanceService->deduct(
            target: $user,
            amount: $balance->available,
            actor: null,
            reason: "VIP üyeliği ({$plan->name}) sona erdiği için kullanılmamış hak geri alındı",
            type: InvitationTransaction::TYPE_VIP_EXPIRE_RECLAIM,
            idempotencyKey: "vip:expire:{$user->id}:{$plan->id}:".now()->format('Y-m-d'),
        );
    }

    public function processPeriodicGrants(): int
    {
        if (! $this->settingsService->get()->auto_vip_grant_enabled) {
            return 0;
        }

        $rules = InvitationGroupRule::query()
            ->where('enabled', true)
            ->where('periodic_grant', '>', 0)
            ->orderByDesc('priority')
            ->get();

        if ($rules->isEmpty()) {
            return 0;
        }

        $grantedUsers = 0;

        User::query()
            ->where('vip_status', 'active')
            ->orWhereHas('roles')
            ->orderBy('id')
            ->chunkById(100, function ($users) use (&$grantedUsers): void {
                foreach ($users as $user) {
                    $rule = $this->resolveEffectiveRule($user);
                    if ($rule === null || $rule->periodic_grant <= 0) {
                        continue;
                    }

                    $periodDays = max(1, $rule->period_days);
                    $periodIndex = (int) floor(now()->timestamp / ($periodDays * 86400));
                    $idempotencyKey = "vip:periodic:{$user->id}:{$rule->id}:{$periodIndex}";

                    $tx = DB::transaction(fn () => $this->balanceService->grant(
                        target: $user,
                        amount: $rule->periodic_grant,
                        actor: null,
                        reason: "Dönemsel davetiye hakkı ({$rule->name})",
                        idempotencyKey: $idempotencyKey,
                        type: InvitationTransaction::TYPE_VIP_GRANT,
                        cap: $rule->balance_cap,
                    ));

                    if ($tx !== null && $tx->wasRecentlyCreated) {
                        $grantedUsers++;
                    }
                }
            });

        return $grantedUsers;
    }
}
