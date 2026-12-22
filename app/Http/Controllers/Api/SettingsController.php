<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioCodec;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\User;
use App\Notifications\Auth\AccountSecurityUpdatedNotification;
use App\Models\VipPlan;
use App\Models\VipSubscriptionHistory;
use App\Services\AuditLogService;
use App\Services\SiteSettingsService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}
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
            'mail_preferences' => $user->resolvedMailPreferences(),
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $vipHistory = VipSubscriptionHistory::with([
            'plan:id,name,monthly_price,yearly_price,is_lifetime',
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

        $oldName = (string) $user->name;
        $oldEmail = strtolower(trim((string) $user->email));
        $newEmail = strtolower(trim($validated['email']));

        $user->update([
            'name' => $name,
            'email' => $newEmail,
        ]);

        $oldValues = [];
        $newValues = [];
        if ($oldName !== $name) {
            $oldValues['name'] = $oldName;
            $newValues['name'] = $name;
        }
        if ($oldEmail !== $newEmail) {
            $oldValues['email'] = $oldEmail;
            $newValues['email'] = $newEmail;
        }

        if ($oldValues !== []) {
            $this->auditLog->log(
                actor: $user,
                action: 'user.profile.updated',
                module: 'users',
                targetType: User::class,
                targetId: $user->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        }

        if ($oldEmail !== $newEmail) {
            try {
                $user->notify(new AccountSecurityUpdatedNotification('email', $newEmail));
            } catch (\Throwable) {
                // Do not fail profile update if mail queue dispatch fails.
            }
        }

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

        $oldAvatarUrl = $user->avatar_url;
        if ($oldAvatarUrl && str_starts_with($oldAvatarUrl, '/storage/avatars/')) {
            $oldPath = substr($oldAvatarUrl, strlen('/storage/'));
            Storage::disk('public')->delete($oldPath);
        }

        $path = $request->file('avatar')->store('avatars', 'public');
        $newAvatarUrl = '/storage/'.$path;
        $user->update(['avatar_url' => $newAvatarUrl]);

        $this->auditLog->log(
            actor: $user,
            action: 'user.avatar.updated',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            oldValues: ['avatar_url' => $oldAvatarUrl],
            newValues: ['avatar_url' => $newAvatarUrl],
            request: $request,
        );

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

        $this->auditLog->log(
            actor: $user,
            action: 'user.password.updated',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            metadata: ['via' => 'settings'],
            request: $request,
        );

        try {
            $user->notify(new AccountSecurityUpdatedNotification('password'));
        } catch (\Throwable) {
            // Do not fail password update if mail queue dispatch fails.
        }

        return response()->json(['message' => 'Şifreniz başarıyla güncellendi.']);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        $validated = $request->validate([
            'auto_extract' => ['sometimes', 'boolean'],
            'cdn_server' => ['sometimes', 'string', 'max:80'],
            'mail_preferences' => ['sometimes', 'array'],
            'mail_preferences.*' => ['boolean'],
        ]);

        $oldValues = [];
        $newValues = [];
        $updates = [];
        if (array_key_exists('auto_extract', $validated)) {
            $newAutoExtract = (bool) $validated['auto_extract'];
            if ((bool) $user->auto_extract !== $newAutoExtract) {
                $oldValues['auto_extract'] = (bool) $user->auto_extract;
                $newValues['auto_extract'] = $newAutoExtract;
            }
            $updates['auto_extract'] = $newAutoExtract;
        }
        if (array_key_exists('cdn_server', $validated)) {
            if ($user->cdn_server !== $validated['cdn_server']) {
                $oldValues['cdn_server'] = $user->cdn_server;
                $newValues['cdn_server'] = $validated['cdn_server'];
            }
            $updates['cdn_server'] = $validated['cdn_server'];
        }
        if (isset($validated['mail_preferences'])) {
            $allowedKeys = array_keys(User::DEFAULT_MAIL_PREFERENCES);
            $previousMailPrefs = $user->resolvedMailPreferences();
            $merged = $previousMailPrefs;
            foreach ($allowedKeys as $key) {
                if (array_key_exists($key, $validated['mail_preferences'])) {
                    $merged[$key] = (bool) $validated['mail_preferences'][$key];
                }
            }
            if ($previousMailPrefs !== $merged) {
                $oldValues['mail_preferences'] = $previousMailPrefs;
                $newValues['mail_preferences'] = $merged;
            }
            $updates['mail_preferences'] = $merged;
        }

        if ($updates !== []) {
            $user->update($updates);
        }

        if ($oldValues !== []) {
            $this->auditLog->log(
                actor: $user,
                action: 'user.preferences.updated',
                module: 'users',
                targetType: User::class,
                targetId: $user->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        }

        $fresh = $user->fresh();

        return response()->json([
            'message' => 'Tercihleriniz güncellendi.',
            'data' => $fresh,
            'mail_preferences' => $fresh->resolvedMailPreferences(),
        ]);
    }

    public function vipPlans(): JsonResponse
    {
        $codecNamesById = AudioCodec::orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name', 'id');

        $plans = VipPlan::with('audioCodecs:id,name,image_path')
            ->where('is_active', true)
            ->where('slug', '!=', 'standart-uye')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (VipPlan $plan) use ($codecNamesById) {
                $data = $plan->toArray();
                $data['features'] = $plan->buildDynamicFeatures();
                $data['pricing_options'] = $plan->resolvedPricingOptions();
                $data['cycle_overrides'] = $plan->cycle_overrides ?? [];

                $cycleFeatures = [];
                $cycleCodecNames = [];
                foreach (VipPlan::PRICING_CYCLES as $cycle) {
                    $cycleFeatures[$cycle] = $plan->buildDynamicFeatures($cycle);
                    $cfg = $plan->effectiveConfigForCycle($cycle);
                    if (! $cfg['all_codecs_allowed'] && is_array($cfg['audio_codec_ids'])) {
                        $cycleCodecNames[$cycle] = collect($cfg['audio_codec_ids'])
                            ->map(fn ($id) => $codecNamesById[$id] ?? null)
                            ->filter()
                            ->values()
                            ->all();
                    }
                }
                $data['cycle_features'] = $cycleFeatures;
                $data['cycle_codec_names'] = $cycleCodecNames;

                return $data;
            });

        return response()->json([
            'data' => $plans,
        ]);
    }

    public function siteSettings(SiteSettingsService $siteSettings): JsonResponse
    {
        return response()->json([
            'data' => $siteSettings->get(),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }
}
