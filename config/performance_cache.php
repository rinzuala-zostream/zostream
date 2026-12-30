<?php

return [
    'catalog_seconds' => (int) env('PUBLIC_CATALOG_CACHE_SECONDS', 120),
    'reports' => [
        'fresh_seconds' => (int) env('ANALYTICS_REPORT_FRESH_SECONDS', 300),
        'retain_seconds' => (int) env('ANALYTICS_REPORT_RETAIN_SECONDS', 1800),
        // Some existing historical builds exceed five minutes under throttling.
        // Keep their lock long enough to prevent another identical build.
        'lock_seconds' => (int) env('ANALYTICS_REPORT_LOCK_SECONDS', 1800),
        'failure_cooldown_seconds' => (int) env('ANALYTICS_REPORT_FAILURE_COOLDOWN_SECONDS', 60),
    ],
];
