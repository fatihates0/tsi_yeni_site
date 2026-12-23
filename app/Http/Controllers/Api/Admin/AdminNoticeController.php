<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\SiteNotice;
use App\Models\VipPlan;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminNoticeController extends Controller
{
    public function __construct(private AuditLogService $audit) {}

    public function meta(): JsonResponse
    {
        $now = now();

        $vipPlans = VipPlan::query()
            ->where('slug', '!=', 'standart-uye')
            ->orderBy('sort_order')
            ->get(['id', 'name', 'slug', 'is_active']);

        $roles = Role::query()
            ->orderByDesc('hierarchy_level')
            ->get(['id', 'name', 'slug', 'color']);

        $stats = [
            'total' => SiteNotice::query()->count(),
            'active_now' => SiteNotice::query()->currentlyScheduled($now)->count(),
            'scheduled_future' => SiteNotice::query()
                ->where('is_active', true)
                ->where('starts_at', '>', $now)
                ->count(),
            'expired' => SiteNotice::query()
                ->whereNotNull('ends_at')
                ->where('ends_at', '<', $now)
                ->count(),
        ];

        $mapOptions = static fn (array $items): array => collect($items)
            ->map(static fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
            ->values()
            ->all();

        return response()->json([
            'display_types' => $mapOptions(SiteNotice::DISPLAY_TYPES),
            'styles' => $mapOptions(SiteNotice::STYLES),
            'dismiss_modes' => $mapOptions(SiteNotice::DISMISS_MODES),
            'audience_types' => $mapOptions(SiteNotice::AUDIENCE_TYPES),
            'page_targeting_types' => $mapOptions(SiteNotice::PAGE_TARGETING_TYPES),
            'vip_plans' => $vipPlans,
            'roles' => $roles,
            'stats' => $stats,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = SiteNotice::query()
            ->with(['creator:id,name', 'updater:id,name'])
            ->withCount('dismissals');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('content', 'like', "%{$search}%");
            });
        }

        if ($displayType = trim((string) $request->query('display_type', ''))) {
            $query->where('display_type', $displayType);
        }

        $status = trim((string) $request->query('status', ''));
        $now = now();
        if ($status === 'active') {
            $query->currentlyScheduled($now);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        } elseif ($status === 'scheduled') {
            $query->where('is_active', true)->where('starts_at', '>', $now);
        } elseif ($status === 'expired') {
            $query->whereNotNull('ends_at')->where('ends_at', '<', $now);
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $notices = $query
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($notices);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateNotice($request);
        $actor = $request->user();

        $notice = SiteNotice::create([
            ...$data,
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);

        $this->audit->log(
            actor: $actor,
            action: 'notice.created',
            module: 'notices',
            targetType: SiteNotice::class,
            targetId: $notice->id,
            newValues: $notice->only(['title', 'display_type', 'style', 'is_active', 'is_dismissible', 'daily_limit', 'audience_type']),
            request: $request,
        );

        return response()->json([
            'message' => 'Uyarı başarıyla oluşturuldu.',
            'data' => $notice->load(['creator:id,name', 'updater:id,name'])->loadCount('dismissals'),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $notice = SiteNotice::query()->findOrFail($id);
        $oldValues = $notice->only(['title', 'display_type', 'style', 'is_active', 'is_dismissible', 'daily_limit', 'audience_type', 'starts_at', 'ends_at']);

        $data = $this->validateNotice($request);
        $actor = $request->user();

        $notice->update([
            ...$data,
            'updated_by' => $actor?->id,
        ]);

        $this->audit->log(
            actor: $actor,
            action: 'notice.updated',
            module: 'notices',
            targetType: SiteNotice::class,
            targetId: $notice->id,
            oldValues: $oldValues,
            newValues: $notice->only(['title', 'display_type', 'style', 'is_active', 'is_dismissible', 'daily_limit', 'audience_type', 'starts_at', 'ends_at']),
            request: $request,
        );

        return response()->json([
            'message' => 'Uyarı güncellendi.',
            'data' => $notice->fresh(['creator:id,name', 'updater:id,name'])->loadCount('dismissals'),
        ]);
    }

    public function toggle(Request $request, int $id): JsonResponse
    {
        $notice = SiteNotice::query()->findOrFail($id);
        $oldActive = $notice->is_active;
        $actor = $request->user();

        $notice->update([
            'is_active' => ! $oldActive,
            'updated_by' => $actor?->id,
        ]);

        $this->audit->log(
            actor: $actor,
            action: 'notice.toggled',
            module: 'notices',
            targetType: SiteNotice::class,
            targetId: $notice->id,
            oldValues: ['is_active' => $oldActive],
            newValues: ['is_active' => $notice->is_active],
            request: $request,
        );

        return response()->json([
            'message' => $notice->is_active ? 'Uyarı aktifleştirildi.' : 'Uyarı pasifleştirildi.',
            'data' => $notice->fresh(['creator:id,name', 'updater:id,name'])->loadCount('dismissals'),
        ]);
    }

    public function resetDismissals(Request $request, int $id): JsonResponse
    {
        $notice = SiteNotice::query()->findOrFail($id);
        $actor = $request->user();

        $deletedCount = DB::transaction(function () use ($notice, $actor): int {
            $deleted = $notice->dismissals()->delete();
            $notice->update([
                'dismiss_reset_at' => now(),
                'updated_by' => $actor?->id,
            ]);

            return $deleted;
        });

        $this->audit->log(
            actor: $actor,
            action: 'notice.dismissals_reset',
            module: 'notices',
            targetType: SiteNotice::class,
            targetId: $notice->id,
            metadata: ['deleted_dismissals' => $deletedCount],
            request: $request,
        );

        return response()->json([
            'message' => 'Tüm kapatma kayıtları sıfırlandı. Uyarı kullanıcılara yeniden gösterilecek.',
            'data' => $notice->fresh(['creator:id,name', 'updater:id,name'])->loadCount('dismissals'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $notice = SiteNotice::query()->findOrFail($id);
        $snapshot = $notice->only(['id', 'title', 'display_type']);
        $notice->delete();

        $this->audit->log(
            actor: $request->user(),
            action: 'notice.deleted',
            module: 'notices',
            targetType: SiteNotice::class,
            targetId: $id,
            oldValues: $snapshot,
            request: $request,
        );

        return response()->json(['message' => 'Uyarı silindi.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateNotice(Request $request): array
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['required', 'string', 'max:10000'],
            'display_type' => ['required', 'string', Rule::in(array_keys(SiteNotice::DISPLAY_TYPES))],
            'style' => ['required', 'string', Rule::in(array_keys(SiteNotice::STYLES))],
            'is_active' => ['sometimes', 'boolean'],
            'is_dismissible' => ['sometimes', 'boolean'],
            'dismiss_mode' => ['required', 'string', Rule::in(array_keys(SiteNotice::DISMISS_MODES))],
            'daily_limit' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'delay_seconds' => ['nullable', 'integer', 'min:0', 'max:300'],
            'auto_hide_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'priority' => ['nullable', 'integer', 'min:-999', 'max:999'],
            'audience_type' => ['required', 'string', Rule::in(array_keys(SiteNotice::AUDIENCE_TYPES))],
            'audience_target_id' => ['nullable', 'integer', 'min:1'],
            'page_targeting' => ['required', 'string', Rule::in(array_keys(SiteNotice::PAGE_TARGETING_TYPES))],
            'page_patterns' => ['nullable', 'string', 'max:2000'],
            'action_text' => ['nullable', 'string', 'max:120'],
            'action_url' => ['nullable', 'string', 'max:500'],
            'action_new_tab' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        if (in_array($validated['audience_type'], ['vip_plan', 'role'], true) && empty($validated['audience_target_id'])) {
            abort(422, 'Seçilen hedef kitle için plan veya rol seçmelisiniz.');
        }

        if (! in_array($validated['audience_type'], ['vip_plan', 'role'], true)) {
            $validated['audience_target_id'] = null;
        }

        $dailyLimit = isset($validated['daily_limit']) ? (int) $validated['daily_limit'] : null;
        $trimOrNull = static fn (mixed $val): ?string => is_string($val) && trim($val) !== '' ? trim($val) : null;

        return [
            'title' => $trimOrNull($validated['title'] ?? null),
            'content' => trim($validated['content']),
            'display_type' => $validated['display_type'],
            'style' => $validated['style'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'is_dismissible' => (bool) ($validated['is_dismissible'] ?? true),
            'dismiss_mode' => $validated['dismiss_mode'],
            'daily_limit' => $dailyLimit !== null && $dailyLimit > 0 ? $dailyLimit : null,
            'delay_seconds' => (int) ($validated['delay_seconds'] ?? 0),
            'auto_hide_seconds' => (int) ($validated['auto_hide_seconds'] ?? 0),
            'priority' => (int) ($validated['priority'] ?? 0),
            'audience_type' => $validated['audience_type'],
            'audience_target_id' => $validated['audience_target_id'] ?? null,
            'page_targeting' => $validated['page_targeting'],
            'page_patterns' => $trimOrNull($validated['page_patterns'] ?? null),
            'action_text' => $trimOrNull($validated['action_text'] ?? null),
            'action_url' => $trimOrNull($validated['action_url'] ?? null),
            'action_new_tab' => (bool) ($validated['action_new_tab'] ?? false),
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
        ];
    }
}
