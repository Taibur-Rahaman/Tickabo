<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3.1 (OD-037): one approval request per event. The organizer requests, the admin
 * contacts them manually, the fee is sorted manually by talking, the admin records the
 * payment and approves — only then can the organizer publish the event. fee_amount_bdt is
 * snapshotted from PlatformSetting::feeBdt() at request time; fee_paid_at stays null until
 * the admin records the manual payment. Each new event needs its own request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_approval_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->integer('fee_amount_bdt')->default(0);
            $table->timestamp('fee_paid_at')->nullable();
            $table->string('fee_payment_note', 500)->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_approval_requests');
    }
};
