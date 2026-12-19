<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief L Lane A (HP-01/AC-01/OL-01): plain customer sign-up at /signup collects a phone
 * number (owner rule: phone is mandatory), so the account needs somewhere to keep it.
 * Nullable: accounts created before this column, and organizer applications (whose form
 * does not ask for a phone), have none. OD-043's per-order contact_phone is unchanged;
 * this is the account's own number, shown on the profile until a checkout gives a newer one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('phone');
        });
    }
};
