<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Task 27 (OD-034): per-gateway settings (Super Admin panel) and per-event gateway selection.
 *
 * payment_gateway_settings: one row per gateway key. Sandbox and live credentials are separate accounts, so each mode
 * has its own merchant id (plain: an identifier, already sent in plaintext headers) and its own password, encrypted at
 * rest with Laravel Crypt (APP_KEY). Nullable "fallback" columns mean "not set here: use .env".
 *
 * event_payment_gateways: the gateways an event offers. No column on events.
 *
 * Legacy backfill (the one exception to "no default gateway"): events that exist when this runs get the current
 * PAYMENT_DRIVER, but only when it is a real catalog gateway that is configured (not simulated, not fake).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateway_settings', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30)->unique();               // catalog key, e.g. paystation
            $table->boolean('enabled')->default(false);             // global master switch
            $table->string('mode', 10)->default('sandbox');         // sandbox | live
            $table->string('sandbox_merchant_id', 100)->nullable();
            $table->text('sandbox_password_encrypted')->nullable(); // Crypt::encryptString, never returned
            $table->string('live_merchant_id', 100)->nullable();
            $table->text('live_password_encrypted')->nullable();
            $table->decimal('charge_percent', 5, 2)->nullable();    // reporting/settlement only (OD-029)
            $table->boolean('customer_pays_charge')->nullable();
            $table->unsignedSmallInteger('timeout_seconds')->nullable();
            $table->string('customer_phone_fallback', 20)->nullable();
            $table->timestamp('sandbox_test_passed_at')->nullable();
            $table->string('sandbox_tested_merchant_id', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('event_payment_gateways', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('gateway', 30);
            $table->timestamp('created_at')->nullable();
            $table->unique(['event_id', 'gateway']);
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('event_payment_gateways');
        Schema::dropIfExists('payment_gateway_settings');
    }

    private function backfill(): void
    {
        $driver = (string) config('tickabo.payments.driver');
        $catalog = (array) config('tickabo.payments.gateways', []);
        $real = ($catalog[$driver]['driver'] ?? false) === true;
        $configured = is_array(config("tickabo.payments.drivers.{$driver}"));
        if (! $real || ! $configured) {
            Log::info('payment gateways backfill: existing events get no gateway', ['payment_driver' => substr($driver, 0, 30)]);

            return;
        }
        $count = 0;
        DB::table('events')->select('id')->orderBy('id')->chunk(500, function ($events) use ($driver, &$count) {
            $now = now();
            DB::table('event_payment_gateways')->insert($events->map(fn ($e) => [
                'event_id' => $e->id, 'gateway' => $driver, 'created_at' => $now,
            ])->all());
            $count += $events->count();
        });
        Log::info('payment gateways backfill: existing events offer the current gateway', ['gateway' => $driver, 'events' => $count]);
    }
};
