<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 (Ticket Studio, Brief D): the event's own Terms & Conditions, one term per line. Edited by an
 * admin only (PUT /api/admin/events/{event}/ticket-terms); the organizer has no edit route. Null = the
 * standard terms. EntryPassBuilder already reads this column when it exists (EntryPass::$terms).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->text('terms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('terms');
        });
    }
};
