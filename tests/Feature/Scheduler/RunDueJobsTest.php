<?php

namespace Tests\Feature\Scheduler;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RunDueJobsTest extends TestCase
{
    use RefreshDatabase;

    public function test_expire_runs_on_every_run_and_prune_runs_on_the_first_run_with_no_timestamp(): void
    {
        Cache::forget('tickabo:scheduler:last-prune');

        $this->artisan('tickabo:run-due')->assertExitCode(0);

        $run = DB::table('scheduled_runs')->sole();

        $this->assertSame('tickabo:run-due', $run->job);
        $this->assertSame('ok', $run->status);
        $this->assertSame(0, $run->expired_count);
        $this->assertSame(0, $run->deleted_count);
        $this->assertNull($run->error);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull(Cache::get('tickabo:scheduler:last-prune'));
    }

    public function test_expire_runs_every_run_but_prune_only_when_at_least_55_minutes_since_last_prune(): void
    {
        Cache::put('tickabo:scheduler:last-prune', now()->subMinutes(54)->timestamp, 3600);

        $this->artisan('tickabo:run-due')->assertExitCode(0);

        $first = DB::table('scheduled_runs')->sole();
        $this->assertSame('ok', $first->status);
        $this->assertSame(0, $first->expired_count);
        $this->assertNull($first->deleted_count, 'prune must not run 54 minutes after the last prune');

        Cache::put('tickabo:scheduler:last-prune', now()->subMinutes(55)->timestamp, 3600);

        $this->artisan('tickabo:run-due')->assertExitCode(0);

        $runs = DB::table('scheduled_runs')->orderBy('id')->get();
        $this->assertCount(2, $runs, 'one scheduled_runs row is written per run');
        $this->assertSame(0, $runs[1]->expired_count);
        $this->assertSame(0, $runs[1]->deleted_count, 'prune must run once 55 minutes have passed');
    }

    public function test_a_run_while_the_lock_is_held_exits_without_running_either_job(): void
    {
        $lock = Cache::lock('tickabo:run-due', 55);
        $this->assertTrue($lock->acquire());

        try {
            $this->artisan('tickabo:run-due')->assertExitCode(0);
        } finally {
            $lock->release();
        }

        $run = DB::table('scheduled_runs')->sole();
        $this->assertSame('skipped-lock', $run->status);
        $this->assertNull($run->expired_count);
        $this->assertNull($run->deleted_count);
        $this->assertNull(Cache::get('tickabo:scheduler:last-prune'), 'a skipped run must not mark prune as done');
    }

    public function test_one_job_failing_does_not_block_the_other(): void
    {
        Cache::forget('tickabo:scheduler:last-prune');

        // The two job services are final classes, so they cannot be mocked, and
        // the runner no longer goes through the console Kernel (it calls the
        // services directly), so there is no seam to swap in a throwing double.
        // Instead simulate a database failure at the query layer: any query
        // against inventory_reservations throws, which is the first thing the
        // expire job does. Prune touches a different table and is unaffected,
        // so it must still run. (No DDL here: dropping a table would survive
        // the transaction rollback on MariaDB and poison the rest of the suite.)
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, 'inventory_reservations')) {
                throw new \RuntimeException('simulated database failure');
            }
        });

        // The runner always exits 0 (a non-zero exit every minute would spam the
        // owner with Hostinger cron mail); the failure is recorded, not fatal.
        $this->artisan('tickabo:run-due')->assertExitCode(0);

        $run = DB::table('scheduled_runs')->sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('tickabo:expire-reservations', $run->error);
        $this->assertStringContainsString('simulated database failure', $run->error);
        $this->assertNull($run->expired_count);
        // Prune still ran even though expire failed.
        $this->assertSame(0, $run->deleted_count);
        $this->assertNotNull(Cache::get('tickabo:scheduler:last-prune'));
    }
}
