<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory + Orders modules. All money is integer minor units (paisa). No floats anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->string('name', 100);
            $table->unsignedBigInteger('price_minor'); // paisa
            $table->char('currency', 3)->default('BDT');
            $table->unsignedInteger('total_quantity');
            $table->unsignedInteger('reserved_quantity')->default(0);
            $table->unsignedInteger('sold_quantity')->default(0);
            $table->unsignedSmallInteger('max_per_order')->default(10);
            $table->timestamp('sale_starts_at')->nullable();
            $table->timestamp('sale_ends_at')->nullable();
            $table->string('status', 20)->default('on_sale'); // on_sale | paused
            $table->timestamps();

            $table->unique(['event_id', 'name']);
        });

        Constraints::check('ticket_types', 'chk_ticket_types_inventory', 'reserved_quantity + sold_quantity <= total_quantity');
        // Zero price was blocked until OD-019; 2026_11_25_000100 replaces this with chk_ticket_types_price_kind.
        Constraints::check('ticket_types', 'chk_ticket_types_price_positive', 'price_minor > 0');
        Constraints::check('ticket_types', 'chk_ticket_types_max_per_order', 'max_per_order >= 1');

        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('public_code', 13)->unique(); // OR-XXXXXXXXXX, not a secret
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            // pending_payment | paid | payment_failed | expired | payment_review
            $table->string('status', 20)->default('pending_payment')->index();
            $table->char('currency', 3)->default('BDT');
            $table->unsignedBigInteger('total_minor');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignUuid('ticket_type_id')->constrained('ticket_types')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->unsignedBigInteger('unit_price_minor'); // price snapshot at order time
            $table->unsignedBigInteger('line_total_minor');
            $table->timestamps();

            $table->unique(['order_id', 'ticket_type_id']);
        });

        Constraints::check('order_items', 'chk_order_items_quantity', 'quantity >= 1');
        Constraints::check('order_items', 'chk_order_items_line_total', 'line_total_minor = unit_price_minor * quantity');

        Schema::create('inventory_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_type_id')->constrained('ticket_types')->restrictOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            // active | converted | released
            $table->string('status', 20)->default('active');
            $table->timestamp('expires_at');
            $table->timestamp('converted_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'ticket_type_id']);
            $table->index(['status', 'expires_at']);
        });

        Constraints::check('inventory_reservations', 'chk_reservations_quantity', 'quantity >= 1');

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('provider', 30); // 'simulated' in v1
            $table->string('provider_payment_ref', 100);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            // pending | succeeded | failed
            $table->string('status', 20)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->string('last_provider_event_id', 100)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_payment_ref']);
            $table->index(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('inventory_reservations');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('ticket_types');
    }
};
