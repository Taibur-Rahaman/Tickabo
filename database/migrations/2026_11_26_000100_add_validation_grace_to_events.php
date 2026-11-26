<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 16 (OD-032): per-event validation grace. Tickets stop validating once now > ends_at + grace.
 * Stored on the event (never hard-coded); existing events get the 120-minute default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedSmallInteger('validation_grace_minutes')->default(120)->after('ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('validation_grace_minutes');
        });
    }
};
