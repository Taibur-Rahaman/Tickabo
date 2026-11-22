<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Intentionally empty. Roles ship with the schema (identity migration). No demo users or passwords are
 * seeded, so nothing with a known password can reach production by accident.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        //
    }
}
