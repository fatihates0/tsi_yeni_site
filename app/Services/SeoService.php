<?php

namespace App\Services;

use App\Models\MediaItem;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SeoService
{
    public const string SITE_NAME = 'TürkçeSesİndir';

    public const string BRAND_TITLE = 'TSI — TürkçeSesİndir.com';

    public const string DEFAULT_DESCRIPTION = 'Filmler, diziler ve belgeseller için yüksek kaliteli Türkçe dublaj ses dosyaları, senkronize ses paketleri, altyazılar ve online ses dönüştürücü platformu.';

    public const string DEFAULT_KEYWORDS = 'türkçe ses dosyası, türkçe dublaj indir, film ses dosyası, dizi ses dosyası, senkronize ses, ac3, eac3, dts, truehd, altyazı';

    public function __construct(
        private readonly SiteSettingsService $siteSettings,
    ) {}

    /**
     * @param  array{site_name: string, brand_title: string, default_description: string, default_keywords: string, titles: array<string, string>}  $seo
     * @param  array<string, string>  $vars
     */
    private function formatTitle(string $key, array $seo, array $vars = []): string
    {
        $template = $seo['titles'][$key] ?? SiteSettingsService::DEFAULT_SEO_SETTINGS['titles'][$key] ?? $seo['brand_title'];
        $replacements = [
            '{site_name}' => $seo['site_name'],
            '{brand_title}' => $seo['brand_title'],
        ];
        foreach ($vars as $varKey => $varValue) {
            $replacements['{'.$varKey.'}'] = $varValue;
        }

        return strtr($template, $replacements);
    }

    /**
     * Resolve full SEO metadata and HTTP status code for a web request.
     *
     * @return array{
     *     status: int,
     *     title: string,
     *     description: string,
     *     keywords: string,
     *     robots: string,
     *     canonical: string|null,
     *     og_type: string,
     *     og_image: string,
     *     og_site_name: string,
     *     og_locale: string,
     *     twitter_card: string,
     *     json_ld: list<array<string, mixed>>,
     *     privacy_mode: bool,
     *     is_indexable: bool
     * }
     */
    public function resolveForRequest(Request $request, bool $privacyMode): array
    {
        $path = '/'.ltrim($request->path(), '/');
        if ($path === '//') {
            $path = '/';
        }

        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $defaultImage = $this->absoluteUrl('/assets/images/84c0ec94d6e945da.png', $baseUrl);
        $seo = $this->siteSettings->seoSettings();
        $visibilityMode = $this->siteSettings->visibilityMode();

        if ($privacyMode || $visibilityMode !== SiteSettingsService::VISIBILITY_PUBLIC) {
            $isFullyPrivate = $visibilityMode === SiteSettingsService::VISIBILITY_PRIVATE;
            $isHome = $path === '/';
            $fallbackTitle = $isFullyPrivate ? ($seo['brand_title'] ?: $seo['site_name']) : $seo['brand_title'];
            $title = $request->user() !== null
                ? ($this->resolvePublicRoute($request, $path, $baseUrl, $defaultImage, $seo)['title'] ?: $fallbackTitle)
                : $fallbackTitle;

            return [
                'status' => 200,
                'title' => $title,
                'description' => (! $isFullyPrivate && $isHome) ? $seo['default_description'] : '',
                'keywords' => '',
                'robots' => 'noindex, nofollow, noarchive, nosnippet',
                'canonical' => (! $isFullyPrivate && $isHome) ? $baseUrl.'/' : null,
                'og_type' => 'website',
                'og_image' => $isFullyPrivate ? '' : $defaultImage,
                'og_site_name' => $seo['site_name'],
                'og_locale' => 'tr_TR',
                'twitter_card' => 'summary',
                'json_ld' => [],
                'privacy_mode' => true,
                'is_indexable' => false,
            ];
        }

        $meta = $this->resolvePublicRoute($request, $path, $baseUrl, $defaultImage, $seo);

        return array_merge($meta, [
            'privacy_mode' => false,
        ]);
    }

    /**
     * @return array{
     *     status: int,
     *     title: string,
     *     description: string,
     *     keywords: string,
     *     robots: string,
     *     canonical: string|null,
     *     og_type: string,
     *     og_image: string,
     *     og_site_name: string,
     *     og_locale: string,
     *     twitter_card: string,
     *     json_ld: list<array<string, mixed>>,
     *     is_indexable: bool
     * }
     */
    private function resolvePublicRoute(Request $request, string $path, string $baseUrl, string $defaultImage, array $seo): array
    {
        // Media detail routes: /movie/{slug} or /series/{slug}
        if (preg_match('#^/(movie|series)/([^/]+)$#', $path, $matches) === 1) {
            return $this->resolveMediaDetail($matches[1], urldecode($matches[2]), $baseUrl, $defaultImage, $seo);
        }

        // Actor profile route: /actor/{name}
        if (preg_match('#^/actor/([^/]+)$#', $path, $matches) === 1) {
            $actorName = trim(urldecode($matches[1]));
            $canonical = $baseUrl.'/actor/'.rawurlencode($actorName);

            return [
                'status' => 200,
                'title' => $this->formatTitle('actor', $seo, ['actor' => $actorName]),
                'description' => "{$actorName} oyuncusunun yer aldığı filmler ve diziler için yüksek kaliteli Türkçe dublaj ses dosyalarını keşfedin ve indirin.",
                'keywords' => "{$actorName}, {$actorName} filmleri, {$actorName} türkçe dublaj, ".$seo['default_keywords'],
                'robots' => 'index, follow, max-image-preview:large, max-snippet:-1',
                'canonical' => $canonical,
                'og_type' => 'profile',
                'og_image' => $defaultImage,
                'og_site_name' => $seo['site_name'],
                'og_locale' => 'tr_TR',
                'twitter_card' => 'summary_large_image',
                'json_ld' => [
                    [
                        '@context' => 'https://schema.org',
                        '@type' => 'Person',
                        'name' => $actorName,
                        'url' => $canonical,
                    ],
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => $actorName, 'url' => $canonical],
                    ]),
                ],
                'is_indexable' => true,
            ];
        }

        // Static / Catalog / Private routes
        $hasFilterQuery = $request->query->count() > 0;

        $routes = [
            '/' => [
                'title' => $this->formatTitle('home', $seo),
                'description' => $seo['default_description'],
                'keywords' => $seo['default_keywords'],
                'indexable' => true,
                'json_ld' => [
                    $this->websiteSchema($baseUrl, $seo),
                    $this->organizationSchema($baseUrl, $defaultImage, $seo),
                ],
            ],
            '/movies' => [
                'title' => $this->formatTitle('movies', $seo),
                'description' => 'En yeni ve popüler filmler için senkronize Türkçe dublaj ses dosyaları, AC3, EAC3, DTS ve TrueHD ses paketleri.',
                'keywords' => 'film ses dosyası indir, türkçe dublaj filmler, senkronize film sesi, '.$seo['default_keywords'],
                'indexable' => ! $hasFilterQuery,
                'json_ld' => [
                    $this->collectionSchema('Filmler', $baseUrl.'/movies', 'Türkçe dublaj film ses dosyaları arşivi.'),
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => 'Filmler', 'url' => $baseUrl.'/movies'],
                    ]),
                ],
            ],
            '/series' => [
                'title' => $this->formatTitle('series', $seo),
                'description' => 'Popüler yabancı dizilerin tüm sezon ve bölümleri için senkronize Türkçe dublaj ses dosyaları ve sezon paketleri.',
                'keywords' => 'dizi ses dosyası indir, türkçe dublaj diziler, sezon ses paketi, '.$seo['default_keywords'],
                'indexable' => ! $hasFilterQuery,
                'json_ld' => [
                    $this->collectionSchema('Diziler', $baseUrl.'/series', 'Türkçe dublaj dizi ses dosyaları arşivi.'),
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => 'Diziler', 'url' => $baseUrl.'/series'],
                    ]),
                ],
            ],
            '/documentaries' => [
                'title' => $this->formatTitle('documentaries', $seo),
                'description' => 'Doğa, tarih, bilim ve teknoloji belgeselleri için yüksek kaliteli Türkçe dublaj ses dosyaları.',
                'keywords' => 'belgesel ses dosyası, türkçe dublaj belgesel, '.$seo['default_keywords'],
                'indexable' => ! $hasFilterQuery,
                'json_ld' => [
                    $this->collectionSchema('Belgeseller', $baseUrl.'/documentaries', 'Türkçe dublaj belgesel ses dosyaları arşivi.'),
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => 'Belgeseller', 'url' => $baseUrl.'/documentaries'],
                    ]),
                ],
            ],
            '/coming-soon' => [
                'title' => $this->formatTitle('coming_soon', $seo),
                'description' => 'TürkçeSesİndir arşivine yakında eklenecek film, dizi ve belgesel Türkçe ses dosyalarını takip edin.',
                'keywords' => 'yakında eklenecek filmler, gelecek türkçe dublajlar, '.$seo['default_keywords'],
                'indexable' => true,
                'json_ld' => [
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => 'Yakında', 'url' => $baseUrl.'/coming-soon'],
                    ]),
                ],
            ],
            '/statistics' => [
                'title' => 'Arşiv İstatistikleri — '.$seo['site_name'],
                'description' => 'Platformdaki toplam film, dizi, belgesel, Türkçe ses dosyası, uzantı, kodek, altyazı ve forced altyazı istatistikleri.',
                'keywords' => 'istatistikler, arşiv, ses dosyası sayısı, altyazı sayısı, '.$seo['default_keywords'],
                'indexable' => true,
                'json_ld' => [
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => 'İstatistikler', 'url' => $baseUrl.'/statistics'],
                    ]),
                ],
            ],
            '/comments' => [
                'title' => $this->formatTitle('comments', $seo),
                'description' => 'Topluluk üyelerinin film ve dizi ses dosyaları hakkındaki son yorumları ve değerlendirmeleri.',
                'keywords' => $seo['default_keywords'],
                'indexable' => true,
                'json_ld' => [],
            ],
            '/audio-requests' => [
                'title' => $this->formatTitle('audio_requests', $seo),
                'description' => 'Arşivde bulunmasını istediğiniz film veya dizi Türkçe dublaj ses dosyaları için istek oluşturun.',
                'keywords' => 'türkçe ses isteği, dublaj isteği, '.$seo['default_keywords'],
                'indexable' => true,
                'json_ld' => [],
            ],
            '/vip' => [
                'title' => $this->formatTitle('vip', $seo),
                'description' => 'Yüksek hızlı indirme, gelişmiş ses kodekleri, yüksek kota ve reklamsız deneyim için TürkçeSesİndir VIP üyelik planları.',
                'keywords' => 'vip üyelik, türkçe ses indir vip, yüksek hızlı ses indirme',
                'indexable' => true,
                'json_ld' => [
                    $this->breadcrumbSchema([
                        ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                        ['name' => 'VIP Planlar', 'url' => $baseUrl.'/vip'],
                    ]),
                ],
            ],
        ];

        if (isset($routes[$path])) {
            $cfg = $routes[$path];
            $canonical = $baseUrl.$path;

            return [
                'status' => 200,
                'title' => $cfg['title'],
                'description' => $cfg['description'],
                'keywords' => $cfg['keywords'],
                'robots' => $cfg['indexable']
                    ? 'index, follow, max-image-preview:large, max-snippet:-1'
                    : 'noindex, follow',
                'canonical' => $canonical,
                'og_type' => 'website',
                'og_image' => $defaultImage,
                'og_site_name' => $seo['site_name'],
                'og_locale' => 'tr_TR',
                'twitter_card' => 'summary_large_image',
                'json_ld' => $cfg['json_ld'],
                'is_indexable' => $cfg['indexable'],
            ];
        }

        // Private / Auth / User-specific / Admin routes -> strict noindex, nofollow
        $noIndexPrefixes = [
            '/login',
            '/register',
            '/forgot-password',
            '/reset-password',
            '/favorites',
            '/profil',
            '/notifications',
            '/support',
            '/limits',
            '/converter',
            '/admin',
        ];

        foreach ($noIndexPrefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return [
                    'status' => 200,
                    'title' => $seo['brand_title'],
                    'description' => $seo['default_description'],
                    'keywords' => '',
                    'robots' => 'noindex, nofollow',
                    'canonical' => null,
                    'og_type' => 'website',
                    'og_image' => $defaultImage,
                    'og_site_name' => $seo['site_name'],
                    'og_locale' => 'tr_TR',
                    'twitter_card' => 'summary',
                    'json_ld' => [],
                    'is_indexable' => false,
                ];
            }
        }

        // Unknown route -> 404 HTTP status (prevents Soft 404s in search engines)
        return [
            'status' => 404,
            'title' => $this->formatTitle('not_found', $seo),
            'description' => 'Aradığınız sayfa bulunamadı veya kaldırılmış olabilir.',
            'keywords' => '',
            'robots' => 'noindex, nofollow',
            'canonical' => null,
            'og_type' => 'website',
            'og_image' => $defaultImage,
            'og_site_name' => $seo['site_name'],
            'og_locale' => 'tr_TR',
            'twitter_card' => 'summary',
            'json_ld' => [],
            'is_indexable' => false,
        ];
    }

    /**
     * @return array{
     *     status: int,
     *     title: string,
     *     description: string,
     *     keywords: string,
     *     robots: string,
     *     canonical: string|null,
     *     og_type: string,
     *     og_image: string,
     *     og_site_name: string,
     *     og_locale: string,
     *     twitter_card: string,
     *     json_ld: list<array<string, mixed>>,
     *     is_indexable: bool
     * }
     */
    private function resolveMediaDetail(string $routeType, string $slug, string $baseUrl, string $defaultImage, array $seo): array
    {
        $media = MediaItem::where('slug', $slug)
            ->where('status', 'published')
            ->first();

        if (! $media) {
            return [
                'status' => 404,
                'title' => 'İçerik Bulunamadı (404) — '.$seo['site_name'],
                'description' => 'Aradığınız içerik bulunamadı veya yayından kaldırılmış olabilir.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'canonical' => null,
                'og_type' => 'website',
                'og_image' => $defaultImage,
                'og_site_name' => $seo['site_name'],
                'og_locale' => 'tr_TR',
                'twitter_card' => 'summary',
                'json_ld' => [],
                'is_indexable' => false,
            ];
        }

        $canonicalPrefix = $media->type === 'series' ? '/series/' : '/movie/';
        $canonical = $baseUrl.$canonicalPrefix.$media->slug;

        $yearPart = $media->release_year ? " ({$media->release_year})" : '';
        $typeLabel = match ($media->type) {
            'series' => 'Dizi',
            'documentary' => 'Belgesel',
            default => 'Film',
        };
        $collectionLabel = match ($media->type) {
            'series' => 'Diziler',
            'documentary' => 'Belgeseller',
            default => 'Filmler',
        };
        $collectionPath = match ($media->type) {
            'series' => '/series',
            'documentary' => '/documentaries',
            default => '/movies',
        };

        $title = $this->formatTitle('media_detail', $seo, [
            'title' => $media->title,
            'year' => $yearPart,
        ]);

        $rawDesc = trim(strip_tags((string) ($media->description ?? '')));
        if ($rawDesc !== '') {
            $description = Str::limit($rawDesc, 158, '...');
        } else {
            $genresText = is_array($media->genres) && $media->genres !== []
                ? implode(', ', array_slice($media->genres, 0, 3)).' türündeki '
                : '';
            $description = "{$media->title}{$yearPart} {$genresText}{$typeLabel} için senkronize Türkçe dublaj ses dosyalarını ve altyazıları indirin.";
        }

        $genres = is_array($media->genres) ? $media->genres : [];
        $keywords = implode(', ', array_filter([
            $media->title,
            $media->original_title,
            "{$media->title} türkçe dublaj indir",
            "{$media->title} türkçe ses dosyası",
            ...$genres,
            $seo['default_keywords'],
        ]));

        $ogImage = $this->absoluteUrl($media->poster_url ?: $media->backdrop_url ?: '', $baseUrl) ?: $defaultImage;

        $schemaType = $media->type === 'series' ? 'TVSeries' : 'Movie';
        $mediaSchema = [
            '@context' => 'https://schema.org',
            '@type' => $schemaType,
            'name' => $media->title,
            'url' => $canonical,
            'description' => $description,
            'image' => $ogImage,
        ];

        if ($media->original_title) {
            $mediaSchema['alternateName'] = $media->original_title;
        }
        if ($media->release_year) {
            $mediaSchema['datePublished'] = (string) $media->release_year;
        }
        if ($genres !== []) {
            $mediaSchema['genre'] = $genres;
        }
        if ($media->imdb_rating && $media->imdb_rating > 0) {
            $mediaSchema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => number_format((float) $media->imdb_rating, 1, '.', ''),
                'bestRating' => '10',
                'worstRating' => '1',
                'ratingCount' => max(1, (int) ($media->download_count ?? 1)),
            ];
        }
        if (is_array($media->cast_list) && $media->cast_list !== []) {
            $actors = [];
            foreach (array_slice($media->cast_list, 0, 8) as $castMember) {
                $actorName = is_array($castMember) ? ($castMember['name'] ?? null) : (is_string($castMember) ? $castMember : null);
                if (is_string($actorName) && trim($actorName) !== '') {
                    $actors[] = [
                        '@type' => 'Person',
                        'name' => trim($actorName),
                    ];
                }
            }
            if ($actors !== []) {
                $mediaSchema['actor'] = $actors;
            }
        }

        return [
            'status' => 200,
            'title' => $title,
            'description' => $description,
            'keywords' => $keywords,
            'robots' => 'index, follow, max-image-preview:large, max-snippet:-1',
            'canonical' => $canonical,
            'og_type' => $media->type === 'series' ? 'video.tv_show' : 'video.movie',
            'og_image' => $ogImage,
            'og_site_name' => $seo['site_name'],
            'og_locale' => 'tr_TR',
            'twitter_card' => 'summary_large_image',
            'json_ld' => [
                $mediaSchema,
                $this->breadcrumbSchema([
                    ['name' => 'Ana Sayfa', 'url' => $baseUrl.'/'],
                    ['name' => $collectionLabel, 'url' => $baseUrl.$collectionPath],
                    ['name' => $media->title, 'url' => $canonical],
                ]),
            ],
            'is_indexable' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function websiteSchema(string $baseUrl, array $seo): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => $seo['site_name'],
            'alternateName' => 'TSI',
            'url' => $baseUrl.'/',
            'inLanguage' => 'tr-TR',
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => $baseUrl.'/movies?search={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function organizationSchema(string $baseUrl, string $logoUrl, array $seo): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => $seo['site_name'],
            'url' => $baseUrl.'/',
            'logo' => $logoUrl,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function collectionSchema(string $name, string $url, string $description): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $name,
            'url' => $url,
            'description' => $description,
            'inLanguage' => 'tr-TR',
        ];
    }

    /**
     * @param  list<array{name: string, url: string}>  $items
     * @return array<string, mixed>
     */
    private function breadcrumbSchema(array $items): array
    {
        $elements = [];
        foreach ($items as $index => $item) {
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $elements,
        ];
    }

    private function absoluteUrl(string $pathOrUrl, string $baseUrl): string
    {
        $value = trim($pathOrUrl);
        if ($value === '') {
            return '';
        }
        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        return $baseUrl.'/'.ltrim($value, '/');
    }
}
