<?php

namespace Database\Seeders\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds a valid row for a table from the live schema: the values you pass, plus a harmless value for every other
 * NOT NULL column without a default; a required foreign key gets a freshly created parent row.
 *
 * Task 22 uses this for the marketplace demo seeder and the home-page tests, which only need "some organizer" and
 * "some user" behind an event and must not depend on how the Identity module models them. Not for application code.
 */
final class RequiredRow
{
    private const MAX_DEPTH = 4;

    /** Insert a row (parents created as needed) and return its primary key. */
    public static function create(string $table, array $values = [], int $depth = 0): string|int
    {
        $row = self::values($table, $values, $depth, withPrimaryKey: true);
        $pk = self::primaryKey($table);

        if ($pk !== null && ! array_key_exists($pk, $row)) {
            return DB::table($table)->insertGetId($row);
        }
        DB::table($table)->insert($row);

        return $pk !== null ? $row[$pk] : 0;
    }

    /**
     * $values (only columns that exist) plus generated values for the remaining required columns.
     * With $withPrimaryKey false the key is left to the model (e.g. HasUuids).
     */
    public static function values(string $table, array $values = [], int $depth = 0, bool $withPrimaryKey = false): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException("RequiredRow: foreign keys nest too deep at {$table}");
        }
        $columns = Schema::getColumns($table);
        $names = array_column($columns, 'name');
        $row = array_intersect_key($values, array_flip($names));
        $pk = self::primaryKey($table);
        $parents = self::foreignParents($table);
        $checks = self::sqliteChecks($table);

        foreach ($columns as $col) {
            $name = $col['name'];
            if (array_key_exists($name, $row) || $col['nullable'] || $col['default'] !== null || $col['auto_increment']
                || ! empty($col['generation'])) {
                continue;
            }
            if ($name === $pk) {
                if ($withPrimaryKey) {
                    $row[$name] = self::isNumeric($col) ? null : (string) Str::uuid();
                    if ($row[$name] === null) {
                        unset($row[$name]);
                    }
                }

                continue;
            }
            if (isset($parents[$name])) {
                [$parentTable, $parentColumn] = $parents[$name];
                $id = self::create($parentTable, [], $depth + 1);
                $row[$name] = $parentColumn === self::primaryKey($parentTable) ? $id : DB::table($parentTable)->value($parentColumn);

                continue;
            }
            $row[$name] = self::generate($col, $checks[$name] ?? null);
        }

        return $row;
    }

    public static function firstExistingColumn(string $table, array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (Schema::hasColumn($table, $c)) {
                return $c;
            }
        }

        return null;
    }

    private static function generate(array $col, ?string $sqliteFirstAllowed): mixed
    {
        $name = $col['name'];
        $type = strtolower((string) $col['type']);
        $typeName = strtolower((string) $col['type_name']);

        if (preg_match("/^enum\\('((?:[^']|'')*)'/", $type, $m)) {
            return str_replace("''", "'", $m[1]);
        }
        if ($sqliteFirstAllowed !== null) {
            return $sqliteFirstAllowed;
        }
        if (str_contains($name, 'email')) {
            return 'demo-'.Str::lower(Str::random(12)).'@example.test';
        }
        if (self::isNumeric($col)) {
            return 0;
        }
        if (in_array($typeName, ['datetime', 'timestamp', 'timestamptz', 'date', 'time'], true)) {
            return match ($typeName) {
                'date' => now()->toDateString(),
                'time' => '00:00:00',
                default => now(),
            };
        }
        if (in_array($typeName, ['json', 'jsonb'], true)) {
            return '{}';
        }
        if (preg_match('/^(?:var)?char\((\d+)\)/', $type, $m) && (int) $m[1] === 36 && str_ends_with($name, '_id')) {
            return (string) Str::uuid();
        }
        $len = preg_match('/\((\d+)\)/', $type, $m) ? (int) $m[1] : 255;

        return Str::limit('demo-'.$name.'-'.Str::lower(Str::random(10)), max(1, $len), '');
    }

    private static function isNumeric(array $col): bool
    {
        return in_array(strtolower((string) $col['type_name']), ['int', 'integer', 'bigint', 'smallint', 'mediumint', 'tinyint', 'boolean', 'bool', 'bit', 'decimal', 'numeric', 'float', 'double', 'real'], true);
    }

    private static function primaryKey(string $table): ?string
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (! empty($index['primary']) && count($index['columns']) === 1) {
                return $index['columns'][0];
            }
        }

        return null;
    }

    /** @return array<string, array{0: string, 1: string}> local column => [foreign table, foreign column] */
    private static function foreignParents(string $table): array
    {
        $out = [];
        foreach (Schema::getForeignKeys($table) as $fk) {
            if (count($fk['columns']) === 1 && $fk['foreign_table'] !== $table) {
                $out[$fk['columns'][0]] = [$fk['foreign_table'], $fk['foreign_columns'][0]];
            }
        }

        return $out;
    }

    /** SQLite keeps Laravel enums as CHECK ("col" in ('a', 'b')); returns the first allowed value per column. */
    private static function sqliteChecks(string $table): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return [];
        }
        $sql = (string) DB::table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql');
        preg_match_all('/check\s*\(\s*"?(\w+)"?\s+in\s*\(\s*\'((?:[^\']|\'\')*)\'/i', $sql, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $match) {
            $out[$match[1]] ??= str_replace("''", "'", $match[2]);
        }

        return $out;
    }
}
