<?php

namespace Tests\Feature;

use App\Jobs\RefreshImdbRatingsJob;
use App\Models\MediaItem;
use App\Services\ImdbScraperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImdbRatingRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_imdb_ratings_uses_dataset_and_falls_back_to_pool(): void
    {
        $tsv = "tconst\taverageRating\tnumVotes\n"
            ."tt0822854\t7.2\t350000\n"
            ."tt0903747\t9.5\t2200000\n";
        $gz = gzencode($tsv);

        Http::fake([
            'https://datasets.imdbws.com/title.ratings.tsv.gz' => Http::response($gz, 200),
            'https://v3-cinemeta.strem.io/meta/movie/tt9999999.json' => Http::response([
                'meta' => [
                    'name' => 'Fallback Movie',
                    'imdbRating' => '6.8',
                    'trailers' => [['source' => 'abc123XYZ90']],
                ],
            ], 200),
        ]);

        $inDataset = MediaItem::create([
            'title' => 'Shooter',
            'slug' => 'shooter',
            'imdb_id' => 'tt0822854',
            'type' => 'movie',
            'imdb_rating' => 7.0,
            'original_title' => 'Shooter',
            'trailer_url' => 'https://www.youtube.com/watch?v=existing',
        ]);

        $series = MediaItem::create([
            'title' => 'Breaking Bad',
            'slug' => 'breaking-bad',
            'imdb_id' => 'TT0903747',
            'type' => 'series',
            'imdb_rating' => 9.5,
            'original_title' => 'Breaking Bad',
            'trailer_url' => 'https://www.youtube.com/watch?v=existing2',
        ]);

        $missingFromDataset = MediaItem::create([
            'title' => 'Fallback Movie',
            'slug' => 'fallback-movie',
            'imdb_id' => 'tt9999999',
            'type' => 'movie',
            'imdb_rating' => 0.0,
        ]);

        (new RefreshImdbRatingsJob)->handle(app(ImdbScraperService::class));

        $this->assertSame(7.2, $inDataset->fresh()->imdb_rating);
        $this->assertSame(9.5, $series->fresh()->imdb_rating);
        $this->assertSame(6.8, $missingFromDataset->fresh()->imdb_rating);
        $this->assertSame('Fallback Movie', $missingFromDataset->fresh()->original_title);
        $this->assertSame('https://www.youtube.com/watch?v=abc123XYZ90', $missingFromDataset->fresh()->trailer_url);

        $status = Cache::get(RefreshImdbRatingsJob::CACHE_KEY);
        $this->assertSame('done', $status['status']);
        $this->assertSame(3, $status['processed']);
        $this->assertSame(3, $status['updated']);
        $this->assertSame(0, $status['failed']);
    }

    public function test_fetch_ratings_batch_recovers_when_dataset_download_fails(): void
    {
        Http::fake([
            'https://datasets.imdbws.com/title.ratings.tsv.gz' => Http::response('', 503),
            'https://v3-cinemeta.strem.io/meta/movie/tt0822854.json' => Http::response([
                'meta' => ['imdbRating' => '7.2'],
            ], 200),
            'https://v3-cinemeta.strem.io/meta/series/tt0903747.json' => Http::response([
                'meta' => ['imdbRating' => '9.5'],
            ], 200),
        ]);

        $ratings = app(ImdbScraperService::class)->fetchRatingsBatch([
            'tt0822854' => 'movie',
            'tt0903747' => 'series',
        ]);

        $this->assertSame([
            'tt0822854' => 7.2,
            'tt0903747' => 9.5,
        ], $ratings);
    }

    public function test_fetch_by_id_falls_back_to_dataset_when_rating_is_missing(): void
    {
        $tsv = "tconst\taverageRating\tnumVotes\n"
            ."tt37510326\t6.5\t1200\n";
        $gz = gzencode($tsv);

        Http::fake([
            'https://www.imdb.com/title/tt37510326/*' => Http::response('', 202),
            'https://v3.sg.media-imdb.com/suggestion/t/tt37510326.json' => Http::response([
                'd' => [[
                    'id' => 'tt37510326',
                    'l' => 'The Social Reckoning',
                    'qid' => 'movie',
                    'y' => 2026,
                ]],
            ], 200),
            'https://datasets.imdbws.com/title.ratings.tsv.gz' => Http::response($gz, 200),
            '*' => Http::response('', 404),
        ]);

        $data = app(ImdbScraperService::class)->fetchById('tt37510326');

        $this->assertSame(6.5, $data['imdb_rating']);
    }
}
