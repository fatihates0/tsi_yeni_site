<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Oturum açmanız gerekiyor.'], 401);
        }

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Bu işlem için yönetici (admin) yetkisi gereklidir.'], 403);
        }

        if (($user->admin_status ?? 'active') !== 'active') {
            return response()->json(['message' => 'Yönetici hesabınız askıya alınmıştır.'], 403);
        }

        return $next($request);
    }
}
