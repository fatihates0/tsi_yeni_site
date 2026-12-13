<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MediaItem extends Model
{
    protected $guarded = [];

    protected $casts = [
        'genres' => 'array',
        'cast_list' => 'array',
        'imdb_rating' => 'float',
        'runtime_minutes' => 'integer',
        'is_featured' => 'boolean',
        'backdrop_position_y' => 'integer',
        'download_count' => 'integer',
    ];

    public function tracks(): HasMany
    {
        return $this->hasMany(AudioTrack::class)->orderBy('season_number')->orderBy('episode_number')->orderBy('id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->latest();
    }
}
