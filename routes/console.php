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
