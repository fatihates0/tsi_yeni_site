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
        if (! $this->siteSettings->isPrivacyModeEnabled()) {
            return $next($request);
        }

        $path = '/'.ltrim($request->path(), '/');
        if ($path === '//') {
            $path = '/';
        }

        $isAllowedForCrawlers = $path === '/' || $path === '/robots.txt';

        if (! $isAllowedForCrawlers && $this->crawlerDetector->isSearchEngineOrBot($request->userAgent())) {
            return response('Forbidden', 403, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            ]);
        }

        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

        return $response;
    }
}
