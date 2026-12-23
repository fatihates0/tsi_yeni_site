<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteNoticeDismissal extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'notice_id',
        'user_id',
        'dismissed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'dismissed_at' => 'datetime',
            'expires_at' => 'datetime',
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
