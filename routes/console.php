<?php

// Scheduling now lives in `tickabo:run-due` (app/Console/Commands/RunDueJobs.php):
// it calls the due jobs' services directly in-process (`OrderService::expireStale()`
// every minute, `OrderIdempotency::prune()` hourly) — no Artisan::call(), no child
// process. `schedule:run` is NOT used: it spawns a child process per job via
// Symfony Process, which needs proc_open, disabled on Hostinger, so schedule:run
// failed every minute.
// The Hostinger cron (every minute) calls `php /path/to/artisan tickabo:run-due`.
// The two job commands stay directly invocable.
