<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief E §7: an organizer can see a gate's code at any time (with a copy button), not only once at issue.
 * The code is kept encrypted with the app key (Laravel Crypt, AES-256), beside the keyed hash that the join check
 * still uses. Like the hash, a copy of the database alone does not give the codes away. Codes issued before this
 * column existed have no copy (null): the organizer issues a new code for that gate to see one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gate_codes', function (Blueprint $table) {
            $table->text('code_encrypted')->nullable()->after('code_hash');
        });
    }

    public function down(): void
    {
        Schema::table('gate_codes', function (Blueprint $table) {
            $table->dropColumn('code_encrypted');
        });
    }
};
