<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SeoAndPrivacyModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_robots_txt_exposes_sitemap_and_disallows_private_paths(): void
    {
        Storage::fake('local');

        $response = $this->get('/robots.txt');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertSee('Allow: /', false)
            ->assertSee('Disallow: /admin', false)
            ->assertSee('Disallow: /api/', false)
            ->assertSee('Sitemap: '.url('/sitemap.xml'), false);
    }

    public function test_sitemaps_render_valid_xml_with_published_media_only(): void
    {
        Storage::fake('local');

        MediaItem::create([
            'slug' => 'inception-2010',
            'type' => 'movie',
            'title' => 'Başlangıç',
            'original_title' => 'Inception',
            'release_year' => 2010,
            'status' => 'published',
            'poster_url' => '/taxonomy-media/posters/inception.jpg',
        ]);

        MediaItem::create([
            'slug' => 'hidden-draft-2026',
            'type' => 'series',
            'title' => 'Gizli Taslak',
            'release_year' => 2026,
            'status' => 'draft',
        ]);

        $indexResponse = $this->get('/sitemap.xml');
        $indexResponse->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=utf-8')
            ->assertSee('<sitemapindex', false)
            ->assertSee(url('/sitemap-static.xml'), false)
            ->assertSee(url('/sitemap-media.xml'), false);

        $staticResponse = $this->get('/sitemap-static.xml');
        $staticResponse->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=utf-8')
            ->assertSee(url('/movies'), false)
            ->assertSee(url('/series'), false)
            ->assertSee(url('/vip'), false);

        $mediaResponse = $this->get('/sitemap-media.xml');
        $mediaResponse->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=utf-8')
            ->assertSee(url('/movie/inception-2010'), false)
            ->assertSee('<image:loc>'.url('/taxonomy-media/posters/inception.jpg').'</image:loc>', false)
            ->assertDontSee('hidden-draft-2026', false);
    }

    public function test_server_renders_dynamic_seo_meta_and_json_ld_for_pages_and_media(): void
    {
        Storage::fake('local');

        MediaItem::create([
            'slug' => 'interstellar-2014',
            'type' => 'movie',
            'title' => 'Yıldızlararası',
            'original_title' => 'Interstellar',
            'release_year' => 2014,
            'description' => 'Bir grup kaşif insanlığı kurtarmak için solucan deliğinden geçer.',
            'genres' => ['Bilim Kurgu', 'Dram'],
            'imdb_rating' => 8.7,
            'status' => 'published',
            'poster_url' => '/taxonomy-media/posters/interstellar.jpg',
        ]);

        $homeResponse = $this->get('/');
        $homeResponse->assertOk()
            ->assertSee('<link rel="canonical" href="'.url('/').'/">', false)
            ->assertSee('<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1">', false)
            ->assertSee('"@type":"WebSite"', false)
            ->assertSee('"@type":"SearchAction"', false);

        $movieResponse = $this->get('/movie/interstellar-2014');
        $movieResponse->assertOk()
            ->assertSee('Yıldızlararası (2014) Türkçe Dublaj Ses Dosyası İndir', false)
            ->assertSee('<link rel="canonical" href="'.url('/movie/interstellar-2014').'">', false)
            ->assertSee('<meta property="og:type" content="video.movie">', false)
            ->assertSee('"@type":"Movie"', false)
            ->assertSee('"@type":"BreadcrumbList"', false);

        $missingResponse = $this->get('/movie/does-not-exist-9999');
        $missingResponse->assertStatus(404)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $privateRouteResponse = $this->get('/profil');
        $privateRouteResponse->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }

    public function test_site_privacy_mode_blocks_crawlers_on_all_non_home_pages_and_disables_sitemaps(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);

        MediaItem::create([
            'slug' => 'matrix-1999',
            'type' => 'movie',
            'title' => 'Matrix',
            'release_year' => 1999,
            'status' => 'published',
        ]);

        $toggleResponse = $this->actingAs($admin)->putJson('/api/admin/system/site-settings', [
            'site_privacy_mode' => true,
        ]);

        $toggleResponse->assertOk()
            ->assertJsonPath('data.site_privacy_mode', true);

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_privacy_mode', true);

        // robots.txt allows only homepage (/$) and disallows everything else (/)
        $robotsResponse = $this->get('/robots.txt');
        $robotsResponse->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee("Allow: /$\nDisallow: /", false)
            ->assertDontSee('Sitemap:', false);

        // Sitemaps are completely disabled
        $this->get('/sitemap.xml')->assertStatus(404);
        $this->get('/sitemap-static.xml')->assertStatus(404);
        $this->get('/sitemap-media.xml')->assertStatus(404);

        // Search engine crawlers can hit homepage '/' only, with strict noindex/nofollow headers
        $crawlerAgents = [
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.0)',
        ];

        foreach ($crawlerAgents as $ua) {
            $this->withHeaders(['User-Agent' => $ua])
                ->get('/')
                ->assertOk()
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
                ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive, nosnippet">', false)
                ->assertDontSee('application/ld+json', false);

            // Every other page and API endpoint is forbidden (403) for crawlers
            $this->withHeaders(['User-Agent' => $ua])
                ->get('/movies')
                ->assertStatus(403)
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

            $this->withHeaders(['User-Agent' => $ua])
                ->get('/movie/matrix-1999')
                ->assertStatus(403);

            $this->withHeaders(['User-Agent' => $ua])
                ->get('/vip')
                ->assertStatus(403);

            $this->withHeaders(['User-Agent' => $ua])
                ->getJson('/api/media')
                ->assertStatus(403);
        }

        // Log out admin so subsequent requests are tested as a real guest
        auth()->logout();

        // Regular browser still receives strict noindex/nofollow protection on allowed home
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/125.0.0.0 Safari/537.36'])
            ->get('/')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive, nosnippet">', false);

        // Regular guest browser is redirected to /login on non-home pages in home_only mode
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/125.0.0.0 Safari/537.36'])
            ->get('/movies')
            ->assertRedirect('/login');
    }

    public function test_home_only_mode_allows_home_and_blocks_other_pages_for_guests_while_allowing_members(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'user']);

        MediaItem::create([
            'slug' => 'inception-2010',
            'type' => 'movie',
            'title' => 'Başlangıç',
            'release_year' => 2010,
            'status' => 'published',
        ]);

        $this->actingAs($admin)->putJson('/api/admin/system/site-settings', [
            'site_visibility_mode' => 'home_only',
        ])->assertOk()
            ->assertJsonPath('data.site_visibility_mode', 'home_only')
            ->assertJsonPath('data.site_privacy_mode', true);

        auth()->logout();

        // Guest can view home, login, register, and home media list API
        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
        $this->getJson('/api/media')->assertOk();

        // Guest cannot view detail pages or detail APIs
        $this->get('/movies')->assertRedirect('/login');
        $this->get('/movie/inception-2010')->assertRedirect('/login');
        $this->getJson('/api/media/inception-2010')->assertStatus(401);
        $this->getJson('/api/vip-plans')->assertStatus(401);

        // Authenticated member can access all pages and detail APIs
        $this->actingAs($member)->get('/movies')->assertOk();
        $this->actingAs($member)->get('/movie/inception-2010')->assertOk();
        $this->actingAs($member)->getJson('/api/media/inception-2010')->assertOk();
    }

    public function test_private_mode_hides_everything_from_bots_and_guests_except_private_landing_and_auth(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'user']);

        MediaItem::create([
            'slug' => 'interstellar-2014',
            'type' => 'movie',
            'title' => 'Yıldızlararası',
            'release_year' => 2014,
            'status' => 'published',
        ]);

        $this->actingAs($admin)->putJson('/api/admin/system/site-settings', [
            'site_visibility_mode' => 'private',
        ])->assertOk()
            ->assertJsonPath('data.site_visibility_mode', 'private')
            ->assertJsonPath('data.site_privacy_mode', true);

        auth()->logout();

        // robots.txt disallows everything completely
        $this->get('/robots.txt')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee("User-agent: *\nDisallow: /", false)
            ->assertDontSee('Allow: /$', false)
            ->assertDontSee('Sitemap:', false);

        // Sitemaps return 404
        $this->get('/sitemap.xml')->assertStatus(404);
        $this->get('/sitemap-static.xml')->assertStatus(404);
        $this->get('/sitemap-media.xml')->assertStatus(404);

        // Search engine bots are blocked even on '/' and '/login'
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])
            ->get('/')
            ->assertStatus(403)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])
            ->get('/login')
            ->assertStatus(403);

        // Regular guest browser sees private landing on '/' without SEO settings leaked
        $browserHeaders = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/125.0.0.0 Safari/537.36'];
        $this->withHeaders($browserHeaders)
            ->get('/')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee('window.__SITE_VISIBILITY_MODE__ = "private"', false)
            ->assertSee('window.__SEO_SETTINGS__ = null', false);

        $this->withHeaders($browserHeaders)->get('/login')->assertOk();
        $this->withHeaders($browserHeaders)->get('/register')->assertOk();

        // Guest cannot access other pages, media assets, or media APIs
        $this->get('/movies')->assertRedirect('/');
        $this->get('/movie/interstellar-2014')->assertRedirect('/');
        $this->get('/taxonomy-media/posters/test.jpg')->assertStatus(403);
        $this->getJson('/api/media')->assertStatus(401);
        $this->getJson('/api/media/interstellar-2014')->assertStatus(401);

        // Guest site settings response omits internal SEO/extension configs
        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_visibility_mode', 'private')
            ->assertJsonMissingPath('data.seo_settings')
            ->assertJsonMissingPath('data.audio_extension_groups');

        // Authenticated member can access full site and full settings
        $this->actingAs($member)->get('/movies')->assertOk();
        $this->actingAs($member)->getJson('/api/media')->assertOk();
        $this->actingAs($member)->getJson('/api/media/interstellar-2014')->assertOk();
        $this->actingAs($member)->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.site_visibility_mode', 'private')
            ->assertJsonStructure(['data' => ['seo_settings', 'audio_extension_groups']]);
    }
}
