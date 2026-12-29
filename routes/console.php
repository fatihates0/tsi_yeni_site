<?php

use App\Jobs\AuditMediaStorage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Each cron worker has its own scheduler lock and queue group.
if (config('queue.worker_mode', 'cron') !== 'supervisor') {
    Schedule::command('queue:work --queue=admin_convert,vip_convert,convert,imdb_veri_cek,default --stop-when-empty --max-time=1800 --timeout=1800 --tries=2')
        ->everyMinute()
        ->withoutOverlapping(35)
        ->runInBackground();

    Schedule::command('queue:work --queue=kucuk_analiz,analiz,puan_guncelle --stop-when-empty --max-time=1800 --timeout=1800 --tries=2')
        ->everyMinute()
        ->withoutOverlapping(35)
        ->runInBackground();

    Schedule::command('queue:work --queue=buyuk_analiz --stop-when-empty --max-time=1800 --timeout=1800 --tries=2')
        ->everyMinute()
        ->withoutOverlapping(35)
        ->runInBackground();

    Schedule::command('queue:work --queue=zip_hazirla --stop-when-empty --max-time=1800 --timeout=1800 --tries=1')
        ->everyMinute()
        ->withoutOverlapping(35)
        ->runInBackground();

    Schedule::command('queue:work --queue=depo_tasi --stop-when-empty --max-time=1800 --timeout=1800 --tries=1')
        ->everyMinute()
        ->withoutOverlapping(35)
        ->runInBackground();

    Schedule::command('queue:work --queue=dosya_guncelle --stop-when-empty --max-time=600 --timeout=300 --tries=2')
        ->everyMinute()
        ->withoutOverlapping(15)
        ->runInBackground();

    Schedule::command('queue:work --queue=mail_gonderimi --stop-when-empty --max-time=600 --timeout=120 --tries=3')
        ->everyMinute()
        ->withoutOverlapping(15)
        ->runInBackground();

    Schedule::command('queue:work --queue=altyazi_convert --stop-when-empty --max-time=1800 --timeout=600 --tries=1')
        ->everyMinute()
        ->withoutOverlapping(35)
        ->runInBackground();
}

// Hourly cleanup of abandoned chunk/scan leftovers older than 2 hours (active uploads are untouched).
Schedule::command('uploads:clean-stale --hours=2')
    ->hourly()
    ->withoutOverlapping(10);

// Recover audio tracks stuck in 'scanning' for >30 minutes (e.g. lost gateway webhook or gateway restart).
Schedule::call(function (): void {
    $staleIds = \App\Models\AudioTrack::where('probe_status', 'scanning')
        ->where('updated_at', '<', now()->subMinutes(30))
        ->pluck('id');
    if ($staleIds->isNotEmpty()) {
        \App\Models\AudioTrack::whereIn('id', $staleIds)
            ->where('probe_status', 'scanning')
            ->update([
                'probe_status' => 'failed',
                'probe_stage' => 'Zaman aşımı: Gateway yanıt vermedi',
            ]);
        foreach ($staleIds as $trackId) {
            \Illuminate\Support\Facades\Cache::forget("track_probe_started_at:{$trackId}");
        }
    }
})->name('analysis-clean-stale')->everyFiveMinutes()->onOneServer();

// Hourly cleanup of converted audio files older than 7 days (remote storage + DB).
Schedule::command('converter:clean-expired')
    ->hourly()
    ->withoutOverlapping(10);

// Hourly cleanup of converted subtitle files older than 7 days (local storage + DB).
Schedule::command('subtitle-converter:clean-expired')
    ->hourly()
    ->withoutOverlapping(10);

// Hourly cleanup of cached torrent files whose 3-day window has expired.
Schedule::command('torrents:clean-expired')
    ->hourly()
    ->withoutOverlapping(10);

Schedule::call([AuditMediaStorage::class, 'start'])->name('audit-media-storage')->dailyAt('04:00')->onOneServer();

// Hourly VIP expiry sweep.
Schedule::command('vip:process-lifecycle')
    ->hourly()
    ->withoutOverlapping(10);

// Daily VIP expiry & installment reminder emails.
Schedule::command('vip:send-reminders')
    ->dailyAt('09:00')
    ->withoutOverlapping(15)
    ->onOneServer();

// Hourly sweep of Gateway files whose parent MediaItem was deleted > 48h ago and not re-added.
Schedule::command('gateway:clean-pending-deletions')
    ->hourly()
    ->withoutOverlapping(10)
    ->onOneServer();

// Hourly expiration of due invitations and release of unused reserved quota.
Schedule::command('invitations:expire')
    ->hourly()
    ->withoutOverlapping(10)
    ->onOneServer();

// Daily periodic invitation quota grants for VIP plans and roles.
Schedule::command('invitations:process-periodic-grants')
    ->dailyAt('02:30')
    ->withoutOverlapping(15)
    ->onOneServer();

// Hourly refresh of archive statistics cache on the hour.
Schedule::command('statistics:refresh')
    ->hourly()
    ->withoutOverlapping(10)
    ->onOneServer();
