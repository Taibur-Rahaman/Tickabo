<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief F point 17(b): record of the last passing LIVE connection test for a gateway (the sandbox test
 * already has sandbox_test_passed_at / sandbox_tested_merchant_id). The live test is a read-only
 * transaction-status call against the live host; it never charges anything and never checks the password.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateway_settings', function (Blueprint $table) {
            $table->timestamp('live_test_passed_at')->nullable();
            $table->string('live_tested_merchant_id', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_settings', function (Blueprint $table) {
            $table->dropColumn(['live_test_passed_at', 'live_tested_merchant_id']);
        });
    }
};
