<?php

namespace App\Services;

use App\Models\StorageServer;
use App\Models\StorageTransfer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Throwable;

class StorageTransferService
{
    private const REFERENCES = [
        ['audio_tracks', 'file_path', 'public_url', 'probe_status', ['pending', 'scanning']],
        ['track_subtitles', 'file_path', 'public_url', null, []],
    ];

    public function __construct(private readonly ExternalStorageService $storage) {}

    public function process(StorageTransfer $transfer): void
    {
        $transfer->load('source', 'target');
        $source = $transfer->source;
        $target = $transfer->target;
        if (! $source || ! $target
            || hash('sha256', $this->storage->transferRoot($source)) !== $transfer->source_root
            || hash('sha256', $this->storage->transferRoot($target)) !== $transfer->target_root) {
            throw new RuntimeException('Kaynak veya hedef depolama konumu değişti.');
        }

        if ($transfer->status === 'copying' && ! $this->files($transfer)->exists()) {
            $transfer->update(['status' => 'inventory']);
        }

        $deadline = microtime(true) + 60;
        do {
            $continue = match ($transfer->status) {
                'queued', 'inventory', 'retained', 'cleaning' => $this->inventory($transfer, $source),
                'copying' => $this->moveBatch($transfer, $source, $target, $deadline),
                default => false,
            };
        } while ($continue && microtime(true) < $deadline);
    }

    private function inventory(StorageTransfer $transfer, StorageServer $source): bool
    {
        $transfer->update(['status' => 'inventory', 'message' => 'İçeriklere bağlı dosyalar listeleniyor.']);
        $this->discoverFiles($transfer, $source);
        $transfer->update([
            'status' => 'copying',
            'cleanup_at' => null,
            'message' => 'İçerik dosyaları doğrulanarak taşınıyor.',
        ]);

        return true;
    }

    private function discoverFiles(StorageTransfer $transfer, StorageServer $source): bool
    {
        $changed = false;
        foreach (self::REFERENCES as [$table, $pathColumn, $urlColumn]) {
            DB::table($table)->where('storage_server_id', $source->id)
                ->select('id', $pathColumn, $urlColumn)
                ->eachById(function (stdClass $record) use ($transfer, $source, $pathColumn, $urlColumn, &$changed) {
                    $path = $record->{$pathColumn} ?: $this->pathFromPublicUrl($source, $record->{$urlColumn});
                    if ($path && $this->registerFile($transfer, $path)) {
                        $changed = true;
                    }
                });
        }

        return $changed;
    }

    private function pathFromPublicUrl(StorageServer $source, ?string $url): ?string
    {
        $prefix = $this->storage->buildPublicUrl($source, '');
        if (! $url || ! $prefix || ! str_starts_with($url, $prefix)) {
            return null;
        }

        $path = rawurldecode(substr($url, strlen($prefix)));

        return $path !== '' && $this->storage->buildPublicUrl($source, $path) === $url ? $path : null;
    }

    private function registerFile(StorageTransfer $transfer, string $path): int
    {
        $hash = hash('sha256', $path);
        $registered = DB::table('storage_transfer_files')->where('storage_transfer_id', $transfer->id);
        $inserted = $registered->insertOrIgnore([
            'storage_transfer_id' => $transfer->id,
            'source_path' => $path,
            'path_hash' => $hash,
            'status' => 'pending',
            'catalog_file' => true,
        ]);

        return $inserted ?: $registered->where('path_hash', $hash)
            ->where(fn (Builder $file) => $file->where('catalog_file', false)->orWhereIn('status', ['cleaned', 'skipped', 'preserved']))
            ->update(['catalog_file' => true, 'status' => 'pending', 'progress' => 0, 'stage' => null, 'checksum' => null, 'error' => null]);
    }

    private function moveBatch(StorageTransfer $transfer, StorageServer $source, StorageServer $target, float $deadline): bool
    {
        $statuses = $this->hasUnresolvedLinks($source->id) ? ['pending'] : ['pending', 'copied'];
        $files = $this->files($transfer)->whereIn('status', $statuses)->orderBy('id')->limit(20)->get();
        $attempted = false;

        foreach ($files as $file) {
            if ($this->sourceIsBusy($source, $file->source_path)) {
                continue;
            }

            $attempted = true;
            $transfer->update(['current_path' => $file->source_path]);
            try {
                $hasReferences = $this->hasReferences($source, $file->source_path);
                if ($file->status === 'pending' && ! $hasReferences) {
                    $this->files($transfer)->where('id', $file->id)->update(['status' => 'skipped', 'stage' => null]);

                    continue;
                }
                if ($hasReferences) {
                    $this->copyFile($transfer, $source, $target, $file);
                }

                $copied = $this->files($transfer)->where('id', $file->id)->where('status', 'copied')->first();
                if ($copied && ! $this->hasUnresolvedLinks($source->id)) {
                    $this->cleanFile($transfer, $source, $target, $copied);
                }
            } catch (Throwable $error) {
                $this->failFile($transfer, $file, $error);
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
        }

        if ($this->files($transfer)->where('status', 'pending')->exists()) {
            return false;
        }
        if ($this->files($transfer)->where('status', 'failed')->exists()) {
            $this->pause($transfer, 'copying', 'Bazı dosyalar taşınamadı. Ayrıntıları kontrol edip yeniden deneyin.');

            return false;
        }
        if ($this->hasUnresolvedLinks($source->id)) {
            $this->pause($transfer, 'inventory', 'Kaynakta dosya yolu doğrulanamayan eski bağlantılar var. Kaynak dosyalar korundu.');

            return false;
        }
        if ($this->files($transfer)->where('status', 'copied')->exists()) {
            return $attempted;
        }

        if ($this->discoverFiles($transfer, $source)) {
            return true;
        }

        $transfer->update(['status' => 'completed', 'current_path' => null, 'message' => 'Depolama transferi tamamlandı.']);

        return false;
    }

    private function copyFile(StorageTransfer $transfer, StorageServer $source, StorageServer $target, stdClass $file): void
    {
        $path = $file->source_path;
        if (! $this->storage->fileExists($source, $path)) {
            if ($this->hasReferences($source, $path)) {
                throw new RuntimeException('Kayıtlı kaynak dosya bulunamadı.');
            }
            $this->files($transfer)->where('id', $file->id)->update(['status' => 'cleaned', 'progress' => 100, 'stage' => null]);

            return;
        }

        $relative = $this->storage->relativeTransferPath($source, $path);
        $destination = $this->storage->storedPath($target, $relative);
        if ($this->hasProtectedReferences($target, $destination)) {
            throw new RuntimeException('Hedefteki yol bir sezon paketi veya dönüştürme çıktısı tarafından kullanılıyor.');
        }
        $fileQuery = $this->files($transfer)->where('id', $file->id);
        $fileQuery->update(['progress' => 0, 'stage' => 'reading']);
        $temporary = $this->storage->downloadToTemp($source, $path);
        try {
            $checksum = $this->checksum($temporary);
            $destinationExists = $this->storage->fileExists($target, $destination);
            if ($destinationExists && ! $file->checksum && ! $this->hasReferences($target, $destination)) {
                throw new RuntimeException('Hedefte bu içeriğe ait olmayan bir dosya var. Dosya korundu.');
            }
            if (! $destinationExists) {
                $mime = mime_content_type($temporary) ?: 'application/octet-stream';
                $fileQuery->update(['stage' => 'uploading', 'checksum' => $checksum]);
                $lastProgress = 0;
                $lastUpdate = 0.0;
                $this->storage->upload($target, $temporary, $relative, $mime,
                    function (float $fraction) use ($fileQuery, &$lastProgress, &$lastUpdate): void {
                        $progress = min(99, (int) floor($fraction * 100));
                        $now = microtime(true);
                        if ($progress <= $lastProgress || ($progress < 99 && $now - $lastUpdate < 0.3)) {
                            return;
                        }

                        $fileQuery->update(['progress' => $progress]);
                        $lastProgress = $progress;
                        $lastUpdate = $now;
                    }
                );
            }
            $fileQuery->update(['progress' => 99, 'stage' => 'verifying']);
            if ($this->remoteChecksum($target, $destination) !== $checksum) {
                throw new RuntimeException('Hedefte aynı adlı farklı bir dosya var veya kopya doğrulanamadı.');
            }
        } finally {
            @unlink($temporary);
        }

        DB::transaction(function () use ($transfer, $source, $target, $file, $path, $destination, $checksum) {
            if ($this->sourceIsBusy($source, $path)) {
                return;
            }

            foreach (self::REFERENCES as [$table, $pathColumn, $urlColumn, $status, $busy]) {
                $records = $this->references($table, $pathColumn, $urlColumn, $source, $path);
                if ($status) {
                    $records->whereNotIn($status, $busy);
                }
                $updates = ['storage_server_id' => $target->id, $pathColumn => $destination, 'updated_at' => now()];
                if ($urlColumn) {
                    $updates[$urlColumn] = $this->storage->buildPublicUrl($target, $destination);
                }
                $records->update($updates);
            }

            if (! $this->hasReferences($source, $path)) {
                $this->files($transfer)->where('id', $file->id)->update(['status' => 'copied', 'stage' => null, 'checksum' => $checksum]);
            }
        }, 3);
    }

    private function cleanFile(StorageTransfer $transfer, StorageServer $source, StorageServer $target, stdClass $file): void
    {
        if ($this->hasProtectedReferences($source, $file->source_path)) {
            $this->files($transfer)->where('id', $file->id)->update(['status' => 'preserved', 'progress' => 100, 'stage' => null]);

            return;
        }

        $this->files($transfer)->where('id', $file->id)->update(['progress' => 99, 'stage' => 'cleaning']);
        $path = $file->source_path;
        if ($this->storage->fileExists($source, $path)) {
            $destination = $this->storage->storedPath($target, $this->storage->relativeTransferPath($source, $path));
            if (! $this->storage->fileExists($target, $destination)
                || $this->remoteChecksum($target, $destination) !== $file->checksum
                || $this->remoteChecksum($source, $path) !== $file->checksum) {
                throw new RuntimeException('Kaynak veya hedef kopya değişti. Kaynak dosya korundu.');
            }
            if ($this->hasReferences($source, $path) || $this->hasProtectedReferences($source, $path)) {
                throw new RuntimeException('Kaynak dosya halen uygulama tarafından kullanılıyor.');
            }

            $this->storage->delete($source, $path);
            if ($this->storage->fileExists($source, $path)) {
                throw new RuntimeException('Doğrulanan kaynak kopya silinemedi.');
            }
        }

        $this->files($transfer)->where('id', $file->id)->update(['status' => 'cleaned', 'progress' => 100, 'stage' => null]);
    }

    private function failFile(StorageTransfer $transfer, stdClass $file, Throwable $error): void
    {
        report($error);
        $this->files($transfer)->where('id', $file->id)->update([
            'status' => 'failed',
            'error' => $this->errorMessage($error),
        ]);
    }

    public function pause(StorageTransfer $transfer, string $resumeStatus, string $message): void
    {
        $transfer->update(['status' => 'failed', 'resume_status' => $resumeStatus, 'message' => $message]);
    }

    public function errorMessage(Throwable $error): string
    {
        $message = $error instanceof RuntimeException ? $error->getMessage() : '';
        $message = preg_replace('~\b(?:https?|ftps?)://\S+~i', '[depolama adresi]', $message) ?? '';

        return $message !== '' ? mb_substr($message, 0, 350) : 'Depolama işlemi tamamlanamadı.';
    }

    private function remoteChecksum(StorageServer $server, string $path): string
    {
        $temporary = $this->storage->downloadToTemp($server, $path);
        try {
            return $this->checksum($temporary);
        } finally {
            @unlink($temporary);
        }
    }

    private function checksum(string $file): string
    {
        $checksum = hash_file('sha256', $file);
        if ($checksum === false) {
            throw new RuntimeException('Dosyanın SHA-256 özeti hesaplanamadı.');
        }

        return $checksum;
    }

    private function sourceIsBusy(StorageServer $source, string $path): bool
    {
        foreach (self::REFERENCES as [$table, $pathColumn, $urlColumn, $status, $busy]) {
            if ($status && $this->references($table, $pathColumn, $urlColumn, $source, $path)->whereIn($status, $busy)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function hasReferences(StorageServer $source, string $path): bool
    {
        foreach (self::REFERENCES as [$table, $pathColumn, $urlColumn]) {
            if ($this->references($table, $pathColumn, $urlColumn, $source, $path)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function hasProtectedReferences(StorageServer $server, string $path): bool
    {
        return $this->references('conversion_jobs', 'output_path', 'output_public_url', $server, $path)->exists()
            || $this->references('season_archives', 'file_path', null, $server, $path)->exists();
    }

    private function hasUnresolvedLinks(int $serverId): bool
    {
        foreach (self::REFERENCES as [$table, $pathColumn, $urlColumn]) {
            if ($urlColumn && DB::table($table)->where('storage_server_id', $serverId)
                ->where(fn (Builder $query) => $query->whereNull($pathColumn)->orWhere($pathColumn, ''))
                ->whereNotNull($urlColumn)->where($urlColumn, '!=', '')->exists()) {
                return true;
            }
        }

        return false;
    }

    private function references(string $table, string $pathColumn, ?string $urlColumn, StorageServer $source, string $path): Builder
    {
        $binary = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'BINARY ' : '';
        $url = $urlColumn ? $this->storage->buildPublicUrl($source, $path) : null;

        return DB::table($table)->where('storage_server_id', $source->id)
            ->where(function (Builder $query) use ($pathColumn, $path, $binary, $urlColumn, $url) {
                $query->whereRaw("{$binary}{$pathColumn} = ?", [$path]);
                if ($url !== null) {
                    $query->orWhere(fn (Builder $legacy) => $legacy
                        ->where(fn (Builder $empty) => $empty->whereNull($pathColumn)->orWhere($pathColumn, ''))
                        ->whereRaw("{$binary}{$urlColumn} = ?", [$url]));
                }
            });
    }

    private function files(StorageTransfer $transfer): Builder
    {
        return DB::table('storage_transfer_files')->where('storage_transfer_id', $transfer->id)->where('catalog_file', true);
    }
}
