<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Separate Durable Operation & Closing Store (DR-Q1)
    |--------------------------------------------------------------------------
    |
    | Must be mounted on an independent storage volume separated from the
    | primary MySQL/MariaDB database volume in production deployments.
    | Note: Sharing one physical disk in local dev/testing protects against
    | logical DB loss/rollbacks ONLY, not physical disk failure.
    |
    */
    'durable' => [
        'driver' => 'sqlite',
        'capture_enabled' => (bool) env('RECOVERY_DURABLE_CAPTURE_ENABLED', true),
        'sqlite_path' => env(
            'RECOVERY_DURABLE_SQLITE_PATH',
            storage_path('app/recovery-durable/durable_operations.sqlite')
        ),
        'busy_timeout_ms' => (int) env('RECOVERY_DURABLE_BUSY_TIMEOUT_MS', 5000),
        'hmac_key' => env('RECOVERY_DURABLE_HMAC_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Snapshot Backups & SQLite Store Backups
    |--------------------------------------------------------------------------
    */
    'backups' => [
        'path' => env(
            'RECOVERY_BACKUPS_PATH',
            storage_path('app/recovery-backups')
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Recovery Run Lease & Safety Settings (DR-Q2)
    |--------------------------------------------------------------------------
    */
    'lease_seconds' => (int) env('RECOVERY_LEASE_SECONDS', 120),

    'restore' => [
        // Destructive restore is strictly CLI/service-only in production (DR-Q2).
        'allow_production_cli_restore' => (bool) env('RECOVERY_ALLOW_PRODUCTION_CLI_RESTORE', false),
        'delete_chunk_size' => (int) env('RECOVERY_RESTORE_DELETE_CHUNK_SIZE', 500),
    ],
];
