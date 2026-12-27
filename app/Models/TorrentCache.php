<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TorrentCache extends Model
{
    protected $guarded = [];

    protected $casts = [
        'file_index' => 'integer',
        'file_size_bytes' => 'integer',
        'video_fps' => 'float',
        'duration_seconds' => 'float',
        'progress' => 'integer',
        'downloaded_bytes' => 'integer',
        'speed_bps' => 'integer',
        'peers' => 'integer',
        'completed_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }

    public function downloads(): HasMany
    {
        return $this->hasMany(TorrentDownload::class);
    }
}
