<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief F point 16: snapshot of the platform fee (minor units) taken when the order is placed, through
 * PlatformFeeResolver. The customer still pays total_minor in full; the fee is the platform's cut of that
 * gross, deducted first (OD-029). Null = placed before this column existed (no snapshot was taken); readers
 * fall back to the resolver's live computation for those rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('platform_fee_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('platform_fee_minor');
        });
    }
};
