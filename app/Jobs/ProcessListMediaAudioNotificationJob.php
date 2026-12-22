<?php

namespace App\Jobs;

use App\Services\UserListAudioWatcherService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ProcessListMediaAudioNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $mediaItemId,
        public readonly string $debounceToken,
    ) {}

    public static function debounceCacheKey(int $mediaItemId): string
    {
        return "user_list_audio_debounce:{$mediaItemId}";
    }

    public function handle(UserListAudioWatcherService $watcherService): void
    {
        $latestToken = Cache::get(self::debounceCacheKey($this->mediaItemId));

        if ($latestToken !== null && $latestToken !== $this->debounceToken) {
            return;
        }

        $watcherService->syncMediaAndNotify($this->mediaItemId);
    }
}
