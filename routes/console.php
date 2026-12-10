<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Phase 4: Scheduled periodic drain for offline POS sync operations & transactional receipt outbox.
Schedule::command('sync:work --once --max-jobs=100')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('receipts:work --once --max-jobs=100')
    ->everyMinute()
    ->withoutOverlapping(5);

// Phase 5: Periodic non-XA crash-window catch-up backfill for durable cashier operations & daily closings.
Schedule::command('recovery:backfill --all')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);
