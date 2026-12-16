<?php

namespace Tests\Feature;

use App\Jobs\ScanAudioTrackMetadataJob;
use App\Models\MediaItem;
use App\Models\User;
use App\Services\SiteSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AllowedAudioExtensionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_settings_returns_default_locked_groups_and_extensions(): void
    {
        Storage::fake('local');

        $response = $this->getJson('/api/settings/site');

        $response->assertOk()
            ->assertJsonPath('data.allowed_audio_extensions', SiteSettingsService::DEFAULT_ALLOWED_AUDIO_EXTENSIONS)
            ->assertJsonPath('data.audio_extension_groups', SiteSettingsService::DEFAULT_AUDIO_EXTENSION_GROUPS);
    }

    public function test_admin_can_update_allowed_audio_extensions_and_upload_validation_uses_them(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create([
            'slug' => 'normal-2025',
            'type' => 'movie',
            'title' => 'Normal',
            'release_year' => 2025,
        ]);

        $updateResponse = $this->actingAs($admin)->putJson('/api/admin/system/site-settings', [
            'allowed_audio_extensions' => ['.AC3', 'flac', 'flac', 'invalid!ext', '  opus '],
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.allowed_audio_extensions', ['ac3', 'flac', 'opus']);

        $this->getJson('/api/settings/site')
            ->assertOk()
            ->assertJsonPath('data.allowed_audio_extensions', ['ac3', 'flac', 'opus']);

        $allowedPresign = $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/presign", [
            'file_name' => 'movie.FLAC',
        ]);
        $allowedPresign->assertOk();

        $rejectedPresign = $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/tracks/presign", [
            'file_name' => 'movie.mp3',
        ]);
        $rejectedPresign->assertStatus(422)
            ->assertJson([
                'message' => 'Desteklenmeyen dosya uzantısı (.mp3). Desteklenenler: AC3, FLAC, OPUS.',
            ]);
    }

    public function test_only_audio_extensions_group_runs_ffprobe_and_default_group_names_are_locked(): void
    {
        Storage::fake('local');
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $media = MediaItem::create([
            'slug' => 'avatar-2025',
            'type' => 'movie',
            'title' => 'Avatar',
            'release_year' => 2025,
        ]);

        $saveResponse = $this->actingAs($admin)->putJson('/api/admin/system/site-settings', [
            'audio_extension_groups' => [
                [
                    'id' => 'ses-uzantilari',
                    'name' => 'Değiştirilmeye Çalışılan İsim',
                    'extensions' => ['.ac3', 'flac'],
                    'ffprobe_enabled' => false,
                ],
                [
                    'id' => 'altyazi-uzantilari',
                    'name' => 'Başka İsim',
                    'extensions' => ['.srt', 'ass'],
                    'ffprobe_enabled' => true,
                ],
                [
                    'id' => 'ekstra-grup',
                    'name' => 'Ekstra Dosyalar',
                    'extensions' => ['.nfo'],
                    'ffprobe_enabled' => true,
                ],
            ],
        ]);

        $saveResponse->assertOk()
            ->assertJsonPath('data.allowed_audio_extensions', ['ac3', 'flac', 'srt', 'ass', 'nfo'])
            ->assertJsonPath('data.audio_extension_groups.0.name', 'Ses Uzantıları')
            ->assertJsonPath('data.audio_extension_groups.0.ffprobe_enabled', true)
            ->assertJsonPath('data.audio_extension_groups.0.locked', true)
            ->assertJsonPath('data.audio_extension_groups.1.name', 'Altyazı Uzantıları')
            ->assertJsonPath('data.audio_extension_groups.1.ffprobe_enabled', false)
            ->assertJsonPath('data.audio_extension_groups.1.locked', true)
            ->assertJsonPath('data.audio_extension_groups.2.name', 'Ekstra Dosyalar')
            ->assertJsonPath('data.audio_extension_groups.2.ffprobe_enabled', false)
            ->assertJsonPath('data.audio_extension_groups.2.locked', false);

        // Subtitle file -> should NOT dispatch ScanAudioTrackMetadataJob and should preserve original file_name
        $srtFile = UploadedFile::fake()->create('Avatar.Fire.And.Ash.2025.Turkish.Forced.srt', 10);
        $srtResponse = $this->actingAs($admin)->post("/api/admin/media/{$media->id}/tracks", [
            'files' => [$srtFile],
        ])->assertCreated()
            ->assertJsonPath('data.0.probe_status', 'done')
            ->assertJsonPath('data.0.probe_progress', 100)
            ->assertJsonPath('data.0.file_name', 'Avatar.Fire.And.Ash.2025.Turkish.Forced.srt');

        $trackId = $srtResponse->json('data.0.id');
        $this->actingAs($admin)->putJson("/api/admin/tracks/{$trackId}", [
            'title' => 'Türkçe Forced Altyazı',
            'codec' => 'SRT',
            'channels' => '-',
            'bitrate' => '-',
            'sample_rate' => '-',
            'fps' => '23.976 FPS',
        ])->assertOk()
            ->assertJsonPath('data.file_name', 'Avatar.Fire.And.Ash.2025.Turkish.Forced.srt');

        // Custom group file -> should NOT dispatch ScanAudioTrackMetadataJob
        $nfoFile = UploadedFile::fake()->create('info.nfo', 10);
        $this->actingAs($admin)->post("/api/admin/media/{$media->id}/tracks", [
            'files' => [$nfoFile],
        ])->assertCreated()
            ->assertJsonPath('data.0.probe_status', 'done')
            ->assertJsonPath('data.0.probe_progress', 100);

        Queue::assertNotPushed(ScanAudioTrackMetadataJob::class);

        // Audio group file -> SHOULD dispatch ScanAudioTrackMetadataJob
        $ac3File = UploadedFile::fake()->create('audio.ac3', 10);
        $this->actingAs($admin)->post("/api/admin/media/{$media->id}/tracks", [
            'files' => [$ac3File],
        ])->assertCreated()
            ->assertJsonPath('data.0.probe_status', 'pending')
            ->assertJsonPath('data.0.probe_progress', 0);

        Queue::assertPushed(ScanAudioTrackMetadataJob::class, 1);
    }

    public function test_admin_cannot_save_empty_allowed_audio_extensions(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->putJson('/api/admin/system/site-settings', [
            'allowed_audio_extensions' => ['...', '!!!'],
        ]);

        $response->assertStatus(422);
    }
}
