<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscriptionHistory;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    private function currentUser(Request $request): User
    {
        return $request->user() ?? User::where('email', 'yuki@turkcesesindir.com')->firstOrFail();
    }

    public function profile(Request $request, VipAccessService $vip): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json([
            'data' => $user,
            'vip_summary' => $vip->buildUserSummary($user),
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $vipHistory = VipSubscriptionHistory::with([
            'plan:id,name,price_monthly,price_yearly,is_lifetime',
            'previousPlan:id,name',
        ])
            ->where('user_id', $user->id)
            ->latest()
            ->limit(100)
            ->get();

        $downloads = DownloadLog::with('mediaItem:id,slug,type,title,poster_url')
            ->where('user_id', $user->id)
            ->latest()
            ->limit(100)
            ->get();

        $conversions = ConversionJob::where('user_id', $user->id)
            ->latest()
            ->limit(100)
            ->get([
                'id',
                'uuid',
                'audio_track_id',
                'source_title',
                'source_file',
                'output_file',
                'target_codec',
                'bitrate',
                'channels',
                'fps_sync',
                'status',
                'progress',
                'completed_at',
                'expires_at',
                'created_at',
            ]);

        return response()->json([
            'vip_history' => $vipHistory,
            'downloads' => $downloads,
            'conversions' => $conversions,
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120', Rule::unique('users', 'name')->ignore($user->id)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ], [
            'name.unique' => 'Bu kullanıcı adı zaten kullanılıyor.',
            'email.unique' => 'Bu e-posta adresi zaten kayıtlı.',
        ]);

        $name = trim($validated['name']);
        if (! preg_match('/^\p{L}/u', $name)) {
            return response()->json([
                'message' => 'Kullanıcı adı bir harf ile başlamalıdır.',
            ], 422);
        }

        $user->update([
            'name' => $name,
            'email' => strtolower(trim($validated['email'])),
        ]);

        return response()->json([
            'message' => 'Profil bilgileriniz güncellendi.',
            'data' => $user->fresh(),
        ]);
    }

    public function updateAvatar(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:2048'],
        ]);

        if ($user->avatar_url && str_starts_with($user->avatar_url, '/storage/avatars/')) {
            $oldPath = substr($user->avatar_url, strlen('/storage/'));
            Storage::disk('public')->delete($oldPath);
        }

        $path = $request->file('avatar')->store('avatars', 'public');
        $user->update(['avatar_url' => '/storage/'.$path]);

        return response()->json([
            'message' => 'Profil fotoğrafınız güncellendi.',
            'data' => $user->fresh(),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'current_password.current_password' => 'Mevcut şifreniz hatalı.',
            'password.confirmed' => 'Yeni şifreler eşleşmiyor.',
            'password.min' => 'Yeni şifre en az 6 karakter olmalıdır.',
        ]);

        $user->update(['password' => Hash::make($validated['password'])]);

        return response()->json(['message' => 'Şifreniz başarıyla güncellendi.']);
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
        $plans = VipPlan::with('audioCodecs:id,name,image_path')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (VipPlan $plan) {
                $data = $plan->toArray();
                $data['features'] = $plan->buildDynamicFeatures();

                return $data;
            });

        return response()->json([
            'data' => $plans,
        ]);
    }

    public function subscribeVip(Request $request, VipAccessService $vip): JsonResponse
    {
        $validated = $request->validate([
            'plan_slug' => ['required', 'exists:vip_plans,slug'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $plan = VipPlan::where('slug', $validated['plan_slug'])->where('is_active', true)->firstOrFail();
        $user = $this->currentUser($request);

        $expiresAt = $plan->is_lifetime
            ? null
            : ($validated['billing_cycle'] === 'yearly' ? now()->addYear() : now()->addMonth());

        $updated = $vip->assignPlan($user, $plan, [
            'starts_at' => now(),
            'expires_at' => $expiresAt,
            'transfer_mode' => 'reset',
            'note' => 'Kullanıcı paket seçimi (' . $validated['billing_cycle'] . ')',
            'meta' => ['billing_cycle' => $validated['billing_cycle']],
        ], $user);

        return response()->json([
            'message' => "{$plan->name} paketine geçişiniz başarıyla tamamlandı.",
            'data' => $updated,
            'vip_summary' => $vip->buildUserSummary($updated),
        ]);
    }

    public function siteSettings(): JsonResponse
    {
        $raw = Storage::disk('local')->exists('site_settings.json')
            ? json_decode((string) Storage::disk('local')->get('site_settings.json'), true)
            : [];

        $version = in_array($raw['carousel_version'] ?? 'v1', ['v1', 'v2'], true)
            ? ($raw['carousel_version'] ?? 'v1')
            : 'v1';

        $homeItemsLimit = (int) ($raw['home_items_limit'] ?? 16);
        if ($homeItemsLimit < 1 || $homeItemsLimit > 100) {
            $homeItemsLimit = 16;
        }

        return response()->json([
            'data' => [
                'carousel_version' => $version,
                'home_items_limit' => $homeItemsLimit,
            ],
        ]);
    }
}
