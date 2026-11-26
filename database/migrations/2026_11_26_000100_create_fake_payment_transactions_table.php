<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OD-033 (Task 20): the FAKE PayStation provider's own demo ledger. Written only by the fake
 * initiate-payment endpoint and the demo checkout page; nothing real ever lands here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fake_payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 32)->unique();       // our order public code, as with real PayStation
            $table->unsignedBigInteger('payment_amount');         // whole taka, as PayStation takes it
            $table->string('currency', 3);
            $table->string('status', 16)->default('processing');  // processing | success | failed | canceled
            $table->string('trx_id', 64)->nullable()->unique();   // always FAKE-…, set on success
            $table->string('payment_method', 16)->nullable();     // demo label only: bkash | nagad | card
            $table->string('callback_url', 500);
            $table->string('cust_name', 100)->nullable();
            $table->char('checkout_token_hash', 64);              // only the browser sent to checkout can act
            $table->timestamp('acted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fake_payment_transactions');
    }
};
