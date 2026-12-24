<?php

use Illuminate\Support\Facades\Schedule;

// Daily reset of the public demo (DEMO_MODE only). `php artisan schedule:work` runs inside the container;
// a sleeping instance misses it, so `demo:bootstrap` in the entrypoint also resets data older than a day.
Schedule::command('demo:reset', ['--force'])
    ->dailyAt((string) config('demo.reset_at', '03:00'))
    ->timezone((string) config('demo.timezone', 'Asia/Kolkata'))
    ->when(fn () => (bool) config('demo.enabled'))
    ->withoutOverlapping()
    ->onOneServer();
