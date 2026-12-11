<?php

use App\Console\Commands\BackupSqliteDatabase;
use App\Http\Controllers\SchedulerProbeController;
use App\Jobs\QueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('forms:close-expired')
    ->everyMinute()
    ->withoutOverlapping();

// Liveness of the platform itself. /up/scheduler reports this heartbeat's
// age and answers 503 once it is older than
// SchedulerProbeController::SCHEDULER_STALE_SECONDS; the Scheduler Watchdog
// workflow turns that into a failed (emailed) run every 15 minutes, and the
// Guardian's scheduler check reads the same key.
Schedule::call(fn () => Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Proves the cron-driven queue worker actually drains jobs, not just that
// the scheduler fires: only a worker that runs this can refresh the key.
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('queue-heartbeat');

// EA-3 (D-02/D-05): retention periods and device-data reduction. Also applied when a
// form is used, so it holds while the essential-only cron order pauses this line.
Schedule::command('forms:apply-retention')->dailyAt('03:10')->withoutOverlapping()->onOneServer();

// EA-6 (P-02): exports expire after a day; also pruned whenever a new one is asked for.
// Digital office, O5: what people sent in and nobody has dealt with, sent to each company's InfoDot office every hour (counts only).
Schedule::command('forms:report-activity')->hourlyAt(19)->withoutOverlapping()->onOneServer();

Schedule::command('forms:prune-exports')->hourly()->withoutOverlapping()->onOneServer();

// Nightly copy of the SQLite file, which holds the only copy of this app's
// data. The SQLite-backed Dot apps share one host, so each one backs up at its
// own minute. No-op on other database drivers.
Schedule::command(BackupSqliteDatabase::class)->dailyAt('02:40')->onOneServer();
