<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorageServer extends Model
{
    protected $guarded = [];

    protected $hidden = ['password'];

    protected $appends = ['has_password'];

    protected $casts = [
        'password' => 'encrypted',
        'port' => 'integer',
        'use_path_style' => 'boolean',
        'verify_ssl' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function audioTracks(): HasMany
    {
        return $this->hasMany(AudioTrack::class);
    }

    public function getHasPasswordAttribute(): bool
    {
        return ! empty($this->attributes['password']);
    }
}
