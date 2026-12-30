<?php

namespace Tests\Feature;

use App\Jobs\ConvertAudioTrackJob;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\GatewaySignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminTrackConvertTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
    }

    private function createActiveGateway(): GatewayServer
    {
        return GatewayServer::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'EU-Edge-1',
            'base_url' => 'http://127.0.0.1:18080',
            'public_url' => 'https://gw1.example.com',
            'status' => GatewayServer::STATUS_ACTIVE,
            'priority' => 10,
            'api_secret' => 'test-api-secret-0123456789abcdef0123456789abcdef',
            'signing_secret' => 'test-signing-secret-0123456789abcdef0123456789ab',
            'ssl_enabled' => true,
            'last_heartbeat_at' => now(),
        ]);
    }

    private function signedHeaders(GatewayServer $gateway, string $method, string $path, array $payload): array
    {
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);

        return app(GatewaySignatureService::class)->buildHeaders(
            (string) $gateway->uuid,
            (string) $gateway->api_secret,
            $method,
            $path,
            $rawBody,
        );
    }

    public function test_regular_user_cannot_access_admin_track_convert_endpoints(): void
    {
        $user = User::factory()->create(['role' => 'user', 'email_verified_at' => now()]);
        $media = MediaItem::create([
            'title' => 'Wild Cats of India',
            'slug' => 'wild-cats-of-india',
            'type' => 'series',
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'title' => '2.0 AAC (130 kbps)',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '130 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '25 FPS',
            'file_name' => 'Wild.Cats.S01E01.aac',
            'file_path' => 'media/1/Wild.Cats.S01E01.aac',
            'probe_status' => 'completed',
        ]);

        $this->actingAs($user)
            ->getJson("/api/admin/tracks/{$track->id}/convert-options")
            ->assertStatus(403);

        $this->actingAs($user)
            ->postJson("/api/admin/tracks/{$track->id}/convert", [])
            ->assertStatus(403);
    }

    public function test_admin_can_start_convert_and_callback_replaces_track_and_renames_subtitles(): void
    {
        Queue::fake();
        Http::fake([
            'http://127.0.0.1:18080/*' => Http::response(['ok' => true, 'results' => []], 200),
        ]);

        $admin = $this->createAdmin();
        $gateway = $this->createActiveGateway();

        $media = MediaItem::create([
            'title' => 'Wild Cats of India',
            'slug' => 'wild-cats-of-india',
            'type' => 'series',
        ]);
        $oldPath = 'media/wild-cats-of-india/Wild.Cats.of.India.S01E01.130Kbps.25Fps.2Ch.AAC.TR.Audio.TSI.aac';
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'episode_code' => 'S01E01',
            'season_number' => 1,
            'episode_number' => 1,
            'title' => '2.0 AAC (130 kbps)',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '130 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '25 FPS',
            'file_name' => basename($oldPath),
            'file_path' => $oldPath,
            'file_size_text' => '40.1 MB',
            'probe_status' => 'completed',
        ]);

        $oldSubPath = 'media/wild-cats-of-india/subtitles/Wild.Cats.of.India.S01E01.130Kbps.25Fps.2Ch.AAC.TR.Audio.TSI.srt';
        $subtitle = TrackSubtitle::create([
            'audio_track_id' => $track->id,
            'gateway_server_id' => $gateway->id,
            'file_name' => basename($oldSubPath),
            'file_path' => $oldSubPath,
            'original_file_name' => basename($oldSubPath),
            'extension' => 'srt',
            'is_forced' => false,
            'file_size_text' => '45 KB',
        ]);

        // 1. Options endpoint respects source track limits (130 kbps AAC -> max 128 kbps E-AC3, no DTS/TrueHD).
        $optRes = $this->actingAs($admin)
            ->getJson("/api/admin/tracks/{$track->id}/convert-options")
            ->assertOk();

        $codecs = collect($optRes->json('rules.codecs'))->keyBy('codec');
        $this->assertTrue($codecs->has('E-AC3'));
        $this->assertFalse($codecs->has('DTS'));
        $this->assertFalse($codecs->has('TrueHD'));
        $this->assertSame([96, 128], $codecs->get('E-AC3')['bitrates']);

        // 2. Invalid bitrate exceeding source (192 > 130) is rejected.
        $this->actingAs($admin)
            ->postJson("/api/admin/tracks/{$track->id}/convert", [
                'target_codec' => 'E-AC3',
                'channels' => '2.0',
                'bitrate' => 192,
                'sample_rate_hz' => 48000,
                'fps_sync' => '25.000',
                'delay_ms' => 0,
            ])
            ->assertStatus(422);

        // 3. Valid 128 kbps E-AC3 conversion is queued with replace_track = true.
        $createRes = $this->actingAs($admin)
            ->postJson("/api/admin/tracks/{$track->id}/convert", [
                'target_codec' => 'E-AC3',
                'channels' => '2.0',
                'bitrate' => 128,
                'sample_rate_hz' => 48000,
                'fps_sync' => '25.000',
                'delay_ms' => 0,
            ])
            ->assertStatus(201);

        $jobUuid = $createRes->json('data.uuid');
        $job = ConversionJob::where('uuid', $jobUuid)->firstOrFail();
        $this->assertTrue($job->replace_track);
        $this->assertSame('admin_convert', $job->queue_name);
        Queue::assertPushedOn('admin_convert', ConvertAudioTrackJob::class);

        // 4. Simulate gateway completion callback.
        $callbackPayload = [
            'job_id' => $job->id,
            'job_uuid' => $job->uuid,
            'status' => 'completed',
            'progress' => 100,
            'output_path' => 'convert/'.$job->output_file,
            'output_size_bytes' => 39500000,
            'sha256' => str_repeat('a', 64),
        ];
        $headers = $this->signedHeaders($gateway, 'POST', '/api/gateway/v1/callbacks/convert', $callbackPayload);
        $this->postJson('/api/gateway/v1/callbacks/convert', $callbackPayload, $headers)
            ->assertOk()
            ->assertJson(['ok' => true]);

        $track->refresh();
        $subtitle->refresh();
        $job->refresh();

        $this->assertSame('completed', $job->status);
        $this->assertSame('E-AC3', $track->codec);
        $this->assertSame('128 kbps', $track->bitrate);
        $this->assertSame('37.7 MB', $track->file_size_text);
        $this->assertStringEndsWith('.eac3', $track->file_name);
        $this->assertNotSame($oldPath, $track->file_path);

        // Subtitle remains attached to the same track and was renamed to match E-AC3 / 128Kbps.
        $this->assertSame($track->id, $subtitle->audio_track_id);
        $this->assertStringContainsString('E-AC3', $subtitle->file_name);
        $this->assertStringContainsString('128Kbps', $subtitle->file_name);

        // Replica updated to new file path.
        $this->assertDatabaseHas('gateway_file_replicas', [
            'gateway_server_id' => $gateway->id,
            'fileable_type' => $track->getMorphClass(),
            'fileable_id' => $track->id,
            'file_path' => $track->file_path,
        ]);

        // Old source file deletion was requested on gateway.
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/files/delete')
            && ($req['path'] ?? null) === $oldPath);
    }

    public function test_admin_jobs_scope_tabs_and_bulk_delete_preserve_active_media_files(): void
    {
        Http::fake([
            'http://127.0.0.1:18080/*' => Http::response(['ok' => true], 200),
        ]);

        $admin = $this->createAdmin();
        $gateway = $this->createActiveGateway();

        $userJob = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'gateway_server_id' => $gateway->id,
            'replace_track' => false,
            'source_title' => 'User Track',
            'source_file' => 'user.aac',
            'target_codec' => 'AC3',
            'channels' => '2.0',
            'bitrate' => '192 kbps',
            'sample_rate' => '48 kHz',
            'source_fps' => '25.000',
            'fps_sync' => '25.000',
            'delay_ms' => 0,
            'ffmpeg_command' => '',
            'estimated_size' => '10 MB',
            'progress' => 100,
            'status' => 'completed',
            'queue_name' => 'convert',
            'stage' => 'Tamamlandı',
            'output_file' => 'user.ac3',
            'output_path' => 'convert/user.ac3',
        ]);

        $adminJob = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'gateway_server_id' => $gateway->id,
            'replace_track' => true,
            'source_title' => 'Admin Track',
            'source_file' => 'admin.aac',
            'target_codec' => 'E-AC3',
            'channels' => '2.0',
            'bitrate' => '128 kbps',
            'sample_rate' => '48 kHz',
            'source_fps' => '25.000',
            'fps_sync' => '25.000',
            'delay_ms' => 0,
            'ffmpeg_command' => '',
            'estimated_size' => '10 MB',
            'progress' => 100,
            'status' => 'completed',
            'queue_name' => 'admin_convert',
            'stage' => 'Ses güncellendi',
            'output_file' => 'admin.eac3',
            'output_path' => 'media/test/admin.eac3',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/jobs?scope=user')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $userJob->id)
            ->assertJsonPath('meta.user_count', 1)
            ->assertJsonPath('meta.admin_count', 1);

        $this->actingAs($admin)
            ->getJson('/api/admin/jobs?scope=admin')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $adminJob->id);

        $this->actingAs($admin)
            ->postJson('/api/admin/jobs/bulk-delete', [
                'ids' => [$userJob->id, $adminJob->id],
            ])
            ->assertOk()
            ->assertJsonPath('deleted', 2);

        $this->assertDatabaseMissing('conversion_jobs', ['id' => $userJob->id]);
        $this->assertDatabaseMissing('conversion_jobs', ['id' => $adminJob->id]);

        // User job output was deleted, while active media file from admin replace job was NOT deleted.
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/files/delete')
            && ($req['path'] ?? null) === 'convert/user.ac3');
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/internal/v1/files/delete')
            && ($req['path'] ?? null) === 'media/test/admin.eac3');
    }

    public function test_bulk_convert_groups_tracks_by_profile_and_queues_each_group_with_its_settings(): void
    {
        Queue::fake();

        $admin = $this->createAdmin();
        $gateway = $this->createActiveGateway();
        $media = MediaItem::create([
            'title' => 'Bodyguard',
            'slug' => 'bodyguard',
            'type' => 'series',
        ]);

        $t1 = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'episode_code' => 'S01E01',
            'title' => '2.0 AAC (131 kbps)',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '131 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '25 FPS',
            'file_name' => 'Bodyguard.S01E01.aac',
            'file_path' => 'media/bodyguard/Bodyguard.S01E01.aac',
            'probe_status' => 'completed',
        ]);

        $t2 = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'episode_code' => 'S01E02',
            'title' => '2.0 AAC (130 kbps)',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '130 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '25 FPS',
            'file_name' => 'Bodyguard.S01E02.aac',
            'file_path' => 'media/bodyguard/Bodyguard.S01E02.aac',
            'probe_status' => 'completed',
        ]);

        $t3 = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'episode_code' => 'S01E03',
            'title' => '5.1 AAC (300 kbps)',
            'codec' => 'AAC',
            'channels' => '5.1',
            'bitrate' => '300 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '25 FPS',
            'file_name' => 'Bodyguard.S01E03.aac',
            'file_path' => 'media/bodyguard/Bodyguard.S01E03.aac',
            'probe_status' => 'completed',
        ]);

        $optRes = $this->actingAs($admin)
            ->postJson('/api/admin/tracks/bulk-convert-options', [
                'track_ids' => [$t1->id, $t2->id, $t3->id],
            ])
            ->assertOk();

        $groups = $optRes->json('groups');
        $this->assertCount(2, $groups);
        $this->assertSame([$t1->id, $t2->id], $groups[0]['track_ids']);
        $this->assertSame([$t3->id], $groups[1]['track_ids']);

        $this->actingAs($admin)
            ->postJson('/api/admin/tracks/bulk-convert', [
                'items' => [
                    [
                        'track_ids' => $groups[0]['track_ids'],
                        'target_codec' => 'E-AC3',
                        'channels' => '2.0',
                        'bitrate' => 128,
                        'sample_rate_hz' => 48000,
                        'fps_sync' => '25.000',
                        'delay_ms' => 0,
                    ],
                    [
                        'track_ids' => $groups[1]['track_ids'],
                        'target_codec' => 'E-AC3',
                        'channels' => '5.1',
                        'bitrate' => 256,
                        'sample_rate_hz' => 48000,
                        'fps_sync' => '25.000',
                        'delay_ms' => 0,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('queued', 3);

        $this->assertDatabaseHas('conversion_jobs', [
            'audio_track_id' => $t1->id,
            'replace_track' => true,
            'target_codec' => 'E-AC3',
            'bitrate' => '128 kbps',
            'channels' => '2.0',
        ]);
        $this->assertDatabaseHas('conversion_jobs', [
            'audio_track_id' => $t3->id,
            'replace_track' => true,
            'target_codec' => 'E-AC3',
            'bitrate' => '256 kbps',
            'channels' => '5.1',
        ]);
        Queue::assertPushedOn('admin_convert', ConvertAudioTrackJob::class);
    }

    public function test_track_convert_job_can_be_cancelled(): void
    {
        $admin = $this->createAdmin();
        $gateway = $this->createActiveGateway();
        $media = MediaItem::create([
            'slug' => 'hannibal',
            'type' => 'series',
            'title' => 'Hannibal',
            'release_year' => 2013,
            'status' => 'published',
        ]);
        $track = AudioTrack::create([
            'media_item_id' => $media->id,
            'gateway_server_id' => $gateway->id,
            'episode_code' => 'S03E06',
            'title' => '2.0 AAC (98 kbps)',
            'codec' => 'AAC',
            'channels' => '2.0',
            'bitrate' => '98 kbps',
            'sample_rate' => '48 kHz',
            'fps' => '23.976 FPS',
            'file_name' => 'Hannibal.S03E06.aac',
            'file_path' => 'media/hannibal/Hannibal.S03E06.aac',
            'probe_status' => 'completed',
        ]);

        $job = ConversionJob::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $admin->id,
            'audio_track_id' => $track->id,
            'gateway_server_id' => $gateway->id,
            'replace_track' => true,
            'source_title' => 'Hannibal',
            'source_file' => $track->file_name,
            'target_codec' => 'E-AC3',
            'channels' => '2.0',
            'bitrate' => '96 kbps',
            'sample_rate' => '48 kHz',
            'source_fps' => '23.976 FPS',
            'fps_sync' => '23.976',
            'delay_ms' => 0,
            'ffmpeg_command' => '',
            'estimated_size' => '—',
            'progress' => 95,
            'status' => 'processing',
            'queue_name' => 'admin_convert',
            'stage' => 'Havuz depolamaya kaydediliyor...',
            'output_file' => 'Hannibal.S03E06.eac3',
        ]);

        \Illuminate\Support\Facades\Cache::put(AudioTrack::renamingCacheKey($track->id), true, now()->addMinutes(30));

        Http::fake([
            "*/internal/v1/convert/{$job->id}/cancel" => Http::response(['ok' => true], 200),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/convert-jobs/{$job->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.stage', 'Durduruldu');

        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/internal/v1/convert/{$job->id}/cancel"));
        $this->assertTrue((bool) \Illuminate\Support\Facades\Cache::get("conversion_cancel:{$job->id}"));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get(AudioTrack::renamingCacheKey($track->id)));
    }
}
