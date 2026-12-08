<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// BUG-033: release stock held by expired unpaid orders.
// Requires the scheduler cron (`php artisan schedule:run` every minute)
// on the server; the command is also safe to run manually.
Schedule::command('orders:expire-unpaid')->everyFiveMinutes()->withoutOverlapping();
