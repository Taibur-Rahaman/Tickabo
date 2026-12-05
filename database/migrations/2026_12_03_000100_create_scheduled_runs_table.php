<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Run history for the shell-free scheduler runner (`tickabo:run-due`).
 * One row per runner invocation: `job` is always `tickabo:run-due`; `status` is
 * `ok`, `failed` (at least one due job failed — see `error`), or `skipped-lock`
 * (the previous run still held the lock). `expired_count` is the reservations
 * expired by that run; `deleted_count` is the idempotency keys pruned, or NULL
 * on minutes when prune was not due. A stuck job is detected by staleness: no
 * `ok` row in the last 5 minutes. No model needed; query builder is enough.
 * Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_runs', function (Blueprint $table) {
            $table->id();
            $table->string('job');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('status');
            $table->unsignedInteger('expired_count')->nullable();
            $table->unsignedInteger('deleted_count')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_runs');
    }
};
