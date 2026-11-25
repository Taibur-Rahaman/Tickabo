<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 10 (OD-004 / A2): per-ticket email delivery status. Additive and reversible.
 *
 *   email_status   NULL     = never attempted (tickets issued before Task 10)
 *                  pending  = picked up for an email that has not finished yet
 *                  sent     = delivered to the mail server; never emailed again
 *                  failed   = the mail server refused or could not be reached; resend with tickabo:resend-ticket-email
 *   email_sent_at  when the email carrying this ticket was accepted by the mailer
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('email_status', 10)->nullable()->after('consumed_validation_event_id');
            $table->timestamp('email_sent_at')->nullable()->after('email_status');
            $table->index(['email_status']);
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['email_status']);
            $table->dropColumn(['email_status', 'email_sent_at']);
        });
    }
};
