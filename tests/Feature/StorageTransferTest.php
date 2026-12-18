<?php

namespace Tests\Feature;

use App\Jobs\RunStorageTransfer;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\MediaItem;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\StorageTransfer;
use App\Models\TrackSubtitle;
use App\Models\User;
use App\Services\ExternalStorageService;
use App\Services\StorageTransferService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class StorageTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_catalogue_files_move_and_report_progress_before_their_sources_are_deleted(): void
    {
        Queue::fake([RunStorageTransfer::class]);
        [$source, $target] = $this->servers();
        $track = $this->track($source);
        $legacy = $track->mediaItem->tracks()->create([
            'title' => 'Eski ses bağlantısı',
            'file_name' => 'legacy.ac3',
            'storage_server_id' => $source->id,
            'public_url' => 'https://source.example.test/media/old/files/legacy.ac3',
            'probe_status' => 'done',
        ]);
        $subtitle = TrackSubtitle::create([
            'audio_track_id' => $track->id,
            'storage_server_id' => $source->id,
            'file_name' => 'film.srt',
            'original_file_name' => 'film.srt',
            'file_path' => 'old/files/film.srt',
            'extension' => 'srt',
        ]);
        $conversion = ConversionJob::create([
            'uuid' => (string) Str::uuid(),
            'storage_server_id' => $source->id,
            'source_title' => 'Film',
            'source_file' => $track->file_name,
            'ffmpeg_command' => '',
            'status' => 'completed',
            'output_path' => 'old/convert/result.ac3',
        ]);
        $archive = SeasonArchive::factory()->ready()->create([
            'storage_server_id' => $source->id,
            'file_path' => 'old/compress/tt1234567/season.zip',
        ]);
        $objects = [
            $source->id => [
                $track->file_path => 'audio',
                'old/files/legacy.ac3' => 'legacy audio',
                $subtitle->file_path => 'subtitle',
                $conversion->output_path => 'conversion',
                $archive->file_path => 'archive',
                'old/extra/info.txt' => 'unlinked file',
            ],
            $target->id => [],
        ];
        $sourcePath = $track->file_path;
        $this->mockStorage($objects, $target, function (StorageServer $server, string $path) use ($track, $target, $sourcePath, &$objects) {
            if ($path === $sourcePath) {
                $this->assertSame($target->id, $track->fresh()->storage_server_id);
                $this->assertSame('audio', $objects[$target->id]['new/files/film.ac3']);
                $objects[$server->id]['old/files/late.ac3'] = 'late catalogue upload';
                $objects[$server->id]['old/extra/late.txt'] = 'late external upload';
                $track->mediaItem->tracks()->create([
                    'title' => 'Geç kaydedilen ses',
                    'file_name' => 'late.ac3',
                    'storage_server_id' => $server->id,
                    'file_path' => 'old/files/late.ac3',
                    'probe_status' => 'done',
                ]);
            }
        });
        $admin = User::factory()->create(['role' => 'admin']);
        $data = $this->actingAs($admin)->postJson('/api/admin/storage-transfers', [
            'source_server_id' => $source->id,
            'target_server_id' => $target->id,
        ])->assertAccepted()->assertJsonPath('data.status', 'queued');
        $transfer = StorageTransfer::findOrFail($data->json('data.id'));
        Queue::assertPushedOn('depo_tasi', RunStorageTransfer::class, fn ($job) => $job->transferId === $transfer->id);

        $transfer->update(['status' => 'copying']);
        DB::table('storage_transfer_files')->insert([
            'storage_transfer_id' => $transfer->id,
            'source_path' => 'old/extra/info.txt',
            'path_hash' => hash('sha256', 'old/extra/info.txt'),
            'status' => 'pending',
        ]);

        $this->runJob($transfer);
        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertTrue($source->fresh()->is_active);
        $this->assertFalse($target->fresh()->is_active);
        $this->assertSame($target->id, $track->fresh()->storage_server_id);
        $this->assertSame('new/files/film.ac3', $track->fresh()->file_path);
        $this->assertSame('https://downloads.example.test/new/files/film.ac3', $track->fresh()->public_url);
        $this->assertSame('new/files/legacy.ac3', $legacy->fresh()->file_path);
        $this->assertSame('new/files/film.srt', $subtitle->fresh()->file_path);
        $this->assertSame('old/convert/result.ac3', $conversion->fresh()->output_path);
        $this->assertSame('old/compress/tt1234567/season.zip', $archive->fresh()->file_path);
        $this->assertSame('unlinked file', $objects[$source->id]['old/extra/info.txt']);
        $this->getJson('/api/admin/storage-transfers')->assertOk()
            ->assertJsonPath('data.0.moved_files', 4)
            ->assertJsonPath('data.0.cleaned_files', 4);
        $this->getJson("/api/admin/storage-transfers/{$transfer->id}/files")->assertOk()
            ->assertJsonCount(4, 'data')->assertJsonPath('data.0.progress', 100);
        $this->assertSame('late catalogue upload', $objects[$target->id]['new/files/late.ac3']);
        $this->assertSame('late external upload', $objects[$source->id]['old/extra/late.txt']);
        $this->assertArrayNotHasKey($sourcePath, $objects[$source->id]);
        $this->assertSame('conversion', $objects[$source->id]['old/convert/result.ac3']);
        $this->assertSame('archive', $objects[$source->id]['old/compress/tt1234567/season.zip']);
        $this->assertCount(4, $objects[$target->id]);
        $this->assertSame($target->id, $track->fresh()->storage_server_id);
    }

    public function test_different_target_content_is_not_overwritten_and_the_transfer_can_resume(): void
    {
        Queue::fake([RunStorageTransfer::class]);
        [$source, $target] = $this->servers();
        $track = $this->track($source);
        $objects = [$source->id => [$track->file_path => 'source audio'], $target->id => ['new/files/film.ac3' => 'different audio']];
        $this->mockStorage($objects, $target);
        $admin = User::factory()->create(['role' => 'admin']);
        $queued = $this->actingAs($admin)->postJson('/api/admin/storage-transfers', [
            'source_server_id' => $source->id,
            'target_server_id' => $target->id,
        ])->assertAccepted();
        $transfer = StorageTransfer::findOrFail($queued->json('data.id'));

        $this->runJob($transfer);
        $this->assertSame('failed', $transfer->fresh()->status);
        $this->assertSame($source->id, $track->fresh()->storage_server_id);
        $this->assertSame('source audio', $objects[$source->id][$track->file_path]);
        $this->assertSame('different audio', $objects[$target->id]['new/files/film.ac3']);

        unset($objects[$target->id]['new/files/film.ac3']);
        $this->postJson("/api/admin/storage-transfers/{$transfer->id}/retry")->assertAccepted();
        $this->runJob($transfer);
        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame([], $objects[$source->id]);
        $this->assertSame($target->id, $track->fresh()->storage_server_id);
        $this->assertSame('source audio', $objects[$target->id]['new/files/film.ac3']);
    }

    public function test_previously_retained_transfers_are_scheduled_without_waiting_for_the_old_deadline(): void
    {
        Queue::fake([RunStorageTransfer::class]);
        $transfer = StorageTransfer::factory()->create(['status' => 'retained', 'cleanup_at' => now()->addHours(24)]);

        RunStorageTransfer::dispatchDue();

        Queue::assertPushedOn('depo_tasi', RunStorageTransfer::class, fn ($job) => $job->transferId === $transfer->id);
    }

    public function test_overlapping_roots_and_servers_in_an_active_transfer_are_rejected(): void
    {
        Queue::fake([RunStorageTransfer::class]);
        [$source, $target] = $this->servers();
        $nested = StorageServer::create([
            'name' => 'Overlapping',
            'driver' => 's3',
            'host' => $source->host,
            'bucket' => $source->bucket,
            'base_path' => $source->base_path.'/nested',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson('/api/admin/storage-transfers', [
            'source_server_id' => $source->id,
            'target_server_id' => $nested->id,
        ])->assertUnprocessable();
        StorageTransfer::factory()->create(['source_server_id' => $source->id, 'target_server_id' => $target->id]);
        $this->postJson('/api/admin/storage-transfers', [
            'source_server_id' => $target->id,
            'target_server_id' => $nested->id,
        ])->assertConflict();
        $this->putJson("/api/admin/storage-servers/{$source->id}", ['is_active' => true])->assertConflict();
        Queue::assertNothingPushed();
    }

    private function runJob(StorageTransfer $transfer): void
    {
        (new RunStorageTransfer($transfer->id))->handle(app(StorageTransferService::class));
    }

    /** @return array{StorageServer, StorageServer} */
    private function servers(): array
    {
        return [
            StorageServer::create(['name' => 'Kaynak', 'driver' => 's3', 'host' => 'https://source.example.test', 'bucket' => 'media', 'base_path' => 'old']),
            StorageServer::create(['name' => 'Hedef', 'driver' => 's3', 'host' => 'https://target.example.test', 'bucket' => 'media', 'base_path' => 'new', 'public_url' => 'https://downloads.example.test', 'is_active' => false]),
        ];
    }

    private function track(StorageServer $source): AudioTrack
    {
        return MediaItem::create(['title' => 'Film', 'slug' => 'film'])->tracks()->create([
            'title' => 'Türkçe ses',
            'file_name' => 'film.ac3',
            'storage_server_id' => $source->id,
            'file_path' => 'old/files/film.ac3',
            'probe_status' => 'done',
        ]);
    }

    private function mockStorage(array &$objects, StorageServer $target, ?Closure $onDelete = null): void
    {
        $this->partialMock(ExternalStorageService::class, function (MockInterface $mock) use (&$objects, $target, $onDelete) {
            $mock->shouldNotReceive('testConnection');
            $mock->shouldReceive('fileExists')->andReturnUsing(function (StorageServer $server, string $path) use (&$objects) {
                return isset($objects[$server->id][$path]);
            });
            $mock->shouldReceive('downloadToTemp')->andReturnUsing(function (StorageServer $server, string $path) use (&$objects) {
                $temporary = tempnam(sys_get_temp_dir(), 'tsi_transfer_test');
                file_put_contents($temporary, $objects[$server->id][$path]);

                return $temporary;
            });
            $mock->shouldReceive('upload')->andReturnUsing(function (StorageServer $server, string $temporary, string $path, string $mime, Closure $progress) use (&$objects, $target) {
                $this->assertSame($target->id, $server->id);
                $progress(0.42);
                $this->getJson('/api/admin/storage-transfers')->assertOk()
                    ->assertJsonPath('data.0.current_file.progress', 42)
                    ->assertJsonPath('data.0.current_file.stage', 'uploading');
                $key = $server->base_path.'/'.$path;
                $objects[$server->id][$key] = file_get_contents($temporary);

                return ['path' => $key, 'public_url' => null];
            });
            $mock->shouldReceive('delete')->andReturnUsing(function (StorageServer $server, string $path) use (&$objects, $onDelete) {
                if ($onDelete) {
                    $onDelete($server, $path);
                }
                unset($objects[$server->id][$path]);
            });
        });
    }
}
