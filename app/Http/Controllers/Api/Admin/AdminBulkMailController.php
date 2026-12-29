<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Models\Role;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\AuditLogService;
use App\Services\BulkMailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminBulkMailController extends Controller
{
    public function __construct(
        private BulkMailService $bulkMailService,
        private AuditLogService $audit,
    ) {}

    public function meta(): JsonResponse
    {
        $vipPlans = VipPlan::query()
            ->where('slug', '!=', 'standart-uye')
            ->orderBy('sort_order')
            ->get(['id', 'name', 'slug', 'is_active']);

        $roles = Role::query()
            ->orderByDesc('hierarchy_level')
            ->get(['id', 'name', 'slug', 'color']);

        $pendingQueueJobs = Schema::hasTable('jobs')
            ? DB::table('jobs')->where('queue', 'mail_gonderimi')->count()
            : 0;

        $failedQueueJobs = Schema::hasTable('failed_jobs')
            ? DB::table('failed_jobs')->where('queue', 'mail_gonderimi')->count()
            : 0;

        return response()->json([
            'target_types' => collect(BulkMailService::TARGET_TYPES)
                ->map(fn (string $label, string $key): array => ['value' => $key, 'label' => $label])
                ->values(),
            'vip_plans' => $vipPlans,
            'roles' => $roles,
            'queue_stats' => [
                'queue_name' => 'mail_gonderimi',
                'pending_jobs' => $pendingQueueJobs,
                'failed_jobs' => $failedQueueJobs,
                'active_campaigns' => BulkMailCampaign::query()
                    ->whereIn('status', [BulkMailCampaign::STATUS_QUEUED, BulkMailCampaign::STATUS_PROCESSING])
                    ->count(),
                'pending_recipients' => BulkMailRecipient::query()
                    ->where('status', BulkMailRecipient::STATUS_PENDING)
                    ->count(),
            ],
        ]);
    }

    public function searchUsers(Request $request): JsonResponse
    {
        $search = $request->string('search')->trim()->toString();

        $query = User::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where(function ($q): void {
                $q->whereNull('account_status')
                    ->orWhere('account_status', 'active');
            })
            ->where(function ($q): void {
                $q->whereNull('banned_at')
                    ->orWhere(function ($bq): void {
                        $bq->whereNotNull('banned_until')
                            ->where('banned_until', '<=', now());
                    });
            });

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        $users = $query
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'email', 'vip_plan', 'vip_status', 'email_verified_at']);

        return response()->json([
            'data' => $users,
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $validated = $this->validateTarget($request);

        $query = $this->bulkMailService->resolveRecipientsQuery(
            $validated['target_type'],
            isset($validated['target_id']) ? (int) $validated['target_id'] : null,
            (bool) ($validated['only_verified'] ?? false),
        );

        $count = (clone $query)->count();
        $sample = (clone $query)->limit(5)->get(['id', 'name', 'email', 'vip_plan']);
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $recipients = (clone $query)->paginate($perPage, ['id', 'name', 'email', 'vip_plan', 'vip_status', 'email_verified_at']);

        return response()->json([
            'count' => $count,
            'target_label' => $this->bulkMailService->resolveTargetLabel(
                $validated['target_type'],
                isset($validated['target_id']) ? (int) $validated['target_id'] : null,
            ),
            'sample' => $sample,
            'recipients' => $recipients,
        ]);
    }

    public function campaigns(Request $request): JsonResponse
    {
        $scope = $request->string('scope')->toString();

        $query = BulkMailCampaign::query()
            ->with('creator:id,name,email')
            ->orderByDesc('id');

        if ($scope === 'queue') {
            $query->whereIn('status', [BulkMailCampaign::STATUS_QUEUED, BulkMailCampaign::STATUS_PROCESSING]);
        } elseif ($scope === 'history') {
            $query->whereIn('status', [
                BulkMailCampaign::STATUS_COMPLETED,
                BulkMailCampaign::STATUS_CANCELLED,
                BulkMailCampaign::STATUS_FAILED,
            ]);
        }

        $perPage = max(1, min(50, (int) $request->input('per_page', 15)));

        return response()->json($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['nullable', 'in:mail,notification,both'],
            'target_type' => ['required', 'in:all_users,all_vip,standard_users,vip_plan,role,single_user'],
            'target_id' => ['nullable', 'integer', 'required_if:target_type,vip_plan,role,single_user'],
            'only_verified' => ['boolean'],
            'subject' => ['required', 'string', 'max:255'],
            'heading' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'tone' => ['nullable', 'in:info,success,warning,danger'],
            'action_text' => ['nullable', 'string', 'max:100'],
            'action_url' => ['nullable', 'string', 'max:500', 'required_with:action_text', 'regex:/^(\/|https?:\/\/)/i'],
        ]);

        if ($validated['target_type'] === 'vip_plan') {
            VipPlan::query()->findOrFail((int) $validated['target_id']);
        } elseif ($validated['target_type'] === 'role') {
            Role::query()->findOrFail((int) $validated['target_id']);
        } elseif ($validated['target_type'] === 'single_user') {
            User::query()->findOrFail((int) $validated['target_id']);
        }

        $campaign = $this->bulkMailService->createAndQueueCampaign($request->user(), $validated);

        $this->audit->log(
            actor: $request->user(),
            action: 'bulk_mail.queued',
            module: 'mail',
            targetType: 'bulk_mail_campaign',
            targetId: $campaign->id,
            newValues: [
                'channel' => $campaign->channel,
                'subject' => $campaign->subject,
                'target_type' => $campaign->target_type,
                'target_label' => $campaign->target_label,
                'total_recipients' => $campaign->total_recipients,
            ],
            request: $request,
        );

        return response()->json([
            'message' => $campaign->total_recipients > 0
                ? "{$campaign->total_recipients} alıcı için toplu gönderim kuyruğa eklendi."
                : 'Seçilen grupta gönderilecek uygun üye bulunamadı.',
            'campaign' => $campaign->load('creator:id,name,email'),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $campaign = BulkMailCampaign::query()
            ->with('creator:id,name,email')
            ->findOrFail($id);

        $recipientsQuery = BulkMailRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->orderBy('id');

        if ($request->filled('status') && in_array($request->string('status')->toString(), ['pending', 'sent', 'failed', 'skipped'], true)) {
            $recipientsQuery->where('status', $request->string('status')->toString());
        }

        if ($request->filled('search')) {
            $s = $request->string('search')->trim()->toString();
            $recipientsQuery->where(function ($q) use ($s): void {
                $q->where('email', 'like', "%{$s}%")
                    ->orWhere('name', 'like', "%{$s}%");
            });
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));

        return response()->json([
            'campaign' => $campaign,
            'recipients' => $recipientsQuery->paginate($perPage),
        ]);
    }

    public function queue(Request $request): JsonResponse
    {
        $activeCampaigns = BulkMailCampaign::query()
            ->with('creator:id,name,email')
            ->whereIn('status', [BulkMailCampaign::STATUS_QUEUED, BulkMailCampaign::STATUS_PROCESSING])
            ->orderBy('id')
            ->get();

        $pendingRecipients = BulkMailRecipient::query()
            ->with('campaign:id,subject,target_label,status')
            ->where('status', BulkMailRecipient::STATUS_PENDING)
            ->orderBy('id')
            ->paginate(max(1, min(100, (int) $request->input('per_page', 25))));

        $pendingQueueJobs = Schema::hasTable('jobs')
            ? DB::table('jobs')->where('queue', 'mail_gonderimi')->count()
            : 0;

        return response()->json([
            'pending_jobs_in_queue' => $pendingQueueJobs,
            'active_campaigns' => $activeCampaigns,
            'pending_recipients' => $pendingRecipients,
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $campaign = BulkMailCampaign::query()->findOrFail($id);
        $updated = $this->bulkMailService->cancelCampaign($campaign);

        $this->audit->log(
            actor: $request->user(),
            action: 'bulk_mail.cancelled',
            module: 'mail',
            targetType: 'bulk_mail_campaign',
            targetId: $updated->id,
            newValues: [
                'status' => $updated->status,
                'skipped_count' => $updated->skipped_count,
            ],
            request: $request,
        );

        return response()->json([
            'message' => 'Kampanya iptal edildi ve bekleyen gönderimler atlandı.',
            'campaign' => $updated->load('creator:id,name,email'),
        ]);
    }

    public function retryFailed(Request $request, int $id): JsonResponse
    {
        $campaign = BulkMailCampaign::query()->findOrFail($id);
        $retried = $this->bulkMailService->retryFailedRecipients($campaign);

        if ($retried > 0) {
            $this->audit->log(
                actor: $request->user(),
                action: 'bulk_mail.retried',
                module: 'mail',
                targetType: 'bulk_mail_campaign',
                targetId: $campaign->id,
                newValues: ['retried_count' => $retried],
                request: $request,
            );
        }

        return response()->json([
            'message' => $retried > 0
                ? "{$retried} başarısız alıcı yeniden kuyruğa eklendi."
                : 'Yeniden denenecek başarısız alıcı bulunamadı.',
            'retried_count' => $retried,
            'campaign' => $campaign->fresh('creator:id,name,email'),
        ]);
    }

    /**
     * @return array{target_type: string, target_id?: int|null, only_verified?: bool}
     */
    private function validateTarget(Request $request): array
    {
        return $request->validate([
            'target_type' => ['required', 'in:all_users,all_vip,standard_users,vip_plan,role,single_user'],
            'target_id' => ['nullable', 'integer', 'required_if:target_type,vip_plan,role,single_user'],
            'only_verified' => ['boolean'],
        ]);
    }
}
