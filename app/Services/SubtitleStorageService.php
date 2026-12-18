<?php

namespace App\Services;

use App\Models\MediaItem;
use App\Models\StorageServer;
use App\Models\TrackSubtitle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SubtitleStorageService
{
    public function __construct(
        private readonly ExternalStorageService $storage,
        private readonly AudioFileNamer $namer,
    ) {}

    /** @return array{file_name: string, file_path: string, public_url: ?string} */
    public function upload(MediaItem $media, ?StorageServer $server, UploadedFile $file, string $fileName): array
    {
        [$fileName, $relativePath] = $this->availablePath($media, $server, $fileName);
        if ($server) {
            $uploaded = $this->storage->upload($server, $file->getRealPath(), $relativePath, $file->getMimeType());
        } else {
            $path = $file->storeAs(dirname($relativePath), $fileName, 'local');
            if (! $path) {
                throw new RuntimeException('Altyazı kaydedilemedi.');
            }
            $uploaded = ['path' => $path, 'public_url' => null];
        }

        return ['file_name' => $fileName, 'file_path' => $uploaded['path'], 'public_url' => $uploaded['public_url']];
    }

    public function rename(TrackSubtitle $subtitle, MediaItem $media, string $fileName): void
    {
        $server = $subtitle->storageServer;
        [$fileName, $relativePath] = $this->availablePath($media, $server, $fileName, $subtitle);
        $targetPath = $server ? $this->storage->storedPath($server, $relativePath) : $relativePath;

        if ($subtitle->file_path === $targetPath) {
            $subtitle->update(['file_name' => $fileName]);

            return;
        }

        if (TrackSubtitle::where('storage_server_id', $server?->id)
            ->where('file_path', $subtitle->file_path)
            ->whereKeyNot($subtitle->id)
            ->exists()) {
            throw new RuntimeException('Altyazı dosyası başka bir kayıt tarafından da kullanılıyor.');
        }

        if ($server) {
            $moved = $this->storage->rename($server, $subtitle->file_path, $relativePath);
        } else {
            if (! Storage::disk('local')->makeDirectory(dirname($relativePath))
                || ! Storage::disk('local')->move($subtitle->file_path, $relativePath)) {
                throw new RuntimeException('Altyazı dosyası yeniden adlandırılamadı.');
            }
            $moved = ['path' => $relativePath, 'public_url' => null];
        }

        $subtitle->update(['file_name' => $fileName, 'file_path' => $moved['path'], 'public_url' => $moved['public_url']]);
    }

    /** @return array{string, string} */
    private function availablePath(MediaItem $media, ?StorageServer $server, string $fileName, ?TrackSubtitle $current = null): array
    {
        $directory = $this->namer->filesDir($media).'/subtitles';
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $stem = pathinfo($fileName, PATHINFO_FILENAME);

        for ($counter = 1; $counter <= 10000; $counter++) {
            $candidate = $stem.($counter > 1 ? '.'.$counter : '').'.'.$extension;
            $relativePath = $directory.'/'.$candidate;
            $storedPath = $server ? $this->storage->storedPath($server, $relativePath) : $relativePath;
            if ($current && $current->file_path === $storedPath) {
                return [$candidate, $relativePath];
            }

            $registered = TrackSubtitle::where('storage_server_id', $server?->id)
                ->where('file_path', $storedPath)
                ->exists();
            $exists = $registered || ($server
                ? $this->storage->fileExists($server, $storedPath)
                : Storage::disk('local')->exists($storedPath));
            if (! $exists) {
                return [$candidate, $relativePath];
            }
        }

        throw new RuntimeException('Altyazı için uygun bir dosya adı bulunamadı.');
    }
}
