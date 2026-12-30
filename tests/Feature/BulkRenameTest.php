<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\AudioTrack;
use App\Models\BulkRenameBatch;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BulkRenameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_preview_detects_audio_subtitle_source_mapping_and_conflicts(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        $primeSource = AudioSource::updateOrCreate(
            ['name' => 'Amazon Prime'],
            [
                'file_label' => 'PrimeVideo',
                'matching_keys' => ['amazon', 'amzn', 'prime'],
                'is_active' => true,
                'sort_order' => 50,
            ]
        );

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Movie 2024',
            'slug' => 'movie-2024',
            'release_year' => 2024,
        ]);

        $track1 = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Turkish Audio 1',
            'file_name' => 'Movie.2024.640Kbps.24Fps.6Ch.E-AC3.AMZN.TR.Audio.TSI.eac3',
            'file_path' => 'audio/movie-2024/Movie.2024.640Kbps.24Fps.6Ch.E-AC3.AMZN.TR.Audio.TSI.eac3',
        ]);

        // Existing track that already has PrimeVideo -> will collide with track1
        AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Turkish Audio 2',
            'file_name' => 'Movie.2024.640Kbps.24Fps.6Ch.E-AC3.PrimeVideo.TR.Audio.TSI.eac3',
            'file_path' => 'audio/movie-2024/Movie.2024.640Kbps.24Fps.6Ch.E-AC3.PrimeVideo.TR.Audio.TSI.eac3',
            'audio_source_id' => $primeSource->id,
        ]);

        TrackSubtitle::create([
            'audio_track_id' => $track1->id,
            'media_item_id' => $media->id,
            'extension' => 'srt',
            'original_file_name' => 'Movie.2024.AMZN.TR.srt',
            'file_name' => 'Movie.2024.AMZN.TR.srt',
            'file_path' => 'audio/movie-2024/subtitles/Movie.2024.AMZN.TR.srt',
        ]);

        $response = $this->actingAs($admin)
            ->postJson('/api/admin/bulk-rename/preview', [
                'search' => 'AMZN',
                'replace' => 'PrimeVideo',
                'target_scope' => 'all',
                'sync_source_mapping' => true,
            ])
            ->assertOk();

        $response->assertJsonPath('summary.total_matched', 2)
            ->assertJsonPath('summary.audio_count', 1)
            ->assertJsonPath('summary.subtitle_count', 1)
            ->assertJsonPath('summary.conflict_count', 1)
            ->assertJsonPath('summary.ready_count', 1)
            ->assertJsonPath('source_mapping.to_source.id', $primeSource->id);
    }

    public function test_execute_renames_local_files_updates_database_and_supports_retry(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        $primeSource = AudioSource::updateOrCreate(
            ['name' => 'Amazon Prime'],
            [
                'file_label' => 'PrimeVideo',
                'matching_keys' => ['amazon', 'amzn', 'prime'],
                'is_active' => true,
                'sort_order' => 50,
            ]
        );

        $media = MediaItem::create([
            'type' => 'movie',
            'title' => 'Dune',
            'slug' => 'dune',
            'release_year' => 2024,
        ]);

        $oldAudioPath = 'audio/dune/Movie.2024.640Kbps.24Fps.6Ch.E-AC3.AMZN.TR.Audio.TSI.eac3';
        $newAudioPath = 'audio/dune/Movie.2024.640Kbps.24Fps.6Ch.E-AC3.PrimeVideo.TR.Audio.TSI.eac3';
        Storage::disk('local')->put($oldAudioPath, 'fake-audio-bytes');

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Turkish Audio',
            'file_name' => 'Movie.2024.640Kbps.24Fps.6Ch.E-AC3.AMZN.TR.Audio.TSI.eac3',
            'file_path' => $oldAudioPath,
        ]);

        // Subtitle file intentionally missing on disk first to test failure & retry
        $oldSubPath = 'audio/dune/subtitles/Movie.2024.AMZN.TR.srt';
        $newSubPath = 'audio/dune/subtitles/Movie.2024.PrimeVideo.TR.srt';

        $subtitle = TrackSubtitle::create([
            'audio_track_id' => $track->id,
            'media_item_id' => $media->id,
            'extension' => 'srt',
            'original_file_name' => 'Movie.2024.AMZN.TR.srt',
            'file_name' => 'Movie.2024.AMZN.TR.srt',
            'file_path' => $oldSubPath,
        ]);

        $executeResponse = $this->actingAs($admin)
            ->postJson('/api/admin/bulk-rename/execute', [
                'search' => 'AMZN',
                'replace' => 'PrimeVideo',
                'target_scope' => 'all',
                'sync_source_mapping' => true,
            ])
            ->assertCreated();

        $batchId = $executeResponse->json('data.id');
        $batch = BulkRenameBatch::findOrFail($batchId);

        // Audio succeeded, subtitle failed (missing file)
        $this->assertSame('completed_with_errors', $batch->status);
        $this->assertSame(1, $batch->succeeded_items);
        $this->assertSame(1, $batch->failed_items);

        // Verify audio file moved on disk & DB updated
        Storage::disk('local')->assertMissing($oldAudioPath);
        Storage::disk('local')->assertExists($newAudioPath);

        $freshTrack = $track->fresh();
        $this->assertSame('Movie.2024.640Kbps.24Fps.6Ch.E-AC3.PrimeVideo.TR.Audio.TSI.eac3', $freshTrack->file_name);
        $this->assertSame($newAudioPath, $freshTrack->file_path);
        $this->assertSame($primeSource->id, $freshTrack->audio_source_id);

        // Audit log recorded
        $this->assertTrue(
            AdminAuditLog::where('action', 'admin.bulk_rename.started')
                ->where('target_id', $batchId)
                ->exists()
        );

        // Restore missing subtitle file and retry failed items
        Storage::disk('local')->put($oldSubPath, '1\n00:00:01,000 --> 00:00:02,000\nMerhaba\n');

        $this->actingAs($admin)
            ->postJson("/api/admin/bulk-rename/batches/{$batchId}/retry-failed")
            ->assertOk();

        $batch->refresh();
        $this->assertSame('completed', $batch->status);
        $this->assertSame(2, $batch->succeeded_items);
        $this->assertSame(0, $batch->failed_items);

        Storage::disk('local')->assertMissing($oldSubPath);
        Storage::disk('local')->assertExists($newSubPath);
        $this->assertSame('Movie.2024.PrimeVideo.TR.srt', $subtitle->fresh()->file_name);
    }

    public function test_edition_preview_impact_pagination_and_confirmed_update_renames_files(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_super_admin' => true,
            'admin_status' => 'active',
        ]);

        $edition = AudioEdition::firstOrCreate(
            ['name' => 'Restruction'],
            [
                'filename_position' => 'after_year',
                'matching_keys' => ['restruction'],
                'is_active' => true,
                'sort_order' => 10,
            ]
        );

        $media = MediaItem::create([
            'title' => 'Titanic',
            'slug' => 'titanic-1997',
            'type' => 'movie',
            'release_year' => '1997',
        ]);

        $oldAudioName = 'Titanic.1997.Restruction.640Kbps.23Fps.6Ch.E-AC3.TR.Audio.TSI.ac3';
        $oldSubName = 'Titanic.1997.Restruction.640Kbps.23Fps.6Ch.E-AC3.TR.Audio.TSI.srt';
        $oldAudioPath = "audio/{$media->slug}/{$oldAudioName}";
        $oldSubPath = "subtitles/{$media->slug}/{$oldSubName}";

        Storage::disk('local')->put($oldAudioPath, 'audio-bytes');
        Storage::disk('local')->put($oldSubPath, 'subtitle-bytes');

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => 'Titanic TR',
            'audio_edition_id' => $edition->id,
            'edition' => 'Restruction',
            'bitrate' => '640 Kbps',
            'fps' => '23.976 FPS',
            'channels' => '5.1',
            'codec' => 'E-AC3',
            'file_name' => $oldAudioName,
            'file_path' => $oldAudioPath,
        ]);

        $subtitle = TrackSubtitle::create([
            'audio_track_id' => $track->id,
            'media_item_id' => $media->id,
            'extension' => 'srt',
            'original_file_name' => $oldSubName,
            'file_name' => $oldSubName,
            'file_path' => $oldSubPath,
        ]);

        // Preview with 2 items -> per_page=5 returns page 1 with total=2
        $previewRes = $this->actingAs($admin)
            ->postJson("/api/admin/audio-editions/{$edition->id}/preview-impact", [
                'name' => 'Özel Yapım',
                'filename_position' => 'after_year',
                'page' => 1,
                'per_page' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('summary.old_name', 'Restruction')
            ->assertJsonPath('summary.new_name', 'Özel Yapım')
            ->assertJsonPath('summary.affected_tracks_count', 1)
            ->assertJsonPath('summary.total_files', 2)
            ->assertJsonPath('summary.audio_count', 1)
            ->assertJsonPath('summary.subtitle_count', 1)
            ->assertJsonPath('meta.total', 2);

        $this->assertCount(2, $previewRes->json('items'));
        // Nothing saved yet
        $this->assertSame('Restruction', $edition->fresh()->name);

        // Confirm & update with apply_to_files=1
        $updateRes = $this->actingAs($admin)
            ->putJson("/api/admin/audio-editions/{$edition->id}", [
                'name' => 'Özel Yapım',
                'filename_position' => 'after_year',
                'matching_keys' => 'restruction',
                'is_active' => true,
                'sort_order' => 10,
                'apply_to_files' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Özel Yapım')
            ->assertJsonPath('rename_batch.total_items', 2);

        $this->assertSame('Özel Yapım', $track->fresh()->edition);
        Storage::disk('local')->assertMissing($oldAudioPath);
        Storage::disk('local')->assertMissing($oldSubPath);
        $this->assertNotSame($oldAudioName, $track->fresh()->file_name);
        $this->assertNotSame($oldSubName, $subtitle->fresh()->file_name);
        Storage::disk('local')->assertExists($track->fresh()->file_path);
        Storage::disk('local')->assertExists($subtitle->fresh()->file_path);
    }
}
