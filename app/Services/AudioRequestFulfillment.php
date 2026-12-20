<?php

namespace App\Services;

use App\Models\AudioRequest;
use App\Models\AudioTrack;
use App\Models\MediaItem;
use App\Notifications\MediaReadyNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AudioRequestFulfillment
{
    public const OPEN_STATUSES = ['pending', 'reviewing', 'in_progress'];

    public function hasReadyTrack(MediaItem $media, string $kind): bool
    {
        return $media->status === 'published' && $media->tracks()
            ->where('probe_status', 'done')
            ->whereNotNull('file_path')
            ->get()
            ->contains(function (AudioTrack $track) use ($kind) {
                if (! $track->file_path || (! $track->gateway_server_id && ! $track->storage_server_id && ! Storage::disk('local')->exists($track->file_path))) {
                    return false;
                }

                return $kind !== 'high_bitrate'
                    || (preg_match('/(\d+)/', (string) $track->bitrate, $matches) && (int) $matches[1] >= 769);
            });
    }

    /** @param Builder<AudioRequest> $requests */
    public function complete(Builder $requests, MediaItem $media): void
    {
        $requests->whereIn('status', self::OPEN_STATUSES)->with('user')->lazyById()->each(function (AudioRequest $request) use ($media) {
            DB::transaction(function () use ($request, $media) {
                $completed = AudioRequest::whereKey($request->id)
                    ->whereIn('status', self::OPEN_STATUSES)
                    ->update(['status' => 'completed', 'media_item_id' => $media->id]);
                if ($completed) {
                    $prefix = $media->type === 'series' ? '/series/' : '/movie/';
                    $request->user?->notify(new MediaReadyNotification(
                        'Ses talebiniz tamamlandı',
                        $media->title,
                        $prefix.rawurlencode($media->slug),
                    ));
                }
            }, 3);
        });
    }

    public function syncWithMedia(MediaItem $media): void
    {
        $imdbId = strtolower(trim((string) $media->imdb_id));

        if ($imdbId !== '') {
            $baseQuery = AudioRequest::whereRaw('LOWER(TRIM(imdb_id)) = ?', [$imdbId])
                ->whereIn('status', self::OPEN_STATUSES);

            (clone $baseQuery)->update([
                'media_item_id' => $media->id,
                'status' => 'in_progress',
            ]);

            if ($media->title) {
                AudioRequest::where('media_item_id', $media->id)
                    ->where(fn (Builder $q) => $q->whereNull('title')->orWhere('title', ''))
                    ->update(['title' => $media->title]);
            }

            if ($media->poster_url) {
                AudioRequest::where('media_item_id', $media->id)
                    ->where(fn (Builder $q) => $q->whereNull('poster_url')->orWhere('poster_url', ''))
                    ->update(['poster_url' => $media->poster_url]);
            }
        }

        $this->completeLinkedRequests($media);
    }

    public function completeLinkedRequests(MediaItem $media): void
    {
        $requests = AudioRequest::where('media_item_id', $media->id)
            ->whereIn('status', self::OPEN_STATUSES);

        foreach ((clone $requests)->distinct()->pluck('request_kind') as $kind) {
            if ($this->hasReadyTrack($media, $kind)) {
                $this->complete((clone $requests)->where('request_kind', $kind), $media);
            }
        }
    }
}
