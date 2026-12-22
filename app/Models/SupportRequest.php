<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportRequest extends Model
{
    protected $guarded = [];

    protected $casts = [
        'last_reply_at' => 'datetime',
        'audio_track_context' => 'array',
        'vip_request_context' => 'array',
        'closed_at' => 'datetime',
        'user_last_read_at' => 'datetime',
        'admin_last_read_at' => 'datetime',
    ];

    public static function generateRequestNo(): string
    {
        do {
            $candidate = 'DM-'.random_int(10000, 99999);
        } while (self::where('request_no', $candidate)->exists());

        return $candidate;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lastReplyBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_reply_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->oldest();
    }

    public function publicMessages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->where('is_internal', false)->oldest();
    }
}
