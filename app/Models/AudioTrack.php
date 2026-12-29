<?php

namespace App\Models;

use App\Events\MediaAudioTracksUpdated;
use App\Services\AudioFileNamer;
use App\Services\AudioRequestFulfillment;
use App\Services\SiteSettingsService;
use App\Services\SubtitleStorageService;
use Carbon\Carbon;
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
        'audio_edition_ids' => 'array',
        'download_delay_days' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (AudioTrack $track): void {
            if (empty($track->original_file_name) && ! empty($track->file_name)) {
                $track->original_file_name = $track->file_name;
            }
            if (empty($track->uploaded_by) && auth()->id()) {
                $track->uploaded_by = auth()->id();
            }
        });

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
                if (! app(SiteSettingsService::class)->isSubtitleExtension((string) ($track->file_name ?? ''))) {
                    $addedAt = $track->wasRecentlyCreated ? ($track->created_at ?? now()) : now();
                    DB::transaction(function () use ($track, $addedAt): void {
                        $media = MediaItem::whereKey($track->media_item_id)->lockForUpdate()->first();
                        if ($media && $media->type === 'series') {
                            $media->recordSeriesTrackAdded($addedAt);
                        }
                    });
                }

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

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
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

    public function sourceReleaseRef(): BelongsTo
    {
        return $this->belongsTo(SourceRelease::class, 'source_release_id');
    }

    public function subtitles(): HasMany
    {
        return $this->hasMany(TrackSubtitle::class)->orderBy('is_forced')->orderBy('id');
    }

    public function downloadAvailableAt(): ?Carbon
    {
        $days = (int) ($this->download_delay_days ?? 0);
        if ($days <= 0 || ! $this->created_at) {
            return null;
        }

        return $this->created_at->copy()->addDays($days);
    }

    public function isDownloadDelayActive(): bool
    {
        $availableAt = $this->downloadAvailableAt();

        return $availableAt !== null && $availableAt->isFuture();
    }

    public function downloadDelayRemainingSeconds(): int
    {
        $availableAt = $this->downloadAvailableAt();
        if ($availableAt === null || ! $availableAt->isFuture()) {
            return 0;
        }

        return (int) now()->diffInSeconds($availableAt, false);
    }

    public function qualityScore(): int
    {
        $codec = strtoupper(trim((string) $this->codec));
        $codecScore = match (true) {
            str_contains($codec, 'TRUEHD') && str_contains($codec, 'ATMOS') => 100,
            str_contains($codec, 'TRUEHD') => 95,
            str_contains($codec, 'DTS-HD') && str_contains($codec, 'MA') => 90,
            str_contains($codec, 'DTS-HD') || str_contains($codec, 'DTSHD') => 85,
            str_contains($codec, 'FLAC') => 80,
            str_contains($codec, 'PCM') => 75,
            str_contains($codec, 'DTS') => 70,
            (str_contains($codec, 'E-AC3') || str_contains($codec, 'EAC3')) && str_contains($codec, 'ATMOS') => 65,
            str_contains($codec, 'E-AC3') || str_contains($codec, 'EAC3') || str_contains($codec, 'DDP') => 60,
            str_contains($codec, 'AC3') || str_contains($codec, 'AC-3') => 50,
            str_contains($codec, 'AAC') => 40,
            str_contains($codec, 'OPUS') => 35,
            str_contains($codec, 'MP3') => 20,
            default => 10,
        };

        $ch = (string) $this->channels;
        $chScore = str_contains($ch, '7.1') || str_contains($ch, '8') ? 8
            : (str_contains($ch, '5.1') || str_contains($ch, '6') ? 6
            : (str_contains($ch, '2.0') || str_contains($ch, '2') ? 2 : 1));

        preg_match('/(\d+(?:\.\d+)?)/', (string) $this->bitrate, $m);
        $brScore = $this->parseBitrateKbps() ?? 0;

        return ($codecScore * 1_000_000) + ($chScore * 10_000) + min(9999, $brScore);
    }

    public function parseBitrateKbps(): ?int
    {
        $raw = trim((string) $this->bitrate);
        if ($raw === '' || ! preg_match('/(\d+(?:\.\d+)?)/', $raw, $m)) {
            return null;
        }

        $value = (int) round((float) $m[1]);

        return $value > 0 ? $value : null;
    }
}
