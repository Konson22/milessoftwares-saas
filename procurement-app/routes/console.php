<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Retry events for shared modules (Finance, HR, Payroll) that are due.
Schedule::command('platform:outbox')->everyMinute()->withoutOverlapping();

// ADR-0041: supplier documents expiring or expired, told to the supplier managers.
Schedule::command('procurement:reminders')->dailyAt('06:00')->withoutOverlapping();
