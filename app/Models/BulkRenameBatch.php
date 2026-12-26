<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BulkRenameBatch extends Model
{
    protected $guarded = [];

    protected $casts = [
        'case_sensitive' => 'boolean',
        'sync_source_mapping' => 'boolean',
        'total_items' => 'integer',
        'processed_items' => 'integer',
        'succeeded_items' => 'integer',
        'failed_items' => 'integer',
        'skipped_items' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function targetAudioSource(): BelongsTo
    {
        return $this->belongsTo(AudioSource::class, 'target_audio_source_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BulkRenameItem::class, 'batch_id');
    }
}
