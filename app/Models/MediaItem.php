<?php

namespace App\Models;

use App\Services\AudioRequestFulfillment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MediaItem extends Model
{
    protected $guarded = [];

    protected $hidden = ['season_episode_counts'];

    protected $casts = [
        'genres' => 'array',
        'cast_list' => 'array',
        'imdb_rating' => 'float',
        'runtime_minutes' => 'integer',
        'is_featured' => 'boolean',
        'backdrop_position_y' => 'integer',
        'download_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::created(function (MediaItem $media) {
            app(AudioRequestFulfillment::class)->syncWithMedia($media);
        });

        static::updated(function (MediaItem $media) {
            if ($media->wasChanged('imdb_id')) {
                app(AudioRequestFulfillment::class)->syncWithMedia($media);
            } elseif ($media->wasChanged('status') && $media->status === 'published') {
                app(AudioRequestFulfillment::class)->completeLinkedRequests($media);
            }
        });
    }

    public static function slugPrefix(string $title, mixed $releaseYear = null): string
    {
        $baseSlug = Str::slug($title) ?: 'media';

        if (preg_match('/\b(19|20)\d{2}\b/', (string) $releaseYear, $matches) === 1) {
            return "{$baseSlug}-{$matches[0]}";
        }

        return $baseSlug;
    }

    public static function generateSlug(string $title, mixed $releaseYear = null): string
    {
        return static::slugPrefix($title, $releaseYear).'-'.Str::lower(Str::random(4));
    }

    public function tracks(): HasMany
    {
        return $this->hasMany(AudioTrack::class)->orderBy('season_number')->orderBy('episode_number')->orderBy('id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function pendingSubtitles(): HasMany
    {
        return $this->hasMany(TrackSubtitle::class)->whereNull('audio_track_id');
    }

    public function seasonArchives(): HasMany
    {
        return $this->hasMany(SeasonArchive::class);
    }

    public function activeSeasonArchives(): HasMany
    {
        return $this->hasMany(SeasonArchive::class)->whereIn('status', ['queued', 'processing']);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->latest();
    }
}
