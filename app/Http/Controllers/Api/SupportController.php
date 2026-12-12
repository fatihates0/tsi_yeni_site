<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportController extends Controller
{
    private function currentUser(Request $request): ?User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->first();
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $requests = SupportRequest::query()
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->latest()
            ->get();

        return response()->json(['data' => $requests]);
    }

    public function store(Request $request, VipAccessService $vip): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:audio_request,sync_issue,guide_question'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'fps_info' => ['nullable', 'string', 'max:60'],
            'timecode' => ['nullable', 'string', 'max:60'],
        ]);

        $user = $this->currentUser($request);
        if ($user && $validated['type'] === 'audio_request') {
            $vipError = $vip->checkCanRequest($user, $request->ip());
            if ($vipError !== null) {
                return response()->json(['message' => $vipError], 403);
            }
        }

        $record = SupportRequest::create([
            'user_id' => $user?->id,
            'type' => $validated['type'],
            'title' => $validated['title'],
            'description' => $validated['description'],
            'fps_info' => $validated['fps_info'] ?? null,
            'timecode' => $validated['timecode'] ?? null,
            'status' => 'pending',
        ]);

        if ($user && $user->role !== 'admin' && $validated['type'] === 'audio_request') {
            $vip->incrementUsageAtomic($user, 'request');
        }

        return response()->json([
            'message' => 'Talebiniz başarıyla oluşturuldu.',
            'data' => $record,
        ], 201);
    }
}
