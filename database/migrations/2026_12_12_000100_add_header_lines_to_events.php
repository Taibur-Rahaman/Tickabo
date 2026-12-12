<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief H, H-B1 (PDF vs preview, one renderer): the header lines the Layered Ticket demo
 * overlays on the artwork — season, tagline, artists — as real columns on the event, so a
 * real ticket can carry them instead of the preview-only sample values. All nullable: when
 * empty, nothing renders (no fake sample values on issued tickets). Edited by an admin only
 * (PUT /api/admin/events/{event}/ticket-header-lines). The values are frozen into a ticket's
 * theme_snapshot at sale time (TicketThemes::snapshotFor), like the terms, so a later edit
 * never rewrites an issued ticket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('season_line', 60)->nullable();
            $table->string('tagline', 120)->nullable();
            $table->string('artists_line', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['season_line', 'tagline', 'artists_line']);
        });
    }
};
