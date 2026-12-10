<?php

return [
    // Explicitly required — no silent fallback to 'fake' (strictly case-sensitive: 'http' or local/testing 'fake').
    'driver' => env('RECEIPT_DRIVER'),

    'max_attempts' => (int) env('RECEIPT_MAX_ATTEMPTS', 10),

    'lease_seconds' => (int) env('RECEIPT_LEASE_SECONDS', 30),

    'retry_base_backoff_seconds' => (int) env('RECEIPT_RETRY_BASE_BACKOFF_SECONDS', 5),

    'retry_max_backoff_seconds' => (int) env('RECEIPT_RETRY_MAX_BACKOFF_SECONDS', 300),

    'manual_retry_extra_attempts' => (int) env('RECEIPT_MANUAL_RETRY_EXTRA_ATTEMPTS', 5),

    'fake' => [
        'database_path' => env(
            'RECEIPT_FAKE_DATABASE_PATH',
            storage_path('app/external-receipt-service/receipts.sqlite')
        ),
    ],

    'http' => [
        'base_url' => env('RECEIPT_HTTP_BASE_URL', ''),
        'api_token' => env('RECEIPT_HTTP_API_TOKEN'),
        'timeout_seconds' => (int) env('RECEIPT_HTTP_TIMEOUT_SECONDS', 10),
    ],
];
