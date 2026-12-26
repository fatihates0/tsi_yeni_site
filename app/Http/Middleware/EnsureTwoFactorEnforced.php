<?php

namespace App\Http\Middleware;

use App\Services\TwoFactor\TwoFactorPolicyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactorEnforced
{
    public function __construct(
        private readonly TwoFactorPolicyService $policy,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if ($request->is(
            'api/gateway/v1/*',
            'api/auth/*',
            'api/profile',
            'api/profile/two-factor',
            'api/profile/two-factor/*',
            'api/settings/site',
            'api/notices/active',
        )) {
            return $next($request);
        }

        if ($this->policy->requiresSetupForUser($user)) {
            return response()->json([
                'message' => ($this->policy->describeRequirementReason($user) ?? 'Hesabınız için iki faktörlü doğrulama (2FA) zorunludur.')
                    .' Devam etmek için lütfen profilinizden 2FA kurulumunu tamamlayın.',
                'two_factor_setup_required' => true,
            ], 423);
        }

        return $next($request);
    }
}
