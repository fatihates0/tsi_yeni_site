<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'created_by',
    'channel',
    'subject',
    'heading',
    'body',
    'tone',
    'action_text',
    'action_url',
    'target_type',
    'target_id',
    'target_label',
    'only_verified',
    'status',
    'total_recipients',
    'sent_count',
    'failed_count',
    'skipped_count',
    'started_at',
    'completed_at',
    'cancelled_at',
])]
class BulkMailCampaign extends Model
{
    public const string CHANNEL_MAIL = 'mail';

    public const string CHANNEL_NOTIFICATION = 'notification';

    public const string CHANNEL_BOTH = 'both';

    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_PROCESSING = 'processing';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_CANCELLED = 'cancelled';

    public const string STATUS_FAILED = 'failed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
            'only_verified' => 'boolean',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BulkMailRecipient::class, 'campaign_id');
    }
}
