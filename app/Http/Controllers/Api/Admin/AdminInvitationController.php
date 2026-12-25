<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\InvitationAuditLog;
use App\Models\InvitationGroupRule;
use App\Models\InvitationRedemption;
use App\Models\InvitationSetting;
use App\Models\InvitationTransaction;
use App\Models\User;
use App\Notifications\Account\AccountStatusChangedNotification;
use App\Services\Invitation\InvitationAuditService;
use App\Services\Invitation\InvitationBalanceService;
use App\Services\Invitation\InvitationService;
use App\Services\Invitation\InvitationSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminInvitationController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitationService,
        private readonly InvitationBalanceService $balanceService,
        private readonly InvitationSettingsService $settingsService,
        private readonly InvitationAuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Invitation::query()
            ->with([
                'inviter:id,name,email',
                'creator:id,name',
                'redemptions.invitedUser:id,name,account_status,created_at',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($source = $request->query('source')) {
            $query->where('source', $source);
        }

        if ($inviterId = $request->query('inviter_id')) {
            $query->where('inviter_id', (int) $inviterId);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search): void {
                $q->where('code_masked', 'like', "%{$search}%")
                    ->orWhere('email_constraint', 'like', "%{$search}%")
                    ->orWhereHas('inviter', fn ($uq) => $uq->where('name', 'like', "%{$search}%"));
            });
        }

        if ($dateFrom = $request->query('date_from')) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->query('date_to')) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $invitations = $query->latest('id')->paginate((int) $request->query('per_page', 20));

        return response()->json($invitations);
    }

    public function show(int $id): JsonResponse
    {
        $invitation = Invitation::query()
            ->with([
                'inviter:id,name,email,role,vip_plan',
                'creator:id,name',
                'revoker:id,name',
                'redemptions.invitedUser:id,name,email,account_status,created_at',
            ])
            ->findOrFail($id);

        return response()->json(['invitation' => $invitation]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'validity_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'email_constraint' => ['nullable', 'email', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->invitationService->createForAdmin($request->user(), $validated);
        $rawCode = $result['raw_code'];

        return response()->json([
            'message' => 'Yönetici davetiyesi oluşturuldu. Tam kod güvenlik nedeniyle yalnızca bir kez gösterilir.',
            'raw_code' => $rawCode,
            'invite_url' => url('/register?invite='.urlencode($rawCode)),
            'invitation' => $result['invitation'],
        ], 201);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'block' => ['boolean'],
            'refund' => ['nullable', 'boolean'],
        ]);

        $invitation = Invitation::findOrFail($id);
        $updated = $this->invitationService->revoke(
            invitation: $invitation,
            actor: $request->user(),
            reason: $validated['reason'],
            refundOverride: $validated['refund'] ?? null,
            block: (bool) ($validated['block'] ?? false),
        );

        return response()->json([
            'message' => ($validated['block'] ?? false) ? 'Davetiye engellendi.' : 'Davetiye iptal edildi.',
            'invitation' => $updated,
        ]);
    }

    public function manageUserBalance(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:grant,deduct,reset,block,unblock'],
            'amount' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $target = User::findOrFail($userId);
        $actor = $request->user();
        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($reason === '') {
            $reason = 'Yönetici tarafından güncellendi';
        }

        switch ($validated['action']) {
            case 'grant':
                $amount = (int) ($validated['amount'] ?? 0);
                $this->balanceService->grant($target, $amount, $actor, $reason);
                break;
            case 'deduct':
                $amount = (int) ($validated['amount'] ?? 0);
                $this->balanceService->deduct($target, $amount, $actor, $reason);
                break;
            case 'reset':
                $this->balanceService->reset($target, $actor, $reason);
                break;
            case 'block':
                $this->balanceService->setUserBlocked($target, true, $actor, $reason);
                break;
            case 'unblock':
                $this->balanceService->setUserBlocked($target, false, $actor, $reason);
                break;
        }

        return response()->json([
            'message' => 'Kullanıcı davetiye bakiyesi güncellendi.',
            'balance' => $this->balanceService->getOrCreateBalance($target->fresh()),
        ]);
    }

    public function bulkGrant(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_type' => ['required', 'in:vip_plan,role,all_users,user_ids'],
            'vip_plan_id' => ['nullable', 'integer', 'exists:vip_plans,id'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'preview' => ['boolean'],
        ]);

        $query = User::query();

        if ($validated['target_type'] === 'vip_plan') {
            $query->where('vip_plan_id', (int) ($validated['vip_plan_id'] ?? 0))
                ->where('vip_status', 'active');
        } elseif ($validated['target_type'] === 'role') {
            $roleId = (int) ($validated['role_id'] ?? 0);
            $query->whereHas('roles', fn ($q) => $q->where('roles.id', $roleId));
        } elseif ($validated['target_type'] === 'user_ids') {
            $query->whereIn('id', $validated['user_ids'] ?? [0]);
        }

        if ($request->boolean('preview')) {
            $count = (clone $query)->count();
            $sample = (clone $query)->select(['id', 'name', 'email', 'vip_plan'])->limit(10)->get();

            return response()->json([
                'preview' => true,
                'target_count' => $count,
                'total_to_grant' => $count * (int) $validated['amount'],
                'sample_users' => $sample,
            ]);
        }

        $users = $query->get();
        $batchId = (string) Str::uuid();
        $result = $this->balanceService->bulkGrant(
            users: $users,
            amount: (int) $validated['amount'],
            actor: $request->user(),
            reason: $validated['reason'],
            batchId: $batchId,
        );

        return response()->json([
            'message' => "{$result['processed']} kullanıcıya toplam {$result['total_granted']} davetiye hakkı tanımlandı.",
            'result' => $result,
        ]);
    }

    public function bulkReset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_type' => ['nullable', 'in:all_users,vip_plan,role,user_ids'],
            'vip_plan_id' => ['nullable', 'integer', 'exists:vip_plans,id'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'preview' => ['boolean'],
        ]);

        $targetType = $validated['target_type'] ?? 'all_users';

        $query = User::query()
            ->whereHas('invitationBalance', fn ($q) => $q->where('available', '>', 0));

        if ($targetType === 'vip_plan') {
            $query->where('vip_plan_id', (int) ($validated['vip_plan_id'] ?? 0))
                ->where('vip_status', 'active');
        } elseif ($targetType === 'role') {
            $roleId = (int) ($validated['role_id'] ?? 0);
            $query->whereHas('roles', fn ($q) => $q->where('roles.id', $roleId));
        } elseif ($targetType === 'user_ids') {
            $query->whereIn('id', $validated['user_ids'] ?? [0]);
        }

        if ($request->boolean('preview')) {
            $userIds = (clone $query)->pluck('id');
            $totalToReset = (int) \App\Models\InvitationBalance::query()
                ->whereIn('user_id', $userIds)
                ->sum('available');

            return response()->json([
                'preview' => true,
                'target_count' => $userIds->count(),
                'total_to_reset' => $totalToReset,
            ]);
        }

        $users = $query->get();
        $result = $this->balanceService->bulkReset(
            users: $users,
            actor: $request->user(),
            reason: $validated['reason'],
        );

        return response()->json([
            'message' => "{$result['processed']} üyenin toplam {$result['total_reset']} davetiye hakkı sıfırlandı.",
            'result' => $result,
        ]);
    }

    public function userProfile(int $userId): JsonResponse
    {
        $user = User::query()
            ->with([
                'invitationBalance',
                'invitationRedemption.inviter:id,name,email,account_status',
                'invitationRedemption.invitation:id,code_masked,source',
                'invitedRedemptions.invitedUser:id,name,email,account_status,created_at',
            ])
            ->findOrFail($userId);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'account_status' => $user->account_status,
                'vip_plan' => $user->vip_plan,
                'created_at' => $user->created_at?->toIso8601String(),
                'balance' => $this->balanceService->getOrCreateBalance($user),
                'invited_by' => $user->invitationRedemption?->inviter,
                'used_invitation' => $user->invitationRedemption?->invitation,
                'redeemed_at' => $user->invitationRedemption?->redeemed_at?->toIso8601String(),
                'direct_invitees' => $user->invitedRedemptions->map(fn ($r) => [
                    'id' => $r->invitedUser?->id,
                    'name' => $r->invitedUser?->name,
                    'account_status' => $r->invitedUser?->account_status,
                    'redeemed_at' => $r->redeemed_at?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    public function reports(): JsonResponse
    {
        $totalCreated = Invitation::count();
        $activeCount = Invitation::whereIn('status', [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->count();
        $usedCount = Invitation::where('status', Invitation::STATUS_USED)->count();
        $partiallyUsedCount = Invitation::where('status', Invitation::STATUS_PARTIALLY_USED)->count();
        $expiredCount = Invitation::where('status', Invitation::STATUS_EXPIRED)->count();
        $revokedCount = Invitation::whereIn('status', [Invitation::STATUS_REVOKED, Invitation::STATUS_BLOCKED])->count();

        $totalCapacity = (int) Invitation::sum('max_uses');
        $usedCapacity = (int) Invitation::sum('used_count');
        $invitedUsersCount = InvitationRedemption::count();
        $codesWithRedemption = Invitation::where('used_count', '>', 0)->count();

        $codeConversionRate = $totalCreated > 0 ? round(($codesWithRedemption / $totalCreated) * 100, 1) : 0.0;
        $capacityUtilizationRate = $totalCapacity > 0 ? round(($usedCapacity / $totalCapacity) * 100, 1) : 0.0;

        $pendingApprovals = User::where('account_status', 'pending_approval')
            ->select(['id', 'name', 'email', 'created_at'])
            ->latest()
            ->limit(25)
            ->get();

        return response()->json([
            'summary' => [
                'total_created' => $totalCreated,
                'active' => $activeCount,
                'used' => $usedCount,
                'partially_used' => $partiallyUsedCount,
                'expired' => $expiredCount,
                'revoked_or_blocked' => $revokedCount,
                'total_capacity' => $totalCapacity,
                'used_capacity' => $usedCapacity,
                'invited_users_count' => $invitedUsersCount,
                'code_conversion_rate' => $codeConversionRate,
                'capacity_utilization_rate' => $capacityUtilizationRate,
            ],
            'pending_approvals' => $pendingApprovals,
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json([
            'settings' => $this->settingsService->get(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'registration_mode' => ['sometimes', 'in:'.implode(',', [
                InvitationSetting::MODE_OPEN,
                InvitationSetting::MODE_INVITE_ONLY,
                InvitationSetting::MODE_CLOSED,
            ])],
            'generation_enabled' => ['sometimes', 'boolean'],
            'default_max_uses' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'default_validity_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'new_user_initial_quota' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'max_active_invitations_per_user' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'allow_user_revoke' => ['sometimes', 'boolean'],
            'refund_on_revoke' => ['sometimes', 'boolean'],
            'refund_on_expire' => ['sometimes', 'boolean'],
            'require_email_verification' => ['sometimes', 'boolean'],
            'require_admin_approval' => ['sometimes', 'boolean'],
            'auto_vip_grant_enabled' => ['sometimes', 'boolean'],
            'notifications_config' => ['sometimes', 'array'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $reason = $validated['reason'] ?? 'Sistem ayarları güncellendi';
        unset($validated['reason']);

        $updated = $this->settingsService->update($validated, $request->user(), $reason);

        return response()->json([
            'message' => 'Davetiye sistemi ayarları güncellendi.',
            'settings' => $updated,
        ]);
    }

    public function rulesIndex(): JsonResponse
    {
        $rules = InvitationGroupRule::query()
            ->with(['vipPlan:id,name', 'role:id,name'])
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();

        return response()->json(['rules' => $rules]);
    }

    public function ruleStore(Request $request): JsonResponse
    {
        $validated = $this->validateRule($request);
        $rule = InvitationGroupRule::create($validated);

        $this->audit->log(
            actor: $request->user(),
            action: 'rule.created',
            targetType: 'invitation_group_rule',
            targetId: $rule->id,
            afterValues: $rule->toArray(),
            reason: 'VIP/Grup kuralı oluşturuldu',
        );

        return response()->json([
            'message' => 'Kural oluşturuldu.',
            'rule' => $rule->load(['vipPlan:id,name', 'role:id,name']),
        ], 201);
    }

    public function ruleUpdate(Request $request, int $id): JsonResponse
    {
        $rule = InvitationGroupRule::findOrFail($id);
        $before = $rule->toArray();
        $validated = $this->validateRule($request);
        $rule->update($validated);

        $this->audit->log(
            actor: $request->user(),
            action: 'rule.updated',
            targetType: 'invitation_group_rule',
            targetId: $rule->id,
            beforeValues: $before,
            afterValues: $rule->fresh()->toArray(),
            reason: 'VIP/Grup kuralı güncellendi',
        );

        return response()->json([
            'message' => 'Kural güncellendi.',
            'rule' => $rule->load(['vipPlan:id,name', 'role:id,name']),
        ]);
    }

    public function ruleDestroy(Request $request, int $id): JsonResponse
    {
        $rule = InvitationGroupRule::findOrFail($id);
        $before = $rule->toArray();
        $rule->delete();

        $this->audit->log(
            actor: $request->user(),
            action: 'rule.deleted',
            targetType: 'invitation_group_rule',
            targetId: $id,
            beforeValues: $before,
            reason: 'VIP/Grup kuralı silindi',
        );

        return response()->json(['message' => 'Kural silindi.']);
    }

    public function logs(Request $request): JsonResponse
    {
        $auditLogs = InvitationAuditLog::query()
            ->latest('id')
            ->paginate(25, ['*'], 'audit_page');

        $transactions = InvitationTransaction::query()
            ->with(['user:id,name', 'actor:id,name'])
            ->latest('id')
            ->paginate(25, ['*'], 'tx_page');

        return response()->json([
            'audit_logs' => $auditLogs,
            'transactions' => $transactions,
        ]);
    }

    public function export(): StreamedResponse
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="tsi-invitations-report.csv"',
        ];

        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                'ID',
                'Maskelenmiş Kod',
                'Kaynak',
                'Davet Eden ID',
                'Davet Eden',
                'Durum',
                'Kullanım',
                'Kapasite',
                'Oluşturulma',
                'Son Geçerlilik',
            ]);

            Invitation::query()
                ->with('inviter:id,name')
                ->orderBy('id')
                ->chunk(200, function ($rows) use ($handle): void {
                    foreach ($rows as $row) {
                        fputcsv($handle, [
                            $row->id,
                            $row->code_masked,
                            $row->source,
                            $row->inviter_id ?? '',
                            $row->inviter?->name ?? 'Sistem',
                            $row->status,
                            $row->used_count,
                            $row->max_uses,
                            $row->created_at?->toDateTimeString() ?? '',
                            $row->expires_at?->toDateTimeString() ?? '',
                        ]);
                    }
                });

            fclose($handle);
        }, 'tsi-invitations-report.csv', $headers);
    }

    public function approveUser(Request $request, int $userId): JsonResponse
    {
        $user = User::findOrFail($userId);
        $user->forceFill(['account_status' => 'active'])->save();

        try {
            $user->notify(new AccountStatusChangedNotification('approved'));
        } catch (\Throwable) {
            // Do not fail approval if mail queue dispatch fails.
        }

        $this->audit->log(
            actor: $request->user(),
            action: 'user.approved',
            targetType: 'user',
            targetId: $user->id,
            beforeValues: ['account_status' => 'pending_approval'],
            afterValues: ['account_status' => 'active'],
            reason: 'Bekleyen kullanıcı hesabı onaylandı',
        );

        return response()->json(['message' => 'Kullanıcı hesabı onaylandı.']);
    }

    public function rejectUser(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $user = User::findOrFail($userId);
        $user->forceFill(['account_status' => 'rejected'])->save();

        try {
            $user->notify(new AccountStatusChangedNotification(
                event: 'rejected',
                reason: $validated['reason'] ?? null,
            ));
        } catch (\Throwable) {
            // Do not fail rejection if mail queue dispatch fails.
        }

        $this->audit->log(
            actor: $request->user(),
            action: 'user.rejected',
            targetType: 'user',
            targetId: $user->id,
            beforeValues: ['account_status' => 'pending_approval'],
            afterValues: ['account_status' => 'rejected'],
            reason: $validated['reason'] ?? 'Bekleyen kullanıcı hesabı reddedildi',
        );

        return response()->json(['message' => 'Kullanıcı hesabı reddedildi.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRule(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'target_type' => ['required', 'in:vip_plan,role'],
            'vip_plan_id' => ['nullable', 'required_if:target_type,vip_plan', 'integer', 'exists:vip_plans,id'],
            'role_id' => ['nullable', 'required_if:target_type,role', 'integer', 'exists:roles,id'],
            'priority' => ['integer', 'min:0', 'max:1000'],
            'initial_grant' => ['integer', 'min:0', 'max:1000'],
            'periodic_grant' => ['integer', 'min:0', 'max:1000'],
            'period_days' => ['integer', 'min:1', 'max:365'],
            'balance_cap' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'active_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'reclaim_on_expire' => ['boolean'],
            'enabled' => ['boolean'],
        ]);
    }
}
