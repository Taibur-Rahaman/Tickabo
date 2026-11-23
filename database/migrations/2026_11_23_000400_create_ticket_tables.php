<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tickets module. Public ticket code is NOT a credential. Credentials are stored as SHA-256 hashes only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('public_code', 13)->unique(); // TK-XXXXXXXXXX, display/support only
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignUuid('ticket_type_id')->constrained('ticket_types')->restrictOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignUuid('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->unsignedSmallInteger('sequence'); // 1..quantity within the order item
            $table->foreignUuid('holder_user_id')->constrained('users')->restrictOnDelete();
            // issued | consumed | refunded | cancelled | revoked
            $table->string('status', 20)->default('issued');
            $table->timestamp('issued_at');
            $table->timestamp('consumed_at')->nullable();
            $table->uuid('consumed_validation_event_id')->nullable();
            $table->timestamps();

            // Double-issuance guard: a duplicate payment callback cannot create a second ticket for the same slot.
            $table->unique(['order_item_id', 'sequence']);
            $table->index(['event_id', 'status']);
            $table->index(['holder_user_id']);
        });

        Schema::create('ticket_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained('tickets')->restrictOnDelete();
            // SHA-256 (hex) of the opaque 256-bit random credential. The raw value is never stored.
            $table->char('credential_hash', 64)->unique();
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('active'); // active | revoked
            // Equals ticket_id while active, NULL once revoked: at most one active credential per ticket.
            $table->uuid('active_ticket_id')->nullable()->unique();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['ticket_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_credentials');
        Schema::dropIfExists('tickets');
    }
};
