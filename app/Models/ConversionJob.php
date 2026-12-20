<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversionJob extends Model
{
    protected $guarded = [];

    protected $casts = [
        'delay_ms' => 'integer',
        'loudnorm' => 'boolean',
        'center_boost_db' => 'float',
        'progress' => 'integer',
        'usage_counted' => 'boolean',
        'output_size_bytes' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function audioTrack(): BelongsTo
    {
        return $this->belongsTo(AudioTrack::class);
    }

    public function storageServer(): BelongsTo
    {
        return $this->belongsTo(StorageServer::class);
    }

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }
}
