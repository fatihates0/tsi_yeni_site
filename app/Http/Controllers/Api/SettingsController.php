<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VipPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    private function currentUser(Request $request): User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->firstOrFail();
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->currentUser($request)]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        $validated = $request->validate([
            'default_format' => ['sometimes', 'string', 'max:60'],
            'default_fps' => ['sometimes', 'string', 'max:60'],
            'auto_extract' => ['sometimes', 'boolean'],
            'cdn_server' => ['sometimes', 'string', 'max:80'],
        ]);

        $user->update($validated);

        return response()->json([
            'message' => 'İndirme tercihleriniz güncellendi.',
            'data' => $user->fresh(),
        ]);
    }

    public function vipPlans(): JsonResponse
    {
        return response()->json([
            'data' => VipPlan::orderBy('sort_order')->get(),
        ]);
    }

    public function subscribeVip(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_slug' => ['required', 'exists:vip_plans,slug'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $plan = VipPlan::where('slug', $validated['plan_slug'])->firstOrFail();
        $user = $this->currentUser($request);

        $user->update([
            'vip_plan' => $plan->name === 'VIP Pro' ? 'Premium' : $plan->name,
            'vip_expires_at' => $validated['billing_cycle'] === 'yearly'
                ? now()->addYear()
                : now()->addMonth(),
        ]);

        return response()->json([
            'message' => "{$plan->name} paketine geçişiniz başarıyla tamamlandı.",
            'data' => $user->fresh(),
        ]);
    }
}
