<?php

namespace App\Jobs;

use App\Models\AudioRequest;
use App\Models\MediaItem;
use App\Services\ImdbScraperService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FetchImdbMetadataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 90;

    public function __construct(
        public string $targetType,
        public int $targetId,
        public string $imdbId,
    ) {
        $this->onQueue('imdb_veri_cek');
    }

    public function handle(ImdbScraperService $imdb): void
    {
        try {
            $meta = $imdb->fetchById($this->imdbId);
        } catch (\Throwable $e) {
            Log::warning('FetchImdbMetadataJob failed', [
                'target_type' => $this->targetType,
                'target_id' => $this->targetId,
                'imdb_id' => $this->imdbId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($this->targetType === 'audio_request') {
            $record = AudioRequest::find($this->targetId);
            if (! $record) {
                return;
            }
            $updates = [];
            if (! empty($meta['title']) && ! $record->title) {
                $updates['title'] = $meta['title'];
            }
            if (! empty($meta['poster_url']) && ! $record->poster_url) {
                $updates['poster_url'] = $meta['poster_url'];
            }
            if (! empty($meta['type']) && ! $record->media_type) {
                $updates['media_type'] = $meta['type'];
            }
            if (! empty($meta['release_year']) && ! $record->release_year) {
                $updates['release_year'] = (string) $meta['release_year'];
            }
            if (! empty($updates)) {
                $record->update($updates);
            }

            return;
        }

        if ($this->targetType === 'media_item') {
            $item = MediaItem::find($this->targetId);
            if (! $item) {
                return;
            }

            $placeholder = '/assets/images/84c0ec94d6e945da.png';
            $updates = [];

            foreach (['director_or_creators', 'writers', 'duration_text', 'original_title'] as $field) {
                if (empty($item->{$field}) && ! empty($meta[$field])) {
                    $updates[$field] = $meta[$field];
                }
            }
            if (empty($item->description) && ! empty($meta['description'])) {
                $updates['description'] = $meta['description'];
            } elseif (! empty($item->description) && ! $imdb->isLikelyTurkish((string) $item->description)) {
                $translated = ! empty($meta['description']) && $imdb->isLikelyTurkish((string) $meta['description'])
                    ? $meta['description']
                    : $imdb->translateToTurkish((string) $item->description);
                if ($translated !== $item->description) {
                    $updates['description'] = $translated;
                }
            }
            if (empty($item->runtime_minutes) && ! empty($meta['runtime_minutes'])) {
                $updates['runtime_minutes'] = (int) $meta['runtime_minutes'];
            }
            if ((float) $item->imdb_rating <= 0 && ! empty($meta['imdb_rating'])) {
                $updates['imdb_rating'] = (float) $meta['imdb_rating'];
            }
            if (empty($item->genres) && ! empty($meta['genres']) && is_array($meta['genres'])) {
                $updates['genres'] = $meta['genres'];
            }
            if (empty($item->cast_list) && ! empty($meta['cast_list']) && is_array($meta['cast_list'])) {
                $updates['cast_list'] = $meta['cast_list'];
            }
            if ((empty($item->poster_url) || $item->poster_url === $placeholder) && ! empty($meta['poster_url'])) {
                $updates['poster_url'] = $meta['poster_url'];
            }
            if ((empty($item->backdrop_url) || $item->backdrop_url === $placeholder) && ! empty($meta['backdrop_url'])) {
                $updates['backdrop_url'] = $meta['backdrop_url'];
            }
            if (empty($item->trailer_url) && ! empty($meta['trailer_url'])) {
                $updates['trailer_url'] = $meta['trailer_url'];
            }

            $effectiveTitle = (string) ($updates['title'] ?? $item->title);
            $effectiveYear = $updates['release_year'] ?? $item->release_year;
            $slugPrefix = MediaItem::slugPrefix($effectiveTitle, $effectiveYear);
            if (isset($updates['title']) || isset($updates['release_year']) || ! Str::startsWith((string) $item->slug, "{$slugPrefix}-")) {
                $updates['slug'] = MediaItem::generateSlug($effectiveTitle, $effectiveYear);
            }

            if (! empty($updates)) {
                $item->update($updates);
            }
        }
    }
}
