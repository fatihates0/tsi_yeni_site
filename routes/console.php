<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Runs long audio analyses (5-15+ min) safely without overlapping workers or requiring flock/Supervisor.
Schedule::command('queue:work --queue=analiz --stop-when-empty --max-time=1800 --timeout=1800')
    ->everyMinute()
    ->withoutOverlapping(35);

// Runs queued IMDb rating refreshes without blocking HTTP requests.
Schedule::command('queue:work --queue=puan_guncelle --stop-when-empty --max-time=1800 --timeout=1800')
    ->everyMinute()
    ->withoutOverlapping(35);

// Runs admin priority audio format conversions on the dedicated 'admin_convert' queue.
Schedule::command('queue:work --queue=admin_convert --stop-when-empty --max-time=1800 --timeout=1800')
    ->everyMinute()
    ->withoutOverlapping(35);

// Runs queued audio format conversions safely on the dedicated 'convert' queue.
Schedule::command('queue:work --queue=vip_convert --stop-when-empty --max-time=1800 --timeout=1800')
    ->everyMinute()
    ->withoutOverlapping(35);

Schedule::command('queue:work --queue=convert --stop-when-empty --max-time=1800 --timeout=1800')
    ->everyMinute()
    ->withoutOverlapping(35);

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
