<?php

namespace Tests\Feature;

use App\Jobs\AuditMediaStorage;
use App\Jobs\ConvertAudioTrackJob;
use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\GatewayClientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CatalogOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_original_titles_and_multiple_filters_match_the_same_ready_track(): void
    {
        $media = MediaItem::create([
            'title' => 'Yıldızlararası',
            'original_title' => 'Interstellar',
            'slug' => 'yildizlararasi',
        ]);
        $this->track($media, ['codec' => 'AC3', 'channels' => '5.1', 'fps' => '25 FPS']);
        $this->track($media, ['codec' => 'FLAC', 'channels' => '2.0', 'fps' => '23.976 FPS']);
        $this->track($media, ['codec' => 'FLAC', 'channels' => '5.1', 'probe_status' => 'pending']);

        $this->getJson('/api/media?search=Interstellar&codec=FLAC&channels=5.1')->assertJsonCount(0, 'data');
        $this->getJson('/api/media?search=Interstellar&codec=FLAC&channels=2.0&source=BluRay&fps=23.976%20FPS')
            ->assertOk()->assertJsonPath('data.0.id', $media->id);
        $this->getJson('/api/media/track-filters?type=movie')->assertOk()
            ->assertJsonPath('data.codec', ['AC3', 'FLAC']);
    }

    public function test_stored_audio_preferences_do_not_affect_track_order(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['default_format' => 'AC3 5.1', 'default_fps' => '25 FPS'])->save();
        $media = MediaItem::create(['title' => 'Test', 'slug' => 'test']);
        $higherQuality = $this->track($media, ['codec' => 'FLAC', 'file_name' => 'ses.flac']);
        $this->track($media, ['codec' => 'AC3', 'channels' => '5.1', 'fps' => '25 FPS']);

        $this->actingAs($user)->getJson('/api/media/test')->assertOk()
            ->assertJsonPath('data.tracks.0.id', $higherQuality->id)
            ->assertJsonMissingPath('data.tracks.0.matches_preferences');
    }

    public function test_audio_preferences_cannot_be_updated_or_seen_in_profile_preferences(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['default_format' => 'AC3', 'default_fps' => '25'])->save();

        $this->actingAs($user)->putJson('/api/profile/preferences', [
            'default_format' => 'FLAC',
            'default_fps' => '24',
            'auto_extract' => false,
        ])->assertOk()
            ->assertJsonPath('data.auto_extract', false)
            ->assertJsonMissingPath('data.default_format')
            ->assertJsonMissingPath('data.default_fps');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'default_format' => 'AC3',
            'default_fps' => '25',
            'auto_extract' => false,
        ]);
    }

    public function test_storage_audit_separates_missing_files_from_unavailable_servers(): void
    {
        Queue::fake();
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create(['title' => 'Test', 'slug' => 'test']);
        $gateway = GatewayServer::create([
            'name' => 'Arşiv GW',
            'status' => GatewayServer::STATUS_ACTIVE,
            'base_url' => 'http://127.0.0.1:18080',
            'api_secret' => str_repeat('a', 64),
            'signing_secret' => str_repeat('b', 64),
        ]);
        $missing = $this->track($media, ['file_path' => 'missing.ac3']);
        $this->track($media, ['gateway_server_id' => $gateway->id, 'file_path' => 'remote.ac3']);
        $this->mock(GatewayClientService::class)->shouldReceive('statFile')->once()->withArgs(
            fn (GatewayServer $checked, array $payload) => $checked->id === $gateway->id && ($payload['path'] ?? null) === 'remote.ac3'
        )->andThrow(new RuntimeException('Gateway unavailable'));

        $this->actingAs($admin)->postJson('/api/admin/storage-audit')->assertAccepted()->assertJsonPath('data.status', 'running');
        Queue::pushed(AuditMediaStorage::class)->first()->handle(app(GatewayClientService::class));
        Queue::pushed(AuditMediaStorage::class)->last()->handle(app(GatewayClientService::class));

        $this->getJson('/api/admin/storage-audit')->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.missing', 1)
            ->assertJsonPath('data.unavailable', 1);
        $this->assertDatabaseHas('audio_tracks', ['id' => $missing->id, 'file_path' => 'missing.ac3']);
    }

    public function test_admin_can_retry_conversion_and_analysis_without_creating_new_records(): void
    {
        Queue::fake();
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create(['title' => 'Test', 'slug' => 'test']);
        $track = $this->track($media, ['probe_status' => 'failed', 'file_path' => 'test.ac3']);
        Storage::disk('local')->put($track->file_path, 'audio');
        $conversion = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'audio_track_id' => $track->id,
            'source_title' => $media->title,
            'source_file' => $track->file_name,
            'ffmpeg_command' => '',
            'status' => 'failed',
        ]);

        $this->actingAs($admin)->postJson("/api/admin/tracks/{$track->id}/retry-analysis")->assertAccepted();
        $this->postJson("/api/admin/tracks/{$track->id}/retry-analysis")->assertUnprocessable();
        $this->postJson("/api/admin/jobs/{$conversion->id}/retry")->assertAccepted();
        $this->postJson("/api/admin/jobs/{$conversion->id}/retry")->assertUnprocessable();
        Queue::assertPushed(ScanAudioTrackMetadataJob::class, fn ($job) => $job->audioTrackId === $track->id);
        Queue::assertPushed(ConvertAudioTrackJob::class, fn ($job) => $job->conversionJobId === $conversion->id);
        $this->assertDatabaseCount('conversion_jobs', 1);
        $this->assertDatabaseCount('audio_tracks', 1);
    }

    private function track(MediaItem $media, array $attributes): AudioTrack
    {
        return $media->tracks()->create(array_merge([
            'title' => 'Türkçe ses',
            'file_name' => 'ses.ac3',
            'probe_status' => 'done',
        ], $attributes));
    }
}
