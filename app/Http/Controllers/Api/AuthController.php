<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InvitationSetting;
use App\Models\User;
use App\Notifications\Auth\AccountSecurityUpdatedNotification;
use App\Services\AuditLogService;
use App\Services\Invitation\InvitationRegistrationService;
use App\Services\Invitation\InvitationSettingsService;
use App\Services\Invitation\InvitationValidationService;
use App\Services\TwoFactor\EmailTwoFactorService;
use App\Services\TwoFactor\TotpService;
use App\Services\TwoFactor\TwoFactorPolicyService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}

    public function login(Request $request, EmailTwoFactorService $emailTwoFactor): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ]);

        $loginValue = trim($validated['login']);
        $field = filter_var($loginValue, FILTER_VALIDATE_EMAIL) ? 'email' : 'name';
        $remember = (bool) ($validated['remember'] ?? false);

        $candidate = User::whereRaw("LOWER({$field}) = ?", [mb_strtolower($loginValue)])->first();
        if ($candidate && $candidate->must_reset_password) {
            if ($candidate->isBanned()) {
                $this->auditLog->log(
                    actor: $candidate,
                    action: 'user.auth.login_denied',
                    module: 'auth',
                    targetType: User::class,
                    targetId: $candidate->id,
                    metadata: ['reason' => 'banned'],
                    request: $request,
                );

                return response()->json(['message' => $candidate->banMessage(), 'banned' => true], 403);
            }

            if (($candidate->account_status ?? 'active') === 'pending_approval') {
                $this->auditLog->log(
                    actor: $candidate,
                    action: 'user.auth.login_denied',
                    module: 'auth',
                    targetType: User::class,
                    targetId: $candidate->id,
                    metadata: ['reason' => 'pending_approval'],
                    request: $request,
                );

                return response()->json([
                    'message' => 'Hesabınız yönetici onayı bekliyor. Onaylandığında giriş yapabilirsiniz.',
                    'pending_approval' => true,
                ], 403);
            }

            if (($candidate->account_status ?? 'active') === 'rejected') {
                $this->auditLog->log(
                    actor: $candidate,
                    action: 'user.auth.login_denied',
                    module: 'auth',
                    targetType: User::class,
                    targetId: $candidate->id,
                    metadata: ['reason' => 'rejected'],
                    request: $request,
                );

                return response()->json([
                    'message' => 'Hesap başvurunuz reddedilmiştir.',
                ], 403);
            }

            $throttled = false;
            try {
                $status = Password::sendResetLink(['email' => $candidate->email]);
                $throttled = $status === Password::RESET_THROTTLED;
            } catch (\Throwable) {
                // Keep response consistent even if mail transport fails transiently.
            }

            $this->auditLog->log(
                actor: $candidate,
                action: 'user.auth.forced_password_reset_triggered',
                module: 'auth',
                targetType: User::class,
                targetId: $candidate->id,
                metadata: [
                    'login_field' => $field,
                    'throttled' => $throttled,
                ],
                request: $request,
            );

            return response()->json([
                'message' => $throttled
                    ? 'Şifre sıfırlama bağlantısı kısa süre önce e-posta adresinize gönderildi. Lütfen gelen kutunuzu kontrol edin.'
                    : 'Güvenlik güncellemesi nedeniyle şifrenizi yenilemeniz gerekiyor. Şifre belirleme bağlantısı e-posta adresinize gönderildi.',
                'password_reset_required' => true,
                'throttled' => $throttled,
                'email_hint' => $this->maskEmail((string) $candidate->email),
            ], 423);
        }

        if (! Auth::attempt([$field => $loginValue, 'password' => $validated['password']], $remember)) {
            $this->auditLog->log(
                actor: $candidate,
                action: 'user.auth.login_failed',
                module: 'auth',
                targetType: $candidate ? User::class : null,
                targetId: $candidate?->id,
                metadata: array_filter([
                    'login_field' => $field,
                    'login_value' => $candidate ? null : $loginValue,
                    'reason' => $candidate ? 'invalid_credentials' : 'user_not_found',
                ], static fn ($v) => $v !== null),
                request: $request,
            );

            return response()->json(['message' => 'E-posta/kullanıcı adı veya şifre hatalı.'], 422);
        }

        $user = Auth::user();
        if ($user && $user->isBanned()) {
            $message = $user->banMessage();
            $this->auditLog->log(
                actor: $user,
                action: 'user.auth.login_denied',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: ['reason' => 'banned'],
                request: $request,
            );
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => $message, 'banned' => true], 403);
        }

        if ($user && ($user->account_status ?? 'active') === 'pending_approval') {
            $this->auditLog->log(
                actor: $user,
                action: 'user.auth.login_denied',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: ['reason' => 'pending_approval'],
                request: $request,
            );
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => 'Hesabınız yönetici onayı bekliyor. Onaylandığında giriş yapabilirsiniz.',
                'pending_approval' => true,
            ], 403);
        }

        if ($user && ($user->account_status ?? 'active') === 'rejected') {
            $this->auditLog->log(
                actor: $user,
                action: 'user.auth.login_denied',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: ['reason' => 'rejected'],
                request: $request,
            );
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => 'Hesap başvurunuz reddedilmiştir.',
            ], 403);
        }

        if ($user && $user->hasTwoFactorEnabled()) {
            $method = $user->resolvedTwoFactorMethod();

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $request->session()->put([
                'two_factor_challenge_user_id' => $user->id,
                'two_factor_challenge_remember' => $remember,
                'two_factor_challenge_expires_at' => now()->addMinutes(10)->timestamp,
            ]);

            if ($method === 'email') {
                $emailTwoFactor->issueAndSend($user, 'login');
            }

            $this->auditLog->log(
                actor: $user,
                action: 'user.auth.two_factor_challenged',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: [
                    'login_field' => $field,
                    'method' => $method,
                ],
                request: $request,
            );

            return response()->json([
                'message' => $method === 'email'
                    ? 'Doğrulama kodu e-posta adresinize gönderildi.'
                    : 'İki faktörlü doğrulama kodu gerekli.',
                'two_factor_required' => true,
                'method' => $method,
                'email_hint' => $method === 'email' ? $this->maskEmail((string) $user->email) : null,
                'cooldown_seconds' => $method === 'email' ? EmailTwoFactorService::RESEND_COOLDOWN_SECONDS : 0,
                'csrf_token' => csrf_token(),
            ]);
        }

        if ($user && $user->role === 'admin') {
            $user->forceFill(['last_admin_login_at' => now()])->saveQuietly();
        }

        $request->session()->regenerate();

        if ($user) {
            $this->auditLog->log(
                actor: $user,
                action: 'user.auth.login',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: [
                    'login_field' => $field,
                    'remember' => $remember,
                ],
                request: $request,
            );
        }

        return response()->json([
            'message' => 'Giriş başarılı.',
            'user' => $this->serializeAuthUser($user),
            'csrf_token' => csrf_token(),
        ]);
    }

    public function twoFactorChallenge(
        Request $request,
        TotpService $totp,
        EmailTwoFactorService $emailTwoFactor,
    ): JsonResponse {
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        $code = trim((string) ($validated['code'] ?? ''));
        $recoveryCode = trim((string) ($validated['recovery_code'] ?? ''));

        if ($code === '' && $recoveryCode === '') {
            return response()->json([
                'message' => 'Doğrulama kodu veya yedek kurtarma kodu girin.',
            ], 422);
        }

        $userId = $request->session()->get('two_factor_challenge_user_id');
        $remember = (bool) $request->session()->get('two_factor_challenge_remember', false);
        $expiresAt = (int) $request->session()->get('two_factor_challenge_expires_at', 0);

        if (! $userId || $expiresAt < now()->timestamp) {
            $request->session()->forget([
                'two_factor_challenge_user_id',
                'two_factor_challenge_remember',
                'two_factor_challenge_expires_at',
            ]);

            return response()->json([
                'message' => 'Doğrulama oturumunun süresi doldu. Lütfen tekrar giriş yapın.',
                'challenge_expired' => true,
            ], 422);
        }

        $user = User::find($userId);
        if (! $user || ! $user->hasTwoFactorEnabled()) {
            $request->session()->forget([
                'two_factor_challenge_user_id',
                'two_factor_challenge_remember',
                'two_factor_challenge_expires_at',
            ]);

            return response()->json([
                'message' => 'Geçersiz doğrulama oturumu. Lütfen tekrar giriş yapın.',
                'challenge_expired' => true,
            ], 422);
        }

        if ($user->isBanned()) {
            $request->session()->forget([
                'two_factor_challenge_user_id',
                'two_factor_challenge_remember',
                'two_factor_challenge_expires_at',
            ]);

            return response()->json(['message' => $user->banMessage(), 'banned' => true], 403);
        }

        $method = $user->resolvedTwoFactorMethod();
        if ($code !== '') {
            if ($method === 'email') {
                if (! $emailTwoFactor->verifyAndConsume($user, $code)) {
                    $this->auditLog->log(
                        actor: $user,
                        action: 'user.auth.two_factor_failed',
                        module: 'auth',
                        targetType: User::class,
                        targetId: $user->id,
                        metadata: ['method' => 'email'],
                        request: $request,
                    );

                    return response()->json([
                        'message' => 'E-posta doğrulama kodu hatalı veya süresi dolmuş.',
                    ], 422);
                }
            } else {
                $matchedSlice = $totp->verifyCode(
                    (string) $user->two_factor_secret,
                    $code,
                    $user->two_factor_last_used_slice,
                );

                if ($matchedSlice === null) {
                    $this->auditLog->log(
                        actor: $user,
                        action: 'user.auth.two_factor_failed',
                        module: 'auth',
                        targetType: User::class,
                        targetId: $user->id,
                        metadata: ['method' => 'totp'],
                        request: $request,
                    );

                    return response()->json([
                        'message' => 'Doğrulama kodu hatalı veya süresi dolmuş.',
                    ], 422);
                }

                $user->forceFill(['two_factor_last_used_slice' => $matchedSlice])->saveQuietly();
            }
        } else {
            $method = 'recovery_code';
            if (! $totp->verifyAndConsumeRecoveryCode($user, $recoveryCode)) {
                $this->auditLog->log(
                    actor: $user,
                    action: 'user.auth.two_factor_failed',
                    module: 'auth',
                    targetType: User::class,
                    targetId: $user->id,
                    metadata: ['method' => 'recovery_code'],
                    request: $request,
                );

                return response()->json([
                    'message' => 'Yedek kurtarma kodu geçersiz.',
                ], 422);
            }
        }

        $request->session()->forget([
            'two_factor_challenge_user_id',
            'two_factor_challenge_remember',
            'two_factor_challenge_expires_at',
        ]);

        Auth::login($user, $remember);
        $request->session()->regenerate();

        if ($user->role === 'admin') {
            $user->forceFill(['last_admin_login_at' => now()])->saveQuietly();
        }

        $this->auditLog->log(
            actor: $user,
            action: 'user.auth.login',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            metadata: [
                'two_factor_method' => $method,
                'remember' => $remember,
            ],
            request: $request,
        );

        return response()->json([
            'message' => 'Giriş başarılı.',
            'user' => $this->serializeAuthUser($user),
            'csrf_token' => csrf_token(),
        ]);
    }

    public function resendTwoFactorChallenge(Request $request, EmailTwoFactorService $emailTwoFactor): JsonResponse
    {
        $userId = $request->session()->get('two_factor_challenge_user_id');
        $expiresAt = (int) $request->session()->get('two_factor_challenge_expires_at', 0);

        if (! $userId || $expiresAt < now()->timestamp) {
            return response()->json([
                'message' => 'Doğrulama oturumunun süresi doldu. Lütfen tekrar giriş yapın.',
                'challenge_expired' => true,
            ], 422);
        }

        $user = User::find($userId);
        if (! $user || ! $user->hasTwoFactorEnabled() || $user->resolvedTwoFactorMethod() !== 'email') {
            return response()->json([
                'message' => 'Bu hesap için e-posta doğrulama kodu kullanılamıyor.',
            ], 422);
        }

        $wait = $emailTwoFactor->secondsUntilResend($user);
        if ($wait > 0) {
            return response()->json([
                'message' => 'Yeni kod göndermek için lütfen bekleyin.',
                'retry_after_seconds' => $wait,
            ], 429);
        }

        $emailTwoFactor->issueAndSend($user, 'login');

        return response()->json([
            'message' => 'Yeni doğrulama kodu e-posta adresinize gönderildi.',
            'cooldown_seconds' => EmailTwoFactorService::RESEND_COOLDOWN_SECONDS,
        ]);
    }

    public function registrationPolicy(
        Request $request,
        InvitationSettingsService $settingsService,
        InvitationValidationService $validationService,
    ): JsonResponse {
        $settings = $settingsService->get();
        $mode = $settings->registration_mode;

        $response = [
            'registration_mode' => $mode,
            'invite_required' => $mode === InvitationSetting::MODE_INVITE_ONLY,
            'is_closed' => $mode === InvitationSetting::MODE_CLOSED,
            'require_admin_approval' => $settings->require_admin_approval,
        ];

        $rawInvite = $request->query('invite');
        if (is_string($rawInvite) && trim($rawInvite) !== '') {
            $check = $validationService->validateForRegistration($rawInvite);
            $response['invite_valid'] = $check['valid'];
            $response['invite_message'] = $check['message'];
        }

        return response()->json($response);
    }

    public function register(Request $request, InvitationRegistrationService $registrationService): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120', 'unique:users,name'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'terms' => ['accepted'],
            'invite_code' => ['nullable', 'string', 'max:64'],
        ], [
            'name.unique' => 'Bu kullanıcı adı zaten kullanılıyor.',
            'email.unique' => 'Bu e-posta adresi zaten kayıtlı.',
            'password.confirmed' => 'Şifreler eşleşmiyor.',
            'password.min' => 'Şifre en az 6 karakter olmalıdır.',
            'terms.accepted' => 'Kullanım Koşulları ve Gizlilik Politikası kabul edilmelidir.',
        ]);

        if (! preg_match('/^\p{L}/u', trim($validated['name']))) {
            return response()->json([
                'message' => 'Kullanıcı adı bir harf ile başlamalıdır (rakam veya özel karakterle başlayamaz).',
            ], 422);
        }

        if ($this->containsBannedWord($validated['name'])) {
            return response()->json([
                'message' => 'Bu kullanıcı adı yasaklı bir kelime içeriyor ve kullanılamaz.',
            ], 422);
        }

        $user = $registrationService->register(
            userData: [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
            ],
            rawCode: $validated['invite_code'] ?? null,
            channel: 'web',
            ip: $request->ip(),
        );

        $this->auditLog->log(
            actor: $user,
            action: 'user.auth.registered',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            newValues: [
                'name' => $user->name,
                'email' => $user->email,
                'account_status' => $user->account_status,
            ],
            metadata: [
                'used_invite' => ! empty($validated['invite_code']),
            ],
            request: $request,
        );

        if ($user->account_status === 'pending_approval') {
            return response()->json([
                'message' => 'Kaydınız alındı! Hesabınız yönetici onayının ardından aktif olacaktır.',
                'pending_approval' => true,
            ], 201);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json([
            'message' => 'Hesabınız başarıyla oluşturuldu!',
            'user' => $this->serializeAuthUser($user),
            'csrf_token' => csrf_token(),
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($user) {
            $this->auditLog->log(
                actor: $user,
                action: 'user.auth.logout',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                request: $request,
            );
        }

        return response()->json([
            'message' => 'Çıkış yapıldı.',
            'csrf_token' => csrf_token(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->serializeAuthUser($request->user())]);
    }

    public function checkUsername(Request $request): JsonResponse
    {
        $name = trim((string) $request->query('name', ''));

        if (mb_strlen($name) < 2) {
            return response()->json([
                'available' => false,
                'message' => 'Kullanıcı adı en az 2 karakter olmalıdır.',
            ]);
        }

        if (! preg_match('/^\p{L}/u', $name)) {
            return response()->json([
                'available' => false,
                'message' => 'Kullanıcı adı bir harf ile başlamalıdır.',
            ]);
        }

        if ($this->containsBannedWord($name)) {
            return response()->json([
                'available' => false,
                'message' => 'Bu kullanıcı adı yasaklı bir kelime içeriyor.',
            ]);
        }

        $exists = User::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();

        return response()->json([
            'available' => ! $exists,
            'message' => $exists ? 'Bu kullanıcı adı zaten kullanılıyor.' : 'Kullanıcı adı kullanılabilir.',
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'E-posta adresi zorunludur.',
            'email.email' => 'Geçerli bir e-posta adresi girin.',
        ]);

        $email = strtolower(trim($validated['email']));
        $targetUser = User::whereRaw('LOWER(email) = ?', [$email])->first();
        $resetStatus = null;
        $mailFailed = false;

        try {
            $resetStatus = Password::sendResetLink(['email' => $email]);
        } catch (\Throwable) {
            // Avoid leaking mail configuration or user existence details.
            $mailFailed = true;
        }

        if ($targetUser) {
            $this->auditLog->log(
                actor: $targetUser,
                action: 'user.password_reset.requested',
                module: 'auth',
                targetType: User::class,
                targetId: $targetUser->id,
                metadata: [
                    'email' => $email,
                    'throttled' => $resetStatus === Password::RESET_THROTTLED,
                    'mail_dispatched' => ! $mailFailed && $resetStatus === Password::RESET_LINK_SENT,
                    'status' => $mailFailed ? 'mail_error' : (string) $resetStatus,
                ],
                request: $request,
            );
        } else {
            $this->auditLog->log(
                actor: null,
                action: 'user.password_reset.requested_unknown',
                module: 'auth',
                metadata: [
                    'email' => $email,
                    'user_found' => false,
                ],
                request: $request,
            );
        }

        return response()->json([
            'message' => 'Eğer bu e-posta adresi sistemimizde kayıtlıysa, şifre sıfırlama bağlantısı gönderildi.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'password.confirmed' => 'Şifreler eşleşmiyor.',
            'password.min' => 'Şifre en az 6 karakter olmalıdır.',
        ]);

        $status = Password::reset(
            [
                'token' => $validated['token'],
                'email' => strtolower(trim($validated['email'])),
                'password' => $validated['password'],
                'password_confirmation' => $validated['password'],
            ],
            function (User $user, string $password) use ($request): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'must_reset_password' => false,
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));

                $this->auditLog->log(
                    actor: $user,
                    action: 'user.password.reset',
                    module: 'auth',
                    targetType: User::class,
                    targetId: $user->id,
                    metadata: ['via' => 'password_reset_token'],
                    request: $request,
                );

                try {
                    $user->notify(new AccountSecurityUpdatedNotification('password'));
                } catch (\Throwable) {
                    // Do not fail password reset if mail queue dispatch fails.
                }
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            $email = strtolower(trim($validated['email']));
            $candidate = User::whereRaw('LOWER(email) = ?', [$email])->first();

            $this->auditLog->log(
                actor: $candidate,
                action: 'user.password_reset.failed',
                module: 'auth',
                targetType: $candidate ? User::class : null,
                targetId: $candidate?->id,
                metadata: [
                    'email' => $email,
                    'reason' => (string) $status,
                ],
                request: $request,
            );

            return response()->json([
                'message' => 'Şifre sıfırlama bağlantısı geçersiz veya süresi dolmuş.',
            ], 422);
        }

        return response()->json([
            'message' => 'Şifreniz başarıyla güncellendi. Artık giriş yapabilirsiniz.',
        ]);
    }

    public function sendVerificationEmail(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Lütfen giriş yapın.'], 401);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'E-posta adresiniz zaten doğrulanmış.']);
        }

        $user->sendEmailVerificationNotification();

        $this->auditLog->log(
            actor: $user,
            action: 'user.email.verification_sent',
            module: 'auth',
            targetType: User::class,
            targetId: $user->id,
            metadata: ['email' => $user->email],
            request: $request,
        );

        return response()->json([
            'message' => 'Doğrulama bağlantısı e-posta adresinize gönderildi.',
        ]);
    }

    public function verifyEmail(Request $request, int $id, string $hash): JsonResponse|RedirectResponse
    {
        $user = User::findOrFail($id);

        if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            $this->auditLog->log(
                actor: $user,
                action: 'user.email.verification_failed',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                metadata: ['reason' => 'invalid_hash'],
                request: $request,
            );

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Doğrulama bağlantısı geçersiz.'], 403);
            }

            return redirect('/profil?verified=invalid');
        }

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));

            $this->auditLog->log(
                actor: $user,
                action: 'user.email.verified',
                module: 'auth',
                targetType: User::class,
                targetId: $user->id,
                newValues: ['email_verified_at' => $user->email_verified_at?->toIso8601String()],
                request: $request,
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'E-posta adresiniz doğrulandı.',
                'user' => $this->serializeAuthUser($user),
            ]);
        }

        return redirect('/profil?verified=1');
    }

    /**
     * Serialize the authenticated user with RBAC metadata and resolved permissions.
     *
     * @return array<string, mixed>|null
     */
    public function serializeAuthUser(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        $user->loadMissing([
            'roles:id,name,slug,hierarchy_level,color',
            'vipPlanRef:id,name,badge,member_badge,is_active',
        ]);

        $data = $user->toArray();
        $data['is_admin'] = $user->isAdmin();
        $data['is_super_admin'] = $user->isSuperAdmin();
        $data['admin_status'] = $user->admin_status ?? 'active';
        $data['hierarchy_level'] = $user->effectiveHierarchyLevel();
        $data['roles'] = $user->roles->map(fn ($role): array => [
            'id' => $role->id,
            'name' => $role->name,
            'slug' => $role->slug,
            'hierarchy_level' => $role->hierarchy_level,
            'color' => $role->color,
        ])->values()->all();
        $data['permissions'] = $user->resolvedPermissions();
        $policy = app(TwoFactorPolicyService::class);
        $data['two_factor_enabled'] = $user->hasTwoFactorEnabled();
        $data['two_factor_method'] = $user->hasTwoFactorEnabled() ? $user->resolvedTwoFactorMethod() : null;
        $data['two_factor_required_by_policy'] = $policy->isRequiredForUser($user);
        $data['two_factor_setup_required'] = $policy->requiresSetupForUser($user);

        return $data;
    }

    private function containsBannedWord(string $username): bool
    {
        $normalized = mb_strtolower(trim($username));
        $bannedWords = config('banned_usernames.words', []);

        foreach ($bannedWords as $word) {
            if ($word !== '' && str_contains($normalized, mb_strtolower($word))) {
                return true;
            }
        }

        return false;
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
