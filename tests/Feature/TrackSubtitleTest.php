<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrackSubtitleTest extends TestCase
{
    use RefreshDatabase;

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
