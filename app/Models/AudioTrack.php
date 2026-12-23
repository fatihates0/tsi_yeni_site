<?php

namespace App\Models;

use App\Events\MediaAudioTracksUpdated;
use App\Services\AudioFileNamer;
use App\Services\AudioRequestFulfillment;
use App\Services\SiteSettingsService;
use App\Services\SubtitleStorageService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AudioTrack extends Model
{
    protected $guarded = [];

    protected $hidden = ['content_sha256'];

    protected $appends = ['is_renaming'];

    protected $casts = [
        'season_number' => 'integer',
        'episode_number' => 'integer',
        'duration_minutes' => 'integer',
        'imdb_rating' => 'float',
        'download_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(function (AudioTrack $track) {
            if ($track->file_path && $track->season_number && $track->episode_number
                && ($track->wasRecentlyCreated || $track->wasChanged(['season_number', 'episode_number', 'file_path']))
                && $track->mediaItem?->type === 'series'
                && ! app(SiteSettingsService::class)->isSubtitleExtension((string) ($track->file_name ?? ''))) {
                DB::transaction(function () use ($track): void {
                    $media = MediaItem::whereKey($track->media_item_id)->lockForUpdate()->first();
                    $subtitles = $media?->pendingSubtitles()
                        ->where('season_number', $track->season_number)
                        ->where('episode_number', $track->episode_number)
                        ->get();

                    foreach ($subtitles ?? [] as $subtitle) {
                        $subtitle->update(['audio_track_id' => $track->id]);
                        try {
                            app(SubtitleStorageService::class)->rename(
                                $subtitle,
                                $media,
                                app(AudioFileNamer::class)->buildSubtitleNameForTrack($track, $media, ($subtitle->is_forced ? 'forced' : 'subtitle').'.'.$subtitle->extension),
                            );
                        } catch (\Throwable $error) {
                            report($error);
                        }
                    }
                });
            }

            if ($track->wasChanged('file_name') && $track->mediaItem) {
                DB::transaction(function () use ($track): void {
                    $media = MediaItem::whereKey($track->media_item_id)->lockForUpdate()->first();
                    if (! $media) {
                        return;
                    }
                    $namer = app(AudioFileNamer::class);
                    foreach ($track->subtitles()->get() as $subtitle) {
                        try {
                            app(SubtitleStorageService::class)->rename(
                                $subtitle,
                                $media,
                                $namer->buildSubtitleNameForTrack($track, $media, ($subtitle->is_forced ? 'forced' : 'subtitle').'.'.$subtitle->extension),
                            );
                        } catch (\Throwable $error) {
                            report($error);
                        }
                    }
                });
            }

            if ($track->mediaItem && ($track->wasRecentlyCreated || ($track->probe_status === 'done' && $track->wasChanged(['probe_status', 'file_path', 'bitrate'])))) {
                $fulfillment = app(AudioRequestFulfillment::class);
                if ($track->probe_status === 'done') {
                    $fulfillment->completeLinkedRequests($track->mediaItem);
                } else {
                    $fulfillment->syncWithMedia($track->mediaItem);
                }
            }

            if ($track->probe_status === 'done' && ($track->wasRecentlyCreated || $track->wasChanged('probe_status'))) {
                MediaAudioTracksUpdated::dispatch((int) $track->media_item_id);
            }
        });

        static::deleted(function (AudioTrack $track) {
            if ($track->media_item_id) {
                MediaAudioTracksUpdated::dispatch((int) $track->media_item_id);
            }
        });
    }

    public function getIsRenamingAttribute(): bool
    {
        return $this->isRenaming();
    }

    public function isRenaming(): bool
    {
        return $this->id ? Cache::has(self::renamingCacheKey($this->id)) : false;
    }

    public static function renamingCacheKey(int $trackId): string
    {
        return "track_renaming:{$trackId}";
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class);
    }

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }

    public function replicas(): MorphMany
    {
        return $this->morphMany(GatewayFileReplica::class, 'fileable');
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
        return $this->hasMany(TrackSubtitle::class)->orderBy('is_forced')->orderBy('id');
    }
}
