<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            $email = urlencode($notifiable->getEmailForPasswordReset());

            return url("/reset-password?token={$token}&email={$email}");
        });
        RateLimiter::for('auth-login', function (Request $request) {
            $login = strtolower(trim((string) $request->input('login', '')));
            $key = $request->ip().'|'.$login;

            return Limit::perMinute(10)->by($key)->response(function () {
                return response()->json([
                    'message' => 'Çok fazla giriş denemesi yaptınız. Lütfen 1 dakika sonra tekrar deneyin.',
                ], 429);
            });
        });

        RateLimiter::for('auth-register', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Çok fazla kayıt denemesi yaptınız. Lütfen biraz sonra tekrar deneyin.',
                ], 429);
            });
        });

        RateLimiter::for('auth-password-reset', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Çok fazla şifre sıfırlama isteği gönderdiniz. Lütfen 1 dakika sonra tekrar deneyin.',
                ], 429);
            });
        });

        RateLimiter::for('auth-lookup', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('user-writes', function (Request $request) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute(25)->by($key)->response(function () {
                return response()->json([
                    'message' => 'Çok hızlı işlem yapıyorsunuz. Lütfen kısa bir süre bekleyin.',
                ], 429);
            });
        });
    }
}
