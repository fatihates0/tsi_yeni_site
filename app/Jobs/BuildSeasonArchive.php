<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\User;
use App\Notifications\MediaReadyNotification;
use App\Services\ExternalStorageService;
use App\Services\GatewayClientService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class BuildSeasonArchive implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'zip_hazirla';

    public int $timeout = 1800;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $uuid)
    {
        $this->onQueue(self::QUEUE);
    }

    public static function cancelCacheKey(string $uuid): string
    {
        return "season_archive_cancel:{$uuid}";
    }

    public function handle(ExternalStorageService $storage): void
    {
        if (Cache::get(self::cancelCacheKey($this->uuid))) {
            SeasonArchive::cleanupLocalTempFiles($this->uuid);

            return;
        }

        $claimed = SeasonArchive::where('uuid', $this->uuid)->where('status', 'queued')->update([
            'status' => 'processing',
            'progress' => 1,
            'stage' => 'Ses dosyaları hazırlanıyor',
        ]);
        if (! $claimed) {
            return;
        }

        $archive = SeasonArchive::with(['storageServer', 'gatewayServer'])->where('uuid', $this->uuid)->firstOrFail();
        $server = $archive->storageServer;
        if (! $archive->destination_key) {
            $this->failed(null);

            return;
        }

        if ($archive->gatewayServer && $archive->gatewayServer->effectiveBaseUrl() && $archive->gatewayServer->api_secret) {
            $tracks = AudioTrack::whereIn('id', $archive->track_ids)->get()->keyBy('id');
            $items = [];
            foreach ($archive->track_ids as $trackId) {
                $track = $tracks->get($trackId);
                if (! $track || $track->probe_status !== 'done' || ! $track->file_path) {
                    $this->failed(null);

                    return;
                }
                $fileName = basename(str_replace('\\', '/', (string) $track->file_name));
                $items[] = [
                    'path' => (string) $track->file_path,
                    'name' => "{$track->id}-{$fileName}",
                ];
            }

            try {
                app(GatewayClientService::class)->submitZipBuild($archive->gatewayServer, [
                    'archive_uuid' => (string) $archive->uuid,
                    'dest_path' => (string) $archive->destination_key,
                    'archive_name' => (string) $archive->archive_name,
                    'mode' => 'store',
                    'items' => $items,
                    'callback_url' => url('/api/gateway/v1/callbacks/zip'),
                ]);

                $archive->update(['stage' => 'Gateway ZIP oluşturma kuyruğuna gönderildi']);

                return;
            } catch (Throwable $gatewayError) {
                report($gatewayError);
                $this->failed($gatewayError);

                return;
            }
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory('season-archives');
        $temporaryPath = $disk->path("season-archives/{$this->uuid}.zip.part");
        $zip = new ZipArchive;
        $temporaryFiles = [];
        $opened = false;
        $uploadStarted = false;
        $movedLocal = false;
        $storedPath = null;
        $relativePath = $archive->destination_key;
        $cancelDetected = false;
        $lastCancelCheck = 0.0;

        $shouldCancel = function () use (&$lastCancelCheck, &$cancelDetected): bool {
            if ($cancelDetected) {
                return true;
            }

            $now = microtime(true);
            if ($now - $lastCancelCheck < 0.25) {
                return false;
            }
            $lastCancelCheck = $now;

            if ($this->isCancelled()) {
                $cancelDetected = true;

                return true;
            }

            return false;
        };

        $tracks = AudioTrack::with('storageServer')->whereIn('id', $archive->track_ids)->get()->keyBy('id');

        try {
            $opened = $zip->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
            if (! $opened) {
                throw new RuntimeException('ZIP dosyası oluşturulamadı.');
            }

            foreach ($archive->track_ids as $index => $trackId) {
                if ($this->isCancelled()) {
                    $cancelDetected = true;

                    return;
                }

                $track = $tracks->get($trackId);
                if (! $track || $track->probe_status !== 'done' || ! $track->file_path) {
                    throw new RuntimeException('Sezon paketindeki ses dosyalarından biri artık hazır değil.');
                }

                if ($track->storageServer) {
                    $source = $storage->downloadToTemp($track->storageServer, $track->file_path, $shouldCancel);
                    $temporaryFiles[] = $source;
                } else {
                    $source = $disk->path($track->file_path);
                }

                if ($this->isCancelled()) {
                    $cancelDetected = true;

                    return;
                }

                $fileName = basename(str_replace('\\', '/', $track->file_name));
                $entry = "{$track->id}-{$fileName}";
                if (! is_file($source) || ! $zip->addFile($source, $entry) || ! $zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                    throw new RuntimeException('Sezon paketine ses dosyası eklenemedi.');
                }

                $this->progress($archive, 1 + (int) floor(54 * ($index + 1) / count($archive->track_ids)), 'Ses dosyaları hazırlanıyor');
            }

            if ($this->isCancelled()) {
                $cancelDetected = true;

                return;
            }

            $this->progress($archive, 55, 'ZIP dosyası yazılıyor');
            if (method_exists($zip, 'registerProgressCallback')) {
                $zip->registerProgressCallback(0.05, fn (float $fraction) => $this->progress(
                    $archive, 55 + (int) floor(20 * $fraction), 'ZIP dosyası yazılıyor'
                ));
            }
            if (method_exists($zip, 'registerCancelCallback')) {
                $zip->registerCancelCallback(fn (): int => $shouldCancel() ? -1 : 0);
            }
            $closed = $zip->close();
            $opened = false;
            if ($cancelDetected || $this->isCancelled()) {
                $cancelDetected = true;

                return;
            }
            if (! $closed) {
                throw new RuntimeException('Sezon paketi yazılamadı.');
            }

            if ($server) {
                $storedPath = $storage->storedPath($server, $relativePath);
                $archive->update(['file_path' => $storedPath]);
                $uploadStarted = true;
                $this->progress($archive, 75, 'Depolama sunucusuna aktarılıyor');
                $result = $storage->upload(
                    $server,
                    $temporaryPath,
                    $relativePath,
                    'application/zip',
                    fn (float $fraction) => $this->progress(
                        $archive, 75 + (int) floor(24 * $fraction), 'Depolama sunucusuna aktarılıyor'
                    ),
                    $shouldCancel
                );
                $filePath = $result['path'];
            } else {
                $this->progress($archive, 75, 'Yerel depolamaya kaydediliyor');
                if ($this->isCancelled()) {
                    $cancelDetected = true;

                    return;
                }
                $archive->update(['file_path' => $relativePath]);
                if (! $disk->move("season-archives/{$this->uuid}.zip.part", $relativePath)) {
                    throw new RuntimeException('ZIP dosyası yerel depolamaya kaydedilemedi.');
                }
                $movedLocal = true;
                $filePath = $relativePath;
            }

            $completed = DB::transaction(function () use ($filePath): bool {
                $locked = SeasonArchive::where('uuid', $this->uuid)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'processing' || Cache::get(self::cancelCacheKey($this->uuid))) {
                    return false;
                }

                $locked->update([
                    'file_path' => $filePath,
                    'status' => 'ready',
                    'progress' => 100,
                    'stage' => 'İndirmeye hazır',
                    'expires_at' => now()->addDays(3),
                ]);

                return true;
            }, 3);

            if (! $completed) {
                $cancelDetected = true;
                $this->cleanupDestinationFile($storage, $server, $storedPath, $movedLocal ? $relativePath : null);

                return;
            }

            $archive->refresh();
            $archive->requesters()->each(fn (User $user) => $user->notify(new MediaReadyNotification(
                'Sezon ZIP paketi hazır',
                $archive->archive_name,
                route('season-archives.download', ['uuid' => $this->uuid], false),
            )));
        } catch (Throwable $error) {
            if ($cancelDetected || $this->isCancelled()) {
                $this->cleanupDestinationFile(
                    $storage,
                    $server,
                    $uploadStarted ? $storedPath : null,
                    $movedLocal ? $relativePath : null
                );

                return;
            }

            if ($uploadStarted && $server && $storedPath) {
                $storage->delete($server, $storedPath);
            }

            throw $error;
        } finally {
            if ($opened) {
                @$zip->close();
            }
            @unlink($temporaryPath);
            SeasonArchive::cleanupLocalTempFiles($this->uuid);
            foreach ($temporaryFiles as $temporaryFile) {
                @unlink($temporaryFile);
            }
        }
    }

    private function isCancelled(): bool
    {
        if (Cache::get(self::cancelCacheKey($this->uuid))) {
            return true;
        }

        return ! SeasonArchive::where('uuid', $this->uuid)->whereIn('status', ['queued', 'processing'])->exists();
    }

    private function cleanupDestinationFile(ExternalStorageService $storage, ?StorageServer $server, ?string $remotePath, ?string $localRelativePath): void
    {
        if ($server && $remotePath) {
            $storage->delete($server, $remotePath);
        }

        if ($localRelativePath) {
            Storage::disk('local')->delete($localRelativePath);
        }
    }

    private function progress(SeasonArchive $archive, int $progress, string $stage): void
    {
        if ($progress > $archive->progress || $stage !== $archive->stage) {
            $archive->update(['progress' => max($progress, $archive->progress), 'stage' => $stage]);
        }
    }

    public function failed(?Throwable $error): void
    {
        SeasonArchive::where('uuid', $this->uuid)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'stage' => 'ZIP paketi hazırlanamadı',
            'expires_at' => now()->addDays(3),
        ]);
    }
}
