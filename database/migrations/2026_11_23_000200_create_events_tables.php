<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Events module: events, gates, and staff assignments (staff ∩ device ∩ event ∩ gate).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->uuid('id')->primary(); // internal identifier
            // Public display code EV-XXXXXX: random, non-sequential, NOT a secret, grants nothing.
            $table->string('public_code', 9)->unique();
            $table->foreignUuid('organizer_id')->constrained('organizers')->restrictOnDelete();
            $table->string('title');
            $table->string('venue')->nullable();
            $table->string('timezone', 64)->default('Asia/Dhaka');
            $table->timestamp('starts_at')->nullable(); // stored in UTC
            $table->timestamp('ends_at')->nullable();
            // draft | published | cancelled | archived (full state machine is OD-005)
            $table->string('status', 20)->default('draft')->index();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organizer_id', 'status']);
        });

        Schema::create('gates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('status', 20)->default('active'); // active | closed
            $table->timestamps();

            $table->unique(['event_id', 'name']);
        });

        Schema::create('staff_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignUuid('gate_id')->constrained('gates')->restrictOnDelete();
            $table->foreignUuid('device_id')->constrained('devices')->restrictOnDelete();
            $table->string('status', 20)->default('active'); // active | revoked
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignUuid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'event_id', 'gate_id', 'device_id'], 'staff_assignment_scope_unique');
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_assignments');
        Schema::dropIfExists('gates');
        Schema::dropIfExists('events');
    }
};
