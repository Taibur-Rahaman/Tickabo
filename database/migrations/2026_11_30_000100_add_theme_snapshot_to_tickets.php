<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal QA #6: a ticket keeps the theme it was sold with. The resolved theme (colours, layout,
 * background, glass) + the banner path at sale time are snapshotted onto the ticket at issuance, so
 * a later theme change alters only tickets sold after it. Tickets issued before this migration
 * have a NULL snapshot and keep rendering the event's live theme (the old behaviour).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->json('theme_snapshot')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('theme_snapshot');
        });
    }
};
