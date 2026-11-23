<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 5: a manual override admit is a NEW validation event that points at the disputed one.
 * Unique: at most one override can ever reference the same original event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validation_events', function (Blueprint $table) {
            $table->uuid('override_of')->nullable()->unique()->after('sync_batch_id');
            $table->foreign('override_of')->references('id')->on('validation_events')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('validation_events', function (Blueprint $table) {
            $table->dropForeign(['override_of']);
            $table->dropUnique(['override_of']);
            $table->dropColumn('override_of');
        });
    }
};
