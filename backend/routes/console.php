<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ocs:dispatch-daily-publish')
    ->everyMinute()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Schedule::command('penalties:dispatch-monthly-ca')
    ->everyFiveMinutes()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Schedule::command('broadcasts:dispatch-scheduled')
    ->everyMinute()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Schedule::command('floor:flag-uncovered-leaves')
    ->everyThirtyMinutes()
    ->between('08:30', '20:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Schedule::command('papers:flag-overdue')
    ->everyFifteenMinutes()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

// Scheduled at :00 so it fires reliably even on cPanel */19 minute cron schedules.
Schedule::command('support-desk:prune-screenshots --days=90 --open-days=180')
    ->dailyAt('03:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();
