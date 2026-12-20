<?php

namespace App\Models;

use App\Services\ExternalStorageService;
use App\Services\GatewayClientService;
use Database\Factories\SeasonArchiveFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SeasonArchive extends Model
{
    /** @use HasFactory<SeasonArchiveFactory> */
    use HasFactory;

    public const STUCK_MINUTES = 30;

    protected $guarded = [];

    protected $casts = [
        'track_ids' => 'array',
        'progress' => 'integer',
        'last_download_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class);
    }

    public function storageServer(): BelongsTo
    {
        return $this->belongsTo(StorageServer::class);
    }

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }

    public function requesters(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function scopeAvailableTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $archive) => $archive
            ->where(fn (Builder $legacy) => $legacy->whereNull('destination_key')->where('user_id', $userId))
            ->orWhereHas('requesters', fn (Builder $users) => $users->whereKey($userId)));
    }

    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where(fn (Builder $archive) => $archive->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public static function destinationPath(string $imdbId, string $archiveName): string
    {
        return "compress/{$imdbId}/{$archiveName}";
    }

    public static function cleanupLocalTempFiles(string $uuid): void
    {
        $disk = Storage::disk('local');
        $disk->delete("season-archives/{$uuid}.zip.part");

        $dir = $disk->path('season-archives');
        if (is_dir($dir)) {
            foreach (glob($dir.DIRECTORY_SEPARATOR."{$uuid}.zip*") ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'processing'], true);
    }

    public function isStuck(): bool
    {
        return $this->isActive() && $this->updated_at !== null && $this->updated_at->lt(now()->subMinutes(self::STUCK_MINUTES));
    }

    public function deleteStoredFile(ExternalStorageService $storage): void
    {
        if (! $this->file_path) {
            return;
        }

        $gateway = $this->gatewayServer;
        if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
            app(GatewayClientService::class)->deleteFile($gateway, [
                'path' => $this->file_path,
            ]);
            GatewayFileReplica::where('gateway_server_id', $gateway->id)
                ->where('fileable_type', $this->getMorphClass())
                ->where('fileable_id', $this->id)
                ->delete();

            return;
        }

        if ($server = $this->storageServer) {
            $storage->delete($server, $this->file_path);
            $remains = $storage->fileExists($server, $this->file_path);
        } else {
            $disk = Storage::disk('local');
            $disk->delete($this->file_path);
            $remains = $disk->exists($this->file_path);
        }

        if ($remains) {
            throw new RuntimeException('Sezon ZIP dosyası depolamadan silinemedi.');
        }
    }

    public function clientStatus(): array
    {
        return [
            'status' => $this->status,
            'progress' => $this->progress,
            'stage' => $this->stage,
            'archive_name' => $this->archive_name,
            'status_url' => route('season-archives.show', ['uuid' => $this->uuid], false),
            'download_url' => $this->status === 'ready'
                ? route('season-archives.download', ['uuid' => $this->uuid], false)
                : null,
        ];
    }
}
