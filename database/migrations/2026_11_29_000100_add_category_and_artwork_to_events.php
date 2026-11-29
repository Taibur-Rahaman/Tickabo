<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-046 (home page redesign): a public discovery category per event and the three homepage artwork slots.
 * All four are nullable and presentation only: existing events keep working with no category and no artwork.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            // One of Event::CATEGORIES; NULL = uncategorised (listed under "all" only).
            $table->string('category', 20)->nullable()->index();
            // ArtworkStore paths: event-artwork/{event-uuid}/{slot}/{random32}.png|jpg
            $table->string('artwork_header_path')->nullable();
            $table->string('artwork_footer_path')->nullable();
            $table->string('artwork_promo_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn(['category', 'artwork_header_path', 'artwork_footer_path', 'artwork_promo_path']);
        });
    }
};
