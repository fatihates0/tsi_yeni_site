<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioCodec;
use App\Models\ConversionJob;
use App\Models\SupportRequest;
use App\Models\User;
use App\Models\VipAccessLog;
use App\Models\VipPlan;
use App\Models\VipSubscriptionHistory;
use App\Models\VipUsageCounter;
use App\Notifications\Vip\VipInstallmentNotification;
use App\Notifications\Vip\VipMembershipNotification;
use App\Services\AuditLogService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class AdminVipController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}

    public function plansIndex(): JsonResponse
    {
        $plans = VipPlan::with('audioCodecs:id,name,image_path')
            ->withCount('users')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->each(function (VipPlan $plan): void {
                $plan->setAttribute('pricing_options', $plan->resolvedPricingOptions());
            });

        return response()->json([
            'data' => $plans,
        ]);
    }

    public function planUsers(int $id): JsonResponse
    {
        $plan = VipPlan::findOrFail($id);
        $users = $plan->users()
            ->select(['id', 'name', 'email', 'avatar_url', 'vip_status', 'vip_expires_at', 'vip_billing_cycle', 'account_status'])
            ->orderBy('name')
            ->get();

        return response()->json([
            'plan' => [
                'id' => $plan->id,
                'name' => $plan->name,
            ],
            'data' => $users,
        ]);
    }

    public function planStore(Request $request): JsonResponse
    {
        $validated = $this->validatePlan($request);
        $codecIds = $validated['audio_codec_ids'] ?? [];
        unset($validated['audio_codec_ids']);

        $validated['slug'] = ! empty($validated['slug'])
            ? Str::slug($validated['slug'])
            : Str::slug($validated['name']);
        if (VipPlan::where('slug', $validated['slug'])->exists()) {
            $validated['slug'] .= '-'.Str::lower(Str::random(4));
        }

        $plan = DB::transaction(function () use ($validated, $codecIds) {
            $plan = VipPlan::create($validated);
            $plan->audioCodecs()->sync($codecIds);
            $plan->update(['features' => $plan->load('audioCodecs')->buildDynamicFeatures()]);

            return $plan;
        });

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.vip_plan.created',
            module: 'vip',
            targetType: VipPlan::class,
            targetId: $plan->id,
            newValues: ['name' => $plan->name, 'slug' => $plan->slug],
            request: $request,
        );

        return response()->json([
            'message' => 'VIP paketi oluşturuldu.',
            'data' => $plan->load('audioCodecs:id,name,image_path')->loadCount('users'),
        ], 201);
    }

    public function planUpdate(Request $request, int $id): JsonResponse
    {
        $plan = VipPlan::findOrFail($id);
        $validated = $this->validatePlan($request, $plan->id);
        $codecIds = $validated['audio_codec_ids'] ?? null;
        unset($validated['audio_codec_ids']);

        if (empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        } else {
            $validated['slug'] = Str::slug($validated['slug']);
        }

        DB::transaction(function () use ($plan, $validated, $codecIds) {
            $plan->update($validated);
            if ($codecIds !== null) {
                $plan->audioCodecs()->sync($codecIds);
            }
            $plan->load('audioCodecs');
            $plan->update(['features' => $plan->buildDynamicFeatures()]);
        });

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.vip_plan.updated',
            module: 'vip',
            targetType: VipPlan::class,
            targetId: $plan->id,
            newValues: ['name' => $validated['name'] ?? $plan->name, 'slug' => $validated['slug']],
            request: $request,
        );

        return response()->json([
            'message' => 'VIP paketi güncellendi.',
            'data' => $plan->fresh('audioCodecs:id,name,image_path')->loadCount('users'),
        ]);
    }

    public function planDestroy(Request $request, int $id, VipAccessService $vip): JsonResponse
    {
        $plan = VipPlan::findOrFail($id);

        if ($plan->slug === 'standart-uye') {
            return response()->json([
                'message' => 'Standart Üye planı varsayılan sistem planıdır ve silinemez.',
            ], 422);
        }

        $validated = $request->validate([
            'reassign_plan_id' => ['nullable', 'integer', 'exists:vip_plans,id', Rule::notIn([$plan->id])],
        ]);

        $force = $request->boolean('force');
        $reassignPlan = ! empty($validated['reassign_plan_id'])
            ? VipPlan::findOrFail($validated['reassign_plan_id'])
            : null;

        $activeUsersCount = User::where('vip_plan_id', $plan->id)
            ->where('vip_status', 'active')
            ->count();

        if (! $force && ! $reassignPlan && $activeUsersCount > 0) {
            return response()->json([
                'message' => "Bu pakete bağlı {$activeUsersCount} aktif kullanıcı bulunuyor. Yine de silerseniz kullanıcılar paketsiz (Standart) duruma alınacaktır.",
                'active_users_count' => $activeUsersCount,
                'requires_force' => true,
            ], 422);
        }

        $detachedUsersCount = DB::transaction(function () use ($plan, $reassignPlan, $vip, $request) {
            $totalUsers = User::where('vip_plan_id', $plan->id)->count();

            $activeUsers = User::where('vip_plan_id', $plan->id)
                ->where('vip_status', 'active')
                ->get();

            $note = $reassignPlan
                ? "VIP paketi silindi ({$plan->name}), kullanıcı {$reassignPlan->name} paketine aktarıldı."
                : "VIP paketi silindi ({$plan->name}), kullanıcı paketsiz duruma alındı.";

            foreach ($activeUsers as $activeUser) {
                $vip->assignPlan($activeUser, $reassignPlan, ['note' => $note], $request->user());
            }

            // Detach any remaining non-active users (expired, revoked, none) referencing this plan.
            User::where('vip_plan_id', $plan->id)->update([
                'vip_plan_id' => null,
                'vip_plan' => 'Standart Üye',
            ]);

            $plan->audioCodecs()->detach();

            VipSubscriptionHistory::where('vip_plan_id', $plan->id)->update(['vip_plan_id' => null]);
            VipSubscriptionHistory::where('previous_plan_id', $plan->id)->update(['previous_plan_id' => null]);
            VipAccessLog::where('vip_plan_id', $plan->id)->update(['vip_plan_id' => null]);

            $plan->delete();

            return $totalUsers;
        });

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.vip_plan.deleted',
            module: 'vip',
            targetType: VipPlan::class,
            targetId: $plan->id,
            oldValues: ['name' => $plan->name, 'slug' => $plan->slug],
            metadata: ['detached_users_count' => $detachedUsersCount, 'reassigned_plan_id' => $reassignPlan?->id],
            request: $request,
        );

        return response()->json([
            'message' => 'VIP paketi silindi.',
            'deleted_id' => $plan->id,
            'detached_users_count' => $detachedUsersCount,
            'reassigned_plan_id' => $reassignPlan?->id,
        ]);
    }

    public function planToggleActive(int $id): JsonResponse
    {
        $plan = VipPlan::findOrFail($id);

        if ($plan->slug === 'standart-uye' && $plan->is_active) {
            return response()->json([
                'message' => 'Standart Üye planı varsayılan sistem planıdır ve pasife alınamaz.',
            ], 422);
        }

        $plan->update(['is_active' => ! $plan->is_active]);

        return response()->json([
            'message' => $plan->is_active ? 'Paket aktif edildi.' : 'Paket pasife alındı.',
            'data' => $plan->fresh('audioCodecs:id,name,image_path')->loadCount('users'),
        ]);
    }

    public function codecsList(): JsonResponse
    {
        return response()->json([
            'data' => AudioCodec::where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'image_path']),
        ]);
    }

    public function userVipDetail(int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::with([
            'vipPlanRef.audioCodecs',
            'installmentTargetPlan:id,name',
            'vipInstallments' => fn ($q) => $q->whereIn('status', ['paid', 'pending'])->orderBy('installment_number')->orderBy('id'),
        ])->findOrFail($userId);

        return response()->json([
            'user' => $user,
            'vip_summary' => $vip->buildUserSummary($user),
            'history' => VipSubscriptionHistory::with(['plan:id,name', 'previousPlan:id,name', 'actor:id,name'])
                ->where('user_id', $user->id)
                ->latest()
                ->limit(40)
                ->get(),
            'access_logs' => VipAccessLog::with('plan:id,name')
                ->where('user_id', $user->id)
                ->latest()
                ->limit(30)
                ->get(),
        ]);
    }

    public function assignUserVip(Request $request, int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'vip_plan_id' => ['nullable', 'integer', 'exists:vip_plans,id'],
            'billing_cycle' => ['nullable', Rule::in(VipPlan::PRICING_CYCLES)],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'transfer_mode' => ['nullable', 'in:keep_usage,reset'],
            'note' => ['nullable', 'string', 'max:500'],
            'is_installment' => ['sometimes', 'boolean'],
            'installment_total' => ['nullable', 'integer', 'min:1', 'max:120'],
            'installment_remaining' => ['nullable', 'integer', 'min:0', 'max:120'],
            'installment_target_plan_id' => ['nullable', 'integer', 'exists:vip_plans,id'],
            'installment_target_cycle' => ['nullable', Rule::in(VipPlan::PRICING_CYCLES)],
            'installment_amount' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'installment_first_due_date' => ['nullable', 'date'],
        ]);

        $plan = ! empty($validated['vip_plan_id'])
            ? VipPlan::findOrFail($validated['vip_plan_id'])
            : null;

        if ($plan !== null && $plan->slug === 'standart-uye') {
            return response()->json([
                'message' => 'Standart Üye varsayılan temel pakettir, VIP paketi olarak atanamaz.',
            ], 422);
        }

        if (! empty($validated['installment_target_plan_id'])) {
            $targetPlan = VipPlan::find($validated['installment_target_plan_id']);
            if ($targetPlan && $targetPlan->slug === 'standart-uye') {
                return response()->json([
                    'message' => 'Standart Üye taksit hedef paketi olarak seçilemez.',
                ], 422);
            }
        }

        $updated = $vip->assignPlan($user, $plan, $validated, $request->user());

        try {
            $updated->notify(new VipMembershipNotification(
                event: $plan ? 'assigned' : 'revoked',
                planName: $plan?->name,
                expiresAtFormatted: $updated->vip_expires_at?->format('d.m.Y H:i'),
            ));
        } catch (\Throwable) {
            // Do not fail VIP assignment if mail queue dispatch fails.
        }

        $this->auditLog->log(
            actor: $request->user(),
            action: $plan ? 'admin.user.vip_assigned' : 'admin.user.vip_revoked',
            module: 'vip',
            targetType: User::class,
            targetId: $user->id,
            newValues: [
                'vip_plan_id' => $plan?->id,
                'vip_plan_name' => $plan?->name,
                'billing_cycle' => $validated['billing_cycle'] ?? null,
                'duration_days' => $validated['duration_days'] ?? null,
            ],
            request: $request,
        );

        return response()->json([
            'message' => $plan ? "{$user->name} kullanıcısına {$plan->name} paketi atandı." : "{$user->name} kullanıcısının VIP üyeliği sonlandırıldı.",
            'data' => $updated,
            'vip_summary' => $vip->buildUserSummary($updated),
        ]);
    }

    public function extendUserVip(Request $request, int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:-3650', 'max:3650'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $vip->extendVip($user, (int) $validated['days'], $request->user(), $validated['note'] ?? null);

        try {
            $updated->loadMissing('vipPlanRef:id,name');
            $updated->notify(new VipMembershipNotification(
                event: 'extended',
                planName: $updated->vipPlanRef?->name ?? $updated->vip_plan,
                expiresAtFormatted: $updated->vip_expires_at?->format('d.m.Y H:i'),
                daysDelta: (int) $validated['days'],
            ));
        } catch (\Throwable) {
            // Do not fail VIP extension if mail queue dispatch fails.
        }

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.vip_extended',
            module: 'vip',
            targetType: User::class,
            targetId: $user->id,
            newValues: ['days' => (int) $validated['days'], 'note' => $validated['note'] ?? null],
            request: $request,
        );

        return response()->json([
            'message' => $validated['days'] >= 0
                ? "VIP süresi {$validated['days']} gün uzatıldı."
                : 'VIP süresi '.abs((int) $validated['days']).' gün kısaltıldı.',
            'data' => $updated,
            'vip_summary' => $vip->buildUserSummary($updated),
        ]);
    }

    public function resetUserQuotas(Request $request, int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'scope' => ['nullable', 'in:all,daily,weekly,monthly'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $scope = $validated['scope'] ?? 'all';
        $result = $vip->resetUserQuotas($user, $scope, $request->user(), $validated['note'] ?? null);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.vip_quotas_reset',
            module: 'vip',
            targetType: User::class,
            targetId: $user->id,
            newValues: [
                'scope' => $scope,
                'plan_name' => $result['plan']?->name,
                'billing_cycle' => $user->vip_billing_cycle,
                'note' => $validated['note'] ?? null,
            ],
            request: $request,
        );

        $scopeLabel = match ($scope) {
            'daily' => 'günlük',
            'weekly' => 'haftalık',
            'monthly' => 'aylık',
            default => 'tüm dönem',
        };

        return response()->json([
            'message' => "{$user->name} kullanıcısının {$scopeLabel} kotaları ({$result['plan']?->name}) sıfırlandı.",
            'vip_summary' => $vip->buildUserSummary($user->fresh()),
        ]);
    }

    public function payUserInstallment(Request $request, int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'count' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'installment_id' => ['nullable', 'integer', 'exists:vip_installments,id'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if (! $user->vip_is_installment) {
            return response()->json([
                'message' => 'Kullanıcının aktif bir taksitli VIP üyeliği bulunmuyor.',
            ], 422);
        }

        $count = (int) ($validated['count'] ?? 1);
        $installmentId = isset($validated['installment_id']) ? (int) $validated['installment_id'] : null;

        try {
            $updated = $vip->recordInstallmentPayment(
                $user,
                $count,
                $request->user(),
                $validated['note'] ?? null,
                $installmentId
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        try {
            $updated->loadMissing('vipPlanRef:id,name');
            $paidInstallment = $installmentId
                ? $updated->vipInstallments()->find($installmentId)
                : $updated->vipInstallments()->where('status', 'paid')->latest('paid_at')->first();

            $updated->notify(new VipInstallmentNotification(
                event: 'paid',
                installmentNumber: (int) ($paidInstallment?->installment_number ?? 1),
                amount: $paidInstallment?->amount,
                currency: $paidInstallment?->currency ?? 'TRY',
                dueDateFormatted: $paidInstallment?->due_date?->format('d.m.Y'),
                remainingCount: (int) $updated->vip_installment_remaining,
                planName: $updated->vipPlanRef?->name ?? $updated->vip_plan,
            ));
        } catch (\Throwable) {
            // Do not fail installment payment if mail queue dispatch fails.
        }

        return response()->json([
            'message' => $updated->vip_is_installment
                ? ($installmentId
                    ? "Taksit ödemesi işlendi. Kalan taksit: {$updated->vip_installment_remaining}."
                    : "{$count} taksit ödemesi işlendi. Kalan taksit: {$updated->vip_installment_remaining}.")
                : 'Son taksit ödemesi işlendi ve kullanıcı hedef pakete geçirildi.',
            'data' => $updated,
            'vip_summary' => $vip->buildUserSummary($updated),
        ]);
    }

    public function updateUserInstallmentRow(Request $request, int $userId, int $installmentId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'due_date' => ['sometimes', 'date'],
            'amount' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $row = $vip->updateInstallmentRow($user, $installmentId, $validated);

        return response()->json([
            'message' => 'Taksit satırı güncellendi.',
            'data' => $row->toScheduleArray(),
            'vip_summary' => $vip->buildUserSummary($user->fresh(['vipPlanRef.audioCodecs', 'installmentTargetPlan', 'vipInstallments'])),
        ]);
    }

    public function updateUserInstallment(Request $request, int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'is_installment' => ['sometimes', 'boolean'],
            'total' => ['nullable', 'integer', 'min:1', 'max:120'],
            'remaining' => ['nullable', 'integer', 'min:0', 'max:120'],
            'target_plan_id' => ['nullable', 'integer', 'exists:vip_plans,id'],
            'target_cycle' => ['nullable', Rule::in(VipPlan::PRICING_CYCLES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $vip->updateInstallmentState($user, $validated, $request->user());

        return response()->json([
            'message' => 'Taksit bilgileri güncellendi.',
            'data' => $updated,
            'vip_summary' => $vip->buildUserSummary($updated),
        ]);
    }

    public function updateUserOverrides(Request $request, int $userId, VipAccessService $vip): JsonResponse
    {
        $user = User::findOrFail($userId);

        $validated = $request->validate([
            'vip_custom_limits' => ['nullable', 'array'],
            'vip_bonus_convert' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'vip_bonus_request' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'vip_bonus_download' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'vip_notes' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $note = $validated['note'] ?? null;
        unset($validated['note']);

        // Keep explicit null values (meaning unlimited override).
        // Omitting a key from vip_custom_limits removes that override (inheriting from plan).
        if (array_key_exists('vip_custom_limits', $validated)) {
            if (! is_array($validated['vip_custom_limits']) || count($validated['vip_custom_limits']) === 0) {
                $validated['vip_custom_limits'] = null;
            } else {
                $allowedKeys = array_merge(
                    VipAccessService::LIMIT_KEYS,
                    ['allowed_channels', 'queue_name', 'all_codecs_allowed', 'allowed_codec_ids', 'include_in_download_delay']
                );
                $cleaned = [];
                foreach ($validated['vip_custom_limits'] as $k => $v) {
                    if (! in_array($k, $allowedKeys, true)) {
                        continue;
                    }
                    if ($v === null) {
                        $cleaned[$k] = null;
                    } elseif (in_array($k, VipAccessService::LIMIT_KEYS, true)) {
                        $cleaned[$k] = (int) $v;
                    } elseif ($k === 'allowed_channels') {
                        $cleaned[$k] = is_array($v) ? array_values(array_filter(array_map('strval', $v))) : null;
                    } elseif ($k === 'allowed_codec_ids') {
                        $cleaned[$k] = is_array($v) ? array_values(array_map('intval', $v)) : null;
                    } elseif ($k === 'all_codecs_allowed' || $k === 'include_in_download_delay') {
                        $cleaned[$k] = (bool) $v;
                    } elseif ($k === 'queue_name' && in_array($v, ['convert', 'vip_convert'], true)) {
                        $cleaned[$k] = $v;
                    }
                }
                $validated['vip_custom_limits'] = empty($cleaned) ? null : $cleaned;
            }
        }

        $user->update($validated);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.user.vip_overrides_updated',
            module: 'vip',
            targetType: User::class,
            targetId: $user->id,
            newValues: $validated,
            request: $request,
        );

        VipSubscriptionHistory::create([
            'user_id' => $user->id,
            'vip_plan_id' => $user->vip_plan_id,
            'previous_plan_id' => $user->vip_plan_id,
            'actor_id' => $request->user()?->id,
            'action' => 'override_updated',
            'meta' => [
                'custom_limits' => $user->vip_custom_limits,
                'bonus_convert' => $user->vip_bonus_convert,
                'bonus_request' => $user->vip_bonus_request,
                'bonus_download' => $user->vip_bonus_download,
            ],
            'note' => $note ?: 'Kullanıcıya özel limit / bonus güncellendi.',
        ]);

        return response()->json([
            'message' => 'Kullanıcı özel limit ve bonus hakları güncellendi.',
            'data' => $user->fresh('vipPlanRef.audioCodecs'),
            'vip_summary' => $vip->buildUserSummary($user->fresh()),
        ]);
    }

    public function overview(VipAccessService $vip): JsonResponse
    {
        $vip->expireDueSubscriptions();

        $activeUsersCount = User::where('vip_status', 'active')
            ->whereNotNull('vip_plan_id')
            ->whereHas('vipPlanRef', fn ($q) => $q->where('slug', '!=', 'standart-uye'))
            ->where(fn ($q) => $q->whereNull('vip_expires_at')->orWhere('vip_expires_at', '>', now()))
            ->count();

        $expiringSoon = User::with('vipPlanRef:id,name,badge')
            ->where('vip_status', 'active')
            ->whereNotNull('vip_expires_at')
            ->whereBetween('vip_expires_at', [now(), now()->addDays(7)])
            ->orderBy('vip_expires_at')
            ->get(['id', 'name', 'email', 'vip_plan_id', 'vip_plan', 'vip_expires_at']);

        $now = now();
        $currentMonthKey = $now->format('Y-m');
        $currentPeriodScope = function ($query) use ($now, $currentMonthKey): void {
            $query->where('period_type', 'monthly')
                ->where(function ($q) use ($now, $currentMonthKey): void {
                    $q->where(function ($active) use ($now): void {
                        $active->whereNotNull('period_starts_at')
                            ->whereNotNull('period_ends_at')
                            ->where('period_starts_at', '<=', $now)
                            ->where('period_ends_at', '>=', $now);
                    })->orWhere(function ($legacy) use ($currentMonthKey): void {
                        $legacy->whereNull('period_starts_at')
                            ->where('period_key', $currentMonthKey);
                    });
                });
        };

        $monthlyUsage = VipUsageCounter::query()
            ->tap($currentPeriodScope)
            ->selectRaw('COALESCE(SUM(convert_used),0) as converts, COALESCE(SUM(request_used),0) as requests, COALESCE(SUM(download_used),0) as downloads')
            ->first();

        $planStats = VipPlan::withCount([
            'users as active_users_count' => fn ($q) => $q->where('vip_status', 'active')
                ->where(fn ($sub) => $sub->whereNull('vip_expires_at')->orWhere('vip_expires_at', '>', now())),
        ])->orderBy('sort_order')->get()->map(function (VipPlan $p) use ($currentPeriodScope) {
            $userIds = User::where('vip_plan_id', $p->id)->pluck('id');
            $usage = $userIds->isEmpty()
                ? ['converts' => 0, 'requests' => 0, 'downloads' => 0]
                : VipUsageCounter::whereIn('user_id', $userIds)
                    ->tap($currentPeriodScope)
                    ->selectRaw('COALESCE(SUM(convert_used),0) as converts, COALESCE(SUM(request_used),0) as requests, COALESCE(SUM(download_used),0) as downloads')
                    ->first()
                    ->toArray();

            return [
                'id' => $p->id,
                'name' => $p->name,
                'is_active' => (bool) $p->is_active,
                'active_users_count' => (int) $p->active_users_count,
                'converts' => (int) ($usage['converts'] ?? 0),
                'requests' => (int) ($usage['requests'] ?? 0),
                'downloads' => (int) ($usage['downloads'] ?? 0),
            ];
        });

        $blockedToday = VipAccessLog::where('created_at', '>=', now()->startOfDay())->count();
        $totalConvertsMonth = ConversionJob::where('status', 'completed')->where('created_at', '>=', now()->startOfMonth())->count();
        $totalRequestsMonth = SupportRequest::where('type', 'audio_request')->where('created_at', '>=', now()->startOfMonth())->count();

        return response()->json([
            'kpis' => [
                'active_vip_users' => $activeUsersCount,
                'active_plans' => VipPlan::where('is_active', true)->count(),
                'expiring_7_days' => $expiringSoon->count(),
                'blocked_today' => $blockedToday,
                'monthly_converts' => (int) ($monthlyUsage->converts ?? 0),
                'monthly_requests' => (int) ($monthlyUsage->requests ?? 0),
                'monthly_downloads' => (int) ($monthlyUsage->downloads ?? 0),
                'completed_jobs_month' => $totalConvertsMonth,
                'audio_requests_month' => $totalRequestsMonth,
            ],
            'expiring_soon' => $expiringSoon,
            'plan_stats' => $planStats,
        ]);
    }

    public function historyIndex(Request $request): JsonResponse
    {
        $limit = min(200, max(10, (int) $request->query('limit', 80)));

        $rows = VipSubscriptionHistory::with([
            'user:id,name,email',
            'plan:id,name',
            'previousPlan:id,name',
            'actor:id,name',
        ])
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', $a))
            ->when($request->query('user_id'), fn ($q, $u) => $q->where('user_id', (int) $u))
            ->latest()
            ->limit($limit)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function accessLogsIndex(Request $request): JsonResponse
    {
        $limit = min(200, max(10, (int) $request->query('limit', 80)));

        $rows = VipAccessLog::with([
            'user:id,name,email',
            'plan:id,name',
        ])
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', $a))
            ->when($request->query('user_id'), fn ($q, $u) => $q->where('user_id', (int) $u))
            ->latest()
            ->limit($limit)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function installmentsIndex(Request $request, VipAccessService $vip): JsonResponse
    {
        $filter = (string) $request->query('filter', 'all');
        $todayStr = now()->format('Y-m-d');
        $inSevenDaysStr = now()->addDays(7)->format('Y-m-d');

        $users = User::with([
            'vipPlanRef:id,name',
            'installmentTargetPlan:id,name',
            'vipInstallments' => fn ($q) => $q->whereIn('status', ['paid', 'pending'])
                ->orderBy('installment_number')
                ->orderBy('id'),
        ])
            ->where('vip_is_installment', true)
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'email',
                'vip_plan_id',
                'vip_plan',
                'vip_expires_at',
                'vip_is_installment',
                'vip_installment_total',
                'vip_installment_remaining',
                'vip_installment_target_plan_id',
                'vip_installment_target_cycle',
            ]);

        $items = $users->map(function (User $user) use ($vip): array {
            $summary = $vip->formatInstallmentSummary($user) ?? [
                'total' => 0,
                'paid' => 0,
                'remaining' => 0,
                'target_plan_id' => null,
                'target_plan_name' => null,
                'target_cycle' => null,
                'next_due_date' => null,
                'overdue_count' => 0,
                'schedule' => [],
            ];

            return [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'current_plan' => $user->vipPlanRef ? [
                    'id' => $user->vipPlanRef->id,
                    'name' => $user->vipPlanRef->name,
                ] : ($user->vip_plan ? ['id' => null, 'name' => $user->vip_plan] : null),
                'target_plan' => $user->installmentTargetPlan ? [
                    'id' => $user->installmentTargetPlan->id,
                    'name' => $user->installmentTargetPlan->name,
                ] : null,
                'target_cycle' => $summary['target_cycle'],
                'vip_expires_at' => $user->vip_expires_at?->toIso8601String(),
                'total' => $summary['total'],
                'paid' => $summary['paid'],
                'remaining' => $summary['remaining'],
                'next_due_date' => $summary['next_due_date'],
                'overdue_count' => $summary['overdue_count'],
                'schedule' => $summary['schedule'],
            ];
        });

        $totalOverdueInstallments = $items->sum('overdue_count');
        $overdueUsersCount = $items->filter(fn (array $item) => $item['overdue_count'] > 0)->count();
        $upcoming7DaysCount = $items->filter(function (array $item) use ($todayStr, $inSevenDaysStr): bool {
            $next = $item['next_due_date'];

            return $next !== null && $next >= $todayStr && $next <= $inSevenDaysStr;
        })->count();

        $totalPendingAmount = $items->sum(function (array $item): int {
            return collect($item['schedule'])
                ->where('status', 'pending')
                ->sum(fn (array $row) => (int) ($row['amount'] ?? 0));
        });

        $filtered = match ($filter) {
            'overdue' => $items->filter(fn (array $item) => $item['overdue_count'] > 0),
            'upcoming' => $items->filter(fn (array $item) => $item['overdue_count'] === 0 && $item['next_due_date'] !== null),
            default => $items,
        };

        $sorted = $filtered->sortBy(function (array $item): array {
            return [
                $item['overdue_count'] > 0 ? 0 : 1,
                $item['next_due_date'] ?? '9999-12-31',
                $item['user']['name'],
            ];
        })->values();

        return response()->json([
            'summary' => [
                'total_active_users' => $items->count(),
                'overdue_users_count' => $overdueUsersCount,
                'total_overdue_installments' => $totalOverdueInstallments,
                'upcoming_7_days_count' => $upcoming7DaysCount,
                'total_pending_amount' => $totalPendingAmount,
            ],
            'data' => $sorted->all(),
        ]);
    }

    private function validatePlan(Request $request, ?int $ignoreId = null): array
    {
        $slugRule = ['nullable', 'string', 'max:100'];
        if ($ignoreId) {
            $slugRule[] = "unique:vip_plans,slug,{$ignoreId}";
        }

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'slug' => $slugRule,
            'badge' => ['nullable', 'string', 'max:60'],
            'member_badge' => ['nullable', 'array'],
            'member_badge.enabled' => ['nullable', 'boolean'],
            'member_badge.text' => ['nullable', 'string', 'max:60'],
            'member_badge.icon' => ['nullable', 'string', 'max:16'],
            'member_badge.text_color' => ['nullable', 'string', 'max:20'],
            'member_badge.bg_color' => ['nullable', 'string', 'max:20'],
            'member_badge.bg_opacity' => ['nullable', 'integer', 'min:0', 'max:100'],
            'member_badge.border_color' => ['nullable', 'string', 'max:20'],
            'member_badge.border_width' => ['nullable', 'integer', 'min:0', 'max:4'],
            'member_badge.border_radius' => ['nullable', 'in:full,lg,md'],
            'member_badge.glow' => ['nullable', 'boolean'],
            'member_badge.font_weight' => ['nullable', 'in:medium,semibold,bold'],
            'member_badge.padding_x' => ['nullable', 'integer', 'min:0', 'max:32'],
            'member_badge.padding_y' => ['nullable', 'integer', 'min:0', 'max:16'],
            'description' => ['nullable', 'string', 'max:2000'],
            'monthly_price' => ['required_without:pricing_options', 'nullable', 'integer', 'min:0'],
            'yearly_price' => ['required_without:pricing_options', 'nullable', 'integer', 'min:0'],
            'pricing_options' => ['nullable', 'array'],
            'pricing_options.1' => ['nullable', 'integer', 'min:0'],
            'pricing_options.3' => ['nullable', 'integer', 'min:0'],
            'pricing_options.6' => ['nullable', 'integer', 'min:0'],
            'pricing_options.12' => ['nullable', 'integer', 'min:0'],
            'pricing_options.lifetime' => ['nullable', 'integer', 'min:0'],
            'cycle_overrides' => ['nullable', 'array'],
            'installment_options' => ['nullable', 'array'],
            'installment_options.*.cycle' => ['nullable', 'string', 'in:1,3,6,12,lifetime'],
            'installment_options.*.installment_count' => ['required_with:installment_options', 'integer', 'min:2', 'max:36'],
            'installment_options.*.monthly_amount' => ['required_with:installment_options', 'integer', 'min:1'],
            'installment_options.*.note' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'max:10'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'is_lifetime' => ['boolean'],
            'billing_cycle_mode' => ['nullable', 'in:anniversary,calendar'],
            'allow_rollover' => ['boolean'],
            'include_in_download_delay' => ['boolean'],
            'priority_level' => ['nullable', 'integer', 'min:0', 'max:100'],
            'queue_name' => ['nullable', 'in:convert,vip_convert'],
            'all_codecs_allowed' => ['boolean'],
            'daily_convert_limit' => ['nullable', 'integer', 'min:0'],
            'weekly_convert_limit' => ['nullable', 'integer', 'min:0'],
            'monthly_convert_limit' => ['nullable', 'integer', 'min:0'],
            'daily_request_limit' => ['nullable', 'integer', 'min:0'],
            'weekly_request_limit' => ['nullable', 'integer', 'min:0'],
            'monthly_request_limit' => ['nullable', 'integer', 'min:0'],
            'daily_download_limit' => ['nullable', 'integer', 'min:0'],
            'weekly_download_limit' => ['nullable', 'integer', 'min:0'],
            'monthly_download_limit' => ['nullable', 'integer', 'min:0'],
            'daily_zip_download_limit' => ['nullable', 'integer', 'min:0'],
            'weekly_zip_download_limit' => ['nullable', 'integer', 'min:0'],
            'monthly_zip_download_limit' => ['nullable', 'integer', 'min:0'],
            'daily_torrent_limit' => ['nullable', 'integer', 'min:0'],
            'weekly_torrent_limit' => ['nullable', 'integer', 'min:0'],
            'monthly_torrent_limit' => ['nullable', 'integer', 'min:0'],
            'concurrent_convert_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'max_file_size_mb' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'min_bitrate_kbps' => ['nullable', 'integer', 'min:16', 'max:20000'],
            'max_bitrate_kbps' => ['nullable', 'integer', 'min:16', 'max:20000'],
            'max_download_bitrate_kbps' => ['nullable', 'integer', 'min:16', 'max:20000'],
            'max_download_speed_kbps' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'max_concurrent_downloads' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'max_connections_per_download' => ['nullable', 'integer', 'min:0', 'max:100'],
            'max_zip_size_mb' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'max_zip_file_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'max_download_list_items' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'max_torrent_size_gb' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'download_priority' => ['nullable', 'integer', 'min:0', 'max:100'],
            'allowed_channels' => ['nullable', 'array'],
            'features' => ['nullable', 'array'],
            'is_popular' => ['boolean'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'audio_codec_ids' => ['nullable', 'array'],
            'audio_codec_ids.*' => ['integer', 'exists:audio_codecs,id'],
        ];

        foreach (VipPlan::PRICING_CYCLES as $cycle) {
            $prefix = "cycle_overrides.{$cycle}";
            $rules[$prefix] = ['nullable', 'array'];
            $rules["{$prefix}.daily_convert_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.weekly_convert_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.monthly_convert_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.daily_request_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.weekly_request_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.monthly_request_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.daily_download_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.weekly_download_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.monthly_download_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.daily_zip_download_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.weekly_zip_download_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.monthly_zip_download_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.daily_torrent_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.weekly_torrent_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.monthly_torrent_limit"] = ['nullable', 'integer', 'min:0'];
            $rules["{$prefix}.concurrent_convert_limit"] = ['nullable', 'integer', 'min:1', 'max:100'];
            $rules["{$prefix}.max_file_size_mb"] = ['nullable', 'integer', 'min:1', 'max:100000'];
            $rules["{$prefix}.min_bitrate_kbps"] = ['nullable', 'integer', 'min:16', 'max:20000'];
            $rules["{$prefix}.max_bitrate_kbps"] = ['nullable', 'integer', 'min:16', 'max:20000'];
            $rules["{$prefix}.max_download_bitrate_kbps"] = ['nullable', 'integer', 'min:16', 'max:20000'];
            $rules["{$prefix}.max_download_speed_kbps"] = ['nullable', 'integer', 'min:0', 'max:10000000'];
            $rules["{$prefix}.max_concurrent_downloads"] = ['nullable', 'integer', 'min:0', 'max:1000'];
            $rules["{$prefix}.max_connections_per_download"] = ['nullable', 'integer', 'min:0', 'max:100'];
            $rules["{$prefix}.max_zip_size_mb"] = ['nullable', 'integer', 'min:0', 'max:1000000'];
            $rules["{$prefix}.max_zip_file_count"] = ['nullable', 'integer', 'min:0', 'max:10000'];
            $rules["{$prefix}.max_download_list_items"] = ['nullable', 'integer', 'min:0', 'max:10000'];
            $rules["{$prefix}.max_torrent_size_gb"] = ['nullable', 'integer', 'min:0', 'max:10000'];
            $rules["{$prefix}.download_priority"] = ['nullable', 'integer', 'min:0', 'max:100'];
            $rules["{$prefix}.priority_level"] = ['nullable', 'integer', 'min:0', 'max:100'];
            $rules["{$prefix}.allowed_channels"] = ['nullable', 'array'];
            $rules["{$prefix}.queue_name"] = ['nullable', 'in:convert,vip_convert'];
            $rules["{$prefix}.allow_rollover"] = ['nullable', 'boolean'];
            $rules["{$prefix}.include_in_download_delay"] = ['nullable', 'boolean'];
            $rules["{$prefix}.all_codecs_allowed"] = ['nullable', 'boolean'];
            $rules["{$prefix}.audio_codec_ids"] = ['nullable', 'array'];
            $rules["{$prefix}.audio_codec_ids.*"] = ['integer', 'exists:audio_codecs,id'];
        }

        $data = $request->validate($rules);

        if (array_key_exists('cycle_overrides', $data)) {
            $data['cycle_overrides'] = $this->normalizeCycleOverrides($data['cycle_overrides']);
        }

        if (array_key_exists('pricing_options', $data) && is_array($data['pricing_options'])) {
            $normalized = [];
            foreach (VipPlan::PRICING_CYCLES as $cycle) {
                $val = $data['pricing_options'][$cycle] ?? null;
                $normalized[$cycle] = ($val === null || $val === '') ? null : (int) $val;
            }
            $data['pricing_options'] = $normalized;
            $data['monthly_price'] = $normalized['1'] ?? 0;
            $data['yearly_price'] = $normalized['12'] ?? 0;
        } else {
            $data['monthly_price'] = (int) ($data['monthly_price'] ?? 0);
            $data['yearly_price'] = (int) ($data['yearly_price'] ?? 0);
        }

        $data['description'] = $data['description'] ?? '';
        $data['features'] = $data['features'] ?? [];
        $data['currency'] = $data['currency'] ?? 'TRY';
        $data['billing_cycle_mode'] = $data['billing_cycle_mode'] ?? 'anniversary';
        $data['queue_name'] = $data['queue_name'] ?? 'convert';
        $data['priority_level'] = $data['priority_level'] ?? 0;
        $data['sort_order'] = $data['sort_order'] ?? 0;
        if (! empty($data['is_lifetime'])) {
            $data['duration_days'] = null;
        }

        return $data;
    }

    /**
     * Normalize per-cycle overrides while preserving explicit null values
     * (which represent unlimited overrides rather than inheriting from base plan).
     *
     * @param  array<string, mixed>|null  $raw
     * @return array<string, array<string, mixed>>|null
     */
    private function normalizeCycleOverrides(?array $raw): ?array
    {
        if (! is_array($raw) || count($raw) === 0) {
            return null;
        }

        $allowedKeys = array_merge(
            VipAccessService::LIMIT_KEYS,
            ['allowed_channels', 'queue_name', 'allow_rollover', 'include_in_download_delay', 'all_codecs_allowed', 'audio_codec_ids']
        );

        $normalized = [];
        foreach (VipPlan::PRICING_CYCLES as $cycle) {
            $cycleInput = $raw[$cycle] ?? null;
            if (! is_array($cycleInput) || count($cycleInput) === 0) {
                continue;
            }

            $cleaned = [];
            foreach ($cycleInput as $k => $v) {
                if (! in_array($k, $allowedKeys, true)) {
                    continue;
                }
                if (in_array($k, VipAccessService::LIMIT_KEYS, true)) {
                    $cleaned[$k] = ($v === null || $v === '') ? null : (int) $v;
                } elseif ($k === 'allowed_channels') {
                    $cleaned[$k] = is_array($v) ? array_values(array_filter(array_map('strval', $v))) : null;
                } elseif ($k === 'audio_codec_ids') {
                    $cleaned[$k] = is_array($v) ? array_values(array_map('intval', $v)) : null;
                } elseif ($k === 'all_codecs_allowed' || $k === 'allow_rollover' || $k === 'include_in_download_delay') {
                    if ($v !== null) {
                        $cleaned[$k] = (bool) $v;
                    }
                } elseif ($k === 'queue_name' && in_array($v, ['convert', 'vip_convert'], true)) {
                    $cleaned[$k] = $v;
                }
            }

            if (count($cleaned) > 0) {
                $normalized[$cycle] = $cleaned;
            }
        }

        return count($normalized) > 0 ? $normalized : null;
    }
}
