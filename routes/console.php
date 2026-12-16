<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// When running on shared hosting (QUEUE_WORKER_MODE=cron), process all queues via two
// non-overlapping workers so long-running analysis/IMDb rating jobs never starve conversions.
if (config('queue.worker_mode', 'cron') !== 'supervisor') {
    Schedule::command('queue:work --queue=admin_convert,vip_convert,convert,imdb_veri_cek,default --stop-when-empty --max-time=1800 --timeout=1800 --tries=2')
        ->everyMinute()
        ->withoutOverlapping(35);

    Schedule::command('queue:work --queue=analiz,puan_guncelle --stop-when-empty --max-time=1800 --timeout=1800 --tries=2')
        ->everyMinute()
        ->withoutOverlapping(35);
}

// Hourly cleanup of abandoned chunk/scan leftovers older than 2 hours (active uploads are untouched).
Schedule::command('uploads:clean-stale --hours=2')
    ->hourly()
    ->withoutOverlapping(10);

// Hourly cleanup of converted audio files older than 7 days (remote storage + DB).
Schedule::command('converter:clean-expired')
    ->hourly()
    ->withoutOverlapping(10);

// Hourly VIP expiry sweep.
Schedule::command('vip:process-lifecycle')
    ->hourly()
    ->withoutOverlapping(10);
