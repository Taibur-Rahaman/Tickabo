<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-047: "connect me as staff" requests sent from the scanner app. An organizer (own event) or an admin answers
 * one with an event + gate; the phone that asked then finishes its own setup. Nothing secret is stored here: the
 * reference code only helps an organizer find the request, and the public key is the phone's PUBLIC Ed25519 key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_connect_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            // SC-XXXXXX, shown on the phone. A display code like EV-/OR-/TK- codes: not a secret, authorizes nothing.
            $table->string('ref_code', 9)->unique();
            // pending | approved | connected | declined | cancelled | expired | revoked (the assignment it produced was revoked)
            $table->string('status', 16)->default('pending')->index();
            // = user_id while the request is open (pending or approved), NULL otherwise: the unique index allows one open request per person.
            $table->uuid('open_user_id')->nullable()->unique();
            $table->string('public_key', 64)->nullable();
            $table->string('device_name', 60)->nullable();
            // From the organizer's staff link (/scanner?event=<id>): which event the person asked to join. A hint only.
            $table->foreignUuid('requested_event_id')->nullable()->constrained('events')->restrictOnDelete();
            // Set by the approval.
            $table->foreignUuid('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $table->foreignUuid('gate_id')->nullable()->constrained('gates')->restrictOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decline_reason', 500)->nullable();
            // Set when the phone finished its setup.
            $table->foreignUuid('assignment_id')->nullable()->constrained('staff_assignments')->restrictOnDelete();
            $table->foreignUuid('device_id')->nullable()->constrained('devices')->restrictOnDelete();
            $table->timestamp('connected_at')->nullable();
            // Pending: nobody answered by then, so it is no longer offered. Approved: the end of the event.
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['requested_event_id', 'status']);
            $table->index(['event_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });
        // The open-key column can only ever point at the row's own user (the status <-> open_user_id pairing is kept
        // by StaffConnectService; Constraints::check takes no string literals on SQLite).
        Constraints::check('staff_connect_requests', 'chk_staff_connect_open_key', 'open_user_id IS NULL OR open_user_id = user_id');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_connect_requests');
    }
};
