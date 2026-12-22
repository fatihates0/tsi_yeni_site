<?php

namespace App\Listeners;

use App\Events\MediaAudioTracksUpdated;
use App\Services\UserListAudioWatcherService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class SyncAndNotifyListWatchers implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    public function __construct(private readonly UserListAudioWatcherService $watcherService) {}

    public function handle(MediaAudioTracksUpdated $event): void
    {
        $this->watcherService->syncMediaAndNotify($event->mediaItemId);
    }
}
