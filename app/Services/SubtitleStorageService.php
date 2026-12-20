<?php

namespace App\Services;

use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\MediaItem;
use App\Models\TrackSubtitle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SubtitleStorageService
{
    public function __construct(
        private readonly GatewayClientService $gateways,
        private readonly AudioFileNamer $namer,
    ) {}

    /** @return array{file_name: string, file_path: string, public_url: ?string} */
    public function upload(MediaItem $media, ?GatewayServer $gateway, UploadedFile $file, string $fileName): array
    {
        [$fileName, $relativePath] = $this->availablePath($media, $gateway, $fileName);
        if ($gateway) {
            $this->gateways->uploadFile($gateway, $file->getRealPath(), $relativePath, $fileName);

            return ['file_name' => $fileName, 'file_path' => $relativePath, 'public_url' => null];
        }

        $path = $file->storeAs(dirname($relativePath), $fileName, 'local');
        if (! $path) {
            throw new RuntimeException('Altyazı kaydedilemedi.');
        }

        return ['file_name' => $fileName, 'file_path' => $path, 'public_url' => null];
    }

    public function rename(TrackSubtitle $subtitle, MediaItem $media, string $fileName): void
    {
        $gateway = $subtitle->gatewayServer;
        [$fileName, $relativePath] = $this->availablePath($media, $gateway, $fileName, $subtitle);

        if ($subtitle->file_path === $relativePath) {
            $subtitle->update(['file_name' => $fileName]);

            return;
        }

        if (TrackSubtitle::where('gateway_server_id', $gateway?->id)
            ->where('file_path', $subtitle->file_path)
            ->whereKeyNot($subtitle->id)
            ->exists()) {
            throw new RuntimeException('Altyazı dosyası başka bir kayıt tarafından da kullanılıyor.');
        }

        if ($gateway) {
            $this->gateways->renameFile($gateway, [
                'old_path' => $subtitle->file_path,
                'new_path' => $relativePath,
            ]);
            GatewayFileReplica::where('gateway_server_id', $gateway->id)
                ->where('fileable_type', $subtitle->getMorphClass())
                ->where('fileable_id', $subtitle->id)
                ->where('file_path', $subtitle->file_path)
                ->update(['file_path' => $relativePath]);
        } else {
            if (! Storage::disk('local')->makeDirectory(dirname($relativePath))
                || ! Storage::disk('local')->move($subtitle->file_path, $relativePath)) {
                throw new RuntimeException('Altyazı dosyası yeniden adlandırılamadı.');
            }
        }

        $subtitle->update(['file_name' => $fileName, 'file_path' => $relativePath, 'public_url' => null]);
    }

    /** @return array{string, string} */
    private function availablePath(MediaItem $media, ?GatewayServer $gateway, string $fileName, ?TrackSubtitle $current = null): array
    {
        $directory = $this->namer->filesDir($media).'/subtitles';
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $stem = pathinfo($fileName, PATHINFO_FILENAME);

        for ($counter = 1; $counter <= 10000; $counter++) {
            $candidate = $stem.($counter > 1 ? '.'.$counter : '').'.'.$extension;
            $relativePath = $directory.'/'.$candidate;
            if ($current && $current->file_path === $relativePath) {
                return [$candidate, $relativePath];
            }

            $registered = TrackSubtitle::where('gateway_server_id', $gateway?->id)
                ->where('file_path', $relativePath)
                ->exists();

            if ($registered) {
                continue;
            }

            $exists = $gateway
                ? (bool) (($this->gateways->existsBatch($gateway, [$relativePath])['results'][$relativePath] ?? false))
                : Storage::disk('local')->exists($relativePath);

            if (! $exists) {
                return [$candidate, $relativePath];
            }
        }

        throw new RuntimeException('Altyazı için uygun bir dosya adı bulunamadı.');
    }
}
