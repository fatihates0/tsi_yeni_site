<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteNotice;
use App\Models\SiteNoticeDismissal;
use App\Models\SiteNoticeView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NoticeController extends Controller
{
    public function active(Request $request): JsonResponse
    {
        $user = $request->user();
        $now = now();
        $today = $now->toDateString();

        $notices = SiteNotice::query()
            ->currentlyScheduled($now)
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (SiteNotice $notice): bool => $notice->matchesUser($user))
            ->values();

        if ($notices->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $dismissedIds = [];
        $dailyViewsByNotice = [];

        if ($user !== null) {
            $noticeIds = $notices->pluck('id')->all();

            $dismissedIds = SiteNoticeDismissal::query()
                ->where('user_id', $user->id)
                ->whereIn('notice_id', $noticeIds)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                })
                ->pluck('notice_id')
                ->all();

            $dailyViewsByNotice = SiteNoticeView::query()
                ->where('user_id', $user->id)
                ->whereIn('notice_id', $noticeIds)
                ->whereDate('view_date', $today)
                ->pluck('view_count', 'notice_id')
                ->all();
        }

        $payload = [];
        foreach ($notices as $notice) {
            if ($notice->is_dismissible && in_array($notice->id, $dismissedIds, true)) {
                continue;
            }

            $viewsUsed = (int) ($dailyViewsByNotice[$notice->id] ?? 0);
            if ($notice->daily_limit !== null && $notice->daily_limit > 0 && $viewsUsed >= $notice->daily_limit) {
                continue;
            }

            $payload[] = $notice->toPublicPayload($viewsUsed);
        }

        return response()->json(['data' => $payload]);
    }

    public function recordView(Request $request, int $id): JsonResponse
    {
        $notice = SiteNotice::query()->currentlyScheduled()->findOrFail($id);
        $notice->increment('view_count');

        $user = $request->user();
        $dailyViewsUsed = 1;

        if ($user !== null) {
            $today = now()->toDateString();

            $dailyViewsUsed = DB::transaction(function () use ($notice, $user, $today): int {
                $view = SiteNoticeView::query()
                    ->where('notice_id', $notice->id)
                    ->where('user_id', $user->id)
                    ->whereDate('view_date', $today)
                    ->lockForUpdate()
                    ->first();

                if ($view === null) {
                    $view = SiteNoticeView::create([
                        'notice_id' => $notice->id,
                        'user_id' => $user->id,
                        'view_date' => $today,
                        'view_count' => 1,
                    ]);

                    return 1;
                }

                $view->increment('view_count');

                return $view->view_count;
            });
        }

        return response()->json([
            'ok' => true,
            'daily_views_used' => $dailyViewsUsed,
        ]);
    }

    public function dismiss(Request $request, int $id): JsonResponse
    {
        $notice = SiteNotice::query()->findOrFail($id);

        if (! $notice->is_dismissible) {
            return response()->json(['message' => 'Bu uyarı kapatılamaz.'], 422);
        }

        $notice->increment('dismiss_count');

        $user = $request->user();
        if ($user !== null && $notice->dismiss_mode !== 'session') {
            $expiresAt = $notice->dismiss_mode === 'until_tomorrow' ? now()->addDay() : null;

            SiteNoticeDismissal::updateOrCreate(
                [
                    'notice_id' => $notice->id,
                    'user_id' => $user->id,
                ],
                [
                    'dismissed_at' => now(),
                    'expires_at' => $expiresAt,
                ]
            );
        }

        return response()->json(['ok' => true]);
    }
}
