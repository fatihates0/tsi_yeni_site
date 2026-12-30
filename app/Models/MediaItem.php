<?php

namespace App\Models;

use App\Services\AudioRequestFulfillment;
use App\Services\SiteSettingsService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class MediaItem extends Model
{
    protected $guarded = [];

    protected $hidden = ['season_episode_counts'];

    protected $appends = ['has_new_episode'];

    protected $casts = [
        'genres' => 'array',
        'cast_list' => 'array',
        'imdb_rating' => 'float',
        'runtime_minutes' => 'integer',
        'is_featured' => 'boolean',
        'backdrop_position_y' => 'integer',
        'download_count' => 'integer',
        'last_track_at' => 'datetime',
        'new_episode_at' => 'datetime',
        'bumped_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (MediaItem $media): void {
            if (empty($media->created_by) && auth()->id()) {
                $media->created_by = auth()->id();
            }
        });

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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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

    public function getHasNewEpisodeAttribute(): bool
    {
        if ($this->type !== 'series' || ! $this->new_episode_at) {
            return false;
        }

        return now()->lessThanOrEqualTo($this->new_episode_at->copy()->addDays(2));
    }

    public function recordSeriesTrackAdded(\DateTimeInterface $addedAt): void
    {
        if ($this->type !== 'series') {
            return;
        }

        $addedCarbon = Carbon::instance($addedAt);

        if ($this->last_track_at && $this->last_track_at->copy()->addDays(5)->lessThanOrEqualTo($addedCarbon)) {
            $this->new_episode_at = $addedCarbon;
            $this->bumped_at = $addedCarbon;
        }

        if (! $this->last_track_at || $this->last_track_at->lessThan($addedCarbon)) {
            $this->last_track_at = $addedCarbon;
        }

        if ($this->isDirty(['last_track_at', 'new_episode_at', 'bumped_at'])) {
            $this->save();
        }
    }

    public function tracks(): HasMany
    {
        return $this->hasMany(AudioTrack::class)->orderBy('season_number')->orderBy('episode_number')->orderBy('id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function likes(): HasMany
    {
        return $this->hasMany(MediaLike::class);
    }

    public function userListItems(): HasMany
    {
        return $this->hasMany(UserListItem::class);
    }

    public function pendingSubtitles(): HasMany
    {
        return $this->hasMany(TrackSubtitle::class)->whereNull('audio_track_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->latest();
    }

    public function syncPrimaryFormatFromTracks(): void
    {
        $siteSettings = app(SiteSettingsService::class);

        $best = $this->tracks()
            ->get()
            ->filter(function (AudioTrack $track) use ($siteSettings): bool {
                if (in_array($track->probe_status, ['pending', 'scanning', 'failed', 'cancelled'], true)) {
                    return false;
                }
                if ($track->file_name && $siteSettings->isSubtitleExtension($track->file_name)) {
                    return false;
                }
                $codec = trim((string) $track->codec);
                if ($codec !== '' && $siteSettings->isSubtitleExtension($codec)) {
                    return false;
                }

                return $codec !== '';
            })
            ->sortByDesc(fn (AudioTrack $track) => $track->qualityScore())
            ->first();

        if (! $best) {
            $this->update([
                'primary_format' => '',
                'fps' => '',
                'file_size_text' => '',
            ]);

            return;
        }

        $channels = trim((string) $best->channels);
        $format = $channels !== '' && $channels !== '-'
            ? trim("{$channels} {$best->codec}")
            : trim((string) $best->codec);

        $this->update([
            'primary_format' => $format,
            'fps' => (string) ($best->fps ?? ''),
            'file_size_text' => (string) ($best->file_size_text ?? ''),
        ]);
    }
}
