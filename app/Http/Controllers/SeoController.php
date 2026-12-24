<?php

namespace App\Http\Controllers;

use App\Models\MediaItem;
use App\Services\SeoService;
use App\Services\SiteSettingsService;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SeoController extends Controller
{
    public function robots(Request $request, SiteSettingsService $siteSettings): Response
    {
        if ($siteSettings->isFullyPrivate()) {
            $content = implode("\n", [
                'User-agent: *',
                'Disallow: /',
                '',
            ]);

            return response($content, 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            ]);
        }

        if ($siteSettings->isPrivacyModeEnabled()) {
            $content = implode("\n", [
                'User-agent: *',
                'Allow: /$',
                'Disallow: /',
                '',
            ]);

            return response($content, 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            ]);
        }

        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $content = implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /admin/',
            'Disallow: /api/',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            'Disallow: /profil',
            'Disallow: /favorites',
            'Disallow: /notifications',
            'Disallow: /support',
            'Disallow: /limits',
            'Disallow: /converter',
            '',
            "Sitemap: {$baseUrl}/sitemap.xml",
            '',
        ]);

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function sitemapIndex(Request $request, SiteSettingsService $siteSettings): Response
    {
        if ($siteSettings->isPrivacyModeEnabled()) {
            return $this->privacyBlockedXmlResponse();
        }

        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $latestMedia = MediaItem::where('status', 'published')->max('updated_at');
        $mediaLastMod = $latestMedia
            ? now()->parse($latestMedia)->toAtomString()
            : now()->toAtomString();
        $staticLastMod = now()->startOfDay()->toAtomString();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n"
            ."  <sitemap>\n"
            .'    <loc>'.$this->xmlEscape($baseUrl.'/sitemap-static.xml')."</loc>\n"
            .'    <lastmod>'.$this->xmlEscape($staticLastMod)."</lastmod>\n"
            ."  </sitemap>\n"
            ."  <sitemap>\n"
            .'    <loc>'.$this->xmlEscape($baseUrl.'/sitemap-media.xml')."</loc>\n"
            .'    <lastmod>'.$this->xmlEscape($mediaLastMod)."</lastmod>\n"
            ."  </sitemap>\n"
            .'</sitemapindex>'."\n";

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=1800',
        ]);
    }

    public function sitemapStatic(Request $request, SiteSettingsService $siteSettings): Response
    {
        if ($siteSettings->isPrivacyModeEnabled()) {
            return $this->privacyBlockedXmlResponse();
        }

        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $today = now()->toAtomString();

        $pages = [
            ['path' => '/', 'changefreq' => 'daily', 'priority' => '1.0'],
            ['path' => '/movies', 'changefreq' => 'daily', 'priority' => '0.9'],
            ['path' => '/series', 'changefreq' => 'daily', 'priority' => '0.9'],
            ['path' => '/documentaries', 'changefreq' => 'weekly', 'priority' => '0.8'],
            ['path' => '/coming-soon', 'changefreq' => 'daily', 'priority' => '0.8'],
            ['path' => '/comments', 'changefreq' => 'daily', 'priority' => '0.6'],
            ['path' => '/audio-requests', 'changefreq' => 'daily', 'priority' => '0.7'],
            ['path' => '/vip', 'changefreq' => 'weekly', 'priority' => '0.7'],
        ];

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($pages as $page) {
            $lines[] = '  <url>';
            $lines[] = '    <loc>'.$this->xmlEscape($baseUrl.$page['path']).'</loc>';
            $lines[] = '    <lastmod>'.$this->xmlEscape($today).'</lastmod>';
            $lines[] = '    <changefreq>'.$page['changefreq'].'</changefreq>';
            $lines[] = '    <priority>'.$page['priority'].'</priority>';
            $lines[] = '  </url>';
        }

        $lines[] = '</urlset>';

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=1800',
        ]);
    }

    public function sitemapMedia(Request $request, SiteSettingsService $siteSettings): Response
    {
        if ($siteSettings->isPrivacyModeEnabled()) {
            return $this->privacyBlockedXmlResponse();
        }

        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $items = MediaItem::where('status', 'published')
            ->orderByDesc('updated_at')
            ->get(['slug', 'type', 'title', 'poster_url', 'updated_at']);

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">',
        ];

        foreach ($items as $item) {
            $prefix = $item->type === 'series' ? '/series/' : '/movie/';
            $loc = $baseUrl.$prefix.$item->slug;
            $lastmod = $item->updated_at instanceof CarbonInterface
                ? $item->updated_at->toAtomString()
                : now()->toAtomString();

            $lines[] = '  <url>';
            $lines[] = '    <loc>'.$this->xmlEscape($loc).'</loc>';
            $lines[] = '    <lastmod>'.$this->xmlEscape($lastmod).'</lastmod>';
            $lines[] = '    <changefreq>weekly</changefreq>';
            $lines[] = '    <priority>0.8</priority>';

            if (is_string($item->poster_url) && trim($item->poster_url) !== '') {
                $poster = trim($item->poster_url);
                $imageUrl = (str_starts_with($poster, 'http://') || str_starts_with($poster, 'https://'))
                    ? $poster
                    : $baseUrl.'/'.ltrim($poster, '/');

                $lines[] = '    <image:image>';
                $lines[] = '      <image:loc>'.$this->xmlEscape($imageUrl).'</image:loc>';
                $lines[] = '      <image:title>'.$this->xmlEscape($item->title).'</image:title>';
                $lines[] = '    </image:image>';
            }

            $lines[] = '  </url>';
        }

        $lines[] = '</urlset>';

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=1800',
        ]);
    }

    public function spa(Request $request, SiteSettingsService $siteSettings, SeoService $seoService): Response
    {
        $privacyMode = $siteSettings->isPrivacyModeEnabled();
        $visibilityMode = $siteSettings->visibilityMode();
        $seo = $seoService->resolveForRequest($request, $privacyMode);

        $allSettings = $siteSettings->get();
        $exposeSeoSettings = ! ($visibilityMode === SiteSettingsService::VISIBILITY_PRIVATE && ! $request->user());

        $response = response()->view('app', [
            'seo' => $seo,
            'visibilityMode' => $visibilityMode,
            'seoSettings' => $exposeSeoSettings ? $allSettings['seo_settings'] : null,
            'siteLogo' => $allSettings['site_logo'],
            'siteFavicon' => $allSettings['site_favicon'],
            'resolvedFavicon' => $siteSettings->resolvedSiteFavicon(),
            'siteBranding' => [
                'brand_name' => $allSettings['site_brand_name'],
                'brand_tagline' => $allSettings['site_brand_tagline'],
                'logo_height' => $allSettings['site_logo_height'],
            ],
        ], $seo['status']);

        if ($privacyMode) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        } elseif (! $seo['is_indexable']) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    private function privacyBlockedXmlResponse(): Response
    {
        return response('', 404, [
            'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
