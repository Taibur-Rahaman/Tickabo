<?php

namespace App\Console\Commands;

use App\Modules\Orders\Services\OrderIdempotency;
use App\Modules\Orders\Services\OrderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shell-free scheduler runner (design: docs, scheduler-shell-free-design.md §3).
 *
 * Laravel's `schedule:run` spawns a child `php artisan` process per scheduled job
 * via Symfony Process, which needs `proc_open` — disabled on Hostinger, so the
 * every-minute cron failed every minute and no scheduled job ever ran. This
 * command boots Laravel once and calls the due jobs' services directly in-process,
 * so no child process is ever spawned. The Hostinger cron (every minute) calls
 * `php artisan tickabo:run-due` instead of `schedule:run`.
 *
 * Counts are taken DIRECTLY from the service return values
 * (`OrderService::expireStale(): int`, `OrderIdempotency::prune(): int`) — never
 * parsed out of console output. v1 parsed them from `Artisan::output()` after
 * `Artisan::call()`, which returns nothing when the runner is invoked through the
 * test console harness (a nested command's output is swallowed by the harness's
 * mocked console output), so every count came back null in tests. Direct calls
 * also remove the wording dependency: the wrapped commands' human output text
 * (`Expired orders: N`, `Expired idempotency keys deleted: N`) can change without
 * this runner noticing. The two job commands themselves are unchanged and stay
 * directly invocable; they call the same service methods.
 *
 * Due logic: `tickabo:expire-reservations` runs on every invocation; `tickabo:prune-
 * idempotency-keys` runs when at least 55 minutes have passed since the last
 * successful prune (cache key `tickabo:scheduler:last-prune`), or immediately on
 * the first run when that key does not exist yet.
 *
 * Concurrency: takes `Cache::lock('tickabo:run-due', 55)` on entry (55 s TTL, shorter
 * than the 60 s cadence, so a crashed run never blocks the next minute). If the
 * lock is held, the run is recorded as `skipped-lock` and exits 0 — the next
 * minute retries. This replaces the old `withoutOverlapping()` behaviour.
 *
 * Failure handling: each job runs inside its own try/catch, so one job failing
 * never blocks the other. Every run writes one row to `scheduled_runs` and one
 * structured log line. Exit code is always 0 unless the runner cannot boot at
 * all (e.g. DB unreachable) — a non-zero exit every minute would spam the owner
 * with Hostinger cron mail; a stuck job is detected by staleness instead (no
 * `ok` row in the last 5 minutes).
 */
final class RunDueJobs extends Command
{
    protected $signature = 'tickabo:run-due';

    protected $description = 'Run the due scheduled jobs in-process (replaces schedule:run, which needs proc_open)';

    private const LOCK_NAME = 'tickabo:run-due';

    private const LOCK_TTL_SECONDS = 55;

    private const LAST_PRUNE_KEY = 'tickabo:scheduler:last-prune';

    /** Prune is due after 55 minutes (not 60) to tolerate a minute of drift. */
    private const PRUNE_INTERVAL_SECONDS = 55 * 60;

    public function handle(OrderService $orders, OrderIdempotency $keys): int
    {
        $startedAt = now();

        $lock = Cache::lock(self::LOCK_NAME, self::LOCK_TTL_SECONDS);

        if (! $lock->acquire()) {
            $this->recordRun($startedAt, 'skipped-lock', null, null, null);
            Log::info('run-due skipped lock');
            $this->info('run-due skipped lock');

            return self::SUCCESS;
        }

        try {
            return $this->runDue($startedAt, $orders, $keys);
        } finally {
            $lock->release();
        }
    }

    private function runDue($startedAt, OrderService $orders, OrderIdempotency $keys): int
    {
        $expired = $this->runJob('tickabo:expire-reservations', fn () => $orders->expireStale());

        $deleted = null;
        $pruneError = null;

        if ($this->pruneDue()) {
            // Same loop as PruneIdempotencyKeys::handle(): prune() deletes one
            // batch (5,000 rows) per call, so loop until it returns 0.
            $prune = $this->runJob('tickabo:prune-idempotency-keys', function () use ($keys) {
                $total = 0;
                do {
                    $total += $n = $keys->prune();
                } while ($n > 0);

                return $total;
            });
            $deleted = $prune['count'];
            $pruneError = $prune['error'];

            if ($prune['ok']) {
                Cache::put(self::LAST_PRUNE_KEY, now()->timestamp, now()->addDay());
            }
        }

        $failedJob = null;
        $error = null;

        if (! $expired['ok']) {
            $failedJob = 'tickabo:expire-reservations';
            $error = $expired['error'];
        } elseif ($pruneError !== null) {
            $failedJob = 'tickabo:prune-idempotency-keys';
            $error = $pruneError;
        }

        $status = $failedJob === null ? 'ok' : 'failed';

        $this->recordRun($startedAt, $status, $expired['count'], $deleted, $error === null ? null : $failedJob.': '.$error);

        if ($status === 'ok') {
            $summary = 'run-due ok expired='.$expired['count'];
            if ($deleted !== null) {
                $summary .= ' pruned='.$deleted;
            }
            Log::info($summary);
            $this->info($summary);
        } else {
            Log::warning('run-due failed job='.$failedJob.' error='.$error, [
                'expired' => $expired['count'],
                'pruned' => $deleted,
            ]);
            $this->error('run-due failed job='.$failedJob.' error='.$error);
        }

        return self::SUCCESS;
    }

    /**
     * Run one job, taking its count directly from the service return value.
     *
     * @return array{ok: bool, count: int|null, error: string|null}
     */
    private function runJob(string $job, callable $run): array
    {
        try {
            return ['ok' => true, 'count' => (int) $run(), 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'count' => null, 'error' => $e->getMessage()];
        }
    }

    private function pruneDue(): bool
    {
        $lastPrune = Cache::get(self::LAST_PRUNE_KEY);

        // No timestamp yet (first run after deploy): prune once immediately to
        // clear the backlog accumulated while the scheduler was broken.
        if ($lastPrune === null) {
            return true;
        }

        return now()->timestamp - (int) $lastPrune >= self::PRUNE_INTERVAL_SECONDS;
    }

    private function recordRun($startedAt, string $status, ?int $expiredCount, ?int $deletedCount, ?string $error): void
    {
        DB::table('scheduled_runs')->insert([
            'job' => 'tickabo:run-due',
            'started_at' => $startedAt,
            'finished_at' => now(),
            'status' => $status,
            'expired_count' => $expiredCount,
            'deleted_count' => $deletedCount,
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
