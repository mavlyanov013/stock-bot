<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// stocks:check also sends the daily summary (after 16:05 on weekdays) and the
// weekly one (Fridays), so the scheduler and `stocks:check --loop` (used on
// Render/Docker) behave the same. One pass takes several minutes: never overlap.
Schedule::command('stocks:check')
    ->everyFiveMinutes()
    ->withoutOverlapping(30);
