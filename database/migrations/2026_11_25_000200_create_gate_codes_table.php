<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-030 (Task 14): organizer-issued Gate Codes for one-step staff onboarding.
 * Only a keyed hash of the code is stored (never the code itself).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gate_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignUuid('gate_id')->constrained('gates')->restrictOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->string('status', 16)->default('active');
            // = gate_id while active, NULL otherwise: the unique index allows one active code per gate (gates belong to one event).
            $table->uuid('active_gate_id')->nullable()->unique();
            $table->timestamp('expires_at');
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('join_count')->default(0);
            $table->timestamps();
            $table->index(['event_id', 'gate_id', 'status']);
        });
        // The active-key column can only ever point at the row's own gate (Constraints::check takes no string
        // literals on SQLite, so the status <-> active_gate_id pairing is kept by GateCodeService).
        Constraints::check('gate_codes', 'chk_gate_codes_active_key', 'active_gate_id IS NULL OR active_gate_id = gate_id');

        Schema::table('staff_assignments', function (Blueprint $table) {
            // Set when the assignment was created by joining with a Gate Code; revoking the code revokes these.
            $table->foreignUuid('gate_code_id')->nullable()->after('device_id')->constrained('gate_codes')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('staff_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('gate_code_id');
        });
        Schema::dropIfExists('gate_codes');
    }
};
