<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserListItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'known_audio_track_count' => 'integer',
            'known_audio_track_ids' => 'array',
        ];
    }

    public function userList(): BelongsTo
    {
        return $this->belongsTo(UserList::class);
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class);
    }
}
