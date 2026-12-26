<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkRenameItem extends Model
{
    protected $guarded = [];

    protected $casts = [
        'item_id' => 'integer',
        'media_item_id' => 'integer',
        'gateway_server_id' => 'integer',
        'old_audio_source_id' => 'integer',
        'new_audio_source_id' => 'integer',
        'attempts' => 'integer',
        'processed_at' => 'datetime',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(BulkRenameBatch::class, 'batch_id');
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class);
    }
}
