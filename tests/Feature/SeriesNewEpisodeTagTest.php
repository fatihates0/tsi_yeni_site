<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SeriesNewEpisodeTagTest extends TestCase
{
    use RefreshDatabase;

    private function createSeries(string $slug, Carbon $createdAt): MediaItem
    {
        $media = MediaItem::create([
            'slug' => $slug,
            'type' => 'series',
            'title' => ucfirst($slug),
            'status' => 'published',
        ]);
        $media->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->saveQuietly();

        return $media;
    }

    private function addDoneTrack(MediaItem $media, int $season, int $episode, Carbon $at): AudioTrack
    {
        $this->travelTo($at);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => "S{$season}E{$episode}",
            'season_number' => $season,
            'episode_number' => $episode,
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'file_name' => "s{$season}e{$episode}.eac3",
            'probe_status' => 'done',
        ]);
        $this->travelBack();

        return $track;
    }

    public function test_initial_season_and_under_five_days_do_not_trigger_new_episode(): void
    {
        $day0 = Carbon::parse('2026-12-01 12:00:00');
        $series = $this->createSeries('old-series', $day0);

        $this->addDoneTrack($series, 1, 1, $day0);
        $this->addDoneTrack($series, 1, 2, $day0->copy()->addHours(2));

        $series->refresh();
        $this->assertFalse($series->has_new_episode);
        $this->assertNull($series->new_episode_at);
        $this->assertNull($series->bumped_at);

        // 4 days later (< 5 days): still should not trigger.
        $this->addDoneTrack($series, 1, 3, $day0->copy()->addDays(4));
        $series->refresh();

        $this->assertFalse($series->has_new_episode);
        $this->assertNull($series->new_episode_at);
        $this->assertNull($series->bumped_at);
    }

    public function test_season_batch_after_five_days_shows_tag_for_two_days_and_keeps_top_sort(): void
    {
        $this->actingAs(User::factory()->create());

        $day0 = Carbon::parse('2026-12-01 12:00:00');
        $oldSeries = $this->createSeries('older-series', $day0);
        $this->addDoneTrack($oldSeries, 1, 1, $day0);

        $newerSeries = $this->createSeries('newer-series', $day0->copy()->addDays(2));
        $this->addDoneTrack($newerSeries, 1, 1, $day0->copy()->addDays(2));

        // 6 days after oldSeries's last track, upload Season 2 (multiple episodes).
        $season2Start = $day0->copy()->addDays(6);
        $this->addDoneTrack($oldSeries, 2, 1, $season2Start);
        $this->addDoneTrack($oldSeries, 2, 2, $season2Start->copy()->addMinutes(10));
        $this->addDoneTrack($oldSeries, 2, 3, $season2Start->copy()->addMinutes(20));

        $oldSeries->refresh();
        $this->assertTrue($oldSeries->new_episode_at->equalTo($season2Start));
        $this->assertTrue($oldSeries->bumped_at->equalTo($season2Start));
        $this->assertTrue($oldSeries->last_track_at->equalTo($season2Start->copy()->addMinutes(20)));

        // Within 2 days: tag is visible and oldSeries is bumped above newerSeries.
        $this->travelTo($season2Start->copy()->addDay());
        $res = $this->getJson('/api/media?type=series&sort=latest');
        $res->assertOk();
        $data = $res->json('data');
        $this->assertSame('older-series', $data[0]['slug']);
        $this->assertTrue($data[0]['has_new_episode']);
        $this->assertSame('newer-series', $data[1]['slug']);
        $this->assertFalse($data[1]['has_new_episode']);

        // After 2 days + 1 minute: tag disappears, but top position remains!
        $this->travelTo($season2Start->copy()->addDays(2)->addMinute());
        $resAfter = $this->getJson('/api/media?type=series&sort=latest');
        $resAfter->assertOk();
        $dataAfter = $resAfter->json('data');
        $this->assertSame('older-series', $dataAfter[0]['slug']);
        $this->assertFalse($dataAfter[0]['has_new_episode']);
        $this->travelBack();
    }

    public function test_movies_never_get_new_episode_tag(): void
    {
        $day0 = Carbon::parse('2026-12-01 12:00:00');
        $movie = MediaItem::create([
            'slug' => 'test-movie',
            'type' => 'movie',
            'title' => 'Test Movie',
            'status' => 'published',
        ]);

        $this->addDoneTrack($movie, 1, 1, $day0);
        $this->addDoneTrack($movie, 1, 1, $day0->copy()->addDays(10));

        $movie->refresh();
        $this->assertFalse($movie->has_new_episode);
        $this->assertNull($movie->new_episode_at);
        $this->assertNull($movie->bumped_at);
    }
}
