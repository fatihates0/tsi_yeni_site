<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\Auth\AccountSecurityUpdatedNotification;
use App\Services\AuditLogService;
use App\Services\SiteSettingsService;
use App\Services\TwoFactor\EmailTwoFactorService;
use App\Services\TwoFactor\QrCodeSvgService;
use App\Services\TwoFactor\TotpService;
use App\Services\TwoFactor\TwoFactorPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class TwoFactorController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}

    public function status(Request $request, TwoFactorPolicyService $policy): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $enabled = $user->hasTwoFactorEnabled();
        $reason = $policy->describeRequirementReason($user);
        $codes = is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [];
        $method = $enabled
            ? $user->resolvedTwoFactorMethod()
            : ($user->two_factor_method ?: null);

        return response()->json([
            'enabled' => $enabled,
            'method' => $method,
            'pending_setup' => ! $enabled && ($user->two_factor_method === 'email' || filled($user->two_factor_secret)),
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_remaining' => $enabled ? count($codes) : 0,
            'required_by_policy' => $reason !== null,
            'setup_required' => $reason !== null && ! $enabled,
            'requirement_reason' => $reason,
            'email_hint' => $this->maskEmail((string) $user->email),
        ]);
    }

    public function setup(
        Request $request,
        TotpService $totp,
        QrCodeSvgService $qr,
        SiteSettingsService $siteSettings,
        EmailTwoFactorService $emailTwoFactor,
    ): JsonResponse {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        if ($user->hasTwoFactorEnabled()) {
            return response()->json([
                'message' => 'İki faktörlü doğrulama hesabınızda zaten etkin.',
            ], 422);
        }

        $validated = $request->validate([
            'method' => ['sometimes', 'string', 'in:app,email'],
        ]);

        $method = $validated['method'] ?? 'app';

        if ($method === 'email') {
            if ($user->two_factor_method === 'email') {
                $wait = $emailTwoFactor->secondsUntilResend($user);
                if ($wait > 0) {
                    return response()->json([
                        'message' => 'Yeni doğrulama kodu göndermek için lütfen bekleyin.',
                        'retry_after_seconds' => $wait,
                    ], 429);
                }
            }

            $user->forceFill([
                'two_factor_method' => 'email',
                'two_factor_secret' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_last_used_slice' => null,
            ])->save();

            $emailTwoFactor->issueAndSend($user, 'setup');

            $this->auditLog->log(
                actor: $user,
                action: 'user.two_factor.setup_started',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: ['method' => 'email'],
                request: $request,
            );

            return response()->json([
                'method' => 'email',
                'email_hint' => $this->maskEmail((string) $user->email),
                'cooldown_seconds' => EmailTwoFactorService::RESEND_COOLDOWN_SECONDS,
            ]);
        }

        $secret = $totp->generateSecret();
        $user->forceFill([
            'two_factor_method' => 'app',
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_used_slice' => null,
            'two_factor_email_code' => null,
            'two_factor_email_expires_at' => null,
            'two_factor_email_sent_at' => null,
        ])->save();

        $issuer = $siteSettings->seoSettings()['site_name'] ?: config('app.name', 'TSI');
        $otpAuthUri = $totp->getOtpAuthUri($issuer, (string) $user->email, $secret);
        $qrSvg = $qr->generateSvg($otpAuthUri);

        $this->auditLog->log(
            actor: $user,
            action: 'user.two_factor.setup_started',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            metadata: ['method' => 'app'],
            request: $request,
        );

        return response()->json([
            'method' => 'app',
            'secret' => $secret,
            'formatted_secret' => $totp->formatSecretForDisplay($secret),
            'otpauth_uri' => $otpAuthUri,
            'qr_svg' => $qrSvg,
        ]);
    }

    public function resendSetupCode(Request $request, EmailTwoFactorService $emailTwoFactor): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        if ($user->hasTwoFactorEnabled() || $user->two_factor_method !== 'email') {
            return response()->json(['message' => 'Bekleyen bir e-posta 2FA kurulumu bulunmuyor.'], 422);
        }

        $wait = $emailTwoFactor->secondsUntilResend($user);
        if ($wait > 0) {
            return response()->json([
                'message' => 'Yeni kod göndermek için lütfen bekleyin.',
                'retry_after_seconds' => $wait,
            ], 429);
        }

        $emailTwoFactor->issueAndSend($user, 'setup');

        return response()->json([
            'message' => 'Doğrulama kodu e-posta adresinize tekrar gönderildi.',
            'cooldown_seconds' => EmailTwoFactorService::RESEND_COOLDOWN_SECONDS,
        ]);
    }

    public function confirm(Request $request, TotpService $totp, EmailTwoFactorService $emailTwoFactor): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16'],
        ]);

        if ($user->hasTwoFactorEnabled()) {
            return response()->json([
                'message' => 'İki faktörlü doğrulama zaten etkinleştirilmiş.',
            ], 422);
        }

        $method = $user->resolvedTwoFactorMethod();

        if ($method === 'email') {
            if (! $emailTwoFactor->verifyAndConsume($user, $validated['code'])) {
                return response()->json([
                    'message' => 'E-posta doğrulama kodu hatalı veya süresi dolmuş.',
                ], 422);
            }
            $matchedSlice = null;
        } else {
            if (! filled($user->two_factor_secret)) {
                return response()->json([
                    'message' => 'Önce 2FA kurulumunu başlatmalısınız.',
                ], 422);
            }

            $matchedSlice = $totp->verifyCode(
                (string) $user->two_factor_secret,
                $validated['code'],
                $user->two_factor_last_used_slice,
            );

            if ($matchedSlice === null) {
                return response()->json([
                    'message' => 'Doğrulama kodu hatalı veya süresi dolmuş. Lütfen güncel 6 haneli kodu girin.',
                ], 422);
            }
        }

        $recoveryCodes = $totp->generateRecoveryCodes(8);

        $user->forceFill([
            'two_factor_method' => $method,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $recoveryCodes,
            'two_factor_last_used_slice' => $matchedSlice,
        ])->save();

        $this->auditLog->log(
            actor: $user,
            action: 'user.two_factor.enabled',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            metadata: ['method' => $method],
            request: $request,
        );

        try {
            $user->notify(new AccountSecurityUpdatedNotification('2fa_enabled'));
        } catch (\Throwable) {
            // Do not fail request if mail queue dispatch fails.
        }

        return response()->json([
            'message' => 'İki faktörlü doğrulama başarıyla etkinleştirildi.',
            'two_factor_enabled' => true,
            'method' => $method,
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'İki faktörlü doğrulama etkin değil.'], 422);
        }

        if (! Hash::check($validated['password'], (string) $user->password)) {
            return response()->json(['message' => 'Mevcut şifreniz hatalı.'], 422);
        }

        $codes = is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [];

        return response()->json([
            'recovery_codes' => array_values($codes),
        ]);
    }

    public function regenerateRecoveryCodes(Request $request, TotpService $totp): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'İki faktörlü doğrulama etkin değil.'], 422);
        }

        if (! Hash::check($validated['password'], (string) $user->password)) {
            return response()->json(['message' => 'Mevcut şifreniz hatalı.'], 422);
        }

        $recoveryCodes = $totp->generateRecoveryCodes(8);
        $user->forceFill([
            'two_factor_recovery_codes' => $recoveryCodes,
        ])->save();

        $this->auditLog->log(
            actor: $user,
            action: 'user.two_factor.recovery_codes_regenerated',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            request: $request,
        );

        return response()->json([
            'message' => 'Yeni yedek kurtarma kodları oluşturuldu. Eski kodlar geçersiz kılındı.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function sendDisableCode(
        Request $request,
        EmailTwoFactorService $emailTwoFactor,
        TwoFactorPolicyService $policy,
    ): JsonResponse {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        if (! $user->hasTwoFactorEnabled() || $user->resolvedTwoFactorMethod() !== 'email') {
            return response()->json(['message' => 'E-posta tabanlı 2FA etkin değil.'], 422);
        }

        $reason = $policy->describeRequirementReason($user);
        if ($reason !== null) {
            return response()->json([
                'message' => $reason.' Bu nedenle 2FA devre dışı bırakılamaz.',
                'required_by_policy' => true,
            ], 403);
        }

        $wait = $emailTwoFactor->secondsUntilResend($user);
        if ($wait > 0) {
            return response()->json([
                'message' => 'Yeni kod göndermek için lütfen bekleyin.',
                'retry_after_seconds' => $wait,
            ], 429);
        }

        $emailTwoFactor->issueAndSend($user, 'disable');

        return response()->json([
            'message' => 'Devre dışı bırakma doğrulama kodu e-posta adresinize gönderildi.',
            'cooldown_seconds' => EmailTwoFactorService::RESEND_COOLDOWN_SECONDS,
        ]);
    }

    public function destroy(
        Request $request,
        TotpService $totp,
        EmailTwoFactorService $emailTwoFactor,
        TwoFactorPolicyService $policy,
    ): JsonResponse {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen önce giriş yapın.'], 401);
        }

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'İki faktörlü doğrulama zaten devre dışı.'], 422);
        }

        $reason = $policy->describeRequirementReason($user);
        if ($reason !== null) {
            return response()->json([
                'message' => $reason.' Bu nedenle 2FA devre dışı bırakılamaz.',
                'required_by_policy' => true,
            ], 403);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:32'],
        ]);

        if (! Hash::check($validated['password'], (string) $user->password)) {
            return response()->json(['message' => 'Mevcut şifreniz hatalı.'], 422);
        }

        $code = trim((string) ($validated['code'] ?? ''));
        if ($code === '') {
            return response()->json([
                'message' => 'Devre dışı bırakmak için güncel 2FA kodunuzu veya bir yedek kodu girin.',
            ], 422);
        }

        $validCode = false;
        if ($user->resolvedTwoFactorMethod() === 'email') {
            $validCode = $emailTwoFactor->verifyAndConsume($user, $code);
        } else {
            $matchedSlice = $totp->verifyCode(
                (string) $user->two_factor_secret,
                $code,
                $user->two_factor_last_used_slice,
            );
            $validCode = $matchedSlice !== null;
        }

        $validRecovery = ! $validCode && $totp->verifyAndConsumeRecoveryCode($user, $code);

        if (! $validCode && ! $validRecovery) {
            return response()->json([
                'message' => 'Girilen doğrulama veya yedek kodu geçersiz.',
            ], 422);
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_method' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used_slice' => null,
            'two_factor_email_code' => null,
            'two_factor_email_expires_at' => null,
            'two_factor_email_sent_at' => null,
        ])->save();

        $this->auditLog->log(
            actor: $user,
            action: 'user.two_factor.disabled',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            request: $request,
        );

        try {
            $user->notify(new AccountSecurityUpdatedNotification('2fa_disabled'));
        } catch (\Throwable) {
            // Do not fail request if mail queue dispatch fails.
        }

        return response()->json([
            'message' => 'İki faktörlü doğrulama devre dışı bırakıldı.',
            'two_factor_enabled' => false,
            'method' => null,
        ]);
    }

    private function maskEmail(string $email): string
    {
        if (! str_contains($email, '@')) {
            return '***';
        }

        [$local, $domain] = explode('@', $email, 2);
        $prefix = mb_substr($local, 0, 1);

        return ($prefix !== '' ? $prefix : '*').'***@'.$domain;
    }
}
