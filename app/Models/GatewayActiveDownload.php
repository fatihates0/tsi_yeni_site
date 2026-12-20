<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayActiveDownload extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bytes_sent' => 'integer',
            'total_bytes' => 'integer',
            'current_bps' => 'integer',
            'max_bps' => 'integer',
            'connections' => 'integer',
            'duration_seconds' => 'integer',
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
