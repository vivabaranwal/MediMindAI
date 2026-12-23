<?php

return [

    /*
    | Key for the searchable "blind index" over encrypted patient fields (keyed hashes of name prefixes and
    | mobile numbers). Defaults to a key derived from APP_KEY. Set BLIND_INDEX_KEY (32+ random characters) to
    | keep it independent of APP_KEY; after changing it run `php artisan phi:reindex`.
    */
    'blind_index_key' => env('BLIND_INDEX_KEY') ?: hash('sha256', 'blind-index:' . env('APP_KEY', '')),

    // Shortest name fragment that can be searched (shorter prefixes are not indexed).
    'search_min_chars' => 3,

    // Per user (or IP) limit on state-changing API calls.
    'writes_per_minute' => (int) env('WRITES_PER_MINUTE', 60),
    // Request bodies above this are refused with 413 before the app reads them (nginx enforces the same).
    'max_body_bytes' => (int) env('MAX_BODY_BYTES', 12 * 1024 * 1024),
    'max_json_body_bytes' => (int) env('MAX_JSON_BODY_BYTES', 512 * 1024),
];
