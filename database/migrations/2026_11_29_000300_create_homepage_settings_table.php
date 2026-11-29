<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-046: what an admin changed on the home page from /admin/homepage. One row per changed thing:
 *   text:<key>      an edited text (config/homepage.php 'texts'); no row = the shipped default
 *   social:<name>   a footer social link
 *   section:<name>  a section switched on or off ("1" / "0")
 *   featured        the featured events, a JSON list of event codes in order
 *   artwork:<slot>  a site image (ArtworkStore path)
 * Separate from `platform_settings` on purpose: that table holds Super-Admin-only money settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('homepage_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 120)->unique();
            $table->text('value')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homepage_settings');
    }
};
