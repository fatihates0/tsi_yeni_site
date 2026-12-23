<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Services\ImdbScraperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImdbTranslationTest extends TestCase
{
    use RefreshDatabase;

    public function test_translates_english_description_via_primary_google_dict_endpoint(): void
    {
        Http::fake([
            'clients5.google.com/*' => Http::response([
                ['Uzmanlarla yapılan röportajlar bu belgeseli besliyor.', 'en'],
            ], 200),
        ]);

        $svc = app(ImdbScraperService::class);
        $result = $svc->translateToTurkish(
            'Interviews with experts and relatives fuel this investigative docuseries.'
        );

        $this->assertSame('Uzmanlarla yapılan röportajlar bu belgeseli besliyor.', $result);
    }

    public function test_falls_back_to_mymemory_when_google_endpoints_rate_limit(): void
    {
        Http::fake([
            'clients5.google.com/*' => Http::response('Too Many Requests', 429),
            'translate.googleapis.com/*' => Http::response('Too Many Requests', 429),
            'api.mymemory.translated.net/*' => Http::response([
                'responseData' => [
                    'translatedText' => 'Denizaltının kayboluşunu anlatan bir belgesel.',
                ],
            ], 200),
        ]);

        $svc = app(ImdbScraperService::class);
        $result = $svc->translateToTurkish(
            'A documentary about the disappearance of a submarine.'
        );

        $this->assertSame('Denizaltının kayboluşunu anlatan bir belgesel.', $result);
    }

    public function test_ignores_mymemory_warning_and_keeps_original_when_all_fail(): void
    {
        Http::fake([
            'clients5.google.com/*' => Http::response('Error', 500),
            'translate.googleapis.com/*' => Http::response('Error', 500),
            'api.mymemory.translated.net/*' => Http::response([
                'responseData' => [
                    'translatedText' => 'MYMEMORY WARNING: YOU USED ALL AVAILABLE FREE TRANSLATIONS FOR TODAY.',
                ],
            ], 200),
        ]);

        $original = 'An investigative docuseries about a missing submarine.';
        $svc = app(ImdbScraperService::class);

        $this->assertSame($original, $svc->translateToTurkish($original));
    }

    public function test_english_text_with_turkish_proper_nouns_is_not_mistaken_for_turkish(): void
    {
        Http::fake([
            'clients5.google.com/*' => Http::response([
                ['İstanbul ve Atatürk hakkında 1923 yılında geçen bir belgesel.', 'en'],
            ], 200),
        ]);

        $svc = app(ImdbScraperService::class);
        $english = 'A documentary about İstanbul and Atatürk in 1923.';

        $this->assertFalse($svc->isLikelyTurkish($english));
        $this->assertSame(
            'İstanbul ve Atatürk hakkında 1923 yılında geçen bir belgesel.',
            $svc->translateToTurkish($english)
        );
    }

    public function test_turkish_text_is_detected_and_not_retranslated(): void
    {
        Http::fake();

        $svc = app(ImdbScraperService::class);
        $turkish = 'Uzmanlar ve yakınlarla yapılan röportajlar, bu araştırma belgesel dizisine ışık tutuyor.';

        $this->assertTrue($svc->isLikelyTurkish($turkish));
        $this->assertSame($turkish, $svc->translateToTurkish($turkish));
        Http::assertNothingSent();
    }

    public function test_fetch_by_id_translates_documentary_description_and_history_genre(): void
    {
        Http::fake([
            'www.imdb.com/*' => Http::response(
                '<script type="application/ld+json">'.json_encode([
                    '@type' => 'TVSeries',
                    'name' => 'ARA San Juan: The Submarine That Disappeared',
                    'datePublished' => '2024-03-07',
                    'genre' => ['Documentary', 'History'],
                    'description' => 'Interviews with experts and relatives fuel this investigative docuseries about the tragic 2017 disappearance of a military submarine that shook the world.',
                ]).'</script>',
                200
            ),
            'v3-cinemeta.strem.io/*' => Http::response(['meta' => []], 200),
            'api.tvmaze.com/*' => Http::response([], 404),
            'clients5.google.com/*' => Http::response([
                ['Uzmanlarla ve yakınlarla yapılan röportajlar bu belgesel dizisini besliyor.', 'en'],
            ], 200),
        ]);

        $data = app(ImdbScraperService::class)->fetchById('tt31450067');

        $this->assertSame('documentary', $data['type']);
        $this->assertSame(['Belgesel', 'Tarih'], $data['genres']);
        $this->assertSame('Uzmanlarla ve yakınlarla yapılan röportajlar bu belgesel dizisini besliyor.', $data['description']);
    }

    public function test_translate_media_descriptions_command_updates_english_documentaries(): void
    {
        Http::fake([
            'clients5.google.com/*' => Http::response([
                ['Çevrilmiş belgesel özeti.', 'en'],
            ], 200),
        ]);

        $doc = MediaItem::create([
            'title' => 'ARA San Juan',
            'slug' => 'ara-san-juan-2024',
            'type' => 'series',
            'release_year' => '2024',
            'description' => 'Interviews with experts and relatives fuel this investigative docuseries.',
            'status' => 'published',
        ]);

        $alreadyTurkish = MediaItem::create([
            'title' => 'Türkçe Belgesel',
            'slug' => 'turkce-belgesel-2024',
            'type' => 'series',
            'release_year' => '2024',
            'description' => 'Bu belgesel zaten Türkçe olarak kaydedilmiş bir açıklamaya sahiptir.',
            'status' => 'published',
        ]);

        $this->artisan('media:translate-descriptions', ['--type' => 'series'])
            ->assertExitCode(0);

        $this->assertSame('Çevrilmiş belgesel özeti.', $doc->fresh()->description);
        $this->assertSame('Bu belgesel zaten Türkçe olarak kaydedilmiş bir açıklamaya sahiptir.', $alreadyTurkish->fresh()->description);
    }

    public function test_uses_deepl_free_api_when_configured(): void
    {
        config(['services.deepl.key' => 'test-key:fx']);

        Http::fake([
            'api-free.deepl.com/v2/translate' => Http::response([
                'translations' => [
                    ['text' => 'DeepL ile çevrilmiş belgesel özeti.'],
                ],
            ], 200),
        ]);

        $svc = app(ImdbScraperService::class);
        $result = $svc->translateToTurkish('An investigative docuseries about a submarine.');

        $this->assertSame('DeepL ile çevrilmiş belgesel özeti.', $result);
    }

    public function test_uses_google_cloud_translate_when_configured(): void
    {
        config([
            'services.deepl.key' => null,
            'services.google_translate.key' => 'test-gcloud-key',
        ]);

        Http::fake([
            'translation.googleapis.com/language/translate/v2*' => Http::response([
                'data' => [
                    'translations' => [
                        ['translatedText' => 'Google Cloud ile çevrilmiş özet.'],
                    ],
                ],
            ], 200),
        ]);

        $svc = app(ImdbScraperService::class);
        $result = $svc->translateToTurkish('An investigative docuseries about a submarine.');

        $this->assertSame('Google Cloud ile çevrilmiş özet.', $result);
    }

    public function test_returns_deepl_usage_quota(): void
    {
        config(['services.deepl.key' => 'test-key:fx']);

        Http::fake([
            'api-free.deepl.com/v2/usage' => Http::response([
                'character_count' => 12450,
                'character_limit' => 500000,
            ], 200),
        ]);

        $usage = app(ImdbScraperService::class)->getDeepLUsage();

        $this->assertTrue($usage['configured']);
        $this->assertSame(12450, $usage['character_count']);
        $this->assertSame(500000, $usage['character_limit']);
        $this->assertSame(487550, $usage['remaining']);
        $this->assertNull($usage['error']);
    }

    public function test_rotates_to_second_deepl_key_when_first_exhausted_and_aggregates_usage(): void
    {
        config(['services.deepl.key' => 'key1:fx, key2:fx']);

        Http::fake([
            'api-free.deepl.com/v2/translate' => function ($request) {
                $auth = $request->header('Authorization')[0] ?? '';
                if (str_contains($auth, 'key1:fx')) {
                    return Http::response(['message' => 'Quota exceeded'], 456);
                }

                return Http::response([
                    'translations' => [
                        ['text' => 'İkinci anahtar ile çevrildi.'],
                    ],
                ], 200);
            },
            'api-free.deepl.com/v2/usage' => function ($request) {
                $auth = $request->header('Authorization')[0] ?? '';
                if (str_contains($auth, 'key1:fx')) {
                    return Http::response(['character_count' => 500000, 'character_limit' => 500000], 200);
                }

                return Http::response(['character_count' => 10000, 'character_limit' => 500000], 200);
            },
        ]);

        $svc = app(ImdbScraperService::class);

        $this->assertSame('İkinci anahtar ile çevrildi.', $svc->translateToTurkish('An investigative docuseries.'));

        $usage = $svc->getDeepLUsage();
        $this->assertSame(2, $usage['keys_count']);
        $this->assertSame(2, $usage['active_keys']);
        $this->assertSame(510000, $usage['character_count']);
        $this->assertSame(1000000, $usage['character_limit']);
        $this->assertSame(490000, $usage['remaining']);
    }
}
