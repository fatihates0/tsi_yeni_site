<?php

namespace App\Jobs;

use App\Models\AudioTrack;
use App\Models\SeasonArchive;
use App\Models\User;
use App\Notifications\MediaReadyNotification;
use App\Services\ExternalStorageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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

    public function handle(ExternalStorageService $storage): void
    {
        $claimed = SeasonArchive::where('uuid', $this->uuid)->where('status', 'queued')->update([
            'status' => 'processing',
            'progress' => 1,
            'stage' => 'Ses dosyaları hazırlanıyor',
        ]);
        if (! $claimed) {
            return;
        }

        $archive = SeasonArchive::with('storageServer')->where('uuid', $this->uuid)->firstOrFail();
        $server = $archive->storageServer;
        if (! $archive->destination_key) {
            $this->failed(null);

            return;
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory('season-archives');
        $temporaryPath = $disk->path("season-archives/{$this->uuid}.zip.part");
        $zip = new ZipArchive;
        $temporaryFiles = [];
        $opened = false;
        $tracks = AudioTrack::with('storageServer')->whereIn('id', $archive->track_ids)->get()->keyBy('id');

        try {
            $opened = $zip->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
            if (! $opened) {
                throw new RuntimeException('ZIP dosyası oluşturulamadı.');
            }

            foreach ($archive->track_ids as $index => $trackId) {
                $track = $tracks->get($trackId);
                if (! $track || $track->probe_status !== 'done' || ! $track->file_path) {
                    throw new RuntimeException('Sezon paketindeki ses dosyalarından biri artık hazır değil.');
                }

                if ($track->storageServer) {
                    $source = $storage->downloadToTemp($track->storageServer, $track->file_path);
                    $temporaryFiles[] = $source;
                } else {
                    $source = $disk->path($track->file_path);
                }

                $fileName = basename(str_replace('\\', '/', $track->file_name));
                $entry = "{$track->id}-{$fileName}";
                if (! is_file($source) || ! $zip->addFile($source, $entry) || ! $zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                    throw new RuntimeException('Sezon paketine ses dosyası eklenemedi.');
                }

                $this->progress($archive, 1 + (int) floor(54 * ($index + 1) / count($archive->track_ids)), 'Ses dosyaları hazırlanıyor');
            }

            $this->progress($archive, 55, 'ZIP dosyası yazılıyor');
            if (method_exists($zip, 'registerProgressCallback')) {
                $zip->registerProgressCallback(0.05, fn (float $fraction) => $this->progress(
                    $archive, 55 + (int) floor(20 * $fraction), 'ZIP dosyası yazılıyor'
                ));
            }
            $closed = $zip->close();
            $opened = false;
            if (! $closed) {
                throw new RuntimeException('Sezon paketi yazılamadı.');
            }

            $relativePath = $archive->destination_key;
            if ($server) {
                $archive->update(['file_path' => $storage->storedPath($server, $relativePath)]);
                $this->progress($archive, 75, 'Depolama sunucusuna aktarılıyor');
                $result = $storage->upload($server, $temporaryPath, $relativePath, 'application/zip',
                    fn (float $fraction) => $this->progress(
                        $archive, 75 + (int) floor(24 * $fraction), 'Depolama sunucusuna aktarılıyor'
                    )
                );
                $filePath = $result['path'];
            } else {
                $this->progress($archive, 75, 'Yerel depolamaya kaydediliyor');
                $archive->update(['file_path' => $relativePath]);
                if (! $disk->move("season-archives/{$this->uuid}.zip.part", $relativePath)) {
                    throw new RuntimeException('ZIP dosyası yerel depolamaya kaydedilemedi.');
                }
                $filePath = $relativePath;
            }

            $archive->update([
                'file_path' => $filePath,
                'status' => 'ready',
                'progress' => 100,
                'stage' => 'İndirmeye hazır',
                'expires_at' => now()->addDays(3),
            ]);

            $archive->requesters()->each(fn (User $user) => $user->notify(new MediaReadyNotification(
                'Sezon ZIP paketi hazır',
                $archive->archive_name,
                route('season-archives.download', ['uuid' => $this->uuid], false),
            )));
        } finally {
            if ($opened) {
                @$zip->close();
            }
            @unlink($temporaryPath);
            foreach ($temporaryFiles as $temporaryFile) {
                @unlink($temporaryFile);
            }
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
