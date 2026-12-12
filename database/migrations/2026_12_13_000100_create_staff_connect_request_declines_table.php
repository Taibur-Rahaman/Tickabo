<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brief H H-D1 v2 (guard 1): one organizer declining an unaddressed staff connect request declines only for
 * their own organizer scope. The decline is recorded here — one row per (request, organizer) — and the request
 * itself stays pending until someone approves it. Visibility (StaffConnectService::visibilityScoped) hides a
 * declined request from the declining organizer only. A person re-asking clears their declines (a fresh ask).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_connect_request_declines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('staff_connect_request_id')->constrained('staff_connect_requests')->cascadeOnDelete();
            $table->foreignUuid('organizer_id')->constrained('organizers')->restrictOnDelete();
            $table->foreignUuid('declined_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decline_reason', 500)->nullable();
            $table->timestamps();

            // Short explicit index name: Laravel's auto-generated name
            // (staff_connect_request_declines_staff_connect_request_id_organizer_id_unique, 74 chars)
            // exceeds MySQL/MariaDB's 64-char identifier limit (SQLSTATE 1059) and breaks
            // migrate:fresh on MariaDB, while SQLite accepts it — hence SQLite passed and MariaDB failed.
            $table->unique(['staff_connect_request_id', 'organizer_id'], 'scr_declines_req_org_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_connect_request_declines');
    }
};
