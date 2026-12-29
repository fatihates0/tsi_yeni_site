<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioCodec;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\User;
use App\Notifications\Auth\AccountSecurityUpdatedNotification;
use App\Notifications\Auth\ConfirmEmailChangeNotification;
use App\Models\VipPlan;
use App\Models\VipSubscriptionHistory;
use App\Services\AuditLogService;
use App\Services\SiteSettingsService;
use App\Services\VipAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

        if ($request->has('name') && trim((string) $request->input('name')) !== (string) $user->name) {
            return response()->json([
                'message' => 'Kullanıcı adı yalnızca yönetici tarafından değiştirilebilir.',
            ], 403);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ], [
            'email.unique' => 'Bu e-posta adresi zaten kayıtlı.',
        ]);

        $oldEmail = strtolower(trim((string) $user->email));
        $newEmail = strtolower(trim($validated['email']));

        if ($oldEmail === $newEmail) {
            return response()->json([
                'message' => 'Herhangi bir değişiklik yapılmadı.',
                'data' => $user->fresh(),
                'email_change_pending' => false,
            ]);
        }

        if (User::whereRaw('LOWER(email) = ?', [$newEmail])->where('id', '!=', $user->id)->exists()) {
            return response()->json([
                'message' => 'Bu e-posta adresi zaten kayıtlı.',
            ], 422);
        }

        $plainToken = Str::random(64);
        $expiresAt = now()->addMinutes(60);

        $user->update([
            'pending_email' => $newEmail,
            'email_change_token' => hash('sha256', $plainToken),
            'email_change_expires_at' => $expiresAt,
        ]);

        $this->auditLog->log(
            actor: $user,
            action: 'user.email_change.requested',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            oldValues: ['email' => $oldEmail],
            newValues: ['pending_email' => $newEmail],
            request: $request,
        );

        try {
            // Confirmation is sent to the user's current (old) email address.
            $user->notify(new ConfirmEmailChangeNotification($newEmail, $plainToken, $expiresAt));
        } catch (\Throwable) {
            // Do not fail request if mail queue dispatch fails.
        }

        return response()->json([
            'message' => "Onay bağlantısı mevcut e-posta adresinize ({$oldEmail}) gönderildi. Onayladığınızda yeni e-posta adresiniz aktif olacaktır.",
            'data' => $user->fresh(),
            'email_change_pending' => true,
        ]);
    }

    public function resendEmailChange(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Giriş yapmalısınız.'], 401);
        }

        if (! filled($user->pending_email)) {
            return response()->json(['message' => 'Onay bekleyen bir e-posta değişikliği bulunmuyor.'], 422);
        }

        $newEmail = strtolower(trim((string) $user->pending_email));
        $oldEmail = strtolower(trim((string) $user->email));

        if (User::whereRaw('LOWER(email) = ?', [$newEmail])->where('id', '!=', $user->id)->exists()) {
            return response()->json(['message' => 'Bu e-posta adresi zaten kayıtlı.'], 422);
        }

        if ($user->email_change_expires_at !== null) {
            $resendAt = $user->email_change_expires_at->copy()->subMinutes(58);
            if ($resendAt->isFuture()) {
                $remainingSeconds = max(1, (int) now()->diffInSeconds($resendAt, false));
                return response()->json([
                    'message' => 'Yeni onay e-postası göndermek için lütfen bekleyin.',
                    'retry_after_seconds' => $remainingSeconds,
                ], 429);
            }
        }

        $plainToken = Str::random(64);
        $expiresAt = now()->addMinutes(60);

        $user->update([
            'email_change_token' => hash('sha256', $plainToken),
            'email_change_expires_at' => $expiresAt,
        ]);

        $this->auditLog->log(
            actor: $user,
            action: 'user.email_change.resent',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            oldValues: ['email' => $oldEmail],
            newValues: ['pending_email' => $newEmail],
            request: $request,
        );

        try {
            $user->notify(new ConfirmEmailChangeNotification($newEmail, $plainToken, $expiresAt));
        } catch (\Throwable) {
            // Do not fail request if mail queue dispatch fails.
        }

        return response()->json([
            'message' => "Onay bağlantısı mevcut e-posta adresinize ({$oldEmail}) tekrar gönderildi.",
            'data' => $user->fresh(),
        ]);
    }

    public function confirmEmailChange(Request $request, int $id, string $token): JsonResponse|RedirectResponse
    {
        $user = User::findOrFail($id);

        $hasValidPending = filled($user->pending_email)
            && filled($user->email_change_token)
            && $user->email_change_expires_at !== null
            && $user->email_change_expires_at->isFuture()
            && hash_equals((string) $user->email_change_token, hash('sha256', $token));

        if (! $hasValidPending) {
            $this->auditLog->log(
                actor: $user,
                action: 'user.email_change.failed',
                module: 'users',
                targetType: User::class,
                targetId: $user->id,
                metadata: [
                    'reason' => 'invalid_or_expired_token',
                    'pending_email' => $user->pending_email,
                ],
                request: $request,
            );

            if ($request->expectsJson()) {
                return response()->json(['message' => 'E-posta değişikliği onay bağlantısı geçersiz veya süresi dolmuş.'], 422);
            }

            return redirect('/profil?email_change=invalid');
        }

        $oldEmail = strtolower(trim((string) $user->email));
        $newEmail = strtolower(trim((string) $user->pending_email));

        if (User::whereRaw('LOWER(email) = ?', [$newEmail])->where('id', '!=', $user->id)->exists()) {
            $user->forceFill([
                'pending_email' => null,
                'email_change_token' => null,
                'email_change_expires_at' => null,
            ])->save();

            $this->auditLog->log(
                actor: $user,
                action: 'user.email_change.conflict',
                module: 'users',
                targetType: User::class,
                targetId: $user->id,
                oldValues: ['email' => $oldEmail],
                newValues: ['pending_email' => $newEmail],
                metadata: ['reason' => 'email_already_taken'],
                request: $request,
            );

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Bu e-posta adresi artık başka bir hesap tarafından kullanılıyor.'], 409);
            }

            return redirect('/profil?email_change=conflict');
        }

        $user->forceFill([
            'email' => $newEmail,
            'email_verified_at' => null,
            'pending_email' => null,
            'email_change_token' => null,
            'email_change_expires_at' => null,
        ])->save();

        $this->auditLog->log(
            actor: $user,
            action: 'user.profile.updated',
            module: 'users',
            targetType: User::class,
            targetId: $user->id,
            oldValues: ['email' => $oldEmail],
            newValues: ['email' => $newEmail],
            metadata: ['change_type' => 'email_change_confirmed'],
            request: $request,
        );

        try {
            $user->notify(new AccountSecurityUpdatedNotification('email', $newEmail));
        } catch (\Throwable) {
            // Do not fail confirmation if mail queue dispatch fails.
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'E-posta adresiniz başarıyla güncellendi.',
                'data' => $user->fresh(),
            ]);
        }

        return redirect('/profil?email_change=confirmed');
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

        $user->update([
            'password' => Hash::make($validated['password']),
            'must_reset_password' => false,
        ]);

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

    public function siteSettings(Request $request, SiteSettingsService $siteSettings): JsonResponse
    {
        $settings = $siteSettings->get();

        if ($siteSettings->isFullyPrivate() && ! $request->user()) {
            $settings = [
                'site_visibility_mode' => $settings['site_visibility_mode'],
                'site_privacy_mode' => $settings['site_privacy_mode'],
                'private_landing_note' => $settings['private_landing_note'] ?? null,
                'contact_email' => $settings['contact_email'] ?? null,
                'site_logo' => $settings['site_logo'],
                'site_logo_height' => $settings['site_logo_height'],
                'site_brand_name' => $settings['site_brand_name'],
                'site_brand_tagline' => $settings['site_brand_tagline'],
            ];
        }

        return response()->json([
            'data' => $settings,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }
}
