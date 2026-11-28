<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-043: a phone number is mandatory at ticket purchase. Guest orders already carry one
 * (buyer_phone); account orders had nowhere to put one — accounts store no phone and the
 * chk_orders_buyer constraint keeps the buyer_* columns guest-only. So account orders get
 * their own per-order column: contact_phone, collected at checkout, normalized to
 * 01XXXXXXXXX (BdMobile). OrderContact reads it for account orders; the payment drivers
 * send it as cust_phone and refuse to initiate without one. The old
 * PAYSTATION_CUSTOMER_PHONE_FALLBACK setting is retired (see OD-043).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('contact_phone', 20)->nullable()->after('buyer_phone');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('contact_phone');
        });
    }
};
