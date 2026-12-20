<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class GatewayFileReplica extends Model
{
    public const STATUS_SYNCING = 'syncing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DELETED = 'deleted';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'file_size_bytes' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }

    public function fileable(): MorphTo
    {
        return $this->morphTo();
    }
}
