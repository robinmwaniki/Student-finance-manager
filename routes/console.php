<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('finance:about', function () {
    $this->info('Student Finance Manager — Laravel 13 / PostgreSQL migration branch.');
})->purpose('Display migration branch information');

Schedule::command('api-rate-limits:prune --limit=5000')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping();

Schedule::command('finance:process-recurring')
    ->dailyAt('00:05')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping();

Schedule::command('finance:check-budget-thresholds --limit=500')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10);

Schedule::command('finance:generate-reminders')
    ->dailyAt('08:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping();
