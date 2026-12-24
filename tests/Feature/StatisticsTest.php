<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_statistics_endpoint_returns_accurate_archive_metrics(): void
    {
        Cache::flush();
        $this->actingAs(User::factory()->create());

        $movie = MediaItem::create([
            'slug' => 'test-movie',
            'type' => 'movie',
            'title' => 'Test Movie',
            'status' => 'published',
            'genres' => ['Aksiyon', 'Bilim Kurgu'],
            'imdb_rating' => 8.0,
            'download_count' => 12,
        ]);

        $series = MediaItem::create([
            'slug' => 'test-series',
            'type' => 'series',
            'title' => 'Test Series',
            'status' => 'published',
            'genres' => ['Dram', 'Aksiyon'],
            'imdb_rating' => 9.0,
            'download_count' => 8,
        ]);

        MediaItem::create([
            'slug' => 'coming-soon-movie',
            'type' => 'movie',
            'title' => 'Coming Soon',
            'status' => 'coming_soon',
        ]);

        $movieTrack = AudioTrack::create([
            'media_item_id' => $movie->id,
            'title' => 'Movie Track 1',
            'codec' => 'EAC3',
            'channels' => '5.1',
            'fps' => '23.976 FPS',
            'audio_source' => 'Netflix',
            'file_name' => 'movie.eac3',
            'file_size_text' => '512 MB',
            'duration_minutes' => 120,
            'probe_status' => 'done',
        ]);

        $seriesTrack = AudioTrack::create([
            'media_item_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Series S01E01',
            'codec' => 'AC3',
            'channels' => '5.1',
            'fps' => '23.976 FPS',
            'audio_source' => 'BluRay',
            'file_name' => 'series.ac3',
            'file_size_text' => '1 GB',
            'duration_minutes' => 45,
            'probe_status' => 'done',
        ]);

        AudioTrack::create([
            'media_item_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 2,
            'title' => 'Series S01E02',
            'codec' => 'AC3',
            'channels' => '2.0',
            'fps' => '25.000 FPS',
            'audio_source' => 'TV',
            'file_name' => 'series2.ac3',
            'file_size_text' => '256 MB',
            'duration_minutes' => 50,
            'probe_status' => 'done',
        ]);

        // Pending track should not be counted
        AudioTrack::create([
            'media_item_id' => $movie->id,
            'title' => 'Pending Track',
            'codec' => 'DTS',
            'file_name' => 'pending.dts',
            'probe_status' => 'pending',
        ]);

        TrackSubtitle::create([
            'audio_track_id' => $movieTrack->id,
            'media_item_id' => $movie->id,
            'file_name' => 'movie.forced.srt',
            'original_file_name' => 'movie.forced.srt',
            'file_path' => 'files/movie.forced.srt',
            'extension' => 'srt',
            'is_forced' => true,
            'file_size_text' => '100 KB',
        ]);

        TrackSubtitle::create([
            'audio_track_id' => $movieTrack->id,
            'media_item_id' => $movie->id,
            'file_name' => 'movie.srt',
            'original_file_name' => 'movie.srt',
            'file_path' => 'files/movie.srt',
            'extension' => 'srt',
            'is_forced' => false,
            'file_size_text' => '200 KB',
        ]);

        TrackSubtitle::create([
            'audio_track_id' => $seriesTrack->id,
            'media_item_id' => $series->id,
            'file_name' => 'series.forced.ass',
            'original_file_name' => 'series.forced.ass',
            'file_path' => 'files/series.forced.ass',
            'extension' => 'ass',
            'is_forced' => true,
            'file_size_text' => '300 KB',
        ]);

        $response = $this->getJson('/api/statistics')->assertOk();

        $response->assertJsonPath('data.media.total_published', 2)
            ->assertJsonPath('data.media.movies', 1)
            ->assertJsonPath('data.media.series', 1)
            ->assertJsonPath('data.media.documentaries', 0)
            ->assertJsonPath('data.media.coming_soon', 1)
            ->assertJsonPath('data.media.avg_imdb_rating', 8.5)
            ->assertJsonPath('data.audio.total_tracks', 3)
            ->assertJsonPath('data.audio.by_media_type.movie', 1)
            ->assertJsonPath('data.audio.by_media_type.series', 2)
            ->assertJsonPath('data.audio.by_media_type.documentary', 0)
            ->assertJsonPath('data.audio.distinct_extensions_count', 2)
            ->assertJsonPath('data.audio.total_duration_minutes', 215)
            ->assertJsonPath('data.subtitles.total', 3)
            ->assertJsonPath('data.subtitles.forced', 2)
            ->assertJsonPath('data.subtitles.normal', 1)
            ->assertJsonPath('data.subtitles.distinct_extensions_count', 2);

        $firstGeneratedAt = $response->json('data.generated_at');
        $this->assertNotEmpty($firstGeneratedAt);

        // Creating another movie should NOT change the cached statistics on page refresh.
        MediaItem::create([
            'slug' => 'uncached-movie',
            'type' => 'movie',
            'title' => 'Uncached Movie',
            'status' => 'published',
        ]);

        $this->getJson('/api/statistics')
            ->assertOk()
            ->assertJsonPath('data.media.movies', 1)
            ->assertJsonPath('data.generated_at', $firstGeneratedAt);

        // Running the hourly refresh command updates the cache.
        $this->artisan('statistics:refresh')->assertSuccessful();

        $this->getJson('/api/statistics')
            ->assertOk()
            ->assertJsonPath('data.media.movies', 2);
    }
}
