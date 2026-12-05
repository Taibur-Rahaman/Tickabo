<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-049: which gates admit which ticket categories. One row = one ticket type may enter
 * through one gate. The organizer assigns the bindings before publishing; scanning enforces
 * them (online, offline snapshot, and offline-sync re-check). An event with no rows at all
 * keeps the old behaviour (legacy events keep scanning).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_type_gates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignUuid('ticket_type_id')->constrained('ticket_types')->restrictOnDelete();
            $table->foreignUuid('gate_id')->constrained('gates')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['ticket_type_id', 'gate_id']);
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_type_gates');
    }
};
