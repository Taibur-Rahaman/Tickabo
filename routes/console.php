<?php

use Illuminate\Support\Facades\Schedule;

// Hostinger cron (every minute): php /path/to/artisan schedule:run
// Synchronous; no queue worker or Redis required.
Schedule::command('tickabo:expire-reservations')->everyMinute()->withoutOverlapping();
// Task 18 (OD-033): forget order Idempotency-Keys past their TTL. Same cron, nothing new to set up.
Schedule::command('tickabo:prune-idempotency-keys')->hourly()->withoutOverlapping();
