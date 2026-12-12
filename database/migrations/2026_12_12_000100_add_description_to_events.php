<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief H, H-F1: the public event page had no description section because there was nowhere to
 * store a description — the events table had no description column at all, so no event (EV-ZAMRNA
 * included) could ever carry one. Nullable text: no description stored renders nothing on the page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->text('description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
