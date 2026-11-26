<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** OD-031 (Task 15): the event's ticket theme. Presentation only; NULL = platform default. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('ticket_theme', 32)->nullable();          // built-in key or 'custom'
            $table->json('ticket_theme_colors')->nullable();         // custom only: {primary, accent, layout}
            $table->string('ticket_banner_path', 200)->nullable();   // re-encoded image on the private disk
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['ticket_theme', 'ticket_theme_colors', 'ticket_banner_path']);
        });
    }
};
