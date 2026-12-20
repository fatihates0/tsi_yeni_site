<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrackSubtitle extends Model
{
    protected $guarded = [];

    protected $casts = [
        'is_forced' => 'boolean',
    ];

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
