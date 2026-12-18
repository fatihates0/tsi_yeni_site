<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrackSubtitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_series_uploads_match_subtitles_to_audio_in_either_order(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $series = MediaItem::create(['slug' => 'episode-matching', 'type' => 'series', 'title' => 'Episode Matching', 'status' => 'published']);
        $audioUrl = "/api/admin/media/{$series->id}/tracks";
        $subtitleUrl = "/api/admin/media/{$series->id}/subtitles";

        $otherSeason = $this->post($audioUrl, ['file' => UploadedFile::fake()->create('Series.S02E01.ac3')])
            ->assertCreated()->json('data.0.id');

        $pending = $this->post($subtitleUrl, ['file' => UploadedFile::fake()->create('Series.S01E01.Forced.srt')])
            ->assertCreated()->assertJsonPath('data.audio_track_id', null)->json('data');
        Storage::disk('local')->assertExists($pending['file_path']);
        $this->getJson('/api/admin/media?search=Episode%20Matching')
            ->assertOk()->assertJsonPath('data.0.pending_subtitles.0.id', $pending['id']);
        $this->get("/api/subtitles/{$pending['id']}/stream")->assertNotFound();

        $trackId = $this->post($audioUrl, ['file' => UploadedFile::fake()->create('Series.S01E01.ac3')])
            ->assertCreated()->json('data.0.id');
        $this->assertDatabaseHas('track_subtitles', [
            'id' => $pending['id'],
            'audio_track_id' => $trackId,
            'file_name' => 'Series.S01E01.Forced.srt',
        ]);
        AudioTrack::findOrFail($trackId)->update(['probe_status' => 'done']);
        $this->get("/api/subtitles/{$pending['id']}/stream")
            ->assertOk()->assertDownload('Series.S01E01.Forced.srt');
        AudioTrack::findOrFail($trackId)->update(['file_name' => 'Episode.Matching.S01E01.640Kbps.TR.Audio.TSI.ac3']);
        $this->get("/api/subtitles/{$pending['id']}/stream")
            ->assertOk()->assertDownload('Episode.Matching.S01E01.Forced.640Kbps.TR.Audio.TSI.srt');
        Storage::disk('local')->assertExists($pending['file_path']);

        $this->post($subtitleUrl, [
            'file' => UploadedFile::fake()->create('Turkish.ass'),
            'season_number' => 2,
            'episode_number' => 1,
        ])->assertCreated()->assertJsonPath('data.audio_track_id', $otherSeason)
            ->assertJsonPath('data.file_name', 'Series.S02E01.ass');

        $this->getJson('/api/admin/media?search=Episode%20Matching')
            ->assertOk()->assertJsonCount(0, 'data.0.pending_subtitles');
        $this->post($subtitleUrl, ['file' => UploadedFile::fake()->create('Turkish.srt')])
            ->assertUnprocessable();
    }

    public function test_movie_subtitle_naming_without_and_with_forced(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $movie = MediaItem::create([
            'slug' => 'blade-runner-2049',
            'type' => 'movie',
            'title' => 'Blade Runner 2049',
            'release_year' => 2017,
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $movie->id,
            'title' => '5.1 EAC3 (640 kbps)',
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_name' => 'Blade.Runner.2049.2017.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.eac3',
            'file_path' => 'files/media-1/Blade.Runner.2049.2017.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.eac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $normalSub = UploadedFile::fake()->create('Turkish.Full.srt', 10);
        $forcedSub = UploadedFile::fake()->create('Turkish.Forced.srt', 10);

        $normalRes = $this->actingAs($admin)->post("/api/admin/tracks/{$track->id}/subtitles", [
            'files' => [$normalSub],
        ]);
        $normalRes->assertCreated()
            ->assertJsonPath('data.0.is_forced', false)
            ->assertJsonPath('data.0.file_name', 'Blade.Runner.2049.2017.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.srt');

        $forcedRes = $this->actingAs($admin)->post("/api/admin/tracks/{$track->id}/subtitles", [
            'files' => [$forcedSub],
        ]);
        $forcedRes->assertCreated()
            ->assertJsonPath('data.0.is_forced', true)
            ->assertJsonPath('data.0.file_name', 'Blade.Runner.2049.2017.Forced.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.srt');

        $subtitleId = $forcedRes->json('data.0.id');
        $this->actingAs($admin)->deleteJson("/api/admin/subtitles/{$subtitleId}")
            ->assertOk();

        $this->assertDatabaseMissing('track_subtitles', ['id' => $subtitleId]);
    }

    public function test_series_subtitle_naming_places_forced_after_season_and_episode(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $series = MediaItem::create([
            'slug' => 'breaking-bad',
            'type' => 'series',
            'title' => 'Breaking Bad',
            'release_year' => 2008,
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $series->id,
            'title' => '5.1 EAC3 (640 kbps)',
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'file_name' => 'Breaking.Bad.S01E01.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.eac3',
            'file_path' => 'files/media-2/Breaking.Bad.S01E01.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.eac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $normalSub = UploadedFile::fake()->create('S01E01.Turkish.ass', 10);
        $forcedSub = UploadedFile::fake()->create('S01E01.FORCED.srt', 10);

        $this->actingAs($admin)->post("/api/admin/tracks/{$track->id}/subtitles", [
            'files' => [$normalSub, $forcedSub],
        ])->assertCreated()
            ->assertJsonPath('data.0.is_forced', false)
            ->assertJsonPath('data.0.file_name', 'Breaking.Bad.S01E01.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.ass')
            ->assertJsonPath('data.1.is_forced', true)
            ->assertJsonPath('data.1.file_name', 'Breaking.Bad.S01E01.Forced.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.srt');

        $track->update(['file_name' => 'Breaking.Bad.S01E01.768Kbps.TR.Audio.TSI.eac3']);
        $this->assertDatabaseHas('track_subtitles', [
            'audio_track_id' => $track->id,
            'is_forced' => true,
            'file_name' => 'Breaking.Bad.S01E01.Forced.768Kbps.TR.Audio.TSI.srt',
        ]);
        $track->update(['file_name' => 'Breaking.Bad.S01E01.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.eac3']);

        $detailRes = $this->getJson("/api/media/{$series->slug}");
        $detailRes->assertOk()
            ->assertJsonCount(2, 'data.tracks.0.subtitles')
            ->assertJsonPath('data.tracks.0.subtitles.0.file_name', 'Breaking.Bad.S01E01.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.ass')
            ->assertJsonPath('data.tracks.0.subtitles.1.file_name', 'Breaking.Bad.S01E01.Forced.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.srt');

        $subId = $detailRes->json('data.tracks.0.subtitles.0.id');
        $this->get("/api/subtitles/{$subId}/stream")->assertOk();
    }

    public function test_subtitle_upload_rejects_disallowed_extensions(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $movie = MediaItem::create([
            'slug' => 'normal-2025',
            'type' => 'movie',
            'title' => 'Normal',
            'release_year' => 2025,
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $movie->id,
            'title' => '5.1 AC3',
            'codec' => 'AC3',
            'channels' => '5.1',
            'bitrate' => '448 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '24.000 FPS',
            'file_name' => 'Normal.2025.448Kbps.24Fps.6Ch.AC3.TR.Audio.TSI.ac3',
            'file_path' => 'files/media-3/Normal.2025.448Kbps.24Fps.6Ch.AC3.TR.Audio.TSI.ac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $badFile = UploadedFile::fake()->create('audio.mp3', 10);
        $this->actingAs($admin)->postJson("/api/admin/tracks/{$track->id}/subtitles", [
            'files' => [$badFile],
        ])->assertStatus(422)
            ->assertJson([
                'message' => 'Desteklenmeyen altyazı uzantısı (.mp3). Desteklenenler: SRT, ASS, SSA, VTT.',
            ]);
    }
}
