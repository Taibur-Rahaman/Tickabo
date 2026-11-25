<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Database-level CHECK constraints, portable across the engines Tickabo runs on.
 *
 * MySQL 8.0.16+ and MariaDB 10.2+ enforce CHECK constraints natively. SQLite (used for the fast
 * local test run) cannot add a CHECK to an existing table, so the same rule is enforced with
 * BEFORE INSERT / BEFORE UPDATE triggers that abort the statement.
 */
final class Constraints
{
    public static function check(string $table, string $name, string $expression): void
    {
        if (! preg_match('/^[a-z_]+$/', $table) || ! preg_match('/^[a-z_]+$/', $name)) {
            throw new InvalidArgumentException('Invalid identifier.');
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$expression})");

            return;
        }

        if ($driver === 'sqlite') {
            $newExpr = preg_replace('/\b([a-z_]+)\b/', 'NEW.$1', $expression);
            // Keep SQL keywords / literals untouched.
            $newExpr = str_replace(['NEW.AND', 'NEW.OR', 'NEW.NOT', 'NEW.NULL', 'NEW.IS'], ['AND', 'OR', 'NOT', 'NULL', 'IS'], $newExpr);
            foreach (['INSERT', 'UPDATE'] as $op) {
                $trigger = strtolower("{$name}_{$op}");
                DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$op} ON {$table} FOR EACH ROW WHEN NOT ({$newExpr}) BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: {$name}'); END;");
            }

            return;
        }

        throw new InvalidArgumentException("Unsupported database driver for CHECK constraints: {$driver}");
    }

    /** Removes a constraint created by check(). Used when a later decision replaces a rule (e.g. OD-019). */
    public static function drop(string $table, string $name): void
    {
        if (! preg_match('/^[a-z_]+$/', $table) || ! preg_match('/^[a-z_]+$/', $name)) {
            throw new InvalidArgumentException('Invalid identifier.');
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `{$table}` DROP CONSTRAINT `{$name}`");

            return;
        }

        if ($driver === 'sqlite') {
            foreach (['insert', 'update'] as $op) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$name}_{$op}");
            }

            return;
        }

        throw new InvalidArgumentException("Unsupported database driver for CHECK constraints: {$driver}");
    }
}
