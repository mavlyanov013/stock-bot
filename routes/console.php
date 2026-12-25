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

Artisan::command('db:where', function () {
    // Which database the app will use and where that comes from. Never prints passwords.
    $hostOf = fn (?string $url) => $url ? (parse_url($url, PHP_URL_HOST) ?: '(unparseable)') : null;
    $connection = config('database.default');

    $this->line('DB connection: '.$connection
        .' | host: '.config("database.connections.{$connection}.host")
        .' | port: '.config("database.connections.{$connection}.port")
        .' | database: '.config("database.connections.{$connection}.database"));

    foreach (['DATABASE_URL', 'DATABASE_PUBLIC_URL', 'DB_URL'] as $name) {
        $value = env($name);
        $this->line($name.': '.($value === null ? 'not set' : ($value === '' ? 'EMPTY' : 'host '.$hostOf($value))));
    }

    foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'PGHOST'] as $name) {
        $this->line($name.': '.(env($name) === null ? 'not set' : env($name)));
    }

    $this->line('DB_USERNAME: '.(env('DB_USERNAME') === null ? 'not set' : 'set')
        .' | DB_PASSWORD: '.(env('DB_PASSWORD') === null ? 'not set' : 'set'));
})->purpose('Show which database host the app connects to (no passwords)');
