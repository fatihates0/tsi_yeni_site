<?php

namespace App\Http\Middleware;

use App\Services\CrawlerDetector;
use App\Services\SiteSettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceSitePrivacyMiddleware
{
    public function __construct(
        private readonly SiteSettingsService $siteSettings,
        private readonly CrawlerDetector $crawlerDetector,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mode = $this->siteSettings->visibilityMode();
        if ($mode === SiteSettingsService::VISIBILITY_PUBLIC) {
            return $next($request);
        }

        $path = '/'.ltrim($request->path(), '/');
        if ($path === '//') {
            $path = '/';
        }

        // Machine-to-machine gateway callbacks are verified by gateway.signature
        if (str_starts_with($path, '/api/gateway/v1/')) {
            return $next($request);
        }

        if ($this->crawlerDetector->isSearchEngineOrBot($request->userAgent())) {
            $isAllowedForCrawlers = $mode === SiteSettingsService::VISIBILITY_PRIVATE
                ? $path === '/robots.txt'
                : ($path === '/' || $path === '/robots.txt');

            if (! $isAllowedForCrawlers) {
                return $this->forbiddenResponse();
            }
        } elseif ($request->user() === null) {
            if ($request->is('api/*')) {
                if (! $this->isGuestApiAllowed($path, $mode)) {
                    $message = $mode === SiteSettingsService::VISIBILITY_PRIVATE
                        ? 'Bu platform özel erişime tabidir. Devam etmek için giriş yapın.'
                        : 'Bu içeriği görüntülemek için giriş yapmalısınız.';

                    return response()->json(['message' => $message], 401, [
                        'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
                        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                    ]);
                }
            } else {
                if ($this->isProtectedStaticAsset($path, $mode)) {
                    return $this->forbiddenResponse();
                }

                if (! $this->isGuestWebAllowed($path)) {
                    $target = $mode === SiteSettingsService::VISIBILITY_PRIVATE ? '/' : '/login';

                    return redirect($target, 302, [
                        'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
                        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                    ]);
                }
            }
        }

        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

        return $response;
    }

    private function isGuestWebAllowed(string $path): bool
    {
        if (in_array($path, ['/', '/login', '/register', '/forgot-password', '/reset-password', '/robots.txt', '/sitemap.xml', '/sitemap-static.xml', '/sitemap-media.xml', '/up'], true)) {
            return true;
        }

        if ($path === '/admin' || str_starts_with($path, '/admin/')) {
            return true;
        }

        if (str_starts_with($path, '/storage/branding/')) {
            return true;
        }

        if (str_starts_with($path, '/taxonomy-media/') || str_starts_with($path, '/kb-media/') || str_starts_with($path, '/storage/avatars/')) {
            return true;
        }

        return false;
    }

    private function isProtectedStaticAsset(string $path, string $mode): bool
    {
        if (str_starts_with($path, '/kb-media/') || str_starts_with($path, '/storage/avatars/')) {
            return true;
        }

        if (str_starts_with($path, '/taxonomy-media/')) {
            if ($mode === SiteSettingsService::VISIBILITY_HOME_ONLY && str_starts_with($path, '/taxonomy-media/posters/')) {
                return false;
            }

            return true;
        }

        return false;
    }

    private function isGuestApiAllowed(string $path, string $mode): bool
    {
        if (str_starts_with($path, '/api/auth/') || str_starts_with($path, '/api/profile/email-change/confirm/')) {
            return true;
        }

        if ($path === '/api/settings/site' || $path === '/api/contact') {
            return true;
        }

        if ($mode === SiteSettingsService::VISIBILITY_HOME_ONLY) {
            if (in_array($path, ['/api/media', '/api/media/genres', '/api/media/track-filters', '/api/downloads/recent', '/api/notices/active'], true)) {
                return true;
            }

            if (preg_match('#^/api/notices/\d+/(view|dismiss)$#', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private function forbiddenResponse(): Response
    {
        return response('Forbidden', 403, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }
}
