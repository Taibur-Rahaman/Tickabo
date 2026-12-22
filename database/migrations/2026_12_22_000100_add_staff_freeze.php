<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief M: staff account freeze. Frozen staff cannot sign in to the Staff tab / scanner,
 * but NOTHING is deleted — assignments, gate history and scan audit rows stay forever
 * (privacy/legal record of which gate, which staff, whom they admitted).
 * auto_freeze_days on an assignment = days after that event ends when the staff
 * account freezes itself (null = config tickabo.staff_auto_freeze_days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('staff_frozen_at')->nullable();
            $table->uuid('staff_frozen_by')->nullable();
            $table->string('staff_freeze_reason', 500)->nullable();
        });
        Schema::table('staff_assignments', function (Blueprint $table) {
            $table->unsignedSmallInteger('auto_freeze_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['staff_frozen_at', 'staff_frozen_by', 'staff_freeze_reason']);
        });
        Schema::table('staff_assignments', function (Blueprint $table) {
            $table->dropColumn('auto_freeze_days');
        });
    }
};
