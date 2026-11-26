<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 18 (OD-033): Idempotency-Key on POST /api/orders. One row per (customer, key) that created an order.
 *
 *   key_hash              SHA-256 of the client's Idempotency-Key header (the raw key is never stored)
 *   request_hash          SHA-256 of the normalized order lines; the same key with different lines is refused
 *   order_id              the order this key created. NULL only inside the creating transaction, never after commit
 *   payment_redirect_url  hosted-checkout URL returned with the original order, so a replay can return it too
 *   expires_at            after this the key is forgotten and may create a new order (default 24 h)
 *
 * order_customer_locks holds one row per customer, used only as a mutex: OrderService takes FOR UPDATE on it as
 * the first statement of an order transaction that carries a key or a complimentary line, so a duplicate request
 * queues behind the first and then replays it, and one customer's free orders are counted one at a time. Nothing
 * else reads or locks this table, so it cannot form a lock cycle with payments, refunds or issuance.
 * Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_idempotency_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->char('key_hash', 64);
            $table->char('request_hash', 64);
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->text('payment_redirect_url')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['user_id', 'key_hash']);
        });

        Schema::create('order_customer_locks', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_customer_locks');
        Schema::dropIfExists('order_idempotency_keys');
    }
};
