<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3.1 (OD-037): platform-wide key/value settings. First (and for now only) key is
 * `event_opening_fee_bdt` — the admin-set event-opening fee in taka, default 0 (approval is
 * still required, no fee is charged until the admin sets an amount). Super-Admin-only writes;
 * the value is read from this table with a config fallback of 0 (see PlatformSetting::feeBdt).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
