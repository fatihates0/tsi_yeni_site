<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteNoticeView extends Model
{
    protected $fillable = [
        'notice_id',
        'user_id',
        'view_date',
        'view_count',
    ];

    protected function casts(): array
    {
        return [
            'view_date' => 'date',
            'view_count' => 'integer',
        ];
    }

    public function notice(): BelongsTo
    {
        return $this->belongsTo(SiteNotice::class, 'notice_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
