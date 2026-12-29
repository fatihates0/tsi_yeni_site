<?php

namespace App\Services;

use App\Jobs\SendBulkMailRecipientJob;
use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Models\Role;
use App\Models\User;
use App\Models\VipPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class BulkMailService
{
    public const array TARGET_TYPES = [
        'all_users' => 'Tüm Üyeler',
        'all_vip' => 'Tüm VIP Üyeler',
        'standard_users' => 'Standart Üyeler',
        'vip_plan' => 'Belirli VIP Planı',
        'role' => 'Belirli Rol',
        'single_user' => 'Tek Bir Üye',
    ];

    /**
     * Build the base query for eligible recipients in the selected group.
     *
     * @return Builder<User>
     */
    public function resolveRecipientsQuery(string $targetType, ?int $targetId = null, bool $onlyVerified = false): Builder
    {
        $query = User::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where(function (Builder $q): void {
                $q->whereNull('account_status')
                    ->orWhere('account_status', 'active');
            })
            ->where(function (Builder $q): void {
                $q->whereNull('banned_at')
                    ->orWhere(function (Builder $bq): void {
                        $bq->whereNotNull('banned_until')
                            ->where('banned_until', '<=', now());
                    });
            });

        if ($onlyVerified) {
            $query->whereNotNull('email_verified_at');
        }

        match ($targetType) {
            'all_vip' => $query->where('vip_status', 'active'),
            'standard_users' => $query->where(function (Builder $q): void {
                $q->whereNull('vip_status')
                    ->orWhere('vip_status', '!=', 'active');
            }),
            'vip_plan' => $query->where('vip_plan_id', (int) $targetId)
                ->where('vip_status', 'active'),
            'role' => $query->whereHas('roles', fn (Builder $q) => $q->where('roles.id', (int) $targetId)),
            'single_user' => $query->whereKey((int) $targetId),
            default => null,
        };

        return $query->orderBy('id');
    }

    public function resolveTargetLabel(string $targetType, ?int $targetId = null): string
    {
        if ($targetType === 'vip_plan' && $targetId !== null) {
            $planName = VipPlan::query()->whereKey($targetId)->value('name');

            return $planName ? "VIP Plan: {$planName}" : 'Belirli VIP Planı';
        }

        if ($targetType === 'role' && $targetId !== null) {
            $roleName = Role::query()->whereKey($targetId)->value('name');

            return $roleName ? "Rol: {$roleName}" : 'Belirli Rol';
        }

        if ($targetType === 'single_user' && $targetId !== null) {
            $user = User::query()->whereKey($targetId)->first(['name', 'email']);

            return $user ? "Üye: {$user->name} ({$user->email})" : 'Tek Bir Üye';
        }

        return self::TARGET_TYPES[$targetType] ?? 'Tüm Üyeler';
    }

    /**
     * Create a bulk mail campaign, persist recipients, and dispatch queued jobs sequentially.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAndQueueCampaign(User $actor, array $data): BulkMailCampaign
    {
        $targetType = (string) $data['target_type'];
        $targetId = isset($data['target_id']) ? (int) $data['target_id'] : null;
        $onlyVerified = (bool) ($data['only_verified'] ?? false);

        $recipientsQuery = $this->resolveRecipientsQuery($targetType, $targetId, $onlyVerified);
        $total = (clone $recipientsQuery)->count();

        $campaign = DB::transaction(function () use ($actor, $data, $targetType, $targetId, $onlyVerified, $total): BulkMailCampaign {
            return BulkMailCampaign::create([
                'created_by' => $actor->id,
                'channel' => (string) ($data['channel'] ?? BulkMailCampaign::CHANNEL_MAIL),
                'subject' => trim((string) $data['subject']),
                'heading' => isset($data['heading']) && trim((string) $data['heading']) !== ''
                    ? trim((string) $data['heading'])
                    : null,
                'body' => trim((string) $data['body']),
                'tone' => (string) ($data['tone'] ?? 'info'),
                'action_text' => isset($data['action_text']) && trim((string) $data['action_text']) !== ''
                    ? trim((string) $data['action_text'])
                    : null,
                'action_url' => isset($data['action_url']) && trim((string) $data['action_url']) !== ''
                    ? trim((string) $data['action_url'])
                    : null,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'target_label' => $this->resolveTargetLabel($targetType, $targetId),
                'only_verified' => $onlyVerified,
                'status' => $total > 0 ? BulkMailCampaign::STATUS_QUEUED : BulkMailCampaign::STATUS_COMPLETED,
                'total_recipients' => $total,
                'completed_at' => $total > 0 ? null : now(),
            ]);
        });

        if ($total === 0) {
            return $campaign;
        }

        $now = now();
        $recipientsQuery->select(['id', 'name', 'email'])->chunkById(200, function ($users) use ($campaign, $now): void {
            $rows = [];
            foreach ($users as $user) {
                $rows[] = [
                    'campaign_id' => $campaign->id,
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'name' => $user->name,
                    'status' => BulkMailRecipient::STATUS_PENDING,
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            BulkMailRecipient::query()->insert($rows);
        });

        BulkMailRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->orderBy('id')
            ->select('id')
            ->chunkById(200, function ($recipients): void {
                foreach ($recipients as $recipient) {
                    SendBulkMailRecipientJob::dispatch((int) $recipient->id);
                }
            });

        return $campaign->fresh();
    }

    public function cancelCampaign(BulkMailCampaign $campaign): BulkMailCampaign
    {
        return DB::transaction(function () use ($campaign): BulkMailCampaign {
            $locked = BulkMailCampaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [BulkMailCampaign::STATUS_QUEUED, BulkMailCampaign::STATUS_PROCESSING], true)) {
                return $locked;
            }

            $skippedNow = BulkMailRecipient::query()
                ->where('campaign_id', $locked->id)
                ->where('status', BulkMailRecipient::STATUS_PENDING)
                ->update(['status' => BulkMailRecipient::STATUS_SKIPPED]);

            $locked->update([
                'status' => BulkMailCampaign::STATUS_CANCELLED,
                'skipped_count' => $locked->skipped_count + $skippedNow,
                'cancelled_at' => now(),
                'completed_at' => now(),
            ]);

            return $locked->fresh();
        });
    }

    public function retryFailedRecipients(BulkMailCampaign $campaign): int
    {
        $recipientIds = DB::transaction(function () use ($campaign): array {
            $locked = BulkMailCampaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            $ids = BulkMailRecipient::query()
                ->where('campaign_id', $locked->id)
                ->where('status', BulkMailRecipient::STATUS_FAILED)
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if ($ids === []) {
                return [];
            }

            BulkMailRecipient::query()
                ->whereIn('id', $ids)
                ->update([
                    'status' => BulkMailRecipient::STATUS_PENDING,
                    'error_message' => null,
                    'failed_at' => null,
                ]);

            $locked->update([
                'status' => BulkMailCampaign::STATUS_QUEUED,
                'failed_count' => max(0, $locked->failed_count - count($ids)),
                'completed_at' => null,
            ]);

            return $ids;
        });

        foreach ($recipientIds as $recipientId) {
            SendBulkMailRecipientJob::dispatch((int) $recipientId);
        }

        return count($recipientIds);
    }
}
