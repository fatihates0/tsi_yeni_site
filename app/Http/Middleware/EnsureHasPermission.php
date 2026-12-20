<?php

namespace App\Http\Middleware;

use App\Services\AuditLogService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHasPermission
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        $requiredKeys = array_values(array_filter(
            array_map('trim', explode('|', $permissions)),
            fn (string $key): bool => $key !== ''
        ));

        if (! $user->isAdmin() || ! $user->hasAnyPermission($requiredKeys)) {
            $this->auditLogService->log(
                actor: $user,
                action: 'admin.access.denied',
                module: 'rbac',
                targetType: 'route',
                targetId: $request->path(),
                metadata: [
                    'required_permissions' => $requiredKeys,
                    'method' => $request->method(),
                    'route_name' => $request->route()?->getName(),
                ],
                request: $request,
            );

            return response()->json([
                'message' => 'Bu işlem için gerekli yetkiye sahip değilsiniz.',
                'required_permissions' => $requiredKeys,
            ], 403);
        }

        return $next($request);
    }
}
