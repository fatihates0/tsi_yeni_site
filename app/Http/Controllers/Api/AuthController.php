<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VipPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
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

        if (! Auth::attempt([$field => $loginValue, 'password' => $validated['password']], $remember)) {
            return response()->json(['message' => 'E-posta/kullanıcı adı veya şifre hatalı.'], 422);
        }

        $user = Auth::user();
        if ($user && $user->isBanned()) {
            $message = $user->banMessage();
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => $message, 'banned' => true], 403);
        }

        $request->session()->regenerate();

        return response()->json([
            'message' => 'Giriş başarılı.',
            'user' => $user,
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120', 'unique:users,name'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'terms' => ['accepted'],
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

        $defaultPlan = VipPlan::where('slug', 'standart-uye')
            ->where('is_active', true)
            ->first()
            ?? VipPlan::where('is_active', true)
                ->where('monthly_price', 0)
                ->orderBy('sort_order')
                ->first();

        // Standart kayıtlar her zaman 'user' rolü ile oluşturulur
        $user = User::create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role' => 'user',
            'vip_plan' => $defaultPlan?->name ?? 'Standart Üye',
            'vip_plan_id' => $defaultPlan?->id,
            'vip_status' => $defaultPlan ? 'active' : 'none',
            'vip_starts_at' => $defaultPlan ? now() : null,
            'vip_expires_at' => null,
            'avatar_url' => '/assets/figma/d504ae5316acbd04.png',
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json([
            'message' => 'Hesabınız başarıyla oluşturuldu!',
            'user' => $user,
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Çıkış yapıldı.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()]);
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
}
