<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 13 (Phase 4, minimal): an organizer asks the platform to pay out an amount (OD-029). The money is sent
 * by a person, outside this system (bKash/Nagad/bank); this record only holds the request and its status.
 * Nothing here computes a balance, checks the amount against sales, or moves money.
 *
 * organizer_id points at `organizers` (PM decision 2026-11-27), like events.organizer_id: the platform balance
 * belongs to the organizer, not to one of its logins. The login that asked is the actor of the
 * `payout.requested` audit row.
 *
 * Status flow: pending -> processing -> sent. No other status, no way back, no edit, no delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->restrictOnDelete();
            // Optional: the organizer may tie the request to one of its events, or leave it organizer-wide.
            $table->foreignUuid('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor'); // paisa, like every other *_minor column
            $table->string('currency', 3)->default('BDT');
            // Free text as the organizer typed it (OD-029: the method list is still an open owner decision).
            $table->string('method', 255);
            // Sensitive (account / wallet number). Returned only by the admin detail endpoint; never audited or logged.
            $table->string('details', 500)->nullable();
            $table->string('status', 16)->default('pending'); // pending | processing | sent
            // useCurrent(): an explicit default, so no server setting can attach ON UPDATE to this column.
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('processed_at')->nullable(); // set when the status first leaves pending
            $table->timestamp('sent_at')->nullable();      // set when the status becomes sent
            $table->foreignUuid('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organizer_id', 'requested_at']);
            $table->index(['status', 'requested_at']);
        });

        Constraints::check('payout_requests', 'chk_payout_requests_amount_positive', 'amount_minor > 0');
        // A request can only be sent after it was taken into processing (never straight from pending).
        Constraints::check('payout_requests', 'chk_payout_requests_sent_after_processing', 'sent_at IS NULL OR processed_at IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_requests');
    }
};
