<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayTrafficStat extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'stat_hour' => 'integer',
            'bytes_sent' => 'integer',
            'bytes_received' => 'integer',
            'downloads_count' => 'integer',
            'zip_streams_count' => 'integer',
            'errors_count' => 'integer',
            'peak_connections' => 'integer',
            'peak_bps' => 'integer',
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
