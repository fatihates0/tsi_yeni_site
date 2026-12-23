<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AdminAuditLog::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('user_id')) {
            $this->scopeForUser($query, (int) $request->input('user_id'));
        }

        if ($request->filled('actor_id')) {
            $query->where('actor_id', (int) $request->input('actor_id'));
        }

        $this->applyFilters($query, $request);

        $perPage = min(100, max(5, (int) $request->input('per_page', 25)));
        $logs = $query->paginate($perPage);

        return response()->json([
            'logs' => $logs,
        ]);
    }

    public function userLogs(Request $request, int $id): JsonResponse
    {
        User::query()->select('id')->findOrFail($id);

        $query = AdminAuditLog::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->scopeForUser($query, $id);
        $this->applyFilters($query, $request);

        $perPage = min(100, max(5, (int) $request->input('per_page', 15)));
        $logs = $query->paginate($perPage);

        return response()->json([
            'logs' => $logs,
        ]);
    }

    /**
     * Scope audit logs to entries where the given user is either the actor or the target.
     */
    private function scopeForUser(Builder $query, int $userId): void
    {
        $query->where(function (Builder $q) use ($userId): void {
            $q->where('actor_id', $userId)
                ->orWhere(function (Builder $targetQuery) use ($userId): void {
                    $targetQuery->where('target_type', User::class)
                        ->where('target_id', (string) $userId);
                });
        });
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        if ($request->filled('module')) {
            $query->where('module', (string) $request->input('module'));
        }

        if ($request->filled('action')) {
            $query->where('action', (string) $request->input('action'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', (string) $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', (string) $request->input('date_to'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function (Builder $q) use ($search): void {
                $q->where('action', 'like', "%{$search}%")
                    ->orWhere('module', 'like', "%{$search}%")
                    ->orWhere('actor_name', 'like', "%{$search}%")
                    ->orWhere('target_type', 'like', "%{$search}%")
                    ->orWhere('target_id', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%")
                    ->orWhere('old_values', 'like', "%{$search}%")
                    ->orWhere('new_values', 'like', "%{$search}%")
                    ->orWhere('metadata', 'like', "%{$search}%");
            });
        }
    }

    public function filters(): JsonResponse
    {
        $actors = AdminAuditLog::query()
            ->whereNotNull('actor_id')
            ->select(['actor_id', 'actor_name'])
            ->distinct()
            ->orderBy('actor_name')
            ->get()
            ->map(fn (AdminAuditLog $log): array => [
                'id' => $log->actor_id,
                'name' => $log->actor_name,
            ])
            ->values();

        $modules = AdminAuditLog::query()
            ->select('module')
            ->distinct()
            ->orderBy('module')
            ->pluck('module')
            ->values();

        $actions = AdminAuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action')
            ->values();

        return response()->json([
            'actors' => $actors,
            'modules' => $modules,
            'actions' => $actions,
        ]);
    }
}
