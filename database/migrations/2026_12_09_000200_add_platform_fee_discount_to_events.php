<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief F point 16: platform-fee discount PER EVENT ONLY (never per organizer). An admin may discount the
 * default 10% platform fee for one specific event, in exactly one of two ways — a discounted percent, or a
 * fixed amount off the fee (minor units). Null on both = the default 10%. The two columns are never both
 * set (enforced in the admin API, not by a DB check, so a clear 422 reaches the panel instead of a 500).
 * The discount is admin-panel only and is never exposed on any public page or public API response.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->decimal('platform_fee_percent_override', 5, 2)->nullable();
            $table->unsignedBigInteger('platform_fee_discount_amount_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['platform_fee_percent_override', 'platform_fee_discount_amount_minor']);
        });
    }
};
