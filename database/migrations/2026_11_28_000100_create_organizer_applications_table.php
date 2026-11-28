<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3.2 (OD-037): organizer signup is admin-approved, not open. A stranger signs up and submits
 * ID proof manually; an admin checks it and approves. This table is the source of truth for the
 * pending state — `organizers.status` is deliberately NOT extended (a pending organizer stays
 * indistinguishable in that table by design). One open application per user: the partial unique
 * index is the final guard (the code checks first too).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizer_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('document_type', 32); // nid | trade_licence | other (what counts as ID proof is still TBD by the owner)
            $table->string('document_path', 255); // local disk only, never a public URL; served to admins through a controller route
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizer_applications');
    }
};
