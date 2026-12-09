<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Combine fix (Brief F + PR #68): what the provider actually charged the customer, in minor units.
 * PR #68 recorded it only as `confirmed_minor` in the payment.succeeded audit row — but Brief F
 * point 21 removed payment rows from the Activity log, so that home is gone. The payments table is
 * its natural home now (point 21's own direction: payment data lives on payments, not in the log).
 * Null = the provider confirmed no separate amount (or confirmed exactly the order total); set only
 * when the verified event carries a confirmed amount. The order itself still settles for amount_minor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('confirmed_amount_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('confirmed_amount_minor');
        });
    }
};
