<?php

namespace Tests\Support;

/**
 * Runs N separate PHP processes (separate DB connections, separate transactions) that start at the
 * same instant. Needs a real database server (MySQL/MariaDB); in-memory SQLite cannot be shared
 * between processes, so these tests are skipped there.
 */
trait RunsConcurrently
{
    protected function requireServerDatabase(): void
    {
        if (! in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Multi-process concurrency tests need MySQL/MariaDB. Run: composer test:mariadb');
        }
    }

    /** @return list<array<string,mixed>> */
    protected function runConcurrently(string $op, array $argsList): array
    {
        $startAt = microtime(true) + 1.5; // give every process time to boot before the race
        // Task 18: children boot from .env, not from this test's config(). Hand them the per-run test secrets
        // (an already-set environment variable wins over .env), so a worker can issue tickets without a real
        // TICKET_QR_SECRET in .env.
        $env = array_merge(getenv(), array_filter([
            'TICKET_QR_SECRET' => config('tickabo.tickets.qr_secret'),
            'SIMULATED_PAYMENT_SECRET' => config('tickabo.payments.drivers.simulated.secret'),
        ]));
        $procs = [];
        foreach ($argsList as $i => $args) {
            // Task 3: an entry may carry its own '_op' so different operations can race each other.
            $thisOp = $args['_op'] ?? $op;
            unset($args['_op']);
            $cmd = [PHP_BINARY, base_path('tests/Support/worker.php'), $thisOp, base64_encode(json_encode($args)), (string) $startAt];
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), $env);
        }
        $out = [];
        foreach ($procs as $i => $p) {
            $stdout = stream_get_contents($pipes[$i][1]);
            $stderr = stream_get_contents($pipes[$i][2]);
            proc_close($p);
            $out[] = json_decode(trim($stdout), true) ?? ['ok' => false, 'error' => 'bad output: '.$stdout.$stderr];
        }

        return $out;
    }
}
