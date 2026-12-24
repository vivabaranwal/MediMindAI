<?php

return [

    /*
    | Patients must have an active `ai_assistance` consent before any of their data is
    | sent to the AI engine (and from there to the model provider).
    */
    'require_consent' => (bool) env('AI_REQUIRE_CONSENT', true),

    // Seconds to wait for the engine, per call type.
    'timeouts' => [
        // The engine sleeps on the free tier and can take up to ~60 s to wake, so calls wait longer.
        'default' => (int) env('AI_TIMEOUT_SECONDS', 120),
        'ingest'  => (int) env('AI_INGEST_TIMEOUT_SECONDS', 180),
        'health'  => (int) env('AI_HEALTH_TIMEOUT_SECONDS', 3),
    ],

    // Queue used for report analysis jobs.
    'report_queue' => env('AI_REPORT_QUEUE', 'default'),

    // One retry when the engine (or the platform in front of it) answers 502/503 without our error envelope:
    // that is a sleeping instance being woken, not an engine decision.
    'wake_retries' => (int) env('AI_WAKE_RETRIES', 1),
    'wake_retry_delay_ms' => (int) env('AI_WAKE_RETRY_DELAY_MS', 5000),
];
