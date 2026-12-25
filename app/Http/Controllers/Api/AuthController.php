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
    public function login(Request $request): JsonResponse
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
    private function serializeAuthUser(?User $user): ?array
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
