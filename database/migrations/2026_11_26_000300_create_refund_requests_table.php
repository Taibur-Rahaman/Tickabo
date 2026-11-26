<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 26: a customer asks for a refund; the organizer/admin still executes it (A7, RUNBOOK_REFUND.md).
 * Requesting is NOT refunding: this record only holds the request, status Pending. No money moves here,
 * RefundService::refund() is never called by the request flow, and the order/tickets/payments are untouched.
 * One request per order: the unique index on order_id is the final guard (the code checks first too).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refund_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->string('requester_name', 255);
            $table->string('mobile', 20); // normalized to 01XXXXXXXXX
            $table->unsignedInteger('ticket_price_minor'); // what the customer says they paid, verified against the order
            $table->string('bkash_trxid', 32); // customer's payment transaction id, for verification
            $table->text('reason');
            $table->string('status', 16)->default('pending');
            $table->timestamps();
            $table->unique('order_id');
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_requests');
    }
};
