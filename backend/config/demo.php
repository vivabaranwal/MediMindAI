<?php

return [
    /*
    | Public demo mode: one-click role sign-in (POST /api/auth/demo-login), synthetic patients seeded by
    | DemoSeeder and a daily reset (php artisan demo:reset, 03:00 Asia/Kolkata). Never enable this on a
    | deployment that holds real patient data: demo:reset deletes every patient record.
    */
    'enabled' => (bool) env('DEMO_MODE', false),

    'timezone' => env('DEMO_RESET_TIMEZONE', 'Asia/Kolkata'),
    'reset_at' => env('DEMO_RESET_AT', '03:00'),
    // The entrypoint also resets when the last reset is older than this (a sleeping instance misses schedules).
    'max_age_hours' => (int) env('DEMO_MAX_AGE_HOURS', 24),

    // role => seeded demo user's e-mail. The passwords are random and never shown.
    'users' => [
        'reception' => 'reception@demo.medimind.local',
        'junior' => 'junior@demo.medimind.local',
        'senior' => 'senior@demo.medimind.local',
        'admin' => 'admin@demo.medimind.local',
    ],
];
