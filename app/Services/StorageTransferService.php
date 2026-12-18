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
    private const RETENTION_HOURS = 24;

    private const REFERENCES = [
        ['audio_tracks', 'file_path', 'public_url', 'probe_status', ['pending', 'scanning']],
        ['track_subtitles', 'file_path', 'public_url', null, []],
        ['conversion_jobs', 'output_path', 'output_public_url', 'status', ['queued', 'processing']],
        ['season_archives', 'file_path', null, 'status', ['queued', 'processing']],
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

        $deadline = microtime(true) + 60;
        do {
            $continue = match ($transfer->status) {
                'queued' => $this->initialize($transfer, $source, $target),
                'inventory' => $this->inventory($transfer, $source),
                'copying' => $this->copyBatch($transfer, $source, $target, $deadline),
                'retained' => $this->beginCleanup($transfer),
                'cleaning' => $this->cleanBatch($transfer, $source, $target, $deadline),
                default => false,
            };
        } while ($continue && microtime(true) < $deadline);
    }

    private function initialize(StorageTransfer $transfer, StorageServer $source, StorageServer $target): bool
    {
        $connection = $this->storage->testConnection($target);
        if (! ($connection['ok'] ?? false)) {
            throw new RuntimeException('Hedef depolama sunucusuna yazılamadı.');
        }

        DB::transaction(function () use ($transfer, $source, $target) {
            StorageServer::whereIn('id', [$source->id, $target->id])->orderBy('id')->lockForUpdate()->get();
            $target->update(['is_active' => true]);
            $source->update(['is_active' => false]);
            $transfer->update(['status' => 'inventory', 'message' => 'Kaynak dosyalar listeleniyor.']);
        }, 3);

        return true;
    }

    private function inventory(StorageTransfer $transfer, StorageServer $source): bool
    {
        $added = 0;
        foreach ($this->storage->listTransferFiles($source) as $path) {
            $added += $this->registerFile($transfer, $path);
        }

        foreach (self::REFERENCES as [$table, $pathColumn]) {
            DB::table($table)->where('storage_server_id', $source->id)
                ->whereNotNull($pathColumn)->where($pathColumn, '!=', '')
                ->select('id', $pathColumn)
                ->eachById(function (stdClass $record) use ($transfer, $pathColumn, &$added) {
                    $added += $this->registerFile($transfer, $record->{$pathColumn});
                });
        }

        $transfer->update([
            'status' => 'copying',
            'cleanup_at' => $added > 0 ? null : $transfer->cleanup_at,
            'message' => 'Dosyalar kopyalanıp doğrulanıyor.',
        ]);

        return true;
    }

    private function registerFile(StorageTransfer $transfer, string $path): int
    {
        $hash = hash('sha256', $path);
        $inserted = $this->files($transfer)->insertOrIgnore([
            'storage_transfer_id' => $transfer->id,
            'source_path' => $path,
            'path_hash' => $hash,
            'status' => 'pending',
        ]);

        return $inserted ?: $this->files($transfer)->where('path_hash', $hash)->where('status', 'cleaned')
            ->update(['status' => 'pending', 'checksum' => null, 'error' => null]);
    }

    private function copyBatch(StorageTransfer $transfer, StorageServer $source, StorageServer $target, float $deadline): bool
    {
        $files = $this->files($transfer)->where('status', 'pending')->orderBy('id')->limit(20)->get();
        foreach ($files as $file) {
            if ($this->sourceIsBusy($source, $file->source_path)) {
                continue;
            }
            $transfer->update(['current_path' => $file->source_path]);
            try {
                $this->copyFile($transfer, $source, $target, $file);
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
            $this->pause($transfer, 'copying', 'Bazı dosyalar aktarılamadı. Ayrıntıları kontrol edip yeniden deneyin.');

            return false;
        }

        if ($this->hasUnresolvedLinks($source->id)) {
            $this->pause($transfer, 'inventory', 'Kaynakta dosya yolu doğrulanamayan eski bağlantılar var. Kaynak dosyalar korundu.');

            return false;
        }

        if ($transfer->cleanup_at) {
            $transfer->update(['status' => 'cleaning', 'message' => 'Doğrulanan kaynak kopyaları temizleniyor.']);

            return true;
        }

        $transfer->update([
            'status' => 'retained',
            'message' => 'Aktarım tamamlandı. Önceden açılmış indirmeler için kaynak kopyalar bekletiliyor.',
            'current_path' => null,
            'cleanup_at' => now()->addHours(self::RETENTION_HOURS),
        ]);

        return false;
    }

    private function copyFile(StorageTransfer $transfer, StorageServer $source, StorageServer $target, stdClass $file): void
    {
        $path = $file->source_path;
        if (! $this->storage->fileExists($source, $path)) {
            if ($this->hasReferences($source, $path)) {
                throw new RuntimeException('Kayıtlı kaynak dosya bulunamadı.');
            }
            $this->files($transfer)->where('id', $file->id)->update(['status' => 'cleaned']);

            return;
        }

        $relative = $this->storage->relativeTransferPath($source, $path);
        $destination = $this->storage->storedPath($target, $relative);
        $temporary = $this->storage->downloadToTemp($source, $path);
        try {
            $checksum = $this->checksum($temporary);
            if (! $this->storage->fileExists($target, $destination)) {
                $mime = mime_content_type($temporary) ?: 'application/octet-stream';
                $this->storage->upload($target, $temporary, $relative, $mime);
            }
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
                $this->files($transfer)->where('id', $file->id)->update(['status' => 'copied', 'checksum' => $checksum]);
            }
        }, 3);
    }

    private function beginCleanup(StorageTransfer $transfer): bool
    {
        if ($transfer->cleanup_at?->isFuture()) {
            return false;
        }

        $transfer->update(['status' => 'inventory', 'message' => 'Kaynak son kez taranıyor.']);

        return true;
    }

    private function cleanBatch(StorageTransfer $transfer, StorageServer $source, StorageServer $target, float $deadline): bool
    {
        $files = $this->files($transfer)->where('status', 'copied')->orderBy('id')->limit(20)->get();
        foreach ($files as $file) {
            $transfer->update(['current_path' => $file->source_path]);
            try {
                if ($this->hasReferences($source, $file->source_path)) {
                    $this->files($transfer)->where('id', $file->id)->update(['status' => 'pending']);
                    $transfer->update(['status' => 'copying', 'cleanup_at' => null]);

                    return true;
                }
                $this->cleanFile($transfer, $source, $target, $file);
            } catch (Throwable $error) {
                $this->failFile($transfer, $file, $error);
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
        }

        if ($this->files($transfer)->where('status', 'copied')->exists()) {
            return false;
        }
        if ($this->files($transfer)->where('status', 'failed')->exists()) {
            $this->pause($transfer, 'inventory', 'Bazı kaynak kopyaları güvenle silinemedi. Kaynak dosyalar korundu.');

            return false;
        }

        foreach ($this->storage->listTransferFiles($source) as $path) {
            if ($this->registerFile($transfer, $path)) {
                $transfer->update(['status' => 'inventory', 'cleanup_at' => null]);

                return true;
            }
        }
        $transfer->update(['status' => 'completed', 'current_path' => null, 'message' => 'Depolama transferi tamamlandı.']);

        return false;
    }

    private function cleanFile(StorageTransfer $transfer, StorageServer $source, StorageServer $target, stdClass $file): void
    {
        $path = $file->source_path;
        if ($this->storage->fileExists($source, $path)) {
            $destination = $this->storage->storedPath($target, $this->storage->relativeTransferPath($source, $path));
            if (! $this->storage->fileExists($target, $destination)
                || $this->remoteChecksum($target, $destination) !== $file->checksum
                || $this->remoteChecksum($source, $path) !== $file->checksum) {
                throw new RuntimeException('Kaynak veya hedef kopya değişti. Kaynak dosya korundu.');
            }
            if ($this->hasReferences($source, $path)) {
                throw new RuntimeException('Kaynak dosya halen uygulama tarafından kullanılıyor.');
            }

            $this->storage->delete($source, $path);
            if ($this->storage->fileExists($source, $path)) {
                throw new RuntimeException('Doğrulanan kaynak kopya silinemedi.');
            }
        }

        $this->files($transfer)->where('id', $file->id)->update(['status' => 'cleaned']);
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
        return DB::table('storage_transfer_files')->where('storage_transfer_id', $transfer->id);
    }
}
