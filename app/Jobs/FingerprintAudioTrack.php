<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Allows jobs queued before fingerprinting was removed to finish without doing work. */
class FingerprintAudioTrack implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $trackId) {}

    public function handle(): void {}
}
