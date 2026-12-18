<?php

namespace App\Jobs;

use App\Models\MediaItem;
use App\Services\ImdbScraperService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshImdbRatingsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const CACHE_KEY = 'imdb_rating_refresh_status';

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function handle(ImdbScraperService $imdb): void
    {
        @set_time_limit(0);

        $items = MediaItem::whereNotNull('imdb_id')
            ->where('imdb_id', '!=', '')
            ->get(['id', 'title', 'type', 'imdb_id', 'imdb_rating', 'trailer_url', 'original_title']);

        $total = $items->count();
        $processed = 0;
        $updated = 0;
        $failed = 0;

        self::putStatus([
            'status' => $total > 0 ? 'running' : 'done',
            'total' => $total,
            'processed' => 0,
            'updated' => 0,
            'failed' => 0,
            'percent' => $total > 0 ? 0 : 100,
            'current_title' => $total > 0 ? 'Başlatılıyor...' : 'Güncellenecek içerik yok',
            'finished_at' => $total > 0 ? null : now()->toIso8601String(),
        ]);

        if ($total === 0) {
            return;
        }

        try {
            foreach ($items as $item) {
                $rating = $imdb->fetchRatingOnly((string) $item->imdb_id, (string) $item->type);
                if ($rating !== null) {
                    $item->update(['imdb_rating' => $rating]);
                    $updated++;
                } else {
                    $failed++;
                }

                if (! $item->trailer_url || ! $item->original_title) {
                    $metadata = $imdb->fetchSupplementalMetadata((string) $item->imdb_id, (string) $item->type);
                    foreach ($metadata as $field => $value) {
                        if (! $item->{$field} && $value) {
                            MediaItem::whereKey($item->id)
                                ->where('imdb_id', $item->imdb_id)
                                ->where(fn ($query) => $query->whereNull($field)->orWhere($field, ''))
                                ->update([$field => $value]);
                        }
                    }
                }

                $processed++;
                self::putStatus([
                    'status' => 'running',
                    'total' => $total,
                    'processed' => $processed,
                    'updated' => $updated,
                    'failed' => $failed,
                    'percent' => (int) round(($processed / $total) * 100),
                    'current_title' => (string) $item->title,
                    'finished_at' => null,
                ]);
            }

            self::putStatus([
                'status' => 'done',
                'total' => $total,
                'processed' => $processed,
                'updated' => $updated,
                'failed' => $failed,
                'percent' => 100,
                'current_title' => 'Tamamlandı',
                'finished_at' => now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            self::putStatus([
                'status' => 'failed',
                'total' => $total,
                'processed' => $processed,
                'updated' => $updated,
                'failed' => $failed,
                'percent' => $total > 0 ? (int) round(($processed / $total) * 100) : 0,
                'current_title' => 'Güncelleme hatası',
                'finished_at' => now()->toIso8601String(),
            ]);
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function putStatus(array $data): void
    {
        Cache::put(self::CACHE_KEY, $data, now()->addHours(2));
    }
}
