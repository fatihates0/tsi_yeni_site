<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\InvitationTransaction;
use App\Services\AuditLogService;
use App\Services\Invitation\InvitationBalanceService;
use App\Services\Invitation\InvitationService;
use App\Services\Invitation\InvitationSettingsService;
use App\Services\Invitation\InvitationVipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvitationController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitationService,
        private readonly InvitationBalanceService $balanceService,
        private readonly InvitationSettingsService $settingsService,
        private readonly InvitationVipService $vipService,
        private readonly AuditLogService $auditLog,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        $settings = $this->settingsService->get();
        $balance = $this->balanceService->getOrCreateBalance($user);
        $rule = $this->vipService->resolveEffectiveRule($user);
        $activeLimit = $rule?->active_limit ?? $settings->max_active_invitations_per_user;

        $invitations = Invitation::query()
            ->where('inviter_id', $user->id)
            ->with([
                'redemptions' => fn ($q) => $q->with('invitedUser:id,name,account_status,created_at')->latest('redeemed_at'),
            ])
            ->latest()
            ->paginate(20);

        $invitations->getCollection()->transform(function (Invitation $inv): array {
            $effectiveStatus = $inv->status;
            if (in_array($inv->status, [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED], true) && $inv->isExpired()) {
                $effectiveStatus = Invitation::STATUS_EXPIRED;
            }

            return [
                'id' => $inv->id,
                'code_masked' => $inv->code_masked,
                'status' => $effectiveStatus,
                'max_uses' => $inv->max_uses,
                'used_count' => $inv->used_count,
                'remaining_uses' => $inv->remainingUses(),
                'email_constraint' => $inv->email_constraint,
                'expires_at' => $inv->expires_at?->toIso8601String(),
                'created_at' => $inv->created_at?->toIso8601String(),
                'revoked_at' => $inv->revoked_at?->toIso8601String(),
                'can_revoke' => in_array($effectiveStatus, [Invitation::STATUS_ACTIVE, Invitation::STATUS_PARTIALLY_USED], true) && $inv->used_count === 0,
                'redemptions' => $inv->redemptions->map(fn ($r) => [
                    'id' => $r->id,
                    'redeemed_at' => $r->redeemed_at?->toIso8601String(),
                    'invited_user' => $r->invitedUser ? [
                        'id' => $r->invitedUser->id,
                        'name' => $r->invitedUser->name,
                        'account_status' => $r->invitedUser->account_status,
                        'created_at' => $r->invitedUser->created_at?->toIso8601String(),
                    ] : null,
                ])->values(),
            ];
        });

        $transactions = InvitationTransaction::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (InvitationTransaction $tx) => [
                'id' => $tx->id,
                'type' => $tx->type,
                'delta_available' => $tx->delta_available,
                'delta_reserved' => $tx->delta_reserved,
                'delta_consumed' => $tx->delta_consumed,
                'balance_available_after' => $tx->balance_available_after,
                'balance_reserved_after' => $tx->balance_reserved_after,
                'balance_consumed_after' => $tx->balance_consumed_after,
                'reason' => $tx->reason,
                'created_at' => $tx->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'balance' => [
                'available' => $balance->available,
                'reserved' => $balance->reserved,
                'consumed' => $balance->consumed,
                'total_granted' => $balance->totalGranted(),
                'is_blocked' => $balance->is_blocked,
                'blocked_reason' => $balance->blocked_reason,
            ],
            'policy' => [
                'generation_enabled' => $settings->generation_enabled,
                'default_validity_days' => $settings->default_validity_days,
                'default_max_uses' => $settings->default_max_uses,
                'max_active_invitations' => $activeLimit,
                'allow_user_revoke' => $settings->allow_user_revoke,
            ],
            'invitations' => $invitations,
            'transactions' => $transactions,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        $validated = $request->validate([
            'email_constraint' => ['nullable', 'email', 'max:255'],
        ]);

        $rule = $this->vipService->resolveEffectiveRule($user);
        $result = $this->invitationService->createForUser(
            user: $user,
            emailConstraint: $validated['email_constraint'] ?? null,
            activeLimitOverride: $rule?->active_limit,
        );

        $rawCode = $result['raw_code'];
        $invitation = $result['invitation'];

        $this->auditLog->log(
            actor: $user,
            action: 'user.invitation.created',
            module: 'invitations',
            targetType: Invitation::class,
            targetId: $invitation->id,
            newValues: [
                'code_masked' => $invitation->code_masked,
                'email_constraint' => $invitation->email_constraint,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
            ],
            request: $request,
        );

        return response()->json([
            'message' => 'Davetiye kodunuz başarıyla oluşturuldu. Güvenlik nedeniyle tam kod yalnızca şimdi görüntülenir.',
            'raw_code' => $rawCode,
            'invite_url' => url('/register?invite='.urlencode($rawCode)),
            'invitation' => [
                'id' => $invitation->id,
                'code_masked' => $invitation->code_masked,
                'status' => $invitation->status,
                'max_uses' => $invitation->max_uses,
                'used_count' => $invitation->used_count,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'created_at' => $invitation->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        $settings = $this->settingsService->get();
        if (! $settings->allow_user_revoke) {
            return response()->json(['message' => 'Davetiye iptal etme özelliği şu anda devre dışı.'], 403);
        }

        $invitation = Invitation::find($id);
        if ($invitation === null || $invitation->inviter_id !== $user->id) {
            return response()->json(['message' => 'Davetiye bulunamadı.'], 404);
        }

        if ($invitation->used_count > 0) {
            return response()->json(['message' => 'Kullanılmış davetiyeler kullanıcı tarafından iptal edilemez.'], 422);
        }

        $previousStatus = $invitation->status;
        $updated = $this->invitationService->revoke(
            invitation: $invitation,
            actor: $user,
            reason: 'Kullanıcı tarafından iptal edildi',
        );

        $this->auditLog->log(
            actor: $user,
            action: 'user.invitation.revoked',
            module: 'invitations',
            targetType: Invitation::class,
            targetId: $updated->id,
            oldValues: ['status' => $previousStatus],
            newValues: ['status' => $updated->status],
            request: $request,
        );

        return response()->json([
            'message' => 'Davetiye başarıyla iptal edildi.',
            'invitation' => [
                'id' => $updated->id,
                'status' => $updated->status,
                'revoked_at' => $updated->revoked_at?->toIso8601String(),
            ],
        ]);
    }
}
