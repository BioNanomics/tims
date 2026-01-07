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

// Schedule low stock notifications to run daily
Schedule::command('notifications:generate-low-stock')
    ->dailyAt('08:30')
    ->withoutOverlapping()
    ->runInBackground();
