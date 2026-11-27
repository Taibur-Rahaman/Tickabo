<?php

use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 28 (OD-035): guest checkout. An order is bought either by an account or by a guest, never both.
 *
 *   orders.user_id            now nullable: NULL = guest order
 *   orders.buyer_name         guest orders only (NULL on account orders)
 *   orders.buyer_email        guest orders only, stored lower-cased; ticket email + lookup key
 *   orders.buyer_phone        guest orders only, normalized to 01XXXXXXXXX
 *   chk_orders_buyer          user_id set and no buyer columns, or no user_id and all three buyer columns
 *
 *   tickets.holder_user_id    now nullable: TicketIssuer copies orders.user_id, so a guest ticket has no holder account
 *
 *   order_idempotency_keys    user_id now nullable; guest_scope = SHA-256(buyer email + event) for guest keys
 *                             (Task 18 keys are per customer; guest keys are per buyer email per event)
 *   order_guest_locks         one row per guest buyer email (hash only), used only as a mutex, exactly like
 *                             order_customer_locks is for accounts
 *
 * No users row is ever created for a guest. Nothing existing is rewritten: every current row keeps its user_id.
 * down() refuses, before changing anything, while guest orders exist: they cannot satisfy NOT NULL user_id and
 * dropping the buyer columns would lose the only record of who bought them.
 */
return new class extends Migration
{
    private const ORDER_BUYER = '(user_id IS NOT NULL AND buyer_name IS NULL AND buyer_email IS NULL AND buyer_phone IS NULL)'
        .' OR (user_id IS NULL AND buyer_name IS NOT NULL AND buyer_email IS NOT NULL AND buyer_phone IS NOT NULL)';

    private const KEY_SCOPE = '(user_id IS NOT NULL AND guest_scope IS NULL) OR (user_id IS NULL AND guest_scope IS NOT NULL)';

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('buyer_name', 100)->nullable()->after('user_id');
            $table->string('buyer_email', 255)->nullable()->after('buyer_name');
            $table->string('buyer_phone', 20)->nullable()->after('buyer_email');
            $table->index(['buyer_email']); // per-email complimentary cap
        });
        Constraints::check('orders', 'chk_orders_buyer', self::ORDER_BUYER);

        Schema::table('tickets', function (Blueprint $table) {
            $table->uuid('holder_user_id')->nullable()->change();
        });

        Schema::table('order_idempotency_keys', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
        });
        Schema::table('order_idempotency_keys', function (Blueprint $table) {
            $table->char('guest_scope', 64)->nullable()->after('user_id');
            $table->unique(['guest_scope', 'key_hash']);
        });
        Constraints::check('order_idempotency_keys', 'chk_order_idempotency_keys_scope', self::KEY_SCOPE);

        Schema::create('order_guest_locks', function (Blueprint $table) {
            $table->char('buyer_hash', 64)->primary(); // SHA-256 of the lower-cased buyer email; never the address
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('orders')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Guest orders exist. Rolling back guest checkout would lose their buyer contact, so nothing was changed.');
        }
        // No guest order is left, so a remaining guest key points at nothing a retry could return.
        DB::table('order_idempotency_keys')->whereNull('user_id')->delete();

        Schema::dropIfExists('order_guest_locks');

        Constraints::drop('order_idempotency_keys', 'chk_order_idempotency_keys_scope');
        Schema::table('order_idempotency_keys', function (Blueprint $table) {
            $table->dropUnique(['guest_scope', 'key_hash']);
            $table->dropColumn('guest_scope');
        });
        Schema::table('order_idempotency_keys', function (Blueprint $table) {
            $table->uuid('user_id')->nullable(false)->change();
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->uuid('holder_user_id')->nullable(false)->change();
        });

        Constraints::drop('orders', 'chk_orders_buyer');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['buyer_email']);
            $table->dropColumn(['buyer_name', 'buyer_email', 'buyer_phone']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('user_id')->nullable(false)->change();
        });
    }
};
