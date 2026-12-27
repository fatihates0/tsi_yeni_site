<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VipUsageCounter extends Model
{
    protected $guarded = [];

    protected $casts = [
        'convert_used' => 'integer',
        'request_used' => 'integer',
        'download_used' => 'integer',
        'zip_used' => 'integer',
        'zip_download_used' => 'integer',
        'torrent_used' => 'integer',
        'rollover_convert' => 'integer',
        'rollover_request' => 'integer',
        'period_starts_at' => 'datetime',
        'period_ends_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
