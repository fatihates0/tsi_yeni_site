<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\GatewayClientService;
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
        $this->assertSame("files/media-{$series->id}/subtitles/S01E01.Forced.srt", $pending['file_path']);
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
            'file_path' => "files/media-{$series->id}/subtitles/Series.S01E01.Forced.srt",
        ]);
        Storage::disk('local')->assertMissing($pending['file_path']);
        Storage::disk('local')->assertExists("files/media-{$series->id}/subtitles/Series.S01E01.Forced.srt");
        AudioTrack::findOrFail($trackId)->update(['probe_status' => 'done']);
        $this->get("/api/subtitles/{$pending['id']}/stream")
            ->assertOk()->assertDownload('Series.S01E01.Forced.srt');
        AudioTrack::findOrFail($trackId)->update(['file_name' => 'Episode.Matching.S01E01.640Kbps.TR.Audio.TSI.ac3']);
        $this->get("/api/subtitles/{$pending['id']}/stream")
            ->assertOk()->assertDownload('Episode.Matching.S01E01.Forced.640Kbps.TR.Audio.TSI.srt');
        Storage::disk('local')->assertExists("files/media-{$series->id}/subtitles/Episode.Matching.S01E01.Forced.640Kbps.TR.Audio.TSI.srt");

        $this->post($subtitleUrl, [
            'file' => UploadedFile::fake()->create('Turkish.ass'),
            'season_number' => 2,
            'episode_number' => 1,
        ])->assertCreated()->assertJsonPath('data.audio_track_id', $otherSeason)
            ->assertJsonPath('data.file_name', 'Series.S02E01.ass')
            ->assertJsonPath('data.file_path', "files/media-{$series->id}/subtitles/Series.S02E01.ass");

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
            ->assertJsonPath('data.0.file_path', "files/media-{$movie->id}/subtitles/Blade.Runner.2049.2017.640Kbps.23Fps.6Ch.EAC3.BluRay.TR.Audio.TSI.srt")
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

    public function test_subtitle_uploads_do_not_overwrite_files_with_the_same_name(): void
    {
        Storage::fake('local');
        $series = MediaItem::create(['slug' => 'series-collisions', 'type' => 'series', 'title' => 'Series', 'imdb_id' => 'tt0903747']);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = "/api/admin/media/{$series->id}/subtitles";

        $first = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('Series.S02E01.srt', 'first')])->assertCreated()->json('data');
        $second = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('Series.S02E01.srt', 'second')])->assertCreated()->json('data');

        $this->assertSame('files/tt0903747/subtitles/S02E01.srt', $first['file_path']);
        $this->assertSame('files/tt0903747/subtitles/S02E01.2.srt', $second['file_path']);
        $this->assertSame('S02E01.2.srt', $second['file_name']);
        $this->assertSame('first', Storage::disk('local')->get($first['file_path']));
        $this->assertSame('second', Storage::disk('local')->get($second['file_path']));
    }

    public function test_pending_subtitle_is_renamed_on_its_remote_server_when_audio_is_matched(): void
    {
        Storage::fake('local');
        $series = MediaItem::create(['slug' => 'remote-series', 'type' => 'series', 'title' => 'Series', 'imdb_id' => 'tt0903747']);
        $gateway = GatewayServer::create([
            'name' => 'GW Disk',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
            'last_heartbeat_at' => now(),
        ]);
        $oldPath = 'files/tt0903747/subtitles/S02E01.Forced.srt';
        $newPath = 'files/tt0903747/subtitles/Series.S02E01.Forced.srt';
        $gateways = $this->partialMock(GatewayClientService::class);
        $gateways->shouldReceive('existsBatch')->twice()->andReturn(['results' => []]);
        $gateways->shouldReceive('uploadFile')->once()->withArgs(fn ($target, $temp, $key) => $target->id === $gateway->id && $key === $oldPath)
            ->andReturn(['ok' => true]);
        $gateways->shouldReceive('renameFile')->once()->withArgs(fn ($target, $payload) => $target->id === $gateway->id && ($payload['old_path'] ?? null) === $oldPath && ($payload['new_path'] ?? null) === $newPath)
            ->andReturn(['ok' => true]);

        $subtitle = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post("/api/admin/media/{$series->id}/subtitles", ['file' => UploadedFile::fake()->create('Series.S02E01.Forced.srt')])
            ->assertCreated()->json('data');
        $track = AudioTrack::create([
            'media_item_id' => $series->id,
            'title' => 'Series S02E01', 'codec' => 'AC3', 'channels' => '2.0', 'bitrate' => '224 kbps', 'sample_rate' => '48 kHz',
            'file_name' => 'Series.S02E01.ac3', 'file_path' => 'files/tt0903747/Series.S02E01.ac3',
            'season_number' => 2, 'episode_number' => 1, 'episode_code' => 'S02E01', 'probe_status' => 'pending',
        ]);

        $this->assertDatabaseHas('track_subtitles', [
            'id' => $subtitle['id'], 'audio_track_id' => $track->id, 'file_name' => 'Series.S02E01.Forced.srt',
            'file_path' => $newPath,
        ]);
    }

    public function test_failed_remote_rename_preserves_the_original_subtitle_path_and_name(): void
    {
        Storage::fake('local');
        $series = MediaItem::create(['slug' => 'remote-error', 'type' => 'series', 'title' => 'Series', 'imdb_id' => 'tt0903747']);
        $gateway = GatewayServer::create([
            'name' => 'GW Disk',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
            'last_heartbeat_at' => now(),
        ]);
        $subtitle = TrackSubtitle::create([
            'media_item_id' => $series->id, 'gateway_server_id' => $gateway->id, 'season_number' => 2, 'episode_number' => 1,
            'file_name' => 'S02E01.srt', 'original_file_name' => 'S02E01.srt', 'file_path' => 'files/tt0903747/subtitles/S02E01.srt',
            'extension' => 'srt', 'is_forced' => false,
        ]);
        $gateways = $this->partialMock(GatewayClientService::class);
        $gateways->shouldReceive('existsBatch')->once()->andReturn(['results' => []]);
        $gateways->shouldReceive('renameFile')->once()->andThrow(new \RuntimeException('Rename failed'));

        $track = AudioTrack::create([
            'media_item_id' => $series->id,
            'title' => 'Series S02E01', 'codec' => 'AC3', 'channels' => '2.0', 'bitrate' => '224 kbps', 'sample_rate' => '48 kHz',
            'file_name' => 'Series.S02E01.ac3', 'file_path' => 'files/tt0903747/Series.S02E01.ac3',
            'season_number' => 2, 'episode_number' => 1, 'episode_code' => 'S02E01', 'probe_status' => 'pending',
        ]);

        $this->assertDatabaseHas('track_subtitles', [
            'id' => $subtitle->id, 'audio_track_id' => $track->id, 'file_name' => 'S02E01.srt', 'file_path' => 'files/tt0903747/subtitles/S02E01.srt',
        ]);
    }

    public function test_renaming_audio_does_not_move_a_subtitle_file_shared_by_another_record(): void
    {
        Storage::fake('local');
        $movie = MediaItem::create(['slug' => 'shared-subtitle', 'type' => 'movie', 'title' => 'Movie', 'imdb_id' => 'tt1234567']);
        $track = AudioTrack::create([
            'media_item_id' => $movie->id, 'title' => 'Movie', 'codec' => 'AC3', 'channels' => '2.0',
            'bitrate' => '224 kbps', 'sample_rate' => '48 kHz', 'file_name' => 'Movie.ac3', 'file_path' => 'files/tt1234567/Movie.ac3',
        ]);
        $path = 'files/tt1234567/subtitles/Movie.srt';
        Storage::disk('local')->put($path, 'subtitle');
        $data = [
            'audio_track_id' => $track->id, 'file_name' => 'Movie.srt', 'original_file_name' => 'Movie.srt',
            'file_path' => $path, 'extension' => 'srt', 'is_forced' => false,
        ];
        $first = TrackSubtitle::create($data);
        $second = TrackSubtitle::create($data);

        $track->update(['file_name' => 'Movie.New.ac3']);

        Storage::disk('local')->assertExists($path);
        Storage::disk('local')->assertMissing('files/tt1234567/subtitles/Movie.New.srt');
        $this->assertSame($path, $first->fresh()->file_path);
        $this->assertSame($path, $second->fresh()->file_path);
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

    public function test_movie_subtitles_are_rejected_as_audio_and_matched_by_release_stem(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $movie = MediaItem::create([
            'slug' => 'spider-man-homecoming',
            'type' => 'movie',
            'title' => 'Spider-Man: Homecoming',
            'release_year' => 2017,
        ]);

        $otherTrack = AudioTrack::create([
            'media_item_id' => $movie->id,
            'title' => '5.1 E-AC3 (640 kbps)',
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_name' => 'Spider-Man.Homecoming.2017.640Kbps.23Fps.6Ch.E-AC3.WEB-DL.TR.Audio.TSI.eac3',
            'file_path' => 'files/media-1/Spider-Man.Homecoming.2017.640Kbps.23Fps.6Ch.E-AC3.WEB-DL.TR.Audio.TSI.eac3',
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $targetName = 'Spider-Man.Homecoming.2017.4134Kbps.23Fps.8Ch.DTS-HD.MA.Bluray.Restruction.TR.Audio.TSI';
        $targetTrack = AudioTrack::create([
            'media_item_id' => $movie->id,
            'title' => "{$targetName}.eac3",
            'codec' => 'EAC3',
            'channels' => '7.1',
            'bitrate' => '4134 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_name' => "{$targetName}.eac3",
            'file_path' => "files/media-1/{$targetName}.eac3",
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $this->actingAs($admin)->postJson("/api/admin/media/{$movie->id}/tracks/presign", [
            'file_name' => "{$targetName}.srt",
        ])->assertStatus(422);

        $this->actingAs($admin)->post("/api/admin/media/{$movie->id}/tracks", [
            'file' => UploadedFile::fake()->create("{$targetName}.srt", 10),
        ])->assertStatus(422);

        $this->actingAs($admin)->post("/api/admin/media/{$movie->id}/subtitles", [
            'file' => UploadedFile::fake()->create("{$targetName}.srt", 10),
        ])->assertCreated()
            ->assertJsonPath('data.audio_track_id', $targetTrack->id)
            ->assertJsonPath('data.is_forced', false);

        $this->actingAs($admin)->post("/api/admin/media/{$movie->id}/subtitles", [
            'file' => UploadedFile::fake()->create('Spider-Man.Homecoming.2017.Forced.4134Kbps.23Fps.8Ch.DTS-HD.MA.Bluray.Restruction.TR.Audio.TSI.srt', 10),
        ])->assertCreated()
            ->assertJsonPath('data.audio_track_id', $targetTrack->id)
            ->assertJsonPath('data.is_forced', true);

        $this->actingAs($admin)->post("/api/admin/media/{$movie->id}/subtitles", [
            'file' => UploadedFile::fake()->create('Unrelated.Release.Name.srt', 10),
        ])->assertStatus(422);

        // Even after analysis renames the track's file_name, explicit audio_track_id from the upload batch still matches it
        $targetTrack->update([
            'title' => '7.1 E-AC3 (4134 kbps)',
            'file_name' => 'The.Social.Reckoning.2026.4134Kbps.23Fps.8Ch.EAC3.BluRay.TR.Audio.TSI.eac3',
        ]);
        $this->actingAs($admin)->post("/api/admin/media/{$movie->id}/subtitles", [
            'file' => UploadedFile::fake()->create('Spider-Man.Homecoming.2017.Forced.4134Kbps.23Fps.8Ch.DTS-HD.MA.Bluray.Restruction.TR.Audio.TSI.srt', 10),
            'audio_track_id' => $targetTrack->id,
        ])->assertCreated()
            ->assertJsonPath('data.audio_track_id', $targetTrack->id)
            ->assertJsonPath('data.file_name', 'The.Social.Reckoning.2026.Forced.4134Kbps.23Fps.8Ch.EAC3.BluRay.TR.Audio.TSI.2.srt');

        $this->assertDatabaseMissing('audio_tracks', [
            'media_item_id' => $movie->id,
            'codec' => 'SRT',
        ]);
        $this->assertCount(0, $otherTrack->subtitles()->get());
    }

    public function test_documentary_subtitles_work_without_and_with_episode_codes(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $filmDoc = MediaItem::create([
            'slug' => 'monkey-kingdom',
            'type' => 'documentary',
            'title' => 'Monkey Kingdom',
            'release_year' => 2015,
        ]);

        $filmStem = 'Monkey.Kingdom.2015.256Kbps.23Fps.6Ch.E-AC3.HBOMax.TR.Audio.TSI';
        $filmTrack = AudioTrack::create([
            'media_item_id' => $filmDoc->id,
            'title' => "{$filmStem}.eac3",
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '256 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_name' => "{$filmStem}.eac3",
            'file_path' => "files/media-{$filmDoc->id}/{$filmStem}.eac3",
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $this->actingAs($admin)->post("/api/admin/media/{$filmDoc->id}/subtitles", [
            'file' => UploadedFile::fake()->create("{$filmStem}.srt", 10),
        ])->assertCreated()
            ->assertJsonPath('data.audio_track_id', $filmTrack->id)
            ->assertJsonPath('data.season_number', null)
            ->assertJsonPath('data.episode_number', null)
            ->assertJsonPath('data.file_name', "{$filmStem}.srt");

        $seriesDoc = MediaItem::create([
            'slug' => 'planet-earth',
            'type' => 'documentary',
            'title' => 'Planet Earth',
            'release_year' => 2006,
        ]);

        $epStem = 'Planet.Earth.S01E01.256Kbps.23Fps.6Ch.E-AC3.HBOMax.TR.Audio.TSI';
        $epTrack = AudioTrack::create([
            'media_item_id' => $seriesDoc->id,
            'title' => "{$epStem}.eac3",
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '256 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'season_number' => 1,
            'episode_number' => 1,
            'episode_code' => 'S01E01',
            'file_name' => "{$epStem}.eac3",
            'file_path' => "files/media-{$seriesDoc->id}/{$epStem}.eac3",
            'probe_status' => 'done',
            'probe_progress' => 100,
        ]);

        $this->actingAs($admin)->post("/api/admin/media/{$seriesDoc->id}/subtitles", [
            'file' => UploadedFile::fake()->create("{$epStem}.srt", 10),
        ])->assertCreated()
            ->assertJsonPath('data.audio_track_id', $epTrack->id)
            ->assertJsonPath('data.season_number', 1)
            ->assertJsonPath('data.episode_number', 1)
            ->assertJsonPath('data.file_name', "{$epStem}.srt");
    }
}
