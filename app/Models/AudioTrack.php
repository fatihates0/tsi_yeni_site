<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AudioTrack extends Model
{
    protected $guarded = [];

    protected $casts = [
        'season_number' => 'integer',
        'episode_number' => 'integer',
        'duration_minutes' => 'integer',
        'imdb_rating' => 'float',
        'download_count' => 'integer',
    ];

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class);
    }

    public function storageServer(): BelongsTo
    {
        return $this->belongsTo(StorageServer::class);
    }

    public function audioSourceRef(): BelongsTo
    {
        return $this->belongsTo(AudioSource::class, 'audio_source_id');
    }

    public function fpsProfileRef(): BelongsTo
    {
        return $this->belongsTo(FpsProfile::class, 'fps_profile_id');
    }

    public function audioEditionRef(): BelongsTo
    {
        return $this->belongsTo(AudioEdition::class, 'audio_edition_id');
    }

    public function audioCodecRef(): BelongsTo
    {
        return $this->belongsTo(AudioCodec::class, 'audio_codec_id');
    }

    public function subtitles(): HasMany
    {
        return $this->hasMany(TrackSubtitle::class);
    }
}
