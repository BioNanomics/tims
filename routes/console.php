<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule overdue checkout notifications to run daily
Schedule::command('notifications:generate-overdue-checkouts')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->runInBackground();

// Schedule weekly low stock summary notifications to run every Monday at 8:00 AM
// Note: Immediate low stock notifications are sent in real-time via Item::checkAndNotifyLowStock()
Schedule::command('notifications:generate-weekly-low-stock-summary')
    ->weeklyOn(1, '08:00') // Monday at 8:00 AM
    ->withoutOverlapping()
    ->runInBackground();

// Schedule daily shopping list summary notifications to run daily at 8:00 AM
// Note: Urgent shopping list notifications are sent in real-time when items are created
Schedule::command('notifications:generate-daily-shopping-list-summary')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->runInBackground();
