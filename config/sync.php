<?php

return [
    'inline_drain_enabled' => filter_var(env('SYNC_INLINE_DRAIN_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'inline_drain_max_operations' => (int) env('SYNC_INLINE_DRAIN_MAX_OPERATIONS', 25),

    'inline_drain_max_duration_ms' => (int) env('SYNC_INLINE_DRAIN_MAX_DURATION_MS', 2500),

    'device_lease_seconds' => (int) env('SYNC_DEVICE_LEASE_SECONDS', 30),

    'retry_base_backoff_seconds' => (int) env('SYNC_RETRY_BASE_BACKOFF_SECONDS', 5),

    'retry_max_backoff_seconds' => (int) env('SYNC_RETRY_MAX_BACKOFF_SECONDS', 300),

    'max_future_clock_skew_seconds' => (int) env('SYNC_MAX_FUTURE_CLOCK_SKEW_SECONDS', 300),

    'max_batch_size' => (int) env('SYNC_MAX_BATCH_SIZE', 100),

    'batch_idempotency_lease_seconds' => (int) env('SYNC_BATCH_IDEMPOTENCY_LEASE_SECONDS', 30),
];
