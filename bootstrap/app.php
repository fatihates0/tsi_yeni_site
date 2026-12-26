<?php

use App\Http\Middleware\EnforceSitePrivacyMiddleware;
use App\Http\Middleware\EnsureHasPermission;
use App\Http\Middleware\EnsureTwoFactorEnforced;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsNotBanned;
use App\Http\Middleware\VerifyGatewaySignature;
use App\Models\AudioCodec;
use App\Models\AudioEdition;
use App\Models\AudioRequest;
use App\Models\AudioSource;
use App\Models\AudioTrack;
use App\Models\Comment;
use App\Models\ConversionJob;
use App\Models\FpsProfile;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\Role;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\User;
use App\Models\VipPlan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = env('TRUSTED_PROXIES');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            $proxies = trim($trustedProxies) === '*'
                ? '*'
                : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));
            $middleware->trustProxies(at: $proxies);
        }

        $middleware->validateCsrfTokens(except: [
            'api/gateway/v1/*',
        ]);

        $middleware->web(append: [
            EnforceSitePrivacyMiddleware::class,
        ]);

        $middleware->api(prepend: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ValidateCsrfToken::class,
        ]);
        $middleware->api(append: [
            EnsureUserIsNotBanned::class,
            EnsureTwoFactorEnforced::class,
            EnforceSitePrivacyMiddleware::class,
        ]);
        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'permission' => EnsureHasPermission::class,
            'gateway.signature' => VerifyGatewaySignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $isJsonApi = static fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        $modelNotFoundMessage = static function (?string $modelClass): string {
            return match ($modelClass) {
                SupportRequest::class => 'Bu destek talebi bulunamadı veya silinmiş.',
                SupportMessage::class => 'Destek mesajı bulunamadı veya silinmiş.',
                MediaItem::class => 'İçerik bulunamadı veya silinmiş.',
                AudioTrack::class => 'Ses dosyası bulunamadı veya silinmiş.',
                AudioRequest::class => 'Ses isteği bulunamadı veya silinmiş.',
                AudioSource::class => 'Ses kaynağı tanımı bulunamadı veya silinmiş.',
                AudioCodec::class => 'Ses kodeği tanımı bulunamadı veya silinmiş.',
                AudioEdition::class => 'Sürüm tanımı bulunamadı veya silinmiş.',
                FpsProfile::class => 'FPS profili bulunamadı veya silinmiş.',
                Comment::class => 'Yorum bulunamadı veya silinmiş.',
                User::class => 'Kullanıcı bulunamadı.',
                VipPlan::class => 'VIP planı bulunamadı.',
                GatewayServer::class => 'Gateway sunucusu bulunamadı.',
                ConversionJob::class => 'Dönüştürme işi bulunamadı.',
                Role::class => 'Rol bulunamadı.',
                default => 'İstenen kayıt bulunamadı veya silinmiş.',
            };
        };

        $exceptions->render(function (ModelNotFoundException $e, Request $request) use ($isJsonApi, $modelNotFoundMessage) {
            if (! $isJsonApi($request)) {
                return null;
            }

            return response()->json(['message' => $modelNotFoundMessage($e->getModel())], 404);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isJsonApi, $modelNotFoundMessage) {
            if (! $isJsonApi($request)) {
                return null;
            }

            $previous = $e->getPrevious();
            if ($previous instanceof ModelNotFoundException) {
                return response()->json(['message' => $modelNotFoundMessage($previous->getModel())], 404);
            }

            $raw = $e->getMessage();
            $isDefaultRaw = $raw === ''
                || str_starts_with($raw, 'No query results for model')
                || str_starts_with($raw, 'The route ');

            return response()->json([
                'message' => $isDefaultRaw ? 'İstenen kayıt veya sayfa bulunamadı.' : $raw,
            ], 404);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            return response()->json(['message' => 'Bu işlem için giriş yapmanız gerekiyor.'], 401);
        });

        $exceptions->render(function (AuthorizationException|AccessDeniedHttpException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            $raw = $e->getMessage();
            $message = ($raw === '' || $raw === 'This action is unauthorized.')
                ? 'Bu işlemi yapmaya yetkiniz yok.'
                : $raw;

            return response()->json(['message' => $message], 403);
        });

        $exceptions->render(function (ThrottleRequestsException|TooManyRequestsHttpException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            $raw = $e->getMessage();
            $message = ($raw === '' || $raw === 'Too Many Attempts.')
                ? 'Çok fazla istek gönderdiniz. Lütfen kısa bir süre bekleyip tekrar deneyin.'
                : $raw;

            return response()->json(['message' => $message], 429);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            return response()->json(['message' => 'Bu işlem için kullanılan istek yöntemi desteklenmiyor.'], 405);
        });

        $exceptions->render(function (PostTooLargeException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            return response()->json(['message' => 'Gönderilen dosya boyutu sunucu sınırını aşıyor.'], 413);
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            return response()->json(['message' => 'Oturum güvenlik anahtarı süresi doldu. Lütfen sayfayı yenileyin.'], 419);
        });

        $exceptions->render(function (QueryException $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request)) {
                return null;
            }

            return response()->json(['message' => 'Veritabanı işlemi sırasında bir hata oluştu. Lütfen tekrar deneyin.'], 500);
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($isJsonApi) {
            if (! $isJsonApi($request) || $e instanceof ValidationException) {
                return null;
            }

            $status = method_exists($e, 'getStatusCode') ? (int) $e->getStatusCode() : 500;
            if ($status >= 500) {
                return response()->json([
                    'message' => 'Sunucu tarafında beklenmeyen bir hata oluştu. Lütfen daha sonra tekrar deneyin.',
                ], $status);
            }

            return null;
        });
    })->create();
