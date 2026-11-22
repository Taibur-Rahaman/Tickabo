<?php

use Illuminate\Support\Facades\Schedule;

// Hostinger cron (every minute): php /path/to/artisan schedule:run
// Synchronous; no queue worker or Redis required.
Schedule::command('tickabo:expire-reservations')->everyMinute()->withoutOverlapping();
