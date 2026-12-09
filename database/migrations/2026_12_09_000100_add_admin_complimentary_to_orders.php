<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief F point 24 (Group E): admin-only exceptional (complimentary) tickets.
 *
 * An admin-generated ticket is a normal paid-flow ticket with price zero and no
 * payment row, issued for a guest whose name / phone / email are ALL optional.
 * A guest order cannot hold them: chk_orders_buyer requires all three buyer
 * columns on a guest order, so the order is owned by the generating admin
 * (user_id set, buyer_* NULL — the check constraint is satisfied) and the
 * guest's details, when given, live in these nullable issued_for_* columns.
 * They are never required, never a users row, and never logged in full —
 * audit metadata records only whether each was supplied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('admin_complimentary')->default(false)->after('total_minor');
            $table->string('issued_for_name', 100)->nullable()->after('admin_complimentary');
            $table->string('issued_for_phone', 20)->nullable()->after('issued_for_name');
            $table->string('issued_for_email', 255)->nullable()->after('issued_for_phone');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['admin_complimentary', 'issued_for_name', 'issued_for_phone', 'issued_for_email']);
        });
    }
};
