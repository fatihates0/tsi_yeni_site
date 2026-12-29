<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubtitleConversionJob extends Model
{
    protected $guarded = [];

    protected $casts = [
        'delay_ms' => 'integer',
        'options' => 'array',
        'progress' => 'integer',
        'output_size_bytes' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function trackSubtitle(): BelongsTo
    {
        return $this->belongsTo(TrackSubtitle::class);
    }

    public function audioTrack(): BelongsTo
    {
        return $this->belongsTo(AudioTrack::class);
    }
}
