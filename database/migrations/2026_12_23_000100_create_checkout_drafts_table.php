<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief N item 5: incomplete / half-filled checkout draft leads, captured server-side as the
 * buyer types (name, phone, email, event, category/qty, locale only — never card/payment data,
 * which never reaches this table or its endpoint's allow-list). One row per checkout session +
 * event, updated in place as typing continues. Rows are archived, NEVER auto-deleted: there is
 * no pruning job and the model refuses delete(); `archived` only hides a lead from follow-up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // SHA-256 of the browser-generated checkout session token; the raw token is never stored.
            $table->string('session_token_hash', 64);
            $table->foreignUuid('event_id')->constrained('events');
            // Snapshot of the event's organizer at capture time, for the admin filter/export.
            $table->foreignUuid('organizer_id')->constrained('organizers');
            $table->string('name', 100)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('email', 255)->nullable();
            // [{ticket_type_id, name, quantity}] snapshot; names resolved server-side at capture.
            $table->json('items')->nullable();
            $table->unsignedInteger('quantity')->default(0);
            $table->string('locale', 5)->nullable();
            $table->string('status', 20)->default('incomplete'); // incomplete | converted
            // The order this session went on to place (linked at placement; converted only once paid).
            $table->foreignUuid('order_id')->nullable()->constrained('orders');
            $table->timestamp('converted_at')->nullable();
            $table->boolean('archived')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['session_token_hash', 'event_id']);
            $table->index(['status', 'archived', 'created_at']);
            $table->index('phone');
            $table->index('email');
            $table->index(['organizer_id', 'created_at']);
            $table->index(['event_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_drafts');
    }
};
