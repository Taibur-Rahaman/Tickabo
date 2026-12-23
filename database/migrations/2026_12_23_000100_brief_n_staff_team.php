<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief N item 11 (Team/staff), both processes:
 *  (a) organizer creates staff accounts (generated login ID + password shown once,
 *      printable slips) with the gate assignment ready beforehand — so an
 *      assignment may exist before any phone is known: device_id becomes nullable
 *      and the staff phone claims/binds its device on first scanner sign-in.
 *  (b) staff self-register -> pending request -> organizer accepts (assigns gate)
 *      or rejects, like organizer onboarding approval.
 * staff_team_requests is the durable record for both; nothing is ever deleted
 * (Brief M freeze/auto-freeze/no-delete is untouched).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_assignments', function (Blueprint $table) {
            $table->foreignUuid('device_id')->nullable()->change();
        });

        Schema::create('staff_team_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('organizer_id')->constrained('organizers')->restrictOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            // Gate the self-registered person asked for (hint only; organizer decides).
            $table->foreignUuid('requested_gate_id')->nullable()->constrained('gates')->restrictOnDelete();
            // Gate actually assigned (organizer-created, or set on accept).
            $table->foreignUuid('gate_id')->nullable()->constrained('gates')->restrictOnDelete();
            // organizer_created | self_registered
            $table->string('source', 24)->index();
            // active (organizer-created / accepted) | pending | rejected
            $table->string('status', 16)->default('pending')->index();
            $table->foreignUuid('assignment_id')->nullable()->constrained('staff_assignments')->restrictOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'event_id'], 'staff_team_user_event_unique');
            $table->index(['organizer_id', 'status']);
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_team_requests');
        // device_id stays nullable on rollback: pre-created assignments may have
        // no device yet, and forcing NOT NULL would fail / lose those rows.
    }
};
