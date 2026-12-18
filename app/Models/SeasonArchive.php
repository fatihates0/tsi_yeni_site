<?php

namespace App\Models;

use Database\Factories\SeasonArchiveFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SeasonArchive extends Model
{
    /** @use HasFactory<SeasonArchiveFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'track_ids' => 'array',
        'progress' => 'integer',
        'last_download_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function storageServer(): BelongsTo
    {
        return $this->belongsTo(StorageServer::class);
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
