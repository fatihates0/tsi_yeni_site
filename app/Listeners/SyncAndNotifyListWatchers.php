<?php

namespace App\Listeners;

use App\Events\MediaAudioTracksUpdated;
use App\Jobs\ProcessListMediaAudioNotificationJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SyncAndNotifyListWatchers
{
    public const int DEBOUNCE_SECONDS = 60;

    public function handle(MediaAudioTracksUpdated $event): void
    {
        $token = Str::uuid()->toString();

        Cache::put(
            ProcessListMediaAudioNotificationJob::debounceCacheKey($event->mediaItemId),
            $token,
            now()->addMinutes(15),
        );

        ProcessListMediaAudioNotificationJob::dispatch($event->mediaItemId, $token)
            ->delay(now()->addSeconds(self::DEBOUNCE_SECONDS));
    }
}
