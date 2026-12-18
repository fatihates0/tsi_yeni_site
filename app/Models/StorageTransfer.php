<?php

namespace App\Models;

use Database\Factories\StorageTransferFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StorageTransfer extends Model
{
    /** @use HasFactory<StorageTransferFactory> */
    use HasFactory;

    public const ACTIVE_STATUSES = ['queued', 'inventory', 'copying', 'retained', 'cleaning'];

    protected $guarded = [];

    protected $hidden = ['source_root', 'target_root'];

    protected $casts = ['cleanup_at' => 'datetime'];

    public function source(): BelongsTo
    {
        return $this->belongsTo(StorageServer::class, 'source_server_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(StorageServer::class, 'target_server_id');
    }

    /** @param list<int> $serverIds */
    public function scopeUsingServers(Builder $query, array $serverIds): Builder
    {
        return $query->where(fn (Builder $transfer) => $transfer->whereIn('source_server_id', $serverIds)
            ->orWhereIn('target_server_id', $serverIds));
    }
}
