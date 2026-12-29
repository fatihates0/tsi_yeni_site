<?php

namespace Tests\Feature;

use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Models\SubtitleConversionJob;
use App\Models\TrackSubtitle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubtitleConverterTest extends TestCase
{
    use RefreshDatabase;

    private string $sampleSrt = "1\n00:00:10,000 --> 00:00:12,000\nMerhaba <i>dünya</i>!\n\n2\n00:01:00,000 --> 00:01:03,000\nİkinci satır\n";

    private function createSystemSubtitle(string $fileName, string $extension, string $content): TrackSubtitle
    {
        $media = MediaItem::create([
            'slug' => 'media-'.Str::random(8),
            'type' => 'movie',
            'title' => 'Test Movie',
            'release_year' => 2024,
            'status' => 'published',
        ]);

        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '5.1 EAC3',
            'codec' => 'EAC3',
            'channels' => '5.1',
            'bitrate' => '640 kbps',
            'fps' => '23.976 FPS',
            'file_name' => 'Test.Movie.eac3',
            'file_path' => "files/media-{$media->id}/Test.Movie.eac3",
            'probe_status' => 'done',
        ]);

        $subPath = "files/media-{$media->id}/subtitles/{$fileName}";
        Storage::disk('local')->put($subPath, $content);

        return TrackSubtitle::create([
            'audio_track_id' => $track->id,
            'file_name' => $fileName,
            'original_file_name' => $fileName,
            'file_path' => $subPath,
            'extension' => $extension,
            'is_forced' => false,
        ]);
    }

    public function test_external_file_upload_is_rejected_and_system_subtitles_convert_to_vtt_ass_and_ttml(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);

        // External file upload without system subtitle must be rejected
        $this->postJson('/api/subtitle-converter', [
            'file' => UploadedFile::fake()->createWithContent('external.srt', $this->sampleSrt),
            'target_format' => 'vtt',
            'source_fps' => '24',
            'target_fps' => '25',
            'delay_ms' => 500,
        ])->assertUnprocessable();

        $subtitle = $this->createSystemSubtitle('movie.srt', 'srt', $this->sampleSrt);

        // 24 -> 25 fps scales 10000ms to 9600ms, + 500ms delay = 10100ms (00:00:10.100)
        $res = $this->postJson('/api/subtitle-converter', [
            'track_subtitle_id' => $subtitle->id,
            'target_format' => 'vtt',
            'source_fps' => '24',
            'target_fps' => '25',
            'delay_ms' => 500,
        ])->assertCreated();

        $jobId = $res->json('data.id');
        $job = SubtitleConversionJob::findOrFail($jobId);
        $this->assertSame('completed', $job->status);
        $this->assertSame('altyazi_convert', $job->queue_name);
        $this->assertSame('movie.25fps.+500ms.vtt', $job->output_file);

        $content = Storage::disk('local')->get($job->output_path);
        $this->assertStringStartsWith('WEBVTT', $content);
        $this->assertStringContainsString('00:00:10.100 --> 00:00:12.020', $content);
        $this->assertStringContainsString('Merhaba <i>dünya</i>!', $content);

        $this->get("/api/subtitle-converter/{$job->uuid}/download")
            ->assertOk()
            ->assertDownload('movie.25fps.+500ms.vtt');

        // Also test ASS and TTML output
        $assRes = $this->postJson('/api/subtitle-converter', [
            'track_subtitle_id' => $subtitle->id,
            'target_format' => 'ass',
            'source_fps' => '23.976',
            'target_fps' => '23.976',
            'delay_ms' => 0,
            'sup_resolution' => '3840x2160',
        ])->assertCreated();

        $assJob = SubtitleConversionJob::findOrFail($assRes->json('data.id'));
        $assContent = Storage::disk('local')->get($assJob->output_path);
        $this->assertStringContainsString('PlayResX: 3840', $assContent);
        $this->assertStringContainsString('PlayResY: 2160', $assContent);
        $this->assertStringContainsString('Dialogue: 0,0:00:10.00,0:00:12.00,Default,,0,0,0,,Merhaba {\i1}dünya{\i0}!', $assContent);

        $ttmlRes = $this->postJson('/api/subtitle-converter', [
            'track_subtitle_id' => $subtitle->id,
            'target_format' => 'ttml',
            'source_fps' => '23.976',
            'target_fps' => '23.976',
            'delay_ms' => -500,
        ])->assertCreated();

        $ttmlJob = SubtitleConversionJob::findOrFail($ttmlRes->json('data.id'));
        $ttmlContent = Storage::disk('local')->get($ttmlJob->output_path);
        $this->assertStringContainsString('<p begin="00:00:09.500" end="00:00:11.500">', $ttmlContent);
    }

    public function test_user_can_create_session_and_convert_system_track_subtitle(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);

        $subtitle = $this->createSystemSubtitle('Inception.2010.srt', 'srt', $this->sampleSrt);

        $sessionRes = $this->postJson('/api/subtitle-converter/session', [
            'track_subtitle_id' => $subtitle->id,
        ])->assertCreated();

        $uuid = $sessionRes->json('uuid');

        $this->getJson("/api/subtitle-converter/session/{$uuid}")
            ->assertOk()
            ->assertJsonPath('detected_format', 'srt')
            ->assertJsonPath('detected_fps', '23.976');

        $convertRes = $this->postJson('/api/subtitle-converter', [
            'session_uuid' => $uuid,
            'target_format' => 'srt',
            'source_fps' => '23.976',
            'target_fps' => '23.976',
            'delay_ms' => 1000,
        ])->assertCreated();

        $job = SubtitleConversionJob::findOrFail($convertRes->json('data.id'));
        $this->assertSame('completed', $job->status);
        $this->assertStringContainsString('00:00:11,000 --> 00:00:13,000', Storage::disk('local')->get($job->output_path));
    }

    public function test_srt_to_sup_uses_subtitle_edit_cli_and_produces_sup(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);

        Process::fake(function ($process) {
            $command = is_array($process->command) ? $process->command : [$process->command];
            foreach ($command as $arg) {
                if (is_string($arg) && (str_starts_with($arg, '--output-filename:') || str_starts_with($arg, '/outputfilename:'))) {
                    $outPath = str_starts_with($arg, '--output-filename:')
                        ? substr($arg, strlen('--output-filename:'))
                        : substr($arg, strlen('/outputfilename:'));
                    @mkdir(dirname($outPath), 0777, true);
                    file_put_contents($outPath, "PG\x00\x00FAKE_SUP_BYTES");
                }
            }

            return Process::result(output: 'OK');
        });

        $subtitle = $this->createSystemSubtitle('film.srt', 'srt', $this->sampleSrt);

        $res = $this->postJson('/api/subtitle-converter', [
            'track_subtitle_id' => $subtitle->id,
            'target_format' => 'sup',
            'source_fps' => '23.976',
            'target_fps' => '25',
            'delay_ms' => 0,
            'sup_resolution' => '3840x2160',
        ])->assertCreated();

        $job = SubtitleConversionJob::findOrFail($res->json('data.id'));
        $this->assertSame('completed', $job->status);
        $this->assertSame('film.25fps.sup', $job->output_file);
        Storage::disk('local')->assertExists($job->output_path);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

            return (str_contains($cmd, 'bluraysup') || str_contains($cmd, 'Blu-raysup'))
                && str_contains($cmd, '3840x2160')
                && str_contains($cmd, '25');
        });
    }

    public function test_sup_to_srt_uses_ocr_and_applies_delay(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);

        Process::fake(function ($process) {
            $command = is_array($process->command) ? $process->command : [$process->command];
            foreach ($command as $arg) {
                if (is_string($arg) && (str_starts_with($arg, '--output-filename:') || str_starts_with($arg, '/outputfilename:'))) {
                    $outPath = str_starts_with($arg, '--output-filename:')
                        ? substr($arg, strlen('--output-filename:'))
                        : substr($arg, strlen('/outputfilename:'));
                    @mkdir(dirname($outPath), 0777, true);
                    file_put_contents($outPath, $this->sampleSrt);
                }
                if (is_string($arg) && str_ends_with($arg, '.sup') && in_array('pgsrip', $command, true)) {
                    $dir = dirname($arg);
                    $stem = pathinfo($arg, PATHINFO_FILENAME);
                    file_put_contents("{$dir}/{$stem}.tur.srt", $this->sampleSrt);
                }
            }

            return Process::result(output: 'OK');
        });

        $subtitle = $this->createSystemSubtitle('bluray.sup', 'sup', "PG\x00\x00FAKE_SUP");

        $res = $this->postJson('/api/subtitle-converter', [
            'track_subtitle_id' => $subtitle->id,
            'target_format' => 'srt',
            'source_fps' => '23.976',
            'target_fps' => '23.976',
            'delay_ms' => 250,
        ])->assertCreated();

        $job = SubtitleConversionJob::findOrFail($res->json('data.id'));
        $this->assertSame('completed', $job->status);
        $this->assertStringContainsString('00:00:10,250 --> 00:00:12,250', Storage::disk('local')->get($job->output_path));
    }

    public function test_clean_expired_command_and_failed_cleanup_endpoints(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);

        $failed = SubtitleConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'source_title' => 'Failed',
            'source_file' => 'bad.srt',
            'source_format' => 'srt',
            'target_format' => 'sup',
            'output_file' => 'bad.sup',
            'status' => 'failed',
        ]);

        $this->deleteJson('/api/subtitle-converter/failed')
            ->assertOk()
            ->assertJsonPath('deleted', 1);
        $this->assertDatabaseMissing('subtitle_conversion_jobs', ['id' => $failed->id]);

        $expiredPath = 'subtitle-conversions/expired-uuid/old.srt';
        Storage::disk('local')->put($expiredPath, '1\n00:00:01,000 --> 00:00:02,000\nTest\n');
        $expired = SubtitleConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'source_title' => 'Expired',
            'source_file' => 'old.srt',
            'source_format' => 'srt',
            'target_format' => 'vtt',
            'output_file' => 'old.vtt',
            'output_path' => $expiredPath,
            'status' => 'completed',
            'expires_at' => now()->subDay(),
        ]);

        $this->artisan('subtitle-converter:clean-expired')->assertSuccessful();
        $this->assertDatabaseMissing('subtitle_conversion_jobs', ['id' => $expired->id]);
        Storage::disk('local')->assertMissing($expiredPath);

        $this->assertSame(3, config('subtitle_converter.retention_days'));

        $activeJob = SubtitleConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'source_title' => 'Active',
            'source_file' => 'sub.srt',
            'source_format' => 'srt',
            'target_format' => 'vtt',
            'output_file' => 'sub.vtt',
            'status' => 'completed',
            'queue_name' => 'altyazi_convert',
            'expires_at' => now()->addDays(3),
        ]);

        $this->getJson('/api/admin/jobs?scope=subtitle')
            ->assertOk()
            ->assertJsonPath('meta.subtitle_count', 1)
            ->assertJsonPath('data.0.id', $activeJob->id);

        $this->deleteJson("/api/admin/subtitle-jobs/{$activeJob->id}")
            ->assertOk();
        $this->assertDatabaseMissing('subtitle_conversion_jobs', ['id' => $activeJob->id]);
    }

    public function test_user_can_cancel_queued_or_processing_subtitle_conversion(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $queuedJob = SubtitleConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'source_title' => 'Queued Sub',
            'source_file' => 'movie.srt',
            'source_format' => 'srt',
            'target_format' => 'sup',
            'output_file' => 'movie.sup',
            'status' => 'queued',
            'queue_name' => 'altyazi_convert',
        ]);

        $this->actingAs($other)
            ->postJson("/api/subtitle-converter/{$queuedJob->uuid}/cancel")
            ->assertForbidden();

        $this->actingAs($owner)
            ->postJson("/api/subtitle-converter/{$queuedJob->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.stage', 'İptal edildi');

        // Already cancelled/failed job cannot be cancelled again
        $this->actingAs($owner)
            ->postJson("/api/subtitle-converter/{$queuedJob->uuid}/cancel")
            ->assertUnprocessable();
    }
}
