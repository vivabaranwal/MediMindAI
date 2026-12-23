<?php

return [
    /*
    | Where uploaded report files live.
    |  - local:    the Storage disk (development / docker compose with a volume)
    |  - database: the report_blobs table (bytea). Default in production, because a free Render instance's
    |              disk is wiped every time it sleeps.
    */
    'storage' => env('REPORT_STORAGE', env('APP_ENV') === 'production' ? 'database' : 'local'),

    'max_bytes' => (int) env('REPORT_MAX_BYTES', 10 * 1024 * 1024),
    'max_pdf_pages' => (int) env('REPORT_MAX_PDF_PAGES', 30),
    'max_image_pixels' => (int) env('REPORT_MAX_IMAGE_PIXELS', 60_000_000),
    // Below this mean OCR confidence a report is shown as "hard to read".
    'low_confidence' => (float) env('REPORT_LOW_CONFIDENCE', 60),
];
