<?php

namespace Tests\Feature;

use App\Jobs\BuildSeasonArchive;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\ExternalStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogQualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_season_selector_preserves_the_exact_files_used_for_zip(): void
    {
        Storage::fake('local');
        Queue::fake();
        $series = MediaItem::create([
            'title' => 'Test dizisi',
            'slug' => 'test-dizisi',
            'imdb_id' => 'tt1234567',
            'type' => 'series',
        ]);
        $first = $this->track($series, ['episode_number' => 1, 'file_path' => 'a.ac3']);
        $second = $this->track($series, ['episode_number' => 1, 'file_path' => 'b.ac3']);
        $this->track($series, ['episode_number' => 3, 'probe_status' => 'pending', 'file_path' => 'pending.ac3']);
        $this->track($series, ['episode_number' => 4, 'file_path' => 'missing.ac3']);
        Storage::disk('local')->put('a.ac3', 'first');
        Storage::disk('local')->put('b.ac3', 'second');

        $this->getJson('/api/media/test-dizisi')->assertOk()
            ->assertJsonMissingPath('season_coverage')
            ->assertJsonCount(1, 'seasons')
            ->assertJsonPath('seasons.0.archive_track_ids', [$first->id, $second->id]);

        $url = "/api/media/{$series->id}/seasons/1/zip";
        $this->actingAs(User::factory()->create())->postJson($url, ['track_ids' => [$first->id]])->assertConflict();
        $queued = $this->postJson($url, ['track_ids' => [$first->id, $second->id]])->assertAccepted();
        $this->postJson($url, ['track_ids' => [$first->id, $second->id]])->assertAccepted();
        $job = Queue::pushed(BuildSeasonArchive::class)->sole();
        $job->handle(app(ExternalStorageService::class));
        Storage::disk('local')->assertExists('compress/tt1234567/test-dizisi_S01_TR_Pack.zip');
        $status = $this->getJson($queued->json('status_url'))->assertJsonPath('status', 'ready');
        $this->get($status->json('download_url'))->assertDownload('test-dizisi_S01_TR_Pack.zip');
    }

    public function test_publish_review_checks_imdb_ready_audio_and_episode_number(): void
    {
        Storage::fake('local');
        $series = MediaItem::create(['title' => 'Test dizisi', 'slug' => 'test-dizisi', 'type' => 'series']);
        $track = $this->track($series, ['episode_number' => 10, 'episode_code' => 'S01E02', 'file_name' => 'S01E10.ac3', 'file_path' => 'absent.ac3']);
        $admin = User::factory()->create(['role' => 'admin']);

        $result = $this->actingAs($admin)->postJson('/api/admin/media/readiness', [
            'media_id' => $series->id,
            'type' => 'series',
        ])->assertOk();
        $this->assertSame(['imdb', 'no_ready_audio', 'episode_number'], array_column($result->json('warnings'), 'code'));
        $result->assertJsonPath('warnings.2.files', [$track->file_name]);
    }

    public function test_track_issue_keeps_file_context_even_if_track_is_removed(): void
    {
        $media = MediaItem::create(['title' => 'Test', 'slug' => 'test']);
        $track = $this->track($media, ['file_name' => 'version.ac3', 'episode_code' => 'S01E02']);
        $user = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($user)->getJson("/api/support/tracks/{$track->id}")->assertJsonPath('data.file_name', 'version.ac3');
        $this->postJson('/api/support', [
            'title' => 'Senkron sorunu',
            'description' => 'İkinci bölümde ses gecikiyor.',
            'audio_track_id' => $track->id,
            'audio_issue' => 'sync',
        ])->assertCreated()->assertJsonPath('data.audio_track_context.episode', 'S01E02');

        $request = SupportRequest::firstOrFail();
        $track->delete();

        $this->actingAs($admin)->getJson("/api/admin/requests/{$request->uuid}")->assertOk()
            ->assertJsonPath('data.audio_track_id', null)
            ->assertJsonPath('data.audio_track_context.file_name', 'version.ac3');
    }

    private function track(MediaItem $media, array $attributes): AudioTrack
    {
        return $media->tracks()->create(array_merge([
            'title' => 'Ses sürümü',
            'season_number' => 1,
            'probe_status' => 'done',
        ], $attributes));
    }
}
